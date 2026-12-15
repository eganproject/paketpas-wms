import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import PlatformTenantsPage from "../tenants/page";
import PlatformBillingPage from "../billing/page";
import PlatformPlansPage from "../plans/page";
import { makeSession, mockApi, renderPage } from "@/test/render";

const platformSession = makeSession({ user: { id: 1, name: "Admin", email: "admin@paketpas.test", initials: "AD", role: "Super Admin", is_super_admin: true, is_platform_admin: true } });

const tenants = {
  view: "admin.platform.tenants.index",
  flash: [],
  data: {
    tenants: [
      { id: 1, name: "Gudang Contoh", slug: "gudang-contoh", is_active: true, users_count: 4, stock_api_token_exists: true },
      { id: 2, name: "Klien Beta", slug: "klien-beta", is_active: false, users_count: 1, stock_api_token_exists: false },
    ],
  },
};

const plan = { id: 1, code: "bisnis", name: "Bisnis", description: null, price_monthly: 250000, price_yearly: 2500000, trial_days: null, max_stores: null, max_users: 10, max_orders_per_month: null, max_skus: 100, is_active: true, sort_order: 0 };

describe("Admin platform", () => {
  it("token API baru tampil sekali dari jawaban POST, tidak dari daftar", async () => {
    const { calls } = mockApi(
      {
        "/admin/platform/tenants": tenants,
        "POST /admin/platform/tenants/2/stock-api-token": {
          redirect: "/admin/platform/tenants",
          flash: { success: "Token API stok baru untuk Klien Beta dibuat." },
          new_stock_api_key: { tenant: "Klien Beta", value: "tok_baru_123" },
        },
      },
      platformSession,
    );
    const u = userEvent.setup();
    renderPage(<PlatformTenantsPage />, { url: "/platform/tenants" });
    expect((await screen.findAllByText("Klien Beta")).length).toBeGreaterThan(0);
    expect(screen.getAllByText("Belum ada").length).toBeGreaterThan(0);
    const buttons = screen.getAllByRole("button", { name: /Token API baru/ });
    await u.click(buttons[1]);
    await u.click(await screen.findByRole("button", { name: "Ya, buat token baru" }));
    expect(await screen.findByText("tok_baru_123")).toBeInTheDocument();
    expect(screen.getByText("Salin sekarang. Token ini hanya ditampilkan sekali.")).toBeInTheDocument();
    expect(calls.some((c) => c.method === "POST")).toBe(true);
  });

  it("bukan admin platform melihat pesan khusus admin platform", async () => {
    mockApi({ "/admin/platform/tenants": tenants }, makeSession({}, ["*"]));
    renderPage(<PlatformTenantsPage />, { url: "/platform/tenants" });
    expect(await screen.findByText("Khusus admin platform")).toBeInTheDocument();
  });

  it("tagihan klien: konfirmasi transfer, langganan, dan invoice belum dibayar", async () => {
    mockApi(
      {
        "/admin/platform/billing": {
          view: "admin.platform.billing.index",
          flash: [],
          data: {
            tenants: tenants.data.tenants,
            subscriptions: {
              2: { id: 4, tenant_id: 2, plan_id: 1, billing_cycle: "monthly", status: "past_due", status_label: "Menunggak", cycle_label: "Bulanan", is_read_only: false, paid_through: "2026-12-10T00:00:00Z", trial_ends_at: null, current_period_start: null, current_period_end: "2026-12-10T00:00:00Z", grace_ends_at: null, cancel_at_period_end: true, plan },
            },
            warnings: { 2: [{ metric: "skus", label: "SKU", used: 99, limit: 100, percent: 99, level: "warn", hard: true }] },
            pending: [{ id: 9, tenant_id: 2, invoice_id: 5, amount: 250000, status: "pending", status_label: "Menunggu", reference: "TRF-1", note: "Sudah transfer", created_at: "2026-12-15T01:00:00Z", invoice: { id: 5, number: "INV-5" } }],
            openInvoices: [{ id: 5, tenant_id: 2, number: "INV-5", status: "open", status_label: "Belum dibayar", is_open: true, total: 250000, period_start: "2026-12-10T00:00:00Z", period_end: "2027-01-09T00:00:00Z", due_at: "2026-12-17T00:00:00Z", issued_at: null }],
            plans: [plan],
            tenantNames: { 1: "Gudang Contoh", 2: "Klien Beta" },
            schedulerEnabled: false,
          },
        },
      },
      platformSession,
    );
    renderPage(<PlatformBillingPage />, { url: "/platform/billing" });
    expect(await screen.findByText(/Penagihan otomatis sedang nonaktif/)).toBeInTheDocument();
    expect(screen.getByText("Konfirmasi transfer menunggu (1)")).toBeInTheDocument();
    expect(screen.getAllByText(/ref\. TRF-1/).length).toBeGreaterThan(0);
    expect(screen.getAllByText("Bisnis · Bulanan").length).toBeGreaterThan(0);
    expect(screen.getAllByText("SKU 99/100").length).toBeGreaterThan(0);
    expect(screen.getAllByText("berhenti di akhir periode").length).toBeGreaterThan(0);
    expect(screen.getAllByText("Tanpa paket (tidak dibatasi)").length).toBeGreaterThan(0);
    expect(screen.getAllByRole("link", { name: "Unduh PDF INV-5" })[0]).toHaveAttribute("href", "/admin/platform/billing/invoices/5/pdf");
  });

  it("paket: kartu paket dan form paket baru", async () => {
    const { calls } = mockApi({ "/admin/platform/plans": { view: "admin.platform.plans.index", flash: [], data: { plans: [{ ...plan, subscriptions_count: 2 }] } }, "POST /admin/platform/plans": { redirect: "/admin/platform/plans", flash: { success: "Paket dibuat." } } }, platformSession);
    const u = userEvent.setup();
    renderPage(<PlatformPlansPage />, { url: "/platform/plans" });
    expect(await screen.findByText(/2 klien · Rp 250\.000\/bulan/)).toBeInTheDocument();
    await u.type(screen.getByRole("textbox", { name: /^Nama/ }), "Pro");
    await u.click(screen.getByRole("button", { name: /Buat paket/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "POST")).toBe(true));
    expect(calls.find((c) => c.method === "POST")?.body).toMatchObject({ name: "Pro", code: "", price_monthly: "0", max_skus: null, is_active: false });
  });
});
