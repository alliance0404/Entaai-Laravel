<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserVoiceClone extends Model
{
    protected $fillable = [
        'user_id',
        'voice_id',
        'name',
    ];
}

