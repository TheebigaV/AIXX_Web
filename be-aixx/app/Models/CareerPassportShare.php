<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A revocable public link to a learner's Digital Career Passport. */
class CareerPassportShare extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['expires_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function isActive(): bool
    {
        return !$this->revoked_at && (!$this->expires_at || $this->expires_at->isFuture());
    }
}
