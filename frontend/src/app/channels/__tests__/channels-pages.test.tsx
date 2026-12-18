import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import ChannelsPage from "../page";
import ListingsPage from "../listings/page";
import PricesPage from "../prices/page";
import AllocationsPage from "../allocations/page";
import ProfitPage from "../profit/page";
import ReturnsPage from "../returns/page";
import LogsPage from "../logs/page";
import { currentLocation } from "@/test/navigation";
import { makeSession, mockApi, renderPage } from "@/test/render";

const meta = (total: number) => ({ current_page: 1, last_page: 1, per_page: 50, total, from: total ? 1 : null, to: total || null });
const ok = { redirect: "/admin/channels", flash: { success: "Disimpan." } };

const account = {
  id: 1,
  name: "Toko Alfa",
  channel: "shopee",
  marketplace: "shopee",
  channel_label: "Shopee",
  environment: "production",
  environment_label: "Produksi",
  external_shop_id: "SHOP-A",
  region: "ID",
  status: "active",
  status_label: "Terhubung",
  status_tone: "success",
  is_active: true,
  order_sync_enabled: true,
  stock_push_enabled: false,
  price_push_enabled: false,
  last_error: "Batas panggilan",
  listings_count: 4,
  mapped_count: 3,
  pending_returns_count: 1,
  stock_allocation_mode: null,
  stock_allocation_value: null,
  allocation_label: "Ikut sisa",
};

describe("halaman Toko Marketplace", () => {
  it("menampilkan toko, tautan hubungkan, dan form pengaturan", async () => {
    mockApi({ "/admin/channels": { view: "admin.channels.index", flash: [], data: { accounts: [account], lastRuns: [], syncEnabled: true } } });
    renderPage(<ChannelsPage />, { url: "/channels" });
    expect((await screen.findAllByText("Toko Alfa")).length).toBeGreaterThan(0);
    expect(screen.getByText("Batas panggilan")).toBeInTheDocument();
    const connect = screen.getAllByRole("link").filter((a) => a.getAttribute("href")?.includes("/admin/channels/shopee/connect"));
    expect(connect.length).toBe(1);
    expect(screen.getByRole("button", { name: /Simpan pengaturan/ })).toBeInTheDocument();
  });

  it("tanpa izin, tombol hubungkan dan pengaturan disembunyikan", async () => {
    mockApi({ "/admin/channels": { view: "admin.channels.index", flash: [], data: { accounts: [account], lastRuns: [], syncEnabled: false } } }, makeSession({}, ["channels.view"]));
    renderPage(<ChannelsPage />, { url: "/channels" });
    await screen.findAllByText("Toko Alfa");
    expect(screen.queryByRole("button", { name: /Simpan pengaturan/ })).not.toBeInTheDocument();
    expect(screen.getAllByRole("link").some((a) => a.getAttribute("href")?.includes("/connect"))).toBe(false);
    expect(screen.getByText(/Sinkron otomatis belum dinyalakan/)).toBeInTheDocument();
  });

  it("menyalakan kirim stok mengirim PUT dengan konfirmasi", async () => {
    const { calls } = mockApi({
      "/admin/channels": { view: "admin.channels.index", flash: [], data: { accounts: [account], lastRuns: [], syncEnabled: true } },
      "PUT /admin/channels/1": ok,
    });
    const user = userEvent.setup();
    renderPage(<ChannelsPage />, { url: "/channels" });
    await user.click(await screen.findByLabelText(/Kirim stok ke toko/i));
    await user.click(screen.getByLabelText(/Saya sudah mematikan kirim stok/));
    await user.click(screen.getByRole("button", { name: /Simpan pengaturan/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "PUT")).toBe(true));
    expect(calls.find((c) => c.method === "PUT")?.body).toMatchObject({ stock_push_enabled: true, confirm_single_writer: true });
  });
});

