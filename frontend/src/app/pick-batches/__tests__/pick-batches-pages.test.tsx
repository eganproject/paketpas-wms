import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import PickBatchesPage from "../page";
import CreatePickBatchPage from "../create/page";
import PickBatchDetailPage from "../detail/page";
import PickBatchPickPage from "../detail/pick/page";
import PickBatchSortPage from "../detail/sort/page";
import { json, makeSession, mockApi, renderPage } from "@/test/render";

const meta = (total: number) => ({ current_page: 1, last_page: 1, per_page: 25, total, from: total ? 1 : null, to: total || null });
const warehouses = [{ id: 1, code: "UTAMA", name: "Gudang Utama", is_default: true }];

const batch = (status: "picking" | "sorting" | "done", extra: Record<string, unknown> = {}) => ({
  id: 5,
  code: "PG-202612-0001",
  status,
  status_label: { picking: "Sedang diambil", sorting: "Sedang disortir", done: "Selesai" }[status],
  warehouse_id: 1,
  note: null,
  created_at: "2026-12-18T09:00:00+07:00",
  picked_at: null,
  completed_at: null,
  cancelled_at: null,
  warehouse: { id: 1, name: "Gudang Utama" },
  user: { id: 1, name: "Admin" },
  picker: null,
  sorter: null,
  ...extra,
});

const state = (status: "picking" | "sorting" | "done", picked = 0) => ({
  batch: batch(status),
  items: [
    { id: 11, product_id: 7, sku: "TOPI-01", name: "Topi", unit: "pcs", barcode: null, image_url: null, location_id: 2, location_code: "B-02", sequence: 1, quantity: 1, picked_quantity: picked, short_quantity: 0, remaining: 1 - picked },
    { id: 12, product_id: 8, sku: "KAOS-01", name: "Kaos", unit: "pcs", barcode: "899", image_url: null, location_id: 1, location_code: "A-01", sequence: 2, quantity: 2, picked_quantity: 0, short_quantity: 0, remaining: 2 },
  ],
  orders: [
    {
      id: 21, slot: 1, sorted: false, sorted_at: null, shipment_order_id: 31, tracking_number: "SPX001", order_number: "A1", marketplace: "Shopee", store_name: null,
      courier: "SPX", buyer_name: null, ship_by: null, is_priority: false, cancelled: false, shipped: false, outbound_id: null, units: 3, sorted_units: 0,
      lines: [{ product_id: 7, sku: "TOPI-01", name: "Topi", unit: "pcs", quantity: 1, sorted_quantity: 0 }],
    },
  ],
  progress: { lines: 2, lines_done: picked, quantity: 3, picked, short: 0, orders: 1, orders_sorted: 0, orders_cancelled: 0, sort_quantity: 3, sorted: 0 },
  leftovers: [],
  settings: { require_location_scan: false, locations_enabled: true, allow_quantity: false },
});

