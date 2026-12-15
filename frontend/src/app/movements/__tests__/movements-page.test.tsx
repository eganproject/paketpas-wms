import { screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import MovementsPage from "../page";
import { currentLocation } from "@/test/navigation";
import { makeSession, mockApi, renderPage } from "@/test/render";

const product = { id: 7, sku: "KAOS", name: "Kaos Polos", unit: "pcs" };

const movement = (id: number, extra: Record<string, unknown> = {}) => ({
  id,
  product_id: 7,
  type: "in",
  quantity: 10,
  balance_after: 10,
  description: "Stok awal",
  created_at: "2026-12-15T03:00:00.000000Z",
  bucket: "good",
  is_incoming: true,
  is_damaged: false,
  bucket_label: "Stok bagus",
  source_key: "inbound",
  source_label: "Barang Masuk",
  source_url: "/admin/inbounds/3",
  product,
  user: { id: 1, name: "Admin Gudang" },
  ...extra,
});

const page = {
  view: "admin.movements.index",
  flash: [],
  data: {
    movements: {
      data: [movement(1), movement(2, { type: "out", quantity: 4, balance_after: 6, is_incoming: false, source_key: null, source_label: "Lainnya", source_url: null, description: "Kirim" })],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 2, from: 1, to: 2 },
    },
    summary: { entries: 2, incoming: 10, outgoing: 4, net: 6, products: 1 },
    sources: { inbound: { label: "Barang Masuk" } },
    products: [{ id: 7, sku: "KAOS", name: "Kaos Polos" }],
    range: { from: "2026-12-09", to: "2026-12-15", all: false, label: "09/12/2026 – 15/12/2026" },
    daily: [
      { day: "2026-12-14", incoming: 0, outgoing: 0 },
      { day: "2026-12-15", incoming: 10, outgoing: 4 },
    ],
  },
};

const productShow = {
  view: "admin.products.show",
  flash: [],
  data: {
    product: { ...product, barcode: null, category: null, location: null, stock: 6, min_stock: 0, is_active: true, type: "single", product_group_id: null, is_bundle: false, is_variant: false, variant_label: "", image_url: null, available_stock: 6, stock_status: "aman", bundle_components: [], part_of_bundles: [], group: null },
    movements: { data: [], meta: { current_page: 1, last_page: 1, per_page: 25, total: 0, from: null, to: null } },
    committed: [],
  },
};

describe("halaman Mutasi Stok", () => {
  it("menampilkan ringkasan, grafik harian, dan baris mutasi", async () => {
    mockApi({ "/admin/movements": page });
    renderPage(<MovementsPage />, { url: "/movements" });

    expect((await screen.findAllByText("Kaos Polos")).length).toBeGreaterThan(0);
    expect(screen.getAllByText("+10").length).toBeGreaterThan(0);
    expect(screen.getAllByText("-4").length).toBeGreaterThan(0);
    expect(screen.getAllByText("Barang Masuk").length).toBeGreaterThan(0);
    // Tabel cadangan grafik untuk pembaca layar.
    expect(screen.getAllByRole("table").length).toBeGreaterThan(0);
    expect(screen.getByRole("link", { name: /Unduh Excel/ })).toHaveAttribute("href", expect.stringContaining("/admin/movements/export"));
  });

  it("pilihan periode dan filter dikirim lewat alamat", async () => {
    const { calls } = mockApi({ "/admin/movements": page });
    const user = userEvent.setup();
    renderPage(<MovementsPage />, { url: "/movements?type=out" });
    await screen.findAllByText("Kaos Polos");
    expect(calls.find((c) => c.path === "/admin/movements")?.search.get("type")).toBe("out");

    await user.click(screen.getByRole("radio", { name: "Semua" }));
    expect(currentLocation()).toContain("range=semua");
  });

  it("klik baris membuka panel mutasi dan kartu stok", async () => {
    mockApi({ "/admin/movements": page, "/admin/products/7": productShow });
    const user = userEvent.setup();
    renderPage(<MovementsPage />, { url: "/movements" });
    const cells = await screen.findAllByText("Stok awal");
    await user.click(cells[0]);
    expect(currentLocation()).toContain("buka=1");
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText("Saldo sesudahnya")).toBeInTheDocument();
  });

  it("tanpa izin export tombolnya tidak tampil", async () => {
    mockApi({ "/admin/movements": page }, makeSession({}, ["movements.view"]));
    renderPage(<MovementsPage />, { url: "/movements" });
    await screen.findAllByText("Kaos Polos");
    expect(screen.queryByRole("link", { name: /Unduh Excel/ })).not.toBeInTheDocument();
  });
});
