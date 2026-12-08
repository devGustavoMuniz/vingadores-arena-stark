<?php

namespace App\Notifications\Models;

use Illuminate\Database\Eloquent\Model;

class UserNotification extends Model
{
    protected $table = 'user_notifications';

    protected $fillable = ['user_id', 'type', 'title', 'body', 'reference', 'correlation_id', 'read_at'];

    protected $casts = ['read_at' => 'datetime'];
}
