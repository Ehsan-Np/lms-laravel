<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class FamilyGuardian extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'family_id', 'user_id', 'name', 'national_id', 'national_id_hash', 'phone', 'relationship', 'is_primary', 'is_deceased', 'can_reset_student_password', 'can_pay', 'can_view_financials', 'verification_status', 'verified_at'];

    protected $hidden = ['national_id', 'national_id_hash', 'phone', 'is_deceased'];

    protected function casts(): array
    {
        return ['national_id' => 'encrypted', 'is_primary' => 'boolean', 'is_deceased' => 'boolean', 'can_reset_student_password' => 'boolean', 'can_pay' => 'boolean', 'can_view_financials' => 'boolean', 'verified_at' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function family()
    {
        return $this->belongsTo(Family::class);
    }
}