const listing = {
  id: 7,
  channel_account_id: 1,
  external_product_id: "P1",
  external_variant_id: "V1",
  external_sku: "KAOS-M",
  title: "Kaos Polos",
  variant_name: "M",
  product_id: null,
  match_type: null,
  channel_price: "65000",
  channel_stock: 3,
  removed_at: null,
  account: { id: 1, name: "Toko Alfa", channel: "shopee" },
  product: null,
};

describe("halaman Pemetaan Listing", () => {
  const index = { view: "admin.channels.listings", flash: [], data: { listings: { data: [listing], meta: meta(1) }, accounts: [account], stats: { total: 1, unmapped: 1, manual: 0 } } };

  it("filter terkirim dan baris membuka panel", async () => {
    const { calls } = mockApi({ "/admin/channels/listings": index });
    const user = userEvent.setup();
    renderPage(<ListingsPage />, { url: "/channels/listings?status=unmapped&account=1" });
    const rows = await screen.findAllByText("Kaos Polos");
    const get = calls.find((c) => c.path === "/admin/channels/listings");
    expect(get?.search.get("status")).toBe("unmapped");
    expect(get?.search.get("account")).toBe("1");
    await user.click(rows[0]);
    expect(currentLocation()).toContain("buka=7");
    expect(await screen.findByRole("dialog")).toBeInTheDocument();
  });

  it("tab SKU Paketpas → toko menampilkan SKU yang belum ada di toko", async () => {
    const missing = {
      view: "admin.channels.listings-missing",
      flash: [],
      data: {
        products: { data: [{ id: 3, sku: "KAOS-HIJAU-L", name: "Kaos Hijau", type: "single", stock: 4, missing_accounts: [{ id: 1, name: "Toko Alfa", channel: "shopee" }] }], meta: meta(1) },
        accounts: [account],
        checked_accounts: 1,
        unread_accounts: [{ id: 2, name: "Toko Beta", channel: "tiktok" }],
        stats: { active_products: 10, missing: 1 },
      },
    };
    const { calls } = mockApi({ "/admin/channels/listings/missing": missing });
    renderPage(<ListingsPage />, { url: "/channels/listings?tab=belum-di-toko&account=1" });
    expect((await screen.findAllByText("KAOS-HIJAU-L")).length).toBeGreaterThan(0);
    expect(screen.getByText(/Toko Beta belum pernah ditarik/)).toBeInTheDocument();
    expect(calls.find((c) => c.path === "/admin/channels/listings/missing")?.search.get("account")).toBe("1");
    expect(calls.some((c) => c.path === "/admin/channels/listings")).toBe(false);
  });

  it("memasangkan SKU mengirim PUT", async () => {
    const { calls } = mockApi({ "/admin/channels/listings": index, "PUT /admin/channels/listings/7": ok });
    const user = userEvent.setup();
    renderPage(<ListingsPage />, { url: "/channels/listings" });
    const inputs = await screen.findAllByLabelText(/SKU internal untuk Kaos Polos/);
    await user.type(inputs[0], "KAOS-1{Enter}");
    await waitFor(() => expect(calls.some((c) => c.method === "PUT")).toBe(true));
    expect(calls.find((c) => c.method === "PUT")?.body).toEqual({ sku: "KAOS-1" });
  });
});

