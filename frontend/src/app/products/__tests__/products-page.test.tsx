import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import ProductsPage from "../page";
import { currentLocation } from "@/test/navigation";
import { makeSession, mockApi, renderPage } from "@/test/render";

const product = (id: number, extra: Record<string, unknown> = {}) => ({
  id,
  sku: `SKU-${id}`,
  barcode: null,
  name: `Barang ${id}`,
  category: "Kaos",
  unit: "pcs",
  location: "A-1",
  stock: 5,
  min_stock: 10,
  is_active: true,
  type: "single",
  product_group_id: null,
  is_bundle: false,
  is_variant: false,
  variant_label: "",
  image_url: null,
  available_stock: 5,
  stock_status: "menipis",
  group: null,
  ...extra,
});

const index = {
  view: "admin.products.index",
  flash: [],
  data: {
    products: { data: [product(1), product(2, { stock: 0, available_stock: 0, stock_status: "habis" })], meta: { current_page: 1, last_page: 1, per_page: 25, total: 2, from: 1, to: 2 } },
    categories: ["Kaos"],
    summary: { total: 2, units: 5, low: 1, out: 1, bundles: 0 },
    trends: { "1": [8, 7, 6, 5], "2": [3, 2, 1, 0] },
  },
};

const show = {
  view: "admin.products.show",
  flash: [],
  data: {
    product: { ...product(1), bundle_components: [], part_of_bundles: [], group: null },
    movements: { data: [], meta: { current_page: 1, last_page: 1, per_page: 25, total: 0, from: null, to: null } },
    committed: [],
  },
};

describe("halaman Barang", () => {
  it("menampilkan ringkasan, tabel, dan status stok", async () => {
    mockApi({ "/admin/products": index });
    renderPage(<ProductsPage />, { url: "/products" });

    expect((await screen.findAllByText("Barang 1")).length).toBeGreaterThan(0);
    expect(screen.getByText("Jenis barang")).toBeInTheDocument();
    expect(screen.getAllByText("Menipis").length).toBeGreaterThan(0);
    expect(screen.getAllByText("Habis").length).toBeGreaterThan(0);
    expect(screen.getByRole("link", { name: /Tambah barang/ })).toBeInTheDocument();
  });

  it("filter dikirim ke Laravel lewat alamat", async () => {
    const { calls } = mockApi({ "/admin/products": index });
    renderPage(<ProductsPage />, { url: "/products?stock=low&search=kaos" });
    await screen.findAllByText("Barang 1");
    const get = calls.find((c) => c.path === "/admin/products");
    expect(get?.search.get("stock")).toBe("low");
    expect(get?.search.get("search")).toBe("kaos");
  });

  it("klik baris membuka panel kanan dengan detail barang", async () => {
    mockApi({ "/admin/products": index, "/admin/products/1": show });
    const user = userEvent.setup();
    renderPage(<ProductsPage />, { url: "/products" });
    const rows = await screen.findAllByText("Barang 1");
    await user.click(rows[0]);
    expect(currentLocation()).toContain("buka=1");
    const dialog = await screen.findByRole("dialog");
    expect(await within(dialog).findByText("Stok saat ini")).toBeInTheDocument();
  });

  it("tanpa izin ubah, kotak pilih massal tidak muncul", async () => {
    mockApi({ "/admin/products": index }, makeSession({}, ["products.view"]));
    renderPage(<ProductsPage />, { url: "/products" });
    await screen.findAllByText("Barang 1");
    await waitFor(() => expect(screen.queryByLabelText("Pilih semua baris")).not.toBeInTheDocument());
    expect(screen.queryByRole("link", { name: /Tambah barang/ })).not.toBeInTheDocument();
  });

  it("ubah batas menipis massal mengirim PATCH", async () => {
    const { calls } = mockApi({
      "/admin/products": index,
      "PATCH /admin/products/bulk/min-stock": { redirect: "/admin/products", flash: { success: "Batas diperbarui." } },
    });
    const user = userEvent.setup();
    renderPage(<ProductsPage />, { url: "/products" });
    await screen.findAllByText("Barang 1");
    await user.click((await screen.findAllByLabelText("Pilih baris"))[0]);
    await user.type(screen.getByRole("spinbutton"), "7");
    await user.click(screen.getByRole("button", { name: /Terapkan ke 1 barang/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "PATCH")).toBe(true));
    const patch = calls.find((c) => c.method === "PATCH");
    expect(patch?.body).toMatchObject({ min_stock: "7", scope: "selected", ids: [1] });
  });
});
