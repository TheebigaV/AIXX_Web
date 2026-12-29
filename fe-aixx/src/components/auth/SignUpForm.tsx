"use client";
import React, { useEffect, useState } from "react";
import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { ChevronLeftIcon, EyeCloseIcon, EyeIcon } from "@/icons";
import Checkbox from "@/components/form/input/Checkbox";
import Input from "@/components/form/input/InputField";
import Label from "@/components/form/Label";
import { register, resendOtp, verifyOtp } from "@/lib/learner/auth";
import { parseApiError } from "@/lib/learner/api";
import { safeRedirect } from "@/lib/learner/redirect";
import { useLearnerAuth } from "@/context/LearnerAuthContext";

// password strength validator
const passwordStrength = (pwd: string) => {
  const minLength = 8;
  const hasUpper = /[A-Z]/.test(pwd);
  const hasLower = /[a-z]/.test(pwd);
  const hasNumber = /[0-9]/.test(pwd);
  const hasSpecial = /[!@#$%^&*]/.test(pwd);
  return minLength <= pwd.length && hasUpper && hasLower && hasNumber && hasSpecial;
};

/** Seconds the resend button stays disabled after each code is sent. */
const RESEND_COOLDOWN = 60;

export default function SignUpForm() {
  const router = useRouter();
  const redirectTo = safeRedirect(useSearchParams().get("redirect"), "/dashboard");
  const { startSession } = useLearnerAuth();

  // Step 1: the sign-up form
  const [name, setName] = useState("");
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [confirmPassword, setConfirmPassword] = useState("");
  const [showPassword, setShowPassword] = useState(false);
  const [showConfirmPassword, setShowConfirmPassword] = useState(false);
  const [isChecked, setIsChecked] = useState(false);
  const [errors, setErrors] = useState<{
    name?: string;
    email?: string;
    password?: string;
    confirmPassword?: string;
    general?: string;
  }>({});
  const [loading, setLoading] = useState(false);

  // Step 2: the emailed 6-digit code
  const [step, setStep] = useState<"form" | "code">("form");
  const [registeredEmail, setRegisteredEmail] = useState("");
  const [code, setCode] = useState("");
  const [codeError, setCodeError] = useState("");
  const [codeNotice, setCodeNotice] = useState("");
  const [verifying, setVerifying] = useState(false);
  const [resending, setResending] = useState(false);
  const [resendAvailableAt, setResendAvailableAt] = useState(0);
  const [now, setNow] = useState(() => Date.now());

  const secondsLeft = Math.max(0, Math.ceil((resendAvailableAt - now) / 1000));

  // Tick once a second while the resend button is waiting.
  useEffect(() => {
    if (resendAvailableAt <= Date.now()) return;
    const timer = window.setInterval(() => {
      const current = Date.now();
      setNow(current);
      if (current >= resendAvailableAt) window.clearInterval(timer);
    }, 1000);
    return () => window.clearInterval(timer);
  }, [resendAvailableAt]);

  const startCooldown = () => {
    const current = Date.now();
    setNow(current);
    setResendAvailableAt(current + RESEND_COOLDOWN * 1000);
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    const newErrors: { name?: string; email?: string; password?: string; confirmPassword?: string } = {};
    if (!name.trim()) {
      newErrors.name = "Full name is required";
    }
    if (!email.includes("@")) {
      newErrors.email = "Invalid email address";
    }
    if (!passwordStrength(password)) {
      newErrors.password = "Password must be at least 8 characters, include upper, lower, number and special character";
    }
    if (password !== confirmPassword) {
      newErrors.confirmPassword = "Passwords do not match";
    }
    setErrors(newErrors);
    if (Object.keys(newErrors).length > 0) return;

    setLoading(true);
    try {
      const response = await register({
        full_name: name.trim(),
        email: email.trim(),
        password,
      });
      // Email verification turned off on the server: already signed in, no code step.
      if (response.token && response.student) {
        await startSession(response.token, response.student);
        router.push(redirectTo);
        return;
      }
      setRegisteredEmail(response.email || email.trim());
      setCode("");
      setCodeError("");
      setCodeNotice("");
      startCooldown();
      setStep("code");
    } catch (error) {
      const { message, fieldErrors } = parseApiError(error, "Registration failed. Please try again.");
      const fieldMessages = {
        name: fieldErrors.full_name?.[0],
        email: fieldErrors.email?.[0],
        password: fieldErrors.password?.[0],
      };
      if (fieldMessages.name || fieldMessages.email || fieldMessages.password) {
        setErrors(fieldMessages);
      } else {
        setErrors({ general: message });
      }
    } finally {
      setLoading(false);
    }
  };

  const handleVerify = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!/^\d{6}$/.test(code)) {
      setCodeError("Enter the 6-digit code from your email");
      return;
    }

    setVerifying(true);
    setCodeError("");
    setCodeNotice("");
    try {
      const response = await verifyOtp({ email: registeredEmail, otp: code });
      await startSession(response.token, response.student);
      router.push(redirectTo);
    } catch (error) {
      const { message, fieldErrors } = parseApiError(error, "Verification failed. Please try again.");
      setCodeError(fieldErrors.otp?.[0] || message);
      setVerifying(false);
    }
  };

  const handleResend = async () => {
    if (secondsLeft > 0 || resending) return;
    setResending(true);
    setCodeError("");
    setCodeNotice("");
    try {
      const response = await resendOtp(registeredEmail);
      setCode("");
      setCodeNotice(response.message || "A new code has been sent to your email.");
      startCooldown();
    } catch (error) {
      setCodeError(parseApiError(error, "Could not send a new code. Please try again.").message);
    } finally {
      setResending(false);
    }
  };

  if (step === "code") {
    return (
      <div className="flex flex-col flex-1 w-full overflow-y-auto no-scrollbar px-4 sm:px-6 lg:px-8 py-10 h-full">
        <div className="w-full max-w-md sm:pt-4 mx-auto mb-5">
          <Link href="/" className="inline-flex items-center text-sm text-gray-500 transition-colors hover:text-gray-700 dark:text-gray-400">
            <ChevronLeftIcon />
            Back to Home
          </Link>
        </div>

        <div className="flex flex-col flex-1 w-full max-w-md mx-auto bg-white dark:bg-gray-900 rounded-2xl shadow-sm border border-gray-100 dark:border-gray-800 p-8 sm:p-10 mb-10">
          <div className="mb-5 sm:mb-8 text-center">
            <h1 className="mb-2 font-semibold text-gray-800 text-title-sm dark:text-white/90 sm:text-title-md">Verify your email</h1>
            <p className="text-sm text-gray-500 dark:text-gray-400">
              We sent a 6-digit code to{" "}
              <span className="font-medium text-gray-800 dark:text-white/90">{registeredEmail}</span>. It is valid for 10 minutes.
            </p>
          </div>

          {codeNotice && (
            <p className="mb-4 text-sm text-green-600 text-center" role="status">{codeNotice}</p>
          )}

          <form onSubmit={handleVerify} className="space-y-5">
            <div>
              <Label htmlFor="otp">Verification code<span className="text-error-500">*</span></Label>
              {/* Same look as <Input>, plus a number keypad and code autofill on phones. */}
              <input
                type="text"
                id="otp"
                name="otp"
                placeholder="Enter the 6-digit code"
                value={code}
                onChange={(e) => {
                  setCode(e.target.value.replace(/\D/g, "").slice(0, 6));
                  if (codeError) setCodeError("");
                }}
                inputMode="numeric"
                autoComplete="one-time-code"
                maxLength={6}
                autoFocus
                aria-invalid={codeError ? true : undefined}
                className="h-11 w-full rounded-lg border appearance-none px-4 py-2.5 text-sm tracking-[0.3em] shadow-theme-xs placeholder:tracking-normal placeholder:text-gray-400 focus:outline-hidden focus:ring-3 bg-transparent text-gray-800 border-gray-300 focus:border-brand-300 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90 dark:placeholder:text-white/30 dark:focus:border-brand-800"
              />
              {codeError && <p className="mt-1 text-sm text-red-500" role="alert">{codeError}</p>}
            </div>

            <div>
              <button type="submit" className="flex items-center justify-center w-full px-4 py-3 text-sm font-medium text-white transition rounded-lg bg-brand-500 shadow-theme-xs hover:bg-brand-600 disabled:opacity-50" disabled={verifying}>
                {verifying ? "Verifying..." : "Verify and continue"}
              </button>
            </div>
          </form>

          <p className="text-sm font-normal text-center text-gray-700 dark:text-gray-400 mt-5">
            Didn&apos;t get the code?{" "}
            <button
              type="button"
              onClick={handleResend}
              disabled={secondsLeft > 0 || resending}
              className="font-medium text-brand-500 hover:text-brand-600 dark:text-brand-400 disabled:cursor-not-allowed disabled:text-gray-400 disabled:hover:text-gray-400"
            >
              {resending ? "Sending..." : secondsLeft > 0 ? `Resend code in ${secondsLeft}s` : "Resend code"}
            </button>
          </p>
        </div>
      </div>
    );
  }

  return (
    <div className="flex flex-col flex-1 w-full overflow-y-auto no-scrollbar px-4 sm:px-6 lg:px-8 py-10 h-full">
      <div className="w-full max-w-md sm:pt-4 mx-auto mb-5">
        <Link href="/" className="inline-flex items-center text-sm text-gray-500 transition-colors hover:text-gray-700 dark:text-gray-400">
          <ChevronLeftIcon />
          Back to Home
        </Link>
      </div>

      <div className="flex flex-col flex-1 w-full max-w-md mx-auto bg-white dark:bg-gray-900 rounded-2xl shadow-sm border border-gray-100 dark:border-gray-800 p-8 sm:p-10 mb-10">
        <div className="mb-5 sm:mb-8 text-center">
          <h1 className="mb-2 font-semibold text-gray-800 text-title-sm dark:text-white/90 sm:text-title-md">Sign Up</h1>
          <p className="text-sm text-gray-500 dark:text-gray-400">Enter your email and password to sign up!</p>
        </div>

        {errors.general && (
          <p className="mb-4 text-sm text-red-500 text-center">{errors.general}</p>
        )}

        <form onSubmit={handleSubmit} className="space-y-5">
          <div>
            <Label>Full Name<span className="text-error-500">*</span></Label>
            <Input type="text" id="name" name="name" placeholder="Enter your full name" value={name} onChange={(e) => setName(e.target.value)} />
            {errors.name && <p className="mt-1 text-sm text-red-500">{errors.name}</p>}
          </div>

          <div>
            <Label>Email<span className="text-error-500">*</span></Label>
            <Input type="email" id="email" name="email" placeholder="Enter your email" value={email} onChange={(e) => setEmail(e.target.value)} />
            {errors.email && <p className="mt-1 text-sm text-red-500">{errors.email}</p>}
          </div>


          <div>
            <Label>Password<span className="text-error-500">*</span></Label>
            <div className="relative">
              <Input placeholder="Enter your password" type={showPassword ? "text" : "password"} value={password} onChange={(e) => setPassword(e.target.value)} />
              <span onClick={() => setShowPassword(!showPassword)} className="absolute z-30 -translate-y-1/2 cursor-pointer right-4 top-1/2">
                {showPassword ? <EyeIcon className="fill-gray-500 dark:fill-gray-400" /> : <EyeCloseIcon className="fill-gray-500 dark:fill-gray-400" />}
              </span>
              {errors.password && <p className="mt-1 text-sm text-red-500">{errors.password}</p>}
            </div>
          </div>

          <div>
            <Label>Confirm Password<span className="text-error-500">*</span></Label>
            <div className="relative">
              <Input placeholder="Confirm your password" type={showConfirmPassword ? "text" : "password"} value={confirmPassword} onChange={(e) => setConfirmPassword(e.target.value)} />
              <span onClick={() => setShowConfirmPassword(!showConfirmPassword)} className="absolute z-30 -translate-y-1/2 cursor-pointer right-4 top-1/2">
                {showConfirmPassword ? <EyeIcon className="fill-gray-500 dark:fill-gray-400" /> : <EyeCloseIcon className="fill-gray-500 dark:fill-gray-400" />}
              </span>
              {errors.confirmPassword && <p className="mt-1 text-sm text-red-500">{errors.confirmPassword}</p>}
            </div>
          </div>

          <div className="flex items-center gap-3">
            <Checkbox className="w-5 h-5" checked={isChecked} onChange={setIsChecked} />
            <p className="inline-block font-normal text-gray-500 dark:text-gray-400">
              By creating an account means you agree to the{' '}<span className="text-gray-800 dark:text-white/90">Terms and Conditions,</span>{' '}and our{' '}<span className="text-gray-800 dark:text-white">Privacy Policy</span>
            </p>
          </div>

          <div>
            <button type="submit" className="flex items-center justify-center w-full px-4 py-3 text-sm font-medium text-white transition rounded-lg bg-brand-500 shadow-theme-xs hover:bg-brand-600 disabled:opacity-50" disabled={loading}>
              {loading ? "Creating account..." : "Sign Up"}
            </button>
          </div>
        </form>

        <p className="text-sm font-normal text-center text-gray-700 dark:text-gray-400 mt-5">
          Already have an account?{' '}
          <Link href="/signin" className="text-brand-500 hover:text-brand-600 dark:text-brand-400 font-medium">
            Sign in here
          </Link>
        </p>
      </div>

    </div>
  );
}
