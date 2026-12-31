<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Classroom extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'academic_year', 'grade', 'field_of_study', 'section_name', 'status'];

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function enrollments()
    {
        return $this->hasMany(StudentEnrollment::class);
    }

    public function students()
    {
        return $this->belongsToMany(Student::class, 'student_enrollments')->withPivot(['id', 'academic_year', 'grade', 'class_name', 'status', 'starts_on', 'ends_on'])->withTimestamps();
    }

    public function teachers()
    {
        return $this->belongsToMany(User::class, 'classroom_teachers')->withTimestamps();
    }
}
