<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrainingPlanItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['start_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d'];

    public function plan()
    {
        return $this->belongsTo(TrainingPlan::class, 'training_plan_id');
    }

    public function employee()
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function skill()
    {
        return $this->belongsTo(Skill::class);
    }

    public function training()
    {
        return $this->belongsTo(Training::class);
    }

    public function institutionCourse()
    {
        return $this->belongsTo(InstitutionCourse::class);
    }
}
