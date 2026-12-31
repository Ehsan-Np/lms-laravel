<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class NutritionOrder extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'menu_id', 'student_id', 'placed_by', 'status', 'updated_by'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Nutrition reservation records cannot be deleted.'));
    }

    public function menu()
    {
        return $this->belongsTo(NutritionMenu::class, 'menu_id');
    }

    public function student()
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function placer()
    {
        return $this->belongsTo(User::class, 'placed_by');
    }
}
