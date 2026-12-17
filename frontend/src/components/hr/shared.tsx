"use client";

import { useState, type ReactNode } from "react";
import { Icons } from "@/components/icons";
import { Badge, type BadgeTone } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { DescriptionList } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import type { Column } from "@/components/ui/data-table";
import { Modal } from "@/components/ui/dialog";
import { EmptyState } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Input, Textarea } from "@/components/ui/input";
import { MoneyInput, formatMoneyInput } from "@/components/ui/money-input";
import { Sheet } from "@/components/ui/sheet";
import { useAdminAction } from "@/hooks/use-admin-action";
import { formatDate, formatDateTime, formatNumber, formatRupiah } from "@/lib/format";
import { cn } from "@/lib/utils";

/* ------------------------------------------------------------------ tipe -- */

export type RequestType = "leave" | "overtime" | "correction" | "shift_change" | "reimbursement" | "loan";
export type RequestStatus = "pending" | "approved" | "rejected" | "cancelled" | "paid_off";

export interface ApprovalStep {
  level: number;
  kind_label: string;
  status: "waiting" | "pending" | "approved" | "rejected" | "skipped" | "cancelled";
  status_label: string;
  approver: string | null;
  decided_by: string | null;
  decided_at: string | null;
  note: string | null;
}

/** Satu baris RequestPresenter::one (bentuk sama untuk semua jenis pengajuan). */
export interface HrRequest {
  key: string;
  type: RequestType;
  type_label: string;
  id: number;
  code: string | null;
  employee: { id: number; code: string; name: string; position: string | null } | null;
  summary: string;
  reason: string | null;
  status: RequestStatus;
  status_label: string;
  status_tone: string;
  rejection_reason: string | null;
  created_at: string | null;
  decided_at: string | null;
  requested_by: string | null;
  has_attachment: boolean;
  attachment_url: string | null;
  details: Record<string, unknown>;
  approvals: ApprovalStep[];
  can_decide: boolean;
  can_cancel: boolean;
  /** Kasbon: sisa & cicilan terbayar (daftar kasbon). */
  remaining?: number | null;
  paid_count?: number;
}

export interface EmployeeOption {
  id: number;
  code: string;
  name: string;
  position: string | null;
}

export interface NamedOption {
  id: number;
  name: string;
}

/* ----------------------------------------------------------------- label -- */

export const REQUEST_TYPES: Array<{ value: RequestType; label: string }> = [
  { value: "leave", label: "Cuti / Izin" },
  { value: "overtime", label: "Lembur" },
  { value: "correction", label: "Koreksi Absen" },
  { value: "shift_change", label: "Tukar Shift" },
  { value: "reimbursement", label: "Reimbursement" },
  { value: "loan", label: "Kasbon" },
];

export const STATUS_OPTIONS: Array<{ value: Exclude<RequestStatus, "paid_off">; label: string }> = [
  { value: "pending", label: "Menunggu" },
  { value: "approved", label: "Disetujui" },
  { value: "rejected", label: "Ditolak" },
  { value: "cancelled", label: "Dibatalkan" },
];

const TONES: BadgeTone[] = ["neutral", "success", "warning", "danger", "info", "brand", "dark", "purple"];

export function toneOf(value: string | null | undefined): BadgeTone {
  return TONES.includes(value as BadgeTone) ? (value as BadgeTone) : "neutral";
}

export function StatusBadge({ request }: { request: Pick<HrRequest, "status_label" | "status_tone"> }) {
  return <Badge tone={toneOf(request.status_tone)}>{request.status_label}</Badge>;
}

/** Chip status dengan jumlah, untuk FilterChips. */
export function statusChips(counts: Record<string, number> | undefined, extra: Array<{ value: string; label: string }> = []) {
  const total = counts ? Object.values(counts).reduce((sum, n) => sum + Number(n || 0), 0) : undefined;
  return [
    { value: "", label: "Semua status", count: total },
    ...[...STATUS_OPTIONS, ...extra].map((s) => ({ value: s.value, label: s.label, count: counts ? Number(counts[s.value] ?? 0) : undefined })),
  ];
}

const str = (v: unknown) => (v === null || v === undefined || v === "" ? null : String(v));
const num = (v: unknown) => (v === null || v === undefined || v === "" ? null : Number(v));

/** Tanggal yang paling mewakili pengajuan. */
export function requestDate(r: HrRequest): string {
  const d = r.details;
  return str(d.period_label) ?? (str(d.date) ? formatDate(str(d.date)) : "—");
}

