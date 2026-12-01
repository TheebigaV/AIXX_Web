'use client';

import React, { useEffect, useState } from 'react';
import Link from 'next/link';
import {
  Card, CourseModulePicker, Field, Loading, ModuleCreatorShell, Notice, StageSteps, StatusBadge, inputClass,
} from '@/components/module-creator/ui';
import { ContentDraft, Paginated, errorMessage, moduleCreator } from '@/lib/moduleCreator';

export default function ContentDraftsPage() {
  const [trainingId, setTrainingId] = useState<number | null>(null);
  const [moduleId, setModuleId] = useState<number | null>(null);
  const [status, setStatus] = useState('draft,in_review,approved');
  const [kind, setKind] = useState('');
  const [data, setData] = useState<Paginated<ContentDraft> | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    setData(null);
    moduleCreator.drafts({ training_id: trainingId, module_id: moduleId, status, kind })
      .then(setData)
      .catch((e) => setError(errorMessage(e)));
  }, [trainingId, moduleId, status, kind]);

  return (
    <ModuleCreatorShell title="Lesson drafts" subtitle="AI-drafted lesson content and knowledge checks. Publishing a draft replaces the module's live lesson or knowledge checks.">
      <Card title="Filters">
        <div className="space-y-4">
          <CourseModulePicker allowAllModules trainingId={trainingId} moduleId={moduleId} onChange={(t, m) => { setTrainingId(t); setModuleId(m); }} />
          <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            <Field label="Status">
              <select className={inputClass} value={status} onChange={(e) => setStatus(e.target.value)}>
                <option value="draft,in_review,approved">Still in review</option>
                <option value="published">Published</option>
                <option value="rejected">Rejected</option>
              </select>
            </Field>
            <Field label="Type">
              <select className={inputClass} value={kind} onChange={(e) => setKind(e.target.value)}>
                <option value="">Both</option>
                <option value="lesson">Lesson content</option>
                <option value="knowledge_checks">Knowledge checks</option>
              </select>
            </Field>
          </div>
        </div>
      </Card>

      {error && <Notice tone="error">{error}</Notice>}

      <Card title={data ? `${data.total} draft${data.total === 1 ? '' : 's'}` : 'Drafts'}>
        {!data ? <Loading /> : !data.data.length ? (
          <p className="text-sm text-slate-500 py-6 text-center">No drafts. Generate one from the <Link className="underline" href="/admin/module-creator">Generate</Link> tab.</p>
        ) : (
          <ul className="divide-y divide-slate-100">
            {data.data.map((d) => (
              <li key={d.id} className="py-3 flex flex-wrap items-center gap-3 justify-between">
                <div>
                  <Link href={`/admin/module-creator/content/${d.id}`} className="font-semibold text-slate-800 hover:text-brand-700">
                    {d.kind === 'lesson' ? 'Lesson content' : 'Knowledge checks'} · {d.module ? `Module ${d.module.module_index}: ${d.module.title}` : '—'}
                  </Link>
                  <div className="text-xs text-slate-500">{d.summary} · {d.lang.toUpperCase()} · updated {new Date(d.updated_at).toLocaleString()}</div>
                </div>
                <div className="flex items-center gap-3">
                  <StatusBadge status={d.status} />
                  <StageSteps stage={d.review_stage} status={d.status} />
                </div>
              </li>
            ))}
          </ul>
        )}
      </Card>
    </ModuleCreatorShell>
  );
}
