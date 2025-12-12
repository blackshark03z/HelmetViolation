"""
RTSP inference + tracking service.

- Đọc luồng RTSP, chạy YOLO (ưu tiên best.engine trên GPU nếu có).
- Tracking đơn giản dựa trên IOU để gắn track_id cho motorcyclist không đội mũ.
- Lưu vi phạm vào MySQL (giống app.py).
- Phát MJPEG annotated frame và JSON metadata cho frontend live view.
"""
import os
import time
import threading
import base64
import cv2
import numpy as np
import mysql.connector
import torch
import queue
from collections import deque
from datetime import datetime, timedelta
from flask import Flask, Response, jsonify, request
from flask_cors import CORS
from ultralytics import YOLO
from deep_sort_realtime.deepsort_tracker import DeepSort

# =========================
# Config
# =========================
RTSP_URL = os.getenv("RTSP_URL", "rtsp://localhost:8554/cam1")
VIDEO_PATH = os.getenv("VIDEO_PATH", r"D:\Helmetv1\HelmetViolation\video test.mp4")
RTSP_TCP = os.getenv("RTSP_TCP", "1")  # chuyển RTSP sang TCP nếu cần
MODEL_PATHS = ["models/best.engine", "models/best.pt"]  # ưu tiên TensorRT
INFER_SIZE = (640, 640)
CONF_THRESHOLD = 0.25  # hạ để không bỏ lỡ motorcyclist
HELMET_MIN_CONF = 0.1
SAVE_COOLDOWN_SEC = 5  # chống ghi trùng track trong thời gian ngắn

tracker_args = {
    "track_thresh": 0.25,   # khớp CONF_THRESHOLD
    "track_buffer": 30,
    "match_thresh": 0.7,
    "mot20": False,
}

DB_CONFIG = {
    "host": os.getenv("DB_HOST", "localhost"),
    "user": os.getenv("DB_USER", "root"),
    "password": os.getenv("DB_PASSWORD", ""),
    "database": os.getenv("DB_NAME", "traffichelmetviolation"),
}

# =========================
# Helper
# =========================
def image_to_base64(image):
    if image is None or image.size == 0:
        return None
    _, buffer = cv2.imencode(".jpg", image)
    return "data:image/jpeg;base64," + base64.b64encode(buffer).decode("utf-8")


def clamp_box(box, w, h):
    x1, y1, x2, y2 = box
    x1 = max(0, min(w - 1, int(x1)))
    y1 = max(0, min(h - 1, int(y1)))
    x2 = max(0, min(w - 1, int(x2)))
    y2 = max(0, min(h - 1, int(y2)))
    if x2 <= x1 or y2 <= y1:
        return None
    return x1, y1, x2, y2


def detect_on_frame(frame):
    h0, w0 = frame.shape[:2]
    results = model(frame, verbose=False, device=device, imgsz=INFER_SIZE[0])
    boxes_all = results[0].boxes.cpu()
    xyxy = boxes_all.xyxy.numpy()
    scores = boxes_all.conf.numpy()
    classes = boxes_all.cls.numpy().astype(int)

    detections = []
    for box, score, cls_id in zip(xyxy, scores, classes):
        if score < CONF_THRESHOLD:
            continue
        detections.append((box, float(score), cls_id))

    helmets = [d for d in detections if names[d[2]] == "helmet" and d[1] >= HELMET_MIN_CONF]
    plates = [d for d in detections if names[d[2]] == "licenseplate"]
    mot_dets = [d for d in detections if names[d[2]] == "motorcyclist"]

    output = []
    for box, score, cls_id in mot_dets:
        clamped = clamp_box(box, w0, h0)
        if clamped is None:
            continue
        x1, y1, x2, y2 = clamped

        # helmet check
        has_helmet = False
        for hbox, _, _ in helmets:
            hc = clamp_box(hbox, w0, h0)
            if hc is None:
                continue
            hx1, hy1, hx2, hy2 = hc
            if x1 <= hx1 and x2 >= hx2 and y1 <= hy1 and y2 >= hy2:
                has_helmet = True
                break

        if has_helmet:
            continue

        plate_crop = None
        for pbox, _, _ in plates:
            pc = clamp_box(pbox, w0, h0)
            if pc is None:
                continue
            px1, py1, px2, py2 = pc
            cx = (px1 + px2) / 2
            cy = (py1 + py2) / 2
            if x1 <= cx <= x2 and y1 <= cy <= y2:
                plate_crop = frame[py1:py2, px1:px2].copy()
                break

        moto_crop = frame[y1:y2, x1:x2].copy() if y2 > y1 and x2 > x1 else None
        plate_b64 = image_to_base64(plate_crop) if plate_crop is not None else None
        moto_b64 = image_to_base64(moto_crop) if moto_crop is not None else None

        tid_key = hash((x1, y1, x2, y2))
        output.append(
            {
                "track_id": tid_key,
                "bbox": [int(x1), int(y1), int(x2), int(y2)],
                "score": float(score),
                "motorcyclist_img": moto_b64,
                "license_plate_img": plate_b64,
                "helmet_detected": False,
            }
        )
        # queue save
        save_queue.put({"moto": moto_b64, "plate": plate_b64})

    return output


