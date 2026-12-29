"use client";

import React, { useState } from "react";
import { FaEnvelope, FaSpinner } from "react-icons/fa";
import { resendCertificateCode, verifyCertificateCode } from "@/services/studentService";
import { parseApiError } from "@/lib/learner/api";

interface CertificateCodeFormProps {
  email: string;
  onVerified: (session: Awaited<ReturnType<typeof verifyCertificateCode>>) => void;
  onBack: () => void;
}

/** Second step of every certificate sign-in: the 6-digit code sent to the person's email. */
export default function CertificateCodeForm({ email, onVerified, onBack }: CertificateCodeFormProps) {
  const [code, setCode] = useState("");
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState(false);

  const run = async (action: () => Promise<void>) => {
    setBusy(true);
    setError("");
    setNotice("");
    try {
      await action();
    } catch (err) {
      setError(parseApiError(err).message);
    } finally {
      setBusy(false);
    }
  };

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (!/^\d{6}$/.test(code)) return setError("Enter the 6-digit code from your email.");
    run(async () => onVerified(await verifyCertificateCode(email, code)));
  };

  const handleResend = () =>
    run(async () => {
      await resendCertificateCode(email);
      setCode("");
      setNotice("We sent a new code. Older codes no longer work.");
    });

  return (
    <div className="mx-auto w-full max-w-md space-y-5 text-center">
      <div className="mx-auto flex h-14 w-14 items-center justify-center rounded-full border border-brand-500/20 bg-brand-500/10 text-brand-600">
        <FaEnvelope size={20} />
      </div>
      <div className="space-y-2">
        <h2 className="text-2xl font-black tracking-tight text-slate-900">Check your email</h2>
        <p className="text-xs text-slate-500">
          We sent a 6-digit code to <strong className="break-all text-slate-800">{email}</strong>. It is valid for 10 minutes.
        </p>
      </div>

      {error && <p role="alert" className="rounded-xl border border-red-200 bg-red-50 p-3 text-xs font-bold text-red-600">{error}</p>}
      {notice && <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-xs font-bold text-emerald-700">{notice}</p>}

      <form onSubmit={handleSubmit} className="space-y-4" noValidate>
        <input
          id="certificate-code"
          type="text"
          inputMode="numeric"
          autoComplete="one-time-code"
          autoFocus
          aria-label="6-digit code"
          placeholder="000000"
          value={code}
          onChange={(e) => setCode(e.target.value.replace(/\D/g, "").slice(0, 6))}
          className="w-full rounded-xl border border-slate-200 bg-slate-50 py-3 text-center font-mono text-xl tracking-[0.5em] text-slate-900 outline-none transition-all focus:border-brand-500 focus:bg-white"
        />
        <button
          type="submit"
          disabled={busy}
          className="flex w-full cursor-pointer items-center justify-center gap-2 rounded-xl bg-brand-500 py-3.5 text-sm font-bold text-white shadow-md transition-all hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-50"
        >
          {busy && <FaSpinner className="animate-spin" size={14} />}
          {busy ? "Please wait..." : "Continue"}
        </button>
      </form>

      <div className="flex justify-center gap-6 text-xs font-medium">
        <button type="button" onClick={handleResend} disabled={busy} className="cursor-pointer text-brand-600 underline disabled:opacity-50">
          Send a new code
        </button>
        <button type="button" onClick={onBack} disabled={busy} className="cursor-pointer text-slate-500 underline disabled:opacity-50">
          Use a different email
        </button>
      </div>
    </div>
  );
}
