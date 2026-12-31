<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrganizationIntegration extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'provider', 'credentials', 'settings', 'enabled', 'last_tested_at', 'last_test_status'];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'settings' => 'array', 'enabled' => 'boolean', 'last_tested_at' => 'datetime'];
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }
}
