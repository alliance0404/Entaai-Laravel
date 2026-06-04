<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KioskRelease extends Model
{
    use HasFactory;

    protected $fillable = [
        'package',
        'channel',
        'version_code',
        'version_name',
        'apk_filename',
        'apk_relative_path',
        'sha256',
        'file_size',
        'created_by',
    ];

    protected $casts = [
        'version_code' => 'integer',
        'file_size' => 'integer',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