const pricesData = (canViewCost: boolean) => ({
  accounts: [account],
  account,
  defaultRule: { id: 3, scope_key: "default", markup_percent: "10", markup_amount: "0", rounding_step: 500, rounding_mode: "up", ...(canViewCost ? { min_margin_percent: "15" } : {}) },
  channelRule: null,
  accountRule: null,
  canViewCost,
  canUpdate: true,
  syncEnabled: true,
  supportsPush: true,
  products: { data: [{ id: 9, sku: "KAOS-1", name: "Kaos", base_price: "65000.00" }], meta: meta(1) },
  quotes: { 9: { status: "ok", price: 71500, source_label: "aturan bawaan", message: null, sendable: true, pending: true, ...(canViewCost ? { cost: 43210, floor: 49691 } : {}) } },
  overrides: [],
  listingsByProduct: { 9: [{ id: 7, product_id: 9, title: "Kaos Polos", variant_name: "M", channel_price: "65000", price_pushed: null }] },
  preview: [{ id: 7, product_id: 9, title: "Kaos Polos", variant_name: "M", channel_price: "65000", price_pushed: null }],
  stats: { products: 1, send: 1, held: 0, unpriced: 0 },
  changes: [{ id: 1, field: "base_price", field_label: "Harga dasar", old_value: "60000", new_value: "65000", scope_key: "default", created_at: "2026-12-01T10:00:00+07:00", user: { id: 1, name: "Admin" }, product: { id: 9, sku: "KAOS-1" } }],
});

describe("halaman Harga per Toko", () => {
  it("menampilkan harga, pratinjau, riwayat, dan HPP bagi yang berizin", async () => {
    mockApi({ "/admin/channels/prices": { view: "admin.channels.prices", flash: [], data: pricesData(true) } });
    renderPage(<PricesPage />, { url: "/channels/prices" });
    expect((await screen.findAllByText("Rp 71.500")).length).toBeGreaterThan(0);
    expect(screen.getAllByText("Rp 43.210").length).toBeGreaterThan(0);
    expect(screen.getAllByText("Rp 49.691").length).toBeGreaterThan(0);
    expect(screen.getAllByText("Akan dikirim", { selector: "span" }).length).toBeGreaterThan(0);
    expect(screen.getByText(/Pratinjau kiriman berikutnya \(1 listing\)/)).toBeInTheDocument();
    expect(screen.getByText(/\(bawaan\)/)).toBeInTheDocument();
  });

  it("tanpa izin HPP, kolom HPP dan batas bawah tidak tampil", async () => {
    mockApi({ "/admin/channels/prices": { view: "admin.channels.prices", flash: [], data: pricesData(false) } });
    renderPage(<PricesPage />, { url: "/channels/prices" });
    await screen.findAllByText("Rp 71.500");
    expect(screen.queryByText("HPP")).not.toBeInTheDocument();
    expect(screen.queryByText("Batas bawah")).not.toBeInTheDocument();
    expect(screen.getByText(/hanya terlihat dengan izin HPP/)).toBeInTheDocument();
  });

  it("simpan harga dasar dan aturan mengirim body yang benar", async () => {
    const { calls } = mockApi({
      "/admin/channels/prices": { view: "admin.channels.prices", flash: [], data: pricesData(false) },
      "PUT /admin/channels/prices/base": ok,
      "PUT /admin/channels/prices/rules": ok,
    });
    const user = userEvent.setup();
    renderPage(<PricesPage />, { url: "/channels/prices" });
    const base = (await screen.findAllByLabelText("Harga dasar KAOS-1"))[0];
    await user.clear(base);
    await user.type(base, "70000");
    await user.click(screen.getByRole("button", { name: /Simpan harga dasar/ }));
    await waitFor(() => expect(calls.some((c) => c.path === "/admin/channels/prices/base")).toBe(true));
    expect(calls.find((c) => c.path === "/admin/channels/prices/base")?.body).toEqual({ account: 1, base: { 9: "70000" } });

    const rule = document.querySelector('[data-rule="default"]') as HTMLElement;
    await user.click(within(rule).getByRole("button", { name: /Simpan Aturan/ }));
    await waitFor(() => expect(calls.some((c) => c.path === "/admin/channels/prices/rules")).toBe(true));
    const body = calls.find((c) => c.path === "/admin/channels/prices/rules")?.body as Record<string, unknown>;
    expect(body).toMatchObject({ scope: "default", account: 1, markup_percent: "10", rounding_step: "500" });
    expect(body).not.toHaveProperty("min_margin_percent");
  });
});

