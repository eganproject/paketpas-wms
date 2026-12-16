"use client";

import { useRouter, useSearchParams } from "next/navigation";
import { useEffect, useRef } from "react";
import { PageSkeleton } from "@/components/ui/feedback";

/** Alamat lama /admin/reports/owner → Ringkasan Bisnis (filter ikut dibawa). */
export default function OwnerReportRedirect() {
  const router = useRouter();
  const searchParams = useSearchParams();
  const done = useRef(false);

  useEffect(() => {
    if (done.current) return;
    done.current = true;
    const qs = searchParams.toString();
    router.replace(`/reports/ringkasan-bisnis${qs ? `?${qs}` : ""}`);
  }, [router, searchParams]);

  return <PageSkeleton />;
}
