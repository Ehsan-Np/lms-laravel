<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'name', 'phone', 'phone_verified_at', 'national_id', 'national_id_hash', 'email', 'password', 'password_change_required', 'status', 'is_platform_admin', 'approved_at', 'approved_by'];

    protected $hidden = ['password', 'remember_token', 'national_id', 'national_id_hash'];

    protected function casts(): array
    {
        return ['id' => 'string', 'national_id' => 'encrypted', 'phone_verified_at' => 'datetime', 'approved_at' => 'datetime', 'password' => 'hashed', 'password_change_required' => 'boolean', 'is_platform_admin' => 'boolean'];
    }

    public function memberships()
    {
        return $this->hasMany(OrganizationMembership::class);
    }

    public function organizations()
    {
        return $this->belongsToMany(Organization::class, 'organization_memberships')->withPivot(['role_key', 'permissions', 'scope', 'status'])->withTimestamps();
    }

    public function botConnections()
    {
        return $this->hasMany(BotConnection::class);
    }

    public function conversations()
    {
        return $this->belongsToMany(Conversation::class, 'conversation_members')->withPivot(['member_role', 'last_read_at'])->withTimestamps();
    }

    public function students()
    {
        return $this->hasMany(Student::class, 'user_id');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
