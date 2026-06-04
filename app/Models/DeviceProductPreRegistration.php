<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceProductPreRegistration extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'device_product_id',
        'locked_unit_price',
        'currency',
        'is_converted',
        'converted_at',
    ];

    protected $casts = [
        'locked_unit_price' => 'float',
        'is_converted' => 'boolean',
        'converted_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(DeviceProduct::class, 'device_product_id');
    }
}
