'use client';

import React, { Suspense, useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { useSearchParams } from 'next/navigation';
import {
  Button, Card, CourseModulePicker, Field, Loading, ModuleCreatorShell, Notice, StageSteps, StatusBadge, inputClass, useCapabilities,
} from '@/components/module-creator/ui';
import { Paginated, PERMISSIONS, ReviewQuestion, errorMessage, moduleCreator } from '@/lib/moduleCreator';

function ReviewQueue() {
  const params = useSearchParams();
  const { can } = useCapabilities();
  const [trainingId, setTrainingId] = useState<number | null>(null);
  const [moduleId, setModuleId] = useState<number | null>(null);
  const [status, setStatus] = useState('draft,in_review,approved');
  const [stage, setStage] = useState('');
  const [bank, setBank] = useState('');
  const [mine, setMine] = useState(true);
  const [page, setPage] = useState(1);
  const runId = params.get('run_id');

  const [data, setData] = useState<Paginated<ReviewQuestion> | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [selected, setSelected] = useState<Set<number>>(new Set());
  const [comment, setComment] = useState('');
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      setData(await moduleCreator.questions({
        training_id: trainingId, module_id: moduleId, status, stage, bank, mine: mine ? 1 : undefined, run_id: runId, page,
      }));
      setSelected(new Set());
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setLoading(false);
    }
  }, [trainingId, moduleId, status, stage, bank, mine, runId, page]);

  useEffect(() => { load(); }, [load]);

  const toggle = (id: number) => {
    const next = new Set(selected);
    if (next.has(id)) next.delete(id); else next.add(id);
    setSelected(next);
  };
  const selectable = (data?.data ?? []).filter((q) => q.allowed_actions.includes('approve') || q.allowed_actions.includes('reject'));
  const allSelected = selectable.length > 0 && selectable.every((q) => selected.has(q.id));

  const bulk = async (decision: 'approve' | 'reject') => {
    if (decision === 'reject' && !comment.trim()) { alert('Give a reason for rejecting.'); return; }
    setBusy(true);
    setMessage(null);
    try {
      const res = await moduleCreator.bulkReview([...selected], decision, comment.trim() || undefined);
      const failures = res.results.filter((r) => !r.ok);
      setMessage(`${res.processed} ${decision === 'approve' ? 'approved' : 'rejected'}.` + (failures.length ? ` ${failures.length} skipped: ${failures.map((f) => `#${f.id} ${f.message}`).join('; ')}` : ''));
      setComment('');
      await load();
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const publishModule = async () => {
    if (!moduleId || !confirm('Publish every approved question in this module? Learners will see them immediately.')) return;
    setBusy(true);
    try {
      const res = await moduleCreator.publishApproved(moduleId);
      setMessage(`${res.published_count} question(s) published.`);
      await load();
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <ModuleCreatorShell title="Question review" subtitle="Tick the questions you have checked, then approve or reject them together, or open one to edit it, compare explanations and see its review trail.">
      <Card title="Filters">
        <div className="space-y-4">
          <CourseModulePicker allowAllModules trainingId={trainingId} moduleId={moduleId} onChange={(t, m) => { setTrainingId(t); setModuleId(m); setPage(1); }} />
          <div className="grid grid-cols-1 md:grid-cols-4 gap-4">
            <Field label="Status">
              <select className={inputClass} value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}>
                <option value="draft,in_review,approved">Still in review</option>
                <option value="draft">Draft (SME 1)</option>
                <option value="in_review">In review (SME 2 / ECS)</option>
                <option value="approved">Approved, awaiting release</option>
                <option value="rejected">Rejected</option>
                <option value="published">Published</option>
                <option value="archived">Archived</option>
              </select>
            </Field>
            <Field label="Stage">
              <select className={inputClass} value={stage} onChange={(e) => { setStage(e.target.value); setPage(1); }}>
                <option value="">Any</option>
                <option value="sme1">SME level 1</option>
                <option value="sme2">SME level 2</option>
                <option value="ecs">ECS</option>
                <option value="release">Release</option>
              </select>
            </Field>
            <Field label="Bank">
              <select className={inputClass} value={bank} onChange={(e) => { setBank(e.target.value); setPage(1); }}>
                <option value="">Both</option>
                <option value="module">Module quiz</option>
                <option value="certification">Certification</option>
              </select>
            </Field>
            <label className="flex items-end gap-2 text-sm text-slate-700 pb-2">
              <input type="checkbox" checked={mine} onChange={(e) => { setMine(e.target.checked); setPage(1); }} />
              Only questions waiting for me
            </label>
          </div>
          {runId && <Notice>Showing questions from AI run #{runId}. <Link className="underline" href="/admin/module-creator/review">Show all</Link></Notice>}
        </div>
      </Card>

      {error && <Notice tone="error">{error}</Notice>}
      {message && <Notice tone="success">{message}</Notice>}

      <Card
        title={data ? `${data.total} question${data.total === 1 ? '' : 's'}` : 'Questions'}
        actions={moduleId && can(PERMISSIONS.publish) ? <Button variant="secondary" busy={busy} onClick={publishModule}>Publish all approved in module</Button> : undefined}
      >
        {selected.size > 0 && (
          <div className="mb-4 p-3 rounded-lg bg-slate-50 border border-slate-200 space-y-2">
            <div className="text-sm font-semibold">{selected.size} selected</div>
            <textarea className={inputClass} rows={2} placeholder="Comment (required to reject)" value={comment} onChange={(e) => setComment(e.target.value)} />
            <div className="flex gap-2">
              <Button variant="success" busy={busy} onClick={() => bulk('approve')}>Approve selected</Button>
              <Button variant="danger" busy={busy} onClick={() => bulk('reject')}>Reject selected</Button>
            </div>
          </div>
        )}

        {loading ? <Loading /> : !data?.data.length ? (
          <p className="text-sm text-slate-500 py-6 text-center">Nothing to review with these filters.</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="text-left text-slate-500 border-b border-slate-200">
                  <th className="py-2 pr-2 w-8">
                    <input
                      type="checkbox"
                      aria-label="Select all reviewable questions"
                      checked={allSelected}
                      onChange={() => setSelected(allSelected ? new Set() : new Set(selectable.map((q) => q.id)))}
                    />
                  </th>
                  <th className="py-2 pr-4">Question</th>
                  <th className="py-2 pr-4">Module</th>
                  <th className="py-2 pr-4">Details</th>
                  <th className="py-2 pr-4">Progress</th>
                </tr>
              </thead>
              <tbody>
                {data.data.map((q) => {
                  const reviewable = selectable.includes(q);
                  return (
                    <tr key={q.id} className="border-b border-slate-100 align-top">
                      <td className="py-3 pr-2">
                        <input type="checkbox" aria-label={`Select question ${q.id}`} disabled={!reviewable} checked={selected.has(q.id)} onChange={() => toggle(q.id)} />
                      </td>
                      <td className="py-3 pr-4 max-w-xl">
                        <Link href={`/admin/module-creator/review/${q.id}`} className="font-semibold text-slate-800 hover:text-brand-700">{q.question}</Link>
                        <div className="text-xs text-slate-500 mt-1">
                          Answer {q.correct_answer}: {q.options[q.correct_answer]}
                        </div>
                      </td>
                      <td className="py-3 pr-4 whitespace-nowrap">{q.module ? `M${q.module.module_index}` : '—'}</td>
                      <td className="py-3 pr-4">
                        <div className="flex flex-wrap gap-1">
                          <StatusBadge status={q.status} />
                          <span className="text-xs px-2 py-0.5 rounded-full bg-slate-100">{q.bank === 'certification' ? 'Certification' : 'Module'}</span>
                          {q.difficulty && <span className="text-xs px-2 py-0.5 rounded-full bg-slate-100">{q.difficulty}</span>}
                          {q.source === 'ai' && <span className="text-xs px-2 py-0.5 rounded-full bg-indigo-100 text-indigo-800">AI</span>}
                          {q.version > 1 && <span className="text-xs px-2 py-0.5 rounded-full bg-slate-100">v{q.version}</span>}
                        </div>
                      </td>
                      <td className="py-3 pr-4"><StageSteps stage={q.review_stage} status={q.status} /></td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}

        {data && data.last_page > 1 && (
          <div className="flex items-center justify-between mt-4 text-sm">
            <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>Previous</Button>
            <span>Page {data.current_page} of {data.last_page}</span>
            <Button variant="secondary" disabled={page >= data.last_page} onClick={() => setPage(page + 1)}>Next</Button>
          </div>
        )}
      </Card>
    </ModuleCreatorShell>
  );
}

export default function ReviewQueuePage() {
  return <Suspense fallback={<Loading />}><ReviewQueue /></Suspense>;
}
