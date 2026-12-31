<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RosterChangeItem extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'batch_id', 'organization_id', 'student_id', 'operation', 'before_enrollments',
        'before_grade', 'after_grade', 'applied_enrollment_id',
    ];

    protected $hidden = ['organization_id', 'student_id', 'before_enrollments', 'before_grade', 'after_grade', 'applied_enrollment_id'];

    protected function casts(): array
    {
        return ['before_enrollments' => 'array'];
    }
}
