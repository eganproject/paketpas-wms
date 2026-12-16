import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import AdjustmentsPage from "../page";
import AdjustmentDetailPage from "../detail/page";
import index from "./fixtures/adj-index.json";
import show from "./fixtures/adj-show.json";
import { makeSession, mockApi, renderPage } from "@/test/render";

describe("halaman Penyesuaian Stok", () => {
  it("menampilkan daftar dan meneruskan saringan ke Laravel", async () => {
    const { calls } = mockApi({ "/admin/adjustments": index });
    renderPage(<AdjustmentsPage />, { url: "/adjustments?status=draft&search=ADJ" });
    expect((await screen.findAllByText("ADJ-202612-0001")).length).toBeGreaterThan(0);
    const get = calls.find((c) => c.path === "/admin/adjustments");
    expect(get?.search.get("status")).toBe("draft");
    expect(get?.search.get("search")).toBe("ADJ");
    expect(screen.getByRole("link", { name: /Buat Dokumen|Buat Penyesuaian/ })).toBeInTheDocument();
  });

  it("tanpa izin membuat, tombol buat tidak muncul", async () => {
    mockApi({ "/admin/adjustments": index }, makeSession({}, ["adjustments.view"]));
    renderPage(<AdjustmentsPage />, { url: "/adjustments" });
    await screen.findAllByText("ADJ-202612-0001");
    expect(screen.queryByRole("link", { name: /Buat Dokumen|Buat Penyesuaian/ })).not.toBeInTheDocument();
  });

  it("klik baris membuka panel kanan", async () => {
    mockApi({ "/admin/adjustments": index, "/admin/adjustments/1": show });
    const user = userEvent.setup();
    renderPage(<AdjustmentsPage />, { url: "/adjustments" });
    const rows = await screen.findAllByText("ADJ-202612-0001");
    await user.click(rows[0]);
    const dialog = await screen.findByRole("dialog");
    expect(await within(dialog).findByText("Hasil Hitung")).toBeInTheDocument();
  });

  it("detail: penyetuju mengonfirmasi lalu dokumen diajukan", async () => {
    const { calls } = mockApi({
      "/admin/adjustments/1": show,
      "POST /admin/adjustments/1/submit": { redirect: "/app/adjustments/detail?id=1", flash: { success: "Penyesuaian diterapkan." } },
    });
    const user = userEvent.setup();
    renderPage(<AdjustmentDetailPage />, { url: "/adjustments/detail?id=1" });
    await user.click(await screen.findByRole("button", { name: /Setujui & Ubah Stok/ }));
    await user.click(await screen.findByRole("button", { name: "Ya, terapkan" }));
    await waitFor(() => expect(calls.some((c) => c.method === "POST" && c.path === "/admin/adjustments/1/submit")).toBe(true));
  });

  it("detail: staf tanpa izin setujui hanya melihat tombol ajukan", async () => {
    mockApi({ "/admin/adjustments/1": show }, makeSession({}, ["adjustments.view", "adjustments.post"]));
    renderPage(<AdjustmentDetailPage />, { url: "/adjustments/detail?id=1" });
    expect(await screen.findByRole("button", { name: /Ajukan Persetujuan/ })).toBeInTheDocument();
    expect(screen.queryByRole("link", { name: /Ubah/ })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Hapus/ })).not.toBeInTheDocument();
  });
});
