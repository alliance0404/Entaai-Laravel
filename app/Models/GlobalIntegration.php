<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GlobalIntegration extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'description',
        'collection_path',
        'collection_filename',
        'missing_variables',
    ];

    protected $casts = [
        'missing_variables' => 'array',
    ];
}
