"use client";

import { useState } from "react";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { FaCheckCircle, FaGraduationCap } from "react-icons/fa";
import { useLearnerAuth } from "@/context/LearnerAuthContext";
import { parseApiError } from "@/lib/learner/api";
import { enrollInCourse } from "@/services/studentService";

interface EnrollPanelProps {
  course: { id: string; title: string; description?: string };
  /** Called after enrolling, instead of showing the success message. */
  onEnrolled?: (learnerName: string) => void;
}

const PRIMARY =
  "flex w-full items-center justify-center rounded-xl bg-brand-500 py-3.5 text-xs font-extrabold text-white shadow-md transition-all hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-50";
const SECONDARY =
  "flex w-full items-center justify-center rounded-xl border border-slate-200 bg-slate-100 py-3.5 text-xs font-bold text-slate-800 transition-all hover:bg-slate-200";

/** Enrols the signed-in learner in a course, or asks the visitor to sign in first. */
export default function EnrollPanel({ course, onEnrolled }: EnrollPanelProps) {
  const { learner, loading, refresh } = useLearnerAuth();
  const pathname = usePathname();
  const [enrolling, setEnrolling] = useState(false);
  const [enrolled, setEnrolled] = useState(false);
  const [error, setError] = useState("");

  const redirect = `redirect=${encodeURIComponent(pathname || "/")}`;

  const handleEnroll = async () => {
    setEnrolling(true);
    setError("");
    try {
      await enrollInCourse(course);
      refresh(); // updates the course count on the dashboard
      if (onEnrolled) onEnrolled(learner?.full_name || "");
      else setEnrolled(true);
    } catch (err) {
      setError(parseApiError(err, "Enrolment failed. Please try again.").message);
    } finally {
      setEnrolling(false);
    }
  };

  if (enrolled) {
    return (
      <div className="space-y-4 py-4 text-center" role="status">
        <FaCheckCircle size={40} className="mx-auto text-emerald-600" />
        <h3 className="text-2xl font-black text-[#191E42]">You&apos;re enrolled</h3>
        <p className="text-sm text-slate-600">
          <strong className="text-slate-900">{course.title}</strong> is now in My Courses.
        </p>
        <Link href="/my-courses" className={PRIMARY}>Go to My Courses</Link>
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <div className="space-y-2 text-center">
        <FaGraduationCap size={36} className="mx-auto text-brand-600" />
        <h3 className="text-xl font-black tracking-tight text-slate-900">Enroll in this course</h3>
        <p className="text-sm text-slate-600">{course.title}</p>
      </div>

      {learner ? (
        <div className="space-y-3">
          <p className="text-center text-sm text-slate-600">
            Signed in as <strong className="text-slate-900">{learner.full_name}</strong> ({learner.email})
          </p>
          {error && <p className="rounded-xl border border-red-200 bg-red-50 px-4 py-2.5 text-xs font-medium text-red-600" role="alert">{error}</p>}
          <button type="button" onClick={handleEnroll} disabled={enrolling} className={PRIMARY}>
            {enrolling ? "Enrolling…" : "Enroll now"}
          </button>
        </div>
      ) : loading ? (
        <p className="text-center text-sm text-slate-500" role="status">Loading…</p>
      ) : (
        <div className="space-y-3">
          <p className="text-center text-sm text-slate-600">Sign in to your learner account to enroll.</p>
          <Link href={`/signin?${redirect}`} className={PRIMARY}>Sign in</Link>
          <Link href={`/signup?${redirect}`} className={SECONDARY}>Create an account</Link>
          <p className="text-center text-xs leading-relaxed text-slate-500">
            Registered for the free certificate and have no password?{" "}
            <Link href={`/reset-password?${redirect}`} className="font-semibold text-brand-600 hover:underline">Set one with your email</Link>.
          </p>
        </div>
      )}
    </div>
  );
}