def _has_tensorrt():
    try:
        import tensorrt  # noqa: F401
        return True
    except Exception:
        return False


def load_model():
    last_error = None
    trt_ok = _has_tensorrt()
    for path in MODEL_PATHS:
        if not os.path.exists(path):
            continue
        if path.endswith(".engine") and not trt_ok:
            # skip engine if TensorRT is not available
            last_error = "tensorrt not installed, skipping engine"
            continue
        try:
            # Ultralytics auto-selects device; TensorRT engine will use GPU
            return YOLO(path)
        except Exception as e:  # noqa: BLE001
            last_error = e
            continue
    raise RuntimeError(f"Cannot load model. Last error: {last_error}")


def save_violation(motorcyclist_img_base64, license_plate_img_base64):
    connection = None
    cursor = None
    try:
        connection = mysql.connector.connect(**DB_CONFIG)
        cursor = connection.cursor()
        sql = """
            INSERT INTO violations (image_url, plate_image, violation_time, status)
            VALUES (%s, %s, %s, %s)
        """
        cursor.execute(
            sql,
            (
                motorcyclist_img_base64,
                license_plate_img_base64,
                datetime.utcnow(),
                "pending",
            ),
        )
        connection.commit()
    except mysql.connector.Error as err:
        print("MySQL Error:", err)
    finally:
        if cursor:
            cursor.close()
        if connection:
            connection.close()


def save_worker():
    while True:
        item = save_queue.get()
        try:
            if item is None:
                continue
            save_violation(item.get("moto"), item.get("plate"))
        except Exception as e:
            print("[save_worker] error:", e)
        finally:
            save_queue.task_done()


# =========================
# Core service
# =========================
device = "cuda:0" if torch.cuda.is_available() else "cpu"
model = load_model()
try:
    model.to(device)
    print(f"[init] model loaded on {device}")
except Exception:
    print("[init] fallback CPU")
    pass
names = model.names
print("[init] model names:", names)
app = Flask(__name__)
CORS(app)

latest_frame = None
latest_metadata = {}
latest_lock = threading.Lock()

frame_queue = []
queue_lock = threading.Lock()

# DeepSORT tracker
tracker = DeepSort(
    max_age=3,
    n_init=3,
    max_iou_distance=0.5,
    max_cosine_distance=0.2,
    nn_budget=100,
    embedder="mobilenet",
    half=torch.cuda.is_available(),
    bgr=True,
)
last_saved = {}  # track_id -> datetime
frame_id = 0
recent_violations = deque(maxlen=10)
save_queue = queue.Queue(maxsize=200)
fps_ema = 0.0
last_time = time.time()
save_queue = queue.Queue(maxsize=200)
fps_ema = 0.0
last_time = time.time()


def reader_loop():
    global latest_frame
    # Ưu tiên video file nếu tồn tại, sau đó mới tới RTSP
    cap_source = None
    if VIDEO_PATH and os.path.exists(VIDEO_PATH):
        cap_source = VIDEO_PATH
        cap = cv2.VideoCapture(VIDEO_PATH)
    else:
        # Use FFMPEG backend to improve RTSP compatibility on Windows
        url = RTSP_URL if RTSP_TCP != "1" else f"{RTSP_URL}?transport=tcp"
        cap_source = url
        cap = cv2.VideoCapture(url, cv2.CAP_FFMPEG)

    # giảm độ trễ
    try:
        cap.set(cv2.CAP_PROP_BUFFERSIZE, 1)
    except Exception:
        pass
    if not cap.isOpened():
        print(f"Cannot open source: {cap_source}")
        return
    print(f"[reader] connected to {cap_source}")

    fps = cap.get(cv2.CAP_PROP_FPS)
    delay = 1.0 / fps if fps and fps > 1e-3 else 0.03

    while True:
        ok, frame = cap.read()
        if not ok or frame is None:
            # Nếu là video file, tua về đầu để loop
            if VIDEO_PATH and os.path.exists(VIDEO_PATH):
                cap.set(cv2.CAP_PROP_POS_FRAMES, 0)
                continue
            time.sleep(0.2)
            continue
        with latest_lock:
            latest_frame = frame
        with queue_lock:
            if len(frame_queue) < 5:
                frame_queue.append(frame)
            else:
                # drop oldest to keep fresh
                frame_queue.pop(0)
                frame_queue.append(frame)

        if delay > 0:
            time.sleep(delay)


