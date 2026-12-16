import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import SettingsPage from "../page";
import { UserPermissionOverrides } from "@/components/users/user-permissions";
import { json, mockApi, renderPage } from "@/test/render";
import { currentLocation } from "@/test/navigation";

const setting = (over: Record<string, unknown>) => ({
  help: null, section: null, min: null, max: null, suffix: null, requires: null, options: [], default: null, ...over,
});

const page = {
  view: "admin.settings.index",
  flash: [],
  data: {
    modules: [
      {
        key: "payroll",
        label: "Penggajian",
        description: "BPJS dan pajak.",
        can_update: true,
        settings: [
          setting({ key: "payroll.bpjs", label: "Pakai BPJS Kesehatan", type: "boolean", value: false, default: false }),
          setting({ key: "payroll.rate", label: "Tarif perusahaan", type: "decimal", value: 4, default: 4, min: 0, max: 100, suffix: "%", requires: "payroll.bpjs" }),
          setting({ key: "payroll.days", label: "Batas kirim", type: "integer", value: 2, default: 2, min: 0, max: 30, suffix: "hari" }),
        ],
      },
      {
        key: "attendance",
        label: "Absensi",
        description: "",
        can_update: false,
        settings: [setting({ key: "attendance.require_selfie", label: "Wajib selfie", type: "boolean", value: true, default: true })],
      },
    ],
    changes: [{ id: 1, module: "payroll", key: "payroll.days", label: "Batas kirim", old_value: "2", new_value: "3", user: "Ega", created_at: "2026-12-16T10:00:00+07:00" }],
  },
};

describe("Pengaturan Modul", () => {
  it("setelan anak muncul saat induknya menyala, hanya yang berubah dikirim", async () => {
    const { calls } = mockApi({
      "/admin/settings": page,
      "PUT /admin/settings/payroll": () => json(200, { redirect: "/admin/settings", flash: { success: "Disimpan." } }),
    });
    const u = userEvent.setup();
    renderPage(<SettingsPage />, { url: "/settings" });

    // Modul pertama terbuka; modul lain dibuka dari daftar modul.
    expect(await screen.findByRole("button", { name: /Simpan Penggajian/ })).toBeInTheDocument();
    expect(screen.queryByLabelText(/Tarif perusahaan/)).not.toBeInTheDocument();
    expect(screen.queryByRole("checkbox", { name: /Wajib selfie/ })).not.toBeInTheDocument();

    await u.click(screen.getByRole("checkbox", { name: /Pakai BPJS Kesehatan/ }));
    const rate = screen.getByLabelText(/Tarif perusahaan/);
    await u.clear(rate);
    await u.type(rate, "3,5");
    await u.click(screen.getByRole("button", { name: /Simpan Penggajian/ }));

    await waitFor(() => expect(calls.some((c) => c.method === "PUT")).toBe(true));
    const body = calls.find((c) => c.method === "PUT")?.body as { settings: Record<string, unknown> };
    expect(body.settings).toEqual({ "payroll.bpjs": true, "payroll.rate": 3.5 });
  });

  it("modul lain dan riwayat dibuka dari daftar modul, cari setelan lintas modul", async () => {
    mockApi({ "/admin/settings": page });
    const u = userEvent.setup();
    renderPage(<SettingsPage />, { url: "/settings?modul=attendance" });

    expect(await screen.findByText("Hanya lihat")).toBeInTheDocument();
    expect(screen.getByRole("checkbox", { name: /Wajib selfie/ })).toBeDisabled();
    expect(screen.queryByRole("button", { name: /Simpan Penggajian/ })).not.toBeInTheDocument();

    await u.click(screen.getByRole("button", { name: /Riwayat perubahan/ }));
    expect(await screen.findByText("Riwayat Perubahan")).toBeInTheDocument();
    expect(currentLocation()).toBe("/settings?modul=riwayat");

    await u.type(screen.getByRole("searchbox", { name: /Cari setelan/ }), "batas");
    expect(await screen.findByLabelText(/Batas kirim/)).toBeInTheDocument();
    expect(screen.queryByRole("checkbox", { name: /Wajib selfie/ })).not.toBeInTheDocument();
  });

  it("galat validasi tampil di bawah setelannya", async () => {
    mockApi({
      "/admin/settings": page,
      "PUT /admin/settings/payroll": () => json(422, { message: "Tidak valid", errors: { payroll__days: ["Batas kirim maksimal 30."] }, flash: {} }),
    });
    const u = userEvent.setup();
    renderPage(<SettingsPage />, { url: "/settings" });
    const days = await screen.findByLabelText(/Batas kirim/);
    await u.clear(days);
    await u.type(days, "99");
    await u.click(screen.getByRole("button", { name: /Simpan Penggajian/ }));
    expect(await screen.findByText("Batas kirim maksimal 30.")).toBeInTheDocument();
  });
});

describe("Hak akses khusus pengguna", () => {
  const data = {
    permissionGroups: {
      "Data Sensitif": [
        { id: 10, name: "Melihat HPP", slug: "fields.cost", group: "Data Sensitif" },
        { id: 11, name: "Melihat laba", slug: "fields.profit", group: "Data Sensitif" },
      ],
    },
    rolePermissionIds: [10],
    overrides: [],
    canManagePermissions: true,
    grantablePermissionIds: [10],
  };

  it("mencabut izin peran mengirim allowed=false; izin yang tak dimiliki pengubah terkunci", async () => {
    const { calls } = mockApi({ "PUT /admin/users/7/permissions": () => json(200, { flash: { success: "Disimpan." } }) });
    const u = userEvent.setup();
    renderPage(<UserPermissionOverrides userId={7} data={data} />, { url: "/users/detail/edit?id=7" });

    await u.click(screen.getByText("Data Sensitif"));
    const profit = screen.getByRole("radiogroup", { name: /Melihat laba/ });
    expect(profit.querySelectorAll("button:disabled")).toHaveLength(3);

    const cost = screen.getByRole("radiogroup", { name: /Melihat HPP/ });
    await u.click(cost.querySelector('button[aria-checked="false"]:last-child') as HTMLElement);
    await u.click(screen.getByRole("button", { name: /Simpan Hak Akses/ }));

    await waitFor(() => expect(calls.some((c) => c.method === "PUT")).toBe(true));
    expect(calls.find((c) => c.method === "PUT")?.body).toEqual({ overrides: [{ permission_id: 10, allowed: false }] });
  });
});
