<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExamAttempt extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'exam_id', 'student_id', 'attempt_number', 'started_at', 'deadline_at', 'submitted_at', 'status', 'score', 'question_order', 'option_order', 'guest_first_name', 'guest_last_name', 'guest_identity_hash', 'guest_attempt_token_hash', 'current_question_index', 'review_mode'];

    protected $hidden = ['guest_identity_hash', 'guest_attempt_token_hash'];

    protected function casts(): array
    {
        return ['started_at' => 'immutable_datetime', 'deadline_at' => 'immutable_datetime', 'submitted_at' => 'immutable_datetime', 'question_order' => 'array', 'option_order' => 'array', 'current_question_index' => 'integer', 'review_mode' => 'boolean', 'score' => 'decimal:2'];
    }

    public function exam()
    {
        return $this->belongsTo(Exam::class);
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function answers()
    {
        return $this->hasMany(ExamAnswer::class, 'attempt_id');
    }
}
