<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

/**
 * Controller xử lý trang dashboard của admin
 * Hiển thị tổng quan hệ thống, thống kê vi phạm
 */
class DashboardController extends Controller
{
    /**
     * Hiển thị trang dashboard chính của admin
     * Trang này thường hiển thị thống kê, biểu đồ về vi phạm
     */
    public function index(){
        return view('admin.dashboard.index');
    }
}
