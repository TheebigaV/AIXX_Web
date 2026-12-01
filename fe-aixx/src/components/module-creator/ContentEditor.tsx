'use client';

import React, { useState } from 'react';
import { Button, Field, inputClass, lines } from '@/components/module-creator/ui';
import { ChecksPayload, LessonPayload } from '@/lib/moduleCreator';

/** Structured editor for a lesson payload. Saving restarts review at SME level 1. */
export function LessonEditor({ value, onSave, onCancel, busy }: { value: LessonPayload; onSave: (p: LessonPayload, comment?: string) => void; onCancel: () => void; busy: boolean }) {
  const [p, setP] = useState<LessonPayload>(value);
  const [comment, setComment] = useState('');
  const set = <K extends keyof LessonPayload>(k: K, v: LessonPayload[K]) => setP({ ...p, [k]: v });

  return (
    <form className="space-y-5" onSubmit={(e) => { e.preventDefault(); onSave(p, comment.trim() || undefined); }}>
      <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
        <Field label="Competency area"><input className={inputClass} value={p.competency_area} onChange={(e) => set('competency_area', e.target.value)} /></Field>
        <Field label="Operational boundary"><input className={inputClass} value={p.operational_boundary} onChange={(e) => set('operational_boundary', e.target.value)} /></Field>
      </div>
      <Field label="Learning objectives" hint="One per line (3–10).">
        <textarea className={inputClass} rows={5} value={p.objectives.join('\n')} onChange={(e) => set('objectives', lines(e.target.value))} />
      </Field>
      <Field label="Terminology" hint="One term per line.">
        <textarea className={inputClass} rows={4} value={p.terminology.join('\n')} onChange={(e) => set('terminology', lines(e.target.value))} />
      </Field>

      <div className="space-y-3">
        <span className="block text-sm font-semibold text-slate-700">Lesson cards (one must be a warning card stating the operational boundary)</span>
        {p.cards.map((c, i) => (
          <div key={i} className="border border-slate-200 rounded-lg p-3 space-y-2">
            <div className="grid grid-cols-1 md:grid-cols-[3fr_1fr_auto] gap-2">
              <input className={inputClass} placeholder="Heading" value={c.heading} aria-label={`Card ${i + 1} heading`}
                onChange={(e) => set('cards', p.cards.map((x, j) => (j === i ? { ...x, heading: e.target.value } : x)))} />
              <select className={inputClass} value={c.type} aria-label={`Card ${i + 1} type`}
                onChange={(e) => set('cards', p.cards.map((x, j) => (j === i ? { ...x, type: e.target.value as 'text' | 'warning' } : x)))}>
                <option value="text">Text</option>
                <option value="warning">Warning</option>
              </select>
              <Button type="button" variant="secondary" onClick={() => set('cards', p.cards.filter((_, j) => j !== i))}>Remove</Button>
            </div>
            <textarea className={inputClass} rows={4} placeholder="Body" value={c.body} aria-label={`Card ${i + 1} body`}
              onChange={(e) => set('cards', p.cards.map((x, j) => (j === i ? { ...x, body: e.target.value } : x)))} />
          </div>
        ))}
        <Button type="button" variant="secondary" onClick={() => set('cards', [...p.cards, { heading: '', body: '', type: 'text' }])}>Add card</Button>
      </div>

      <div className="space-y-3">
        <span className="block text-sm font-semibold text-slate-700">Scenarios (up to 5)</span>
        {p.scenarios.map((s, i) => (
          <div key={i} className="grid grid-cols-1 md:grid-cols-[1fr_3fr_auto] gap-2">
            <input className={inputClass} placeholder="Title" value={s.title} aria-label={`Scenario ${i + 1} title`}
              onChange={(e) => set('scenarios', p.scenarios.map((x, j) => (j === i ? { ...x, title: e.target.value } : x)))} />
            <textarea className={inputClass} rows={2} placeholder="Description" value={s.description} aria-label={`Scenario ${i + 1} description`}
              onChange={(e) => set('scenarios', p.scenarios.map((x, j) => (j === i ? { ...x, description: e.target.value } : x)))} />
            <Button type="button" variant="secondary" onClick={() => set('scenarios', p.scenarios.filter((_, j) => j !== i))}>Remove</Button>
          </div>
        ))}
        {p.scenarios.length < 5 && <Button type="button" variant="secondary" onClick={() => set('scenarios', [...p.scenarios, { title: `Scenario ${p.scenarios.length + 1}`, description: '' }])}>Add scenario</Button>}
      </div>

      <Field label="Summary" hint="One point per line (2–10).">
        <textarea className={inputClass} rows={4} value={p.summary.join('\n')} onChange={(e) => set('summary', lines(e.target.value))} />
      </Field>
      <Field label="Comment for the review trail (optional)"><input className={inputClass} value={comment} onChange={(e) => setComment(e.target.value)} /></Field>
      <div className="flex gap-2">
        <Button type="submit" busy={busy}>Save changes</Button>
        <Button type="button" variant="secondary" onClick={onCancel}>Cancel</Button>
      </div>
    </form>
  );
}

