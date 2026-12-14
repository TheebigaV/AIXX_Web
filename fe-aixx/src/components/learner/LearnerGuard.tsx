"use client";

import { useEffect } from "react";
import { usePathname, useRouter } from "next/navigation";
import { useLearnerAuth } from "@/context/LearnerAuthContext";

/** Route guard for every signed-in learner page. Redirects to /signin and returns here afterwards. */
export default function LearnerGuard({ children }: { children: React.ReactNode }) {
  const { isAuthenticated, loading } = useLearnerAuth();
  const router = useRouter();
  const pathname = usePathname();

  useEffect(() => {
    if (!loading && !isAuthenticated) {
      router.replace(`/signin?redirect=${encodeURIComponent(pathname || "/")}`);
    }
  }, [loading, isAuthenticated, router, pathname]);

  if (loading || !isAuthenticated) {
    return (
      <div className="flex min-h-[50vh] items-center justify-center text-sm text-gray-500" role="status">
        Loading…
      </div>
    );
  }
  return <>{children}</>;
}