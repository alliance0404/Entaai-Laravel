<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeviceProduct extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'description',
        'price',
        'discount_percent',
        'pre_order_starts_at',
        'pre_order_duration_minutes',
        'pre_order_offer_days',
        'image_url',
        'images',
        'stock',
    ];

    protected $casts = [
        'images' => 'array',
        'price' => 'float',
        'discount_percent' => 'float',
        'pre_order_starts_at' => 'datetime',
        'pre_order_duration_minutes' => 'integer',
        'pre_order_offer_days' => 'integer',
    ];

    public function preRegistrations(): HasMany
    {
        return $this->hasMany(DeviceProductPreRegistration::class, 'device_product_id');
    }
}
