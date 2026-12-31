<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class OrganizationMembership extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'user_id', 'role_key', 'permissions', 'scope', 'status', 'starts_at', 'ends_at'];

    protected function casts(): array
    {
        return ['permissions' => 'array', 'scope' => 'array', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    public function scopeActiveAt(Builder $query, $at = null): Builder
    {
        $at ??= now();

        return $query->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $at))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $at));
    }

    public function hasPermission(string $permission): bool
    {
        return (($this->permissions ?? [])[$permission] ?? false) === true;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }
}
