import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import OutboundsPage from "../page";
import OutboundCreatePage from "../create/page";
import OutboundScanPage from "../detail/scan/page";
import MarketplaceStationPage from "../marketplace/page";
import HandoverPage from "../handover/page";
import OutboundsReadyPage from "../ready/page";
import { currentLocation } from "@/test/navigation";
import { json, makeSession, mockApi, renderPage } from "@/test/render";

const meta = (total: number) => ({ current_page: 1, last_page: 1, per_page: 25, total, from: total ? 1 : null, to: total || null });

const product = { id: 7, sku: "KAOS-01", barcode: "899001", name: "Kaos Polos", unit: "pcs", stock: 10, available_stock: 10, image_url: null, is_bundle: false };

const outbound = (id: number, extra: Record<string, unknown> = {}) => ({
  id,
  code: `OUT-0000${id}`,
  date: "2026-12-15",
  type: "regular",
  status: "draft",
  status_label: "Draft",
  status_variant: "neutral",
  is_editable: true,
  is_draft: true,
  is_pending: false,
  is_rejected: false,
  is_posted: false,
  note: null,
  recipient: "Toko Maju",
  tracking_number: null,
  sale_amount: null,
  resi_verified_at: null,
  reversed_at: null,
  shipment_order_id: null,
  is_marketplace: false,
  is_resi_verified: false,
  was_reversed: false,
  document_label: "Penjualan Manual",
  marketplace: null,
  is_order_cancelled: null,
  stage: "draft",
  stage_label: "Draft",
  stage_variant: "neutral",
  total_quantity: 3,
  total_scanned: 0,
  scan_percentage: 0,
  is_fully_scanned: null,
  posting_blockers: null,
  is_ready_to_post: null,
  items_sum_quantity: 3,
  ...extra,
});

const stages = {
  draft: { label: "Draft", variant: "neutral", icon: "document" },
  pending: { label: "Menunggu persetujuan", variant: "warning", icon: "clock" },
  rejected: { label: "Ditolak", variant: "danger", icon: "x-circle" },
  posted: { label: "Terkirim", variant: "success", icon: "check-circle" },
};

const index = {
  view: "admin.outbounds.index",
  flash: [],
  data: { outbounds: { data: [outbound(1)], meta: meta(1) }, stages, stage_counts: { draft: 1, pending: 0, rejected: 0, posted: 4 } },
};

const marketplaceOutbound = outbound(5, {
  type: "marketplace",
  is_marketplace: true,
  marketplace: "TikTok Shop",
  tracking_number: "JX123456",
  recipient: "Rina",
  shipment_order_id: 9,
  shipment_order: { id: 9, order_number: "ORD-9", marketplace: "TikTok Shop" },
  items: [{ id: 11, product_id: 7, quantity: 2, scanned_quantity: 0, note: null, is_fully_scanned: false, remaining_to_scan: 2, product }],
  bundles: [],
  total_quantity: 2,
});

const progress = (resi: boolean, scanned: number) => ({
  resi_verified: resi,
  total: 2,
  scanned,
  percentage: Math.round((scanned / 2) * 100),
  ready: resi && scanned === 2,
  items: [{ id: 11, scanned, quantity: 2, completed: scanned === 2 }],
  bundles: [],
});

describe("halaman Penjualan Manual", () => {
  it("menampilkan chip tahap dengan jumlahnya dan baris dokumen", async () => {
    mockApi({ "/admin/outbounds": index });
    renderPage(<OutboundsPage />, { url: "/outbounds" });
    expect((await screen.findAllByText("OUT-00001")).length).toBeGreaterThan(0);
    expect(screen.getByRole("heading", { name: "Penjualan Manual" })).toBeInTheDocument();
    expect(screen.getAllByText("Terkirim").length).toBeGreaterThan(0);
    expect(screen.getByRole("link", { name: /Buat Dokumen/ })).toHaveAttribute("href", "/outbounds/create");
  });

  it("tanpa izin membuat, tombol Buat Dokumen tidak tampil", async () => {
    mockApi({ "/admin/outbounds": index }, makeSession({}, ["outbounds.view"]));
    renderPage(<OutboundsPage />, { url: "/outbounds" });
    await screen.findAllByText("OUT-00001");
    await waitFor(() => expect(screen.queryByRole("link", { name: /Buat Dokumen/ })).not.toBeInTheDocument());
  });

  it("galat validasi form tampil per kolom", async () => {
    mockApi({
      "/admin/outbounds/create": { view: "admin.outbounds.create", flash: [], data: { outbound: null, code: "OUT-00009", products: [product], defaultType: "regular" } },
      "POST /admin/outbounds": () => json(422, { message: "Data tidak valid.", errors: { recipient: ["Penerima wajib diisi."] }, flash: {} }),
    });
    const user = userEvent.setup();
    renderPage(<OutboundCreatePage />, { url: "/outbounds/create" });
    await screen.findByDisplayValue("OUT-00009");
    await user.click(screen.getByRole("button", { name: /Simpan sebagai Draft/ }));
    expect(await screen.findByText("Penerima wajib diisi.")).toBeInTheDocument();
  });

  it("alamat lama Siap Dikirim dialihkan ke Serah Terima dengan saringannya", async () => {
    mockApi({});
    renderPage(<OutboundsReadyPage />, { url: "/outbounds/ready?marketplace=Shopee" });
    await waitFor(() => expect(currentLocation()).toBe("/outbounds/handover?marketplace=Shopee"));
  });
});

