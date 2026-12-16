import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import HrRequestsPage from "../page";
import SchedulesPage from "../../schedules/page";
import ShiftPatternsPage from "../../shift-patterns/page";
import OvertimesPage from "../../overtimes/page";
import LeaveBalancesPage from "../../leave-balances/page";
import ReimbursementsPage from "../../reimbursements/page";
import EmployeeLoanDetailPage from "../../employee-loans/detail/page";
import SelfServicePage from "../../self-service/page";
import type { HrRequest } from "@/components/hr/shared";
import { chooseOption, makeSession, mockApi, renderPage } from "@/test/render";

const meta = { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 };
const ok = { redirect: null, flash: [{ type: "success", message: "OK" }] };
const employee = { id: 3, code: "K-003", name: "Rina Gudang", position: "Picker" };

function request(extra: Partial<HrRequest> = {}): HrRequest {
  return {
    key: "leave:5",
    type: "leave",
    type_label: "Cuti / Izin",
    id: 5,
    code: null,
    employee,
    summary: "Cuti Tahunan 2 hari",
    reason: "Acara keluarga",
    status: "pending",
    status_label: "Menunggu",
    status_tone: "warning",
    rejection_reason: null,
    created_at: "2026-11-01T08:00:00+07:00",
    decided_at: null,
    requested_by: "Rina Gudang",
    has_attachment: false,
    attachment_url: null,
    details: { date: "2026-11-10", period_label: "10–11 Nov 2026", days: 2, is_half_day: false, leave_type: "Cuti Tahunan", category: "cuti" },
    approvals: [{ level: 1, kind_label: "Atasan langsung", status: "pending", status_label: "Menunggu", approver: "Budi", decided_by: null, decided_at: null, note: null }],
    can_decide: true,
    can_cancel: false,
    ...extra,
  };
}

describe("Persetujuan HR", () => {
  const index = (rows: HrRequest[]) => ({
    view: "admin.hr-requests.index",
    flash: [],
    data: {
      requests: { data: rows, meta: null },
      tab: "waiting",
      types: [
        { value: "leave", label: "Cuti / Izin", waiting: 1 },
        { value: "overtime", label: "Lembur", waiting: 0 },
      ],
      waitingTotal: rows.length,
      canApprove: true,
    },
  });

  it("menyetujui satu pengajuan lewat panel", async () => {
    const { calls } = mockApi({ "/admin/hr-requests": index([request()]), "POST /admin/hr-requests/leave/5/approve": ok });
    const user = userEvent.setup();
    renderPage(<HrRequestsPage />, { url: "/hr-requests?buka=leave:5" });

    const dialog = await screen.findByRole("dialog");
    expect(await within(dialog).findByText(/Atasan langsung/)).toBeInTheDocument();
    await user.click(within(dialog).getByRole("button", { name: /Setujui/ }));
    const modal = (await screen.findAllByRole("dialog")).at(-1)!;
    await user.type(within(modal).getByRole("textbox"), "Oke");
    await user.click(within(modal).getByRole("button", { name: "Setujui" }));
    await waitFor(() => expect(calls.find((c) => c.method === "POST")?.path).toBe("/admin/hr-requests/leave/5/approve"));
    expect(calls.find((c) => c.method === "POST")?.body).toMatchObject({ note: "Oke" });
  });

  it("menolak wajib alasan dan mengirimnya", async () => {
    const { calls } = mockApi({ "/admin/hr-requests": index([request()]), "POST /admin/hr-requests/leave/5/reject": ok });
    const user = userEvent.setup();
    renderPage(<HrRequestsPage />, { url: "/hr-requests?buka=leave:5" });
    const dialog = await screen.findByRole("dialog");
    await user.click(await within(dialog).findByRole("button", { name: /Tolak/ }));
    const modal = (await screen.findAllByRole("dialog")).at(-1)!;
    await user.type(within(modal).getByRole("textbox"), "Stok opname");
    await user.click(within(modal).getByRole("button", { name: "Tolak" }));
    await waitFor(() => expect(calls.find((c) => c.method === "POST")?.body).toEqual({ reason: "Stok opname" }));
  });

  it("menyetujui banyak sekaligus", async () => {
    const { calls } = mockApi({ "/admin/hr-requests": index([request(), request({ key: "overtime:9", type: "overtime", id: 9, type_label: "Lembur", details: { date: "2026-11-03", time_range: "17:00–19:00", duration_label: "2 jam", compensation_label: "Dibayar", planned_minutes: 120 } })]), "POST /admin/hr-requests/bulk-approve": ok });
    const user = userEvent.setup();
    renderPage(<HrRequestsPage />, { url: "/hr-requests" });
    await screen.findAllByText("Rina Gudang");
    const boxes = screen.getAllByRole("checkbox");
    await user.click(boxes[0]);
    await user.click(screen.getByRole("button", { name: /Setujui terpilih/ }));
    await waitFor(() => expect(calls.find((c) => c.method === "POST")?.body).toEqual({ items: ["leave:5", "overtime:9"] }));
  });

  it("tanpa wewenang tidak ada tombol putus", async () => {
    mockApi({ "/admin/hr-requests": index([request({ can_decide: false })]) }, makeSession({}, ["hr-requests.view"]));
    renderPage(<HrRequestsPage />, { url: "/hr-requests?buka=leave:5" });
    const dialog = await screen.findByRole("dialog");
    expect(await within(dialog).findByText(/Atasan langsung/)).toBeInTheDocument();
    expect(within(dialog).queryByRole("button", { name: /Setujui/ })).not.toBeInTheDocument();
  });
});

