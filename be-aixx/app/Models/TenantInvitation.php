<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An organisation's invitation for a person (by email) to join as an employee or HR manager. */
class TenantInvitation extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['responded_at' => 'datetime'];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function department()
    {
        return $this->belongsTo(TenantDepartment::class, 'tenant_department_id');
    }

    public function present(): array
    {
        $this->loadMissing('tenant:id,name,slug,industry', 'department:id,name');

        return [
            'id' => $this->id,
            'organisation' => $this->tenant ? ['id' => $this->tenant->id, 'name' => $this->tenant->name, 'industry' => $this->tenant->industry] : null,
            'email' => $this->email,
            'full_name' => $this->full_name,
            'job_title' => $this->job_title,
            'role' => $this->role,
            'department' => $this->department ? ['id' => $this->department->id, 'name' => $this->department->name] : null,
            'status' => $this->status,
            'invited_at' => $this->created_at?->toIso8601String(),
            'responded_at' => $this->responded_at?->toIso8601String(),
        ];
    }
}
