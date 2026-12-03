<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A learner's skill and self-assessed or earned level (1 awareness .. 5 expert). */
class StudentSkill extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['level' => 'integer', 'years' => 'float'];

    public function skill()
    {
        return $this->belongsTo(Skill::class);
    }

    public function present(): array
    {
        return ['id' => $this->id, 'skill' => $this->skill?->present(), 'level' => $this->level, 'years' => $this->years, 'source' => $this->source];
    }
}
