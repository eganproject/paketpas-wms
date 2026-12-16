import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import PoDeadlinesPage from "../po-deadlines/page";
import PoDeadlineDayPage from "../po-deadlines/detail/page";
import ProductionPage from "../po-deadlines/produksi/page";
import { mockApi, renderPage } from "@/test/render";
import { currentLocation } from "@/test/navigation";
import { meta, order } from "./fixtures";

beforeAll(() => {
  Element.prototype.scrollIntoView = vi.fn();
});

const bucket = (total: number) => ({ total, ready: total, waiting: 0, done: 0, priority: 0 });

const deadlines = (extra: Record<string, unknown> = {}) => ({
  view: "admin.orders.po-deadlines",
  flash: [],
  data: {
    now: "2026-12-15T03:00:00+07:00",
    kind: "po",
    stage: "",
    bucket: "",
    date: null,
    poDays: false,
    buckets: { overdue: bucket(2), today: bucket(5), tomorrow: bucket(0), soon: bucket(1), week: bucket(0), later: bucket(0), missing: bucket(3) },
    days: [
      { day: "2026-12-15", total: 5, ready: 5, waiting: 0, done: 0, overdue: 0 },
      { day: "2026-12-17", total: 1, ready: 0, waiting: 1, done: 0, overdue: 0 },
    ],
    leadTimes: [{ po_days: 7, total: 6, buckets: { today: 5, soon: 1 } }, { po_days: null, total: 3, buckets: { missing: 3 } }],
    orders: { data: [order(1, { po_days: 7, is_preorder: true })], meta: meta(1) },
    total: 11,
    stores: ["Toko Satu"],
    couriers: ["JNE"],
    view: "kalender",
    month: "2026-12",
    ...extra,
  },
});

describe("Batas Kirim PO", () => {
  it("menampilkan jumlah per kelompok dan memilih kelompok mengubah URL", async () => {
    mockApi({ "/admin/orders/po-deadlines": deadlines() });
    const user = userEvent.setup();
    renderPage(<PoDeadlinesPage />, { url: "/orders/po-deadlines?tanggal=2026-12-17" });
    const today = await screen.findByRole("button", { name: /Hari ini\s*5/ });
    expect(today).toHaveAttribute("aria-pressed", "false");
    await user.click(today);
    await waitFor(() => expect(currentLocation()).toBe("/orders/po-deadlines?kelompok=today"));
  });

  it("mencentang tanggal di kalender membuka tautan rencana produksi", async () => {
    mockApi({ "/admin/orders/po-deadlines": deadlines() });
    const user = userEvent.setup();
    renderPage(<PoDeadlinesPage />, { url: "/orders/po-deadlines?jenis=semua" });
    await screen.findByRole("list", { name: /Kalender batas kirim/ });
    await user.click(screen.getByRole("checkbox", { name: /Pilih 17 Des.* untuk rencana produksi/ }));
    await user.click(screen.getByRole("checkbox", { name: /Pilih 15 Des.* untuk rencana produksi/ }));
    const link = screen.getByRole("link", { name: /Lihat rencana produksi/ });
    expect(link).toHaveAttribute("href", "/orders/po-deadlines/produksi?jenis=semua&tanggal=2026-12-15%2C2026-12-17");
  });

  it("tampilan daftar menampilkan baris per tanggal", async () => {
    mockApi({ "/admin/orders/po-deadlines": deadlines({ view: "daftar" }) });
    renderPage(<PoDeadlinesPage />, { url: "/orders/po-deadlines?tampilan=daftar" });
    expect(await screen.findByRole("heading", { name: "Per tanggal batas kirim" })).toBeInTheDocument();
    expect(screen.queryByRole("list", { name: /Kalender batas kirim/ })).not.toBeInTheDocument();
  });
});

describe("Rincian tanggal batas kirim", () => {
  it("memuat tanggal dari id dan menampilkan barang serta navigasi tanggal", async () => {
    const { calls } = mockApi({
      "/admin/orders/po-deadlines/2026-12-17": {
        view: "admin.orders.po-deadline-day",
        flash: [],
        data: {
          day: "2026-12-17",
          now: "2026-12-15T03:00:00+07:00",
          kind: "po",
          stage: "",
          mode: "barang",
          summary: { total: 1, ready: 0, waiting: 1, done: 0, overdue: 0, priority: 0 },
          totals: { orders: 1, orders_done: 0, orders_open: 1, skus: 1, ordered: 2, scanned: 0, remaining: 2, unmatched: 0 },
          products: [{ product_id: 1, sku: "SKU-001", name: "Kaos Polos", from_bundle: false, ordered: 2, scanned: 0, remaining: 2, orders: 1, open_orders: 1, open_resi: ["JX00001"], image_url: null, matched: true, stock: 0 }],
          stores: { "Toko Satu": { label: "Toko Satu", total: 1 } },
          couriers: [],
          leadTimes: [],
          orders: { data: [order(1)], meta: meta(1) },
        },
      },
    });
    renderPage(<PoDeadlineDayPage />, { url: "/orders/po-deadlines/detail?id=2026-12-17&jenis=po" });
    expect((await screen.findAllByText("Kaos Polos")).length).toBeGreaterThan(0);
    expect(calls[0].path).toBe("/admin/orders/po-deadlines/2026-12-17");
    expect(screen.getByRole("link", { name: /Sebelumnya/ })).toHaveAttribute("href", expect.stringContaining("id=2026-12-16"));
    expect(screen.getByRole("link", { name: /Berikutnya/ })).toHaveAttribute("href", expect.stringContaining("id=2026-12-18"));
  });
});

describe("Rencana produksi", () => {
  it("menampilkan tanggal terpilih, kekurangan, dan unduhan dengan tanggal", async () => {
    const { calls } = mockApi({
      "/admin/orders/po-deadlines/produksi": {
        view: "admin.orders.production",
        flash: [],
        data: {
          plan: {
            dates: ["2026-12-15", "2026-12-17"],
            rows: [{ product_id: 1, sku: "SKU-001", name: "Kaos Polos", image_url: null, matched: true, from_bundle: false, days: { "2026-12-15": 3, "2026-12-17": 2 }, short_days: { "2026-12-17": 2 }, needed: 5, stock: 3, available: 3, earlier: 0, covered: 3, short: 2 }],
            totals: { orders: 4, products: 1, needed: 5, covered: 3, short: 2, short_products: 1, earlier_short: 0, unmatched: 0 },
          },
          kind: "po",
          stage: "",
          mode: "barang",
          description: "2 tanggal batas kirim",
          now: "2026-12-15T03:00:00+07:00",
        },
      },
    });
    const user = userEvent.setup();
    renderPage(<ProductionPage />, { url: "/orders/po-deadlines/produksi?tanggal=2026-12-15,2026-12-17" });
    expect((await screen.findAllByText("Kaos Polos")).length).toBeGreaterThan(0);
    expect(calls[0].search.get("tanggal")).toBe("2026-12-15,2026-12-17");
    expect(screen.getByRole("link", { name: /Unduh Excel/ })).toHaveAttribute("href", "/admin/orders/po-deadlines/produksi/excel?tanggal=2026-12-15%2C2026-12-17");
    expect(screen.getByRole("img", { name: "Tertutup stok 3 dari 5 unit" })).toBeInTheDocument();
    await user.click(screen.getAllByRole("button", { name: /^Hapus / })[0]);
    await waitFor(() => expect(currentLocation()).toContain("tanggal=2026-12-17"));
    expect(currentLocation()).not.toContain("2026-12-15");
  });
});
