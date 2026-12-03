<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class Student extends Authenticatable
{
    use HasFactory, Notifiable, HasApiTokens;

    protected $fillable = [
        'uuid',
        'registration_id',
        'full_name',
        'email',
        'password',
        'last_login_at',
        'gender',
        'company_name',
        'academic_institution',
        'phone',
        'country',
        'passed',
        'test_score',
        'passed_at',
        'enrolled_courses',
        'otp_code',
        'otp_expires_at',
        'email_verified_at',
        'preferences',
        'tenant_id',
        'department',
        'headline',
        'summary',
        'location',
        'employment_status',
        'job_title',
        'tenant_role',
        'tenant_department_id',
    ];

    protected $hidden = [
        'password',
        'otp_code',
    ];

    protected $casts = [
        'last_login_at' => 'datetime',
        'enrolled_courses' => 'array',
        'otp_expires_at' => 'datetime',
        'email_verified_at' => 'datetime',
        'preferences' => 'array',
        'passed_at' => 'datetime',
    ];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function ambassador()
    {
        return $this->hasOne(Ambassador::class);
    }

    public function aiksSnapshots()
    {
        return $this->hasMany(AiksSnapshot::class)->orderByDesc('id');
    }

    public function certificateAttempts()
    {
        return $this->hasMany(CertificateAttempt::class);
    }

    public function roadmap()
    {
        return $this->hasOne(StudentRoadmap::class);
    }

    public function educations()
    {
        return $this->hasMany(StudentEducation::class)->orderByDesc('is_current')->orderByDesc('end_date');
    }

    public function experiences()
    {
        return $this->hasMany(StudentExperience::class)->orderByDesc('is_current')->orderByDesc('start_date');
    }

    public function studentSkills()
    {
        return $this->hasMany(StudentSkill::class)->with('skill');
    }

    public function certifications()
    {
        return $this->hasMany(StudentCertification::class)->orderByDesc('issued_at');
    }

    public function careerGoals()
    {
        return $this->hasMany(StudentCareerGoal::class)->orderByDesc('is_primary');
    }

    public function careerRoadmaps()
    {
        return $this->hasMany(CareerRoadmap::class);
    }

    public function savedJobs()
    {
        return $this->belongsToMany(JobPosting::class, 'saved_jobs')->withTimestamps();
    }

    public function tenantDepartment()
    {
        return $this->belongsTo(TenantDepartment::class);
    }

    public function isHrManager(): bool
    {
        return $this->tenant_id !== null && $this->tenant_role === 'hr_manager';
    }
}
