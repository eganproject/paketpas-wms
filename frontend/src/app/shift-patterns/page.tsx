"use client";

import Link from "next/link";
import { useState } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { Modal } from "@/components/ui/dialog";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { Checkbox, Input, Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

interface Pattern {
  id: number;
  name: string;
  description: string | null;
  cycle: Array<number | null>;
  is_active: boolean;
  employees_count: number;
  cycle_days: number | null;
}

interface Shift {
  id: number;
  name: string;
  start_time: string;
  end_time: string;
  is_active: boolean;
}

interface PatternsIndex {
  patterns: Pattern[];
  shifts: Shift[];
}

const MAX_DAYS = 31;

/** Pola Shift: putaran shift berulang (mis. 2 pagi, 2 malam, 2 libur). */
export default function ShiftPatternsPage() {
  const { query, get, update } = useQueryState();
  const { can } = useSession();
  const confirm = useConfirm();
  const { data, isLoading, error, refetch } = useAdminPage<PatternsIndex>("/admin/shift-patterns", query);
  const action = useAdminAction({ followRedirect: false });
  const [editing, setEditing] = useState<Pattern | "new" | null>(null);

  const status = get("status");
  const patterns = (data?.patterns ?? []).filter((p) => (status === "active" ? p.is_active : status === "inactive" ? !p.is_active : true));
  const shiftName = (id: number | null) => (id ? data?.shifts.find((s) => s.id === id)?.name ?? "Shift" : "Libur");

  const remove = async (pattern: Pattern) => {
    const ok = await confirm({ title: `Hapus pola ${pattern.name}?`, description: "Pola yang masih dipakai karyawan tidak bisa dihapus.", confirmLabel: "Hapus", danger: true });
    if (ok) action.mutate({ method: "DELETE", path: `/admin/shift-patterns/${pattern.id}` });
  };

  return (
    <div className="space-y-5">
      <PageHeader
        title="Pola Shift"
        summary="Putaran shift yang berulang. Pasang ke karyawan di Jadwal Shift; jadwal per tanggal tetap bisa mengubahnya."
        actions={
          <>
            <Button asChild variant="secondary">
              <Link href="/schedules">
                <Icons.calendarDays /> Jadwal Shift
              </Link>
            </Button>
            <Can ability="schedules.update">
              <Button onClick={() => setEditing("new")}>
                <Icons.plus /> Pola baru
              </Button>
            </Can>
          </>
        }
      />

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <FilterChips
            label="Status"
            value={status}
            onChange={(value) => update({ status: value })}
            chips={[
              { value: "", label: "Semua", count: data?.patterns.length },
              { value: "active", label: "Aktif", count: data?.patterns.filter((p) => p.is_active).length },
              { value: "inactive", label: "Nonaktif", count: data?.patterns.filter((p) => !p.is_active).length },
            ]}
          />
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nama pola..." className="min-w-0 flex-1" />
          </Toolbar>
        </div>
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : isLoading || !data ? (
          <div className="space-y-2 p-4">
            <Skeleton className="h-16" />
            <Skeleton className="h-16" />
          </div>
        ) : patterns.length === 0 ? (
          <EmptyState icon={Icons.refresh} title="Belum ada pola shift" description="Buat pola, misalnya Pagi-Pagi-Malam-Malam-Libur-Libur, lalu pasang ke karyawan." />
        ) : (
          <ul className="divide-y divide-line">
            {patterns.map((p) => (
              <li key={p.id} className="flex flex-col gap-3 p-4 sm:flex-row sm:items-center">
                <div className="min-w-0 flex-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <p className="font-medium text-ink">{p.name}</p>
                    {!p.is_active ? <Badge tone="neutral">Nonaktif</Badge> : null}
                    <span className="text-xs text-stone-500">
                      {p.cycle.length} hari · {formatNumber(p.employees_count)} karyawan
                    </span>
                  </div>
                  {p.description ? <p className="mt-0.5 text-xs text-stone-500">{p.description}</p> : null}
                  <div className="mt-2 flex flex-wrap gap-1">
                    {p.cycle.map((id, i) => (
                      <span key={i} className={cn("rounded px-1.5 py-0.5 text-[11px] ring-1 ring-inset", id ? "bg-sky-50 text-sky-800 ring-sky-200" : "bg-stone-50 text-stone-500 ring-stone-200")}>
                        {shiftName(id)}
                      </span>
                    ))}
                  </div>
                </div>
                {can("schedules.update") ? (
                  <div className="flex gap-1">
                    <Button variant="ghost" size="icon-sm" aria-label={`Ubah pola ${p.name}`} onClick={() => setEditing(p)}>
                      <Icons.pencil />
                    </Button>
                    <Button variant="ghost" size="icon-sm" aria-label={`Hapus pola ${p.name}`} onClick={() => remove(p)}>
                      <Icons.trash />
                    </Button>
                  </div>
                ) : null}
              </li>
            ))}
          </ul>
        )}
      </Card>

      {editing && data ? <PatternForm pattern={editing === "new" ? null : editing} shifts={data.shifts} onClose={() => setEditing(null)} /> : null}
    </div>
  );
}

