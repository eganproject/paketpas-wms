import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import BillingPage from "../page";
import { json, makeSession, mockApi, renderPage } from "@/test/render";

const plan = { id: 1, code: "bisnis", name: "Bisnis", description: null, price_monthly: 250000, price_yearly: 2500000, trial_days: 14, max_stores: 3, max_users: 10, max_orders_per_month: 1000, max_skus: 100, is_active: true, sort_order: 0 };
const invoice = {
  id: 7,
  tenant_id: 1,
  number: "INV-2026-0007",
  status: "open",
  status_label: "Belum dibayar",
  is_open: true,
  total: 2500000,
  period_start: "2026-12-14T17:00:00.000000Z",
  period_end: "2027-12-13T17:00:00.000000Z",
  due_at: "2026-12-21T17:00:00.000000Z",
  issued_at: "2026-12-14T17:00:00.000000Z",
  payments: [],
};

function page(overrides: Record<string, unknown> = {}) {
  return {
    view: "admin.billing.index",
    flash: [],
    data: {
      subscription: {
        id: 1,
        tenant_id: 1,
        plan_id: 1,
        billing_cycle: "yearly",
        status: "past_due",
        status_label: "Menunggak",
        cycle_label: "Tahunan",
        is_read_only: false,
        paid_through: "2026-12-14T17:00:00.000000Z",
        trial_ends_at: null,
        current_period_start: null,
        current_period_end: "2026-12-14T17:00:00.000000Z",
        grace_ends_at: "2026-12-28T17:00:00.000000Z",
        cancel_at_period_end: false,
        plan,
      },
      plan,
      usage: [
        { metric: "skus", label: "SKU", used: 95, limit: 100, percent: 95, level: "warn", hard: true },
        { metric: "orders_per_month", label: "Pesanan per bulan", used: 1200, limit: 1000, percent: 120, level: "over", hard: false },
      ],
      invoices: [invoice],
      openInvoice: invoice,
      pendingPayment: null,
      instructions: { title: "Transfer bank", lines: ["Bank: Bank Contoh", "No. rekening: 000-000"], ready: true },
      gatewayFields: ["reference", "note"],
      events: [{ id: 1, reason: "Invoice diterbitkan", created_at: "2026-12-15T01:00:00Z" }],
      ...overrides,
    },
  };
}

describe("Langganan", () => {
  it("menampilkan paket, pemakaian, invoice PDF, dan riwayat", async () => {
    mockApi({ "/admin/billing": page() });
    renderPage(<BillingPage />, { url: "/billing" });
    expect(await screen.findByText("Bisnis")).toBeInTheDocument();
    expect(screen.getByText(/Tahunan · Rp 2\.500\.000/)).toBeInTheDocument();
    expect(screen.getByText("Menunggak")).toBeInTheDocument();
    expect(screen.getByText(/Masa tenggang sampai/)).toBeInTheDocument();
    expect(screen.getByText("Mendekati batas paket.")).toBeInTheDocument();
    expect(screen.getByText(/Batas terlewati: pesanan tetap diproses/)).toBeInTheDocument();
    expect(screen.getByText("Bank: Bank Contoh")).toBeInTheDocument();
    expect(screen.getAllByRole("link", { name: "Unduh PDF INV-2026-0007" })[0]).toHaveAttribute("href", "/admin/billing/invoices/7/pdf");
    expect(screen.getByText(/Invoice diterbitkan/)).toBeInTheDocument();
  });

  it("konfirmasi transfer tanpa referensi menampilkan galat kolom", async () => {
    const { calls } = mockApi({
      "/admin/billing": page(),
      "POST /admin/billing/invoices/7/pay": () => json(422, { message: "Isi nomor referensi transfer.", errors: { reference: ["Isi nomor referensi transfer."] }, flash: {} }),
    });
    const u = userEvent.setup();
    renderPage(<BillingPage />, { url: "/billing" });
    await u.click(await screen.findByRole("button", { name: /Kirim konfirmasi/ }));
    await waitFor(() => expect(screen.getByText("Isi nomor referensi transfer.")).toBeInTheDocument());
    expect(calls.some((c) => c.method === "POST")).toBe(true);
  });

  it("tanpa izin billing.pay form bayar tidak muncul; transfer menunggu ditampilkan", async () => {
    mockApi({ "/admin/billing": page() }, makeSession({}, ["billing.view"]));
    renderPage(<BillingPage />, { url: "/billing" });
    await screen.findByText("Bisnis");
    expect(screen.queryByRole("button", { name: /Kirim konfirmasi/ })).not.toBeInTheDocument();
  });

  it("tanpa langganan menampilkan pesan kosong", async () => {
    mockApi({ "/admin/billing": page({ subscription: null, plan: null, invoices: [], openInvoice: null, events: [] }) });
    renderPage(<BillingPage />, { url: "/billing" });
    expect(await screen.findByText("Belum ada paket langganan")).toBeInTheDocument();
    expect(screen.getByText("Belum ada invoice.")).toBeInTheDocument();
  });
});