def detect_loop():
    global latest_metadata, frame_id, fps_ema, last_time
    while True:
        frame = None
        with queue_lock:
            if frame_queue:
                frame = frame_queue.pop(0)
        if frame is None:
            time.sleep(0.02)
            continue

        h0, w0 = frame.shape[:2]
        now_ts = time.time()
        dt = now_ts - last_time
        if dt > 0:
            fps_inst = 1.0 / dt
            fps_ema = 0.9 * fps_ema + 0.1 * fps_inst if fps_ema > 0 else fps_inst
        last_time = now_ts

        # Không resize để tránh méo tỉ lệ; Ultralytics tự letterbox và trả bbox theo kích thước gốc
        results = model(frame, verbose=False, device=device, imgsz=INFER_SIZE[0])
        boxes_all = results[0].boxes.cpu()  # chuyển về CPU cho tracker
        xyxy = boxes_all.xyxy.numpy()
        scores = boxes_all.conf.numpy()
        classes = boxes_all.cls.numpy().astype(int)

        # Build detections
        detections = []
        for box, score, cls_id in zip(xyxy, scores, classes):
            if score < CONF_THRESHOLD:
                continue
            detections.append((box, float(score), cls_id))

        helmets = [d for d in detections if names[d[2]] == "helmet" and d[1] >= HELMET_MIN_CONF]
        plates = [d for d in detections if names[d[2]] == "licenseplate"]
        frame_id += 1

        # Tracking với DeepSORT: chỉ đưa motorcyclist
        mot_dets = [d for d in detections if names[d[2]] == "motorcyclist"]
        if len(mot_dets) == 0:
            tracks = []
        else:
            dets_for_sort = []
            for box, score, cls_id in mot_dets:
                x1, y1, x2, y2 = box
                dets_for_sort.append([[x1, y1, x2, y2], score, cls_id])

            try:
                tracks = tracker.update_tracks(dets_for_sort, frame=frame)
            except Exception as e:
                print("[tracker] update_tracks error:", e)
                tracks = []

        now = datetime.utcnow()
        annotated = frame.copy()
        metadata = []

        # Xử lý và vẽ motorcyclist (detection) + vi phạm
        vio_count = 0
        for box, score, cls_id in mot_dets:
            clamped = clamp_box(box, w0, h0)
            if clamped is None:
                continue
            x1, y1, x2, y2 = clamped

            # helmet check
            has_helmet = False
            for hbox, _, _ in helmets:
                hx1, hy1, hx2, hy2 = map(int, hbox)
                if x1 <= hx1 and x2 >= hx2 and y1 <= hy1 and y2 >= hy2:
                    has_helmet = True
                    break

            plate_crop = None
            # Ưu tiên biển số có tâm nằm trong bbox motorcyclist
            for pbox, _, _ in plates:
                pc = clamp_box(pbox, w0, h0)
                if pc is None:
                    continue
                px1, py1, px2, py2 = pc
                cx = (px1 + px2) / 2
                cy = (py1 + py2) / 2
                if x1 <= cx <= x2 and y1 <= cy <= y2:
                    plate_crop = frame[py1:py2, px1:px2].copy()
                    break

            moto_crop = frame[y1:y2, x1:x2].copy() if y2 > y1 and x2 > x1 else None

            plate_b64 = image_to_base64(plate_crop) if plate_crop is not None else None
            moto_b64 = image_to_base64(moto_crop) if moto_crop is not None else None

            # Nếu không đội mũ -> vi phạm: lưu DB và vẽ viền đỏ
            if not has_helmet:
                vio_count += 1
                tid_key = hash((x1, y1, x2, y2))
                last_ts = last_saved.get(tid_key)
                if last_ts is None or (now - last_ts) >= timedelta(seconds=SAVE_COOLDOWN_SEC):
                    save_queue.put({"moto": moto_b64, "plate": plate_b64})
                    last_saved[tid_key] = now

                cv2.rectangle(annotated, (x1, y1), (x2, y2), (0, 0, 255), 6)
                cv2.putText(
                    annotated,
                    "violation",
                    (x1, max(0, y1 - 5)),
                    cv2.FONT_HERSHEY_SIMPLEX,
                    1.2,
                    (0, 0, 255),
                    3,
                    cv2.LINE_AA,
                )
            else:
                # Có mũ: viền vàng nhạt
                cv2.rectangle(annotated, (x1, y1), (x2, y2), (0, 255, 255), 4)

            # Chỉ đẩy metadata khi có ảnh người (để panel hiển thị)
            if moto_b64:
                record = {
                    "track_id": hash((x1, y1, x2, y2)),
                    "bbox": [int(x1), int(y1), int(x2), int(y2)],
                    "score": float(score),
                    "motorcyclist_img": moto_b64,
                    "license_plate_img": plate_b64,
                    "helmet_detected": has_helmet,
                    "timestamp": now.isoformat() + "Z",
                }
                metadata.append(record)
                recent_violations.appendleft(record)

        # Vẽ thêm bbox cho helmet và licenseplate (để quan sát)
        for box, score, _ in helmets:
            hc = clamp_box(box, w0, h0)
            if hc is None:
                continue
            hx1, hy1, hx2, hy2 = hc
            cv2.rectangle(annotated, (hx1, hy1), (hx2, hy2), (0, 255, 0), 4)
            cv2.putText(
                annotated,
                f"helmet {score:.2f}",
                (hx1, max(0, hy1 - 5)),
                cv2.FONT_HERSHEY_SIMPLEX,
                1.0,
                (0, 255, 0),
                2,
                cv2.LINE_AA,
            )

        for box, score, _ in plates:
            pc = clamp_box(box, w0, h0)
            if pc is None:
                continue
            px1, py1, px2, py2 = pc
            cv2.rectangle(annotated, (px1, py1), (px2, py2), (255, 0, 0), 4)
            cv2.putText(
                annotated,
                f"plate {score:.2f}",
                (px1, max(0, py1 - 5)),
                cv2.FONT_HERSHEY_SIMPLEX,
                1.0,
                (255, 0, 0),
                2,
                cv2.LINE_AA,
            )

        # Overlay FPS
        if fps_ema > 0:
            cv2.putText(
                annotated,
                f"FPS: {fps_ema:.1f}",
                (10, 30),
                cv2.FONT_HERSHEY_SIMPLEX,
                1.0,
                (255, 255, 255),
                2,
                cv2.LINE_AA,
            )

        with latest_lock:
            latest_metadata = {
                "motorcyclists": list(recent_violations) if len(metadata) == 0 else metadata,
                "total_motorcyclists": len(recent_violations) if len(metadata) == 0 else len(metadata),
                "motorcyclist_detected": (len(recent_violations) > 0) or (len(metadata) > 0),
            }
            latest_metadata["_annotated_frame"] = annotated

        # debug log mỗi 2s
        if frame_id % 60 == 0:
            track_ids = [int(t.track_id) for t in tracks if t.is_confirmed()]
            print(
                f"[debug] frame {frame_id} det={len(detections)} mot={len(mot_dets)} "
                f"tracks={len(tracks)} ids={track_ids} vio={vio_count} meta={len(metadata)}"
            )


