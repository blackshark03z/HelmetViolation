<?php

use App\Http\Controllers\UserController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ViolationController;
use App\Http\Controllers\HomeController;
use Illuminate\Support\Facades\Route;

// ============================================
// ROUTES CÔNG KHAI (Không cần đăng nhập)
// ============================================

// Trang chủ: hiển thị danh sách vi phạm công khai với bộ lọc tìm kiếm
Route::get('/', [HomeController::class, 'index'])->name('home.index');

// ============================================
// ROUTES ĐĂNG NHẬP/ĐĂNG KÝ
// ============================================

// Đăng nhập admin: GET hiển thị form, POST xử lý đăng nhập
Route::get('/admin/login', [UserController::class, 'login'])->name('admin.login');
Route::post('/admin/login', [UserController::class, 'submitLogin'])->name('admin.login.submit');
Route::get('/admin/logout', [UserController::class, 'logout'])->name('admin.logout');

// Đăng nhập/đăng ký user: các route cho người dùng thường
Route::post('/login-user', [UserController::class, 'submitLoginUser'])->name('user.login');
Route::post('/register-user', [UserController::class, 'submitRegisterUser'])->name('user.register');
Route::get('logout-user', [UserController::class, 'logoutUser'])->name('user.logout');
Route::put('/doi-thong-tin', [UserController::class, 'updateUser'])->name('user.update');

// ============================================
// ROUTES ADMIN (Yêu cầu đăng nhập)
// ============================================
// Tất cả routes trong group này đều có:
// - Middleware 'auth': yêu cầu phải đăng nhập
// - Prefix 'admin': URL sẽ bắt đầu bằng /admin
//Tạo các route admin có middedleware là auth
Route::middleware(['auth'])->prefix('admin')->group(function () {
    // Trang dashboard chính của admin
    Route::get('/', [DashboardController::class, 'index'])->name('admin.dashboard');

    // Xem trực tiếp camera để phát hiện vi phạm real-time
    Route::get('/xem-truc-tiep', [ViolationController::class, 'live'])->name('admin.violations.live');

    // Upload ảnh để phát hiện vi phạm từ file
    Route::get('/tai-len', [ViolationController::class, 'create'])->name('admin.violations.create');

    // Quản lý vi phạm: xem danh sách, cập nhật, xóa, tìm kiếm
    Route::get('/vi-pham', [ViolationController::class, 'index'])->name('admin.violations.index');
    Route::put('/vi-pham/{id}', [ViolationController::class, 'update'])->name('admin.violations.update');
    Route::get('/vi-pham/xoa/{id}', [ViolationController::class, 'delete'])->name('admin.violations.delete');
    Route::get('/tra-cuu', [ViolationController::class, 'search'])->name('admin.violations.search');

    // Quản lý thông tin cá nhân admin
    Route::get('/doi-thong-tin', [UserController::class, 'profile'])->name('admin.profile.index');
    Route::put('/doi-thong-tin', [UserController::class, 'updateProfile'])->name('admin.profile.update');
});