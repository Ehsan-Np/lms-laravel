<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Reminder extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'series_id', 'organization_id', 'created_by', 'student_id', 'title', 'body', 'remind_at', 'recurrence', 'recurrence_until', 'status', 'channels', 'sent_at'];

    protected function casts(): array
    {
        return ['remind_at' => 'datetime', 'recurrence_until' => 'date', 'sent_at' => 'datetime', 'channels' => 'array'];
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }
}