# =========================
# Flask endpoints
# =========================
@app.route("/health")
def health():
    return jsonify({"status": "ok", "rtsp": RTSP_URL})


def mjpeg_generator():
    while True:
        with latest_lock:
            annotated = latest_metadata.get("_annotated_frame")
            raw = latest_frame
        frame_to_show = annotated if annotated is not None else raw
        if frame_to_show is None:
            time.sleep(0.05)
            continue
        ok, buf = cv2.imencode(".jpg", frame_to_show)
        if not ok:
            time.sleep(0.01)
            continue
        frame = buf.tobytes()
        yield (
            b"--frame\r\n"
            b"Content-Type: image/jpeg\r\n\r\n" + frame + b"\r\n"
        )
        time.sleep(0.03)  # ~30 FPS max


@app.route("/stream")
def stream():
    return Response(mjpeg_generator(), mimetype="multipart/x-mixed-replace; boundary=frame")


@app.route("/last-results")
def last_results():
    with latest_lock:
        data = latest_metadata.copy()
        data.pop("_annotated_frame", None)
    # debug size for panel
    try:
        print(f"[last-results] motorcyclists={len(data.get('motorcyclists', []))}")
    except Exception:
        pass
    return jsonify(data)


@app.route("/detect-frame", methods=["POST"])
def detect_frame_api():
    if "image" not in request.files:
        return jsonify({"error": "No image file provided"}), 400
    file = request.files["image"]
    if file.filename == "":
        return jsonify({"error": "No selected file"}), 400
    img_bytes = file.read()
    if not img_bytes:
        return jsonify({"error": "Empty image file"}), 400
    nparr = np.frombuffer(img_bytes, np.uint8)
    frame = cv2.imdecode(nparr, cv2.IMREAD_COLOR)
    if frame is None:
        return jsonify({"error": "Failed to decode image"}), 400

    detections = detect_on_frame(frame)
    return jsonify(
        {
            "motorcyclists": detections,
            "total_motorcyclists": len(detections),
            "motorcyclist_detected": len(detections) > 0,
        }
    )


if __name__ == "__main__":
    threading.Thread(target=save_worker, daemon=True).start()
    threading.Thread(target=reader_loop, daemon=True).start()
    threading.Thread(target=detect_loop, daemon=True).start()
    app.run(host="0.0.0.0", port=5001, debug=False, threaded=True)
