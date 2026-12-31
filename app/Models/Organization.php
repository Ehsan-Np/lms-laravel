<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Organization extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'name', 'slug', 'type', 'domain', 'branding', 'status', 'settings'];

    protected function casts(): array
    {
        return ['branding' => 'array', 'settings' => 'array'];
    }

    public function memberships()
    {
        return $this->hasMany(OrganizationMembership::class);
    }

    public function students()
    {
        return $this->hasMany(Student::class);
    }

    public function integrations()
    {
        return $this->hasMany(OrganizationIntegration::class);
    }
}
