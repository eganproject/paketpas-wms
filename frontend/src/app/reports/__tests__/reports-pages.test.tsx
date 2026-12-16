import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import OwnerReportPage from "../ringkasan-bisnis/page";
import RestockReportPage from "../restock/page";
import StockReportPage from "../stock/page";
import { currentLocation } from "@/test/navigation";
import { makeSession, mockApi, renderPage } from "@/test/render";

const meta = { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 };

const stock = {
  view: "admin.reports.stock",
  flash: [],
  data: {
    filters: { view: "semua", sort: "keluar" },
    rows: { data: [{ id: 1 }], meta },
    summary: { days: 30, products: 1, opening: 10, incoming: 5, outgoing: 12, closing: 3, damaged: 2, low: 1, per_day: 0.4, turnover: 2.1, cover: 7.5 },
    classes: {
      fast: { products: 1, outgoing: 12, closing: 3, share: 100 },
      medium: { products: 0, outgoing: 0, closing: 0, share: 0 },
      slow: { products: 0, outgoing: 0, closing: 0, share: 0 },
      non_moving: { products: 0, outgoing: 0, closing: 0, share: 0 },
    },
    categories: ["Kaos"],
    computed: [
      {
        id: 1, sku: "KAOS-01", name: "Kaos Hitam", category: "Kaos", unit: "pcs", min_stock: 5, damaged: 0, opening: 10, incoming: 5, outgoing: 12, closing: 3,
        last_out_at: "2026-12-14T05:00:00+07:00", sold: 12, frequency: 4, per_day: 0.4, share: 1, share_label: "100%", cover_label: "7 hari",
        urgency_badge: { label: "Segera pesan", variant: "warning" }, movement_badge: { label: "Fast Moving", variant: "success" },
      },
    ],
    options: {
      views: { semua: "Semua barang", fast: "Fast Moving", medium: "Medium Moving", slow: "Slow Moving", mati: "Non-Moving" },
      sorts: { keluar: "Kontribusi terbesar", nama: "Nama barang" },
      class_labels: { fast: "Fast Moving", medium: "Medium Moving", slow: "Slow Moving", non_moving: "Non-Moving" },
      rule_label: "Fast Moving mengisi kontribusi kumulatif awal hingga 70% qty keluar",
      period_label: "16 Nov 2026 — 15 Des 2026",
      from: "2026-11-16",
      to: "2026-12-15",
    },
  },
};

const restock = {
  view: "admin.reports.restock",
  flash: [],
  data: {
    filters: { view: "perlu", sort: "mendesak", coverDays: 30 },
    rows: { data: [{ id: 10 }], meta },
    summary: { products: 40, needing: 3, units: 25, empty: 1, thin: 3, committed: 2 },
    categories: ["Aksesoris"],
    computed: [
      {
        id: 10, sku: "TOPI-01", name: "Topi Rajut", category: "Aksesoris", location: "R1-2", unit: "pcs", stock: 0, damaged: 0, committed: 2, min_stock: 10,
        outgoing: 0, available: -2, per_day: 0, velocity_30: 0, suggested: 12, needs_restock: true, is_out_of_stock: true,
        reason: "Mengembalikan ke batas menipis", cover_label: "Tidak bergerak",
        urgency_badge: { label: "Habis", variant: "danger" }, movement_badge: { label: "Non-Moving", variant: "neutral" },
      },
    ],
    options: {
      views: { perlu: "Perlu dipesan", menipis: "Menipis & habis", semua: "Semua barang" },
      sorts: { mendesak: "Paling mendesak", nama: "Nama barang" },
      threshold_label: "Fast ≥ 30 unit per 30 hari",
      period_label: "16 Nov 2026 — 15 Des 2026",
      days: 30,
      from: "2026-11-16",
      to: "2026-12-15",
    },
  },
};

const tabs = {
  penjualan: { label: "Penjualan", icon: "chart" },
  laba: { label: "Laba Kotor", icon: "trending-up" },
  kirim: { label: "Ketepatan Kirim", icon: "clock" },
  barang: { label: "Terlaris & Tidak Laku", icon: "box" },
  retur: { label: "Retur", icon: "return" },
  stok: { label: "Umur Stok", icon: "layers" },
  tim: { label: "Kinerja Tim", icon: "users" },
};

const sales = {
  view: "admin.reports.owner.index",
  flash: [],
  data: {
    tab: "penjualan",
    tabs,
    range: { from: "2026-12-01", to: "2026-12-15" },
    data: {
      periods: [{ key: "2026-12-15", label: "Sel, 15 Des 2026", orders: 8, units: 19, revenue: 950000, cancelled: 0, manual_orders: 0, manual_units: 0, manual_revenue: 0 }],
      stores: [{ marketplace: "TikTok Shop", store: "Toko Satu", orders: 8, units: 19, revenue: 950000 }],
      totals: { orders: 8, units: 19, revenue: 950000, average: 118750, cancelled: 1, cancel_rate: 11.1, manual_orders: 0, manual_units: 0, manual_revenue: 0, total_revenue: 950000, priced_lines: 8, lines: 8 },
    },
    per: "hari",
    periods: { hari: "Per Hari", minggu: "Per Minggu", bulan: "Per Bulan" },
    options: { marketplaces: [], stores: [] },
  },
};

