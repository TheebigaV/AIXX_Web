<?php

namespace App\Models;

use App\Types;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Training extends Model
{
    use HasFactory, SoftDeletes, LogsActivity;

    protected $fillable = [
        'name',
        'slug',
        'type',
        'description',
        'duration',
        'sub_modules',
        'domestic_fee',
        'international_fee',
        'highlights',
        'is_active',
        'module_quiz_question_count',
        'module_quiz_pass_mark',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'module_quiz_question_count' => 'integer',
        'module_quiz_pass_mark' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $training): void {
            if (empty($training->slug)) {
                $training->slug = Str::slug($training->name);
            }
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('Training')
            ->logOnlyDirty()
            ->logFillable();
    }

    /**
     * @return MorphOne
     */
    public function image(): MorphOne
    {
        return $this->morphOne(Document::class, 'documentable')->where('type', Types::Image);
    }

    public function modules()
    {
        return $this->hasMany(TrainingModule::class)->orderBy('module_index');
    }

    public function certificateQuestions()
    {
        return $this->hasMany(CertificateQuestion::class);
    }

    public function learningPaths()
    {
        return $this->belongsToMany(LearningPath::class, 'learning_path_training')
            ->withPivot('sort_order')
            ->orderBy('learning_path_training.sort_order');
    }

    public function surveys()
    {
        return $this->hasMany(Survey::class);
    }

    public function profiles()
    {
        return $this->hasMany(CourseProfile::class);
    }

    public function blueprint()
    {
        return $this->hasOne(AssessmentBlueprint::class);
    }

    public function pathwayLevel()
    {
        return $this->hasOne(PathwayLevel::class);
    }

    /** Skills this course builds (career platform: used to recommend courses for skill gaps). */
    public function skills()
    {
        return $this->belongsToMany(Skill::class, 'training_skills')->withPivot('level')->withTimestamps();
    }
}
