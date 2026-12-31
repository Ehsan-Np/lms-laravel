<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExamQuestionAsset extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'uploaded_by', 'exam_id', 'storage_path', 'original_name', 'mime_type', 'size_bytes', 'sha256'];

    protected $hidden = ['storage_path', 'sha256'];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }

    public function exam()
    {
        return $this->belongsTo(Exam::class);
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