describe("Jadwal Shift & Pola Shift", () => {
  const schedules = {
    view: "admin.schedules.index",
    flash: [],
    data: {
      rows: [
        {
          employee: { id: 3, code: "K-003", name: "Rina Gudang", position: "Picker", pattern: null, shift: "Pagi" },
          days: {
            "2026-11-02": { shift_id: 1, label: "Pagi", time: "08:00–17:00", source: "employee", scheduled: false, note: null },
            "2026-11-03": { shift_id: null, label: null, time: null, source: "schedule", scheduled: true, note: "Tukar" },
          },
        },
      ],
      meta,
      dates: [
        { date: "2026-11-02", label: "Sen 2/11", weekday: 1, holiday: null, working: 1 },
        { date: "2026-11-03", label: "Sel 3/11", weekday: 2, holiday: null, working: 0 },
      ],
      start: "2026-11-02",
      days: 7,
      shifts: [{ id: 1, name: "Pagi", start_time: "08:00:00", end_time: "17:00:00" }],
      patterns: [{ id: 2, name: "2-2", cycle: [1, 1, null, null] }],
      positions: [],
    },
  };

  it("mengubah satu sel jadwal jadi libur", async () => {
    const { calls } = mockApi({ "/admin/schedules": schedules, "PUT /admin/schedules": ok });
    const user = userEvent.setup();
    renderPage(<SchedulesPage />, { url: "/schedules" });
    await user.click(await screen.findByRole("button", { name: /Ubah jadwal Rina Gudang, Sen 2\/11: Pagi/ }));
    const modal = await screen.findByRole("dialog");
    await user.click(within(modal).getByText("Libur"));
    await user.click(within(modal).getByRole("button", { name: /Simpan jadwal/ }));
    await waitFor(() => expect(calls.find((c) => c.method === "PUT")?.body).toMatchObject({ employee_ids: [3], from: "2026-11-02", to: "2026-11-02", mode: "off" }));
  });

  it("hanya-lihat tidak bisa mengubah sel", async () => {
    mockApi({ "/admin/schedules": schedules }, makeSession({}, ["schedules.view"]));
    renderPage(<SchedulesPage />, { url: "/schedules" });
    await screen.findByText("Rina Gudang");
    expect(screen.queryByRole("button", { name: /Ubah jadwal/ })).not.toBeInTheDocument();
  });

  it("membuat pola shift baru", async () => {
    const { calls } = mockApi({
      "/admin/shift-patterns": { view: "admin.shift-patterns.index", flash: [], data: { patterns: [], shifts: [{ id: 1, name: "Pagi", start_time: "08:00:00", end_time: "17:00:00", is_active: true }] } },
      "POST /admin/shift-patterns": ok,
    });
    const user = userEvent.setup();
    renderPage(<ShiftPatternsPage />, { url: "/shift-patterns" });
    await user.click(await screen.findByRole("button", { name: /Pola baru/ }));
    const modal = await screen.findByRole("dialog");
    await user.type(within(modal).getByRole("textbox", { name: /Nama pola/ }), "5-2");
    await user.click(within(modal).getByRole("button", { name: /Simpan pola/ }));
    await waitFor(() => expect(calls.find((c) => c.method === "POST")?.body).toMatchObject({ name: "5-2", cycle: [1, 1, 1, 1, 1, null, null] }));
  });
});

