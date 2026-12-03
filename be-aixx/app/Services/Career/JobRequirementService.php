<?php

namespace App\Services\Career;

use App\Models\JobPosting;
use App\Models\Skill;

/** AI reads a job description and records the skills (with level and importance) it requires. */
class JobRequirementService
{
    public function __construct(protected CareerAi $ai)
    {
    }

    public function extract(JobPosting $job): bool
    {
        $data = $this->ai->json(CareerAi::KIND_JOB_REQUIREMENTS, "Job title: {$job->title}\nCompany: {$job->company_name}\n"
            . "Description:\n" . mb_substr($job->description, 0, 12000) . "\n"
            . 'Extract the skills this job requires (max 20; short, standard skill names), each with the proficiency level 1-5 '
            . 'and whether it is essential or desirable, plus a 1-2 sentence summary of the qualifications asked for. '
            . 'Only include what the description states or clearly implies.', [
                'type' => 'object',
                'properties' => [
                    'summary' => ['type' => 'string'],
                    'skills' => ['type' => 'array', 'items' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'category' => ['type' => 'string'],
                            'required_level' => ['type' => 'integer'],
                            'importance' => ['type' => 'string', 'enum' => ['essential', 'desirable']],
                        ],
                        'required' => ['name', 'required_level', 'importance'],
                    ]],
                ],
                'required' => ['summary', 'skills'],
            ], ['tenant_id' => $job->tenant_id]);

        if (!$data) {
            $job->update(['requirements_status' => 'failed']);

            return false;
        }

        $sync = [];
        foreach (array_slice($data['skills'] ?? [], 0, 20) as $s) {
            if (!empty($s['name'])) {
                $skill = Skill::findOrCreateByName($s['name'], $s['category'] ?? null, 'ai');
                $sync[$skill->id] = ['required_level' => max(1, min(5, (int) $s['required_level'])), 'importance' => ($s['importance'] ?? '') === 'desirable' ? 'desirable' : 'essential'];
            }
        }
        $job->skills()->sync($sync);
        $job->update(['requirements_status' => 'extracted', 'requirements_summary' => $data['summary'] ?? null]);

        return true;
    }
}
