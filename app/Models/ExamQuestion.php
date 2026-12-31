<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExamQuestion extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'exam_id', 'type', 'prompt', 'options', 'answer_key', 'points', 'position', 'metadata'];

    protected $hidden = ['answer_key'];

    protected function casts(): array
    {
        return ['options' => 'array', 'metadata' => 'array', 'points' => 'decimal:2'];
    }
}
