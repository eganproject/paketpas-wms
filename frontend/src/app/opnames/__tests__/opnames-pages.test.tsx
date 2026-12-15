import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import OpnamesPage from "../page";
import OpnameDetailPage from "../detail/page";
import OpnameStationPage from "../detail/station/page";
import index from "./fixtures/op-index.json";
import show from "./fixtures/op-show.json";
import station from "./fixtures/op-station.json";
import { json, makeSession, mockApi, renderPage } from "@/test/render";

const hidden = (() => {
  const copy = structuredClone(show) as typeof show & { data: Record<string, unknown> };
  copy.data.maySeeVariance = false;
  copy.data.accuracy = null as never;
  copy.data.summary = { total: show.data.summary.total, counted: show.data.summary.counted } as never;
  copy.data.items = {
    ...show.data.items,
    data: show.data.items.data.map((item) => {
      const { system_quantity: _s, applied_difference: _a, ...rest } = item as Record<string, unknown>;
      void _s;
      void _a;
      const product = item.product as Record<string, unknown>;
      return { ...rest, difference: null, applied_differently: null, product: { id: product.id, sku: product.sku, barcode: product.barcode, name: product.name, unit: product.unit, location: product.location, category: product.category } };
    }),
  } as never;
  return copy;
})();

describe("halaman Stok Opname", () => {
  it("menampilkan daftar sesi dengan kemajuan hitung", async () => {
    mockApi({ "/admin/opnames": index });
    renderPage(<OpnamesPage />, { url: "/opnames" });
    expect((await screen.findAllByText("OPN-202612-0001")).length).toBeGreaterThan(0);
    expect(screen.getAllByRole("progressbar").length).toBeGreaterThan(0);
  });

  it("detail: penyetuju melihat kolom tercatat dan selisih", async () => {
    mockApi({ "/admin/opnames/1": show });
    renderPage(<OpnameDetailPage />, { url: "/opnames/detail?id=1" });
    expect((await screen.findAllByText("Barang contoh 5")).length).toBeGreaterThan(0);
    expect(screen.getAllByText(/Tercatat/).length).toBeGreaterThan(0);
  });

  it("detail: penghitung tidak melihat angka tercatat", async () => {
    mockApi({ "/admin/opnames/1": hidden }, makeSession({}, ["opnames.view", "opnames.update", "opnames.post"]));
    renderPage(<OpnameDetailPage />, { url: "/opnames/detail?id=1" });
    expect((await screen.findAllByText("Barang contoh 5")).length).toBeGreaterThan(0);
    expect(screen.queryByText("Tercatat")).not.toBeInTheDocument();
  });

  it("stasiun hitung: Enter mengirim kode dan pesan galat ditampilkan", async () => {
    const { calls } = mockApi({
      "/admin/opnames/1/station": station,
      "/admin/opnames/1/station/progress": { progress: station.data.progress, item: null },
      "POST /admin/opnames/1/station/lookup": () => json(422, { message: "Barang tidak ditemukan.", errors: { code: ["Barang tidak ditemukan."] } }),
    });
    const user = userEvent.setup();
    renderPage(<OpnameStationPage />, { url: "/opnames/detail/station?id=1" });
    const input = await screen.findByLabelText("Kode barang");
    await user.type(input, "TIDAKADA{Enter}");
    await waitFor(() => expect(calls.some((c) => c.method === "POST" && c.path === "/admin/opnames/1/station/lookup")).toBe(true));
    const lookup = calls.find((c) => c.path === "/admin/opnames/1/station/lookup");
    expect(lookup?.body).toMatchObject({ code: "TIDAKADA" });
    expect((await screen.findAllByText("Barang tidak ditemukan.")).length).toBeGreaterThan(0);
  });
});
