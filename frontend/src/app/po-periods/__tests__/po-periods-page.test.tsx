import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import PoPeriodsPage from "../page";
import { json, makeSession, mockApi, renderPage } from "@/test/render";

const page = {
  view: "admin.po-periods.index",
  flash: [],
  data: {
    owners: {
      data: [
        { key: "p1", name: "Kaos Polos", detail: "SKU-001", bundle: false, active: true },
        { key: "p2", name: "Topi", detail: "SKU-002", bundle: false, active: true },
      ],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 2, from: 1, to: 2 },
    },
    periods: { p1: [{ id: 5, starts_at: "2026-12-01T00:00:00+07:00", days: 7, note: "ikut TikTok", user: { id: 1, name: "Admin" } }] },
    search: "",
    normalDays: 2,
    missing: { p2: { orders: 3, oldest: "2026-12-10 08:00:00" } },
    missingOrders: 3,
    oldestOpen: "2026-12-10 08:00:00",
    now: "2026-12-15T10:00:00+07:00",
  },
};

describe("Lama PO", () => {
  it("menampilkan produk, lama PO berjalan, dan peringatan resi tanpa batas kirim", async () => {
    mockApi({ "/admin/po-periods": page });
    renderPage(<PoPeriodsPage />, { url: "/po-periods" });
    expect((await screen.findAllByText("Kaos Polos")).length).toBeGreaterThan(0);
    expect(screen.getAllByText(/ikut TikTok/).length).toBeGreaterThan(0);
    expect(screen.getByRole("link", { name: /Lihat Pesanan/ })).toHaveAttribute("href", "/orders?range=semua&deadline=missing");
  });

  it("menyimpan periode tanpa produk dicentang menampilkan galat dari server", async () => {
    const { calls } = mockApi({
      "/admin/po-periods": page,
      "POST /admin/po-periods": () => json(422, { message: "Data tidak valid.", errors: { owners: ["Centang minimal satu produk."], days: ["Lama PO wajib diisi."] } }),
    });
    const user = userEvent.setup();
    renderPage(<PoPeriodsPage />, { url: "/po-periods" });
    await screen.findAllByText("Kaos Polos");
    await user.click(screen.getByRole("button", { name: /Simpan untuk produk yang dicentang/ }));
    expect(await screen.findByText("Centang minimal satu produk.")).toBeInTheDocument();
    expect(screen.getByText("Lama PO wajib diisi.")).toBeInTheDocument();
    const post = calls.find((c) => c.method === "POST");
    expect((post?.body as Record<string, unknown>).starts_at).toBe("2026-12-15T10:00");
  });

  it("hapus massal mengirim produk yang dicentang setelah konfirmasi", async () => {
    const { calls } = mockApi({
      "/admin/po-periods": page,
      "POST /admin/po-periods/bulk-delete": { redirect: "/admin/po-periods", flash: { success: "Lama PO 1 produk dihapus." } },
    });
    const user = userEvent.setup();
    renderPage(<PoPeriodsPage />, { url: "/po-periods" });
    await screen.findAllByText("Kaos Polos");
    await user.click(screen.getByRole("button", { name: /Centang yang sudah diset/ }));
    await user.click(screen.getByRole("button", { name: /Hapus lama PO/ }));
    const dialog = await screen.findByRole("alertdialog").catch(() => screen.findByRole("dialog"));
    expect(within(dialog).getByText("Hapus lama PO 1 produk?")).toBeInTheDocument();
    await user.click(within(dialog).getByRole("button", { name: "Ya, hapus" }));
    await waitFor(() => {
      const post = calls.find((c) => c.method === "POST" && c.path === "/admin/po-periods/bulk-delete");
      expect((post?.body as Record<string, unknown>)?.owners).toEqual(["p1"]);
    });
  });

  it("tanpa izin ubah produk, form tambah periode dan hapus tidak tampil", async () => {
    mockApi({ "/admin/po-periods": page }, makeSession({}, ["imports.view"]));
    renderPage(<PoPeriodsPage />, { url: "/po-periods" });
    await screen.findAllByText("Kaos Polos");
    expect(screen.queryByRole("button", { name: /Simpan untuk produk yang dicentang/ })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Hapus lama PO/ })).not.toBeInTheDocument();
  });
});
