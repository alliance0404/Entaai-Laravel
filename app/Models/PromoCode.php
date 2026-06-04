<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromoCode extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'plan_id',
        'balance_override_sar',
        'max_uses',
        'uses_count',
        'is_active',
        'expires_at',
        'redeemed_by_user_id',
        'redeemed_at',
    ];

    protected $casts = [
        'balance_override_sar' => 'decimal:2',
        'is_active' => 'boolean',
        'expires_at' => 'datetime',
        'redeemed_at' => 'datetime',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function redeemedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'redeemed_by_user_id');
    }
}
