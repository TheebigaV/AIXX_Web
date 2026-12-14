"use client";

import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import LearnerGuard from "./LearnerGuard";
import { useLearnerAuth } from "@/context/LearnerAuthContext";

// Add entries here as each learner area ships (Certificates, Career, Jobs, Roadmap, Organisation).
const MENU = [
  { label: "Dashboard", href: "/dashboard" },
  { label: "My Courses", href: "/my-courses" },
  { label: "Profile", href: "/profile" },
];

export default function LearnerLayoutShell({ children }: { children: React.ReactNode }) {
  const pathname = usePathname();
  const router = useRouter();
  const { learner, logout } = useLearnerAuth();

  return (
    <LearnerGuard>
      <div className="mx-auto w-full max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
        <div className="mb-6 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-gray-100 bg-white p-4 shadow-sm">
          <div>
            <p className="text-xs uppercase tracking-wide text-gray-400">Signed in</p>
            <p className="text-base font-semibold text-gray-900">{learner?.full_name}</p>
            <p className="text-xs text-gray-500">{learner?.registration_id}</p>
          </div>
          <button
            onClick={async () => {
              await logout();
              router.push("/signin");
            }}
            className="rounded-lg border border-gray-200 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50"
          >
            Sign out
          </button>
        </div>

        <div className="grid gap-6 lg:grid-cols-[220px_1fr]">
          <nav aria-label="Learner menu" className="flex gap-1 overflow-x-auto lg:flex-col lg:overflow-visible">
            {MENU.map((item) => {
              const active = pathname === item.href || pathname?.startsWith(item.href + "/");
              return (
                <Link
                  key={item.href}
                  href={item.href}
                  aria-current={active ? "page" : undefined}
                  className={`whitespace-nowrap rounded-lg px-4 py-2.5 text-sm font-medium transition ${
                    active ? "bg-brand-50 text-brand-600" : "text-gray-600 hover:bg-gray-50"
                  }`}
                >
                  {item.label}
                </Link>
              );
            })}
          </nav>
          <div className="min-w-0">{children}</div>
        </div>
      </div>
    </LearnerGuard>
  );
}