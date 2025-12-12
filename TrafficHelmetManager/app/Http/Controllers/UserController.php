<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use App\Models\User;

/**
 * Controller quản lý người dùng: đăng nhập, đăng ký, cập nhật thông tin
 * Xử lý phân quyền admin và user
 */
class UserController extends Controller
{
    /**
     * Hiển thị trang đăng nhập cho admin
     */
    public function login()
    {
        $data = [
            'title' => 'Đăng nhập hệ thống'
        ];

        return view('admin.login', $data);
    }

    /**
     * Xử lý đăng nhập cho admin
     * Luồng: Validate dữ liệu -> Xác định loại đăng nhập (email/username) -> Xác thực -> Kiểm tra quyền admin -> Redirect
     */
    public function submitLogin(Request $request)
    {
        // Validate dữ liệu đầu vào: login và password đều bắt buộc
        $request->validate([
            'login' => 'required', // login có thể là email hoặc username
            'password' => 'required',
        ], [
            'login.required' => 'Vui lòng nhập email hoặc tên đăng nhập.',
            'password.required' => 'Vui lòng nhập mật khẩu.',
        ]);

        // Tự động xác định loại đăng nhập: email hay username
        // Sử dụng filter_var với FILTER_VALIDATE_EMAIL để kiểm tra
        $login_type = filter_var($request->input('login'), FILTER_VALIDATE_EMAIL) ? 'email' : 'username';

        // Tạo mảng credentials để xác thực
        $credentials = [
            $login_type => $request->input('login'),
            'password' => $request->input('password'),
        ];

        // Thử đăng nhập với credentials
        if (Auth::attempt($credentials)) {
            // Kiểm tra quyền: chỉ admin mới được vào trang quản trị
            if (auth()->user()->role == "admin") {
                // Redirect đến trang admin dashboard
                return redirect()->intended('/admin');
            } else {
                // Nếu không phải admin thì đăng xuất và báo lỗi
                Auth::logout();
                return redirect()->route('admin.login')->withErrors(['error' => 'Bạn không có quyền truy cập trang quản trị.']);
            }
        }

        // Đăng nhập thất bại: thông tin không đúng
        return redirect()->route('admin.login')->withErrors(['error' => 'Đăng nhập không thành công. Vui lòng kiểm tra lại thông tin.']);
    }

    /**
     * Xử lý đăng nhập cho user (người dùng thường)
     * Luồng: Validate -> Xác định loại đăng nhập -> Xác thực -> Kiểm tra quyền user -> Redirect hoặc trả JSON
     * Khác với submitLogin: trả về JSON nếu thất bại (dùng cho AJAX)
     */
    public function submitLoginUser(Request $request)
    {
        // Validate dữ liệu đầu vào
        $request->validate([
            'login' => 'required', // login có thể là email hoặc username
            'password' => 'required',
        ], [
            'login.required' => 'Vui lòng nhập email hoặc tên đăng nhập.',
            'password.required' => 'Vui lòng nhập mật khẩu.',
        ]);

        // Xác định loại đăng nhập: email hay username
        $login_type = filter_var($request->input('login'), FILTER_VALIDATE_EMAIL) ? 'email' : 'username';

        // Tạo credentials để xác thực
        $credentials = [
            $login_type => $request->input('login'),
            'password' => $request->input('password'),
        ];

        // Thử đăng nhập
        if (Auth::attempt($credentials)) {
            // Kiểm tra người dùng role == user (chỉ user mới được đăng nhập ở đây)
            if (auth()->user()->role == "user") {
                return redirect()->intended('/'); // Redirect về trang chủ
            } else {
                // Nếu là admin thì không cho đăng nhập ở đây
                Auth::logout();
                return redirect()->route('home.index')->withErrors(['error' => 'Bạn không có quyền truy cập trang này.']);
            }
        }

        // Trả về json response nếu đăng nhập không thành công (dùng cho AJAX request)
        return response()->json([
            'status' => false,
            'message' => 'Đăng nhập không thành công. Vui lòng kiểm tra lại thông tin.',
        ]);
    }

    /**
     * Xử lý đăng ký tài khoản mới cho user
     * Luồng: Validate dữ liệu -> Kiểm tra trùng lặp -> Tạo user mới -> Mã hóa mật khẩu -> Đăng nhập tự động -> Redirect
     */
    public function submitRegisterUser(Request $request)
    {   
        // Validate dữ liệu đăng ký với các rule:
        // - username: bắt buộc, tối đa 50 ký tự, không trùng
        // - email: bắt buộc, đúng định dạng email, không trùng
        // - password: bắt buộc, tối thiểu 4 ký tự, phải có xác nhận mật khẩu
        $request->validate([
            'username' => 'required|string|max:50|unique:users',
            'email' => 'required|email|max:255|unique:users',
            'password' => 'required|min:4|confirmed',
        ], [
            'username.required' => 'Vui lòng nhập tên đăng nhập.',
            'username.max' => 'Tên đăng nhập không được vượt quá 50 ký tự.',
            'username.unique' => 'Tên đăng nhập đã tồn tại.',
            
            'email.required' => 'Vui lòng nhập email.',
            'email.email' => 'Email không đúng định dạng.',
            'email.max' => 'Email không được vượt quá 255 ký tự.',
            'email.unique' => 'Email đã tồn tại.',
            
            'password.required' => 'Vui lòng nhập mật khẩu.',
            'password.min' => 'Mật khẩu phải có ít nhất 4 ký tự.',
            'password.confirmed' => 'Xác nhận mật khẩu không khớp.',
        ]);

        // Tạo người dùng mới với thông tin từ request
        $user = new User();
        $user->username = $request->username;
        $user->email = $request->email;
        // Mã hóa mật khẩu bằng bcrypt trước khi lưu vào database
        $user->password = bcrypt($request->password);
        $user->role = "user"; // Gán role là user (không phải admin)
        $user->save();

        // Tự động đăng nhập người dùng mới sau khi đăng ký thành công
        Auth::login($user);

        return redirect()->back()->with('success', 'Đăng ký tài khoản thành công.');
    }

