'use client';

import React, { useState } from 'react';
import { Button, Field, inputClass } from '@/components/module-creator/ui';
import { Reference, ReviewQuestion } from '@/lib/moduleCreator';

export interface QuestionEdits {
  question: string;
  options: string[];
  correct_answer: string;
  explanation: string | null;
  option_explanations: Record<string, string> | null;
  competency_tag: string | null;
  difficulty: string | null;
  references: Reference[] | null;
  comment?: string;
}

/** Edits every reviewable field of a question. Saving restarts review at SME level 1 (or creates a new version). */
export default function QuestionEditor({
  question, saveLabel, onSave, onCancel, busy,
}: {
  question: ReviewQuestion;
  saveLabel: string;
  onSave: (edits: QuestionEdits) => void;
  onCancel: () => void;
  busy: boolean;
}) {
  const letters = Object.keys(question.options);
  const [text, setText] = useState(question.question);
  const [options, setOptions] = useState<string[]>(letters.map((l) => question.options[l]));
  const [correct, setCorrect] = useState(question.correct_answer);
  const [explanation, setExplanation] = useState(question.explanation ?? '');
  const [optionExplanations, setOptionExplanations] = useState<Record<string, string>>(question.option_explanations ?? {});
  const [tag, setTag] = useState(question.competency_tag ?? '');
  const [difficulty, setDifficulty] = useState(question.difficulty ?? '');
  const [refs, setRefs] = useState<Reference[]>(question.references.length ? question.references : [{ title: '', section: '' }]);
  const [comment, setComment] = useState('');

  const submit = (e: React.FormEvent) => {
    e.preventDefault();
    onSave({
      question: text.trim(),
      options: options.map((o) => o.trim()),
      correct_answer: correct,
      explanation: explanation.trim() || null,
      option_explanations: Object.fromEntries(letters.map((l) => [l, (optionExplanations[l] ?? '').trim()]).filter(([, v]) => v)),
      competency_tag: tag.trim() || null,
      difficulty: difficulty || null,
      references: refs.filter((r) => r.title.trim()).map((r) => ({ title: r.title.trim(), section: r.section?.trim() || undefined, url: r.url?.trim() || undefined })),
      comment: comment.trim() || undefined,
    });
  };

  return (
    <form onSubmit={submit} className="space-y-5">
      <Field label="Question">
        <textarea className={inputClass} rows={3} value={text} onChange={(e) => setText(e.target.value)} required minLength={10} />
      </Field>

      <div className="space-y-3">
        <span className="block text-sm font-semibold text-slate-700">Options and explanations</span>
        {letters.map((l, i) => (
          <div key={l} className={`grid grid-cols-1 md:grid-cols-2 gap-2 p-3 rounded-lg border ${correct === l ? 'border-emerald-300 bg-emerald-50/50' : 'border-slate-200'}`}>
            <label className="flex items-start gap-2">
              <input type="radio" name="correct" className="mt-2.5" checked={correct === l} onChange={() => setCorrect(l)} aria-label={`Option ${l} is correct`} />
              <span className="font-bold text-slate-500 mt-2">{l}</span>
              <input
                className={inputClass}
                value={options[i]}
                required
                onChange={(e) => setOptions(options.map((o, j) => (j === i ? e.target.value : o)))}
                aria-label={`Option ${l}`}
              />
            </label>
            <input
              className={inputClass}
              placeholder={correct === l ? 'Why this is correct' : 'Why this is wrong'}
              value={optionExplanations[l] ?? ''}
              onChange={(e) => setOptionExplanations({ ...optionExplanations, [l]: e.target.value })}
              aria-label={`Explanation for option ${l}`}
            />
          </div>
        ))}
        <p className="text-xs text-slate-500">Select the radio button next to the correct option.</p>
      </div>

      <Field label="Explanation of the correct answer">
        <textarea className={inputClass} rows={2} value={explanation} onChange={(e) => setExplanation(e.target.value)} />
      </Field>

      <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
        <Field label="Competency tag"><input className={inputClass} value={tag} onChange={(e) => setTag(e.target.value)} /></Field>
        <Field label="Difficulty">
          <select className={inputClass} value={difficulty} onChange={(e) => setDifficulty(e.target.value)}>
            <option value="">Not set</option>
            <option value="easy">Easy</option>
            <option value="medium">Medium</option>
            <option value="hard">Hard</option>
          </select>
        </Field>
      </div>

      <div className="space-y-2">
        <span className="block text-sm font-semibold text-slate-700">References</span>
        {refs.map((r, i) => (
          <div key={i} className="grid grid-cols-1 md:grid-cols-[2fr_2fr_2fr_auto] gap-2">
            <input className={inputClass} placeholder="Title" value={r.title} onChange={(e) => setRefs(refs.map((x, j) => (j === i ? { ...x, title: e.target.value } : x)))} aria-label="Reference title" />
            <input className={inputClass} placeholder="Section" value={r.section ?? ''} onChange={(e) => setRefs(refs.map((x, j) => (j === i ? { ...x, section: e.target.value } : x)))} aria-label="Reference section" />
            <input className={inputClass} placeholder="URL (optional)" value={r.url ?? ''} onChange={(e) => setRefs(refs.map((x, j) => (j === i ? { ...x, url: e.target.value } : x)))} aria-label="Reference URL" />
            <Button type="button" variant="secondary" onClick={() => setRefs(refs.filter((_, j) => j !== i))}>Remove</Button>
          </div>
        ))}
        <Button type="button" variant="secondary" onClick={() => setRefs([...refs, { title: '', section: '' }])}>Add reference</Button>
      </div>

      <Field label="Comment for the review trail (optional)">
        <input className={inputClass} value={comment} onChange={(e) => setComment(e.target.value)} />
      </Field>

      <div className="flex gap-2">
        <Button type="submit" busy={busy}>{saveLabel}</Button>
        <Button type="button" variant="secondary" onClick={onCancel}>Cancel</Button>
      </div>
    </form>
  );
}
