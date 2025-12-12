@extends('Admin.layouts.app')
@section('title', 'Phát Hiện Vi Phạm')
@section('content')
<section class="content-header">
    <div class="container-fluid">
        <div class="row mb-2">
            <div class="col-sm-6">
                <h1>Xem Trực Tiếp</h1>
            </div>
            <div class="col-sm-6">
                <ol class="breadcrumb float-sm-right">
                    <li class="breadcrumb-item"><a href="{{ route('admin.dashboard') }}">Trang Chủ</a></li>
                    <li class="breadcrumb-item active">Xem Trực Tiếp</li>
                </ol>
            </div>
        </div>
    </div><!-- /.container-fluid -->
</section>

<!-- Main content -->
<section class="content">
    <div class="container-fluid">
        <!-- /.row -->
        <div class="row">
            <div class="col-8">
                <div class="card card-primary">
                    <div class="card-header font-weight-bold">  
                        CAMERA TRỰC TIẾP (RTSP → MJPEG)
                    </div>
                    <div class="card-body text-center">
                        <img id="liveStream" src="http://127.0.0.1:5001/stream" style="width: 100%;" alt="Live Stream">
                    </div>
                </div>
            </div>
            <div class="col-4">
                <div class="card card-secondary">
                    <div class="card-header font-weight-bold">  
                        DANH SÁCH VI PHẠM TRONG KHUNG HÌNH
                    </div>
                    <div class="card-body">
                        <div class="row" id="violationList">

                        </div>
                    </div>
                </div>
            </div>
        <!-- /.row -->
    </div><!-- /.container-fluid -->
</section>
<script>
    async function renderViolations(result) {

        console.log(result);

        const container = document.getElementById("violationList");
        container.innerHTML = ''; // Xóa cũ nếu có

        const getCurrentTime = () => {
            const now = new Date();
            const time = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
            const date = now.toLocaleDateString('vi-VN');
            return `${time} - ${date}`;
        }

        result.motorcyclists.forEach((item, index) => {

                const licensePlateHtml = (item.license_plate_img && item.license_plate_img !== false)
                    ? `<img src="${item.license_plate_img}" class="border" style="height: 150px; width: 150px;" alt="Biển số">`
                    : `<span class="text-muted"><em>Chưa xác định</em></span>`;

                const html = `
                    <div class="col-12 mb-3">
                        <div class="d-flex align-items-center border p-2 rounded shadow-sm">
                            <img src="${item.motorcyclist_img}" class="img-thumbnail mr-3" style="width: 200px; height: 300px;">
                            <div class="flex-grow-1">
                                <div class="mb-2">
                                    <span class="font-weight-bold">Biển số:</span><br>
                                    ${licensePlateHtml}
                                </div>
                                <div class="mb-2">
                                    <span class="font-weight-bold">Thời gian:</span><br>
                                    ${getCurrentTime()}
                                </div>
                                <span class="badge badge-danger">Không đội mũ</span>
                            </div>
                        </div>
                    </div>
                `;

            container.insertAdjacentHTML("beforeend", html);
        });
    }


    async function pollResults() {
        try {
            const response = await fetch('http://127.0.0.1:5001/last-results');
            const result = await response.json();
            if (result.motorcyclists && result.motorcyclists.length > 0) {
                renderViolations(result);
            } else {
                const container = document.getElementById("violationList");
                container.innerHTML = '<div class="col-12 text-muted"><em>Đang chờ detection...</em></div>';
            }
        } catch (error) {
            console.error('Lỗi khi lấy kết quả:', error);
        }
    }

    setInterval(pollResults, 1000);
    window.addEventListener('DOMContentLoaded', pollResults);
</script>

@endsection