import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { PDFDocument } from "pdf-lib";
import OrdersPage from "../orders/page";
import { base64ToBytes, mergePdfs } from "@/lib/pdf-merge";
import { mockApi, renderPage } from "@/test/render";

const meta = (total: number) => ({ current_page: 1, last_page: 1, per_page: 50, total, from: total ? 1 : null, to: total || null });

const row = (id: number, extra: Record<string, unknown> = {}) => ({
  id,
  external_order_id: `ORD-${id}`,
  account: { id: 1, name: "Toko Alfa", channel: "shopee" },
  status: "to_ship",
  ordered_at: "2026-12-16T09:00:00+07:00",
  ship_by_at: null,
  tracking_number: `SPX${id}`,
  items: [{ id: id * 10, quantity: 1, sku: "SKU-A", name: "Kaos", mapped: true }],
  needs_mapping: false,
  warehouse: null,
  error: null,
  can_arrange: false,
  can_fetch_label: true,
  ...extra,
});

const data = {
  orders: { data: [row(1), row(2), row(3, { tracking_number: null, can_arrange: true, can_fetch_label: false })], meta: meta(3) },
  accounts: [],
  counts: { to_ship: 3 },
  statusLabels: { to_ship: "Perlu dikirim" },
  shippingEnabled: true,
  shippingOn: true,
  maxBatch: 50,
};

async function onePagePdf(): Promise<string> {
  const doc = await PDFDocument.create();
  doc.addPage([288, 432]);
  const bytes = await doc.save();
  let binary = "";
  bytes.forEach((b) => (binary += String.fromCharCode(b)));
  return btoa(binary);
}

describe("cetak label massal", () => {
  it("menggabungkan beberapa PDF menjadi satu dengan semua halamannya", async () => {
    const a = base64ToBytes(await onePagePdf());
    const b = base64ToBytes(await onePagePdf());
    const merged = await PDFDocument.load(await mergePdfs([a, b]));
    expect(merged.getPageCount()).toBe(2);
  });

  it("mengirim pesanan terpilih berurutan lalu membuka satu PDF", async () => {
    const pdf = await onePagePdf();
    const { calls } = mockApi({
      "/admin/channels/orders": { view: "admin.channels.orders", flash: [], data },
      "POST /admin/channels/orders/labels": { files: [{ orders: [1], pdf }, { orders: [2], pdf }], printed: [1, 2], pending: [], failed: [], message: "2 label siap dicetak." },
    });
    const tab = { closed: false, close: vi.fn(), location: { href: "" }, document: { title: "", body: { innerHTML: "" } } };
    const open = vi.spyOn(window, "open").mockReturnValue(tab as unknown as Window);
    const createObjectURL = vi.fn(() => "blob:label");
    URL.createObjectURL = createObjectURL;
    URL.revokeObjectURL = vi.fn();

    const user = userEvent.setup();
    renderPage(<OrdersPage />, { url: "/channels/orders" });
    await screen.findAllByText("ORD-1");

    const boxes = screen.getAllByRole("checkbox", { name: "Pilih baris" });
    await user.click(boxes[1]);
    await user.click(boxes[0]);
    await user.click(screen.getByRole("button", { name: /Cetak 2 label/ }));

    await waitFor(() => expect(tab.location.href).toBe("blob:label"));
    expect(open).toHaveBeenCalledTimes(1);
    expect(calls.find((c) => c.method === "POST")?.body).toEqual({ ids: [1, 2] });
    open.mockRestore();
  });
});
