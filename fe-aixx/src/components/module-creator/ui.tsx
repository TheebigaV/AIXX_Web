'use client';

import React, { useEffect, useState } from 'react';
import Link from 'next/link';
import { usePathname } from 'next/navigation';
import { FaSpinner } from 'react-icons/fa';
import {
  Capabilities, ItemStatus, ModuleOption, STATUS_LABELS, Stage, TrailEntry, TrainingOption, errorMessage, moduleCreator,
} from '@/lib/moduleCreator';

export const TABS = [
  { href: '/admin/module-creator', label: 'Generate' },
  { href: '/admin/module-creator/review', label: 'Question review' },
  { href: '/admin/module-creator/content', label: 'Lesson drafts' },
  { href: '/admin/module-creator/runs', label: 'AI runs' },
  { href: '/admin/module-creator/assessment', label: 'Assessment settings' },
  { href: '/admin/module-creator/providers', label: 'AI providers & usage' },
];

export function ModuleCreatorShell({ title, subtitle, children }: { title: string; subtitle?: string; children: React.ReactNode }) {
  const pathname = usePathname();
  const active = [...TABS].sort((a, b) => b.href.length - a.href.length).find((t) => pathname === t.href || pathname.startsWith(t.href + '/'));

  return (
    <div className="p-4 md:p-6 space-y-6">
      <div>
        <h1 className="text-xl md:text-2xl font-bold text-slate-800 dark:text-white/90">{title}</h1>
        {subtitle && <p className="text-sm text-slate-500 dark:text-gray-400 mt-1">{subtitle}</p>}
      </div>
      <nav className="flex gap-1 overflow-x-auto border-b border-slate-200 dark:border-gray-800" aria-label="Module Creator sections">
        {TABS.map((t) => (
          <Link
            key={t.href}
            href={t.href}
            className={`whitespace-nowrap px-3 py-2 text-sm font-semibold border-b-2 -mb-px ${
              active?.href === t.href
                ? 'border-brand-600 text-brand-700 dark:text-brand-400'
                : 'border-transparent text-slate-500 hover:text-slate-800 dark:text-gray-400 dark:hover:text-white'
            }`}
          >
            {t.label}
          </Link>
        ))}
      </nav>
      {children}
    </div>
  );
}

export function Card({ title, actions, children, className = '' }: { title?: React.ReactNode; actions?: React.ReactNode; children: React.ReactNode; className?: string }) {
  return (
    <section className={`bg-white dark:bg-white/[0.03] border border-slate-200 dark:border-gray-800 rounded-xl shadow-sm ${className}`}>
      {(title || actions) && (
        <div className="flex flex-wrap items-center justify-between gap-3 px-5 py-3 border-b border-slate-100 dark:border-gray-800">
          {title && <h2 className="font-bold text-slate-800 dark:text-white/90">{title}</h2>}
          {actions}
        </div>
      )}
      <div className="p-5">{children}</div>
    </section>
  );
}

type ButtonVariant = 'primary' | 'secondary' | 'danger' | 'success';
const BUTTON: Record<ButtonVariant, string> = {
  primary: 'bg-brand-600 hover:bg-brand-700 text-white',
  secondary: 'bg-white border border-slate-300 text-slate-700 hover:bg-slate-50 dark:bg-transparent dark:text-gray-200 dark:border-gray-700',
  danger: 'bg-red-600 hover:bg-red-700 text-white',
  success: 'bg-emerald-600 hover:bg-emerald-700 text-white',
};

export function Button({ variant = 'primary', busy, children, className = '', ...props }: React.ButtonHTMLAttributes<HTMLButtonElement> & { variant?: ButtonVariant; busy?: boolean }) {
  return (
    <button
      {...props}
      disabled={busy || props.disabled}
      className={`inline-flex items-center justify-center gap-2 px-4 py-2 rounded-lg text-sm font-semibold transition disabled:opacity-50 disabled:cursor-not-allowed ${BUTTON[variant]} ${className}`}
    >
      {busy && <FaSpinner className="animate-spin" />}
      {children}
    </button>
  );
}

export const inputClass =
  'w-full border border-slate-300 dark:border-gray-700 dark:bg-gray-900 dark:text-white rounded-lg px-3 py-2 text-sm focus:border-brand-500 outline-none';

export function Field({ label, hint, children }: { label: string; hint?: string; children: React.ReactNode }) {
  return (
    <label className="block">
      <span className="block text-sm font-semibold text-slate-700 dark:text-gray-300 mb-1">{label}</span>
      {children}
      {hint && <span className="block text-xs text-slate-500 dark:text-gray-400 mt-1">{hint}</span>}
    </label>
  );
}

