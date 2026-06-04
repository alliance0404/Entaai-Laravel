<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

class ChatMessage extends Model
{
    use HasFactory;

    protected $fillable = [
        'device_id',
        'agent_id',
        'role',
        'content',
        'metadata',
    ];

    protected $casts = [
        'metadata' => 'array',
    ];

    public function getContentAttribute($value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        if (!is_string($value)) {
            return (string) $value;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            // Backward compatibility for old plaintext rows.
            return $value;
        }
    }

    public function setContentAttribute($value): void
    {
        if ($value === null || $value === '') {
            $this->attributes['content'] = $value;
            return;
        }

        $text = (string) $value;
        $this->attributes['content'] = Crypt::encryptString($text);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }
}
