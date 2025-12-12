<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use App\Models\Violation;

/**
 * Controller quản lý các vi phạm không đội mũ bảo hiểm
 * Xử lý các thao tác: xem danh sách, cập nhật, tìm kiếm, xóa vi phạm
 */
class ViolationController extends Controller
{
    /**
     * Hiển thị danh sách tất cả các vi phạm
     * Luồng: Lấy dữ liệu từ database -> Phân trang (10 bản ghi/trang) -> Trả về view
     */
    public function index(){
        // Lấy danh sách vi phạm sắp xếp theo thời gian mới nhất, phân trang 10 bản ghi/trang
        $violations = Violation::latest()->paginate(10);
        return view('admin.violations.index', compact('violations'));
    }

    /**
     * Cập nhật thông tin vi phạm (ví dụ: cập nhật biển số, trạng thái)
     * Luồng: Tìm vi phạm theo ID -> Xử lý dữ liệu -> Cập nhật -> Trả về JSON
     */
    public function update(Request $request, $id){
        // Tìm vi phạm theo ID, nếu không tìm thấy sẽ trả về lỗi 404
        $violation = Violation::findOrFail($id);
        
        // Xử lý trường hợp biển số xe rỗng: chuyển thành null thay vì chuỗi rỗng
        //Nếu plate_number không có giá trị hoặc rỗng thì gắn bằng null
        if (empty($request->plate_number)) {
            $request->merge(['plate_number' => null]);
        }
        
        // Cập nhật tất cả các trường được gửi lên từ request
        $violation->update($request->all());
        
        // Trả về json cập nhật thành công (dùng cho AJAX request)
        return response()->json([
            'status' => 'success',
            'message' => 'Cập nhật vi phạm thành công'
        ]);
    }

    /**
     * Tìm kiếm vi phạm với các bộ lọc: từ khóa, trạng thái, ngày vi phạm
     * Luồng: Nhận các tham số tìm kiếm -> Xây dựng query -> Lọc dữ liệu -> Trả về view
     */
    public function search(Request $request)
    {
        // Lấy các tham số tìm kiếm từ request
        $query = $request->input('query');  // Từ khóa tìm kiếm (biển số hoặc ID)
        $status = $request->input('status');  // Trạng thái vi phạm (pending, processed, etc.)
        $date = $request->input('violation_date');  // Ngày vi phạm

        // Kiểm tra xem có bất kỳ bộ lọc nào được áp dụng không
        $hasFilter = $query || $status || $date;

        // Mặc định là collection rỗng nếu không có bộ lọc
        $violations = collect(); // mặc định là collection rỗng

        // Chỉ thực hiện tìm kiếm nếu có ít nhất một bộ lọc
        if ($hasFilter) {
            $violationsQuery = Violation::query();

            // Tìm kiếm theo từ khóa: tìm trong biển số hoặc ID
            if ($query) {
                $violationsQuery->where(function ($q) use ($query) {
                    $q->where('plate_number', 'like', "%$query%")  // Tìm trong biển số
                        ->orWhere('id', 'like', "%$query%");  // Hoặc tìm trong ID
                });
            }

            // Lọc theo trạng thái vi phạm
            if ($status) {
                $violationsQuery->where('status', $status);
            }

            // Lọc theo ngày vi phạm (chỉ so sánh phần ngày, bỏ qua giờ)
            if ($date) {
                $violationsQuery->whereDate('violation_time', $date);
            }
            
            // Thực hiện query, sắp xếp mới nhất trước, phân trang 10 bản ghi
            // withQueryString() giữ lại các tham số query trong URL khi phân trang
            $violations = $violationsQuery->latest()->paginate(10)->withQueryString();
        }

        return view('admin.violations.search', compact('violations', 'hasFilter'));
    }

    /**
     * Hiển thị trang xem trực tiếp camera để phát hiện vi phạm real-time
     */
    public function live(){
        return view('admin.violations.live');
    }

    /**
     * Hiển thị trang upload ảnh để phát hiện vi phạm từ file
     */
    public function create(){
        return view('admin.violations.create');
    }

    /**
     * Xóa một vi phạm khỏi database
     * Luồng: Tìm vi phạm theo ID -> Xóa -> Trả về JSON
     */
    public function delete($id){
        // Tìm và xóa vi phạm, nếu không tìm thấy sẽ trả về lỗi 404
        Violation::findOrFail($id)->delete();
        
        // Trả về json xóa thành công (dùng cho AJAX request)
        return response()->json([
            'status' => 'success',
            'message' => 'Xóa vi phạm thành công'
        ]);
    }
}