export function Notice({ tone = 'info', children }: { tone?: 'info' | 'error' | 'success' | 'warning'; children: React.ReactNode }) {
  const tones = {
    info: 'bg-sky-50 text-sky-800 border-sky-200',
    error: 'bg-red-50 text-red-800 border-red-200',
    success: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    warning: 'bg-amber-50 text-amber-800 border-amber-200',
  };
  return <div className={`border rounded-lg px-4 py-3 text-sm ${tones[tone]}`} role={tone === 'error' ? 'alert' : 'status'}>{children}</div>;
}

export function Loading() {
  return <div className="py-12 text-center"><FaSpinner className="animate-spin text-2xl mx-auto text-brand-600" aria-label="Loading" /></div>;
}

const STATUS_TONE: Record<ItemStatus, string> = {
  draft: 'bg-slate-100 text-slate-700',
  in_review: 'bg-sky-100 text-sky-800',
  approved: 'bg-violet-100 text-violet-800',
  published: 'bg-emerald-100 text-emerald-800',
  rejected: 'bg-red-100 text-red-800',
  archived: 'bg-gray-200 text-gray-600',
};

export function StatusBadge({ status }: { status: ItemStatus }) {
  return <span className={`inline-block text-xs font-semibold px-2 py-0.5 rounded-full ${STATUS_TONE[status]}`}>{STATUS_LABELS[status]}</span>;
}

const STAGE_SHORT: Record<Stage, string> = { sme1: 'SME 1', sme2: 'SME 2', ecs: 'ECS', release: 'Release' };

/** Progress through SME 1 → SME 2 → ECS → Release for an item at `stage` (or published). */
export function StageSteps({ stage, status }: { stage: Stage | null; status: ItemStatus }) {
  const order: Stage[] = ['sme1', 'sme2', 'ecs', 'release'];
  const current = status === 'published' ? order.length : stage ? order.indexOf(stage) : -1;
  return (
    <ol className="flex items-center gap-1 text-xs" aria-label="Review progress">
      {order.map((s, i) => {
        const done = current > i;
        const now = current === i;
        return (
          <li key={s} className="flex items-center gap-1">
            <span
              className={`px-2 py-0.5 rounded-full font-semibold ${done ? 'bg-emerald-100 text-emerald-800' : now ? 'bg-brand-100 text-brand-700 ring-1 ring-brand-300' : 'bg-slate-100 text-slate-400'}`}
              aria-current={now ? 'step' : undefined}
            >
              {STAGE_SHORT[s]}
            </span>
            {i < order.length - 1 && <span className="text-slate-300" aria-hidden>›</span>}
          </li>
        );
      })}
    </ol>
  );
}

export function useCapabilities() {
  const [caps, setCaps] = useState<Capabilities | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    moduleCreator.capabilities().then(setCaps).catch((e) => setError(errorMessage(e)));
  }, []);
  const can = (permission: string) => !!caps?.permissions.includes(permission);
  return { caps, can, error };
}

