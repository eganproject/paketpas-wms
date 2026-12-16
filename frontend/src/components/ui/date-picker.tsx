"use client";

import { Popover } from "radix-ui";
import { forwardRef, useEffect, useMemo, useRef, useState, type KeyboardEvent, type ReactNode } from "react";
import { Icons } from "@/components/icons";
import { todayIso } from "@/lib/format";
import { cn } from "@/lib/utils";
import { controlClass } from "./control";

/**
 * Kolom tanggal, bulan, dan tanggal+jam yang seragam di semua halaman.
 *
 * Nilainya tetap teks yang sama dengan <input type="date|month">
 * ("2026-12-16", "2026-12"), dan onChange menerima objek berbentuk event
 * ({ target: { value } }), jadi pemakaian lama `onChange={(e) =>
 * set(e.target.value)}` tetap berlaku. Kalendernya sendiri dibuat di sini
 * supaya tampil sama di semua peramban dan HP, dalam Bahasa Indonesia.
 */

export const MONTHS = ["Januari", "Februari", "Maret", "April", "Mei", "Juni", "Juli", "Agustus", "September", "Oktober", "November", "Desember"];
export const MONTHS_SHORT = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des"];
const WEEKDAYS = ["Sen", "Sel", "Rab", "Kam", "Jum", "Sab", "Min"];

export type ValueEvent = { target: { value: string; name?: string }; currentTarget: { value: string; name?: string } };

function valueEvent(value: string, name?: string): ValueEvent {
  return { target: { value, name }, currentTarget: { value, name } };
}

const ISO_DATE = /^\d{4}-\d{2}-\d{2}$/;

export function isIsoDate(value: unknown): value is string {
  return typeof value === "string" && ISO_DATE.test(value);
}

export function shiftDate(iso: string, days: number): string {
  const [y, m, d] = iso.split("-").map(Number);
  return new Date(Date.UTC(y, m - 1, d + days)).toISOString().slice(0, 10);
}

function shiftMonth(month: string, delta: number): string {
  const [y, m] = month.split("-").map(Number);
  const date = new Date(Date.UTC(y, m - 1 + delta, 1));
  return date.toISOString().slice(0, 7);
}

/** Geser bulan; tanggal 31 menjadi akhir bulan tujuan bila tidak ada. */
function addMonths(iso: string, delta: number): string {
  const [y, m, d] = iso.split("-").map(Number);
  const last = new Date(Date.UTC(y, m - 1 + delta + 1, 0)).getUTCDate();
  return new Date(Date.UTC(y, m - 1 + delta, Math.min(d, last))).toISOString().slice(0, 10);
}

/** "16 Des 2026" */
export function formatDay(iso: string, long = false): string {
  if (!isIsoDate(iso)) return "";
  const [y, m, d] = iso.split("-").map(Number);
  return `${d} ${(long ? MONTHS : MONTHS_SHORT)[m - 1]} ${y}`;
}

/** "Desember 2026" */
export function formatMonth(month: string): string {
  if (!/^\d{4}-\d{2}$/.test(month)) return "";
  const [y, m] = month.split("-").map(Number);
  return `${MONTHS[m - 1]} ${y}`;
}

/** Rentang yang mudah dibaca: "1–16 Des 2026", "28 Nov – 3 Des 2026". */
export function formatRange(from: string, to: string): string {
  if (isIsoDate(from) && isIsoDate(to)) {
    if (from === to) return formatDay(from);
    const [fy, fm, fd] = from.split("-").map(Number);
    const [ty, tm, td] = to.split("-").map(Number);
    if (fy === ty && fm === tm) return `${fd}–${td} ${MONTHS_SHORT[tm - 1]} ${ty}`;
    if (fy === ty) return `${fd} ${MONTHS_SHORT[fm - 1]} – ${td} ${MONTHS_SHORT[tm - 1]} ${ty}`;
    return `${formatDay(from)} – ${formatDay(to)}`;
  }
  if (isIsoDate(from)) return `Sejak ${formatDay(from)}`;
  if (isIsoDate(to)) return `Sampai ${formatDay(to)}`;
  return "";
}

/* ------------------------------------------------------------- kalender */

