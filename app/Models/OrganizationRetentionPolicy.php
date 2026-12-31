<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrganizationRetentionPolicy extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'organization_id', 'family_documents_days', 'deleted_messages_days',
        'approved_for_permanent_deletion', 'updated_by', 'approved_at',
    ];

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    protected function casts(): array
    {
        return [
            'family_documents_days' => 'integer',
            'deleted_messages_days' => 'integer',
            'approved_for_permanent_deletion' => 'boolean',
            'approved_at' => 'datetime',
        ];
    }
}
