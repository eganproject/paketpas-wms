"use client";

import Link from "next/link";
import type { ReactNode } from "react";
import { Icons } from "@/components/icons";
import { Badge, type BadgeTone } from "@/components/ui/badge";
import { formatTime } from "@/lib/format";
import { cn } from "@/lib/utils";

/* ------------------------------------------------------------------ tipe -- */

export interface WorkShiftData {
  id: number;
  name: string;
  start_time: string;
  end_time: string;
  break_start: string | null;
  break_end: string | null;
  work_days: number[];
  late_tolerance_minutes: number;
  is_active: boolean;
  time_range: string | null;
  break_range: string | null;
  days_label: string | null;
  is_overnight: boolean | null;
  employees_count?: number;
}

export interface EmployeeData {
  id: number;
  code: string;
  name: string;
  position: string | null;
  phone: string | null;
  user_id: number | null;
  work_shift_id: number | null;
  job_position_id: number | null;
  attendance_method: "machine" | "phone" | "both";
  machine_pin: string | null;
  joined_at: string | null;
  is_active: boolean;
  supervisor_id?: number | null;
  shift_pattern_id?: number | null;
  pattern_start_date?: string | null;
  employment_status?: string | null;
  employment_status_label?: string | null;
  contract_end_date?: string | null;
  method_label: string | null;
  initials: string | null;
  work_shift?: WorkShiftData | null;
  user?: { id: number; email: string; name?: string } | null;
}

export interface PunchData {
  id: number;
  employee_id: number | null;
  source: "machine" | "phone";
  type: string | null;
  punched_at: string;
  machine_pin: string | null;
  distance_meters: number | null;
  outside_radius: boolean;
  source_label: string | null;
  has_selfie: boolean;
  device?: { id: number; name: string } | null;
  location?: { id: number; name: string } | null;
}

export interface LeaveData {
  id: number;
  employee_id: number;
  type: "izin" | "sakit" | "cuti";
  start_date: string;
  end_date: string;
  is_half_day: boolean;
  reason: string | null;
  type_label: string | null;
  variant: string | null;
  days: number | null;
  period_label: string | null;
  has_attachment: boolean;
  created_at?: string;
  leave_type_id?: number | null;
  days_taken?: number | string | null;
  status?: "pending" | "approved" | "rejected" | "cancelled";
  status_label?: string | null;
  status_tone?: string | null;
  rejection_reason?: string | null;
  leave_type?: { id: number; name: string } | null;
  employee?: Pick<EmployeeData, "id" | "code" | "name" | "position"> | null;
  creator?: { id: number; name: string } | null;
}

/** AttendanceDay (objek PHP biasa, kunci camelCase). */
export interface AttendanceDayData {
  employee: EmployeeData;
  date: string;
  shift: WorkShiftData | null;
  status: string;
  label: string;
  variant: string;
  isWorkday: boolean;
  checkIn: PunchData | null;
  checkOut: PunchData | null;
  lateMinutes: number;
  earlyMinutes: number;
  missingCheckOut: boolean;
  leave: LeaveData | null;
  holiday: string | null;
  notes: string[];
}

export interface AttendanceSummary {
  workdays: number;
  present: number;
  late: number;
  late_minutes: number;
  early: number;
  izin: number;
  sakit: number;
  cuti: number;
  absent: number;
  rate: number | null;
}

/* ----------------------------------------------------------------- label -- */

export const LEAVE_TYPES: Array<{ value: LeaveData["type"]; label: string }> = [
  { value: "izin", label: "Izin" },
  { value: "sakit", label: "Sakit" },
  { value: "cuti", label: "Cuti" },
];

export const ATTENDANCE_METHODS: Array<{ value: EmployeeData["attendance_method"]; label: string }> = [
  { value: "machine", label: "Mesin" },
  { value: "phone", label: "HP" },
  { value: "both", label: "Mesin & HP" },
];

const TONES: BadgeTone[] = ["neutral", "success", "warning", "danger", "info", "brand", "dark", "purple"];

/** Varian badge Blade (success, warning, ...) → nada Badge. */
export function tone(variant: string | null | undefined): BadgeTone {
  return TONES.includes(variant as BadgeTone) ? (variant as BadgeTone) : "neutral";
}

/** Catatan hari digabung seperti AttendanceDay::note(). */
export function dayNote(day: Pick<AttendanceDayData, "notes">): string | null {
  return day.notes && day.notes.length ? day.notes.join(" · ") : null;
}

