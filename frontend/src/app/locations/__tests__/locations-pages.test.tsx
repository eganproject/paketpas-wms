import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { vi } from "vitest";
import LocationsPage from "../page";
import LocationDetailPage from "../detail/page";
import LocationMovesPage from "../../location-moves/page";
import LocationMoveDetailPage from "../../location-moves/detail/page";
import { json, makeSession, mockApi, renderPage } from "@/test/render";

const meta = (total: number) => ({ current_page: 1, last_page: 1, per_page: 50, total, from: total ? 1 : null, to: total || null });

const warehouses = [{ id: 1, code: "UTAMA", name: "Gudang Utama", is_default: true }];
const product = { id: 7, sku: "KAOS-01", name: "Kaos Polos", unit: "pcs", image_url: null };

const location = (id: number, code: string, extra: Record<string, unknown> = {}) => ({
  id,
  warehouse_id: 1,
  code,
  zone: "A",
  name: null,
  type: "storage",
  type_label: "Penyimpanan",
  pick_sequence: 0,
  is_active: true,
  units: 0,
  damaged_units: 0,
  sku_count: 0,
  warehouse: { id: 1, name: "Gudang Utama" },
  ...extra,
});

const index = {
  view: "admin.locations.index",
  flash: [],
  data: {
    locations: { data: [location(1, "A-01-01", { units: 12, sku_count: 1 }), location(2, "A-01-02")], meta: meta(2) },
    warehouses,
    zones: ["A"],
    types: { storage: "Penyimpanan", picking: "Ambil" },
    stats: { locations: 2, active: 2, filled: 1, unplaced_units: 5, unplaced_skus: 1 },
    layouts: [{ key: "a4", label: "A4" }],
  },
};

const show = {
  view: "admin.locations.show",
  flash: [],
  data: {
    location: location(1, "A-01-01", { units: 12, sku_count: 1 }),
    contents: { data: [{ id: 1, product_id: 7, stock: 12, damaged_stock: 0, product }], meta: meta(1) },
    movements: [{ id: 1, product_id: 7, bucket: "good", quantity: 12, balance_after: 12, description: "Putaway", created_at: "2026-12-17 09:00:00", product, user: { id: 1, name: "Admin" } }],
    totals: { units: 12, damaged: 0, skus: 1 },
    types: { storage: "Penyimpanan" },
    warehouses,
  },
};

const queue = {
  view: "admin.location-moves.index",
  flash: [],
  data: {
    tab: "antrean",
    warehouses,
    locations: [location(1, "A-01-01"), location(2, "A-01-02")],
    queue_count: 1,
    queue: {
      data: [{ key: "1-7", warehouse_id: 1, product_id: 7, sku: "KAOS-01", name: "Kaos Polos", unit: "pcs", unplaced: 5, unplaced_damaged: 0, suggested_location_id: 1, suggested_location_code: "A-01-01" }],
      meta: meta(1),
    },
    moves: null,
  },
};

