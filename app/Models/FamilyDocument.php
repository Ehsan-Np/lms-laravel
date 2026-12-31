<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class FamilyDocument extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'family_id', 'student_id', 'uploaded_by', 'document_type', 'disk_path', 'original_name', 'mime_type', 'size_bytes', 'review_status', 'review_note', 'reviewed_by', 'reviewed_at'];

    protected $hidden = ['disk_path'];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer', 'review_note' => 'encrypted', 'reviewed_at' => 'datetime', 'retention_hold_until' => 'datetime'];
    }

    public function family()
    {
        return $this->belongsTo(Family::class);
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
