import type { WorkShiftData } from "@/components/attendance/shared";
import { cn } from "@/lib/utils";

function minutes(value: string | null | undefined): number | null {
  if (!value) return null;
  const [h, m] = value.split(":").map(Number);
  return Number.isFinite(h) && Number.isFinite(m) ? h * 60 + m : null;
}

/** Garis 24 jam: jam kerja (gelap) dan istirahat (terang). Shift malam dibagi dua. */
export function ShiftTimeline({ shift, className }: { shift: Pick<WorkShiftData, "start_time" | "end_time" | "break_start" | "break_end" | "name">; className?: string }) {
  const start = minutes(shift.start_time);
  const end = minutes(shift.end_time);
  if (start === null || end === null) return null;
  const day = 24 * 60;
  const segments = end > start ? [[start, end]] : [[start, day], [0, end]];
  const bStart = minutes(shift.break_start);
  const bEnd = minutes(shift.break_end);
  return (
    <span className={cn("relative block h-1.5 overflow-hidden rounded-full bg-stone-100", className)} aria-hidden="true" title={`${shift.name}: ${shift.start_time.slice(0, 5)}–${shift.end_time.slice(0, 5)}`}>
      {segments.map(([a, b]) => (
        <span key={a} className="absolute inset-y-0 rounded-full bg-stone-600" style={{ left: `${(a / day) * 100}%`, width: `${((b - a) / day) * 100}%` }} />
      ))}
      {bStart !== null && bEnd !== null && bEnd > bStart ? (
        <span className="absolute inset-y-0 bg-stone-300" style={{ left: `${(bStart / day) * 100}%`, width: `${((bEnd - bStart) / day) * 100}%` }} />
      ) : null}
    </span>
  );
}