/** Kalender satu bulan; Senin di kolom pertama. Bisa satu tanggal atau rentang. */
export function Calendar({
  value,
  rangeEnd,
  hover,
  onHover,
  onSelect,
  min,
  max,
  month: monthProp,
  onMonthChange,
}: {
  /** Tanggal terpilih, atau awal rentang. */
  value?: string;
  /** Akhir rentang (mode rentang). */
  rangeEnd?: string;
  hover?: string;
  onHover?: (iso: string | undefined) => void;
  onSelect: (iso: string) => void;
  min?: string;
  max?: string;
  month?: string;
  onMonthChange?: (month: string) => void;
}) {
  const today = todayIso();
  const initialMonth = (isIsoDate(value) ? value : isIsoDate(max) && max < today ? max : today).slice(0, 7);
  const [ownMonth, setOwnMonth] = useState(initialMonth);
  const month = monthProp ?? ownMonth;
  const setMonth = (next: string) => (onMonthChange ? onMonthChange(next) : setOwnMonth(next));
  const [focus, setFocus] = useState<string>(isIsoDate(value) ? value : `${month}-01` <= today && today.startsWith(month) ? today : `${month}-01`);
  const [picking, setPicking] = useState<"day" | "month">("day");
  const grid = useRef<HTMLDivElement>(null);
  const keyboard = useRef(false);

  const days = useMemo(() => {
    const [y, m] = month.split("-").map(Number);
    const first = new Date(Date.UTC(y, m - 1, 1));
    const offset = (first.getUTCDay() + 6) % 7;
    const start = shiftDate(first.toISOString().slice(0, 10), -offset);
    return Array.from({ length: 42 }, (_, i) => shiftDate(start, i));
  }, [month]);

  // Fokus keyboard ikut pindah ke tanggal yang dituju panah.
  useEffect(() => {
    if (!keyboard.current) return;
    keyboard.current = false;
    grid.current?.querySelector<HTMLButtonElement>(`[data-day="${focus}"]`)?.focus();
  }, [focus, month]);

  const disabled = (iso: string) => (isIsoDate(min) && iso < min) || (isIsoDate(max) && iso > max);
  const ends = rangeEnd !== undefined ? [value, rangeEnd || hover].filter(isIsoDate).sort() : [];
  const lo = ends[0];
  const hi = ends[1];

  const move = (event: KeyboardEvent, iso: string) => {
    const step: Record<string, number> = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 };
    let next: string | null = null;
    if (event.key in step) next = shiftDate(iso, step[event.key]);
    else if (event.key === "PageUp") next = addMonths(iso, -1);
    else if (event.key === "PageDown") next = addMonths(iso, 1);
    else if (event.key === "Home") next = shiftDate(iso, -((new Date(`${iso}T00:00:00Z`).getUTCDay() + 6) % 7));
    else if (event.key === "End") next = shiftDate(iso, 6 - ((new Date(`${iso}T00:00:00Z`).getUTCDay() + 6) % 7));
    if (!next) return;
    event.preventDefault();
    keyboard.current = true;
    setFocus(next);
    if (next.slice(0, 7) !== month) setMonth(next.slice(0, 7));
  };

  const [year] = month.split("-").map(Number);

  return (
    <div className="w-[17.5rem] select-none">
      <div className="mb-2 flex items-center justify-between gap-1">
        <button
          type="button"
          onClick={() => setMonth(shiftMonth(month, picking === "month" ? -12 : -1))}
          aria-label={picking === "month" ? "Tahun sebelumnya" : "Bulan sebelumnya"}
          className="grid size-8 place-items-center rounded-lg text-stone-500 hover:bg-stone-100 hover:text-ink"
        >
          <Icons.chevronLeft className="size-4" aria-hidden="true" />
        </button>
        <button
          type="button"
          onClick={() => setPicking((p) => (p === "day" ? "month" : "day"))}
          aria-label={picking === "day" ? `${formatMonth(month)}, pilih bulan lain` : `Tahun ${year}, kembali ke tanggal`}
          className="inline-flex h-8 items-center gap-1 rounded-lg px-2 text-sm font-semibold text-ink hover:bg-stone-100"
        >
          {picking === "day" ? formatMonth(month) : year}
          <Icons.chevronDown className={cn("size-3.5 text-stone-400 transition-transform", picking === "month" && "rotate-180")} aria-hidden="true" />
        </button>
        <button
          type="button"
          onClick={() => setMonth(shiftMonth(month, picking === "month" ? 12 : 1))}
          aria-label={picking === "month" ? "Tahun berikutnya" : "Bulan berikutnya"}
          className="grid size-8 place-items-center rounded-lg text-stone-500 hover:bg-stone-100 hover:text-ink"
        >
          <Icons.chevronRight className="size-4" aria-hidden="true" />
        </button>
      </div>

      {picking === "month" ? (
        <MonthGrid
          year={year}
          value={month}
          onSelect={(next) => {
            setMonth(next);
            setPicking("day");
          }}
        />
      ) : (
        <div ref={grid} role="grid" aria-label={formatMonth(month)}>
          <div role="row" className="grid grid-cols-7">
            {WEEKDAYS.map((day) => (
              <span key={day} role="columnheader" className="grid h-8 place-items-center text-[11px] font-medium uppercase tracking-wide text-stone-400">
                {day}
              </span>
            ))}
          </div>
          {Array.from({ length: 6 }, (_, week) => (
            <div role="row" key={week} className="grid grid-cols-7">
              {days.slice(week * 7, week * 7 + 7).map((iso) => {
                const outside = !iso.startsWith(month);
                const selected = iso === value || (rangeEnd !== undefined && iso === rangeEnd);
                const inRange = lo && hi && iso > lo && iso < hi;
                const edge = lo && hi && (iso === lo || iso === hi) && lo !== hi;
                const off = disabled(iso);
                return (
                  <div
                    role="gridcell"
                    key={iso}
                    aria-selected={selected || undefined}
                    className={cn(
                      "relative py-0.5",
                      inRange && "bg-brand-50",
                      edge && iso === lo && "bg-gradient-to-r from-transparent from-50% to-brand-50 to-50%",
                      edge && iso === hi && "bg-gradient-to-l from-transparent from-50% to-brand-50 to-50%",
                    )}
                  >
                    <button
                      type="button"
                      data-day={iso}
                      tabIndex={iso === focus ? 0 : -1}
                      disabled={off}
                      aria-label={formatDay(iso, true)}
                      aria-current={iso === today ? "date" : undefined}
                      onClick={() => onSelect(iso)}
                      onKeyDown={(e) => move(e, iso)}
                      onFocus={() => setFocus(iso)}
                      onMouseEnter={() => onHover?.(iso)}
                      onMouseLeave={() => onHover?.(undefined)}
                      className={cn(
                        "mx-auto grid size-9 place-items-center rounded-lg text-sm tabular-nums transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500",
                        outside ? "text-stone-300" : "text-ink",
                        !selected && !off && "hover:bg-stone-100",
                        iso === today && !selected && "font-semibold text-brand-700 ring-1 ring-inset ring-brand-300",
                        selected && "bg-brand-500 font-semibold text-white shadow-xs hover:bg-brand-600",
                        off && "cursor-not-allowed text-stone-300 line-through decoration-stone-300",
                      )}
                    >
                      {Number(iso.slice(8))}
                    </button>
                  </div>
                );
              })}
            </div>
          ))}
        </div>
      )}
    </div>
  );
}

