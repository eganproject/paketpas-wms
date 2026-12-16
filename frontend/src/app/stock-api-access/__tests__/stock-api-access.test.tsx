import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import StockApiAccessPage from "../page";
import { json, makeSession, mockApi, renderPage } from "@/test/render";

const index = {
  view: "admin.stock-api-access.index",
  flash: [],
  data: {
    ips: {
      data: [
        { id: 1, ip_address: "10.0.0.5", label: "Server ERP", is_active: true, updated_at: "2026-12-15T01:00:00Z" },
        { id: 2, ip_address: "10.0.0.6", label: null, is_active: false, updated_at: "2026-12-15T01:00:00Z" },
      ],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 2, from: 1, to: 2 },
    },
  },
};

describe("Akses API Stok", () => {
  it("menambah IP: galat validasi tampil di kolom", async () => {
    const { calls } = mockApi({
      "/admin/stock-api-access": index,
      "POST /admin/stock-api-access": () => json(422, { message: "IP tidak valid.", errors: { ip_address: ["Alamat IP tidak valid."] }, flash: {} }),
    });
    const u = userEvent.setup();
    renderPage(<StockApiAccessPage />, { url: "/stock-api-access" });
    expect((await screen.findAllByText("10.0.0.5")).length).toBeGreaterThan(0);
    await u.type(screen.getByRole("textbox", { name: /Alamat IP/ }), "bukan-ip");
    await u.click(screen.getByRole("button", { name: /Izinkan IP/ }));
    await waitFor(() => expect(screen.getByText("Alamat IP tidak valid.")).toBeInTheDocument());
    expect(calls.find((c) => c.method === "POST")?.body).toMatchObject({ ip_address: "bukan-ip", label: null });
  });

  it("mengubah IP lewat panel mengirim PUT dengan status aktif", async () => {
    const { calls } = mockApi({ "/admin/stock-api-access": index, "PUT /admin/stock-api-access/1": { redirect: "/admin/stock-api-access", flash: { success: "Diperbarui." } } });
    const u = userEvent.setup();
    renderPage(<StockApiAccessPage />, { url: "/stock-api-access?buka=1" });
    const dialog = await screen.findByRole("dialog");
    await u.click(await within(dialog).findByRole("checkbox", { name: /Aktif/ }));
    await u.click(within(dialog).getByRole("button", { name: /Simpan/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "PUT")).toBe(true));
    expect(calls.find((c) => c.method === "PUT")?.body).toMatchObject({ ip_address: "10.0.0.5", is_active: false });
  });

  it("hanya-lihat: tanpa form tambah, ubah, atau hapus", async () => {
    mockApi({ "/admin/stock-api-access": index }, makeSession({}, ["stock-api-access.view"]));
    renderPage(<StockApiAccessPage />, { url: "/stock-api-access" });
    await screen.findAllByText("10.0.0.5");
    expect(screen.queryByText("Izinkan IP baru")).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Hapus/ })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Ubah/ })).not.toBeInTheDocument();
  });
});