describe("halaman Alokasi Stok", () => {
  const data = {
    accounts: [account],
    participants: [account],
    remainder: "shared",
    remainderLabels: { shared: "Dipakai bersama", split: "Dibagi rata", hold: "Ditahan" },
    overrides: [{ id: 5, channel_account_id: 1, product_id: 9, mode: "fixed", value: 3, description: "Tetap 3 unit", product: { id: 9, sku: "KAOS-1", name: "Kaos" }, account: { id: 1, name: "Toko Alfa" } }],
    preview: { available: 10, shares: { 1: 10 } },
    previewProduct: { id: 9, sku: "KAOS-1", name: "Kaos" },
    canUpdate: true,
  };

  it("menampilkan jatah, pratinjau, dan menyimpan aturan sisa", async () => {
    const { calls } = mockApi({
      "/admin/channels/allocations": { view: "admin.channels.allocations", flash: [], data },
      "PUT /admin/channels/allocations/remainder": ok,
    });
    const user = userEvent.setup();
    renderPage(<AllocationsPage />, { url: "/channels/allocations?sku=KAOS-1" });
    expect((await screen.findAllByText("Tetap 3 unit")).length).toBeGreaterThan(0);
    expect(calls.find((c) => c.path === "/admin/channels/allocations")?.search.get("sku")).toBe("KAOS-1");
    expect(document.querySelector("[data-preview-available]")?.textContent).toBe("10");
    await user.click(screen.getByLabelText("Ditahan"));
    const remainder = document.querySelector("[data-allocation-remainder]") as HTMLElement;
    await user.click(within(remainder).getByRole("button", { name: /Simpan/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "PUT")).toBe(true));
    expect(calls.find((c) => c.method === "PUT")?.body).toEqual({ remainder: "hold" });
  });

  it("tanpa izin ubah hanya menampilkan keterangan", async () => {
    mockApi({ "/admin/channels/allocations": { view: "admin.channels.allocations", flash: [], data: { ...data, canUpdate: false } } }, makeSession({}, ["channels.view"]));
    renderPage(<AllocationsPage />, { url: "/channels/allocations" });
    expect((await screen.findAllByText("Ikut sisa")).length).toBeGreaterThan(0);
    expect(screen.queryByRole("button", { name: /Tambah/ })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Hapus/ })).not.toBeInTheDocument();
  });
});

