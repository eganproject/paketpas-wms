import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import StudioPage from "../studio/page";
import BatchPage from "../studio/batches/detail/page";
import SettlementsPage from "../settlements/page";
import { makeSession, mockApi, renderPage } from "@/test/render";

const meta = (total: number) => ({ current_page: 1, last_page: 1, per_page: 20, total, from: total ? 1 : null, to: total || null });

const accounts = [
  { id: 1, name: "Toko Alfa", channel: "shopee", channel_label: "Shopee", usable: true, supported: true, listings: 4 },
  { id: 2, name: "Toko Beta", channel: "tiktok_shop", channel_label: "TikTok Shop", usable: true, supported: true, listings: 0 },
];

const batch = {
  id: 5,
  mode: "create",
  mode_label: "Salin / terbitkan",
  source_type: "paketpas",
  status: "done",
  status_label: "Selesai",
  total: 3,
  succeeded: 2,
  failed: 1,
  skipped: 0,
  created_at: "2026-12-17T08:00:00+07:00",
  started_at: null,
  finished_at: null,
  target_account: { id: 2, name: "Toko Beta", channel: "tiktok_shop" },
  source_account: null,
  creator: { id: 1, name: "Admin Gudang" },
};

const index = {
  view: "admin.channels.studio",
  flash: [],
  data: {
    batches: { data: [batch], meta: meta(1) },
    accounts,
    stats: { running: 0, published: 7, failed_30d: 1, success_30d: 12 },
    statusLabels: { queued: "Antre", running: "Berjalan", done: "Selesai" },
    maxItems: 200,
    prepareChunk: 10,
    canPublish: true,
  },
};

const sources = {
  view: "admin.channels.studio-sources",
  flash: [],
  data: {
    sources: {
      data: [
        { ref: "group:3", title: "Kaos Polos", sku: null, category: "Kaos", variant_count: 2, image_url: null, min_price: "50000", max_price: "55000", has_weight: true, published_to: [] },
      ],
      meta: meta(1),
    },
  },
};

const prepared = {
  view: "admin.channels.studio-prepare",
  flash: [],
  data: {
    rows: [
      {
        ref: "group:3",
        target_account_id: 2,
        title: "Kaos Polos",
        description: "Kaos katun",
        image_url: null,
        image_count: 1,
        category_key: "paketpas:kaos",
        category_label: "Kaos",
        category_name: "Fashion > Kaos",
        variant_count: 2,
        tiers: ["Ukuran"],
        skus: [],
        price_min: 50000,
        price_max: 55000,
        stock_total: 8,
        weight_grams: 200,
        dimensions: null,
        issues: [{ level: "warning", message: "HPP belum diisi." }],
        ok: true,
      },
    ],
    categories: [
      {
        source_key: "paketpas:kaos",
        source_label: "Kaos",
        channel: "tiktok_shop",
        account_id: 2,
        count: 1,
        same_channel: false,
        map: { target_category_id: "101", target_category_name: "Fashion > Kaos", attributes: [] },
      },
    ],
    waiting: [],
  },
};

