import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import SuppliersPage from "../page";
import SupplierCreatePage from "../create/page";
import { currentLocation } from "@/test/navigation";
import { json, makeSession, mockApi, renderPage } from "@/test/render";

const meta = (total: number) => ({ current_page: 1, last_page: 1, per_page: 25, total, from: total ? 1 : null, to: total || null });

const supplier = (id: number, extra: Record<string, unknown> = {}) => ({
  id,
  code: `SUP-000${id}`,
  name: `Pemasok ${id}`,
  contact_name: "Budi",
  phone: "0812",
  email: "sales@pemasok.test",
  address: "Surabaya",
  note: null,
  is_active: true,
  inbounds_count: 2,
  ...extra,
});

const index = { view: "admin.suppliers.index", flash: [], data: { suppliers: { data: [supplier(1), supplier(2, { is_active: false })], meta: meta(2) } } };

const show = {
  view: "admin.suppliers.show",
  flash: [],
  data: { supplier: supplier(1), inbounds: { data: [], meta: meta(0) }, returnSummary: null },
};

describe("halaman Pemasok", () => {
  it("menampilkan daftar dengan status aktif dan nonaktif", async () => {
    mockApi({ "/admin/suppliers": index });
    renderPage(<SuppliersPage />, { url: "/suppliers" });
    expect((await screen.findAllByText("Pemasok 1")).length).toBeGreaterThan(0);
    expect(screen.getAllByText("Nonaktif").length).toBeGreaterThan(0);
    expect(screen.getByRole("link", { name: /Tambah Pemasok/ })).toHaveAttribute("href", "/suppliers/create");
  });

  it("klik baris membuka detail pemasok", async () => {
    mockApi({ "/admin/suppliers": index, "/admin/suppliers/1": show });
    const user = userEvent.setup();
    renderPage(<SuppliersPage />, { url: "/suppliers" });
    await user.click((await screen.findAllByText("Pemasok 1"))[0]);
    expect(currentLocation()).toContain("buka=1");
    const dialog = await screen.findByRole("dialog");
    expect(await within(dialog).findByText("Informasi Kontak")).toBeInTheDocument();
  });

  it("tanpa izin membuat, tombol tambah tidak tampil", async () => {
    mockApi({ "/admin/suppliers": index }, makeSession({}, ["suppliers.view"]));
    renderPage(<SuppliersPage />, { url: "/suppliers" });
    await screen.findAllByText("Pemasok 1");
    await waitFor(() => expect(screen.queryByRole("link", { name: /Tambah Pemasok/ })).not.toBeInTheDocument());
  });

  it("simpan pemasok baru mengirim POST dan menampilkan galat validasi", async () => {
    const { calls } = mockApi({
      "/admin/suppliers/create": { view: "admin.suppliers.create", flash: [], data: { code: "SUP-0003" } },
      "POST /admin/suppliers": () => json(422, { message: "Data tidak valid.", errors: { name: ["Nama pemasok wajib diisi."] }, flash: {} }),
    });
    const user = userEvent.setup();
    renderPage(<SupplierCreatePage />, { url: "/suppliers/create" });
    await screen.findByDisplayValue("SUP-0003");
    await user.click(screen.getByRole("button", { name: /Simpan Pemasok/ }));
    expect(await screen.findByText("Nama pemasok wajib diisi.")).toBeInTheDocument();
    expect(calls.some((c) => c.method === "POST" && c.path === "/admin/suppliers")).toBe(true);
  });
});
