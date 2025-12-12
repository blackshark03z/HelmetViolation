<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Violation;

/**
 * Controller xử lý trang chủ công khai
 * Cho phép người dùng tìm kiếm và xem các vi phạm
 */
class HomeController extends Controller
{
    /**
     * Hiển thị trang chủ với danh sách vi phạm và bộ lọc tìm kiếm
     * Luồng: Nhận tham số tìm kiếm -> Xây dựng query -> Lọc dữ liệu -> Phân trang -> Trả về view
     */
    public function index(Request $request)
    {
        // Lấy các tham số tìm kiếm từ request (query string)
        $query = $request->input('query');  // Từ khóa tìm kiếm
        $status = $request->input('status');  // Trạng thái vi phạm
        $date = $request->input('violation_date');  // Ngày vi phạm

        // Bắt đầu query builder để lấy danh sách vi phạm
        $violations = Violation::query();

        // Áp dụng bộ lọc theo từ khóa: tìm trong biển số hoặc ID
        if ($query) {
            $violations->where(function ($q) use ($query) {
                $q->where('plate_number', 'like', "%$query%")  // Tìm trong biển số
                ->orWhere('id', 'like', "%$query%");  // Hoặc tìm trong ID
            });
        }

        // Áp dụng bộ lọc theo trạng thái
        if ($status) {
            $violations->where('status', $status);
        }

        // Áp dụng bộ lọc theo ngày vi phạm
        if ($date) {
            $violations->whereDate('violation_time', $date);
        }

        // Thực hiện query: sắp xếp mới nhất, phân trang 20 bản ghi/trang
        // withQueryString() giữ lại các tham số query trong URL khi chuyển trang
        $violations = $violations->latest()->paginate(20)->withQueryString();

        return view('web.index', compact('violations'));
    }
}