describe("Lembur, Saldo Cuti, Reimbursement, Kasbon", () => {
  it("rekap lembur menampilkan jam tertimbang", async () => {
    mockApi({
      "/admin/overtimes": {
        view: "admin.overtimes.index",
        flash: [],
        data: {
          tab: "recap",
          counts: { approved: 1 },
          approvedHours: 2.5,
          month: "2026-11",
          employees: [employee],
          positions: [],
          requests: null,
          recap: { data: [{ employee, days: 1, workday_hours: 2.5, offday_hours: 0, weighted_hours: 4.5, lines: [{ date: "2026-11-02", hours: 2.5, weighted: 4.5, off_day: false, source: "pengajuan" }] }], meta },
          rules: { require_request: true, cap_to_actual: true, min_minutes: 30, rounding: "30", max_hours_per_day: 4 },
        },
      },
    });
    renderPage(<OvertimesPage />, { url: "/overtimes?tab=recap" });
    expect((await screen.findAllByText("4,5")).length).toBeGreaterThan(0);
    expect(screen.getByText("Wajib ajukan")).toBeInTheDocument();
  });

  it("menyesuaikan saldo cuti karyawan terpilih", async () => {
    const { calls } = mockApi({
      "/admin/leave-balances": {
        view: "admin.leave-balances.index",
        flash: [],
        data: {
          rows: { data: [{ employee: { ...employee, joined_at: "2024-01-01" }, balance: { entitled: 12, carried: 0, adjusted: 0, collective: 1, used: 2, pending: 1, remaining: 9 } }], meta },
          types: [{ id: 1, name: "Cuti Tahunan", annual_quota: 12 }],
          typeId: 1,
          year: 2026,
          positions: [],
          adjustments: [],
          policy: { balance_enabled: true, eligible_months: 12, accrual: "annual", carry_over_max: 0, carry_over_expiry_month: 6, collective_deducts: true },
        },
      },
      "POST /admin/leave-balances/adjust": ok,
    });
    const user = userEvent.setup();
    renderPage(<LeaveBalancesPage />, { url: "/leave-balances" });
    expect((await screen.findAllByText("9")).length).toBeGreaterThan(0);
    await user.click(screen.getAllByRole("checkbox")[0]);
    await user.click(screen.getByRole("button", { name: /Sesuaikan/ }));
    const modal = await screen.findByRole("dialog");
    await user.type(within(modal).getByRole("spinbutton", { name: /Hari/ }), "2");
    await user.type(within(modal).getByRole("textbox", { name: /Alasan/ }), "Saldo pindahan");
    await user.click(within(modal).getByRole("button", { name: /Simpan/ }));
    await waitFor(() => expect(calls.find((c) => c.method === "POST")?.body).toMatchObject({ employee_ids: [3], leave_type_id: "1", year: "2026", days: "2", note: "Saldo pindahan" }));
  });

  it("menandai reimbursement dibayar langsung", async () => {
    const claim = request({
      key: "reimbursement:4",
      type: "reimbursement",
      type_label: "Reimbursement",
      id: 4,
      code: "RB-0004",
      status: "approved",
      status_label: "Disetujui",
      status_tone: "success",
      can_decide: false,
      details: { date: "2026-11-02", type: "Bensin", amount: 150000, approved_amount: null, payable_amount: 150000, payout: "direct", payout_label: "Langsung", pay_status_label: "Belum dibayar", paid_at: null, payroll_run_id: null },
    });
    const { calls } = mockApi({
      "/admin/reimbursements": {
        view: "admin.reimbursements.index",
        flash: [],
        data: { reimbursements: { data: [claim], meta }, counts: { approved: 1 }, totals: { pending: 0, unpaid: 150000 }, types: [], employees: [employee], positions: [], payrollActive: true },
      },
      "POST /admin/reimbursements/4/pay": ok,
    });
    const user = userEvent.setup();
    renderPage(<ReimbursementsPage />, { url: "/reimbursements?buka=reimbursement:4" });
    const dialog = await screen.findByRole("dialog");
    await user.click(await within(dialog).findByRole("button", { name: /Tandai dibayar/ }));
    await user.click(await screen.findByRole("button", { name: "Tandai dibayar" }));
    await waitFor(() => expect(calls.some((c) => c.method === "POST" && c.path === "/admin/reimbursements/4/pay")).toBe(true));
  });

  it("mencatat cicilan kasbon dibayar tunai", async () => {
    const loan = request({ key: "loan:6", type: "loan", type_label: "Kasbon", id: 6, code: "KB-0006", status: "approved", status_label: "Disetujui", status_tone: "info", can_decide: false, details: { kind_label: "Kasbon", principal: 1000000, installments: 2, installment_amount: 500000, start_period: "2026-11" } });
    const { calls } = mockApi({
      "/admin/employee-loans/6": {
        view: "admin.employee-loans.show",
        flash: [],
        data: {
          loan: {
            id: 6,
            code: "KB-0006",
            principal: 1000000,
            status: "approved",
            paid_amount: 500000,
            remaining_amount: 500000,
            schedule: [
              { id: 11, number: 1, period: "2026-11", amount: 500000, paid_at: "2026-11-30", paid_via: "payroll", note: null, payroll_run_id: 2, payroll_run: { id: 2, code: "GJ-1", period: "2026-11" } },
              { id: 12, number: 2, period: "2026-12", amount: 500000, paid_at: null, paid_via: null, note: null, payroll_run_id: null, payroll_run: null },
            ],
          },
          request: loan,
        },
      },
      "POST /admin/employee-loans/6/installments/12/pay": ok,
    });
    const user = userEvent.setup();
    renderPage(<EmployeeLoanDetailPage />, { url: "/employee-loans/detail?id=6" });
    expect((await screen.findAllByText(/Lunas \(gaji\)/)).length).toBeGreaterThan(0);
    await user.click(screen.getAllByRole("button", { name: /Bayar tunai/ })[0]);
    await user.click(await screen.findByRole("button", { name: "Catat lunas" }));
    await waitFor(() => expect(calls.some((c) => c.path === "/admin/employee-loans/6/installments/12/pay")).toBe(true));
  });
});