describe("halaman Laba per Pesanan", () => {
  const row = { revenue: 130000, fee: 6500, shipping: 0, voucher: 0, other: 2500, source: "estimate", fee_estimated: true, missing_cost: false, settlement: null, payout: null, received: null };
  const sku = { key: "p1", product_id: 1, sku: "KAOS-RUGI", name: "Kaos", mapped: true, orders: 1, units: 1, revenue: 130000, fee: 6500, shipping: 0, voucher: 0, other: 2500, missing_cost_units: 0 };
  const order = { id: 11, channel_account_id: 1, external_order_id: "PESANAN-A", ordered_at: "2026-12-10T09:00:00+07:00", account: { id: 1, name: "Toko Alfa" } };
  const index = (canViewCost: boolean) => ({
    orders: { data: [order], meta: meta(1) },
    rows: { 11: canViewCost ? { ...row, cost: 86420, profit: 34580 } : row },
    total: { orders: 1, revenue: 130000, fee: 6500, shipping: 0, voucher: 0, other: 2500, missing_cost: 0, estimated: 1, paid_out: 0, ...(canViewCost ? { cost: 86420, profit: 34580, loss_orders: 0 } : {}) },
    byAccount: [{ id: 1, name: "Toko Alfa", orders: 1, revenue: 130000, fee: 6500, shipping: 0, voucher: 0, other: 2500, missing_cost: 0, estimated: 1, paid_out: 0 }],
    bySku: [canViewCost ? { ...sku, cost: 140000, profit: -19000, margin: -14.6, profit_per_unit: -19000, loss_orders: 1 } : sku],
    skuCount: 1,
    lossSkuCount: canViewCost ? 1 : null,
    laba: null,
    labaFilters: { rugi: "Rugi", untung: "Untung", tanpa_hpp: "HPP kosong" },
    accounts: [{ id: 1, name: "Toko Alfa" }],
    from: "2026-11-16T00:00:00+07:00",
    to: "2026-12-15T23:59:59+07:00",
    accountId: null,
    canViewCost,
    sourceLabels: { marketplace: "Data marketplace", manual: "Isian manual", estimate: "Perkiraan" },
  });

  it("laba tampil bagi yang berizin dan panel detail menyimpan isian manual", async () => {
    const { calls } = mockApi({
      "/admin/channels/profit": { view: "admin.channels.profit", flash: [], data: index(true) },
      "/admin/channels/profit/11": {
        view: "admin.channels.profit-show",
        flash: [],
        data: { order: { ...order, items: [] }, row: { ...row, cost: 86420, profit: 34580 }, canViewCost: true, canUpdate: true, sourceLabels: index(true).sourceLabels, manual: { fee: null, shipping: null, voucher: null, other: "2500.00", note: "Bubble wrap" } },
      },
      "PUT /admin/channels/profit/11": { redirect: "/admin/channels/profit/11", flash: { success: "Biaya pesanan disimpan." } },
    });
    const user = userEvent.setup();
    renderPage(<ProfitPage />, { url: "/channels/profit" });
    expect((await screen.findAllByText("Laba")).length).toBeGreaterThan(0);
    expect(calls.find((c) => c.path === "/admin/channels/profit")).toBeTruthy();
    await user.click(screen.getAllByText("PESANAN-A")[0]);
    expect(currentLocation()).toContain("buka=11");
    const dialog = await screen.findByRole("dialog");
    expect(await within(dialog).findByDisplayValue("Bubble wrap")).toBeInTheDocument();
    expect(within(dialog).getByDisplayValue("2.500")).toBeInTheDocument();
    await user.click(within(dialog).getByRole("button", { name: /Simpan/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "PUT")).toBe(true));
    expect(calls.find((c) => c.method === "PUT")?.body).toEqual({ manual_fee_amount: "", manual_shipping_cost: "", manual_voucher_amount: "", manual_other_cost: "2500", manual_note: "Bubble wrap" });
  });

  it("tanpa izin HPP, laba tidak tampil", async () => {
    mockApi({ "/admin/channels/profit": { view: "admin.channels.profit", flash: [], data: index(false) } });
    renderPage(<ProfitPage />, { url: "/channels/profit?account=1" });
    await screen.findAllByText("PESANAN-A");
    expect(screen.queryByText("Laba")).not.toBeInTheDocument();
    expect(screen.queryByText("HPP")).not.toBeInTheDocument();
    expect(screen.queryByRole("radiogroup", { name: "Laba" })).not.toBeInTheDocument();
  });

  it("tab Per SKU menandai SKU rugi dan saringan Rugi mengubah alamat", async () => {
    const { calls } = mockApi({ "/admin/channels/profit": { view: "admin.channels.profit", flash: [], data: index(true) } });
    const user = userEvent.setup();
    renderPage(<ProfitPage />, { url: "/channels/profit?tab=sku" });
    const table = (await screen.findAllByText("KAOS-RUGI"))[0].closest("[data-profit-by-sku]") as HTMLElement;
    expect(table.querySelector(".text-red-600")?.textContent).toContain("19.000");
    await user.click(screen.getByRole("tab", { name: "Per pesanan" }));
    await user.click(await screen.findByRole("radio", { name: /Rugi/ }));
    await waitFor(() => expect(currentLocation()).toContain("laba=rugi"));
    expect(calls.some((c) => c.search.get("laba") === "rugi")).toBe(true);
  });
});

