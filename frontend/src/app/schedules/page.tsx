"use client";

import Link from "next/link";
import { useMemo, useState } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { namedOptions } from "@/components/hr/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { shiftDate } from "@/components/ui/date-picker";
import { Modal } from "@/components/ui/dialog";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { SearchInput, Toolbar } from "@/components/ui/filters";
import { Checkbox, DateInput, Input, Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { todayIso } from "@/lib/format";
import type { PaginationMeta } from "@/lib/types";
import { cn } from "@/lib/utils";

interface Cell {
  shift_id: number | null;
  label: string | null;
  time: string | null;
  /** ScheduleResolver::SOURCE_* di Laravel (null: belum ada jam kerja). */
  source: "jadwal" | "pola" | "jam_kerja" | null;
  scheduled: boolean;
  note: string | null;
}

interface Row {
  employee: { id: number; code: string; name: string; position: string | null; pattern: string | null; shift: string | null };
  days: Record<string, Cell>;
}

interface SchedulesIndex {
  rows: Row[];
  meta: PaginationMeta;
  dates: Array<{ date: string; label: string; weekday: number; holiday: string | null; working: number }>;
  start: string;
  days: number;
  shifts: Array<{ id: number; name: string; start_time: string; end_time: string }>;
  patterns: Array<{ id: number; name: string; cycle: Array<number | null> }>;
  positions: Array<{ id: number; name: string }>;
}

const PALETTE = [
  "bg-sky-50 text-sky-800 ring-sky-200",
  "bg-amber-50 text-amber-800 ring-amber-200",
  "bg-violet-50 text-violet-800 ring-violet-200",
  "bg-emerald-50 text-emerald-800 ring-emerald-200",
  "bg-rose-50 text-rose-800 ring-rose-200",
  "bg-teal-50 text-teal-800 ring-teal-200",
];

const WEEKDAYS = [
  { value: 1, label: "Sen" },
  { value: 2, label: "Sel" },
  { value: 3, label: "Rab" },
  { value: 4, label: "Kam" },
  { value: 5, label: "Jum" },
  { value: 6, label: "Sab" },
  { value: 7, label: "Min" },
];

const SOURCE_LABEL: Record<string, string> = { jadwal: "diatur per tanggal", pola: "dari pola shift", jam_kerja: "dari jam kerja karyawan" };

interface Editor {
  employeeIds: number[];
  from: string;
  to: string;
}

/** Jadwal Shift: roster mingguan/dua mingguan per karyawan. */
export default function SchedulesPage() {
  const { query, get, update } = useQueryState();
  const { can } = useSession();
  const { data, isLoading, error, refetch } = useAdminPage<SchedulesIndex>("/admin/schedules", query);
  const [selected, setSelected] = useState<number[]>([]);
  const [editor, setEditor] = useState<Editor | null>(null);
  const [patternFor, setPatternFor] = useState<number[] | null>(null);
  const canEdit = can("schedules.update");

  const start = get("start") || data?.start || "";
  const days = Number(get("days") || data?.days || 7);
  const rows = data?.rows ?? [];
  const colorOf = useMemo(() => {
    const map = new Map<number, string>();
    (data?.shifts ?? []).forEach((s, i) => map.set(s.id, PALETTE[i % PALETTE.length]));
    return (id: number) => map.get(id) ?? PALETTE[0];
  }, [data?.shifts]);
  const filtered = Boolean(get("search") || get("position") || get("pattern") || get("shift"));
  const allSelected = rows.length > 0 && rows.every((r) => selected.includes(r.employee.id));

  const toggle = (id: number) => setSelected((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));
  const move = (delta: number) => update({ start: shiftDate(start || todayIso(), delta * days) }, { resetPage: false });
  const lastDate = data?.dates[data.dates.length - 1]?.date ?? start;

  return (
    <div className="space-y-5">
      <PageHeader
        title="Jadwal Shift"
        summary="Siapa masuk shift apa setiap hari. Urutan: jadwal per tanggal › pola shift › jam kerja karyawan."
        actions={
          <Can ability="schedules.update">
            <Button asChild variant="secondary">
              <Link href="/shift-patterns">
                <Icons.refresh /> Pola Shift
              </Link>
            </Button>
          </Can>
        }
      />

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <Toolbar>
            <div className="flex items-center gap-1">
              <Button variant="secondary" size="icon" aria-label="Periode sebelumnya" onClick={() => move(-1)}>
                <Icons.chevronLeft />
              </Button>
              <DateInput aria-label="Mulai tanggal" value={start} onChange={(e) => update({ start: e.target.value || null }, { resetPage: false })} className="w-40" />
              <Button variant="secondary" size="icon" aria-label="Periode berikutnya" onClick={() => move(1)}>
                <Icons.chevronRight />
              </Button>
              <Button variant="ghost" size="sm" onClick={() => update({ start: null }, { resetPage: false })}>
                Minggu ini
              </Button>
            </div>
            <Select
              aria-label="Lama tampilan"
              value={String(days)}
              onChange={(e) => update({ days: e.target.value === "7" ? null : e.target.value }, { resetPage: false })}
              options={[
                { value: "7", label: "1 minggu" },
                { value: "14", label: "2 minggu" },
              ]}
              className="sm:w-36"
            />
          </Toolbar>
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari karyawan..." className="min-w-0 flex-1" />
            <Select aria-label="Jabatan" value={get("position")} onChange={(e) => update({ position: e.target.value })} placeholder="Semua jabatan" options={[{ value: "", label: "Semua jabatan" }, ...namedOptions(data?.positions)]} className="sm:w-44" />
            <Select
              aria-label="Pola shift"
              value={get("pattern")}
              onChange={(e) => update({ pattern: e.target.value })}
              placeholder="Semua pola"
              options={[{ value: "", label: "Semua pola" }, { value: "none", label: "Tanpa pola" }, ...namedOptions(data?.patterns)]}
              className="sm:w-44"
            />
            <Select aria-label="Jam kerja" value={get("shift")} onChange={(e) => update({ shift: e.target.value })} placeholder="Semua jam kerja" options={[{ value: "", label: "Semua jam kerja" }, ...namedOptions(data?.shifts)]} className="sm:w-44" />
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, position: null, pattern: null, shift: null })}>
                <Icons.refresh /> Reset
              </Button>
            ) : null}
          </Toolbar>
          {canEdit && selected.length > 0 ? (
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-stone-50 px-3 py-2 text-sm">
              <span>{selected.length} karyawan dipilih</span>
              <div className="flex flex-wrap gap-2">
                <Button variant="ghost" size="sm" onClick={() => setSelected([])}>
                  Batal pilih
                </Button>
                <Button variant="secondary" size="sm" onClick={() => setPatternFor(selected)}>
                  <Icons.refresh /> Pasang pola
                </Button>
                <Button size="sm" onClick={() => setEditor({ employeeIds: selected, from: start, to: lastDate })}>
                  <Icons.calendarDays /> Atur jadwal
                </Button>
              </div>
            </div>
          ) : null}
        </div>

        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : isLoading || !data ? (
          <div className="space-y-2 p-4">
            {Array.from({ length: 6 }).map((_, i) => (
              <Skeleton key={i} className="h-10" />
            ))}
          </div>
        ) : rows.length === 0 ? (
          <EmptyState icon={Icons.users} title="Tidak ada karyawan aktif" description="Ubah saringan atau tambah karyawan di menu Karyawan." />
        ) : (
          <div className="overflow-x-auto scrollbar-thin">
            <table className="w-full border-separate border-spacing-0 text-sm">
              <caption className="sr-only">Jadwal shift</caption>
              <thead>
                <tr>
                  <th scope="col" className="sticky left-0 z-10 min-w-48 border-b border-line bg-stone-50 px-3 py-2 text-left text-xs font-medium text-stone-500">
                    <div className="flex items-center gap-2">
                      {canEdit ? (
                        <input
                          type="checkbox"
                          aria-label="Pilih semua karyawan"
                          checked={allSelected}
                          onChange={() => setSelected(allSelected ? [] : rows.map((r) => r.employee.id))}
                          className="size-4 rounded border-stone-300"
                        />
                      ) : null}
                      Karyawan
                    </div>
                  </th>
                  {data.dates.map((d) => (
                    <th
                      key={d.date}
                      scope="col"
                      className={cn("min-w-24 border-b border-line px-1.5 py-2 text-center text-xs font-medium", d.holiday ? "bg-red-50 text-red-700" : d.weekday >= 6 ? "bg-stone-100 text-stone-600" : "bg-stone-50 text-stone-600", d.date === todayIso() && "text-ink underline")}
                      title={d.holiday ?? undefined}
                    >
                      <div>{d.label}</div>
                      <div className="font-normal text-stone-400">{d.holiday ? "Libur" : `${d.working} masuk`}</div>
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {rows.map((row) => (
                  <tr key={row.employee.id}>
                    <th scope="row" className="sticky left-0 z-10 border-b border-line bg-white px-3 py-2 text-left font-normal">
                      <div className="flex items-center gap-2">
                        {canEdit ? (
                          <input
                            type="checkbox"
                            aria-label={`Pilih ${row.employee.name}`}
                            checked={selected.includes(row.employee.id)}
                            onChange={() => toggle(row.employee.id)}
                            className="size-4 rounded border-stone-300"
                          />
                        ) : null}
                        <div className="min-w-0">
                          <p className="truncate font-medium text-ink">{row.employee.name}</p>
                          <p className="truncate text-[11px] text-stone-400">{row.employee.pattern ? `Pola ${row.employee.pattern}` : row.employee.shift ?? row.employee.position ?? row.employee.code}</p>
                        </div>
                      </div>
                    </th>
                    {data.dates.map((d) => {
                      const cell = row.days[d.date];
                      const label = cell?.shift_id ? cell.label : "Libur";
                      const content = (
                        <span
                          className={cn(
                            "relative flex h-11 w-full flex-col items-center justify-center rounded-md px-1 text-[11px] leading-tight ring-1 ring-inset",
                            cell?.shift_id ? colorOf(cell.shift_id) : "bg-stone-50 text-stone-400 ring-stone-200",
                          )}
                        >
                          <span className="max-w-full truncate font-medium">{label}</span>
                          {cell?.time ? <span className="max-w-full truncate opacity-75">{cell.time}</span> : null}
                          {cell?.scheduled ? <span className="absolute top-1 right-1 size-1.5 rounded-full bg-ink" aria-hidden="true" /> : null}
                        </span>
                      );
                      const title = `${row.employee.name}, ${d.label}: ${label}${cell?.time ? ` ${cell.time}` : ""}${cell?.source ? ` (${SOURCE_LABEL[cell.source] ?? cell.source})` : " (belum ada jam kerja)"}${cell?.note ? `, ${cell.note}` : ""}`;
                      return (
                        <td key={d.date} className="border-b border-line p-1">
                          {canEdit ? (
                            <button type="button" className="block w-full rounded-md focus-visible:ring-3 focus-visible:ring-brand-500/40 focus-visible:outline-none" aria-label={`Ubah jadwal ${title}`} title={title} onClick={() => setEditor({ employeeIds: [row.employee.id], from: d.date, to: d.date })}>
                              {content}
                            </button>
                          ) : (
                            <span title={title}>{content}</span>
                          )}
                        </td>
                      );
                    })}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        <div className="flex flex-wrap items-center gap-3 border-t border-line px-4 py-2 text-xs text-stone-500">
          <span className="inline-flex items-center gap-1.5">
            <span className="size-1.5 rounded-full bg-ink" aria-hidden="true" /> diatur per tanggal
          </span>
          <span>Tanpa titik: mengikuti pola shift atau jam kerja karyawan.</span>
        </div>
        <Pagination meta={data?.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="karyawan" />
      </Card>

      {editor && data ? <ScheduleEditor editor={editor} data={data} onClose={() => setEditor(null)} onDone={() => setSelected([])} /> : null}
      {patternFor && data ? <PatternDialog employeeIds={patternFor} data={data} onClose={() => setPatternFor(null)} onDone={() => setSelected([])} /> : null}
    </div>
  );
}

function ScheduleEditor({ editor, data, onClose, onDone }: { editor: Editor; data: SchedulesIndex; onClose: () => void; onDone: () => void }) {
  const action = useAdminAction({ followRedirect: false });
  const [mode, setMode] = useState<"shift" | "off" | "reset">("shift");
  const [shiftId, setShiftId] = useState(String(data.shifts[0]?.id ?? ""));
  const [from, setFrom] = useState(editor.from);
  const [to, setTo] = useState(editor.to);
  const [weekdays, setWeekdays] = useState<number[]>([]);
  const [note, setNote] = useState("");
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const single = editor.employeeIds.length === 1;
  const name = single ? data.rows.find((r) => r.employee.id === editor.employeeIds[0])?.employee.name : null;

  const submit = () => {
    action.mutate(
      {
        method: "PUT",
        path: "/admin/schedules",
        body: { employee_ids: editor.employeeIds, from, to, mode, work_shift_id: mode === "shift" ? Number(shiftId) || null : null, weekdays, note: note || null },
      },
      {
        onSuccess: () => {
          onDone();
          onClose();
        },
        onError: (e) => setErrors(e.errors ?? {}),
      },
    );
  };

  return (
    <Modal
      open
      onOpenChange={(open) => (!open ? onClose() : undefined)}
      title="Atur jadwal"
      description={single ? name : `${editor.employeeIds.length} karyawan`}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Batal
          </Button>
          <Button onClick={submit} loading={action.isPending}>
            <Icons.check /> Simpan jadwal
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <fieldset>
          <legend className="text-[13px] font-medium text-stone-700">Jadikan</legend>
          <div className="mt-1.5 flex flex-wrap gap-2">
            {[
              { value: "shift", label: "Masuk shift" },
              { value: "off", label: "Libur" },
              { value: "reset", label: "Kembalikan ke pola" },
            ].map((m) => (
              <label key={m.value} className={cn("cursor-pointer rounded-lg border px-3 py-1.5 text-sm", mode === m.value ? "border-brand-500 bg-brand-50 font-semibold ring-1 ring-brand-500" : "border-line text-stone-700")}>
                <input type="radio" name="mode" className="sr-only" checked={mode === m.value} onChange={() => setMode(m.value as typeof mode)} />
                {m.label}
              </label>
            ))}
          </div>
        </fieldset>
        {mode === "shift" ? (
          <Field label="Shift" error={errors.work_shift_id?.[0]} required>
            <Select value={shiftId} onChange={(e) => setShiftId(e.target.value)} placeholder="Pilih shift" options={data.shifts.map((s) => ({ value: String(s.id), label: `${s.name} (${s.start_time.slice(0, 5)}–${s.end_time.slice(0, 5)})` }))} />
          </Field>
        ) : null}
        <div className="grid grid-cols-2 gap-3">
          <Field label="Dari" error={errors.from?.[0]} required>
            <DateInput value={from} onChange={(e) => setFrom(e.target.value)} />
          </Field>
          <Field label="Sampai" error={errors.to?.[0]} required>
            <DateInput value={to} min={from} onChange={(e) => setTo(e.target.value)} />
          </Field>
        </div>
        {from !== to ? (
          <fieldset>
            <legend className="text-[13px] font-medium text-stone-700">Hanya hari (opsional)</legend>
            <div className="mt-1.5 flex flex-wrap gap-1.5">
              {WEEKDAYS.map((w) => (
                <Checkbox key={w.value} label={w.label} checked={weekdays.includes(w.value)} onChange={() => setWeekdays((prev) => (prev.includes(w.value) ? prev.filter((x) => x !== w.value) : [...prev, w.value]))} />
              ))}
            </div>
            {errors.weekdays ? <p className="mt-1 text-xs font-medium text-red-600">{errors.weekdays[0]}</p> : null}
          </fieldset>
        ) : null}
        {mode !== "reset" ? (
          <Field label="Catatan" hint="Misalnya: gantikan Budi, stock opname." error={errors.note?.[0]}>
            <Input maxLength={160} value={note} onChange={(e) => setNote(e.target.value)} />
          </Field>
        ) : null}
        {errors.employee_ids ? <p className="text-xs font-medium text-red-600">{errors.employee_ids[0]}</p> : null}
      </div>
    </Modal>
  );
}

function PatternDialog({ employeeIds, data, onClose, onDone }: { employeeIds: number[]; data: SchedulesIndex; onClose: () => void; onDone: () => void }) {
  const action = useAdminAction({ followRedirect: false });
  const [patternId, setPatternId] = useState(String(data.patterns[0]?.id ?? ""));
  const [startDate, setStartDate] = useState(data.start);
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const pattern = data.patterns.find((p) => String(p.id) === patternId);
  const shiftName = (id: number | null) => (id ? data.shifts.find((s) => s.id === id)?.name ?? "Shift" : "Libur");

  const submit = () => {
    action.mutate(
      { method: "POST", path: "/admin/schedules/pattern", body: { employee_ids: employeeIds, shift_pattern_id: patternId ? Number(patternId) : null, pattern_start_date: patternId ? startDate : null } },
      {
        onSuccess: () => {
          onDone();
          onClose();
        },
        onError: (e) => setErrors(e.errors ?? {}),
      },
    );
  };

  return (
    <Modal
      open
      onOpenChange={(open) => (!open ? onClose() : undefined)}
      title="Pasang pola shift"
      description={`${employeeIds.length} karyawan. Jadwal yang diatur per tanggal tetap dipakai.`}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Batal
          </Button>
          <Button onClick={submit} loading={action.isPending}>
            <Icons.check /> Simpan
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <Field label="Pola" error={errors.shift_pattern_id?.[0]}>
          <Select value={patternId} onChange={(e) => setPatternId(e.target.value)} options={[{ value: "", label: "Tanpa pola (ikut jam kerja karyawan)" }, ...namedOptions(data.patterns)]} />
        </Field>
        {patternId ? (
          <Field label="Hari pertama pola" hint="Tanggal saat karyawan ini berada di hari ke-1 putaran." error={errors.pattern_start_date?.[0]} required>
            <DateInput value={startDate} onChange={(e) => setStartDate(e.target.value)} />
          </Field>
        ) : null}
        {pattern ? (
          <div className="flex flex-wrap gap-1">
            {pattern.cycle.map((id, i) => (
              <Badge key={i} tone={id ? "info" : "neutral"}>
                {i + 1}. {shiftName(id)}
              </Badge>
            ))}
          </div>
        ) : null}
        {errors.employee_ids ? <p className="text-xs font-medium text-red-600">{errors.employee_ids[0]}</p> : null}
      </div>
    </Modal>
  );
}
