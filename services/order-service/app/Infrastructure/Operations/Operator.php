<?php

declare(strict_types=1);

namespace App\Infrastructure\Operations;

use Illuminate\Foundation\Auth\User as Authenticatable;

/** @property string $username */
final class Operator extends Authenticatable
{
    protected $fillable = ['username', 'password'];

    protected $hidden = ['password', 'remember_token'];
}
