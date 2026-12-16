"use client";

import { useEffect } from "react";
import { useRouter, useSearchParams } from "next/navigation";
import { PageSkeleton } from "@/components/ui/feedback";

/**
 * Alamat lama "Siap Dikirim" (/admin/outbounds/ready). Laravel mengalihkannya
 * ke Serah Terima Paket dengan saringan yang sama; di sini juga.
 */
export default function OutboundsReadyPage() {
  const router = useRouter();
  const params = useSearchParams();

  const qs = params.toString();

  useEffect(() => {
    router.replace(`/outbounds/handover${qs ? `?${qs}` : ""}`);
  }, [qs, router]);

  return <PageSkeleton />;
}
