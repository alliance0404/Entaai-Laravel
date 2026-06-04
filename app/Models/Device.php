<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Device extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'name',
        'platform',
        'device_identifier',
        'embed_token',
        'current_auth_token',
        'learning_mode',
        'behavior_learning_mode',
        'owner_enabled',
        'admin_enabled',
        'default_agent_id',
        'last_seen_at',
    ];

    protected $casts = [
        'last_seen_at' => 'datetime',
        'learning_mode' => 'boolean',
        'behavior_learning_mode' => 'boolean',
        'owner_enabled' => 'boolean',
        'admin_enabled' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function agents(): HasMany
    {
        return $this->hasMany(Agent::class);
    }

    public function defaultAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'default_agent_id');
    }

    public function chatMessages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }

    public function integrations(): HasMany
    {
        return $this->hasMany(DeviceIntegration::class);
    }

    public function integrationMessages(): HasMany
    {
        return $this->hasMany(IntegrationMessage::class);
    }
}
