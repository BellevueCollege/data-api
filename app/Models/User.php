<?php
namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable {

    protected $guard = 'admin';
    protected $fillable = [
        'azure_id',
        'name',
        'email',
    ];
}
