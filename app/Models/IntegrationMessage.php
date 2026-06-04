<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

class IntegrationMessage extends Model
{
    use HasFactory;

    protected $fillable = [
        'device_id',
        'provider',
        'direction',
        'external_id',
        'from',
        'to',
        'payload',
    ];

    protected $casts = [
        'payload' => 'array',
    ];

    public function getPayloadAttribute($value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        $decoded = null;
        if (is_array($value)) {
            $decoded = $value;
        } elseif (is_string($value)) {
            $parsed = json_decode($value, true);
            if (is_array($parsed)) {
                $decoded = $parsed;
            }
        }

        if (!is_array($decoded)) {
            return null;
        }

        $encrypted = $decoded['__enc'] ?? null;
        if (!is_string($encrypted) || trim($encrypted) === '') {
            // Backward compatibility for old plaintext JSON payload rows.
            return $decoded;
        }

        try {
            $plain = Crypt::decryptString($encrypted);
        } catch (DecryptException) {
            return $decoded;
        }

        $payload = json_decode($plain, true);
        return is_array($payload) ? $payload : null;
    }

    public function setPayloadAttribute($value): void
    {
        if ($value === null || $value === '') {
            $this->attributes['payload'] = null;
            return;
        }

        $payload = $value;
        if (is_string($payload)) {
            $parsed = json_decode($payload, true);
            $payload = is_array($parsed) ? $parsed : ['text' => $payload];
        } elseif (!is_array($payload)) {
            $payload = ['value' => $payload];
        }

        $this->attributes['payload'] = json_encode(
            ['__enc' => Crypt::encryptString(json_encode($payload, JSON_UNESCAPED_UNICODE))],
            JSON_UNESCAPED_UNICODE
        );
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
