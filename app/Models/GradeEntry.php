<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GradeEntry extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'assessment_id', 'student_id', 'score', 'mark_status', 'teacher_note', 'entered_by'];

    protected function casts(): array
    {
        return ['score' => 'decimal:2'];
    }

    public function assessment()
    {
        return $this->belongsTo(GradeAssessment::class, 'assessment_id');
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }
}
