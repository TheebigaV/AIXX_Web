'use client';

import React, { useEffect, useState } from 'react';
import { Button, Card, CourseModulePicker, Field, Loading, ModuleCreatorShell, Notice, inputClass } from '@/components/module-creator/ui';
import { Blueprint, errorMessage, moduleCreator } from '@/lib/moduleCreator';

type Topic = { module_index?: number; competency_tag?: string; competency_area?: string; topic: string; min: number; max: number };

export default function AssessmentSettingsPage() {
  const [trainingId, setTrainingId] = useState<number | null>(null);
  const [blueprint, setBlueprint] = useState<Blueprint | null | undefined>(undefined);
  const [quiz, setQuiz] = useState<{ questions_per_attempt: number | null; pass_mark: number; bank_sizes: { module_index: number; published_questions: number }[] } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  // Editable copies
  const [perAttempt, setPerAttempt] = useState('');
  const [quizPass, setQuizPass] = useState('70');
  const [total, setTotal] = useState('50');
  const [passMark, setPassMark] = useState('70');
  const [maxAttempts, setMaxAttempts] = useState('');
  const [source, setSource] = useState<'module_bank' | 'certification_bank'>('module_bank');
  const [groupBy, setGroupBy] = useState<'module' | 'competency'>('module');
  const [topics, setTopics] = useState<Topic[]>([]);

  const load = async (id: number) => {
    setError(null);
    setBlueprint(undefined);
    try {
      const [bp, qs] = await Promise.all([moduleCreator.blueprint(id), moduleCreator.quizSettings(id)]);
      setBlueprint(bp);
      setQuiz(qs);
      setPerAttempt(qs.questions_per_attempt === null ? '' : String(qs.questions_per_attempt));
      setQuizPass(String(qs.pass_mark));
      if (bp) {
        setTotal(String(bp.total_questions));
        setPassMark(String(bp.pass_mark));
        setMaxAttempts(bp.max_attempts === null ? '' : String(bp.max_attempts));
        setSource(bp.question_source);
        setGroupBy(bp.group_by);
        setTopics(bp.topics.map(({ module_index, competency_tag, competency_area, topic, min, max }) => ({ module_index, competency_tag, competency_area, topic, min, max })));
      } else {
        setTopics([]);
      }
    } catch (e) {
      setError(errorMessage(e));
    }
  };

  useEffect(() => { if (trainingId) load(trainingId); }, [trainingId]);

  const saveQuiz = async () => {
    if (!trainingId) return;
    setBusy(true);
    setMessage(null);
    setError(null);
    try {
      await moduleCreator.updateQuizSettings(trainingId, { questions_per_attempt: perAttempt === '' ? null : Number(perAttempt), pass_mark: Number(quizPass) });
      setMessage('Module quiz settings saved.');
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const saveBlueprint = async () => {
    if (!trainingId) return;
    setBusy(true);
    setMessage(null);
    setError(null);
    try {
      const saved = await moduleCreator.updateBlueprint(trainingId, {
        total_questions: Number(total),
        pass_mark: Number(passMark),
        max_attempts: maxAttempts === '' ? null : Number(maxAttempts),
        question_source: source,
        group_by: groupBy,
        topics,
      });
      setBlueprint(saved);
      setMessage('Certification blueprint saved.');
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const setTopic = (i: number, patch: Partial<Topic>) => setTopics(topics.map((t, j) => (j === i ? { ...t, ...patch } : t)));

  return (
    <ModuleCreatorShell title="Assessment settings" subtitle="Module quiz rules and the certification exam blueprint: which bank it draws from, how it is balanced, the pass mark and the attempt limit.">
      <Card title="Course">
        <CourseModulePicker hideModule trainingId={trainingId} moduleId={null} onChange={(t) => setTrainingId(t)} />
      </Card>

      {error && <Notice tone="error">{error}</Notice>}
      {message && <Notice tone="success">{message}</Notice>}

      {trainingId && blueprint === undefined && <Loading />}

      {trainingId && quiz && (
        <Card title="Module quizzes">
          <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
            <Field label="Questions per attempt" hint="Leave blank to serve the whole bank. Retakes show unseen questions first.">
              <input className={inputClass} type="number" min={1} value={perAttempt} onChange={(e) => setPerAttempt(e.target.value)} />
            </Field>
            <Field label="Pass mark (%)"><input className={inputClass} type="number" min={1} max={100} value={quizPass} onChange={(e) => setQuizPass(e.target.value)} /></Field>
            <div className="text-sm">
              <div className="font-semibold text-slate-700 mb-1">Published questions per module</div>
              <div className="flex flex-wrap gap-1">
                {quiz.bank_sizes.map((b) => (
                  <span key={b.module_index} className={`text-xs px-2 py-0.5 rounded-full ${b.published_questions >= 20 ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'}`}>
                    M{b.module_index}: {b.published_questions}
                  </span>
                ))}
              </div>
              <div className="text-xs text-slate-500 mt-1">Target: 20 per module.</div>
            </div>
          </div>
          <Button className="mt-4" busy={busy} onClick={saveQuiz}>Save module quiz settings</Button>
        </Card>
      )}

      {trainingId && blueprint !== undefined && (
        <Card title="Certification exam blueprint">
          {!blueprint && <Notice>This course has no certification blueprint yet. Fill in the fields and topics below to create one.</Notice>}
          <div className="grid grid-cols-1 md:grid-cols-3 gap-4 mt-4">
            <Field label="Questions per exam"><input className={inputClass} type="number" min={1} value={total} onChange={(e) => setTotal(e.target.value)} /></Field>
            <Field label="Pass mark (%)"><input className={inputClass} type="number" min={1} max={100} value={passMark} onChange={(e) => setPassMark(e.target.value)} /></Field>
            <Field label="Attempts allowed" hint="Blank = unlimited. Admins can grant extra attempts."><input className={inputClass} type="number" min={1} value={maxAttempts} onChange={(e) => setMaxAttempts(e.target.value)} /></Field>
            <Field label="Question source">
              <select className={inputClass} value={source} onChange={(e) => setSource(e.target.value as typeof source)}>
                <option value="module_bank">Module quiz questions</option>
                <option value="certification_bank">Separate certification bank</option>
              </select>
            </Field>
            <Field label="Balance topics by">
              <select className={inputClass} value={groupBy} onChange={(e) => setGroupBy(e.target.value as typeof groupBy)}>
                <option value="module">Module</option>
                <option value="competency">Competency</option>
              </select>
            </Field>
            {blueprint && (
              <div className="text-sm">
                <div className="text-slate-500">Published questions in this bank</div>
                <div className="font-semibold">{blueprint.bank_size} · up to {blueprint.max_possible_questions} usable</div>
              </div>
            )}
          </div>

          <div className="mt-5 space-y-2">
            <span className="block text-sm font-semibold text-slate-700">Topics ({groupBy === 'module' ? 'one per module' : 'one per competency tag'})</span>
            {topics.map((t, i) => {
              const pool = blueprint?.topics.find((b) => (groupBy === 'module' ? b.module_index === t.module_index : b.competency_tag === t.competency_tag));
              return (
                <div key={i} className="grid grid-cols-2 md:grid-cols-[1fr_2fr_1fr_80px_80px_auto] gap-2 items-center">
                  {groupBy === 'module' ? (
                    <input className={inputClass} type="number" min={1} placeholder="Module #" value={t.module_index ?? ''} aria-label="Module number" onChange={(e) => setTopic(i, { module_index: e.target.value ? Number(e.target.value) : undefined })} />
                  ) : (
                    <input className={inputClass} placeholder="Competency tag" value={t.competency_tag ?? ''} aria-label="Competency tag" onChange={(e) => setTopic(i, { competency_tag: e.target.value })} />
                  )}
                  <input className={inputClass} placeholder="Topic name" value={t.topic} aria-label="Topic name" onChange={(e) => setTopic(i, { topic: e.target.value })} />
                  {groupBy === 'competency' ? (
                    <input className={inputClass} placeholder="Competency area (profile)" value={t.competency_area ?? ''} aria-label="Competency area" onChange={(e) => setTopic(i, { competency_area: e.target.value || undefined })} />
                  ) : <span className="text-xs text-slate-500">{pool ? `${pool.pool_size} in pool` : ''}</span>}
                  <input className={inputClass} type="number" min={0} value={t.min} aria-label="Minimum" onChange={(e) => setTopic(i, { min: Number(e.target.value) })} />
                  <input className={inputClass} type="number" min={0} value={t.max} aria-label="Maximum" onChange={(e) => setTopic(i, { max: Number(e.target.value) })} />
                  <Button variant="secondary" onClick={() => setTopics(topics.filter((_, j) => j !== i))}>Remove</Button>
                </div>
              );
            })}
            <p className="text-xs text-slate-500">Columns: {groupBy === 'module' ? 'module, topic, pool size' : 'tag, topic, competency area'}, minimum, maximum questions per exam.</p>
            <Button variant="secondary" onClick={() => setTopics([...topics, { topic: '', min: 1, max: 5 }])}>Add topic</Button>
          </div>

          <Button className="mt-5" busy={busy} onClick={saveBlueprint}>Save blueprint</Button>
        </Card>
      )}
    </ModuleCreatorShell>
  );
}
