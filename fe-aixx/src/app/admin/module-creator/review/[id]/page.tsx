'use client';

import React, { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { useParams, useRouter } from 'next/navigation';
import QuestionEditor, { QuestionEdits } from '@/components/module-creator/QuestionEditor';
import {
  Button, Card, Loading, ModuleCreatorShell, Notice, ReviewActions, ReviewTrail, StageSteps, StatusBadge,
} from '@/components/module-creator/ui';
import { ReviewQuestion, errorMessage, moduleCreator } from '@/lib/moduleCreator';

export default function QuestionReviewPage() {
  const { id } = useParams<{ id: string }>();
  const router = useRouter();
  const [q, setQ] = useState<ReviewQuestion | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [mode, setMode] = useState<'view' | 'edit' | 'new_version'>('view');
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    try {
      setQ(await moduleCreator.question(Number(id)));
    } catch (e) {
      setError(errorMessage(e));
    }
  }, [id]);
  useEffect(() => { load(); }, [load]);

  const act = async (action: 'approve' | 'reject' | 'request_regeneration' | 'publish' | 'archive', comment: string) => {
    if (!q) return;
    if (action === 'publish' && !confirm('Publish this question? Learners will see it immediately.')) return;
    setBusy(true);
    setError(null);
    setMessage(null);
    try {
      if (action === 'publish') await moduleCreator.publishQuestion(q.id, comment || undefined);
      else if (action === 'archive') await moduleCreator.archiveQuestion(q.id, comment);
      else {
        const res = await moduleCreator.reviewQuestion(q.id, action, comment || undefined);
        if (action === 'request_regeneration') {
          const run = res.regeneration_run;
          setMessage(run.status === 'failed' ? `Regeneration failed: ${run.error}` : run.status === 'completed' ? 'The AI rewrote the question. Review restarts at SME level 1.' : 'Regeneration is running in the background.');
        }
      }
      if (action !== 'request_regeneration') setMessage('Saved.');
      await load();
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const save = async (edits: QuestionEdits) => {
    if (!q) return;
    setBusy(true);
    setError(null);
    try {
      if (mode === 'new_version') {
        const copy = await moduleCreator.newVersion(q.id, edits as unknown as Record<string, unknown>);
        router.push(`/admin/module-creator/review/${copy.id}`);
        return;
      }
      setQ(await moduleCreator.editQuestion(q.id, edits as unknown as Record<string, unknown>));
      setMode('view');
      setMessage('Changes saved. Review restarts at SME level 1.');
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  if (!q) return <ModuleCreatorShell title="Question">{error ? <Notice tone="error">{error}</Notice> : <Loading />}</ModuleCreatorShell>;

  return (
    <ModuleCreatorShell title={`Question #${q.id}${q.version > 1 ? ` · version ${q.version}` : ''}`}>
      <div className="flex flex-wrap items-center gap-3">
        <Link href="/admin/module-creator/review" className="text-sm text-brand-700 underline">← Back to review queue</Link>
        <StatusBadge status={q.status} />
        <StageSteps stage={q.review_stage} status={q.status} />
      </div>

      {error && <Notice tone="error">{error}</Notice>}
      {message && <Notice tone="success">{message}</Notice>}
      {q.open_version_id && (
        <Notice>A new version of this question is in review: <Link className="underline" href={`/admin/module-creator/review/${q.open_version_id}`}>open question #{q.open_version_id}</Link>. This version stays live until it is published.</Notice>
      )}
      {q.supersedes_id && (
        <Notice>This is version {q.version}. When published it replaces <Link className="underline" href={`/admin/module-creator/review/${q.supersedes_id}`}>question #{q.supersedes_id}</Link>.</Notice>
      )}

      <div className="grid grid-cols-1 xl:grid-cols-3 gap-6">
        <div className="xl:col-span-2 space-y-6">
          <Card
            title={q.module ? `Module ${q.module.module_index}: ${q.module.title}` : 'Question'}
            actions={mode === 'view' && (
              <div className="flex gap-2">
                {q.allowed_actions.includes('edit') && <Button variant="secondary" onClick={() => setMode('edit')}>Edit</Button>}
                {q.allowed_actions.includes('new_version') && <Button variant="secondary" onClick={() => setMode('new_version')}>Create new version</Button>}
              </div>
            )}
          >
            {mode !== 'view' ? (
              <>
                {mode === 'new_version' && <Notice>Your changes become version {q.version + 1}. It goes through SME 1, SME 2, ECS and release; this version stays live until then.</Notice>}
                <div className="mt-4">
                  <QuestionEditor question={q} busy={busy} saveLabel={mode === 'new_version' ? 'Create version for review' : 'Save changes'} onSave={save} onCancel={() => setMode('view')} />
                </div>
              </>
            ) : (
              <div className="space-y-5">
                <p className="text-base font-semibold text-slate-800 dark:text-white/90">{q.question}</p>
                <ul className="space-y-2">
                  {Object.entries(q.options).map(([letter, text]) => {
                    const correct = letter === q.correct_answer;
                    return (
                      <li key={letter} className={`p-3 rounded-lg border ${correct ? 'border-emerald-300 bg-emerald-50' : 'border-slate-200'}`}>
                        <div className="flex gap-2">
                          <span className="font-bold text-slate-500">{letter}</span>
                          <span className="text-slate-800">{text}</span>
                          {correct && <span className="ml-auto text-xs font-semibold text-emerald-700">Correct</span>}
                        </div>
                        {q.option_explanations?.[letter]
                          ? <p className="text-sm text-slate-600 mt-1 pl-5">{q.option_explanations[letter]}</p>
                          : <p className="text-xs text-amber-700 mt-1 pl-5">No explanation for this option yet.</p>}
                      </li>
                    );
                  })}
                </ul>
                <div>
                  <h3 className="text-sm font-semibold text-slate-700">Explanation</h3>
                  <p className="text-sm text-slate-600">{q.explanation ?? '—'}</p>
                </div>
                <dl className="grid grid-cols-2 md:grid-cols-4 gap-4 text-sm">
                  <div><dt className="text-slate-500">Bank</dt><dd className="font-semibold">{q.bank === 'certification' ? 'Certification' : 'Module quiz'}</dd></div>
                  <div><dt className="text-slate-500">Difficulty</dt><dd className="font-semibold">{q.difficulty ?? '—'}</dd></div>
                  <div><dt className="text-slate-500">Competency</dt><dd className="font-semibold">{q.competency_tag ?? '—'}</dd></div>
                  <div><dt className="text-slate-500">Source</dt><dd className="font-semibold">{q.source === 'ai' ? `AI (run #${q.ai_generation_run_id})` : q.source}</dd></div>
                </dl>
                <div>
                  <h3 className="text-sm font-semibold text-slate-700">References</h3>
                  {q.references.length ? (
                    <ul className="list-disc pl-5 text-sm text-slate-600">
                      {q.references.map((r, i) => (
                        <li key={i}>
                          {r.url ? <a className="underline" href={r.url} target="_blank" rel="noreferrer">{r.title}</a> : r.title}
                          {r.section && ` — ${r.section}`}
                        </li>
                      ))}
                    </ul>
                  ) : <p className="text-xs text-amber-700">No references yet.</p>}
                </div>
              </div>
            )}
          </Card>
        </div>

        <div className="space-y-6">
          <Card title="Review">
            <ReviewActions allowed={q.allowed_actions} busy={busy} onAction={act} />
          </Card>
          <Card title="Review trail"><ReviewTrail trail={q.review_trail ?? []} /></Card>
          {!!q.history?.length && (
            <Card title="Versions">
              <ul className="text-sm space-y-1">
                {q.history.map((h) => (
                  <li key={h.id}><Link className="underline" href={`/admin/module-creator/review/${h.id}`}>Version {h.version}</Link> <StatusBadge status={h.status} /></li>
                ))}
              </ul>
            </Card>
          )}
        </div>
      </div>
    </ModuleCreatorShell>
  );
}
