import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import UsersPage from "../page";
import CreateUserPage from "../create/page";
import { json, makeSession, mockApi, renderPage } from "@/test/render";

const roles = [
  { id: 1, name: "Super Admin", slug: "super-admin", description: "Akses penuh.", is_super_admin: true, permissions: [] },
  { id: 2, name: "Staff Gudang", slug: "staff-gudang", description: null, is_super_admin: false, permissions: [{ id: 9, name: "Buat", slug: "inbounds.create", group: "Masuk" }] },
];

function user(id: number, name: string, email: string, role = roles[1]) {
  return { id, name, email, phone: null, role_id: role.id, is_active: true, last_login_at: null, created_at: "2026-12-01T00:00:00Z", initials: name.slice(0, 2).toUpperCase(), role };
}

const index = {
  view: "admin.users.index",
  flash: [],
  data: {
    users: { data: [user(1, "Admin Gudang", "admin@paketpas.test", roles[0]), user(2, "Budi Santoso", "budi@paketpas.test")], meta: { current_page: 1, last_page: 1, per_page: 25, total: 2, from: 1, to: 2 } },
    roles,
  },
};

describe("Pengguna", () => {
  it("menampilkan daftar dan menyembunyikan hapus untuk akun sendiri", async () => {
    mockApi({ "/admin/users": index });
    renderPage(<UsersPage />, { url: "/users" });
    expect((await screen.findAllByText("Budi Santoso")).length).toBeGreaterThan(0);
    expect(screen.getByRole("button", { name: "Hapus Budi Santoso" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Hapus Admin Gudang" })).not.toBeInTheDocument();
    // Tidak ada sandi atau token yang ditampilkan.
    expect(document.body.textContent).not.toMatch(/remember|password/i);
  });

  it("tanpa izin users.create tombol tambah tidak muncul", async () => {
    mockApi({ "/admin/users": index }, makeSession({}, ["users.view"]));
    renderPage(<UsersPage />, { url: "/users" });
    await screen.findAllByText("Budi Santoso");
    expect(screen.queryByRole("link", { name: /Tambah Pengguna/ })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Hapus/ })).not.toBeInTheDocument();
  });

  it("form tambah: buatkan sandi, kirim POST, dan tampilkan galat per kolom", async () => {
    const { calls } = mockApi({
      "/admin/users/create": { view: "admin.users.create", flash: [], data: { roles, employees: [] } },
      "POST /admin/users": () => json(422, { message: "Email sudah dipakai.", errors: { email: ["Email sudah dipakai."] }, flash: {} }),
    });
    const u = userEvent.setup();
    renderPage(<CreateUserPage />, { url: "/users/create" });
    await screen.findByText("Informasi Pengguna");
    await u.type(screen.getByRole("textbox", { name: /Nama Lengkap/ }), "Rina");
    await u.type(screen.getByRole("textbox", { name: /Email/ }), "rina@paketpas.test");
    await u.click(screen.getByRole("button", { name: /Buatkan kata sandi/ }));
    expect(screen.getByText(/Catat dan berikan ke pemiliknya/)).toBeInTheDocument();
    await u.click(screen.getByRole("radio", { name: /Staff Gudang/ }));
    expect(screen.getAllByText("Input data").length).toBe(2);
    await u.click(screen.getByRole("button", { name: /Simpan Pengguna/ }));

    await waitFor(() => expect(screen.getByText("Email sudah dipakai.")).toBeInTheDocument());
    const post = calls.find((c) => c.method === "POST" && c.path === "/admin/users");
    const body = post?.body as Record<string, unknown>;
    expect(body.role_id).toBe("2");
    expect(String(body.password)).toHaveLength(10);
    expect(body.password).toBe(body.password_confirmation);
    expect(body).not.toHaveProperty("employee_id");
  });
});
