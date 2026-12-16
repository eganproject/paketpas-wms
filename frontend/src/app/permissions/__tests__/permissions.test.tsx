import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import PermissionsPage from "../page";
import { makeSession, mockApi, renderPage } from "@/test/render";

const permissionGroups = {
  Pengguna: [
    { id: 1, name: "Melihat pengguna", slug: "users.view", group: "Pengguna" },
    { id: 2, name: "Menghapus pengguna", slug: "users.delete", group: "Pengguna" },
  ],
};

const roles = [
  { id: 1, name: "Super Admin", is_super_admin: true, users_count: 1, permissions: [], job_positions: [] },
  { id: 2, name: "Staff Gudang", is_super_admin: false, users_count: 3, permissions: [{ id: 1 }], job_positions: [{ id: 5, name: "Staf Gudang" }] },
];

function page(roleId: number, grantable: number[] | null = null) {
  return { view: "admin.permissions.index", flash: [], data: { roles, role: roles.find((r) => r.id === roleId), permissionGroups, assigned: roleId === 2 ? [1] : [], grantable } };
}

describe("Hak Akses", () => {
  it("mencentang akses lalu menyimpan seluruh daftar untuk peran terpilih", async () => {
    const { calls } = mockApi({ "/admin/permissions": page(2), "PUT /admin/permissions": { redirect: "/admin/permissions?role=2", flash: { success: "Hak akses Staff Gudang berhasil disimpan." } } });
    const u = userEvent.setup();
    renderPage(<PermissionsPage />, { url: "/permissions?role=2" });
    expect(await screen.findByText(/dipakai jabatan Staf Gudang/)).toBeInTheDocument();
    await u.click(screen.getByRole("button", { name: /Pengguna/ }));
    await u.click(screen.getByRole("checkbox", { name: /Menghapus pengguna/ }));
    expect(screen.getByText("1 perubahan belum disimpan")).toBeInTheDocument();
    await u.click(screen.getByRole("button", { name: "Simpan hak akses Staff Gudang" }));
    await waitFor(() => expect(calls.some((c) => c.method === "PUT")).toBe(true));
    expect(calls.find((c) => c.method === "PUT")?.body).toEqual({ role_id: 2, permissions: [1, 2] });
  });

  it("akses yang tidak dimiliki sendiri tidak bisa dicentang; tanpa izin ubah tidak ada tombol simpan", async () => {
    mockApi({ "/admin/permissions": page(2, [1]) }, makeSession({}, ["permissions.view"]));
    const u = userEvent.setup();
    renderPage(<PermissionsPage />, { url: "/permissions?role=2" });
    await screen.findByText(/dipakai jabatan/);
    await u.click(screen.getByRole("button", { name: /Pengguna/ }));
    expect(screen.getByRole("checkbox", { name: /Menghapus pengguna/ })).toBeDisabled();
    expect(screen.queryByRole("button", { name: /Simpan hak akses/ })).not.toBeInTheDocument();
  });

  it("peran super admin tidak perlu diatur", async () => {
    mockApi({ "/admin/permissions": page(1) });
    renderPage(<PermissionsPage />, { url: "/permissions?role=1" });
    expect(await screen.findByText(/selalu boleh membuka semua menu/)).toBeInTheDocument();
  });
});
