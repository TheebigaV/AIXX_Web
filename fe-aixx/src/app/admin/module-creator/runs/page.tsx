'use client';

import React, { useEffect, useState } from 'react';
import Link from 'next/link';
import { Button, Card, Field, Loading, ModuleCreatorShell, Notice, inputClass, money } from '@/components/module-creator/ui';
import { GenerationRun, Paginated, errorMessage, moduleCreator } from '@/lib/moduleCreator';

const KIND_LABELS: Record<string, string> = {
  module_mcqs: 'Questions',
  question_regeneration: 'Question rewrite',
  lesson_content: 'Lesson content',
  knowledge_checks: 'Knowledge checks',
  content_regeneration: 'Content rewrite',
};

const STATUS_TONE: Record<string, string> = {
  completed: 'bg-emerald-100 text-emerald-800',
  failed: 'bg-red-100 text-red-800',
  queued: 'bg-slate-100 text-slate-700',
  running: 'bg-sky-100 text-sky-800',
};

export default function AiRunsPage() {
  const [status, setStatus] = useState('');
  const [kind, setKind] = useState('');
  const [page, setPage] = useState(1);
  const [data, setData] = useState<Paginated<GenerationRun> | null>(null);
  const [open, setOpen] = useState<GenerationRun | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    setData(null);
    moduleCreator.runs({ status, kind, page }).then(setData).catch((e) => setError(errorMessage(e)));
  }, [status, kind, page]);

  const expand = async (r: GenerationRun) => {
    if (open?.id === r.id) { setOpen(null); return; }
    try {
      setOpen(await moduleCreator.run(r.id));
    } catch (e) {
      setError(errorMessage(e));
    }
  };

  return (
    <ModuleCreatorShell title="AI runs" subtitle="Every AI call: who asked, which provider and model, tokens, cost and what passed validation.">
      <Card title="Filters">
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          <Field label="Status">
            <select className={inputClass} value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}>
              <option value="">Any</option>
              <option value="completed">Completed</option>
              <option value="failed">Failed</option>
              <option value="queued">Queued</option>
              <option value="running">Running</option>
            </select>
          </Field>
          <Field label="Type">
            <select className={inputClass} value={kind} onChange={(e) => { setKind(e.target.value); setPage(1); }}>
              <option value="">Any</option>
              {Object.entries(KIND_LABELS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
            </select>
          </Field>
        </div>
      </Card>

      {error && <Notice tone="error">{error}</Notice>}

      <Card title={data ? `${data.total} run${data.total === 1 ? '' : 's'}` : 'Runs'}>
        {!data ? <Loading /> : !data.data.length ? <p className="text-sm text-slate-500 text-center py-6">No AI runs yet.</p> : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="text-left text-slate-500 border-b border-slate-200">
                  <th className="py-2 pr-4">Run</th><th className="py-2 pr-4">Type</th><th className="py-2 pr-4">Module</th>
                  <th className="py-2 pr-4">Result</th><th className="py-2 pr-4">Model</th><th className="py-2 pr-4">Cost</th><th className="py-2 pr-4">By</th><th />
                </tr>
              </thead>
              <tbody>
                {data.data.map((r) => (
                  <React.Fragment key={r.id}>
                    <tr className="border-b border-slate-100">
                      <td className="py-2 pr-4 whitespace-nowrap">#{r.id}<div className="text-xs text-slate-400">{new Date(r.created_at).toLocaleString()}</div></td>
                      <td className="py-2 pr-4">{KIND_LABELS[r.kind] ?? r.kind}</td>
                      <td className="py-2 pr-4">{r.module ? `M${r.module.module_index}` : '—'}</td>
                      <td className="py-2 pr-4">
                        <span className={`text-xs font-semibold px-2 py-0.5 rounded-full ${STATUS_TONE[r.status]}`}>{r.status}</span>
                        <span className="text-xs text-slate-500 ml-2">{r.created_count} created · {r.rejected_count} rejected</span>
                      </td>
                      <td className="py-2 pr-4 text-xs">{r.provider} · {r.model}</td>
                      <td className="py-2 pr-4">{money(r.cost_usd)}</td>
                      <td className="py-2 pr-4">{r.requested_by?.name ?? '—'}</td>
                      <td className="py-2"><Button variant="secondary" onClick={() => expand(r)}>{open?.id === r.id ? 'Hide' : 'Details'}</Button></td>
                    </tr>
                    {open?.id === r.id && (
                      <tr className="bg-slate-50">
                        <td colSpan={8} className="p-4 space-y-3">
                          {open.error && <Notice tone="error">{open.error}</Notice>}
                          <p className="text-xs text-slate-500">Tokens {open.input_tokens} in / {open.output_tokens} out · prompt {open.prompt_version}</p>
                          {!!open.questions?.length && (
                            <div>
                              <h4 className="font-semibold text-sm">Questions created</h4>
                              <ul className="list-disc pl-5 text-sm">
                                {open.questions.map((q) => <li key={q.id}><Link className="underline" href={`/admin/module-creator/review/${q.id}`}>{q.question}</Link> <span className="text-xs text-slate-500">({q.status})</span></li>)}
                              </ul>
                            </div>
                          )}
                          {!!open.content_drafts?.length && (
                            <p className="text-sm">Draft: {open.content_drafts.map((d) => <Link key={d.id} className="underline" href={`/admin/module-creator/content/${d.id}`}>#{d.id} ({d.status})</Link>)}</p>
                          )}
                          {!!open.rejected_items?.length && (
                            <div>
                              <h4 className="font-semibold text-sm">Rejected by validation</h4>
                              <ul className="text-sm space-y-1">
                                {open.rejected_items.map((x) => <li key={x.index}>#{x.index} {x.question && `“${x.question}”`}: <span className="text-red-700">{x.reasons.join(' ')}</span></li>)}
                              </ul>
                            </div>
                          )}
                        </td>
                      </tr>
                    )}
                  </React.Fragment>
                ))}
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
