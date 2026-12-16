import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import DisposalsPage from "../page";
import DisposalDetailPage from "../detail/page";
import CreateDisposalPage from "../create/page";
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
    quarantineAlertDays: 30,
    damaged: { data: [{ id: 7, sku: "SKU-007", name: "Kaos Rusak", unit: "pcs", category: "Kaos", stock: 4, damaged_stock: 2, quarantine_days: 41, quarantined_since: "2026-11-05T10:00:00+07:00" }], meta: meta(1) },
    summary: { ...riwayat.data.summary, units: 2, skus: 1, aged: 1 },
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
  it("tab karantina menampilkan lama ditahan dan tombol cepat per barang", async () => {
    const { calls } = mockApi({ "/admin/disposals": saldo });
    const user = userEvent.setup();
    renderPage(<DisposalsPage />, { url: "/disposals" });
    expect((await screen.findAllByText("Kaos Rusak")).length).toBeGreaterThan(0);
    expect(screen.getAllByRole("link", { name: "Rakit ulang" })[0]).toHaveAttribute("href", expect.stringContaining("/disposals/create?product=7&action=dirakit_ulang"));
    expect(screen.getAllByRole("link", { name: "Buang" })[0]).toHaveAttribute("href", expect.stringContaining("action=dibuang"));
    expect(screen.getAllByRole("link", { name: "Retur pemasok" })[0]).toHaveAttribute("href", expect.stringContaining("action=dikembalikan"));
    expect(screen.getByText("Unit di Karantina")).toBeInTheDocument();
    expect(screen.getAllByText("41 hari").length).toBeGreaterThan(0);
    expect(screen.getAllByText("Perlu diputuskan").length).toBeGreaterThan(0);

    await user.click(screen.getByRole("radio", { name: /Lebih dari 30 hari/ }));
    await waitFor(() => expect(calls.some((c) => c.path === "/admin/disposals" && c.search.get("umur") === "lama")).toBe(true));
  });

  it("tanpa izin membuat, tombol cepat tidak muncul", async () => {
    mockApi({ "/admin/disposals": saldo }, makeSession({}, ["disposals.view"]));
    renderPage(<DisposalsPage />, { url: "/disposals" });
    await screen.findAllByText("Kaos Rusak");
    expect(screen.queryByRole("link", { name: "Rakit ulang" })).not.toBeInTheDocument();
    expect(screen.queryByRole("link", { name: /Tangani Barang Karantina/ })).not.toBeInTheDocument();
  });

  it("form rakit ulang mengirim bahan dan hasil, lalu langsung diproses", async () => {
    const kaos = { id: 7, sku: "SKU-007", name: "Kaos Rusak", unit: "pcs", barcode: null, stock: 4, damaged_stock: 2 };
    const set = { id: 8, sku: "SET-01", name: "Kaos Set Baru", unit: "pcs", barcode: "8990008", stock: 0, damaged_stock: 0 };
    const { calls } = mockApi({
      "/admin/disposals/create": {
        view: "admin.disposals.create",
        flash: [],
        data: { code: "RSK-202612-0009", bucket: "damaged", products: [kaos], preselected: kaos, preselectedAction: "dirakit_ulang", suppliers: [], outputProducts: [kaos, set], canProcess: true },
      },
      "POST /admin/disposals": { redirect: "/app/disposals/detail?id=9", flash: { success: "Diproses." } },
    });
    const user = userEvent.setup();
    renderPage(<CreateDisposalPage />, { url: "/disposals/create?product=7&action=dirakit_ulang" });

    expect(await screen.findByText("Bahan dari Karantina")).toBeInTheDocument();
    expect(screen.getByRole("radio", { name: /Dirakit ulang/ })).toBeChecked();
    // Barang yang dibuka dari tombol cepat sudah menjadi hasil awal; tambah SKU lain lewat pemindai.
    await user.type(screen.getByLabelText("Cari barang hasil"), "8990008{Enter}");
    await user.clear(screen.getByLabelText("Jumlah hasil Kaos Set Baru"));
    await user.type(screen.getByLabelText("Jumlah hasil Kaos Set Baru"), "2");
    await user.click(screen.getByRole("button", { name: "Hapus hasil Kaos Rusak" }));
    await user.click(screen.getByRole("button", { name: /Simpan & Proses Sekarang/ }));

    await waitFor(() =>
      expect(calls.find((c) => c.method === "POST" && c.path === "/admin/disposals")?.body).toMatchObject({
        action: "dirakit_ulang",
        bucket: "damaged",
        quantities: { "7": 2 },
        outputs: { "8": 2 },
        process: true,
      }),
    );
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
