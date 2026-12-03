<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/** A staff login for an institution (Sanctum tokens on the 'institution' guard). */
class InstitutionUser extends Authenticatable
{
    use HasApiTokens;

    protected $fillable = ['institution_id', 'name', 'email', 'password', 'role', 'last_login_at'];

    protected $hidden = ['password'];

    protected $casts = ['last_login_at' => 'datetime', 'password' => 'hashed'];

    public function institution()
    {
        return $this->belongsTo(Institution::class);
    }
}
