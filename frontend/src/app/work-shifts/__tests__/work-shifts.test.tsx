import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import WorkShiftsPage from "../page";
import { shift } from "../../attendance/__tests__/fixtures";
import { json, makeSession, mockApi, renderPage } from "@/test/render";

const index = {
  view: "admin.work-shifts.index",
  flash: [],
  data: {
    shifts: { data: [{ ...shift, employees_count: 5 }], meta: { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 } },
    holidays: { data: [{ id: 3, date: "2026-12-24T17:00:00.000000Z", name: "Hari Raya Natal" }], meta: { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 } },
    year: 2026,
  },
};

describe("Jam Kerja & Hari Libur", () => {
  it("menampilkan shift dan hari libur; galat tambah libur per kolom", async () => {
    const { calls } = mockApi({
      "/admin/work-shifts": index,
      "POST /admin/holidays": () => json(422, { message: "Tanggal wajib.", errors: { date: ["Tanggal wajib diisi."] }, flash: {} }),
    });
    const u = userEvent.setup();
    renderPage(<WorkShiftsPage />, { url: "/work-shifts" });
    expect((await screen.findAllByText("Pagi")).length).toBeGreaterThan(0);
    expect(screen.getAllByText("08:00").length).toBeGreaterThan(0);
    expect(screen.getAllByText("Hari Raya Natal").length).toBeGreaterThan(0);
    await u.type(screen.getByRole("textbox", { name: "Nama hari libur" }), "Tahun Baru");
    await u.click(screen.getByRole("button", { name: /Tambah libur|Tambah/ }));
    await waitFor(() => expect(screen.getByText("Tanggal wajib diisi.")).toBeInTheDocument());
    expect(calls.find((c) => c.method === "POST")?.path).toBe("/admin/holidays");
  });

  it("hanya-lihat: tanpa form libur dan tombol hapus", async () => {
    mockApi({ "/admin/work-shifts": index }, makeSession({}, ["work-shifts.view"]));
    renderPage(<WorkShiftsPage />, { url: "/work-shifts" });
    await screen.findAllByText("Pagi");
    expect(screen.queryByRole("textbox", { name: "Nama hari libur" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Hapus/ })).not.toBeInTheDocument();
  });
});
