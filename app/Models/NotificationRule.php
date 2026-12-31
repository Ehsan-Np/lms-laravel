<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationRule extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'event_key', 'audience', 'channels', 'enabled', 'sms_fallback', 'immediate', 'defer_minutes', 'title_template', 'body_template'];

    protected function casts(): array
    {
        return ['channels' => 'array', 'enabled' => 'boolean', 'sms_fallback' => 'boolean', 'immediate' => 'boolean', 'defer_minutes' => 'integer'];
    }
}
