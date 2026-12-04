<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

final class User extends Authenticatable
{
    protected $fillable = ['email', 'email_verified_at'];
    protected $casts = ['email_verified_at' => 'datetime'];
}
