'use client';

import React, { useState } from 'react';
import Link from 'next/link';
import {
  Button, Card, CourseModulePicker, Field, Loading, ModuleCreatorShell, Notice, inputClass, money, useCapabilities,
} from '@/components/module-creator/ui';
import { Bank, ContentDraft, GenerationRun, PERMISSIONS, errorMessage, moduleCreator } from '@/lib/moduleCreator';

type Kind = 'questions' | 'lesson' | 'knowledge_checks';

export default function ModuleCreatorGeneratePage() {
  const { caps, can, error: capsError } = useCapabilities();
  const [trainingId, setTrainingId] = useState<number | null>(null);
  const [moduleId, setModuleId] = useState<number | null>(null);
  const [kind, setKind] = useState<Kind>('questions');
  const [bank, setBank] = useState<Bank>('module');
  const [count, setCount] = useState(10);
  const [customMix, setCustomMix] = useState(false);
  const [mix, setMix] = useState({ easy: 3, medium: 5, hard: 2 });
  const [lang, setLang] = useState('en');
  const [sourceText, setSourceText] = useState('');
  const [instructions, setInstructions] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [run, setRun] = useState<GenerationRun | null>(null);
  const [draft, setDraft] = useState<ContentDraft | null>(null);

  const max = caps?.max_questions_per_run ?? 20;
  const mixTotal = mix.easy + mix.medium + mix.hard;

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!moduleId) return;
    setBusy(true);
    setError(null);
    setRun(null);
    setDraft(null);
    try {
      if (kind === 'questions') {
        const created = await moduleCreator.generateQuestions(moduleId, {
          count,
          bank,
          difficulty: customMix ? mix : undefined,
          instructions: instructions || undefined,
        });
        setRun(created.status === 'completed' || created.status === 'failed' ? await moduleCreator.run(created.id) : created);
      } else {
        const result = await moduleCreator.generateContent(moduleId, {
          kind,
          lang,
          count: kind === 'knowledge_checks' ? count : undefined,
          source_text: sourceText || undefined,
          instructions: instructions || undefined,
        });
        setRun(await moduleCreator.run(result.run.id));
        setDraft(result.draft);
      }
    } catch (err) {
      setError(errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  if (!caps && !capsError) return <ModuleCreatorShell title="Module Creator"><Loading /></ModuleCreatorShell>;

  return (
    <ModuleCreatorShell
      title="Module Creator"
      subtitle="Draft questions, lesson content and knowledge checks with AI from a module's own curriculum. Everything stays in draft until two SMEs, the ECS and content release approve it."
    >
      {capsError && <Notice tone="error">{capsError}</Notice>}
      {caps && !can(PERMISSIONS.generate) && (
        <Notice tone="warning">You need the Curriculum Developer role (ai-generate permission) to generate drafts. You can still open the review screens if you are a reviewer.</Notice>
      )}

      <form onSubmit={submit} className="space-y-6">
        <Card title="1. Choose the module">
          <CourseModulePicker
            trainingId={trainingId}
            moduleId={moduleId}
            onChange={(t, m) => { setTrainingId(t); setModuleId(m); }}
          />
        </Card>

        <Card title="2. What should the AI draft?">
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-3" role="radiogroup" aria-label="Draft type">
            {([
              ['questions', 'Multiple-choice questions', 'With explanations for every option, difficulty, competency tag and curriculum references.'],
              ['lesson', 'Lesson content', 'Objectives, lesson cards, terminology, scenarios and summary.'],
              ['knowledge_checks', 'Knowledge checks', 'Open questions with model answers for the Check step.'],
            ] as [Kind, string, string][]).map(([value, label, hint]) => (
              <button
                type="button"
                key={value}
                role="radio"
                aria-checked={kind === value}
                onClick={() => setKind(value)}
                className={`text-left border rounded-lg p-4 transition ${kind === value ? 'border-brand-500 ring-1 ring-brand-500 bg-brand-50/50' : 'border-slate-200 hover:border-slate-300'}`}
              >
                <span className="block font-semibold text-slate-800">{label}</span>
                <span className="block text-xs text-slate-500 mt-1">{hint}</span>
              </button>
            ))}
          </div>

          <div className="grid grid-cols-1 md:grid-cols-3 gap-4 mt-5">
            {kind === 'questions' && (
              <Field label="Question bank" hint="Certification questions go to the separate final-exam bank.">
                <select className={inputClass} value={bank} onChange={(e) => setBank(e.target.value as Bank)}>
                  <option value="module">Module quiz bank</option>
                  <option value="certification">Certification exam bank</option>
                </select>
              </Field>
            )}
            {kind !== 'lesson' && (
              <Field label={kind === 'questions' ? 'Number of questions' : 'Number of checks'} hint={kind === 'questions' ? `1 to ${max} per run` : '1 to 10'}>
                <input
                  type="number"
                  min={1}
                  max={kind === 'questions' ? max : 10}
                  className={inputClass}
                  value={count}
                  onChange={(e) => setCount(Math.max(1, Number(e.target.value)))}
                />
              </Field>
            )}
            {kind !== 'questions' && (
              <Field label="Language" hint="ISO code, e.g. en, ta, si">
                <input className={inputClass} value={lang} onChange={(e) => setLang(e.target.value.trim())} />
              </Field>
            )}
          </div>

          {kind === 'questions' && (
            <div className="mt-4">
              <label className="inline-flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" checked={customMix} onChange={(e) => setCustomMix(e.target.checked)} />
                Set the difficulty mix myself (default ≈30% easy, 50% medium, 20% hard)
              </label>
              {customMix && (
                <div className="grid grid-cols-3 gap-3 mt-3 max-w-md">
                  {(['easy', 'medium', 'hard'] as const).map((d) => (
                    <Field key={d} label={d[0].toUpperCase() + d.slice(1)}>
                      <input type="number" min={0} className={inputClass} value={mix[d]} onChange={(e) => setMix({ ...mix, [d]: Math.max(0, Number(e.target.value)) })} />
                    </Field>
                  ))}
                  {mixTotal !== count && <p className="col-span-3 text-xs text-red-600">The mix adds up to {mixTotal}; it must equal {count}.</p>}
                </div>
              )}
            </div>
          )}

          {kind !== 'questions' && (
            <div className="mt-4">
              <Field label="Source text (optional)" hint="Paste the approved curriculum text for this module. The AI uses only this and the module's existing material. Required for a module with no content yet.">
                <textarea className={inputClass} rows={6} value={sourceText} onChange={(e) => setSourceText(e.target.value)} />
              </Field>
            </div>
          )}

          <div className="mt-4">
            <Field label="Instructions for the AI (optional)" hint="e.g. focus on objectives 3–5, avoid numerical calculations.">
              <textarea className={inputClass} rows={2} value={instructions} onChange={(e) => setInstructions(e.target.value)} maxLength={2000} />
            </Field>
          </div>
        </Card>

        <div className="flex flex-wrap items-center gap-3">
          <Button
            type="submit"
            busy={busy}
            disabled={!moduleId || !can(PERMISSIONS.generate) || (kind === 'questions' && customMix && mixTotal !== count)}
          >
            {busy ? 'Generating… this can take a minute' : 'Generate drafts'}
          </Button>
          <span className="text-xs text-slate-500">The call uses the default AI provider and is recorded with its token cost.</span>
        </div>
      </form>

      {error && <Notice tone="error">{error}</Notice>}

      {run && (
        <Card title={`Run #${run.id}`}>
          {run.status === 'failed' && <Notice tone="error">Generation failed: {run.error}</Notice>}
          {(run.status === 'queued' || run.status === 'running') && (
            <Notice>The run is {run.status}. It continues in the background; check <Link className="underline" href="/admin/module-creator/runs">AI runs</Link>.</Notice>
          )}
          {run.status === 'completed' && (
            <Notice tone="success">
              {run.kind === 'module_mcqs'
                ? `${run.created_count} draft question${run.created_count === 1 ? '' : 's'} created and waiting for SME level 1 review.`
                : 'A content draft was created and is waiting for SME level 1 review.'}
            </Notice>
          )}
          <dl className="grid grid-cols-2 md:grid-cols-4 gap-4 text-sm mt-4">
            <div><dt className="text-slate-500">Provider</dt><dd className="font-semibold">{run.provider} · {run.model}</dd></div>
            <div><dt className="text-slate-500">Tokens (in / out)</dt><dd className="font-semibold">{run.input_tokens} / {run.output_tokens}</dd></div>
            <div><dt className="text-slate-500">Cost</dt><dd className="font-semibold">{money(run.cost_usd)}</dd></div>
            <div><dt className="text-slate-500">Rejected by validation</dt><dd className="font-semibold">{run.rejected_count}</dd></div>
          </dl>

          {!!run.rejected_items?.length && (
            <details className="mt-4">
              <summary className="cursor-pointer text-sm font-semibold text-slate-700">Why items were rejected</summary>
              <ul className="mt-2 space-y-2 text-sm">
                {run.rejected_items.map((r) => (
                  <li key={r.index} className="bg-slate-50 rounded p-2">
                    <span className="font-semibold">#{r.index}</span> {r.question && <span className="text-slate-600">“{r.question}”</span>}
                    <ul className="list-disc pl-5 text-red-700">{r.reasons.map((x) => <li key={x}>{x}</li>)}</ul>
                  </li>
                ))}
              </ul>
            </details>
          )}

          <div className="flex flex-wrap gap-3 mt-5">
            {!!run.questions?.length && (
              <Link href={`/admin/module-creator/review?run_id=${run.id}`} className="text-sm font-semibold text-brand-700 underline">
                Review the {run.questions.length} new question{run.questions.length === 1 ? '' : 's'}
              </Link>
            )}
            {(draft || run.content_drafts?.[0]) && (
              <Link href={`/admin/module-creator/content/${draft?.id ?? run.content_drafts?.[0].id}`} className="text-sm font-semibold text-brand-700 underline">
                Open the content draft
              </Link>
            )}
          </div>
        </Card>
      )}
    </ModuleCreatorShell>
  );
}
