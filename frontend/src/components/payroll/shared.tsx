"use client";

import type { BadgeTone } from "@/components/ui/badge";
import { formatRupiah } from "@/lib/format";

/** Bentuk data Penggajian dari Laravel (App\Models\PayrollRun, Payslip, ...). */

export interface PayrollRunData {
  id: number;
  code: string;
  period: string;
  period_label: string | null;
  period_start: string;
  period_end: string;
  pay_date: string | null;
  status: "draft" | "approved" | "paid";
  status_label: string | null;
  notes: string | null;
  employees_count: number;
  // Angka gaji bisa tidak terkirim untuk pengguna tanpa izin data gaji.
  total_earnings?: string | number;
  total_deductions?: string | number;
  total_net_pay?: string | number;
  total_employer_contributions?: string | number;
  total_pph21?: string | number;
  approved_at: string | null;
  paid_at: string | null;
  creator?: { id: number; name: string } | null;
  approver?: { id: number; name: string } | null;
  payer?: { id: number; name: string } | null;
}

export interface PayslipLineData {
  id: number;
  group: "earning" | "deduction" | "employer" | "info";
  code: string;
  label: string;
  line_amount?: number;
  quantity: number | null;
  is_taxable: boolean;
  note: string | null;
}

export interface ManualLine {
  kind: "earning" | "deduction";
  label: string;
  amount: number | string;
  is_taxable: boolean;
}

export interface PayslipData {
  id: number;
  payroll_run_id: number;
  employee_id: number;
  employee_code: string;
  employee_name: string;
  position: string | null;
  pay_basis: string;
  ptkp_status: string;
  tax_method: string;
  tax_method_label: string | null;
  ter_category: string | null;
  ter_rate: number | null;
  period_workdays: number;
  employed_workdays: number;
  present_days: number;
  absent_days: number;
  permission_days: number;
  sick_days: number;
  leave_days: number;
  late_count: number;
  late_minutes: number;
  overtime_days: number;
  overtime_hours: number;
  overtime_holiday_hours: number;
  manual_lines: ManualLine[] | null;
  is_final_period: boolean;
  note: string | null;
  base_salary?: number;
  total_earnings?: number;
  total_deductions?: number;
  net_pay?: number;
  employer_contributions?: number;
  employer_bpjs?: number;
  employee_bpjs?: number;
  gross_pay?: number;
  pph21_amount?: number;
  pph21_dtp?: number;
  bank_name: string | null;
  bank_account_number: string | null;
  bank_account_name: string | null;
  tax_number: string | null;
  lines: PayslipLineData[];
}

export interface EmployeePayrollData {
  id: number;
  employee_id: number;
  pay_basis: "monthly" | "daily";
  pay_basis_label: string | null;
  base_salary?: string | number;
  daily_wage?: string | number;
  ptkp_status: string;
  ter_category: string | null;
  tax_number: string | null;
  tax_method: string | null;
  tax_method_label: string | null;
  is_taxable: boolean;
  bpjs_kesehatan: boolean;
  bpjs_kes_extra_members: number;
  bpjs_kes_number: string | null;
  bpjs_ketenagakerjaan: boolean;
  bpjs_pension: boolean;
  bpjs_tk_number: string | null;
  bank_name: string | null;
  bank_account_number: string | null;
  bank_account_name: string | null;
  is_active: boolean;
}

export interface PayrollComponentData {
  id: number;
  code: string;
  name: string;
  kind: "earning" | "deduction";
  kind_label: string | null;
  calculation: "fixed" | "per_present_day" | "percent_of_base";
  calculation_label: string | null;
  default_amount: string | number;
  is_fixed: boolean;
  is_taxable: boolean;
  applies_to_all: boolean;
  is_active: boolean;
  sort: number;
  assignments_count?: number;
}

export type Option = { value: string; label: string };

export const RUN_TONES: Record<string, BadgeTone> = { draft: "warning", approved: "info", paid: "success" };

export const PTKP_OPTIONS: Option[] = ["TK/0", "TK/1", "TK/2", "TK/3", "K/0", "K/1", "K/2", "K/3"].map((value) => ({ value, label: value }));

/** Nominal gaji; tanda pisah bila data gaji tidak terlihat oleh pengguna ini. */
export function money(value: unknown): string {
  return value === undefined || value === null ? "—" : formatRupiah(value);
}

/** Nilai komponen sesuai cara hitungnya: Rp untuk nominal, % untuk persen. */
export function componentValue(calculation: string, value: unknown): string {
  if (value === undefined || value === null) return "—";
  if (calculation === "percent_of_base") return `${Number(value).toLocaleString("id-ID", { maximumFractionDigits: 2 })}%`;
  return `${formatRupiah(value)}${calculation === "per_present_day" ? " / hari" : ""}`;
}