    /**
     * Cập nhật thông tin người dùng (cho user thường)
     * Luồng: Lấy user hiện tại -> Validate -> Xử lý đổi mật khẩu (nếu có) -> Cập nhật -> Lưu
     */
    public function updateUser(Request $request)
    {
        // Lấy thông tin user đang đăng nhập
        $user = auth()->user();

        // Validate thông tin cơ bản: username và email
        // unique:users,username,{id} - cho phép trùng với chính user này nhưng không trùng với user khác
        $request->validate([
            'username' => 'required|string|max:50|unique:users,username,' . $user->id,
            'email' => 'required|email|max:255|unique:users,email,' . $user->id,
        ], [
            'username.required' => 'Vui lòng nhập tên đăng nhập.',
            'username.max' => 'Tên đăng nhập không được vượt quá 50 ký tự.',
            'username.unique' => 'Tên đăng nhập đã tồn tại.',
            
            'email.required' => 'Vui lòng nhập email.',
            'email.email' => 'Email không đúng định dạng.',
            'email.max' => 'Email không được vượt quá 255 ký tự.',
            'email.unique' => 'Email đã tồn tại.',
        ]);

        // Xử lý đổi mật khẩu: chỉ thực hiện nếu người dùng nhập mật khẩu mới
        // Có đổi mật khẩu và xác nhận mật khẩu mới cũ, hiện tại
        if ($request->filled('new_password')) {
            // Validate mật khẩu mới: phải có mật khẩu hiện tại, mật khẩu mới tối thiểu 4 ký tự, có xác nhận
            $request->validate([
                'current_password' => 'required',
                'new_password' => 'min:4|confirmed',
            ], [
                'current_password.required' => 'Vui lòng nhập mật khẩu hiện tại.',
                'new_password.min' => 'Mật khẩu mới phải có ít nhất 4 ký tự.',
                'new_password.confirmed' => 'Xác nhận mật khẩu không khớp.',
            ]);

            // Kiểm tra mật khẩu hiện tại có đúng không
            // Hash::check so sánh mật khẩu plain text với hash trong database
            if (!Hash::check($request->current_password, $user->password)) {
                return back()->withErrors(['current_password' => 'Mật khẩu hiện tại không đúng']);
            }
            // Mã hóa mật khẩu mới trước khi lưu
            $user->password = bcrypt($request->new_password);
        }

        // Cập nhật thông tin username và email
        $user->username = $request->username;
        $user->email = $request->email;
        $user->save();

        return redirect()->back()->with('success', 'Cập nhật thông tin thành công.');
    }

    /**
     * Hiển thị trang thông tin cá nhân của admin
     */
    public function profile()
    {
        $user = Auth::user();
        return view('admin.profile.index', compact('user'));
    }
    
    /**
     * Cập nhật thông tin cá nhân của admin
     * Tương tự updateUser nhưng dành cho admin
     */
    public function updateProfile(Request $request)
    {
        $user = auth()->user();

        // Validate với rule: current_password chỉ bắt buộc khi có new_password
        $request->validate([
            'username' => 'required|string|max:50|unique:users,username,' . $user->id,
            'email' => 'required|email|max:255|unique:users,email,' . $user->id,
            'current_password' => 'nullable|required_with:new_password|string',
            'new_password' => 'nullable|min:4|confirmed',
        ], [
            'username.required' => 'Vui lòng nhập tên đăng nhập.',
            'username.max' => 'Tên đăng nhập không được vượt quá 50 ký tự.',
            'username.unique' => 'Tên đăng nhập đã tồn tại.',
            
            'email.required' => 'Vui lòng nhập email.',
            'email.email' => 'Email không đúng định dạng.',
            'email.max' => 'Email không được vượt quá 255 ký tự.',
            'email.unique' => 'Email đã tồn tại.',
            
            'current_password.required_with' => 'Vui lòng nhập mật khẩu hiện tại.',
            
            'new_password.min' => 'Mật khẩu mới phải có ít nhất 4 ký tự.',
            'new_password.confirmed' => 'Xác nhận mật khẩu không khớp.',
        ]);

        // Cập nhật thông tin cơ bản
        $user->username = $request->username;
        $user->email = $request->email;

        // Xử lý đổi mật khẩu nếu có
        if ($request->filled('new_password')) {
            // Kiểm tra mật khẩu hiện tại
            if (!Hash::check($request->current_password, $user->password)) {
                return back()->withErrors(['current_password' => 'Mật khẩu hiện tại không đúng']);
            }
            // Mã hóa và lưu mật khẩu mới
            $user->password = bcrypt($request->new_password);
        }

        $user->save();

        return redirect()->back()->with('success', 'Cập nhật thông tin thành công.');
    }

    /**
     * Đăng xuất admin và redirect về trang đăng nhập
     */
    public function logout()
    {
        Auth::logout();
        return redirect()->route('admin.login');
    }

    /**
     * Đăng xuất user và redirect về trang chủ
     */
    public function logoutUser()
    {
        Auth::logout();
        return redirect()->route('home.index')->with('success', 'Đăng xuất thành công.');
    }
}
