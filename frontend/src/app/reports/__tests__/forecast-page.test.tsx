import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import StockForecastPage, { type ForecastPage, type ForecastRow } from "../forecast/page";
import { currentLocation } from "@/test/navigation";
import { makeSession, mockApi, renderPage } from "@/test/render";

const meta = { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 };

const row: ForecastRow = {
  id: 7, sku: "KAOS-01", name: "Kaos Hitam", category: "Kaos", unit: "pcs", is_active: true,
  stock: 12, min_stock: 0, committed: 2, available: 10, on_order: 0, in_production: 0,
  sold: 150, sold_recent: 49, average_per_day: 5, recent_per_day: 7, per_day: 6, trend: "naik",
  days_left: 1.7, days_left_label: "Habis dalam 1 hari", stockout_date: "2026-12-19", order_by_date: "2026-12-09", order_late_days: 9,
  status: "pesan", status_label: "Pesan sekarang", suggested: 134, last_sold_at: "2026-12-18", idle_days: 0, is_dead: false,
  cost: 20000, stock_value: 240000,
};

function page(overrides: Partial<ForecastPage> = {}): { view: string; flash: never[]; data: ForecastPage } {
  return {
    view: "admin.reports.forecast",
    flash: [],
    data: {
      filters: { tab: "habis", view: "perlu", sort: "mendesak", search: null, category: null, warehouse: null },
      rows: { data: [row], meta },
      summary: { products: 5, habis: 1, pesan: 1, segera: 2, dipesan: 1, aman: 0, diam: 0, needing_units: 150, dead: 3, dead_units: 40, dead_never_sold: 1, stock_value: 800000, missing_cost: 0 },
      settings: { lookback_days: 30, lead_time_days: 7, safety_days: 3, cover_days: 14, dead_days: 60, reorder_days: 10, soon_days: 17 },
      options: {
        tabs: { habis: "Akan Habis", mati: "Stok Mati" },
        views: { perlu: "Perlu dipesan", segera: "Pesan minggu ini", dipesan: "Sudah dipesan", semua: "Semua barang" },
        sorts: { mendesak: "Paling mendesak", laku: "Paling laku", jumlah: "Saran pesan terbanyak", nama: "Nama barang" },
        statuses: {},
        categories: ["Kaos"],
        warehouses: [
          { id: 1, code: "UTAMA", name: "Gudang Utama", is_default: true },
          { id: 2, code: "SBY", name: "Gudang Surabaya", is_default: false },
        ],
      },
      canDraftPo: true,
      ...overrides,
    },
  };
}

describe("Prediksi Stok", () => {
  it("menampilkan perkiraan habis, batas pesan, dan saran", async () => {
    mockApi({ "/admin/reports/forecast": page() });
    renderPage(<StockForecastPage />, { url: "/reports/forecast" });

    expect((await screen.findAllByText("Kaos Hitam")).length).toBeGreaterThan(0);
    expect(screen.getAllByText("Habis dalam 1 hari").length).toBeGreaterThan(0);
    expect(screen.getAllByText("Terlambat 9 hari").length).toBeGreaterThan(0);
    expect(screen.getAllByText("134").length).toBeGreaterThan(0);
    expect(screen.getByText(/Waktu tunggu 7 hari/)).toBeInTheDocument();
    expect(screen.getByRole("link", { name: /Unduh Excel/ })).toHaveAttribute("href", expect.stringContaining("/admin/reports/forecast/export"));
  });

  it("barang dicentang dibuatkan draf PO dengan gudang terpilih", async () => {
    const { calls } = mockApi({
      "/admin/reports/forecast": page(),
      "POST /admin/reports/forecast/draft-po": { flash: { success: "Draf PO siap diperiksa: PO-1" } },
    });
    const user = userEvent.setup();
    renderPage(<StockForecastPage />, { url: "/reports/forecast?gudang=2" });

    await screen.findAllByText("Kaos Hitam");
    await user.click(screen.getAllByLabelText("Pilih baris")[0]);
    await user.click(screen.getByRole("button", { name: /Buat draf PO/ }));
    const dialog = await screen.findByRole("dialog");
    await user.click(within(dialog).getByRole("button", { name: "Buat draf PO" }));

    await waitFor(() => {
      const post = calls.find((c) => c.method === "POST" && c.path === "/admin/reports/forecast/draft-po");
      expect(post?.body).toEqual({ product_ids: [7], gudang: "2" });
    });
  });

  it("tanpa izin PO tidak ada centang; tab stok mati lewat alamat", async () => {
    mockApi({ "/admin/reports/forecast": page({ canDraftPo: false }) });
    const user = userEvent.setup();
    renderPage(<StockForecastPage />, { url: "/reports/forecast" });

    await screen.findAllByText("Kaos Hitam");
    expect(screen.queryAllByLabelText("Pilih baris")).toHaveLength(0);
    await user.click(screen.getByRole("tab", { name: /Stok Mati/ }));
    expect(currentLocation()).toContain("tab=mati");
  });

  it("nilai tertahan disembunyikan tanpa izin HPP", async () => {
    const data = page({ filters: { tab: "mati", view: "perlu", sort: "lama", search: null, category: null, warehouse: null } });
    delete data.data.summary.stock_value;
    data.data.rows.data = [{ ...row, cost: undefined, stock_value: undefined, is_dead: true, idle_days: null, last_sold_at: null, status: "diam" }];
    mockApi({ "/admin/reports/forecast": data }, makeSession({}, ["stock-forecast.view"]));
    renderPage(<StockForecastPage />, { url: "/reports/forecast?tab=mati" });

    expect((await screen.findAllByText("Belum pernah laku")).length).toBeGreaterThan(0);
    expect(screen.queryByText("Nilai Tertahan")).not.toBeInTheDocument();
    expect(screen.queryByRole("link", { name: /Unduh Excel/ })).not.toBeInTheDocument();
  });
});
