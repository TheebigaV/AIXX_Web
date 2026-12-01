'use client';

import React, { useEffect, useState } from 'react';
import { Button, Card, Field, Loading, ModuleCreatorShell, Notice, inputClass, money, useCapabilities } from '@/components/module-creator/ui';
import { PERMISSIONS, Provider, Usage, errorMessage, moduleCreator } from '@/lib/moduleCreator';

function ProviderCard({ provider, onSaved }: { provider: Provider; onSaved: (p: Provider) => void }) {
  const [model, setModel] = useState(provider.model);
  const [apiKey, setApiKey] = useState('');
  const [clearKey, setClearKey] = useState(false);
  const [enabled, setEnabled] = useState(provider.is_enabled);
  const [isDefault, setIsDefault] = useState(provider.is_default);
  const [inCost, setInCost] = useState(String(provider.input_cost_per_million));
  const [outCost, setOutCost] = useState(String(provider.output_cost_per_million));
  const [budget, setBudget] = useState(provider.monthly_budget_usd === null ? '' : String(provider.monthly_budget_usd));
  const [temperature, setTemperature] = useState(provider.settings?.temperature === undefined ? '' : String(provider.settings.temperature));
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<{ tone: 'success' | 'error'; text: string } | null>(null);

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setMessage(null);
    const body: Record<string, unknown> = {
      model,
      is_enabled: enabled,
      is_default: isDefault,
      input_cost_per_million: Number(inCost),
      output_cost_per_million: Number(outCost),
      monthly_budget_usd: budget === '' ? null : Number(budget),
    };
    if (temperature !== '') body.settings = { temperature: Number(temperature) };
    if (clearKey) body.api_key = null;
    else if (apiKey.trim()) body.api_key = apiKey.trim();
    try {
      const saved = await moduleCreator.updateProvider(provider.name, body);
      setApiKey('');
      setClearKey(false);
      onSaved(saved);
      setMessage({ tone: 'success', text: 'Saved.' });
    } catch (err) {
      setMessage({ tone: 'error', text: errorMessage(err) });
    } finally {
      setBusy(false);
    }
  };

  return (
    <Card title={<span>{provider.label} <span className="text-xs font-normal text-slate-500">({provider.name})</span></span>}>
      {!provider.integrated && <Notice tone="warning">This provider is configured but not integrated yet.</Notice>}
      <form onSubmit={save} className="space-y-4">
        <div className="grid grid-cols-2 md:grid-cols-4 gap-4 text-sm">
          <div><div className="text-slate-500">API key</div><div className="font-semibold">{provider.api_key_set ? `${provider.api_key_hint} (${provider.api_key_source === 'env' ? 'from server .env' : 'set in Admin'})` : 'Not set'}</div></div>
          <div><div className="text-slate-500">Spent this month</div><div className="font-semibold">{money(provider.spent_this_month_usd)}</div></div>
          <div><div className="text-slate-500">Monthly budget</div><div className="font-semibold">{provider.monthly_budget_usd === null ? 'No cap' : money(provider.monthly_budget_usd, 2)}</div></div>
          <div><div className="text-slate-500">Status</div><div className={`font-semibold ${provider.budget_exceeded ? 'text-red-700' : ''}`}>{provider.budget_exceeded ? 'Budget reached' : provider.is_enabled ? 'Enabled' : 'Disabled'}</div></div>
        </div>

        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          <Field label="Model" hint="e.g. gemini-2.5-flash or gemini-2.5-pro"><input className={inputClass} value={model} onChange={(e) => setModel(e.target.value)} /></Field>
          <Field label="New API key" hint="Stored encrypted and never shown again. Leave blank to keep the current key.">
            <input className={inputClass} type="password" autoComplete="off" value={apiKey} disabled={clearKey} onChange={(e) => setApiKey(e.target.value)} />
          </Field>
          <Field label="Input price (USD per 1M tokens)"><input className={inputClass} type="number" step="0.0001" min={0} value={inCost} onChange={(e) => setInCost(e.target.value)} /></Field>
          <Field label="Output price (USD per 1M tokens)"><input className={inputClass} type="number" step="0.0001" min={0} value={outCost} onChange={(e) => setOutCost(e.target.value)} /></Field>
          <Field label="Monthly budget (USD)" hint="Generation stops when reached. Leave blank for no cap."><input className={inputClass} type="number" step="0.01" min={0} value={budget} onChange={(e) => setBudget(e.target.value)} /></Field>
          <Field label="Temperature (optional)" hint="0–2. Lower is more consistent."><input className={inputClass} type="number" step="0.1" min={0} max={2} value={temperature} onChange={(e) => setTemperature(e.target.value)} /></Field>
        </div>

        <div className="flex flex-wrap gap-5 text-sm">
          <label className="inline-flex items-center gap-2"><input type="checkbox" checked={enabled} onChange={(e) => setEnabled(e.target.checked)} /> Enabled</label>
          <label className="inline-flex items-center gap-2"><input type="checkbox" checked={isDefault} onChange={(e) => setIsDefault(e.target.checked)} /> Default provider</label>
          {provider.api_key_source === 'admin' && (
            <label className="inline-flex items-center gap-2"><input type="checkbox" checked={clearKey} onChange={(e) => setClearKey(e.target.checked)} /> Remove the stored key (fall back to .env)</label>
          )}
        </div>

        {message && <Notice tone={message.tone}>{message.text}</Notice>}
        <Button type="submit" busy={busy}>Save provider</Button>
      </form>
    </Card>
  );
}

