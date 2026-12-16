import { screen, waitFor } from "@testing-library/react";
import DashboardPage from "../page";
import { makeSession, mockApi, renderPage } from "@/test/render";

const dashboard = {
  view: "admin.dashboard",
  flash: [],
  data: {
    stats: {
      products: 44,
      stock_units: 1680,
      low_stock: 2,
      damaged_units: 3,
      late_returns: 1,
      late_return_days: 14,
      outbound_pending: 2,
      marketplace_pending: 4,
      inbound_docs: 1,
      outbound_docs: 2,
      inbound_units: 30,
      outbound_units: 12,
    },
    range: { from: "2026-12-15", to: "2026-12-15" },
    periodLabel: "hari ini",
    waybills: { "belum-qc": 9, "serah-terima": 1, dikirim: 5, batal: 1 },
    backlog: 6,
    lowStockProducts: [{ id: 5, sku: "SKU-005", name: "Kaos Merah", stock: 0, min_stock: 10 }],
    movements: [{ id: 6, quantity: 12, balance_after: 5, description: "Contoh mutasi", is_incoming: false, created_at: "2026-12-15T08:00:00Z", product: { id: 6, sku: "SKU-006", name: "Celana" } }],
    couriers: [{ courier: "JNE", total: 3, shipped: 1, cancelled: 0 }],
    pendingOutbounds: [],
    trend: Array.from({ length: 14 }, (_, i) => ({ date: `2026-12-${String(i + 2).padStart(2, "0")}`, inbound: i, outbound: i * 2, orders: 1 })),
  },
};

describe("Beranda", () => {
  it("menampilkan ringkasan, tren, dan peringatan sesuai izin", async () => {
    mockApi({ "/admin": dashboard });
    renderPage(<DashboardPage />, { url: "/" });
    expect(await screen.findByText("2 penjualan manual masih draft")).toBeInTheDocument();
    expect(screen.getAllByText("1.680").length).toBeGreaterThan(0);
    expect(screen.getByText("Aktivitas 14 hari terakhir")).toBeInTheDocument();
    expect(screen.getByText("4 pesanan marketplace belum selesai QC")).toBeInTheDocument();
    expect(screen.getByText("Kaos Merah")).toBeInTheDocument();
    expect(screen.getAllByText("JNE").length).toBeGreaterThan(0);
  });

  it("tanpa izin, pintasan dan peringatan yang tidak boleh dibuka disembunyikan", async () => {
    mockApi({ "/admin": dashboard }, makeSession({}, ["dashboard.view"]));
    renderPage(<DashboardPage />, { url: "/" });
    await screen.findByText("Aktivitas 14 hari terakhir");
    await waitFor(() => expect(screen.queryByText("2 penjualan manual masih draft")).not.toBeInTheDocument());
    expect(screen.queryByRole("link", { name: /QC Kemas/ })).not.toBeInTheDocument();
    expect(screen.queryByRole("link", { name: /Penerimaan Barang/ })).not.toBeInTheDocument();
  });
});
