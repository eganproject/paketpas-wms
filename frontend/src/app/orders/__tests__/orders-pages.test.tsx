import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import OrdersPage from "../page";
import PackingListPage from "../packing-list/page";
import OrderPriorityPage from "../priority/page";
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
    planCounts: { "ready.siap": 3, "ready.menunggu": 1, "deadline.overdue": 0, "deadline.today": 2, "deadline.tomorrow": 0, "deadline.priority": 0, "deadline.missing": 1, "deadline.mismatch": 0 },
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
      import: null,
      type,
      due: "",
      skuRows: { data: rows, meta: meta(2, 50) },
      resi: type === "unggahan" ? [] : { data: [order(1, { is_priority: true })], meta: meta(1, 50) },
      imports: [{ id: 1, filename: "tiktok.xlsx", created_at: "2026-12-15T02:00:00Z", order_count: 3 }],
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

  it("jenis per unggahan menampilkan pilihan batch dan tidak menampilkan daftar resi", async () => {
    mockApi({ "/admin/orders/packing-list": packing("unggahan") });
    renderPage(<PackingListPage />, { url: "/orders/packing-list?jenis=unggahan" });
    await screen.findAllByText("SKU-001");
    expect(screen.getByRole("combobox", { name: /Batch import/ })).toBeInTheDocument();
    expect(screen.queryByText(/Daftar resi/)).not.toBeInTheDocument();
  });
});

describe("Harus Dikirim Menurut TikTok", () => {
  const page = { view: "admin.orders.priority", flash: [], data: { result: null, openLocked: 4, openMismatch: 1 } };
  const result = {
    filename: "prioritas.xlsx",
    import_id: 9,
    imported: 2,
    marked: 5,
    deadline: "15 Des 2026",
    mismatch: [{ tracking: "JX-BEDA", order: "ORD-7", skus: "SKU-001 × 1", paid: "14 Des 10:00", note: "Hitungan sistem: 20 Des 2026 10:00 (PO 7 hari)" }],
    mismatch_count: 3,
    closed: [],
    closed_count: 0,
    absent: ["5770001"],
    absent_count: 1,
  };

  it("mengunggah berkas lalu menampilkan hasil dari flash", async () => {
    const { calls } = mockApi({
      "/admin/orders/priority": page,
      "POST /admin/orders/priority": { redirect: "/admin/orders/priority", flash: { priority_result: result } },
    });
    const user = userEvent.setup();
    const { container } = renderPage(<OrderPriorityPage />, { url: "/orders/priority" });
    expect(await screen.findByText("resi dikunci menurut TikTok", { exact: false })).toBeInTheDocument();
    const input = container.querySelector('input[type="file"]') as HTMLInputElement;
    await user.upload(input, new File(["x"], "prioritas.xlsx"));
    await user.click(screen.getByRole("button", { name: /Kunci batas kirim ke hari ini/ }));
    expect((await screen.findAllByText("JX-BEDA")).length).toBeGreaterThan(0);
    expect(screen.getAllByText(/dan 2 resi lainnya/).length).toBeGreaterThan(0);
    expect(screen.getByText("1 pesanan belum punya resi")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: /Resi baru diimport/ })).toHaveAttribute("href", "/imports/detail?id=9");
    expect(calls.some((c) => c.method === "POST" && c.path === "/admin/orders/priority" && c.body instanceof FormData)).toBe(true);
  });

  it("galat berkas tampil di bawah kotak unggah", async () => {
    mockApi({
      "/admin/orders/priority": page,
      "POST /admin/orders/priority": () => json(422, { message: "Data tidak valid.", errors: { file: ["Ukuran berkas melebihi 20 MB."] } }),
    });
    const user = userEvent.setup();
    const { container } = renderPage(<OrderPriorityPage />, { url: "/orders/priority" });
    await screen.findByText("resi dikunci menurut TikTok", { exact: false });
    await user.upload(container.querySelector('input[type="file"]') as HTMLInputElement, new File(["x"], "besar.xlsx"));
    await user.click(screen.getByRole("button", { name: /Kunci batas kirim ke hari ini/ }));
    expect(await screen.findByRole("alert")).toHaveTextContent("Ukuran berkas melebihi 20 MB.");
  });

  it("tanpa izin mengimport, form unggah tidak tampil", async () => {
    mockApi({ "/admin/orders/priority": page }, makeSession({}, ["imports.view"]));
    renderPage(<OrderPriorityPage />, { url: "/orders/priority" });
    await screen.findByText("resi dikunci menurut TikTok", { exact: false });
    expect(screen.queryByRole("button", { name: /Kunci batas kirim/ })).not.toBeInTheDocument();
    expect(within(document.body).getByRole("link", { name: "Atur Lama PO" })).toHaveAttribute("href", "/po-periods");
  });
});
