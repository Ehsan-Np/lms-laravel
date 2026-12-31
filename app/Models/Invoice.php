<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Invoice extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'student_id', 'number', 'title', 'amount_rial', 'paid_rial', 'due_date', 'status', 'metadata'];

    protected function casts(): array
    {
        return ['amount_rial' => 'integer', 'paid_rial' => 'integer', 'due_date' => 'date', 'metadata' => 'array'];
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }
}