describe("panel scan dokumen", () => {
  it("scan resi lalu barang memperbarui progres, dan galat ditampilkan", async () => {
    let call = 0;
    const { calls } = mockApi({
      "/admin/outbounds/5/scan": { view: "admin.outbounds.scan", flash: [], data: { outbound: marketplaceOutbound, progress: progress(false, 0) } },
      "POST /admin/outbounds/5/scan/resi": { message: "Resi cocok.", progress: progress(true, 0) },
      "POST /admin/outbounds/5/scan/item": () => {
        call += 1;
        return call === 1
          ? { message: "KAOS-01 discan (1/2).", progress: progress(true, 1) }
          : json(422, { message: "Barang tidak ada di pesanan.", errors: { code: ["Barang tidak ada di pesanan ini."] } });
      },
    });
    const user = userEvent.setup();
    renderPage(<OutboundScanPage />, { url: "/outbounds/detail/scan?id=5" });

    expect(await screen.findByRole("heading", { name: "Scan resi pesanan" })).toBeInTheDocument();
    const field = screen.getByLabelText("Nomor resi");
    await waitFor(() => expect(field).toHaveFocus());
    await user.type(field, "JX123456{Enter}");

    expect(await screen.findByRole("heading", { name: "Scan barcode barang" })).toBeInTheDocument();
    expect(screen.getAllByText("Resi cocok.").length).toBeGreaterThan(0);

    const item = screen.getByLabelText("Barcode atau SKU barang");
    await user.type(item, "899001{Enter}");
    expect((await screen.findAllByText("KAOS-01 discan (1/2).")).length).toBeGreaterThan(0);
    await user.type(screen.getByLabelText("Barcode atau SKU barang"), "SALAH{Enter}");
    expect((await screen.findAllByText("Barang tidak ada di pesanan ini.")).length).toBeGreaterThan(0);

    const posted = calls.filter((c) => c.method === "POST").map((c) => [c.path, (c.body as { code: string }).code]);
    expect(posted).toEqual([
      ["/admin/outbounds/5/scan/resi", "JX123456"],
      ["/admin/outbounds/5/scan/item", "899001"],
      ["/admin/outbounds/5/scan/item", "SALAH"],
    ]);
  });

  it("paket lengkap menampilkan tombol Proses & Kirim", async () => {
    const { calls } = mockApi({
      "/admin/outbounds/5/scan": { view: "admin.outbounds.scan", flash: [], data: { outbound: marketplaceOutbound, progress: progress(true, 2) } },
      "POST /admin/outbounds/5/submit": { redirect: "/admin/outbounds/5/scan", flash: { success: "Dokumen diproses." } },
    });
    const user = userEvent.setup();
    renderPage(<OutboundScanPage />, { url: "/outbounds/detail/scan?id=5" });
    expect(await screen.findByRole("heading", { name: "Semua barang sudah discan" })).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: /Proses & Kirim/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "POST" && c.path === "/admin/outbounds/5/submit")).toBe(true));
  });

  it("dokumen bukan marketplace dialihkan ke detail", async () => {
    mockApi({ "/admin/outbounds/1/scan": { redirect: "/admin/outbounds/1", flash: { error: "Verifikasi scan hanya berlaku untuk pengiriman marketplace." } } });
    renderPage(<OutboundScanPage />, { url: "/outbounds/detail/scan?id=1" });
    await waitFor(() => expect(currentLocation()).toBe("/outbounds/detail?id=1"));
  });
});

