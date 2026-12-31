<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Message extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'conversation_id', 'sender_id', 'body', 'attachments', 'status', 'edited_at', 'deleted_at'];

    protected function casts(): array
    {
        return ['attachments' => 'array', 'edited_at' => 'datetime', 'deleted_at' => 'datetime'];
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }
}
