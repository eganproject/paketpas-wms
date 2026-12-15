import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import InboundsPage from "../page";
import InboundCreatePage from "../create/page";
import InboundDetailPage from "../detail/page";
import { currentLocation } from "@/test/navigation";
import { json, makeSession, mockApi, renderPage } from "@/test/render";

const meta = (total: number) => ({ current_page: 1, last_page: 1, per_page: 25, total, from: total ? 1 : null, to: total || null });

const product = { id: 7, sku: "KAOS-01", barcode: null, name: "Kaos Polos", unit: "pcs", stock: 4, available_stock: 4, image_url: null, is_bundle: false };

const inbound = (id: number, extra: Record<string, unknown> = {}) => ({
  id,
  code: `IN-0000${id}`,
  date: "2026-12-15",
  status: "draft",
  status_label: "Draft",
  status_variant: "neutral",
  is_editable: true,
  is_draft: true,
  is_pending: false,
  is_rejected: false,
  is_posted: false,
  note: null,
  reference: "SJ-77",
  supplier_id: 1,
  supplier: { id: 1, code: "SUP-0001", name: "Agen Surabaya" },
  items_count: 1,
  items_sum_quantity: 12,
  total_quantity: 12,
  ...extra,
});

const index = {
  view: "admin.inbounds.index",
  flash: [],
  data: {
    inbounds: { data: [inbound(1), inbound(2, { status: "posted", status_label: "Diposting", status_variant: "success", is_editable: false, is_draft: false, is_posted: true })], meta: meta(2) },
    status_counts: { draft: 1, posted: 1 },
  },
};

const show = {
  view: "admin.inbounds.show",
  flash: [],
  data: {
    inbound: {
      ...inbound(1),
      user: { id: 1, name: "Admin Gudang" },
      created_at: "2026-12-15T08:00:00Z",
      items: [{ id: 3, product_id: 7, quantity: 12, damaged_quantity: 2, good_quantity: 10, note: null, product }],
    },
  },
};

const form = {
  view: "admin.inbounds.create",
  flash: [],
  data: { inbound: null, code: "IN-00003", products: [product], suppliers: [{ id: 1, code: "SUP-0001", name: "Agen Surabaya" }], openReturns: [] },
};

describe("halaman Penerimaan Barang", () => {
  it("menampilkan ringkasan status, chip, dan baris dokumen", async () => {
    mockApi({ "/admin/inbounds": index });
    renderPage(<InboundsPage />, { url: "/inbounds" });

    expect((await screen.findAllByText("IN-00001")).length).toBeGreaterThan(0);
    expect(screen.getByRole("heading", { name: "Penerimaan Barang" })).toBeInTheDocument();
    expect(screen.getAllByText("Agen Surabaya").length).toBeGreaterThan(0);
    expect(screen.getByRole("link", { name: /Buat Dokumen/ })).toHaveAttribute("href", "/inbounds/create");
    expect(screen.getByRole("link", { name: /Unduh Excel/ }).getAttribute("href")).toContain("/admin/inbounds/export");
  });

  it("filter status, cari, dan tanggal dikirim ke Laravel", async () => {
    const { calls } = mockApi({ "/admin/inbounds": index });
    renderPage(<InboundsPage />, { url: "/inbounds?status=draft&search=sj&range=semua" });
    await screen.findAllByText("IN-00001");
    const get = calls.find((c) => c.path === "/admin/inbounds");
    expect(get?.search.get("status")).toBe("draft");
    expect(get?.search.get("search")).toBe("sj");
    expect(get?.search.get("range")).toBe("semua");
  });

  it("klik baris membuka detail di panel kanan", async () => {
    mockApi({ "/admin/inbounds": index, "/admin/inbounds/1": show });
    const user = userEvent.setup();
    renderPage(<InboundsPage />, { url: "/inbounds" });
    await user.click((await screen.findAllByText("IN-00001"))[0]);
    expect(currentLocation()).toContain("buka=1");
    const dialog = await screen.findByRole("dialog");
    expect(await within(dialog).findByText("Kaos Polos")).toBeInTheDocument();
  });

  it("tanpa izin membuat, tombol Buat Dokumen tidak tampil", async () => {
    mockApi({ "/admin/inbounds": index }, makeSession({}, ["inbounds.view"]));
    renderPage(<InboundsPage />, { url: "/inbounds" });
    await screen.findAllByText("IN-00001");
    await waitFor(() => expect(screen.queryByRole("link", { name: /Buat Dokumen/ })).not.toBeInTheDocument());
  });

  it("halaman detail menampilkan barang dan aksi draft", async () => {
    mockApi({ "/admin/inbounds/1": show });
    renderPage(<InboundDetailPage />, { url: "/inbounds/detail?id=1" });
    expect(await screen.findByText("Kaos Polos")).toBeInTheDocument();
    expect(await screen.findByRole("link", { name: /Ubah/ })).toHaveAttribute("href", "/inbounds/detail/edit?id=1");
  });

  it("galat validasi dari Laravel tampil per kolom", async () => {
    const { calls } = mockApi({
      "/admin/inbounds/create": form,
      "POST /admin/inbounds": () => json(422, { message: "Data tidak valid.", errors: { supplier_id: ["Pemasok wajib dipilih."] }, flash: {} }),
    });
    const user = userEvent.setup();
    renderPage(<InboundCreatePage />, { url: "/inbounds/create" });
    await screen.findByDisplayValue("IN-00003");
    await user.click(screen.getByRole("button", { name: /Simpan sebagai Draft/ }));
    expect(await screen.findByText("Pemasok wajib dipilih.")).toBeInTheDocument();
    expect(calls.some((c) => c.method === "POST" && c.path === "/admin/inbounds")).toBe(true);
  });
});
