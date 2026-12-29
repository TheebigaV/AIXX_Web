"use client";

import React, { useState } from "react";
import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import Input from "@/components/form/input/InputField";
import Label from "@/components/form/Label";
import Button from "@/components/ui/button/Button";
import { useLearnerAuth } from "@/context/LearnerAuthContext";
import { forgotPassword, resetPassword } from "@/lib/learner/auth";
import { parseApiError } from "@/lib/learner/api";
import { safeRedirect } from "@/lib/learner/redirect";

/** Learners set or reset their password with a 6-digit code sent to their email. */
export default function ResetPasswordForm() {
  const { login } = useLearnerAuth();
  const router = useRouter();
  const redirectTo = safeRedirect(useSearchParams().get("redirect"), "/my-courses");

  const [step, setStep] = useState<"email" | "code">("email");
  const [email, setEmail] = useState("");
  const [code, setCode] = useState("");
  const [password, setPassword] = useState("");
  const [confirmPassword, setConfirmPassword] = useState("");
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState(false);

  const sendCode = async () => {
    setBusy(true);
    setError("");
    setNotice("");
    try {
      await forgotPassword(email.trim());
      setNotice(`If an account exists for ${email.trim()}, we sent it a 6-digit code. It is valid for 10 minutes.`);
      setStep("code");
    } catch (err) {
      setError(parseApiError(err).message);
    } finally {
      setBusy(false);
    }
  };

  const handleEmail = (e: React.FormEvent) => {
    e.preventDefault();
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.trim())) {
      setError("Enter a valid email address.");
      return;
    }
    sendCode();
  };

  const handleReset = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!/^\d{6}$/.test(code)) return setError("Enter the 6-digit code from your email.");
    if (password.length < 8) return setError("The password must be at least 8 characters.");
    if (password !== confirmPassword) return setError("The passwords do not match.");

    setBusy(true);
    setError("");
    try {
      await resetPassword({ email: email.trim(), otp: code, password });
    } catch (err) {
      setError(parseApiError(err).message);
      setBusy(false);
      return;
    }
    try {
      await login({ email: email.trim(), password });
      router.push(redirectTo);
    } catch {
      // The password was changed; only the automatic sign-in failed.
      router.push(`/signin?redirect=${encodeURIComponent(redirectTo)}`);
    }
  };

  return (
    <section className="flex h-full w-full items-center justify-center px-4 py-10 sm:px-6 lg:px-8">
      <div className="w-full max-w-md space-y-6 rounded-2xl border border-gray-100 bg-white p-8 shadow-sm dark:border-gray-800 dark:bg-gray-900 sm:p-10">
        <div className="space-y-2 text-center">
          <h1 className="text-2xl font-bold text-gray-900 dark:text-white">Set or reset your password</h1>
          {step === "email" && (
            <p className="text-sm text-gray-500 dark:text-gray-400">
              Enter the email you registered with. If you joined through the free certificate, use this to set your first password.
            </p>
          )}
        </div>

        {notice && <p className="text-center text-sm text-green-600" role="status">{notice}</p>}
        {error && <p className="text-center text-sm text-red-600 dark:text-red-400" role="alert">{error}</p>}

        {step === "email" ? (
          <form onSubmit={handleEmail} className="space-y-6" noValidate>
            <div>
              <Label htmlFor="email">Email</Label>
              <Input id="email" type="email" value={email} onChange={(e) => setEmail(e.target.value)} />
            </div>
            <Button className="w-full" size="sm" type="submit" disabled={busy}>{busy ? "Sending..." : "Send code"}</Button>
          </form>
        ) : (
          <form onSubmit={handleReset} className="space-y-5" noValidate>
            <div>
              <Label htmlFor="otp">6-digit code</Label>
              <Input id="otp" type="text" value={code} onChange={(e) => setCode(e.target.value.replace(/\D/g, "").slice(0, 6))} />
            </div>
            <div>
              <Label htmlFor="password">New password</Label>
              <Input id="password" type="password" value={password} onChange={(e) => setPassword(e.target.value)} />
            </div>
            <div>
              <Label htmlFor="confirm-password">Confirm new password</Label>
              <Input id="confirm-password" type="password" value={confirmPassword} onChange={(e) => setConfirmPassword(e.target.value)} />
            </div>
            <Button className="w-full" size="sm" type="submit" disabled={busy}>{busy ? "Please wait..." : "Save password and sign in"}</Button>
            <button type="button" onClick={sendCode} disabled={busy} className="w-full text-center text-sm font-medium text-brand-500 hover:text-brand-600 disabled:opacity-50">
              Send a new code
            </button>
          </form>
        )}

        <p className="text-center text-sm text-gray-600 dark:text-gray-400">
          <Link href={`/signin?redirect=${encodeURIComponent(redirectTo)}`} className="text-brand-500 hover:text-brand-600">Back to sign in</Link>
        </p>
      </div>
    </section>
  );
}
