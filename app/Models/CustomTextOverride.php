<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomTextOverride extends Model
{
    protected $fillable = ['scope_key', 'locale', 'source_hash', 'source_text', 'replacement_text', 'updated_by'];
}
