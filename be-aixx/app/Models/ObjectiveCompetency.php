<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ObjectiveCompetency extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['required_level' => 'integer', 'headcount_needed' => 'integer'];

    public function skill()
    {
        return $this->belongsTo(Skill::class);
    }

    public function department()
    {
        return $this->belongsTo(TenantDepartment::class, 'tenant_department_id');
    }

    public function present(): array
    {
        $this->loadMissing('skill', 'department:id,name');

        return [
            'id' => $this->id,
            'skill' => $this->skill?->present(),
            'department' => $this->department ? ['id' => $this->department->id, 'name' => $this->department->name] : null,
            'required_level' => $this->required_level,
            'headcount_needed' => $this->headcount_needed,
            'importance' => $this->importance,
            'source' => $this->source,
            'rationale' => $this->rationale,
        ];
    }
}
