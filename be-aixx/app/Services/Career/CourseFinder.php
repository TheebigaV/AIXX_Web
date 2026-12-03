<?php

namespace App\Services\Career;

use App\Models\InstitutionCourse;
use App\Models\Skill;
use App\Models\Training;
use Illuminate\Support\Collection;

/**
 * Finds courses that build a skill: AIXX courses tagged with it (training_skills) or,
 * failing that, whose name/description mentions it; plus published courses of approved institutions.
 */
class CourseFinder
{
    public function aixxCourses(Skill $skill, int $limit = 3): Collection
    {
        $tagged = $skill->trainings()->where('is_active', true)->limit($limit)->get();
        if ($tagged->isNotEmpty()) {
            return $tagged;
        }

        $term = '%' . str_replace(['%', '_'], ['\%', '\_'], $skill->name) . '%';

        return Training::where('is_active', true)
            ->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('description', 'like', $term))
            ->limit($limit)->get();
    }

    public function institutionCourses(Skill $skill, int $limit = 5): Collection
    {
        return InstitutionCourse::publiclyVisible()
            ->whereHas('skills', fn ($q) => $q->where('skills.id', $skill->id))
            ->with('institution:id,name,slug,city')
            ->orderBy('fees')
            ->limit($limit)->get();
    }

    public function presentTraining(Training $t): array
    {
        return ['type' => 'aixx_course', 'id' => $t->id, 'name' => $t->name, 'slug' => $t->slug, 'duration' => $t->duration, 'fee' => $t->domestic_fee];
    }
}
