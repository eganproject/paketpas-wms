import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import PlatformTenantsPage from "../tenants/page";
import PlatformPlansPage from "../plans/page";
import { chooseOption, makeSession, mockApi, renderPage } from "@/test/render";

// Modul per paket: Absensi & Karyawan dibuka lewat paket langganan, dengan setelan manual per klien.
const modules = [{ code: "attendance", label: "Absensi & Karyawan", description: "Kehadiran, izin/cuti, data karyawan.", enabled: true }];
const session = makeSession({
  user: { id: 1, name: "Admin", email: "admin@paketpas.test", initials: "AD", role: "Super Admin", is_super_admin: true, is_platform_admin: true },
  modules,
  module_override_labels: { plan: "Ikut paket", on: "Selalu aktif", off: "Selalu mati" },
});

const plan = { id: 1, code: "bisnis", name: "Bisnis", description: null, price_monthly: 250000, price_yearly: 2500000, trial_days: null, max_stores: null, max_users: 10, max_orders_per_month: null, max_skus: 100, is_active: true, sort_order: 0, subscriptions_count: 2 };

describe("Modul per paket", () => {
  it("kartu paket menyebut modulnya dan form paket baru mengirim modul yang dicentang", async () => {
    const { calls } = mockApi(
      {
        "/admin/platform/plans": {
          view: "admin.platform.plans.index",
          flash: [],
          data: { plans: [{ ...plan, modules: ["attendance"] }, { ...plan, id: 2, code: "dasar", name: "Dasar", modules: [] }] },
        },
        "POST /admin/platform/plans": { redirect: "/admin/platform/plans", flash: { success: "Paket dibuat." } },
      },
      session,
    );
    const u = userEvent.setup();
    renderPage(<PlatformPlansPage />, { url: "/platform/plans" });
    expect(await screen.findByText("Termasuk Absensi & Karyawan")).toBeInTheDocument();
    expect(screen.getByText("Tanpa modul tambahan")).toBeInTheDocument();
    await u.type(screen.getByRole("textbox", { name: /^Nama/ }), "Pro");
    await u.click(screen.getByRole("checkbox", { name: /Absensi & Karyawan/ }));
    await u.click(screen.getByRole("button", { name: /Buat paket/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "POST")).toBe(true));
    expect(calls.find((c) => c.method === "POST")?.body).toMatchObject({ name: "Pro", modules: ["attendance"] });
  });

  it("klien: status modul tampil dan setelan manual ikut tersimpan", async () => {
    const { calls } = mockApi(
      {
        "/admin/platform/tenants": {
          view: "admin.platform.tenants.index",
          flash: [],
          data: {
            tenants: [{ id: 2, name: "Klien Beta", slug: "klien-beta", is_active: true, users_count: 1, stock_api_token_exists: false }],
            moduleState: { 2: { attendance: { source: "off", enabled: false } } },
          },
        },
        "PUT /admin/platform/tenants/2": { redirect: "/admin/platform/tenants", flash: { success: "Klien disimpan." } },
      },
      session,
    );
    const u = userEvent.setup();
    renderPage(<PlatformTenantsPage />, { url: "/platform/tenants?buka=2" });
    const select = await screen.findByRole("combobox", { name: /Modul Absensi & Karyawan/ });
    expect(select).toHaveTextContent("Selalu mati");
    expect(screen.getAllByText("Tertutup").length).toBeGreaterThan(0);
    await chooseOption(u, select, "Selalu aktif");
    await u.click(screen.getByRole("button", { name: /Simpan/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "PUT")).toBe(true));
    expect(calls.find((c) => c.method === "PUT")?.body).toMatchObject({ name: "Klien Beta", modules: { attendance: "on" } });
  });
});
