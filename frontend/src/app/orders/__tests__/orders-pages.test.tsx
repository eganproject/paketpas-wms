import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import OrdersPage from "../page";
import PackingListPage from "../packing-list/page";
import { json, makeSession, mockApi, renderPage } from "@/test/render";
import { currentLocation } from "@/test/navigation";
import { meta, order } from "./fixtures";

const ordersIndex = (extra: Record<string, unknown> = {}) => ({
  view: "admin.orders.index",
  flash: [],
  data: {
    orders: { data: [order(1), order(2, { tracking_number: "JX-BATAL", stage: "batal", is_cancelled: true, is_open: false })], meta: meta(2) },
    stage: "",
    onlyDuplicates: false,
    counts: { "belum-qc": 7, "serah-terima": 2, dikirim: 4, batal: 1 },
    duplicates: 0,
    planCounts: { "ready.siap": 3, "ready.menunggu": 1, "deadline.overdue": 0, "deadline.today": 2, "deadline.tomorrow": 0, "deadline.priority": 0 },
    explicitDate: false,
    unmatched: 0,
    unknownSkus: [],
    twins: [],
    marketplaces: ["TikTok Shop", "Shopee"],
    stores: ["Toko Satu"],
    couriers: ["JNE"],
    searchTerms: 0,
    ...extra,
  },
});

describe("Pesanan", () => {
  it("memberi tahu bila pesanan toko belum masuk otomatis dan ada yang menunggu pemetaan SKU", async () => {
    mockApi({ "/admin/orders": ordersIndex({ shopIntake: { sync_enabled: false, active_shops: 1, waiting_unmapped: 3 } }) });
    renderPage(<OrdersPage />, { url: "/orders" });
    expect(await screen.findByText("Pesanan Shopee/TikTok belum masuk otomatis")).toBeInTheDocument();
    expect(screen.getByText("3 pesanan toko menunggu pemetaan SKU")).toBeInTheDocument();
  });

  it("tidak menampilkan peringatan toko bila sinkron hidup dan semua terpetakan", async () => {
    mockApi({ "/admin/orders": ordersIndex({ shopIntake: { sync_enabled: true, active_shops: 2, waiting_unmapped: 0 } }) });
    renderPage(<OrdersPage />, { url: "/orders" });
    expect((await screen.findAllByText("JX00001")).length).toBeGreaterThan(0);
    expect(screen.queryByText("Pesanan Shopee/TikTok belum masuk otomatis")).not.toBeInTheDocument();
  });

  it("menampilkan chip tahap dengan jumlah dan baris pesanan", async () => {
    mockApi({ "/admin/orders": ordersIndex() });
    renderPage(<OrdersPage />, { url: "/orders" });
    expect((await screen.findAllByText("JX00001")).length).toBeGreaterThan(0);
    expect(screen.getAllByText("JX-BATAL").length).toBeGreaterThan(0);
    expect(screen.getByRole("heading", { name: "Pesanan" })).toBeInTheDocument();
    expect(screen.getAllByText("Siap dikemas").length).toBeGreaterThan(0);
  });

  it("menandai batal mengirim alasan dan menampilkan galat validasi", async () => {
    const { calls } = mockApi({
      "/admin/orders": ordersIndex(),
      "POST /admin/imports/orders/1/cancel": () => json(422, { message: "Data tidak valid.", errors: { cancellation_reason: ["Alasan wajib diisi."] } }),
    });
    const user = userEvent.setup();
    renderPage(<OrdersPage />, { url: "/orders" });
    await screen.findAllByText("JX00001");
    await user.click(screen.getAllByRole("button", { name: /Tandai batal/ })[0]);
    await user.type(screen.getByPlaceholderText("Alasan pembatalan…"), "Dobel");
    await user.click(screen.getByRole("button", { name: "Batalkan Pesanan" }));
    expect(await screen.findByText("Alasan wajib diisi.")).toBeInTheDocument();
    const post = calls.find((c) => c.method === "POST");
    expect(post?.path).toBe("/admin/imports/orders/1/cancel");
    expect((post?.body as Record<string, unknown>).cancellation_reason).toBe("Dobel");
  });

  it("tanpa izin membatalkan, tombol Tandai batal tidak tampil", async () => {
    mockApi({ "/admin/orders": ordersIndex() }, makeSession({}, ["imports.view"]));
    renderPage(<OrdersPage />, { url: "/orders" });
    await screen.findAllByText("JX00001");
    await waitFor(() => expect(screen.queryByRole("button", { name: /Tandai batal/ })).not.toBeInTheDocument());
  });
});

