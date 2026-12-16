"use client";

import Link from "next/link";
import { Alert } from "@/components/ui/feedback";
import { formatDate } from "@/lib/format";
import type { SessionData } from "@/lib/types";

export function BillingBanner({ session, forcedReadOnly }: { session: SessionData | undefined; forcedReadOnly: boolean }) {
  const billing = session?.billing;
  const canSee = session?.permissions.includes("billing.view");
  const readOnly = forcedReadOnly || billing?.read_only;

  if (readOnly) {
    return (
      <Alert tone="danger" className="mb-5">
        Langganan {billing?.status_label?.toLowerCase() ?? "tidak aktif"}: data hanya bisa dilihat dan tetap aman.{" "}
        {canSee ? (
          <Link href="/billing" className="font-semibold underline">
            Buka Langganan
          </Link>
        ) : null}
      </Alert>
    );
  }
  if (billing?.past_due) {
    return (
      <Alert tone="warning" className="mb-5">
        Tagihan langganan lewat jatuh tempo. Akun hanya bisa dilihat mulai {formatDate(billing.grace_ends_at)} bila belum dibayar.{" "}
        {canSee ? (
          <Link href="/billing" className="font-semibold underline">
            Bayar
          </Link>
        ) : null}
      </Alert>
    );
  }
  return null;
}
