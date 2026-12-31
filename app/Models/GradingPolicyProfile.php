<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GradingPolicyProfile extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $hidden = ['source_document_path'];

    protected $fillable = [
        'id', 'organization_id', 'academic_year', 'policy_code', 'version', 'name', 'school_level', 'grade',
        'academic_track', 'subject_type', 'components', 'score_scale', 'precision_digits', 'rounding_increment', 'rounding_mode',
        'passing_threshold', 'status', 'profile_origin', 'verification_status', 'valid_from', 'valid_until', 'subject_catalog',
        'regulation_reference', 'regulation_version', 'regulation_source', 'source_document_sha256', 'source_document_path', 'source_document_name', 'source_document_mime', 'source_document_size', 'verification_note', 'rejection_reason', 'verified_by', 'verified_at', 'created_by',
    ];

    protected function casts(): array
    {
        return ['version' => 'integer', 'components' => 'array', 'subject_catalog' => 'array', 'valid_from' => 'date:Y-m-d', 'valid_until' => 'date:Y-m-d', 'verified_at' => 'datetime', 'score_scale' => 'decimal:2', 'precision_digits' => 'integer', 'rounding_increment' => 'decimal:3', 'rounding_mode' => 'string', 'passing_threshold' => 'decimal:2'];
    }
}
