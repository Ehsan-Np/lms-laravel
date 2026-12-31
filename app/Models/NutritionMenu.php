<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class NutritionMenu extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'title', 'description', 'service_at', 'order_closes_at', 'capacity', 'status', 'created_by'];

    protected function casts(): array
    {
        return ['service_at' => 'datetime', 'order_closes_at' => 'datetime', 'capacity' => 'integer'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Nutrition menus are retained; cancel them instead of deleting them.'));
    }

    public function orders()
    {
        return $this->hasMany(NutritionOrder::class, 'menu_id');
    }
}
