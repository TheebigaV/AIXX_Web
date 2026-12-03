<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** A skill in the shared catalogue, used by profiles, job roles, job postings, courses and workforce plans. */
class Skill extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['is_active' => 'boolean'];

    /** Existing skill by case-insensitive name or slug, else a new one. */
    public static function findOrCreateByName(string $name, ?string $category = null, string $source = 'user'): self
    {
        $name = trim($name);
        $slug = Str::slug($name);
        $existing = static::where('slug', $slug)->orWhereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();

        return $existing ?? static::create(['name' => $name, 'slug' => $slug ?: Str::random(8), 'category' => $category, 'source' => $source]);
    }

    public function trainings()
    {
        return $this->belongsToMany(Training::class, 'training_skills')->withPivot('level');
    }

    public function institutionCourses()
    {
        return $this->belongsToMany(InstitutionCourse::class, 'institution_course_skills');
    }

    public function present(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'slug' => $this->slug, 'category' => $this->category];
    }
}
