import { screen, within } from "@testing-library/react";
import LeavesPage from "../page";
import { makeSession, mockApi, renderPage } from "@/test/render";

const leave = {
  id: 4,
  employee_id: 2,
  type: "sakit",
  start_date: "2026-12-09T17:00:00.000000Z",
  end_date: "2026-12-10T17:00:00.000000Z",
  is_half_day: false,
  reason: "Demam",
  type_label: "Sakit",
  variant: "danger",
  days: 2,
  period_label: "10–11 Des 2026",
  has_attachment: true,
  employee: { id: 2, code: "K-0002", name: "Siti Aminah", position: "Staf Gudang" },
  creator: { id: 1, name: "Admin" },
};

const index = {
  view: "admin.attendance-leaves.index",
  flash: [],
  data: { leaves: { data: [leave], meta: { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 } }, month: "2026-12", counts: { sakit: 1 }, awayToday: 0 },
};

describe("Izin, Sakit & Cuti", () => {
  it("menampilkan catatan dengan lampiran sebagai tautan admin", async () => {
    mockApi({ "/admin/attendance-leaves": index });
    renderPage(<LeavesPage />, { url: "/attendance-leaves?buka=4" });
    const dialog = await screen.findByRole("dialog");
    expect(await within(dialog).findByText("Siti Aminah · K-0002")).toBeInTheDocument();
    const attachment = within(dialog)
      .getAllByRole("link")
      .find((a) => a.getAttribute("href") === "/admin/attendance-leaves/4/attachment");
    expect(attachment).toBeDefined();
  });

  it("tanpa izin ubah/hapus tombolnya disembunyikan", async () => {
    mockApi({ "/admin/attendance-leaves": index }, makeSession({}, ["leaves.view"]));
    renderPage(<LeavesPage />, { url: "/attendance-leaves" });
    await screen.findAllByText("Siti Aminah");
    expect(screen.queryByRole("button", { name: /Hapus catatan/ })).not.toBeInTheDocument();
    expect(screen.queryByRole("link", { name: /Ubah catatan/ })).not.toBeInTheDocument();
  });
});