function MonthGrid({ year, value, onSelect, min, max }: { year: number; value?: string; onSelect: (month: string) => void; min?: string; max?: string }) {
  const current = todayIso().slice(0, 7);
  return (
    <div className="grid grid-cols-3 gap-1.5" role="group" aria-label={`Bulan di tahun ${year}`}>
      {MONTHS_SHORT.map((label, i) => {
        const month = `${year}-${String(i + 1).padStart(2, "0")}`;
        const selected = value === month;
        const off = (min && month < min.slice(0, 7)) || (max && month > max.slice(0, 7));
        return (
          <button
            key={month}
            type="button"
            disabled={Boolean(off)}
            aria-pressed={selected}
            aria-label={formatMonth(month)}
            onClick={() => onSelect(month)}
            className={cn(
              "h-10 rounded-lg text-sm transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 disabled:cursor-not-allowed disabled:text-stone-300",
              selected ? "bg-brand-500 font-semibold text-white" : "text-ink hover:bg-stone-100",
              month === current && !selected && "font-semibold text-brand-700 ring-1 ring-inset ring-brand-300",
            )}
          >
            {label}
          </button>
        );
      })}
    </div>
  );
}

/* --------------------------------------------------------- kolom picker */

type TriggerProps = {
  id?: string;
  name?: string;
  placeholder?: string;
  required?: boolean;
  disabled?: boolean;
  className?: string;
  title?: string;
  "aria-label"?: string;
  "aria-invalid"?: boolean | "true" | "false";
  "aria-describedby"?: string;
  clearable?: boolean;
};

