<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DisciplineVisibilityPolicy extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'role_visibility', 'field_visibility', 'role_categories', 'updated_by'];

    protected function casts(): array
    {
        return ['role_visibility' => 'array', 'field_visibility' => 'array', 'role_categories' => 'array'];
    }
}
