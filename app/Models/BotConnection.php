<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BotConnection extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'user_id', 'platform', 'external_chat_id', 'status', 'connected_at', 'last_seen_at'];

    protected function casts(): array
    {
        return ['connected_at' => 'datetime', 'last_seen_at' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
