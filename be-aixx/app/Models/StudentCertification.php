<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/** A qualification held by a learner: self-declared, or verified by the issuing institution / admin. */
class StudentCertification extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['issued_at' => 'date:Y-m-d', 'expires_at' => 'date:Y-m-d', 'verified_at' => 'datetime'];

    public function institutionCourse()
    {
        return $this->belongsTo(InstitutionCourse::class);
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'issuer' => $this->issuer,
            'issued_at' => $this->issued_at?->toDateString(),
            'expires_at' => $this->expires_at?->toDateString(),
            'credential_id' => $this->credential_id,
            'credential_url' => $this->credential_url,
            'file_url' => $this->file_path ? Storage::disk('public')->url($this->file_path) : null,
            'verification_status' => $this->verification_status,
            'verified_by' => $this->verified_by,
            'verified_at' => $this->verified_at?->toIso8601String(),
            'institution_course_id' => $this->institution_course_id,
        ];
    }
}