export function ChecksEditor({ value, onSave, onCancel, busy }: { value: ChecksPayload; onSave: (p: ChecksPayload, comment?: string) => void; onCancel: () => void; busy: boolean }) {
  const [checks, setChecks] = useState(value.knowledge_checks);
  const [comment, setComment] = useState('');
  return (
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); onSave({ knowledge_checks: checks }, comment.trim() || undefined); }}>
      {checks.map((c, i) => (
        <div key={i} className="border border-slate-200 rounded-lg p-3 space-y-2">
          <div className="flex gap-2">
            <input className={inputClass} placeholder="Question" value={c.question} aria-label={`Check ${i + 1} question`}
              onChange={(e) => setChecks(checks.map((x, j) => (j === i ? { ...x, question: e.target.value } : x)))} />
            <Button type="button" variant="secondary" onClick={() => setChecks(checks.filter((_, j) => j !== i))}>Remove</Button>
          </div>
          <textarea className={inputClass} rows={2} placeholder="Suggested answer" value={c.suggested_answer} aria-label={`Check ${i + 1} suggested answer`}
            onChange={(e) => setChecks(checks.map((x, j) => (j === i ? { ...x, suggested_answer: e.target.value } : x)))} />
        </div>
      ))}
      <Button type="button" variant="secondary" onClick={() => setChecks([...checks, { question: '', suggested_answer: '' }])}>Add check</Button>
      <Field label="Comment for the review trail (optional)"><input className={inputClass} value={comment} onChange={(e) => setComment(e.target.value)} /></Field>
      <div className="flex gap-2">
        <Button type="submit" busy={busy}>Save changes</Button>
        <Button type="button" variant="secondary" onClick={onCancel}>Cancel</Button>
      </div>
    </form>
  );
}

/** Read-only view of a lesson or knowledge-check payload. */
export function ContentView({ kind, payload }: { kind: 'lesson' | 'knowledge_checks'; payload: Partial<LessonPayload> | ChecksPayload | null | undefined }) {
  if (!payload) return <p className="text-sm text-slate-500">Nothing published yet.</p>;
  if (kind === 'knowledge_checks') {
    const checks = (payload as ChecksPayload).knowledge_checks ?? [];
    return (
      <ol className="space-y-3 list-decimal pl-5 text-sm">
        {checks.map((c, i) => <li key={i}><p className="font-semibold text-slate-800">{c.question}</p><p className="text-slate-600">{c.suggested_answer}</p></li>)}
      </ol>
    );
  }
  const p = payload as Partial<LessonPayload>;
  return (
    <div className="space-y-4 text-sm">
      {(p.competency_area || p.operational_boundary) && (
        <p className="text-slate-600"><span className="font-semibold">{p.competency_area}</span>{p.operational_boundary && ` · Boundary: ${p.operational_boundary}`}</p>
      )}
      {!!p.objectives?.length && <div><h4 className="font-semibold text-slate-700">Objectives</h4><ul className="list-disc pl-5 text-slate-600">{p.objectives.map((o) => <li key={o}>{o}</li>)}</ul></div>}
      {!!p.terminology?.length && <div><h4 className="font-semibold text-slate-700">Terminology</h4><p className="text-slate-600">{p.terminology.join(' · ')}</p></div>}
      {!!p.cards?.length && (
        <div className="space-y-2">
          <h4 className="font-semibold text-slate-700">Lesson cards</h4>
          {p.cards.map((c, i) => (
            <div key={i} className={`rounded-lg p-3 border ${c.type === 'warning' ? 'border-amber-300 bg-amber-50' : 'border-slate-200'}`}>
              <p className="font-semibold text-slate-800">{c.heading}</p>
              <p className="text-slate-600 whitespace-pre-line">{c.body}</p>
            </div>
          ))}
        </div>
      )}
      {!!p.scenarios?.length && <div><h4 className="font-semibold text-slate-700">Scenarios</h4><ul className="list-disc pl-5 text-slate-600">{p.scenarios.map((s, i) => <li key={i}><span className="font-semibold">{s.title}:</span> {s.description}</li>)}</ul></div>}
      {!!p.summary?.length && <div><h4 className="font-semibold text-slate-700">Summary</h4><ul className="list-disc pl-5 text-slate-600">{p.summary.map((s) => <li key={s}>{s}</li>)}</ul></div>}
    </div>
  );
}
