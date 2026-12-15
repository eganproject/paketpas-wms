"use client";

import Link from "next/link";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { useConfirm } from "@/components/ui/confirm";
import { useAdminAction } from "@/hooks/use-admin-action";
import { formatDateTime, formatRelative } from "@/lib/format";
import { cn } from "@/lib/utils";
import type { ApprovalDocument } from "./types";

/**
 * Kotak status persetujuan (admin/partials/approval-status.blade.php).
 */
export function ApprovalStatusBox({ document }: { document: ApprovalDocument }) {
  const tone = document.is_posted ? "posted" : document.is_pending ? "pending" : document.is_rejected ? "rejected" : "draft";
  const Icon = { posted: Icons.circleCheck, pending: Icons.clock, rejected: Icons.circleX, draft: Icons.clipboard }[tone];

  return (
    <div
      className={cn(
        "rounded-xl p-4 ring-1 ring-inset",
        {
          posted: "bg-emerald-50 ring-emerald-200",
          pending: "bg-amber-50 ring-amber-200",
          rejected: "bg-red-50 ring-red-200",
          draft: "bg-stone-50 ring-stone-200",
        }[tone],
      )}
    >
      <div className="flex items-center gap-2">
        <Icon
          aria-hidden="true"
          className={cn("size-5", { posted: "text-emerald-600", pending: "text-amber-600", rejected: "text-red-600", draft: "text-stone-400" }[tone])}
        />
        <p className={cn("text-sm font-semibold", { posted: "text-emerald-700", pending: "text-amber-800", rejected: "text-red-700", draft: "text-ink" }[tone])}>
          {document.status_label}
        </p>
      </div>
      <p className="mt-1.5 text-xs text-stone-600">
        {tone === "posted" ? (
          <>
            Disetujui {formatDateTime(document.approved_at, "")}
            {document.approver ? ` oleh ${document.approver.name}` : ""} · stok sudah diperbarui.
          </>
        ) : tone === "pending" ? (
          <>
            Diajukan {document.submitted_at ? formatRelative(document.submitted_at) : ""}
            {document.submitter ? ` oleh ${document.submitter.name}` : ""}. Stok belum berubah sampai disetujui.
          </>
        ) : tone === "rejected" ? (
          <>
            Ditolak {formatDateTime(document.rejected_at, "")}
            {document.rejecter ? ` oleh ${document.rejecter.name}` : ""}.
          </>
        ) : (
          "Belum diajukan. Stok belum berubah."
        )}
      </p>
      {tone === "posted" ? (
        <p className="mt-2 rounded-lg bg-white/70 px-3 py-2 text-xs text-emerald-800 ring-1 ring-inset ring-emerald-200">
          Dokumen ini final dan tidak bisa diubah lagi.{" "}
          <Can ability="adjustments.create" fallback="Bila angkanya keliru, ajukan penyesuaian stok ke petugas berwenang.">
            Bila angkanya keliru, buat{" "}
            <Link href="/adjustments/create" className="font-semibold underline underline-offset-2">
              penyesuaian stok
            </Link>
            .
          </Can>
        </p>
      ) : null}
      {tone === "rejected" && document.rejection_reason ? (
        <p className="mt-2 rounded-lg bg-white/70 px-3 py-2 text-xs text-red-800 ring-1 ring-inset ring-red-200">
          <span className="font-semibold">Alasan:</span> {document.rejection_reason}
        </p>
      ) : null}
    </div>
  );
}

/**
 * Tombol Setujui dan Tarik Kembali untuk dokumen yang sedang diajukan
 * (admin/partials/approval-actions.blade.php).
 */
export function ApprovalActions({ document, prefix }: { document: ApprovalDocument; prefix: "inbounds" | "outbounds" }) {
  const { can } = useSession();
  const confirm = useConfirm();
  // back() di Laravel menunjuk halaman ini sendiri: cukup muat ulang data.
  const action = useAdminAction({ followRedirect: false });

  if (!document.is_pending) return null;

  const approve = async () => {
    const ok = await confirm({
      title: "Setujui dokumen ini?",
      description: "Stok langsung berubah sesuai dokumen dan persetujuan tidak bisa dibatalkan.",
      confirmLabel: "Ya, setujui",
    });
    if (ok) action.mutate({ method: "POST", path: `/admin/${prefix}/${document.id}/approve` });
  };

  const withdraw = async () => {
    const ok = await confirm({
      title: "Tarik kembali pengajuan ini?",
      description: "Dokumen kembali menjadi draft dan bisa diubah lagi.",
      confirmLabel: "Ya, tarik kembali",
    });
    if (ok) action.mutate({ method: "POST", path: `/admin/${prefix}/${document.id}/withdraw` });
  };

  return (
    <>
      {can(`${prefix}.approve`) ? (
        <Button variant="primary" onClick={approve} loading={action.isPending && action.variables?.path.endsWith("/approve")}>
          <Icons.check /> Setujui
        </Button>
      ) : null}
      {can(`${prefix}.post`) ? (
        <Button variant="secondary" onClick={withdraw} loading={action.isPending && action.variables?.path.endsWith("/withdraw")}>
          <Icons.refresh /> Tarik Kembali
        </Button>
      ) : null}
    </>
  );
}