const PopoverContent = ({ children, align = "start" }: { children: ReactNode; align?: "start" | "end" | "center" }) => (
  <Popover.Portal>
    <Popover.Content
      align={align}
      sideOffset={6}
      collisionPadding={12}
      className="z-[70] rounded-xl border border-line bg-white p-3 shadow-lg outline-none animate-fade-in"
      onOpenAutoFocus={(e) => {
        // Fokus ke tanggal terpilih (atau hari ini), bukan tombol pertama.
        e.preventDefault();
        const root = e.currentTarget as HTMLElement | null;
        requestAnimationFrame(() => (root?.querySelector<HTMLElement>('[data-day][tabindex="0"], [aria-pressed="true"]') ?? root?.querySelector<HTMLElement>("button"))?.focus());
      }}
    >
      {children}
    </Popover.Content>
  </Popover.Portal>
);

const Trigger = forwardRef<
  HTMLButtonElement,
  TriggerProps & { text: string; icon?: ReactNode; open: boolean; onClear?: () => void }
>(function Trigger({ text, icon, open, onClear, placeholder, className, clearable, required, disabled, ...props }, ref) {
  const canClear = Boolean(text) && clearable !== false && !required && !disabled && onClear;
  return (
    <div className={cn("relative", className)}>
      <Popover.Trigger asChild>
        <button
          ref={ref}
          type="button"
          disabled={disabled}
          aria-haspopup="dialog"
          aria-expanded={open}
          {...props}
          className={cn(
            controlClass,
            "flex h-10 items-center gap-2 text-left",
            canClear && "pr-9",
            open && "border-brand-500 ring-3 ring-brand-500/20",
          )}
        >
          <span className="shrink-0 text-stone-400 [&_svg]:size-4" aria-hidden="true">
            {icon ?? <Icons.calendar />}
          </span>
          <span className={cn("min-w-0 flex-1 truncate", text ? "text-ink" : "text-stone-400")}>{text || placeholder}</span>
        </button>
      </Popover.Trigger>
      {canClear ? (
        <button
          type="button"
          onClick={onClear}
          aria-label="Kosongkan"
          className="absolute right-1.5 top-1/2 grid size-7 -translate-y-1/2 place-items-center rounded-md text-stone-400 hover:bg-stone-100 hover:text-ink"
        >
          <Icons.close className="size-3.5" aria-hidden="true" />
        </button>
      ) : null}
    </div>
  );
});

/** Pengganti <input type="date">. Nilai "YYYY-MM-DD" atau "". */
export const DateInput = forwardRef<
  HTMLButtonElement,
  TriggerProps & { value?: string | null; onChange?: (event: ValueEvent) => void; min?: string; max?: string }
>(function DateInput({ value, onChange, min, max, name, placeholder = "Pilih tanggal", ...props }, ref) {
  const [open, setOpen] = useState(false);
  const current = isIsoDate(value) ? value : "";
  const set = (next: string) => onChange?.(valueEvent(next, name));
  const today = todayIso();
  const todayAllowed = !(isIsoDate(min) && today < min) && !(isIsoDate(max) && today > max);

  return (
    <Popover.Root open={open} onOpenChange={setOpen}>
      <Trigger ref={ref} {...props} text={current ? formatDay(current) : ""} placeholder={placeholder} open={open} onClear={() => set("")} />
      {name ? <input type="hidden" name={name} value={current} /> : null}
      <PopoverContent>
        <Calendar
          value={current}
          min={min}
          max={max}
          onSelect={(iso) => {
            set(iso);
            setOpen(false);
          }}
        />
        <div className="mt-2 flex items-center justify-between border-t border-line pt-2">
          <button
            type="button"
            disabled={!todayAllowed}
            onClick={() => {
              set(today);
              setOpen(false);
            }}
            className="h-8 rounded-lg px-2.5 text-xs font-medium text-brand-700 hover:bg-brand-50 disabled:text-stone-300"
          >
            Hari ini
          </button>
          {current && !props.required ? (
            <button
              type="button"
              onClick={() => {
                set("");
                setOpen(false);
              }}
              className="h-8 rounded-lg px-2.5 text-xs text-stone-500 hover:bg-stone-100 hover:text-ink"
            >
              Kosongkan
            </button>
          ) : null}
        </div>
      </PopoverContent>
    </Popover.Root>
  );
});

