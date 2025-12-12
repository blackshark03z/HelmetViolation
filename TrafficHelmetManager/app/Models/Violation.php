<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Model đại diện cho bảng violations (vi phạm không đội mũ bảo hiểm)
 * Lưu trữ thông tin: ảnh vi phạm, ảnh biển số, thời gian, trạng thái
 */
class Violation extends Model
{
    use HasFactory;

    // Tên bảng trong database
    protected $table = 'violations';

    // Các trường có thể được gán hàng loạt (mass assignment)
    protected $fillable = [
        'user_id',          // ID người dùng (nếu có liên kết)
        'plate_number',     // Số biển xe
        'plate_image',      // Ảnh biển số xe (base64)
        'image_url',        // Ảnh người vi phạm (base64)
        'violation_time',   // Thời gian vi phạm
        'status',           // Trạng thái (pending, processed, etc.)
    ];

    // Chuyển đổi kiểu dữ liệu: violation_time sẽ được tự động chuyển thành Carbon instance
    protected $casts = [
        'violation_time' => 'datetime',
    ];

    // Mối quan hệ với User: một vi phạm thuộc về một user (nếu có)
    // Sử dụng belongsTo vì violation có khóa ngoại user_id
    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
