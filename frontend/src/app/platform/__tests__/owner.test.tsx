import { screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import PlatformOverviewPage from "../overview/page";
import PlatformTenantDetailPage from "../tenants/detail/page";
import { makeSession, mockApi, renderPage } from "@/test/render";

const platformSession = makeSession({
  user: { id: 1, name: "Admin", email: "admin@paketpas.test", initials: "AD", role: "Super Admin", is_super_admin: true, is_platform_admin: true },
  modules: [{ code: "attendance", label: "Absensi & Karyawan", description: "Kehadiran", enabled: true }],
  module_override_labels: { plan: "Ikut paket", on: "Selalu aktif", off: "Selalu mati" },
});

const plan = { id: 1, code: "sewa", name: "Sewa", description: null, price_monthly: 750000, price_yearly: 7500000, trial_days: 0, max_stores: null, max_users: 10, max_orders_per_month: null, max_skus: 100, is_active: true, sort_order: 0 };

const client = { id: 2, name: "Toko Maju", contact_name: "Bu Sari", contact_phone: "0812-3456-7890", plan: "Sewa", status: "active", status_label: "Aktif", paid_through: "2027-04-01T00:00:00+07:00", trial_ends_at: null, contract_ends_on: "2027-09-01", last_login_at: null, is_active: true, contact_email: null };

const overview = {
  view: "admin.platform.overview",
  flash: [],
  data: {
    stats: { tenants: 3, active_tenants: 3, without_subscription: 1, mrr: 1750000, arr: 21000000, open_invoices: 2, open_total: 7750000, overdue_total: 750000, pending_payments: 1, revenue_this_month: 750000, new_this_month: 1 },
    statusCounts: { trialing: 1, active: 2, past_due: 0, suspended: 0, cancelled: 0 },
    statusLabels: { trialing: "Masa uji coba", active: "Aktif", past_due: "Menunggak", suspended: "Ditangguhkan", cancelled: "Berhenti" },
    revenue: [{ month: "2027-07", label: "Jul 2027", amount: 750000 }],
    contractsEnding: [client],
    trialsEnding: [],
    overdue: [],
    quiet: [{ ...client, id: 3, name: "Toko Sepi" }],
    moduleUsage: [{ code: "attendance", label: "Absensi & Karyawan", description: "", tenants: 2 }],
    recent: [{ id: 1, description: "Modul Absensi & Karyawan: Ikut paket -> Selalu mati (sekarang tertutup)", user_name: "Admin", created_at: "2027-07-25T08:00:00+07:00", tenant: { id: 2, name: "Toko Maju" } }],
    contractWarnDays: 45,
  },
};

const tenant = {
  id: 2,
  name: "Toko Maju",
  slug: "toko-maju",
  is_active: true,
  users_count: 1,
  stock_api_token_exists: false,
  created_at: "2027-03-01T08:00:00+07:00",
  updated_at: "2027-03-01T08:00:00+07:00",
  contact_name: "Bu Sari",
  contact_phone: "0812-3456-7890",
  contact_email: "sari@toko-maju.test",
  business_type: "Fashion",
  city: "Bandung",
  address: null,
  notes: "Butuh pelatihan gudang",
  contract_started_on: "2027-03-01",
  contract_months: null,
  contract_months_effective: 6,
  contract_ends_on: "2027-09-01",
  in_minimum_contract: true,
};

const subscription = { id: 4, tenant_id: 2, plan_id: 1, billing_cycle: "monthly", status: "active", status_label: "Aktif", cycle_label: "Bulanan", is_read_only: false, paid_through: "2027-04-01T00:00:00+07:00", trial_ends_at: null, current_period_start: null, current_period_end: "2027-04-01T00:00:00+07:00", grace_ends_at: null, cancel_at_period_end: false, plan };

const detail = {
  view: "admin.platform.tenants.show",
  flash: [],
  data: {
    tenant,
    subscription,
    modules: { attendance: { source: "off", enabled: false } },
    usage: [{ metric: "skus", label: "SKU", used: 10, limit: 100, percent: 10, level: "ok", hard: true }],
    users: [{ id: 7, name: "Sari", email: "owner@toko-maju.test", is_active: true, last_login_at: "2027-03-02T08:00:00+07:00", created_at: null, role: { id: 1, name: "Pemilik" } }],
    stores: [{ id: 1, channel: "shopee", name: "Toko Maju Official", status: "connected", is_active: true, last_order_poll_at: null, last_webhook_at: null }],
    invoices: [
      { id: 11, tenant_id: 2, number: "INV-11", kind: "one_time", kind_label: "Sekali bayar", status: "open", status_label: "Belum dibayar", is_open: true, total: 7000000, period_start: "2027-03-02T00:00:00+07:00", period_end: "2027-03-02T00:00:00+07:00", due_at: "2027-03-09T00:00:00+07:00", issued_at: null },
      { id: 10, tenant_id: 2, number: "INV-10", kind: "subscription", kind_label: "Langganan", status: "paid", status_label: "Lunas", is_open: false, total: 750000, period_start: "2027-03-01T00:00:00+07:00", period_end: "2027-04-01T00:00:00+07:00", due_at: "2027-03-01T00:00:00+07:00", issued_at: null },
    ],
    events: [{ id: 1, reason: "Invoice INV-10 lunas", from_status: "trialing", to_status: "active", created_at: "2027-03-01T09:00:00+07:00" }],
    audit: [{ id: 3, action: "tenant.profile", description: "Profil/kontrak diubah: contact_name", user_name: "Admin", created_at: "2027-03-01T10:00:00+07:00" }],
    orders: [{ month: "2027-03", label: "Mar 2027", count: 42 }],
    plans: [plan],
    activity: { last_login_at: "2027-03-02T08:00:00+07:00", last_order_at: null, active_users: 1, users_seen_7d: 1 },
    billing: { open_total: 7000000, paid_total: 750000, setup_fee_default: 7000000, setup_fee_description: "Implementasi & Kustomisasi (bulan pertama, remote)", default_contract_months: 6 },
  },
};

describe("Dashboard pemilik", () => {
  it("ringkasan: MRR, daftar perhatian, dan riwayat terbaru", async () => {
    mockApi({ "/admin/platform/overview": overview }, platformSession);
    renderPage(<PlatformOverviewPage />, { url: "/platform/overview" });

    expect(await screen.findByText("Pendapatan bulanan (MRR)")).toBeInTheDocument();
    const ending = screen.getByRole("list", { name: "Kontrak hampir selesai" });
    expect(within(ending).getByText("Toko Maju")).toBeInTheDocument();
    expect(within(ending).getByRole("link")).toHaveAttribute("href", "/platform/tenants/detail?id=2");
    expect(screen.getByText("Semua klien membayar tepat waktu.")).toBeInTheDocument();
    expect(within(screen.getByRole("list", { name: "Jarang dipakai" })).getByText("Toko Sepi")).toBeInTheDocument();
    expect(screen.getByText(/Selalu mati \(sekarang tertutup\)/)).toBeInTheDocument();
    expect(screen.getByText("2 klien")).toBeInTheDocument();
  });

  it("ringkasan tertutup untuk selain admin platform", async () => {
    mockApi({ "/admin/platform/overview": overview }, makeSession({}, ["*"]));
    renderPage(<PlatformOverviewPage />, { url: "/platform/overview" });
    expect(await screen.findByText("Khusus admin platform")).toBeInTheDocument();
  });

  it("detail klien: profil, modul, invoice sekali bayar, dan riwayat", async () => {
    mockApi({ "/admin/platform/tenants/2": detail }, platformSession);
    const u = userEvent.setup();
    renderPage(<PlatformTenantDetailPage />, { url: "/platform/tenants/detail?id=2" });

    expect(await screen.findByRole("heading", { name: "Toko Maju" })).toBeInTheDocument();
    expect(screen.getByText("Fashion · Bandung · PIC Bu Sari")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "0812-3456-7890" })).toHaveAttribute("href", "https://wa.me/6281234567890");
    expect(screen.getByText("Toko Maju Official")).toBeInTheDocument();
    const moduleRow = document.querySelector('[data-detail-module="attendance"]') as HTMLElement;
    expect(within(moduleRow).getByText("Tertutup")).toBeInTheDocument();
    expect(within(moduleRow).getByText("Selalu mati")).toBeInTheDocument();

    await u.click(screen.getByRole("tab", { name: "Langganan & tagihan" }));
    expect(await screen.findByText("Invoice sekali bayar")).toBeInTheDocument();
    expect(screen.getAllByText("Sekali bayar").length).toBeGreaterThan(0);
    expect(screen.getByLabelText(/Tetap hentikan sebelum kontrak selesai/)).not.toBeChecked();

    await u.click(screen.getByRole("tab", { name: "Riwayat" }));
    const rows = document.querySelectorAll("[data-history-row]");
    expect(rows).toHaveLength(2);
    expect(rows[0]).toHaveTextContent("Profil/kontrak diubah");
    expect(rows[1]).toHaveTextContent("Invoice INV-10 lunas");
  });

  it("profil: mengirim kontak dan kontrak ke Laravel, kosong jadi null", async () => {
    const { calls } = mockApi(
      {
        "/admin/platform/tenants/2": detail,
        "PUT /admin/platform/tenants/2/profile": { redirect: "/admin/platform/tenants/2", flash: { success: "Profil Toko Maju disimpan." } },
      },
      platformSession,
    );
    const u = userEvent.setup();
    renderPage(<PlatformTenantDetailPage />, { url: "/platform/tenants/detail?id=2" });
    await screen.findByRole("heading", { name: "Toko Maju" });
    await u.click(screen.getByRole("tab", { name: "Profil & kontrak" }));
    const pic = await screen.findByLabelText("Nama PIC");
    await u.clear(pic);
    await u.type(pic, "Pak Budi");
    await u.click(screen.getByRole("button", { name: /Simpan profil/ }));

    const put = await vi.waitFor(() => {
      const call = calls.find((c) => c.method === "PUT");
      if (!call) throw new Error("belum terkirim");
      return call;
    });
    expect(put.path).toBe("/admin/platform/tenants/2/profile");
    expect(put.body).toMatchObject({ contact_name: "Pak Budi", contract_started_on: "2027-03-01", contract_months: null, address: null });
  });
});