/** Ringkasan isi pengajuan per jenis (satu baris). */
export function requestWhat(r: HrRequest): string {
  const d = r.details;
  switch (r.type) {
    case "leave":
      return [str(d.leave_type), d.is_half_day ? "½ hari" : num(d.days) !== null ? `${formatNumber(d.days)} hari` : null].filter(Boolean).join(" · ");
    case "overtime":
      return [str(d.time_range), str(d.duration_label), str(d.compensation_label)].filter(Boolean).join(" · ");
    case "correction":
      return [d.check_in ? `Masuk ${d.check_in}` : null, d.check_out ? `Pulang ${d.check_out}` : null].filter(Boolean).join(" · ");
    case "shift_change":
      return `${str(d.from) ?? "?"} → ${str(d.to) ?? "?"}`;
    case "reimbursement":
      return [str(d.type), formatRupiah(d.payable_amount ?? d.amount)].filter(Boolean).join(" · ");
    case "loan":
      return [str(d.kind_label), formatRupiah(d.principal), num(d.installments) ? `${d.installments}× cicilan` : null].filter(Boolean).join(" · ");
    default:
      return r.summary;
  }
}

/* ------------------------------------------------------------ komponen -- */

export function EmployeeCell({ employee, sub }: { employee: HrRequest["employee"]; sub?: ReactNode }) {
  return (
    <div className="min-w-0">
      <p className="truncate font-medium text-ink">{employee?.name ?? "—"}</p>
      <p className="truncate text-[11px] text-stone-400">{sub ?? (employee?.position || employee?.code)}</p>
    </div>
  );
}

/** Kolom bersama tabel pengajuan. `withType` menampilkan kolom jenis. */
export function requestColumns({ withType = false, extra = [] }: { withType?: boolean; extra?: Column<HrRequest>[] } = {}): Column<HrRequest>[] {
  return [
    { key: "employee", header: "Karyawan", sortKey: "employee", primary: true, cell: (r) => <EmployeeCell employee={r.employee} /> },
    ...(withType ? [{ key: "type", header: "Jenis", cell: (r: HrRequest) => <Badge tone="neutral">{r.type_label}</Badge> }] : []),
    { key: "date", header: "Tanggal", sortKey: withType ? undefined : "date", cell: (r) => <span className="whitespace-nowrap text-stone-700">{requestDate(r)}</span> },
    {
      key: "what",
      header: "Rincian",
      cell: (r) => (
        <span className="block max-w-xs truncate text-stone-700" title={r.reason ?? undefined}>
          {requestWhat(r) || "—"}
        </span>
      ),
    },
    ...extra,
    { key: "status", header: "Status", cell: (r) => <StatusBadge request={r} /> },
    { key: "created", header: "Diajukan", sortKey: withType ? undefined : "created", hideOnMobile: true, cell: (r) => <span className="whitespace-nowrap text-xs text-stone-500">{formatDateTime(r.created_at)}</span> },
  ];
}

/** Urutan tingkat persetujuan. */
export function ApprovalTimeline({ steps }: { steps: ApprovalStep[] }) {
  if (!steps.length) return <p className="text-sm text-stone-500">Langsung disetujui (dicatat admin atau alur tanpa persetujuan).</p>;
  return (
    <ol className="space-y-3">
      {steps.map((s) => {
        const done = s.status === "approved" || s.status === "skipped";
        const bad = s.status === "rejected";
        return (
          <li key={s.level} className="flex gap-3">
            <span
              className={cn(
                "mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-full text-[11px] font-semibold",
                done ? "bg-emerald-100 text-emerald-700" : bad ? "bg-red-100 text-red-700" : s.status === "pending" ? "bg-amber-100 text-amber-700" : "bg-stone-100 text-stone-500",
              )}
              aria-hidden="true"
            >
              {done ? <Icons.check className="size-3.5" /> : bad ? <Icons.close className="size-3.5" /> : s.level}
            </span>
            <div className="min-w-0 text-sm">
              <p className="font-medium text-ink">
                {s.kind_label}
                {s.approver ? <span className="font-normal text-stone-500"> · {s.approver}</span> : null}
              </p>
              <p className="text-xs text-stone-500">
                {s.status_label}
                {s.decided_by ? ` oleh ${s.decided_by}` : ""}
                {s.decided_at ? ` · ${formatDateTime(s.decided_at)}` : ""}
              </p>
              {s.note ? <p className="mt-0.5 text-xs text-stone-600">“{s.note}”</p> : null}
            </div>
          </li>
        );
      })}
    </ol>
  );
}