describe("QC Kemas", () => {
  it("scan resi membuka paket, scan barang terakhir menutupnya", async () => {
    const { calls } = mockApi({
      "/admin/outbounds/marketplace": { view: "admin.outbounds.marketplace", flash: [], data: { pending: [outbound(8, { tracking_number: "RESI-8", is_resi_verified: true })], handoverCount: 3 } },
      "POST /admin/outbounds/marketplace": {
        outbound: { id: 5, code: "OUT-00005", tracking_number: "JX123456", marketplace: "TikTok Shop", recipient: "Rina", order_number: "ORD-9" },
        items: [{ id: 11, sku: "KAOS-01", name: "Kaos Polos", barcode: "899001", image_url: null, unit: "pcs", stock: 10, quantity: 2 }],
        bundles: [],
        progress: progress(true, 0),
        urls: { item: "http://127.0.0.1:8000/admin/outbounds/5/scan/item", detail: "http://127.0.0.1:8000/admin/outbounds/5" },
      },
      "POST /admin/outbounds/5/scan/item": { message: "KAOS-01 discan (2/2).", progress: progress(true, 2) },
    });
    const user = userEvent.setup();
    renderPage(<MarketplaceStationPage />, { url: "/outbounds/marketplace" });

    expect(await screen.findByRole("heading", { name: "Scan resi pesanan" })).toBeInTheDocument();
    expect(screen.getByText("Belum Selesai Discan")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: /RESI-8/ })).toHaveAttribute("href", "/outbounds/detail/scan?id=8");

    await user.type(screen.getByLabelText("Nomor resi"), "JX123456{Enter}");
    expect((await screen.findAllByText("Paket dibuka · 2 unit")).length).toBeGreaterThan(0);
    expect(screen.getByText("Kaos Polos")).toBeInTheDocument();

    await user.click(screen.getByRole("button", { name: "Tandai 2" }));
    expect((await screen.findAllByText("Paket lengkap · 2 unit")).length).toBeGreaterThan(0);
    const sessionList = screen.getByRole("region", { name: "Selesai sesi ini" });
    expect(within(sessionList).getByText("OUT-00005")).toBeInTheDocument();

    const item = calls.find((c) => c.path === "/admin/outbounds/5/scan/item");
    expect(item?.body).toEqual({ code: "KAOS-01", quantity: 2 });
  });

  it("unit rusak saat QC dipindah ke karantina setelah konfirmasi", async () => {
    const { calls } = mockApi({
      "/admin/outbounds/marketplace": { view: "admin.outbounds.marketplace", flash: [], data: { pending: [], handoverCount: 0 } },
      "POST /admin/outbounds/marketplace": {
        outbound: { id: 5, code: "OUT-00005", tracking_number: "JX123456", marketplace: "TikTok Shop", recipient: "Rina", order_number: "ORD-9" },
        items: [{ id: 11, sku: "KAOS-01", name: "Kaos Polos", barcode: "899001", image_url: null, unit: "pcs", stock: 10, quantity: 2 }],
        bundles: [],
        progress: progress(true, 0),
        urls: {},
      },
      "POST /admin/outbounds/5/scan/damaged": {
        message: "1 pcs Kaos Polos dipindah ke karantina (RSK-1). Ambil unit pengganti dari rak.",
        item: { id: 11, stock: 9 },
        progress: progress(true, 0),
      },
    });
    const user = userEvent.setup();
    renderPage(<MarketplaceStationPage />, { url: "/outbounds/marketplace" });

    await user.type(await screen.findByLabelText("Nomor resi"), "JX123456{Enter}");
    await screen.findByText("Kaos Polos");
    await user.click(screen.getByRole("button", { name: "Unit KAOS-01 rusak, pindah ke karantina" }));
    await user.click(await screen.findByRole("button", { name: "Ya, pindahkan" }));

    await waitFor(() => expect(calls.find((c) => c.path === "/admin/outbounds/5/scan/damaged")?.body).toEqual({ outbound_item_id: 11, quantity: 1 }));
    expect((await screen.findAllByText(/dipindah ke karantina/)).length).toBeGreaterThan(0);
    expect(screen.getByText(/stok 9 pcs/)).toBeInTheDocument();
  });
});

