import { screen } from "@testing-library/react";
import JobPositionsPage from "../page";
import { makeSession, mockApi, renderPage } from "@/test/render";

const index = {
  view: "admin.job-positions.index",
  flash: [],
  data: {
    positions: {
      data: [{ id: 1, name: "Staf Gudang", description: "Picking", role_id: 2, is_active: true, employees_count: 4, mismatched_count: 1, role: { id: 2, name: "Staff Gudang" } }],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 },
    },
  },
};

describe("Jabatan", () => {
  it("menampilkan jabatan, peran, dan tautan jumlah karyawan", async () => {
    mockApi({ "/admin/job-positions": index });
    renderPage(<JobPositionsPage />, { url: "/job-positions" });
    expect((await screen.findAllByText("Staf Gudang")).length).toBeGreaterThan(0);
    expect(screen.getAllByText("Staff Gudang").length).toBeGreaterThan(0);
    expect(screen.getAllByRole("link").some((a) => a.getAttribute("href")?.includes("/employees?position=1"))).toBe(true);
    expect(screen.getAllByRole("button", { name: "Hapus jabatan Staf Gudang" }).length).toBeGreaterThan(0);
  });

  it("tanpa employees.update tidak bisa ubah atau hapus", async () => {
    mockApi({ "/admin/job-positions": index }, makeSession({}, ["employees.view"]));
    renderPage(<JobPositionsPage />, { url: "/job-positions" });
    await screen.findAllByText("Staf Gudang");
    expect(screen.queryByRole("button", { name: /Hapus jabatan/ })).not.toBeInTheDocument();
  });
});
