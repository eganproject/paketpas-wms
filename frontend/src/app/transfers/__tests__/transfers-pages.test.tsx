import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import TransfersPage from "../page";
import TransferCreatePage from "../create/page";
import TransferDetailPage from "../detail/page";
import WarehousesPage from "../../warehouses/page";
import { currentLocation } from "@/test/navigation";
import { json, makeSession, mockApi, renderPage } from "@/test/render";

const meta = (total: number) => ({ current_page: 1, last_page: 1, per_page: 25, total, from: total ? 1 : null, to: total || null });

const warehouses = [
  { id: 1, code: "UTAMA", name: "Gudang Utama", is_default: true },
  { id: 2, code: "SBY", name: "Gudang Surabaya", is_default: false },
];

const product = { id: 7, sku: "KAOS-01", name: "Kaos Polos", unit: "pcs", stock: 10, image_url: null };

const transfer = (id: number, extra: Record<string, unknown> = {}) => ({
  id,
  code: `TRF-2612-000${id}`,
  date: "2026-12-16",
  status: "draft",
  status_label: "Draf",
  is_editable: true,
  note: null,
  from_warehouse_id: 1,
  to_warehouse_id: 2,
  from_warehouse: { id: 1, name: "Gudang Utama" },
  to_warehouse: { id: 2, name: "Gudang Surabaya" },
  items_count: 1,
  items_sum_quantity: "4",
  ...extra,
});

const index = {
  view: "admin.transfers.index",
  flash: [],
  data: {
    transfers: { data: [transfer(1), transfer(2, { status: "posted", status_label: "Diproses", is_editable: false })], meta: meta(2) },
    warehouses,
  },
};

const show = {
  view: "admin.transfers.show",
  flash: [],
  data: {
    transfer: { ...transfer(1), user: { id: 1, name: "Admin" }, items: [{ id: 3, product_id: 7, quantity: 4, product }] },
    balances: { 7: { from: 10, to: 0 } },
  },
};

const form = (stocks: Record<string, Record<string, number>> = { 7: { 1: 10, 2: 0 } }) => ({
  view: "admin.transfers.create",
  flash: [],
  data: { transfer: null, code: "TRF-2612-0003", warehouses, products: [product], warehouse_stocks: stocks },
});

describe("halaman Pindah Stok", () => {
  it("menampilkan daftar dengan rute gudang dan status", async () => {
    mockApi({ "/admin/transfers": index });
    renderPage(<TransfersPage />, { url: "/transfers" });
    expect((await screen.findAllByText("TRF-2612-0001")).length).toBeGreaterThan(0);
    expect(screen.getAllByText("Gudang Surabaya").length).toBeGreaterThan(0);
    expect(screen.getAllByText("Diproses").length).toBeGreaterThan(0);
    expect(screen.getByRole("link", { name: /Buat Pindah Stok/ })).toHaveAttribute("href", "/transfers/create");
  });

  it("filter gudang dan status dikirim ke Laravel", async () => {
    const { calls } = mockApi({ "/admin/transfers": index });
    renderPage(<TransfersPage />, { url: "/transfers?status=draft&warehouse=2" });
    await screen.findAllByText("TRF-2612-0001");
    const get = calls.find((c) => c.path === "/admin/transfers");
    expect(get?.search.get("status")).toBe("draft");
    expect(get?.search.get("warehouse")).toBe("2");
  });

  it("klik baris membuka detail di panel kanan", async () => {
    mockApi({ "/admin/transfers": index, "/admin/transfers/1": show });
    const user = userEvent.setup();
    renderPage(<TransfersPage />, { url: "/transfers" });
    await user.click((await screen.findAllByText("TRF-2612-0001"))[0]);
    expect(currentLocation()).toContain("buka=1");
    const dialog = await screen.findByRole("dialog");
    expect(await within(dialog).findByText("Kaos Polos")).toBeInTheDocument();
  });

  it("detail draf menampilkan saldo dan tombol proses", async () => {
    mockApi({ "/admin/transfers/1": show });
    renderPage(<TransferDetailPage />, { url: "/transfers/detail?id=1" });
    expect(await screen.findByText("Kaos Polos")).toBeInTheDocument();
    expect(screen.getByText(/Saldo asal 10/)).toBeInTheDocument();
    expect(await screen.findByRole("button", { name: /Proses/ })).toBeInTheDocument();
    expect(screen.getByRole("link", { name: /Ubah/ })).toHaveAttribute("href", "/transfers/detail/edit?id=1");
  });

  it("tanpa izin memproses, tombol Proses tidak tampil", async () => {
    mockApi({ "/admin/transfers/1": show }, makeSession({}, ["transfers.view", "transfers.create"]));
    renderPage(<TransferDetailPage />, { url: "/transfers/detail?id=1" });
    await screen.findByText("Kaos Polos");
    await waitFor(() => expect(screen.queryByRole("button", { name: /^Proses$/ })).not.toBeInTheDocument());
  });

  it("form memilih gudang tujuan lain dan mengirim draf", async () => {
    const { calls } = mockApi({
      "/admin/transfers/create": form(),
      "POST /admin/transfers": () => json(422, { message: "Data tidak valid.", errors: { "items.0.quantity": ["Stok kurang."] }, flash: {} }),
    });
    const user = userEvent.setup();
    renderPage(<TransferCreatePage />, { url: "/transfers/create" });
    await screen.findByDisplayValue("TRF-2612-0003");
    await user.click(screen.getByRole("button", { name: /Simpan sebagai Draf/ }));
    expect(await screen.findByText("Stok kurang.")).toBeInTheDocument();
    const post = calls.find((c) => c.method === "POST" && c.path === "/admin/transfers");
    expect(post).toBeTruthy();
    const body = post?.body;
    const value = (key: string) => (body instanceof FormData ? body.get(key) : (body as Record<string, unknown>)[key]);
    expect(String(value("from_warehouse_id"))).toBe("1");
    expect(String(value("to_warehouse_id"))).toBe("2");
  });

  it("satu gudang saja: arahkan untuk menambah gudang", async () => {
    mockApi({ "/admin/transfers/create": { ...form(), data: { ...form().data, warehouses: [warehouses[0]] } } });
    renderPage(<TransferCreatePage />, { url: "/transfers/create" });
    expect(await screen.findByText("Butuh minimal dua gudang aktif")).toBeInTheDocument();
  });
});

describe("halaman Gudang", () => {
  it("menampilkan daftar gudang", async () => {
    mockApi({
      "/admin/warehouses": {
        view: "admin.warehouses.index",
        flash: [],
        data: {
          warehouses: [
            { id: 1, code: "UTAMA", name: "Gudang Utama", address: null, is_default: true, is_active: true, units: 10, damaged_units: 0, sku_count: 1 },
            { id: 2, code: "SBY", name: "Gudang Surabaya", address: "Surabaya", is_default: false, is_active: true, units: 0, damaged_units: 0, sku_count: 0 },
          ],
        },
      },
    });
    renderPage(<WarehousesPage />, { url: "/warehouses" });
    expect((await screen.findAllByText("Gudang Surabaya")).length).toBeGreaterThan(0);
  });
});