describe("Serah Terima Paket", () => {
  const queue = {
    view: "admin.outbounds.handover",
    flash: [],
    data: {
      outbounds: {
        data: [
          outbound(5, { tracking_number: "JX123456", marketplace: "TikTok Shop", is_order_cancelled: false, items_count: 1, items_sum_quantity: 2, resi_verified_at: "2026-12-15T08:00:00Z" }),
          outbound(6, { tracking_number: "JX999", is_order_cancelled: true, items_count: 1, items_sum_quantity: 4 }),
        ],
        meta: meta(2),
      },
      marketplaces: ["TikTok Shop"],
      handoverCount: 2,
    },
  };

  it("paket batal tidak bisa dicentang dan diberi petunjuk", async () => {
    mockApi({ "/admin/outbounds/handover": queue });
    renderPage(<HandoverPage />, { url: "/outbounds/handover" });
    expect(await screen.findByText("Kembalikan 4 unit ke rak, lalu hapus dokumen ini.")).toBeInTheDocument();
    expect(screen.getByLabelText("Pilih OUT-00006")).toBeDisabled();
    expect(screen.getByText("Pilih semua (1 paket)")).toBeInTheDocument();
  });

  it("paket batal bisa langsung dihapus dari antrean setelah barangnya dikembalikan", async () => {
    const { calls } = mockApi({
      "/admin/outbounds/handover": queue,
      "DELETE /admin/outbounds/6": { redirect: "/admin/orders", flash: { success: "Dokumen OUT-00006 berhasil dihapus." } },
    });
    const user = userEvent.setup();
    renderPage(<HandoverPage />, { url: "/outbounds/handover" });
    await user.click(await screen.findByRole("button", { name: "Sudah dikembalikan, hapus" }));
    await user.click(await screen.findByRole("button", { name: "Ya, hapus" }));
    await waitFor(() => expect(calls.some((c) => c.method === "DELETE" && c.path === "/admin/outbounds/6")).toBe(true));
    expect(currentLocation()).not.toContain("/orders");
  });

  it("scan resi mengirim paket dan melepasnya dari daftar", async () => {
    mockApi({
      "/admin/outbounds/handover": queue,
      "POST /admin/outbounds/handover/scan": {
        outbound: { id: 5, code: "OUT-00005", tracking_number: "JX123456", marketplace: "TikTok Shop", recipient: "Rina", units: 2 },
        shipped: true,
        message: "Dikirim · 2 unit",
        remaining: 1,
      },
    });
    const user = userEvent.setup();
    renderPage(<HandoverPage />, { url: "/outbounds/handover" });
    await user.type(await screen.findByLabelText("Nomor resi"), "JX123456{Enter}");
    expect(await screen.findByText("Dikirim · 2 unit")).toBeInTheDocument();
    expect(screen.getByText("Terkirim Sesi Ini")).toBeInTheDocument();
    expect(screen.queryByLabelText("Pilih OUT-00005")).not.toBeInTheDocument();
  });

  it("proses massal meminta konfirmasi lalu mengirim id terpilih", async () => {
    const { calls } = mockApi({
      "/admin/outbounds/handover": queue,
      "POST /admin/outbounds/handover": { redirect: "/admin/outbounds/handover", flash: { success: "1 paket dikirim." } },
    });
    const user = userEvent.setup();
    renderPage(<HandoverPage />, { url: "/outbounds/handover" });
    await user.click(await screen.findByLabelText("Pilih OUT-00005"));
    await user.click(screen.getByRole("button", { name: /Proses & Kirim/ }));
    await user.click(await screen.findByRole("button", { name: "Ya, proses" }));
    await waitFor(() => expect(calls.some((c) => c.method === "POST" && c.path === "/admin/outbounds/handover")).toBe(true));
    expect(calls.find((c) => c.method === "POST" && c.path === "/admin/outbounds/handover")?.body).toMatchObject({ ids: [5] });
  });

  it("tanpa izin kirim, panel scan dan tombol proses tidak tampil", async () => {
    mockApi({ "/admin/outbounds/handover": queue }, makeSession({}, ["outbounds.view"]));
    renderPage(<HandoverPage />, { url: "/outbounds/handover" });
    await screen.findByText("OUT-00005");
    await waitFor(() => expect(screen.queryByLabelText("Nomor resi")).not.toBeInTheDocument());
    expect(screen.queryByRole("button", { name: /Proses & Kirim/ })).not.toBeInTheDocument();
  });
});