/** Pengganti <input type="month">. Nilai "YYYY-MM" atau "". */
export const MonthInput = forwardRef<
  HTMLButtonElement,
  TriggerProps & { value?: string | null; onChange?: (event: ValueEvent) => void; min?: string; max?: string }
>(function MonthInput({ value, onChange, min, max, name, placeholder = "Pilih bulan", ...props }, ref) {
  const [open, setOpen] = useState(false);
  const current = typeof value === "string" && /^\d{4}-\d{2}$/.test(value) ? value : "";
  const [year, setYear] = useState(Number((current || todayIso()).slice(0, 4)));
  const set = (next: string) => onChange?.(valueEvent(next, name));

  return (
    <Popover.Root
      open={open}
      onOpenChange={(next) => {
        if (next) setYear(Number((current || todayIso()).slice(0, 4)));
        setOpen(next);
      }}
    >
      <Trigger ref={ref} {...props} text={current ? formatMonth(current) : ""} placeholder={placeholder} open={open} onClear={() => set("")} />
      {name ? <input type="hidden" name={name} value={current} /> : null}
      <PopoverContent>
        <div className="w-64">
          <div className="mb-2 flex items-center justify-between">
            <button type="button" onClick={() => setYear((y) => y - 1)} aria-label="Tahun sebelumnya" className="grid size-8 place-items-center rounded-lg text-stone-500 hover:bg-stone-100 hover:text-ink">
              <Icons.chevronLeft className="size-4" aria-hidden="true" />
            </button>
            <span className="text-sm font-semibold text-ink">{year}</span>
            <button type="button" onClick={() => setYear((y) => y + 1)} aria-label="Tahun berikutnya" className="grid size-8 place-items-center rounded-lg text-stone-500 hover:bg-stone-100 hover:text-ink">
              <Icons.chevronRight className="size-4" aria-hidden="true" />
            </button>
          </div>
          <MonthGrid
            year={year}
            value={current}
            min={min}
            max={max}
            onSelect={(month) => {
              set(month);
              setOpen(false);
            }}
          />
        </div>
      </PopoverContent>
    </Popover.Root>
  );
});

/** Pengganti <input type="datetime-local">. Nilai "YYYY-MM-DDTHH:MM" atau "". */
export function DateTimeInput({
  value,
  onChange,
  name,
  required,
  disabled,
  className,
  id,
  min,
  max,
  ...aria
}: TriggerProps & { value?: string | null; onChange?: (event: ValueEvent) => void; min?: string; max?: string }) {
  const [date, time] = (value ?? "").split("T");
  const set = (nextDate: string, nextTime: string) =>
    onChange?.(valueEvent(nextDate ? `${nextDate}T${(nextTime || "00:00").slice(0, 5)}` : "", name));

  return (
    <div className={cn("flex gap-2", className)}>
      <DateInput
        id={id}
        {...aria}
        value={date}
        required={required}
        disabled={disabled}
        min={min?.slice(0, 10)}
        max={max?.slice(0, 10)}
        onChange={(e) => set(e.target.value, time ?? "")}
        className="min-w-0 flex-1"
      />
      <input
        type="time"
        aria-label="Jam"
        value={(time ?? "").slice(0, 5)}
        required={required}
        disabled={disabled || !date}
        onChange={(e) => set(date ?? "", e.target.value)}
        className={cn(controlClass, "h-10 w-28 tabular-nums")}
      />
      {name ? <input type="hidden" name={name} value={value ?? ""} /> : null}
    </div>
  );
}

/* --------------------------------------------------------- rentang ---- */

export interface DatePreset {
  key: string;
  label: string;
  from: string | null;
  to: string | null;
  /** Rentang tanpa batas (mis. "Semua tanggal"). */
  all?: boolean;
}

