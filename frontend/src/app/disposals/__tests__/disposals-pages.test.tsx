import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import DisposalsPage from "../page";
import DisposalDetailPage from "../detail/page";
import riwayat from "./fixtures/dis-riwayat.json";
import show from "./fixtures/dis-show.json";
import { currentLocation } from "@/test/navigation";
import { makeSession, mockApi, renderPage } from "@/test/render";

const meta = (total: number) => ({ current_page: 1, last_page: 1, per_page: 25, total, from: total ? 1 : null, to: total || null });

const saldo = {
  view: "admin.disposals.index",
  flash: [],
  data: {
    ...riwayat.data,
    tab: "saldo",
    disposals: null,
    overdueIds: [],
    damaged: { data: [{ id: 7, sku: "SKU-007", name: "Kaos Rusak", unit: "pcs", category: "Kaos", stock: 4, damaged_stock: 2 }], meta: meta(1) },
    summary: { ...riwayat.data.summary, units: 2, skus: 1 },
  },
};

const pemasok = {
  view: "admin.disposals.index",
  flash: [],
  data: {
    ...riwayat.data,
    tab: "pemasok",
    disposals: null,
    returns: {
      data: [{ ...riwayat.data.disposals.data[0], id: 9, code: "RSK-RETUR-9", action: "dikembalikan", tracks_supplier_return: true, return_status_label: "Dikirim", return_status_variant: "info", shipped_at: "2026-11-01T00:00:00Z", days_with_supplier: 44, supplier: { id: 1, name: "Agen Surabaya" }, total_quantity: 3, replaced_quantity: 1, rejected_quantity: 0, outstanding_quantity: 2 }],
      meta: meta(1),
    },
    suppliers: [{ id: 1, name: "Agen Surabaya" }],
    overdueIds: [9],
    summary: { ...riwayat.data.summary, open_returns: 1, overdue_returns: 1 },
  },
};

describe("halaman Barang Rusak", () => {
  it("tab saldo menampilkan stok rusak dan tombol tangani", async () => {
    mockApi({ "/admin/disposals": saldo });
    renderPage(<DisposalsPage />, { url: "/disposals" });
    expect((await screen.findAllByText("Kaos Rusak")).length).toBeGreaterThan(0);
    expect(screen.getAllByRole("link", { name: "Tangani" })[0]).toHaveAttribute("href", expect.stringContaining("/disposals/create?product=7"));
    expect(screen.getByText("Unit Rusak")).toBeInTheDocument();
  });

  it("tanpa izin membuat, tombol tangani tidak muncul", async () => {
    mockApi({ "/admin/disposals": saldo }, makeSession({}, ["disposals.view"]));
    renderPage(<DisposalsPage />, { url: "/disposals" });
    await screen.findAllByText("Kaos Rusak");
    expect(screen.queryByRole("link", { name: "Tangani" })).not.toBeInTheDocument();
    expect(screen.queryByRole("link", { name: /Tangani Barang Rusak/ })).not.toBeInTheDocument();
  });

  it("tab riwayat: saringan dikirim dengan nama param tab, klik baris membuka panel", async () => {
    const { calls } = mockApi({ "/admin/disposals": riwayat, "/admin/disposals/1": show });
    const user = userEvent.setup();
    renderPage(<DisposalsPage />, { url: "/disposals?tab=riwayat&dokumen_sort=quantity&dokumen_dir=asc" });
    const rows = await screen.findAllByText("RSK-202612-0001");
    const get = calls.find((c) => c.path === "/admin/disposals");
    expect(get?.search.get("tab")).toBe("riwayat");
    expect(get?.search.get("dokumen_sort")).toBe("quantity");
    await user.click(rows[0]);
    expect(currentLocation()).toContain("buka=1");
    const dialog = await screen.findByRole("dialog");
    expect((await within(dialog).findAllByText(/Barang contoh|SKU-/)).length).toBeGreaterThan(0);
  });

  it("tab pemasok: retur terlambat ditandai dan batas hari bisa disimpan penyetuju", async () => {
    const { calls } = mockApi({
      "/admin/disposals": pemasok,
      "POST /admin/disposals/return-settings": { redirect: "/app/disposals?tab=pemasok", flash: { success: "Batas disimpan." } },
    });
    const user = userEvent.setup();
    renderPage(<DisposalsPage />, { url: "/disposals?tab=pemasok" });
    expect((await screen.findAllByText("RSK-RETUR-9")).length).toBeGreaterThan(0);
    expect(screen.getAllByText("Terlambat").length).toBeGreaterThan(0);
    expect(screen.getByText(/1 retur terlambat/)).toBeInTheDocument();
    const days = screen.getByLabelText("Batas terlambat");
    await user.clear(days);
    await user.type(days, "21");
    await user.click(screen.getByRole("button", { name: "Simpan" }));
    await waitFor(() => expect(calls.find((c) => c.method === "POST" && c.path === "/admin/disposals/return-settings")?.body).toMatchObject({ alert_days: "21" }));
  });

  it("tab pemasok: tanpa izin setujui, pengaturan batas tidak muncul", async () => {
    mockApi({ "/admin/disposals": pemasok }, makeSession({}, ["disposals.view"]));
    renderPage(<DisposalsPage />, { url: "/disposals?tab=pemasok" });
    await screen.findAllByText("RSK-RETUR-9");
    expect(screen.queryByLabelText("Batas terlambat")).not.toBeInTheDocument();
  });

  it("detail: memproses dokumen setelah konfirmasi", async () => {
    const { calls } = mockApi({
      "/admin/disposals/1": show,
      "POST /admin/disposals/1/submit": { redirect: "/app/disposals/detail?id=1", flash: { success: "Diproses." } },
    });
    const user = userEvent.setup();
    renderPage(<DisposalDetailPage />, { url: "/disposals/detail?id=1" });
    await user.click(await screen.findByRole("button", { name: /Setujui & Kurangi Stok/ }));
    await user.click(await screen.findByRole("button", { name: "Ya, proses" }));
    await waitFor(() => expect(calls.some((c) => c.method === "POST" && c.path === "/admin/disposals/1/submit")).toBe(true));
  });
});
