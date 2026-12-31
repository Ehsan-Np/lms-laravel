<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Exam extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'created_by', 'title', 'instructions', 'subject_area', 'grade_level', 'academic_track', 'book_code', 'school_year', 'audience', 'opens_at', 'closes_at', 'duration_seconds', 'attempt_limit', 'shuffle_questions', 'shuffle_options', 'published', 'status', 'guest_access_enabled', 'guest_link_token', 'guest_link_hash', 'allow_back_navigation', 'allow_question_palette', 'allow_review_before_submit', 'allow_skip_unanswered', 'allow_answer_change', 'show_correct_answers_after_submit'];

    protected $hidden = ['guest_link_token', 'guest_link_hash'];

    protected function casts(): array
    {
        return ['audience' => 'array', 'opens_at' => 'datetime', 'closes_at' => 'datetime', 'duration_seconds' => 'integer', 'attempt_limit' => 'integer', 'shuffle_questions' => 'boolean', 'shuffle_options' => 'boolean', 'published' => 'boolean', 'guest_access_enabled' => 'boolean', 'guest_link_token' => 'encrypted', 'allow_back_navigation' => 'boolean', 'allow_question_palette' => 'boolean', 'allow_review_before_submit' => 'boolean', 'allow_skip_unanswered' => 'boolean', 'allow_answer_change' => 'boolean', 'show_correct_answers_after_submit' => 'boolean'];
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function questions()
    {
        return $this->hasMany(ExamQuestion::class)->orderBy('position');
    }

    public function attempts()
    {
        return $this->hasMany(ExamAttempt::class);
    }
}
