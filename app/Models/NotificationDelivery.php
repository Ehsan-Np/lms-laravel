<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationDelivery extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'notification_id', 'channel', 'provider', 'destination_hash', 'status', 'provider_message_id', 'error_message', 'attempts', 'sent_at', 'delivered_at'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'delivered_at' => 'datetime'];
    }

    public function notification()
    {
        return $this->belongsTo(LmsNotification::class, 'notification_id');
    }
}
