<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PasswordResetAudit extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $table = 'password_reset_audits';

    protected $fillable = ['id', 'organization_id', 'target_user_id', 'actor_id', 'actor_type', 'reason', 'occurred_at'];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }
}