/** Rincian satu pengajuan untuk panel samping. */
export function RequestDetail({ request: r }: { request: HrRequest }) {
  const d = r.details;
  const items: Array<{ label: ReactNode; value: ReactNode; hidden?: boolean }> = [
    { label: "Karyawan", value: [r.employee?.name, r.employee?.code].filter(Boolean).join(" · ") },
    { label: "Jenis", value: r.type_label },
    { label: "Nomor", value: r.code, hidden: !r.code },
    { label: "Tanggal", value: requestDate(r) },
    { label: "Rincian", value: requestWhat(r) || "—" },
  ];
  if (r.type === "overtime") {
    items.push({ label: "Durasi diajukan", value: `${formatNumber(d.planned_minutes)} menit` });
    items.push({ label: "Durasi disetujui", value: d.approved_minutes ? `${formatNumber(d.approved_minutes)} menit` : "Sesuai pengajuan", hidden: r.status !== "approved" });
  }
  if (r.type === "reimbursement") {
    items.push({ label: "Diajukan", value: formatRupiah(d.amount) });
    items.push({ label: "Disetujui", value: formatRupiah(d.approved_amount ?? d.amount), hidden: r.status !== "approved" });
    items.push({ label: "Pembayaran", value: [str(d.payout_label), str(d.pay_status_label)].filter(Boolean).join(" · ") });
  }
  if (r.type === "loan") {
    items.push({ label: "Cicilan", value: `${formatRupiah(d.installment_amount)} × ${formatNumber(d.installments)} mulai ${str(d.start_period) ?? "-"}` });
    if (r.remaining !== undefined && r.remaining !== null) items.push({ label: "Sisa", value: formatRupiah(r.remaining) });
  }
  items.push(
    { label: "Alasan", value: r.reason || "—" },
    { label: "Status", value: <StatusBadge request={r} /> },
    { label: "Alasan ditolak", value: r.rejection_reason, hidden: !r.rejection_reason },
    {
      label: "Lampiran",
      value: r.attachment_url ? (
        <a href={r.attachment_url} target="_blank" rel="noopener" className="font-medium text-sky-700 hover:underline">
          Lihat lampiran
        </a>
      ) : (
        "—"
      ),
    },
    { label: "Diajukan", value: `${formatDateTime(r.created_at)}${r.requested_by ? ` oleh ${r.requested_by}` : ""}` },
  );

  return (
    <div className="space-y-5">
      <DescriptionList items={items} />
      <div>
        <p className="mb-2 text-xs font-semibold tracking-wide text-stone-500 uppercase">Persetujuan</p>
        <ApprovalTimeline steps={r.approvals} />
      </div>
    </div>
  );
}

/**
 * Tombol Setujui / Tolak / Batalkan untuk satu pengajuan. Lembur dan
 * reimbursement bisa disetujui dengan jumlah lebih kecil.
 */
