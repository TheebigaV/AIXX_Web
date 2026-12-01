<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Extra certification attempts an admin granted a learner after the attempt limit was reached. */
class CertificationAttemptGrant extends Model
{
    protected $fillable = [
        'student_id',
        'training_id',
        'extra_attempts',
        'reason',
        'granted_by',
    ];

    protected $casts = [
        'extra_attempts' => 'integer',
    ];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function training()
    {
        return $this->belongsTo(Training::class);
    }
}
