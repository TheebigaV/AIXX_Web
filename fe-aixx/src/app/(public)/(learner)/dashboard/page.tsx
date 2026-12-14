"use client";

import Link from "next/link";
import { useLearnerAuth } from "@/context/LearnerAuthContext";

/**
 * Dashboard shell. Cards for module results, competency profile, next steps, badges,
 * career passport and assignments are added in the next phase (items 7, 10, 11).
 */
export default function DashboardPage() {
  const { learner, me } = useLearnerAuth();
  const aiks = me?.aiks;

  return (
    <div className="space-y-6">
      <h1 className="text-2xl font-bold text-gray-900">Welcome back, {learner?.full_name?.split(" ")[0]}</h1>

      <div className="grid gap-4 sm:grid-cols-2">
        <div className="rounded-2xl border border-gray-100 bg-white p-6 shadow-sm">
          <p className="text-sm text-gray-500">AI Knowledge Scale</p>
          {aiks ? (
            <>
              <p className="mt-2 text-4xl font-bold text-brand-600">{aiks.score}</p>
              <p className="text-sm text-gray-600">{aiks.level}</p>
            </>
          ) : (
            <p className="mt-2 text-sm text-gray-600">Complete an assessment to get your score.</p>
          )}
        </div>
        <div className="rounded-2xl border border-gray-100 bg-white p-6 shadow-sm">
          <p className="text-sm text-gray-500">Enrolled courses</p>
          <p className="mt-2 text-4xl font-bold text-gray-900">{me?.entitlements?.enrolled_courses?.length ?? 0}</p>
          <Link href="/my-courses" className="text-sm font-medium text-brand-500">Go to My Courses →</Link>
        </div>
      </div>
    </div>
  );
}