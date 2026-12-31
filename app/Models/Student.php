<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Student extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'family_id', 'user_id', 'student_number', 'national_id', 'national_id_hash', 'first_name', 'last_name', 'birth_date', 'gender', 'grade', 'health_profile', 'insurance_profile', 'support_profile', 'registration_status', 'approved_at', 'approved_by'];

    protected $hidden = ['national_id', 'national_id_hash', 'health_profile', 'insurance_profile', 'support_profile'];

    protected function casts(): array
    {
        return ['national_id' => 'encrypted', 'birth_date' => 'date', 'health_profile' => 'encrypted:array', 'insurance_profile' => 'encrypted:array', 'support_profile' => 'encrypted:array', 'approved_at' => 'datetime'];
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function family()
    {
        return $this->belongsTo(Family::class);
    }

    public function account()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function enrollments()
    {
        return $this->hasMany(StudentEnrollment::class);
    }

    public function assignmentSubmissions()
    {
        return $this->hasMany(AssignmentSubmission::class);
    }

    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }
}
