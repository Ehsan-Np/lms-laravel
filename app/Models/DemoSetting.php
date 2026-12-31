<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DemoSetting extends Model
{
    protected $primaryKey = 'setting_key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['setting_key', 'setting_value', 'updated_by'];

    protected function casts(): array
    {
        return ['setting_value' => 'array'];
    }
}