describe("Pengajuan Saya", () => {
  const data = {
    employee: { id: 3, code: "K-003", name: "Rina Gudang", position: "Picker", supervisor: "Budi", joined_at: "2024-01-01" },
    approvals: [],
    features: { claims: true, payslips: true, correction_max_days: 7, overtime_max_hours: 4 },
    today: { status: "present", label: "Hadir", variant: "success", check_in: "07:55", check_out: null, shift: "Pagi 08:00–17:00", late_minutes: 0, note: null },
    schedule: [{ date: "2026-11-02", label: "Sen, 2 Nov", shift: "Pagi 08:00–17:00" }],
    balances: [{ type: { id: 1, name: "Cuti Tahunan" }, remaining: 9, used: 2, pending: 0, entitled: 12 }],
    requests: { data: [request({ can_decide: false, can_cancel: true })], meta },
    leaveTypes: [{ id: 1, name: "Cuti Tahunan", category: "cuti", uses_balance: true, allow_half_day: true, requires_attachment: false, max_days_per_request: null, min_notice_days: 3 }],
    shifts: [],
    reimbursementTypes: [{ id: 2, name: "Bensin", per_claim_limit: 500000, annual_limit: null, requires_receipt: true }],
    payslips: [{ id: 8, period: "2026-10", status: "paid", take_home: 5000000, pdf_url: "/admin/self-service/payslips/8/pdf" }],
  };

  it("menampilkan ringkasan dan mengirim pengajuan cuti", async () => {
    const { calls } = mockApi({ "/admin/self-service": { view: "admin.self-service.index", flash: [], data }, "POST /admin/self-service/leave": ok }, makeSession({}, []));
    const user = userEvent.setup();
    renderPage(<SelfServicePage />, { url: "/self-service" });
    expect(await screen.findByText("Halo, Rina")).toBeInTheDocument();
    expect(screen.getByText("Hadir")).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: /Ajukan Cuti/ }));
    const modal = await screen.findByRole("dialog");
    await user.type(within(modal).getByRole("textbox", { name: /Alasan/ }), "Pulang kampung");
    await user.click(within(modal).getByRole("button", { name: /Kirim pengajuan/ }));
    await waitFor(() => expect(calls.find((c) => c.method === "POST")?.path).toBe("/admin/self-service/leave"));
    const body = calls.find((c) => c.method === "POST")?.body as FormData;
    expect(body.get("leave_type_id")).toBe("1");
    expect(body.get("reason")).toBe("Pulang kampung");
    expect(body.get("employee_id")).toBeNull();
  });

  it("kasbon memilih jenis lewat Select dan slip gaji bisa diunduh", async () => {
    mockApi({ "/admin/self-service": { view: "admin.self-service.index", flash: [], data } }, makeSession({}, []));
    const user = userEvent.setup();
    renderPage(<SelfServicePage />, { url: "/self-service?tab=payslips" });
    const link = await screen.findByRole("link", { name: /PDF/ });
    expect(link).toHaveAttribute("href", "/admin/self-service/payslips/8/pdf");
    await user.click(screen.getByRole("button", { name: /Ajukan Reimbursement/ }));
    const modal = await screen.findByRole("dialog");
    expect(within(modal).getByText(/Maks Rp/)).toBeInTheDocument();
    await chooseOption(user, within(modal).getAllByRole("combobox")[0], "Bensin");
  });
});
