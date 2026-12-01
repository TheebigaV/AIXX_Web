<?php

namespace App\Services\ModuleCreator;

use App\Models\ContentDraft;
use App\Models\KnowledgeCheck;
use App\Models\ModuleContent;

/**
 * Applies a released content draft to the live module: lesson fields into module_contents,
 * or knowledge checks replaced by position (as the admin content editor does).
 * Scenario images already uploaded are kept for scenarios at the same position.
 */
class ContentPublisher
{
    public const LESSON_FIELDS = ['objectives', 'terminology', 'cards', 'scenarios', 'summary', 'competency_area', 'operational_boundary', 'study_time', 'assessment_approach'];

    public function apply(ContentDraft $draft): void
    {
        $draft->kind === 'knowledge_checks' ? $this->applyChecks($draft) : $this->applyLesson($draft);
    }

    /** The live content this draft would replace, for side-by-side review. */
    public function current(ContentDraft $draft): ?array
    {
        if ($draft->kind === 'knowledge_checks') {
            $checks = KnowledgeCheck::where('training_module_id', $draft->training_module_id)->where('lang', $draft->lang)->orderBy('sort_order')->get();

            return $checks->isEmpty() ? null : ['knowledge_checks' => $checks->map(fn ($c) => ['question' => $c->question, 'suggested_answer' => $c->suggested_answer])->all()];
        }

        $content = ModuleContent::where('training_module_id', $draft->training_module_id)->where('lang', $draft->lang)->first();

        return $content ? $content->only(self::LESSON_FIELDS) : null;
    }

    protected function applyLesson(ContentDraft $draft): void
    {
        $payload = $draft->payload;
        $existing = ModuleContent::where('training_module_id', $draft->training_module_id)->where('lang', $draft->lang)->first();
        $images = collect($existing?->scenarios ?? [])->pluck('image_url')->all();

        $values = collect($payload)->only(self::LESSON_FIELDS)->all();
        if (isset($values['cards'])) {
            $values['cards'] = collect($values['cards'])->map(fn ($c) => ['heading' => $c['heading'] ?? null, 'body' => $c['body'], 'type' => $c['type'] ?? 'text'])->all();
        }
        if (isset($values['scenarios'])) {
            $values['scenarios'] = collect($values['scenarios'])->values()->map(fn ($s, $i) => [
                'title' => $s['title'] ?? 'Scenario ' . ($i + 1),
                'description' => $s['description'] ?? '',
                'image_url' => $s['image_url'] ?? ($images[$i] ?? null),
            ])->all();
        }
        $values['effective_date'] = now()->toDateString();

        ModuleContent::updateOrCreate(['training_module_id' => $draft->training_module_id, 'lang' => $draft->lang], $values);
    }

    protected function applyChecks(ContentDraft $draft): void
    {
        $checks = array_values($draft->payload['knowledge_checks'] ?? []);
        foreach ($checks as $i => $kc) {
            KnowledgeCheck::updateOrCreate(
                ['training_module_id' => $draft->training_module_id, 'lang' => $draft->lang, 'sort_order' => $i + 1],
                ['question' => $kc['question'], 'suggested_answer' => $kc['suggested_answer']]
            );
        }
        KnowledgeCheck::where('training_module_id', $draft->training_module_id)->where('lang', $draft->lang)
            ->where('sort_order', '>', count($checks))->delete();
    }
}
