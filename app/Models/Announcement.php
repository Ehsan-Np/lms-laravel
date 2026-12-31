<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Announcement extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'author_id', 'title', 'body', 'audience', 'channels', 'status', 'scheduled_at', 'published_at'];

    protected function casts(): array
    {
        return ['audience' => 'array', 'channels' => 'array', 'scheduled_at' => 'datetime', 'published_at' => 'datetime'];
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }
}
