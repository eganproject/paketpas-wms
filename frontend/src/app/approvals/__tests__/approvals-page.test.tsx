import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import ApprovalsPage from "../page";
import { json, makeSession, mockApi, renderPage } from "@/test/render";

const meta = { current_page: 1, last_page: 1, per_page: 10, total: 1, from: 1, to: 1 };
const empty = { data: [], meta: { ...meta, total: 0, from: null, to: null } };
const group = (key: string, label: string, permission: string, route: string, documents: unknown) => ({ model: "X", key, label, icon: "x", permission, route, documents });

const data = {
  groups: {
    inbound: group("inbound", "Penerimaan Barang", "inbounds.approve", "admin.inbounds.show", {
      data: [{ id: 3, code: "IN-0001", date: "2026-12-10", submitted_at: "2026-12-10T09:00:00+07:00", submitter: { id: 2, name: "Staf Gudang" }, items: [{ id: 1, quantity: 5, product: { id: 9, sku: "KAOS-1", name: "Kaos", unit: "pcs" } }] }],
      meta,
    }),
    return: group("return", "Penerimaan Retur", "returns.approve", "admin.returns.show", {
      data: [{ id: 4, code: "RT-0001", date: "2026-12-10", submitted_at: "2026-12-10T09:00:00+07:00", submitter: null, items: [{ id: 2, quantity: 5, good_quantity: 2, damaged_quantity: 1, product: { id: 9, sku: "KAOS-1", name: "Kaos", unit: "pcs" } }] }],
      meta,
    }),
    opname: group("opname", "Stok Opname", "opnames.approve", "admin.opnames.show", empty),
  },
  total: 2,
  types: [
    { key: "inbound", label: "Penerimaan Barang", icon: "login" },
    { key: "return", label: "Penerimaan Retur", icon: "refresh" },
    { key: "opname", label: "Stok Opname", icon: "cube" },
  ],
};
const index = { view: "admin.approvals.index", flash: [], data };
const back = { redirect: "/admin/approvals?type=inbound", flash: { success: "Dokumen IN-0001 disetujui. Stok telah diperbarui." } };

describe("halaman Persetujuan", () => {
  it("menampilkan dokumen per jenis, tautan dokumen, dan jumlah rusak/hilang", async () => {
    mockApi({ "/admin/approvals": index });
    renderPage(<ApprovalsPage />, { url: "/approvals" });
    expect(await screen.findByRole("link", { name: "IN-0001" })).toHaveAttribute("href", expect.stringContaining("/inbounds/detail?id=3"));
    expect(screen.getByRole("link", { name: "RT-0001" })).toHaveAttribute("href", expect.stringContaining("/returns/detail?id=4"));
    expect(screen.getByText("1 rusak")).toBeInTheDocument();
    expect(screen.getByText("2 hilang")).toBeInTheDocument();
    expect(screen.getByText("2 dokumen")).toBeInTheDocument();
    expect(screen.queryByText("Stok Opname", { selector: "h2" })).not.toBeInTheDocument();
  });

  it("setujui mengirim POST dengan saringan jenis", async () => {
    const { calls } = mockApi({ "/admin/approvals": index, "POST /admin/approvals/inbound/3/approve": back });
    const user = userEvent.setup();
    renderPage(<ApprovalsPage />, { url: "/approvals?type=inbound" });
    await user.click(await screen.findByRole("button", { name: "Setujui IN-0001" }));
    await user.click(await screen.findByRole("button", { name: "Ya, setujui" }));
    await waitFor(() => expect(calls.some((c) => c.method === "POST")).toBe(true));
    expect(calls.find((c) => c.method === "POST")?.body).toEqual({ filter: "inbound" });
    expect(calls.find((c) => c.path === "/admin/approvals")?.search.get("type")).toBe("inbound");
  });

  it("tolak meminta alasan dan menampilkan galat validasi", async () => {
    const { calls } = mockApi({
      "/admin/approvals": index,
      "POST /admin/approvals/return/4/reject": () => json(422, { message: "Data tidak valid.", errors: { rejection_reason: ["Alasan penolakan terlalu panjang."] } }),
    });
    const user = userEvent.setup();
    renderPage(<ApprovalsPage />, { url: "/approvals" });
    await user.click(await screen.findByRole("button", { name: "Tolak RT-0001" }));
    await user.type(screen.getByLabelText(/Alasan penolakan/), "Jumlah salah");
    await user.click(screen.getByRole("button", { name: "Tolak Dokumen" }));
    await waitFor(() => expect(calls.some((c) => c.method === "POST")).toBe(true));
    expect(calls.find((c) => c.method === "POST")?.body).toEqual({ rejection_reason: "Jumlah salah" });
    expect(await screen.findByText("Alasan penolakan terlalu panjang.")).toBeInTheDocument();
  });

  it("tanpa izin menyetujui, panel keputusan diganti keterangan", async () => {
    mockApi({ "/admin/approvals": index }, makeSession({}, ["approvals.view", "inbounds.approve"]));
    renderPage(<ApprovalsPage />, { url: "/approvals" });
    expect(await screen.findByRole("button", { name: "Setujui IN-0001" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Setujui RT-0001" })).not.toBeInTheDocument();
    expect(screen.getByText("Anda tidak berwenang memutuskan dokumen ini.")).toBeInTheDocument();
  });

  it("kosong menampilkan keadaan tidak ada yang menunggu", async () => {
    mockApi({ "/admin/approvals": { ...index, data: { ...data, groups: { opname: data.groups.opname }, total: 0 } } });
    renderPage(<ApprovalsPage />, { url: "/approvals" });
    expect(await screen.findByText("Tidak ada yang menunggu")).toBeInTheDocument();
  });
});
