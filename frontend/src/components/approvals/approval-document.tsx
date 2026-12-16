"use client";

import Link from "next/link";
import { useState, type FormEvent } from "react";
import { useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { Field } from "@/components/ui/field";
import { Textarea } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { formatDate, formatNumber, formatRelative } from "@/lib/format";
import { linkHref } from "@/lib/routes";

export interface ApprovalItem {
  id: number;
  quantity: number;
  good_quantity?: number | null;
  damaged_quantity?: number | null;
  product?: { id: number; sku: string; name: string; unit?: string | null } | null;
}

export interface ApprovalDocument {
  id: number;
  code: string;
  date: string | null;
  submitted_at: string | null;
  submitter?: { id: number; name: string } | null;
  items?: ApprovalItem[];
}

export interface ApprovalGroupConfig {
  key: string;
  label: string;
  permission: string;
  route: string;
}

/** admin.inbounds.show → /admin/inbounds/{id} (alamat halaman dokumen di Blade). */
export function documentPath(route: string, id: number): string {
  const segment = route.replace(/^admin\./, "").replace(/\.show$/, "").replace(/\./g, "/");
  return `/admin/${segment}/${id}`;
}

/** Jumlah hilang di penerimaan retur (ReturnReceiptItem::missingQuantity). */
function missingQuantity(item: ApprovalItem): number {
  return Math.max(0, Number(item.quantity) - Number(item.good_quantity ?? 0) - Number(item.damaged_quantity ?? 0));
}

function ItemLine({ item, isReturn }: { item: ApprovalItem; isReturn: boolean }) {
  const damaged = Number(item.damaged_quantity ?? 0);
  const missing = isReturn ? missingQuantity(item) : 0;
  return (
    <li className="flex flex-wrap items-center gap-2 rounded-lg border border-line px-2.5 py-1.5">
      {item.product ? <Sku value={item.product.sku} /> : null}
      <span className="min-w-0 flex-1 truncate text-xs text-stone-700">{item.product?.name}</span>
      {isReturn && damaged > 0 ? <Badge tone="danger">{formatNumber(damaged)} rusak</Badge> : null}
      {isReturn && missing > 0 ? <Badge tone="warning">{formatNumber(missing)} hilang</Badge> : null}
      <span className="shrink-0 text-xs font-semibold text-ink tabular">
        {formatNumber(item.quantity)} {item.product?.unit}
      </span>
    </li>
  );
}

function Decision({ group, document, filter }: { group: ApprovalGroupConfig; document: ApprovalDocument; filter: string }) {
  const [rejecting, setRejecting] = useState(false);
  const [reason, setReason] = useState("");
  const [error, setError] = useState<string | undefined>();
  const approve = useAdminAction({ followRedirect: false });
  const reject = useAdminAction({ followRedirect: false });
  const confirm = useConfirm();
  const base = `/admin/approvals/${group.key}/${document.id}`;
  const extra = filter ? { filter } : {};

  const submitReject = (event: FormEvent) => {
    event.preventDefault();
    setError(undefined);
    reject.mutate(
      { method: "POST", path: `${base}/reject`, body: { rejection_reason: reason, ...extra } },
      { onError: (e) => (e.isValidation ? setError(e.errors.rejection_reason?.[0] ?? e.message) : undefined) },
    );
  };

  if (rejecting) {
    return (
      <form onSubmit={submitReject} className="space-y-2">
        <Field label="Alasan penolakan" error={error}>
          <Textarea rows={2} required maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} placeholder="Alasan penolakan…" autoFocus />
        </Field>
        <div className="flex gap-2">
          <Button type="submit" variant="danger" size="sm" className="flex-1" loading={reject.isPending}>
            Tolak Dokumen
          </Button>
          <Button type="button" variant="secondary" size="sm" className="flex-1" onClick={() => setRejecting(false)}>
            Batal
          </Button>
        </div>
      </form>
    );
  }

  return (
    <div className="flex flex-col gap-2">
      <Button
        variant="primary"
        className="w-full"
        loading={approve.isPending}
        onClick={async () => {
          const ok = await confirm({ title: `Setujui ${document.code}?`, description: "Saldo stok langsung berubah sesuai dokumen ini.", confirmLabel: "Ya, setujui" });
          if (ok) approve.mutate({ method: "POST", path: `${base}/approve`, body: extra });
        }}
        aria-label={`Setujui ${document.code}`}
      >
        <Icons.check /> Setujui
      </Button>
      <Button variant="danger-outline" className="w-full" onClick={() => setRejecting(true)} aria-label={`Tolak ${document.code}`}>
        <Icons.close /> Tolak
      </Button>
    </div>
  );
}

/** Kartu satu dokumen yang menunggu persetujuan, dengan panel keputusan. */
export function ApprovalDocumentCard({ group, document, filter }: { group: ApprovalGroupConfig; document: ApprovalDocument; filter: string }) {
  const { can } = useSession();
  const items = document.items ?? [];

  return (
    <Card className="flex flex-col gap-4 p-4 sm:flex-row sm:items-start sm:p-5" data-approval-document={`${group.key}-${document.id}`}>
      <div className="min-w-0 flex-1">
        <div className="flex flex-wrap items-center gap-2">
          <Link href={linkHref(documentPath(group.route, document.id))} className="font-mono text-sm font-semibold text-ink underline-offset-4 hover:underline">
            {document.code}
          </Link>
          <Badge tone="warning">
            <Icons.clock className="size-3" /> Menunggu persetujuan
          </Badge>
        </div>
        <p className="mt-1 text-xs text-stone-500">
          Diajukan {document.submitted_at ? formatRelative(document.submitted_at) : "-"}
          {document.submitter ? ` oleh ${document.submitter.name}` : null} · {formatDate(document.date)}
        </p>
        {items.length > 0 ? (
          <ul className="mt-3 space-y-1.5" aria-label={`Isi ${document.code}`}>
            {items.map((item) => (
              <ItemLine key={item.id} item={item} isReturn={group.key === "return"} />
            ))}
          </ul>
        ) : null}
      </div>

      <div className="w-full shrink-0 sm:w-52">
        {can(group.permission) ? (
          <Decision group={group} document={document} filter={filter} />
        ) : (
          <p className="text-xs text-stone-400">Anda tidak berwenang memutuskan dokumen ini.</p>
        )}
      </div>
    </Card>
  );
}
