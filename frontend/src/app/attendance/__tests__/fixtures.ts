import type { AttendanceDayData, EmployeeData, PunchData, WorkShiftData } from "@/components/attendance/shared";

export const shift: WorkShiftData = {
  id: 1,
  name: "Pagi",
  start_time: "08:00",
  end_time: "17:00",
  break_start: "12:00",
  break_end: "13:00",
  work_days: [1, 2, 3, 4, 5, 6],
  late_tolerance_minutes: 10,
  is_active: true,
  time_range: "08:00–17:00",
  break_range: "12:00–13:00",
  days_label: "Sen–Sab",
  is_overnight: false,
};

export function employee(id: number, name: string, overrides: Partial<EmployeeData> = {}): EmployeeData {
  return {
    id,
    code: `K-000${id}`,
    name,
    position: "Staf Gudang",
    phone: null,
    user_id: null,
    work_shift_id: 1,
    job_position_id: 1,
    attendance_method: "machine",
    machine_pin: String(100 + id),
    joined_at: "2026-09-30T17:00:00.000000Z",
    is_active: true,
    method_label: "Mesin",
    initials: name
      .split(" ")
      .map((p) => p[0])
      .join(""),
    work_shift: shift,
    ...overrides,
  };
}

export function punch(id: number, at: string, overrides: Partial<PunchData> = {}): PunchData {
  return {
    id,
    employee_id: 1,
    source: "machine",
    type: null,
    punched_at: at,
    machine_pin: "101",
    distance_meters: null,
    outside_radius: false,
    source_label: "Mesin",
    has_selfie: false,
    ...overrides,
  };
}

export function day(emp: EmployeeData, overrides: Partial<AttendanceDayData> = {}): AttendanceDayData {
  return {
    employee: emp,
    date: "2026-12-15T00:00:00+07:00",
    shift,
    status: "hadir",
    label: "Hadir",
    variant: "success",
    isWorkday: true,
    checkIn: null,
    checkOut: null,
    lateMinutes: 0,
    earlyMinutes: 0,
    missingCheckOut: false,
    leave: null,
    holiday: null,
    notes: [],
    ...overrides,
  };
}