describe("halaman Retur dari Toko", () => {
  const data = {
    returns: {
      data: [
        {
          id: 4,
          channel_account_id: 1,
          external_return_id: "RET-1",
          external_order_id: "PESANAN-A",
          status: "REQUESTED",
          reason: "damaged",
          reason_label: "Barang rusak",
          tracking_number: null,
          link_status: "needs_mapping",
          link_label: "Perlu pemetaan SKU",
          link_note: "SKU KAOS-M belum dipetakan",
          item_quantity: 3,
          external_created_at: "2026-12-10T09:00:00+07:00",
          account: { id: 1, name: "Toko Alfa" },
          return_receipt: null,
        },
      ],
      meta: meta(1),
    },
    accounts: [account],
    counts: { needs_mapping: 1 },
    linkLabels: { waiting: "Menunggu", needs_mapping: "Perlu pemetaan SKU", linked: "Dokumen disiapkan" },
  };

  it("menampilkan retur, tautan pemetaan, dan tombol coba lagi", async () => {
    const { calls } = mockApi({ "/admin/channels/returns": { view: "admin.channels.returns", flash: [], data }, "POST /admin/channels/returns/retry": ok });
    const user = userEvent.setup();
    renderPage(<ReturnsPage />, { url: "/channels/returns?link=needs_mapping" });
    expect((await screen.findAllByText("RET-1")).length).toBeGreaterThan(0);
    expect(calls.find((c) => c.path === "/admin/channels/returns")?.search.get("link")).toBe("needs_mapping");
    expect(screen.getAllByRole("link", { name: "Buka pemetaan SKU" })[0]).toHaveAttribute("href", expect.stringContaining("/channels/listings?account=1&status=unmapped"));
    await user.click(screen.getByRole("button", { name: /Siapkan dokumen yang tertunda/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "POST")).toBe(true));
  });

  it("tanpa izin returns.create, tombol coba lagi tidak tampil", async () => {
    mockApi({ "/admin/channels/returns": { view: "admin.channels.returns", flash: [], data } }, makeSession({}, ["channels.view", "channels.map"]));
    renderPage(<ReturnsPage />, { url: "/channels/returns" });
    await screen.findAllByText("RET-1");
    expect(screen.queryByRole("button", { name: /Siapkan dokumen/ })).not.toBeInTheDocument();
  });
});

describe("halaman Riwayat Sinkron", () => {
  it("menampilkan galat toko, riwayat, dan mengirim saringan", async () => {
    const { calls } = mockApi({
      "/admin/channels/logs": {
        view: "admin.channels.logs",
        flash: [],
        data: {
          runs: {
            data: [{ id: 1, channel_account_id: 1, operation: "orders_pull", operation_label: "Tarik pesanan", trigger: "webhook", trigger_label: "notifikasi toko", status: "failed", status_label: "Gagal", items_count: 0, summary: null, error: "Galat Alfa", started_at: "2026-12-10T09:00:00+07:00", account: { id: 1, name: "Toko Alfa" } }],
            meta: meta(1),
          },
          failedWebhooks: [{ id: 2, event_type: "order_status", external_order_id: "PESANAN-A", attempts: 3, error: "Galat push", created_at: "2026-12-10T09:00:00+07:00", account: { id: 1, name: "Toko Alfa" } }],
          accounts: [account],
          operations: ["orders_pull"],
          labels: { operations: { orders_pull: "Tarik pesanan" }, statuses: { failed: "Gagal" } },
        },
      },
    });
    renderPage(<LogsPage />, { url: "/channels/logs?status=problem&operation=orders_pull" });
    expect((await screen.findAllByText("Galat Alfa")).length).toBeGreaterThan(0);
    expect(screen.getByText("Batas panggilan")).toBeInTheDocument();
    expect(screen.getAllByText("Galat push").length).toBeGreaterThan(0);
    const get = calls.find((c) => c.path === "/admin/channels/logs");
    expect(get?.search.get("status")).toBe("problem");
    expect(get?.search.get("operation")).toBe("orders_pull");
  });
});