function PatternForm({ pattern, shifts, onClose }: { pattern: Pattern | null; shifts: Shift[]; onClose: () => void }) {
  const action = useAdminAction({ followRedirect: false });
  const firstShift = shifts.find((s) => s.is_active)?.id ?? null;
  const [name, setName] = useState(pattern?.name ?? "");
  const [description, setDescription] = useState(pattern?.description ?? "");
  const [active, setActive] = useState(pattern?.is_active ?? true);
  const [cycle, setCycle] = useState<Array<number | null>>(pattern?.cycle ?? [firstShift, firstShift, firstShift, firstShift, firstShift, null, null]);
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const shiftOptions = [{ value: "", label: "Libur" }, ...shifts.filter((s) => s.is_active || cycle.includes(s.id)).map((s) => ({ value: String(s.id), label: `${s.name} ${s.start_time.slice(0, 5)}–${s.end_time.slice(0, 5)}` }))];

  const submit = () => {
    action.mutate(
      { method: pattern ? "PUT" : "POST", path: pattern ? `/admin/shift-patterns/${pattern.id}` : "/admin/shift-patterns", body: { name, description: description || null, is_active: active, cycle } },
      { onSuccess: onClose, onError: (e) => setErrors(e.errors ?? {}) },
    );
  };

  const errorFor = (key: string) => errors[key]?.[0] ?? Object.entries(errors).find(([k]) => k.startsWith(`${key}.`))?.[1][0];

  return (
    <Modal
      open
      size="lg"
      onOpenChange={(open) => (!open ? onClose() : undefined)}
      title={pattern ? `Ubah pola ${pattern.name}` : "Pola shift baru"}
      description="Urutan hari dalam satu putaran. Setelah hari terakhir, kembali ke hari ke-1."
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Batal
          </Button>
          <Button onClick={submit} loading={action.isPending}>
            <Icons.check /> Simpan pola
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Nama pola" error={errorFor("name")} required>
            <Input maxLength={80} value={name} onChange={(e) => setName(e.target.value)} placeholder="Mis. 2-2-2 Gudang" />
          </Field>
          <Field label="Keterangan" error={errorFor("description")}>
            <Input maxLength={255} value={description} onChange={(e) => setDescription(e.target.value)} />
          </Field>
        </div>
        <div>
          <div className="mb-2 flex items-center justify-between">
            <p className="text-[13px] font-medium text-stone-700">Putaran ({cycle.length} hari)</p>
            <div className="flex gap-1">
              <Button variant="ghost" size="sm" disabled={cycle.length <= 1} onClick={() => setCycle((c) => c.slice(0, -1))}>
                <Icons.minus /> Hari
              </Button>
              <Button variant="secondary" size="sm" disabled={cycle.length >= MAX_DAYS} onClick={() => setCycle((c) => [...c, null])}>
                <Icons.plus /> Hari
              </Button>
            </div>
          </div>
          <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
            {cycle.map((id, i) => (
              <div key={i} className="flex items-center gap-2">
                <span className="w-14 shrink-0 text-xs text-stone-500">Hari {i + 1}</span>
                <Select
                  aria-label={`Hari ${i + 1}`}
                  value={id ? String(id) : ""}
                  onChange={(e) => setCycle((c) => c.map((x, j) => (j === i ? (e.target.value ? Number(e.target.value) : null) : x)))}
                  options={shiftOptions}
                  className="flex-1"
                />
              </div>
            ))}
          </div>
          {errorFor("cycle") ? <p className="mt-1.5 text-xs font-medium text-red-600">{errorFor("cycle")}</p> : null}
        </div>
        <Checkbox checked={active} onChange={(e) => setActive(e.target.checked)} label="Aktif" description="Pola nonaktif tidak bisa dipasang ke karyawan baru, tetapi tetap berlaku bagi yang sudah memakainya." />
      </div>
    </Modal>
  );
}