const packing = (type = "harian", extra: Record<string, unknown> = {}) => {
  const rows = [
    { product_id: 1, sku: "SKU-001", name: "Kaos", from_bundle: false, ordered: 4, scanned: 1, remaining: 3, orders: 2, open_orders: 2, open_resi: ["JX00001", "JX00002"], image_url: null, matched: true },
    { product_id: null, sku: "ASING", name: null, from_bundle: false, ordered: 1, scanned: 0, remaining: 1, orders: 1, open_orders: 1, open_resi: ["JX00003"], image_url: null, matched: false },
  ];
  return {
    view: "admin.orders.packing",
    flash: [],
    data: {
      list: { rows, totals: { orders: 3, orders_done: 0, orders_open: 3, skus: 2, ordered: 5, scanned: 1, remaining: 4, unmatched: 1 } },
      rows,
      show: "",
      mode: "sku",
      type,
      due: "",
      skuRows: { data: rows, meta: meta(2, 50) },
      resi: type === "unggahan" ? [] : { data: [order(1, { is_priority: true })], meta: meta(1, 50) },
      marketplaces: [],
      stores: [],
      couriers: ["JNE"],
      ...extra,
    },
  };
};

describe("Packing List", () => {
  it("menampilkan total, baris SKU, resi belum tuntas, dan unduhan dengan saringan", async () => {
    mockApi({ "/admin/orders/packing-list": packing() });
    const user = userEvent.setup();
    renderPage(<PackingListPage />, { url: "/orders/packing-list?batas=today" });
    expect((await screen.findAllByText("SKU-001")).length).toBeGreaterThan(0);
    expect(screen.getAllByText("SKU belum terdaftar").length).toBeGreaterThan(0);
    expect(screen.getByText("Daftar resi yang dikerjakan")).toBeInTheDocument();
    expect(screen.getByText("1 SKU belum terdaftar")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: /Unduh Excel/ })).toHaveAttribute("href", "/admin/orders/packing-list/excel?batas=today");
    await user.click(screen.getAllByRole("button", { name: "Lihat 2 resi belum tuntas" })[0]);
    expect(screen.getAllByText("JX00001, JX00002").length).toBeGreaterThan(0);
  });

  it("mengganti jenis membuang saringan yang tidak dibawa", async () => {
    mockApi({ "/admin/orders/packing-list": packing() });
    const user = userEvent.setup();
    renderPage(<PackingListPage />, { url: "/orders/packing-list?batas=today&courier=JNE&search=kaos" });
    await screen.findAllByText("SKU-001");
    await user.click(screen.getByRole("radio", { name: "Keseluruhan (belum diproses)" }));
    await waitFor(() => expect(currentLocation()).toBe("/orders/packing-list?courier=JNE&jenis=semua"));
  });

  it("jenis per tanggal masuk tidak menampilkan daftar resi", async () => {
    mockApi({ "/admin/orders/packing-list": packing("unggahan") });
    renderPage(<PackingListPage />, { url: "/orders/packing-list?jenis=unggahan" });
    await screen.findAllByText("SKU-001");
    expect(screen.queryByText(/Daftar resi/)).not.toBeInTheDocument();
  });
});