/** Course + module selects. Module list loads when a course is chosen. */
export function CourseModulePicker({
  trainingId, moduleId, onChange, allowAllModules = false, hideModule = false,
}: {
  trainingId: number | null;
  moduleId: number | null;
  onChange: (trainingId: number | null, moduleId: number | null, module?: ModuleOption) => void;
  allowAllModules?: boolean;
  hideModule?: boolean;
}) {
  const [trainings, setTrainings] = useState<TrainingOption[]>([]);
  const [modules, setModules] = useState<ModuleOption[]>([]);

  useEffect(() => {
    moduleCreator.trainings().then((list) => setTrainings(Array.isArray(list) ? list : [])).catch(() => setTrainings([]));
  }, []);
  useEffect(() => {
    if (!trainingId || hideModule) { setModules([]); return; }
    moduleCreator.modules(trainingId).then(setModules).catch(() => setModules([]));
  }, [trainingId, hideModule]);

  return (
    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
      <Field label="Course">
        <select
          className={inputClass}
          value={trainingId ?? ''}
          onChange={(e) => onChange(e.target.value ? Number(e.target.value) : null, null)}
        >
          <option value="">Select a course…</option>
          {trainings.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
        </select>
      </Field>
      {!hideModule && <Field label="Module">
        <select
          className={inputClass}
          value={moduleId ?? ''}
          disabled={!trainingId}
          onChange={(e) => {
            const id = e.target.value ? Number(e.target.value) : null;
            onChange(trainingId, id, modules.find((m) => m.id === id));
          }}
        >
          <option value="">{allowAllModules ? 'All modules' : 'Select a module…'}</option>
          {modules.map((m) => <option key={m.id} value={m.id}>Module {m.module_index}: {m.title}</option>)}
        </select>
      </Field>}
    </div>
  );
}

const ACTION_LABELS: Record<string, string> = {
  generated: 'Generated',
  approve: 'Approved',
  reject: 'Rejected',
  edit: 'Edited',
  request_regeneration: 'Requested regeneration',
  regenerated: 'Regenerated by AI',
  publish: 'Published',
  archive: 'Archived',
  new_version: 'New version started',
  superseded: 'Superseded',
};

export function ReviewTrail({ trail }: { trail: TrailEntry[] }) {
  if (!trail.length) return <p className="text-sm text-slate-500">No review activity yet.</p>;
  return (
    <ol className="space-y-3">
      {trail.map((t) => (
        <li key={t.id} className="border-l-2 border-slate-200 dark:border-gray-700 pl-3">
          <div className="text-sm">
            <span className="font-semibold text-slate-800 dark:text-white/90">{ACTION_LABELS[t.action] ?? t.action}</span>
            {t.stage && <span className="text-slate-500"> at {STAGE_SHORT[t.stage]}</span>}
            {t.reviewer && <span className="text-slate-500"> by {t.reviewer.name}</span>}
          </div>
          <div className="text-xs text-slate-400">{new Date(t.at).toLocaleString()}</div>
          {t.comment && <p className="text-sm text-slate-600 dark:text-gray-300 mt-1">{t.comment}</p>}
          {t.changes && (
            <p className="text-xs text-slate-500 mt-1">Changed: {Object.keys(t.changes).map((k) => k.replace('question_references', 'references')).join(', ')}</p>
          )}
        </li>
      ))}
    </ol>
  );
}

/**
 * Approve / reject / request regeneration / publish / archive buttons for an item, shown only
 * when the API lists them in allowed_actions. Reject, regeneration and archive ask for a comment.
 */
export function ReviewActions({
  allowed, onAction, busy,
}: {
  allowed: string[];
  onAction: (action: 'approve' | 'reject' | 'request_regeneration' | 'publish' | 'archive', comment: string) => void;
  busy: boolean;
}) {
  const [comment, setComment] = useState('');
  const show = (a: string) => allowed.includes(a);
  const needsComment = (a: string) => ['reject', 'request_regeneration', 'archive'].includes(a);
  const run = (a: 'approve' | 'reject' | 'request_regeneration' | 'publish' | 'archive') => {
    if (needsComment(a) && !comment.trim()) {
      alert(a === 'request_regeneration' ? 'Tell the AI what to improve in the comment box.' : 'Please give a reason in the comment box.');
      return;
    }
    onAction(a, comment.trim());
    setComment('');
  };

  if (!['approve', 'reject', 'request_regeneration', 'publish', 'archive'].some(show)) {
    return <p className="text-sm text-slate-500">No review action is available to you at this stage.</p>;
  }

  return (
    <div className="space-y-3">
      <Field label="Comment" hint="Required to reject, request regeneration or archive. Recorded in the review trail.">
        <textarea className={inputClass} rows={3} value={comment} onChange={(e) => setComment(e.target.value)} />
      </Field>
      <div className="flex flex-wrap gap-2">
        {show('approve') && <Button variant="success" busy={busy} onClick={() => run('approve')}>Approve</Button>}
        {show('reject') && <Button variant="danger" busy={busy} onClick={() => run('reject')}>Reject</Button>}
        {show('request_regeneration') && <Button variant="secondary" busy={busy} onClick={() => run('request_regeneration')}>Request AI regeneration</Button>}
        {show('publish') && <Button busy={busy} onClick={() => run('publish')}>Publish</Button>}
        {show('archive') && <Button variant="danger" busy={busy} onClick={() => run('archive')}>Archive (withdraw)</Button>}
      </div>
    </div>
  );
}

export function money(n: number | null | undefined, digits = 4) {
  return n === null || n === undefined ? '—' : `$${Number(n).toFixed(digits)}`;
}

/** Splits textarea lines into a clean list. */
export const lines = (text: string) => text.split('\n').map((l) => l.trim()).filter(Boolean);
