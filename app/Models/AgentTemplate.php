<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgentTemplate extends Model
{
    protected $fillable = [
        'name',
        'description',
        'services',
        'image_url',
        'template_config',
    ];

    protected $casts = [
        'services' => 'array',
        'template_config' => 'array',
    ];
}
