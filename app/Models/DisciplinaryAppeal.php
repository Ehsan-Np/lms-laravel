<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class DisciplinaryAppeal extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'organization_id', 'record_id', 'appellant_id', 'reason', 'status',
        'resolution', 'resolved_by', 'resolved_at',
    ];

    protected function casts(): array
    {
        return ['reason' => 'encrypted', 'resolution' => 'encrypted', 'resolved_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (DisciplinaryAppeal $appeal) {
            if ($appeal->getOriginal('status') !== 'pending' || ! in_array($appeal->status, ['accepted', 'rejected'], true)) {
                throw new LogicException('A disciplinary appeal can only be resolved once.');
            }
        });
        static::deleting(fn () => throw new LogicException('Disciplinary appeal records cannot be deleted.'));
    }

    public function record()
    {
        return $this->belongsTo(DisciplinaryRecord::class, 'record_id');
    }

    public function appellant()
    {
        return $this->belongsTo(User::class, 'appellant_id');
    }

    public function resolver()
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
