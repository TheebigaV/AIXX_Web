<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A future business goal (e.g. "launch e-commerce in 2 years") and the competencies it needs. */
class OrganisationObjective extends Model
{
    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['target_date' => 'date:Y-m-d'];

    public function competencies()
    {
        return $this->hasMany(ObjectiveCompetency::class);
    }

    public function plans()
    {
        return $this->hasMany(TrainingPlan::class);
    }
}
