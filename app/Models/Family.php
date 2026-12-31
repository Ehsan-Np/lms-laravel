<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Family extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'title', 'created_by', 'registration_status', 'rejection_reason', 'reviewed_at', 'reviewed_by', 'organization_id'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime'];
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function guardians()
    {
        return $this->hasMany(FamilyGuardian::class);
    }

    public function students()
    {
        return $this->hasMany(Student::class);
    }

    public function documents()
    {
        return $this->hasMany(FamilyDocument::class);
    }

    public function appeals()
    {
        return $this->hasMany(FamilyAppeal::class);
    }

    public function changeRequests()
    {
        return $this->hasMany(FamilyChangeRequest::class);
    }
}