/* -------------------------------------------------------------- tanggal -- */

const TZ = "Asia/Jakarta";

/** Nilai tanggal dari Laravel (ISO, UTC) → "YYYY-MM-DD" di Asia/Jakarta, untuk <input type="date">. */
export function toDateInput(value: string | null | undefined): string {
  if (!value) return "";
  if (/^\d{4}-\d{2}-\d{2}$/.test(value)) return value;
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? "" : new Intl.DateTimeFormat("en-CA", { timeZone: TZ }).format(d);
}

/** "YYYY-MM" di Asia/Jakarta, untuk <input type="month">. */
export function toMonthInput(value: string | null | undefined): string {
  return toDateInput(value).slice(0, 7);
}

/** "Sen, 3 Des" seperti translatedFormat('D, j M'). */
export function formatShortDay(value: string | null | undefined): string {
  if (!value) return "-";
  const d = new Date(/^\d{4}-\d{2}-\d{2}$/.test(value) ? `${value}T00:00:00+07:00` : value);
  if (Number.isNaN(d.getTime())) return "-";
  const parts = new Intl.DateTimeFormat("id-ID", { weekday: "short", day: "numeric", month: "short", timeZone: TZ }).formatToParts(d);
  const get = (type: string) => parts.find((p) => p.type === type)?.value ?? "";
  return `${get("weekday")}, ${get("day")} ${get("month")}`;
}

/** "Desember 2026" dari "2026-12". */
export function formatMonth(value: string | null | undefined): string {
  if (!value) return "-";
  const d = new Date(`${toMonthInput(value) || value}-01T00:00:00+07:00`);
  return Number.isNaN(d.getTime()) ? "-" : new Intl.DateTimeFormat("id-ID", { month: "long", year: "numeric", timeZone: TZ }).format(d);
}

/* ---------------------------------------------------------- komponen -- */

export function Initials({ value, className }: { value: string | null | undefined; className?: string }) {
  return (
    <span
      aria-hidden="true"
      className={cn("inline-flex size-8 shrink-0 items-center justify-center rounded-full bg-stone-100 text-xs font-semibold text-stone-700", className)}
    >
      {value || "?"}
    </span>
  );
}

/** Tanda sumber tap: mesin fingerprint atau HP (partial _source). */
export function PunchSource({ punch }: { punch: PunchData | null | undefined }) {
  if (!punch) return null;
  if (punch.source === "phone") {
    const hint = `Absen dari aplikasi HP${punch.distance_meters !== null && punch.distance_meters !== undefined ? `, ${punch.distance_meters} m dari lokasi` : ""}${punch.outside_radius ? " (di luar radius)" : ""}.`;
    return (
      <span title={hint} className="inline-flex items-center gap-1 rounded-md bg-sky-50 px-1.5 py-0.5 text-[11px] font-medium text-sky-700">
        <Icons.phone className="size-3" aria-hidden="true" />
        HP<span className="sr-only"> — {hint}</span>
      </span>
    );
  }
  const hint = `Tap jari di mesin fingerprint${punch.device ? ` ${punch.device.name}` : ""}.`;
  return (
    <span title={hint} className="inline-flex items-center gap-1 rounded-md bg-stone-100 px-1.5 py-0.5 text-[11px] font-medium text-stone-600">
      <Icons.fingerprint className="size-3" aria-hidden="true" />
      Mesin<span className="sr-only"> — {hint}</span>
    </span>
  );
}

/** Jam tap + sumbernya. */
export function PunchTime({ punch }: { punch: PunchData | null | undefined }) {
  return (
    <span className="inline-flex items-center gap-1.5">
      <span className="font-medium tabular text-ink">{punch ? formatTime(punch.punched_at) : "—"}</span>
      <PunchSource punch={punch} />
    </span>
  );
}

export function DayBadge({ day }: { day: Pick<AttendanceDayData, "variant" | "label"> }) {
  return <Badge tone={tone(day.variant)}>{day.label}</Badge>;
}

/** Tautan foto selfie: berkas tetap di alamat admin yang dilindungi. */
export function selfieUrl(punchId: number | string): string {
  return `/admin/attendance/punches/${punchId}/selfie`;
}

export function BackLink({ href, children }: { href: string; children: ReactNode }) {
  return (
    <Link href={href} className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
      <Icons.chevronLeft className="size-4" aria-hidden="true" /> {children}
    </Link>
  );
}
