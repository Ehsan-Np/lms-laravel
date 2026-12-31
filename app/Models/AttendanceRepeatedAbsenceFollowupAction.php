<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceRepeatedAbsenceFollowupAction extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'id', 'organization_id', 'followup_id', 'actor_user_id', 'assigned_to_membership_id',
        'action_key', 'from_status', 'to_status', 'contact_method', 'encrypted_detail', 'created_at',
    ];

    protected function casts(): array
    {
        return ['encrypted_detail' => 'encrypted', 'created_at' => 'datetime'];
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
