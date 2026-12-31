<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FamilyChangeRequest extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'family_id', 'submitted_by', 'reason', 'proposed_changes', 'status', 'review_note', 'reviewed_by', 'reviewed_at'];

    protected function casts(): array
    {
        return ['reason' => 'encrypted', 'proposed_changes' => 'encrypted:array', 'review_note' => 'encrypted', 'reviewed_at' => 'datetime'];
    }

    public function family()
    {
        return $this->belongsTo(Family::class);
    }

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