describe("halaman Salin & Terbitkan Produk", () => {
  it("memilih produk, memeriksa, lalu menerbitkan ke toko tujuan", async () => {
    const { calls } = mockApi({
      "/admin/channels/studio": index,
      "/admin/channels/studio/sources": sources,
      "POST /admin/channels/studio/prepare": prepared,
      "POST /admin/channels/studio/batches": { redirect: "/admin/channels/studio?tab=riwayat", flash: { success: "Masuk antrean." } },
    });
    const user = userEvent.setup();
    renderPage(<StudioPage />, { url: "/channels/studio" });

    await user.click(await screen.findByLabelText("Pilih Kaos Polos"));
    await user.click(screen.getByRole("button", { name: /Toko Beta/ }));
    await user.click(screen.getByRole("button", { name: /Periksa sebelum terbit/ }));

    expect(await screen.findByText("Fashion > Kaos", { selector: "span" })).toBeInTheDocument();
    expect(screen.getByText(/HPP belum diisi/)).toBeInTheDocument();
    const prepare = calls.find((c) => c.path === "/admin/channels/studio/prepare");
    expect(prepare?.body).toMatchObject({ source: "paketpas", targets: [2], refs: ["group:3"] });

    await user.click(screen.getByRole("button", { name: /Terbitkan 1 produk/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "POST" && c.path === "/admin/channels/studio/batches")).toBe(true));
    expect(calls.find((c) => c.path === "/admin/channels/studio/batches")?.body).toMatchObject({ refs: ["group:3"], targets: [2] });
  });

  it("tab riwayat menampilkan kemajuan kiriman", async () => {
    mockApi({ "/admin/channels/studio": index });
    renderPage(<StudioPage />, { url: "/channels/studio?tab=riwayat" });
    expect((await screen.findAllByText("Salin / terbitkan #5")).length).toBeGreaterThan(0);
    expect(screen.getAllByText(/1 gagal/).length).toBeGreaterThan(0);
  });

  it("tanpa izin terbit, tab salin disembunyikan", async () => {
    mockApi({ "/admin/channels/studio": { ...index, data: { ...index.data, canPublish: false } } }, makeSession({}, ["listing-studio.view"]));
    renderPage(<StudioPage />, { url: "/channels/studio" });
    expect((await screen.findAllByText("Salin / terbitkan #5")).length).toBeGreaterThan(0);
    expect(screen.queryByRole("tab", { name: "Salin & terbitkan" })).not.toBeInTheDocument();
  });

  it("detail kiriman bisa mengulang produk yang gagal", async () => {
    const { calls } = mockApi({
      "/admin/channels/studio/batches/5": {
        view: "admin.channels.studio-batch",
        flash: [],
        data: {
          batch,
          items: { data: [{ id: 1, source_ref: "group:3", source_label: "Kaos Polos", status: "failed", message: "Kategori wajib diisi.", target_external_product_id: null, attempts: 1, processed_at: null }], meta: meta(1) },
          statusLabels: { pending: "Menunggu", failed: "Gagal", success: "Berhasil" },
          canPublish: true,
        },
      },
      "POST /admin/channels/studio/batches/5/retry": { redirect: "/admin/channels/studio/batches/5", flash: { success: "Diulang." } },
    });
    const user = userEvent.setup();
    renderPage(<BatchPage />, { url: "/channels/studio/batches/detail?id=5" });
    expect((await screen.findAllByText("Kategori wajib diisi.")).length).toBeGreaterThan(0);
    await user.click(screen.getByRole("button", { name: /Ulangi 1 yang gagal/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "POST" && c.path.endsWith("/retry"))).toBe(true));
  });
});

describe("halaman Rekonsiliasi Dana", () => {
  const order = {
    id: 9,
    channel_account_id: 1,
    external_order_id: "ORD-9",
    status: "COMPLETED",
    ordered_at: "2026-11-01T10:00:00+07:00",
    total_amount: "100000",
    settlement_amount: "90000",
    payout_amount: "85000",
    payout_released_at: "2026-11-10T00:00:00+07:00",
    recon_state: "difference",
    recon_note: null,
    recon_resolved_at: null,
    account: { id: 1, name: "Toko Alfa", channel: "shopee" },
  };
  const data = {
    view: "admin.channels.settlements",
    flash: [],
    data: {
      orders: { data: [order], meta: meta(1) },
      summary: {
        states: { late: { count: 0, expected: 0, paid: 0 }, difference: { count: 1, expected: 90000, paid: 85000 }, unexpected: { count: 0, expected: 0, paid: 0 }, waiting: { count: 0, expected: 0, paid: 0 }, matched: { count: 0, expected: 0, paid: 0 }, resolved: { count: 0, expected: 0, paid: 0 } },
        totals: { orders: 1, paid: 85000, unpaid: 0, late: 0, difference: -5000, problems: 1 },
        by_account: [],
      },
      stateLabels: { late: "Terlambat cair", difference: "Ada selisih", unexpected: "Cair di pesanan batal/retur", waiting: "Menunggu cair", matched: "Cocok", resolved: "Sudah diperiksa" },
      accounts: [{ id: 1, name: "Toko Alfa", channel: "shopee", payouts_synced_until: null }],
      orphans: 2,
      from: "2026-10-18",
      to: "2026-12-17",
      lateDays: 14,
      canUpdate: true,
    },
  };

  it("menampilkan selisih dan menandai pesanan sudah diperiksa", async () => {
    const { calls } = mockApi({
      "/admin/channels/settlements": data,
      "PUT /admin/channels/settlements/9": { redirect: "/admin/channels/settlements", flash: { success: "Ditandai." } },
    });
    const user = userEvent.setup();
    renderPage(<SettlementsPage />, { url: "/channels/settlements?state=problems" });
    expect((await screen.findAllByText("ORD-9")).length).toBeGreaterThan(0);
    expect(calls.find((c) => c.path === "/admin/channels/settlements")?.search.get("state")).toBe("problems");
    expect(screen.getByText(/2 pencairan belum cocok/)).toBeInTheDocument();
    await user.click(screen.getAllByRole("button", { name: "Tandai diperiksa" })[0]);
    await user.type(screen.getByPlaceholderText(/potongan ongkir/), "Sudah dicek");
    await user.click(screen.getByRole("button", { name: "Simpan" }));
    await waitFor(() => expect(calls.some((c) => c.method === "PUT")).toBe(true));
    expect(calls.find((c) => c.method === "PUT")?.body).toMatchObject({ resolved: true, note: "Sudah dicek" });
  });
});
