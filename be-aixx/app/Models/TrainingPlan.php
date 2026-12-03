<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Who in the organisation should be trained in what, and by when, to meet an objective. */
class TrainingPlan extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['approved_at' => 'datetime'];

    public function objective()
    {
        return $this->belongsTo(OrganisationObjective::class, 'organisation_objective_id');
    }

    public function items()
    {
        return $this->hasMany(TrainingPlanItem::class);
    }
}
