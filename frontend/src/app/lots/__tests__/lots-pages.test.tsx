import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import LotsPage from "../page";
import LotDetailPage from "../detail/page";
import { json, mockApi, renderPage } from "@/test/render";

const meta = (total: number) => ({ current_page: 1, last_page: 1, per_page: 50, total, from: total ? 1 : null, to: total || null });
const warehouses = [{ id: 1, code: "UTAMA", name: "Gudang Utama", is_default: true }];
const product = { id: 7, sku: "SERUM-01", name: "Serum Wajah", unit: "pcs", image_url: null };

const lot = (id: number, code: string, extra: Record<string, unknown> = {}) => ({
  id,
  warehouse_id: 1,
  product_id: 7,
  lot_code: code,
  expiry_date: "2027-01-05",
  received_at: "2026-12-01T03:00:00Z",
  stock: 10,
  damaged_stock: 0,
  expiry_status: "near",
  expiry_status_label: "Segera kedaluwarsa",
  days_to_expiry: 18,
  warehouse: { id: 1, name: "Gudang Utama" },
  product,
  ...extra,
});

const index = {
  view: "admin.lots.index",
  flash: [],
  data: {
    lots: { data: [lot(1, "B2401"), lot(2, "BASI", { expiry_status: "expired", expiry_status_label: "Kedaluwarsa", days_to_expiry: -2 })], meta: meta(2) },
    warehouses,
    method: "fefo",
    method_label: "FEFO: kedaluwarsa pertama, keluar pertama",
    costing: "average",
    near_days: 30,
    stats: { lots: 2, expired_lots: 1, expired_units: 10, near_lots: 1, near_units: 10 },
  },
};

describe("Batch & Kedaluwarsa", () => {
  it("menampilkan batch, status kedaluwarsa, metode, dan tombol karantina", async () => {
    mockApi({ "/admin/lots": index });
    renderPage(<LotsPage />, { url: "/lots" });
    expect((await screen.findAllByText("B2401")).length).toBeGreaterThan(0);
    expect(screen.getByText(/Metode keluar FEFO/)).toBeInTheDocument();
    expect(screen.getAllByText(/Segera kedaluwarsa/).length).toBeGreaterThan(0);
    const quarantine = screen.getAllByRole("link", { name: /Karantina/ })[0];
    expect(quarantine.getAttribute("href")).toContain("lot=2");
  });

  it("filter status dikirim ke Laravel", async () => {
    const { calls } = mockApi({ "/admin/lots": index });
    renderPage(<LotsPage />, { url: "/lots?status=expired" });
    await screen.findAllByText("B2401");
    const get = calls.find((c) => c.path === "/admin/lots");
    expect(get?.search.get("status")).toBe("expired");
  });

  it("ubah kode batch mengirim PUT", async () => {
    const { calls } = mockApi({ "/admin/lots": index, "PUT /admin/lots/1": () => json(200, { ok: true, redirect: null, flash: [] }) });
    renderPage(<LotsPage />, { url: "/lots" });
    await userEvent.click((await screen.findAllByRole("button", { name: "Ubah batch B2401" }))[0]);
    const input = screen.getByDisplayValue("B2401");
    await userEvent.clear(input);
    await userEvent.type(input, "b2401-a");
    await userEvent.click(screen.getByRole("button", { name: /Simpan/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "PUT" && c.path === "/admin/lots/1")).toBe(true));
    const put = calls.find((c) => c.method === "PUT");
    expect(put?.body).toMatchObject({ lot_code: "B2401-A" });
  });

  it("detail batch menampilkan kartu stok", async () => {
    mockApi({
      "/admin/lots/1": {
        view: "admin.lots.show",
        flash: [],
        data: {
          lot: lot(1, "B2401"),
          source_code: "BM-0001",
          source_url: "/admin/inbounds/1",
          movements: [{ id: 1, bucket: "good", quantity: 10, balance_after: 10, description: "Barang masuk BM-0001", created_at: "2026-12-01 10:00:00", user: { id: 1, name: "Admin" } }],
        },
      },
    });
    renderPage(<LotDetailPage />, { url: "/lots/detail?id=1" });
    expect((await screen.findAllByText("B2401")).length).toBeGreaterThan(0);
    expect(screen.getByText("Barang masuk BM-0001")).toBeInTheDocument();
  });
});
