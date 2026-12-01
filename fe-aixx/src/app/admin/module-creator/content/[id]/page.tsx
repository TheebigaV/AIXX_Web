'use client';

import React, { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { useParams } from 'next/navigation';
import { ChecksEditor, ContentView, LessonEditor } from '@/components/module-creator/ContentEditor';
import {
  Button, Card, Loading, ModuleCreatorShell, Notice, ReviewActions, ReviewTrail, StageSteps, StatusBadge,
} from '@/components/module-creator/ui';
import { ChecksPayload, ContentDraft, LessonPayload, errorMessage, moduleCreator } from '@/lib/moduleCreator';

export default function ContentDraftPage() {
  const { id } = useParams<{ id: string }>();
  const [d, setD] = useState<ContentDraft | null>(null);
  const [editing, setEditing] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);

  const load = useCallback(async () => {
    try {
      setD(await moduleCreator.draft(Number(id)));
    } catch (e) {
      setError(errorMessage(e));
    }
  }, [id]);
  useEffect(() => { load(); }, [load]);

  const act = async (action: 'approve' | 'reject' | 'request_regeneration' | 'publish' | 'archive', comment: string) => {
    if (!d || action === 'archive') return;
    if (action === 'publish' && !confirm('Publish this draft? It replaces the live content learners see in this module.')) return;
    setBusy(true);
    setError(null);
    setMessage(null);
    try {
      if (action === 'publish') {
        await moduleCreator.publishDraft(d.id, comment || undefined);
        setMessage('Published. Learners now see this content.');
      } else {
        const res = await moduleCreator.reviewDraft(d.id, action, comment || undefined);
        if (action === 'request_regeneration') {
          const run = res.regeneration_run;
          setMessage(run.status === 'failed' ? `Regeneration failed: ${run.error}` : 'The AI revised the draft. Review restarts at SME level 1.');
        } else {
          setMessage('Saved.');
        }
      }
      await load();
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const save = async (payload: LessonPayload | ChecksPayload, comment?: string) => {
    if (!d) return;
    setBusy(true);
    setError(null);
    try {
      setD(await moduleCreator.editDraft(d.id, payload, comment));
      setEditing(false);
      setMessage('Changes saved. Review restarts at SME level 1.');
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  if (!d) return <ModuleCreatorShell title="Lesson draft">{error ? <Notice tone="error">{error}</Notice> : <Loading />}</ModuleCreatorShell>;

  const title = `${d.kind === 'lesson' ? 'Lesson content' : 'Knowledge checks'} · ${d.module ? `Module ${d.module.module_index}: ${d.module.title}` : ''}`;

  return (
    <ModuleCreatorShell title={title}>
      <div className="flex flex-wrap items-center gap-3">
        <Link href="/admin/module-creator/content" className="text-sm text-brand-700 underline">← Back to lesson drafts</Link>
        <StatusBadge status={d.status} />
        <StageSteps stage={d.review_stage} status={d.status} />
        <span className="text-xs text-slate-500">Language: {d.lang.toUpperCase()}</span>
      </div>

      {error && <Notice tone="error">{error}</Notice>}
      {message && <Notice tone="success">{message}</Notice>}

      <div className="grid grid-cols-1 xl:grid-cols-3 gap-6">
        <div className="xl:col-span-2 space-y-6">
          <Card
            title="Draft"
            actions={!editing && d.allowed_actions.includes('edit') ? <Button variant="secondary" onClick={() => setEditing(true)}>Edit</Button> : undefined}
          >
            {editing && d.payload ? (
              d.kind === 'lesson'
                ? <LessonEditor value={d.payload as LessonPayload} busy={busy} onSave={save} onCancel={() => setEditing(false)} />
                : <ChecksEditor value={d.payload as ChecksPayload} busy={busy} onSave={save} onCancel={() => setEditing(false)} />
            ) : (
              <ContentView kind={d.kind} payload={d.payload} />
            )}
          </Card>
          <Card title="Currently live (what this draft replaces)">
            <ContentView kind={d.kind} payload={d.current_live} />
          </Card>
        </div>
        <div className="space-y-6">
          <Card title="Review"><ReviewActions allowed={d.allowed_actions} busy={busy} onAction={act} /></Card>
          <Card title="Review trail"><ReviewTrail trail={d.review_trail ?? []} /></Card>
        </div>
      </div>
    </ModuleCreatorShell>
  );
}