/** Pintasan rentang yang umum, dihitung dari hari ini (Asia/Jakarta). */
export function standardPresets({ allowAll = true }: { allowAll?: boolean } = {}): DatePreset[] {
  const today = todayIso();
  const monthStart = `${today.slice(0, 8)}01`;
  const lastMonth = shiftMonth(today.slice(0, 7), -1);
  const lastMonthEnd = shiftDate(monthStart, -1);
  const presets: DatePreset[] = [
    { key: "today", label: "Hari ini", from: today, to: today },
    { key: "yesterday", label: "Kemarin", from: shiftDate(today, -1), to: shiftDate(today, -1) },
    { key: "7", label: "7 hari terakhir", from: shiftDate(today, -6), to: today },
    { key: "30", label: "30 hari terakhir", from: shiftDate(today, -29), to: today },
    { key: "month", label: "Bulan ini", from: monthStart, to: today },
    { key: "last-month", label: "Bulan lalu", from: `${lastMonth}-01`, to: lastMonthEnd },
  ];
  if (allowAll) presets.push({ key: "all", label: "Semua tanggal", from: null, to: null, all: true });
  return presets;
}

/**
 * Satu kolom rentang tanggal: pintasan di kiri, kalender di kanan. Klik
 * pertama memilih awal, klik kedua memilih akhir.
 */
export function DateRangePicker({
  from,
  to,
  all = false,
  onChange,
  presets = standardPresets(),
  label = "Rentang tanggal",
  placeholder = "Pilih rentang",
  className,
  id,
  min,
  max,
}: {
  from: string;
  to: string;
  /** Sedang "Semua tanggal". */
  all?: boolean;
  onChange: (range: { from: string | null; to: string | null; all: boolean }) => void;
  presets?: DatePreset[];
  label?: string;
  placeholder?: string;
  className?: string;
  id?: string;
  min?: string;
  max?: string;
}) {
  const [open, setOpen] = useState(false);
  const [start, setStart] = useState<string | null>(null);
  const [hover, setHover] = useState<string | undefined>();
  const [month, setMonth] = useState((isIsoDate(to) ? to : todayIso()).slice(0, 7));
  const active = all ? presets.find((p) => p.all) : presets.find((p) => !p.all && p.from === (from || null) && p.to === (to || null));
  const range = formatRange(from, to);
  const text = all ? (active?.label ?? "Semua tanggal") : active && range ? `${active.label} · ${range}` : range;

  const choose = (iso: string) => {
    if (!start) {
      setStart(iso);
      return;
    }
    const [a, b] = [start, iso].sort();
    setStart(null);
    setHover(undefined);
    onChange({ from: a, to: b, all: false });
    setOpen(false);
  };

  return (
    <Popover.Root
      open={open}
      onOpenChange={(next) => {
        setOpen(next);
        setStart(null);
        setHover(undefined);
        if (next) setMonth((isIsoDate(to) ? to : isIsoDate(from) ? from : todayIso()).slice(0, 7));
      }}
    >
      <Trigger
        id={id}
        aria-label={`${label}: ${text || placeholder}`}
        text={text}
        placeholder={placeholder}
        open={open}
        clearable={false}
        className={cn("w-full sm:w-auto sm:min-w-56", className)}
      />
      <PopoverContent>
        <div className="flex flex-col gap-3 sm:flex-row">
          <div className="flex flex-wrap gap-1 sm:w-40 sm:flex-col sm:flex-nowrap sm:border-r sm:border-line sm:pr-3" role="group" aria-label="Pintasan tanggal">
            {presets.map((preset) => {
              const pressed = preset.key === active?.key;
              return (
                <button
                  key={preset.key}
                  type="button"
                  aria-pressed={pressed}
                  onClick={() => {
                    onChange({ from: preset.from, to: preset.to, all: Boolean(preset.all) });
                    setOpen(false);
                  }}
                  className={cn(
                    "h-8 rounded-lg px-2.5 text-left text-xs transition-colors sm:text-[13px]",
                    pressed ? "bg-brand-50 font-semibold text-brand-800" : "text-stone-600 hover:bg-stone-100 hover:text-ink",
                  )}
                >
                  {preset.label}
                </button>
              );
            })}
          </div>
          <div>
            <Calendar
              value={start ?? (all ? undefined : from || undefined)}
              rangeEnd={start ? "" : all ? "" : to || ""}
              hover={start ? hover : undefined}
              onHover={setHover}
              onSelect={choose}
              month={month}
              onMonthChange={setMonth}
              min={min}
              max={max}
            />
            <p className="mt-2 border-t border-line pt-2 text-xs text-stone-500" aria-live="polite">
              {start ? `Mulai ${formatDay(start)}. Pilih tanggal akhir.` : "Pilih tanggal awal, lalu tanggal akhir."}
            </p>
          </div>
        </div>
      </PopoverContent>
    </Popover.Root>
  );
}