describe("halaman Picking Gelombang", () => {
  it("daftar menampilkan gelombang dan tombol lanjut ambil", async () => {
    mockApi({
      "/admin/pick-batches": {
        view: "admin.pick-batches.index",
        flash: [],
        data: {
          batches: { data: [{ ...batch("picking"), orders_count: 12, orders_sorted_count: 0, items_sum_quantity: 30, items_sum_picked_quantity: 6 }], meta: meta(1) },
          statuses: {},
          counts: { picking: 1, sorting: 0 },
          warehouses,
          ready_orders: 40,
        },
      },
    });
    renderPage(<PickBatchesPage />, { url: "/pick-batches" });
    expect((await screen.findAllByText("PG-202612-0001")).length).toBeGreaterThan(0);
    expect(screen.getByText("40")).toBeInTheDocument();
    expect(screen.getAllByRole("link", { name: /Ambil/ })[0]).toHaveAttribute("href", "/pick-batches/detail/pick?id=5");
    expect(screen.getByRole("link", { name: /Buat Gelombang/ })).toBeInTheDocument();
  });

  it("tanpa izin buat, tombol Buat Gelombang tidak tampil", async () => {
    mockApi(
      {
        "/admin/pick-batches": {
          view: "admin.pick-batches.index",
          flash: [],
          data: { batches: { data: [], meta: meta(0) }, statuses: {}, counts: { picking: 0, sorting: 0 }, warehouses, ready_orders: 0 },
        },
      },
      makeSession({}, ["pick-batches.view"]),
    );
    renderPage(<PickBatchesPage />, { url: "/pick-batches" });
    expect(await screen.findByText("Belum ada gelombang")).toBeInTheDocument();
    expect(screen.queryByRole("link", { name: /Buat Gelombang/ })).not.toBeInTheDocument();
  });

  it("buat gelombang: pilih teratas lalu kirim resi terpilih", async () => {
    const { calls } = mockApi({
      "/admin/pick-batches/create": {
        view: "admin.pick-batches.create",
        flash: [],
        data: {
          warehouses,
          warehouse_id: 1,
          max_orders: 30,
          total: 2,
          ready_total: 2,
          limit: 300,
          deadlines: { "": "Semua", today: "Hari ini" },
          marketplaces: ["Shopee"],
          couriers: ["SPX"],
          orders: [
            { id: 31, tracking_number: "SPX001", order_number: "A1", marketplace: "Shopee", store_name: null, courier: "SPX", ship_by: null, is_priority: true, units: 3, skus: 2, summary: "KAOS-01 ×2, TOPI-01 ×1" },
            { id: 32, tracking_number: "SPX002", order_number: "A2", marketplace: "Shopee", store_name: null, courier: "SPX", ship_by: null, is_priority: false, units: 1, skus: 1, summary: "KAOS-01 ×1" },
          ],
        },
      },
      "POST /admin/pick-batches": () => json(200, { redirect: "/admin/pick-batches/5/pick", flash: { success: "Dibuat." } }),
    });
    const user = userEvent.setup();
    renderPage(<CreatePickBatchPage />, { url: "/pick-batches/create" });
    expect((await screen.findAllByText("SPX001")).length).toBeGreaterThan(0);
    await user.click(screen.getByRole("button", { name: /Pilih 2 teratas/ }));
    await user.click(screen.getByRole("button", { name: /Buat & mulai ambil/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "POST" && c.path === "/admin/pick-batches")).toBe(true));
    const body = calls.find((c) => c.method === "POST" && c.path === "/admin/pick-batches")?.body as { warehouse_id: number; orders: number[] };
    expect(body.warehouse_id).toBe(1);
    expect(body.orders).toEqual([31, 32]);
  });

  it("stasiun ambil menampilkan rak berikutnya dan mengirim scan", async () => {
    const { calls } = mockApi({
      "/admin/pick-batches/5/pick": { view: "admin.pick-batches.pick", flash: [], data: state("picking") },
      "POST /admin/pick-batches/5/pick/scan": () => json(200, { type: "item", message: "TOPI-01 · 1/1 pcs · B-02", completed: true, batch_picked: false, state: state("picking", 1) }),
    });
    const user = userEvent.setup();
    renderPage(<PickBatchPickPage />, { url: "/pick-batches/detail/pick?id=5" });
    const next = await screen.findByRole("region", { name: "Ambil berikutnya" });
    expect(next).toHaveTextContent("B-02");
    expect(next).toHaveTextContent("TOPI-01");
    await user.type(screen.getByRole("textbox", { name: "Scan lokasi atau barang" }), "TOPI-01{enter}");
    await waitFor(() => expect(calls.some((c) => c.method === "POST" && c.path === "/admin/pick-batches/5/pick/scan")).toBe(true));
    expect((calls.find((c) => c.method === "POST")?.body as { code: string }).code).toBe("TOPI-01");
    expect((await screen.findAllByText("TOPI-01 · 1/1 pcs · B-02")).length).toBeGreaterThan(0);
    // Setelah topi selesai, kartu berikutnya pindah ke kaos di A-01.
    await waitFor(() => expect(screen.getByRole("region", { name: "Ambil berikutnya" })).toHaveTextContent("A-01"));
  });

  it("stasiun sortir menampilkan nomor slot hasil scan", async () => {
    mockApi({
      "/admin/pick-batches/5/sort": { view: "admin.pick-batches.sort", flash: [], data: state("sorting") },
      "POST /admin/pick-batches/5/sort/scan": () =>
        json(200, { slot: 1, tracking_number: "SPX001", message: "Slot 1 · TOPI-01 · 1/1", order_complete: false, batch_done: false, state: state("sorting") }),
    });
    const user = userEvent.setup();
    renderPage(<PickBatchSortPage />, { url: "/pick-batches/detail/sort?id=5" });
    await user.type(await screen.findByRole("textbox", { name: "Scan barang untuk disortir" }), "TOPI-01{enter}");
    expect(await screen.findByText("Masukkan ke slot")).toBeInTheDocument();
    expect(screen.getAllByText("Slot 1 · TOPI-01 · 1/1").length).toBeGreaterThan(0);
  });

  it("detail menampilkan slot dan tombol batal", async () => {
    mockApi({ "/admin/pick-batches/5": { view: "admin.pick-batches.show", flash: [], data: state("picking") } });
    renderPage(<PickBatchDetailPage />, { url: "/pick-batches/detail?id=5" });
    expect((await screen.findAllByText("PG-202612-0001")).length).toBeGreaterThan(0);
    expect(screen.getByRole("region", { name: "Slot pesanan" })).toHaveTextContent("SPX001");
    expect(screen.getByRole("button", { name: /Batalkan/ })).toBeInTheDocument();
  });
});