export default function ProvidersPage() {
  const { caps, can } = useCapabilities();
  const [providers, setProviders] = useState<Provider[] | null>(null);
  const [usage, setUsage] = useState<Usage | null>(null);
  const [month, setMonth] = useState(() => new Date().toISOString().slice(0, 7));
  const [error, setError] = useState<string | null>(null);
  const allowed = can(PERMISSIONS.manage);

  useEffect(() => {
    if (!allowed) return;
    moduleCreator.providers().then(setProviders).catch((e) => setError(errorMessage(e)));
  }, [allowed]);
  useEffect(() => {
    if (!allowed) return;
    moduleCreator.usage(month).then(setUsage).catch((e) => setError(errorMessage(e)));
  }, [allowed, month]);

  return (
    <ModuleCreatorShell title="AI providers & usage" subtitle="Central control of AI providers, credentials, prices and budgets. Only AI administrators can open this page.">
      {!caps ? <Loading /> : !allowed ? (
        <Notice tone="warning">You need the AI Administrator role (ai-manage permission) for this page.</Notice>
      ) : (
        <>
          {error && <Notice tone="error">{error}</Notice>}
          {!providers ? <Loading /> : providers.map((p) => (
            <ProviderCard key={p.name} provider={p} onSaved={(saved) => setProviders(providers.map((x) => (x.name === saved.name ? saved : { ...x, is_default: saved.is_default ? false : x.is_default })))} />
          ))}

          <Card title="Usage" actions={<input type="month" className={`${inputClass} w-auto`} value={month} onChange={(e) => setMonth(e.target.value)} aria-label="Month" />}>
            {!usage ? <Loading /> : (
              <div className="space-y-5">
                <dl className="grid grid-cols-2 md:grid-cols-5 gap-4 text-sm">
                  <div><dt className="text-slate-500">Runs</dt><dd className="text-lg font-bold">{usage.totals.runs}</dd></div>
                  <div><dt className="text-slate-500">Failed</dt><dd className="text-lg font-bold">{usage.totals.failed}</dd></div>
                  <div><dt className="text-slate-500">Questions created</dt><dd className="text-lg font-bold">{usage.totals.questions_created}</dd></div>
                  <div><dt className="text-slate-500">Tokens in / out</dt><dd className="text-lg font-bold">{usage.totals.input_tokens.toLocaleString()} / {usage.totals.output_tokens.toLocaleString()}</dd></div>
                  <div><dt className="text-slate-500">Cost</dt><dd className="text-lg font-bold">{money(usage.totals.cost_usd)}</dd></div>
                </dl>
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead><tr className="text-left text-slate-500 border-b border-slate-200"><th className="py-2 pr-4">Requested by</th><th className="py-2 pr-4">Runs</th><th className="py-2 pr-4">Questions</th><th className="py-2 pr-4">Cost</th></tr></thead>
                    <tbody>
                      {usage.by_requester.map((u) => (
                        <tr key={String(u.user_id)} className="border-b border-slate-100">
                          <td className="py-2 pr-4">{u.name ?? 'System'}</td><td className="py-2 pr-4">{u.runs}</td><td className="py-2 pr-4">{u.questions_created}</td><td className="py-2 pr-4">{money(u.cost_usd)}</td>
                        </tr>
                      ))}
                      {!usage.by_requester.length && <tr><td colSpan={4} className="py-4 text-center text-slate-500">No AI usage this month.</td></tr>}
                    </tbody>
                  </table>
                </div>
              </div>
            )}
          </Card>
        </>
      )}
    </ModuleCreatorShell>
  );
}
