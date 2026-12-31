<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExamAnswer extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'attempt_id', 'question_id', 'answer', 'saved_at', 'points_awarded', 'feedback'];

    protected function casts(): array
    {
        return ['answer' => 'array', 'saved_at' => 'datetime', 'points_awarded' => 'decimal:2'];
    }

    public function question()
    {
        return $this->belongsTo(ExamQuestion::class);
    }

    public function attempt()
    {
        return $this->belongsTo(ExamAttempt::class, 'attempt_id');
    }
}
