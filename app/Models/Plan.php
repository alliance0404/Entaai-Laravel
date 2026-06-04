<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'description',
        'price',
        'is_enterprise',
        'margin_profit_percent',
        'yearly_discount_percent',
        'balance_sar',
        'recharge_price_sar',
        'max_agents',
        'features',
        'allowed_integrations',
        'integration_costs',
        'is_free',
        'is_default',
        'is_active',
    ];

    protected $casts = [
        'features' => 'array',
        'allowed_integrations' => 'array',
        'integration_costs' => 'array',
        'is_free' => 'boolean',
        'is_enterprise' => 'boolean',
        'is_default' => 'boolean',
        'is_active' => 'boolean',
        'margin_profit_percent' => 'float',
        'yearly_discount_percent' => 'float',
        'recharge_price_sar' => 'float',
    ];

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }
}
