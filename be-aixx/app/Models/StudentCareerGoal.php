<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StudentCareerGoal extends Model
{
    protected $table = 'student_career_goals';

    protected $guarded = ['id', 'student_id'];

    protected $casts = ['start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d', 'target_date' => 'date:Y-m-d', 'is_current' => 'boolean', 'is_primary' => 'boolean'];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function jobRole()
    {
        return $this->belongsTo(JobRole::class);
    }
}
