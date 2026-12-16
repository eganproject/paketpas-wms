import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import ReturnsPage from "../page";
import ReturnDetailPage from "../detail/page";
import MarketplaceStationPage from "../marketplace/page";
import index from "./fixtures/ret-index.json";
import show from "./fixtures/ret-show.json";
import marketplace from "./fixtures/ret-mp.json";
import { makeSession, mockApi, renderPage } from "@/test/render";

describe("halaman Penerimaan Retur", () => {
  it("menampilkan daftar dan meneruskan saringan", async () => {
    const { calls } = mockApi({ "/admin/returns": index });
    renderPage(<ReturnsPage />, { url: "/returns?type=regular" });
    expect((await screen.findAllByText("RET-202612-0001")).length).toBeGreaterThan(0);
    expect(calls.find((c) => c.path === "/admin/returns")?.search.get("type")).toBe("regular");
    expect(screen.getByRole("link", { name: /Buka Stasiun Retur/ })).toBeInTheDocument();
  });

  it("tanpa izin membuat, tombol stasiun dan buat tidak muncul", async () => {
    mockApi({ "/admin/returns": index }, makeSession({}, ["returns.view"]));
    renderPage(<ReturnsPage />, { url: "/returns" });
    await screen.findAllByText("RET-202612-0001");
    expect(screen.queryByRole("link", { name: /Buka Stasiun Retur/ })).not.toBeInTheDocument();
  });

  it("klik baris membuka panel kanan dengan barang asing", async () => {
    mockApi({ "/admin/returns": index, "/admin/returns/1": show });
    const user = userEvent.setup();
    renderPage(<ReturnsPage />, { url: "/returns" });
    const rows = await screen.findAllByText("RET-202612-0001");
    await user.click(rows[0]);
    const dialog = await screen.findByRole("dialog");
    expect(await within(dialog).findByText("Barang Retur")).toBeInTheDocument();
  });

  it("detail: tombol hapus meminta konfirmasi lalu mengirim DELETE", async () => {
    const { calls } = mockApi({
      "/admin/returns/1": show,
      "DELETE /admin/returns/1": { redirect: "/admin/returns", flash: { success: "Dokumen dihapus." } },
    });
    const user = userEvent.setup();
    renderPage(<ReturnDetailPage />, { url: "/returns/detail?id=1" });
    await user.click(await screen.findByRole("button", { name: /Hapus/ }));
    const dialog = await screen.findByRole("alertdialog").catch(() => screen.findByRole("dialog"));
    await user.click(within(dialog).getByRole("button", { name: /Hapus/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "DELETE" && c.path === "/admin/returns/1")).toBe(true));
  });

  it("stasiun retur: resi yang tidak ada di pesanan toko beralih ke input barang manual", async () => {
    const { calls } = mockApi({
      "/admin/returns/marketplace": marketplace,
      "POST /admin/returns/marketplace": { found: false, tracking_number: "SPXID999", message: "Resi tidak ada di pesanan toko. Scan atau ketik barangnya satu per satu." },
    });
    const user = userEvent.setup();
    renderPage(<MarketplaceStationPage />, { url: "/returns/marketplace" });
    const input = await screen.findByLabelText("Scan resi paket retur");
    await user.type(input, "SPXID999{Enter}");
    await waitFor(() => expect(calls.find((c) => c.method === "POST" && c.path === "/admin/returns/marketplace")?.body).toMatchObject({ code: "SPXID999" }));
    expect(await screen.findByLabelText("Scan barang di dalam paket")).toBeInTheDocument();
    expect((await screen.findAllByText(/Resi tidak ada di pesanan toko/)).length).toBeGreaterThan(0);
  });
});