describe("halaman Lokasi Rak", () => {
  it("menampilkan daftar lokasi, ringkasan, dan tombol tambah", async () => {
    mockApi({ "/admin/locations": index });
    renderPage(<LocationsPage />, { url: "/locations" });
    expect((await screen.findAllByText("A-01-01")).length).toBeGreaterThan(0);
    expect(screen.getAllByText("A-01-02").length).toBeGreaterThan(0);
    expect(screen.getByRole("button", { name: /Tambah Lokasi/ })).toBeInTheDocument();
  });

  it("filter gudang dan isi dikirim ke Laravel", async () => {
    const { calls } = mockApi({ "/admin/locations": index });
    renderPage(<LocationsPage />, { url: "/locations?warehouse=1&fill=empty" });
    await screen.findAllByText("A-01-01");
    const get = calls.find((c) => c.path === "/admin/locations");
    expect(get?.search.get("warehouse")).toBe("1");
    expect(get?.search.get("fill")).toBe("empty");
  });

  it("cetak label memilih barcode garis dan ukuran lalu membuka PDF", async () => {
    mockApi({ "/admin/locations": index });
    const opened = vi.spyOn(window, "open").mockImplementation(() => null);
    const user = userEvent.setup();
    renderPage(<LocationsPage />, { url: "/locations" });
    await user.click(await screen.findByRole("button", { name: /Cetak Label/ }));
    await user.click(await screen.findByRole("radio", { name: /Barcode garis/ }));
    await user.click(screen.getByRole("button", { name: /Buka PDF/ }));
    const url = String(opened.mock.calls[0][0]);
    expect(url).toContain("/admin/locations/labels/pdf");
    expect(url).toContain("code=barcode");
    expect(new URL(url, "http://x").searchParams.get("layout")).toBe("a4");
    expect(window.localStorage.getItem("location-label-code")).toBe("barcode");
    opened.mockRestore();
  });

  it("detail lokasi menampilkan isi rak dan riwayat", async () => {
    mockApi({ "/admin/locations/1": show });
    renderPage(<LocationDetailPage />, { url: "/locations/detail?id=1" });
    expect((await screen.findAllByText("Kaos Polos")).length).toBeGreaterThan(0);
    expect(screen.getAllByText("A-01-01").length).toBeGreaterThan(0);
  });
});

describe("halaman Putaway & Pindah Rak", () => {
  it("antrean putaway menyimpan barang ke rak saran", async () => {
    const { calls } = mockApi({
      "/admin/location-moves": queue,
      "POST /admin/location-moves": () => json(200, { redirect: "/admin/location-moves", flash: { success: "Tersimpan." } }),
    });
    const user = userEvent.setup();
    renderPage(<LocationMovesPage />, { url: "/location-moves" });
    expect((await screen.findAllByText("KAOS-01")).length).toBeGreaterThan(0);
    await user.click(screen.getAllByRole("button", { name: /Simpan/ })[0]);
    await waitFor(() => expect(calls.some((c) => c.method === "POST" && c.path === "/admin/location-moves")).toBe(true));
    const post = calls.find((c) => c.method === "POST" && c.path === "/admin/location-moves");
    const body = post?.body as { warehouse_id: number; items: Array<{ product_id: number; to_location_id: string; quantity: number }> };
    expect(body.warehouse_id).toBe(1);
    expect(body.items[0]).toMatchObject({ product_id: 7, to_location_id: "1", quantity: 5 });
  });

  it("tanpa izin pindah, antrean hanya bisa dilihat", async () => {
    mockApi({ "/admin/location-moves": queue }, makeSession({}, ["location-moves.view"]));
    renderPage(<LocationMovesPage />, { url: "/location-moves" });
    expect((await screen.findAllByText("KAOS-01")).length).toBeGreaterThan(0);
    expect(screen.queryByRole("button", { name: /^Simpan$/ })).not.toBeInTheDocument();
  });

  it("detail dokumen menampilkan rak asal dan tujuan", async () => {
    mockApi({
      "/admin/location-moves/3": {
        view: "admin.location-moves.show",
        flash: [],
        data: {
          move: {
            id: 3,
            code: "LOK-2612-0001",
            date: "2026-12-17",
            kind: "move",
            kind_label: "Pindah rak",
            note: null,
            warehouse_id: 1,
            warehouse: { id: 1, name: "Gudang Utama" },
            user: { id: 1, name: "Admin" },
            items: [{ id: 1, product_id: 7, from_location_id: 1, to_location_id: 2, bucket: "good", quantity: 4, product, from_location: { id: 1, code: "A-01-01" }, to_location: { id: 2, code: "A-01-02" } }],
          },
        },
      },
    });
    renderPage(<LocationMoveDetailPage />, { url: "/location-moves/detail?id=3" });
    expect(await screen.findByText("LOK-2612-0001")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "A-01-01" })).toHaveAttribute("href", "/locations/detail?id=1");
    expect(screen.getByRole("link", { name: "A-01-02" })).toHaveAttribute("href", "/locations/detail?id=2");
  });
});
