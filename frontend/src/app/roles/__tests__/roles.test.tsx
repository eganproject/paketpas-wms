import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import RolesPage from "../page";
import CreateRolePage from "../create/page";
import { json, mockApi, renderPage } from "@/test/render";

const index = {
  view: "admin.roles.index",
  flash: [],
  data: {
    roles: {
      data: [
        { id: 1, name: "Super Admin", slug: "super-admin", description: null, is_super_admin: true, users_count: 1, permissions_count: 0 },
        { id: 2, name: "Staff Gudang", slug: "staff-gudang", description: "Operasional harian.", is_super_admin: false, users_count: 3, permissions_count: 12 },
      ],
      meta: { current_page: 1, last_page: 1, per_page: 12, total: 2, from: 1, to: 2 },
    },
  },
};

const permissionGroups = {
  Pengguna: [
    { id: 1, name: "Melihat pengguna", slug: "users.view", group: "Pengguna" },
    { id: 2, name: "Menambah pengguna", slug: "users.create", group: "Pengguna" },
  ],
  Produk: [{ id: 3, name: "Melihat produk", slug: "products.view", group: "Produk" }],
};

describe("Peran", () => {
  it("menampilkan kartu peran; super admin tidak bisa dihapus", async () => {
    mockApi({ "/admin/roles": index });
    renderPage(<RolesPage />, { url: "/roles" });
    expect(await screen.findByText("Staff Gudang")).toBeInTheDocument();
    expect(screen.getByText("Semua akses")).toBeInTheDocument();
    expect(screen.getByText("12 akses")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Hapus Staff Gudang" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Hapus Super Admin" })).not.toBeInTheDocument();
  });

  it("slug terisi dari nama dan hak akses terpilih ikut dikirim", async () => {
    const { calls } = mockApi({
      "/admin/roles/create": { view: "admin.roles.create", flash: [], data: { permissionGroups, assigned: [] } },
      "POST /admin/roles": () => json(422, { message: "Slug sudah dipakai.", errors: { slug: ["Slug sudah dipakai."] }, flash: {} }),
    });
    const u = userEvent.setup();
    renderPage(<CreateRolePage />, { url: "/roles/create" });
    await screen.findByText("Informasi Peran");
    await u.type(screen.getByRole("textbox", { name: /Nama Peran/ }), "Supervisor Gudang");
    expect(screen.getByRole("textbox", { name: /Slug/ })).toHaveValue("supervisor-gudang");
    await u.click(screen.getByRole("checkbox", { name: /Menambah pengguna/ }));
    await u.click(screen.getAllByRole("button", { name: /Simpan Peran/ })[0]);
    await waitFor(() => expect(screen.getByText("Slug sudah dipakai.")).toBeInTheDocument());
    const body = calls.find((c) => c.method === "POST")?.body as Record<string, unknown>;
    expect(body).toMatchObject({ name: "Supervisor Gudang", slug: "supervisor-gudang", permissions: [2] });
  });
});