const aging = {
  view: "admin.reports.owner.index",
  flash: [],
  data: {
    tab: "stok",
    tabs,
    range: { from: "2026-12-01", to: "2026-12-15" },
    data: {
      buckets: {
        "0-30": { key: "0-30", label: "Laku ≤ 30 hari", products: 0, units: 0, stock_value: 0 },
        "31-60": { key: "31-60", label: "31–60 hari", products: 0, units: 0, stock_value: 0 },
        "61-90": { key: "61-90", label: "61–90 hari", products: 0, units: 0, stock_value: 0 },
        "90+": { key: "90+", label: "Lebih dari 90 hari", products: 0, units: 0, stock_value: 0 },
        never: { key: "never", label: "Belum pernah terjual", products: 1, units: 120, stock_value: 1980000 },
      },
      rows: {
        data: [
          {
            product: { id: 3, sku: "SKU-003", name: "Barang Lama", stock: 120, is_bundle: false, is_variant: false, variant_label: "", image_url: null, available_stock: 120, stock_status: "aman" },
            stock: 120, cost: 16500, stock_value: 1980000, last_out: null, age: null, bucket: "never",
          },
        ],
        meta,
      },
      totals: { products: 1, units: 120, damaged: 0, idle_units: 120, stock_value: 1980000, idle_stock_value: 1980000, missing_cost: 0 },
    },
  },
};

describe("Laporan Stok", () => {
  it("menampilkan baris hitungan, klasifikasi, dan tombol unduh", async () => {
    mockApi({ "/admin/reports/stock": stock });
    renderPage(<StockReportPage />, { url: "/reports/stock" });

    expect((await screen.findAllByText("Kaos Hitam")).length).toBeGreaterThan(0);
    expect(screen.getAllByText("Fast Moving").length).toBeGreaterThan(0);
    expect(screen.getByText(/kontribusi kumulatif awal/)).toBeInTheDocument();
    expect(screen.getByRole("link", { name: /Unduh Excel/ })).toHaveAttribute("href", expect.stringContaining("/admin/reports/stock/export"));
  });

  it("kartu klasifikasi menyaring lewat ?view", async () => {
    mockApi({ "/admin/reports/stock": stock });
    const user = userEvent.setup();
    renderPage(<StockReportPage />, { url: "/reports/stock" });
    await screen.findAllByText("Kaos Hitam");
    const group = screen.getByRole("group", { name: "Klasifikasi pergerakan" });
    await user.click(within(group).getAllByRole("button")[3]);
    expect(currentLocation()).toContain("view=mati");
  });

  it("tanpa izin export tombol unduh disembunyikan", async () => {
    mockApi({ "/admin/reports/stock": stock }, makeSession({}, ["reports.view"]));
    renderPage(<StockReportPage />, { url: "/reports/stock" });
    await screen.findAllByText("Kaos Hitam");
    expect(screen.queryByRole("link", { name: /Unduh Excel/ })).not.toBeInTheDocument();
  });
});

describe("Saran Restock", () => {
  it("menampilkan ringkasan dan saran pesan", async () => {
    const { calls } = mockApi({ "/admin/reports/restock": restock });
    renderPage(<RestockReportPage />, { url: "/reports/restock?cover=14" });

    expect((await screen.findAllByText("Topi Rajut")).length).toBeGreaterThan(0);
    expect(screen.getByText("Perlu Dipesan")).toBeInTheDocument();
    expect(screen.getAllByText("Mengembalikan ke batas menipis").length).toBeGreaterThan(0);
    expect(calls.find((c) => c.path === "/admin/reports/restock")?.search.get("cover")).toBe("14");
  });

  it("jumlah hari disimpan ke alamat saat Enter", async () => {
    mockApi({ "/admin/reports/restock": restock });
    const user = userEvent.setup();
    renderPage(<RestockReportPage />, { url: "/reports/restock" });
    await screen.findAllByText("Topi Rajut");
    const input = screen.getByLabelText("Jumlah hari yang disiapkan");
    await user.clear(input);
    await user.type(input, "45{Enter}");
    expect(currentLocation()).toContain("cover=45");
  });
});

describe("Ringkasan Bisnis", () => {
  it("tab penjualan tampil sebagai bawaan", async () => {
    mockApi({ "/admin/reports/ringkasan-bisnis": sales });
    renderPage(<OwnerReportPage />, { url: "/reports/ringkasan-bisnis" });
    expect((await screen.findAllByText("Toko Satu")).length).toBeGreaterThan(0);
    expect(screen.getByRole("tab", { name: /Penjualan/ })).toHaveAttribute("aria-selected", "true");
    expect(screen.getByRole("link", { name: /Unduh Excel/ })).toHaveAttribute("href", expect.stringContaining("tab=penjualan"));
  });

  it("pindah tab mempertahankan periode", async () => {
    mockApi({ "/admin/reports/ringkasan-bisnis": ({ url }: { url: URL }) => (url.searchParams.get("tab") === "stok" ? aging : sales) });
    const user = userEvent.setup();
    renderPage(<OwnerReportPage />, { url: "/reports/ringkasan-bisnis?from=2026-12-01&to=2026-12-15&per=minggu" });
    await screen.findAllByText("Toko Satu");
    await user.click(screen.getByRole("tab", { name: /Umur Stok/ }));
    expect(currentLocation()).toContain("tab=stok");
    expect(currentLocation()).toContain("from=2026-12-01");
    expect(currentLocation()).not.toContain("per=minggu");
    expect((await screen.findAllByText("Barang Lama")).length).toBeGreaterThan(0);
  });
});

describe("alamat lama Ringkasan Bisnis", () => {
  it("diarahkan ke /reports/ringkasan-bisnis dengan filternya", async () => {
    const { default: OwnerReportRedirect } = await import("../owner/page");
    mockApi({});
    renderPage(<OwnerReportRedirect />, { url: "/reports/owner?tab=laba" });
    await waitFor(() => expect(currentLocation()).toBe("/reports/ringkasan-bisnis?tab=laba"));
  });
});