export function RequestActions({ request: r, onDone }: { request: HrRequest; onDone?: () => void }) {
  const action = useAdminAction({ followRedirect: false });
  const confirm = useConfirm();
  const [mode, setMode] = useState<"approve" | "reject" | null>(null);
  const [note, setNote] = useState("");
  const [amount, setAmount] = useState("");
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const base = `/admin/hr-requests/${r.type}/${r.id}`;
  const adjustable = r.type === "overtime" || r.type === "reimbursement";

  const close = () => {
    setMode(null);
    setNote("");
    setAmount("");
    setErrors({});
  };
  const done = () => {
    close();
    onDone?.();
  };

  const submit = () => {
    if (mode === "approve") {
      const body: Record<string, unknown> = { note: note || undefined };
      if (amount && r.type === "overtime") body.approved_minutes = Number(amount);
      if (amount && r.type === "reimbursement") body.approved_amount = Number(amount);
      action.mutate({ method: "POST", path: `${base}/approve`, body }, { onSuccess: done, onError: (e) => setErrors(e.errors ?? {}) });
    } else if (mode === "reject") {
      action.mutate({ method: "POST", path: `${base}/reject`, body: { reason: note } }, { onSuccess: done, onError: (e) => setErrors(e.errors ?? {}) });
    }
  };

  const cancel = async () => {
    const ok = await confirm({
      title: "Batalkan pengajuan ini?",
      description: r.status === "approved" ? "Pengajuan yang sudah disetujui akan dicabut dan dampaknya dibatalkan (jadwal, absen, saldo)." : "Pengajuan ditarik dan tidak diproses lagi.",
      confirmLabel: "Batalkan pengajuan",
      danger: true,
    });
    if (ok) action.mutate({ method: "POST", path: `${base}/cancel`, body: {} }, { onSuccess: () => onDone?.() });
  };

  if (!r.can_decide && !r.can_cancel) return null;

  return (
    <>
      <div className="flex flex-wrap justify-end gap-2">
        {r.can_cancel ? (
          <Button variant="ghost" onClick={cancel} loading={action.isPending && mode === null}>
            Batalkan
          </Button>
        ) : null}
        {r.can_decide ? (
          <>
            <Button variant="danger-outline" onClick={() => setMode("reject")}>
              <Icons.close /> Tolak
            </Button>
            <Button onClick={() => setMode("approve")}>
              <Icons.check /> Setujui
            </Button>
          </>
        ) : null}
      </div>
      <Modal
        open={mode !== null}
        onOpenChange={(open) => (!open ? close() : undefined)}
        title={mode === "approve" ? "Setujui pengajuan" : "Tolak pengajuan"}
        description={`${r.type_label} · ${r.employee?.name ?? ""} · ${requestDate(r)}`}
        size="sm"
        footer={
          <>
            <Button variant="secondary" onClick={close}>
              Batal
            </Button>
            <Button variant={mode === "reject" ? "danger" : "primary"} onClick={submit} loading={action.isPending}>
              {mode === "approve" ? "Setujui" : "Tolak"}
            </Button>
          </>
        }
      >
        <div className="space-y-4">
          {mode === "approve" && adjustable ? (
            <Field
              label={r.type === "overtime" ? "Menit disetujui" : "Jumlah disetujui"}
              hint={r.type === "overtime" ? `Kosongkan untuk menyetujui ${formatNumber(r.details.planned_minutes)} menit.` : `Kosongkan untuk menyetujui ${formatRupiah(r.details.amount)}.`}
              error={errors.approved_minutes?.[0] ?? errors.approved_amount?.[0]}
            >
              {r.type === "overtime" ? (
                <Input type="number" inputMode="numeric" min={1} value={amount} onChange={(e) => setAmount(e.target.value)} placeholder={String(r.details.planned_minutes ?? "")} />
              ) : (
                <MoneyInput value={amount} onValueChange={setAmount} placeholder={formatMoneyInput(r.details.amount as string | number | null | undefined)} />
              )}
            </Field>
          ) : null}
          <Field label={mode === "reject" ? "Alasan penolakan" : "Catatan (opsional)"} required={mode === "reject"} error={errors.reason?.[0] ?? errors.note?.[0] ?? errors.status?.[0]}>
            <Textarea rows={3} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />
          </Field>
        </div>
      </Modal>
    </>
  );
}

export function employeeOptions(employees: EmployeeOption[] | undefined) {
  return (employees ?? []).map((e) => ({ value: String(e.id), label: `${e.name}${e.position ? ` · ${e.position}` : ""}` }));
}

export function namedOptions(items: NamedOption[] | undefined) {
  return (items ?? []).map((i) => ({ value: String(i.id), label: i.name }));
}

/** Panel samping satu pengajuan (dipakai semua daftar pengajuan). */
export function RequestSheet({ rows, open, onClose, breadcrumb, extraFooter }: { rows: HrRequest[]; open: string | null; onClose: () => void; breadcrumb: ReactNode; extraFooter?: (r: HrRequest) => ReactNode }) {
  const row = rows.find((r) => r.key === open || String(r.id) === open);
  return (
    <Sheet
      open={open !== null}
      onOpenChange={(value) => (!value ? onClose() : undefined)}
      title={row ? `${row.type_label} · ${row.employee?.name ?? ""}` : "Pengajuan"}
      breadcrumb={breadcrumb}
      footer={
        row ? (
          <div className="flex flex-wrap justify-end gap-2">
            {extraFooter?.(row)}
            <RequestActions request={row} onDone={onClose} />
          </div>
        ) : null
      }
    >
      {row ? <RequestDetail request={row} /> : <EmptyState icon={Icons.clipboard} title="Pengajuan tidak ada di halaman ini" description="Tutup panel lalu pilih dari daftar." />}
    </Sheet>
  );
}
