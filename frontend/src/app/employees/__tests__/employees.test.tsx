import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import EmployeesPage from "../page";
import CreateEmployeePage from "../create/page";
import { employee, shift } from "../../attendance/__tests__/fixtures";
import { json, makeSession, mockApi, renderPage } from "@/test/render";

const index = {
  view: "admin.employees.index",
  flash: [],
  data: {
    employees: {
      data: [employee(1, "Budi Santoso"), employee(2, "Siti Aminah", { attendance_method: "phone", method_label: "HP", machine_pin: null, user: { id: 5, email: "siti@paketpas.test" } })],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 2, from: 1, to: 2 },
    },
    positions: [{ id: 1, name: "Staf Gudang" }],
  },
};

describe("Karyawan", () => {
  it("menampilkan karyawan dengan metode absen dan aksi sesuai izin", async () => {
    mockApi({ "/admin/employees": index });
    renderPage(<EmployeesPage />, { url: "/employees" });
    expect((await screen.findAllByText("Budi Santoso")).length).toBeGreaterThan(0);
    expect(screen.getAllByText("siti@paketpas.test").length).toBeGreaterThan(0);
    expect(screen.getByRole("button", { name: "Hapus Budi Santoso" })).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "Riwayat absensi Budi Santoso" })).toBeInTheDocument();
  });

  it("hanya-lihat: tidak ada tambah, ubah, atau hapus", async () => {
    mockApi({ "/admin/employees": index }, makeSession({}, ["employees.view"]));
    renderPage(<EmployeesPage />, { url: "/employees" });
    await screen.findAllByText("Budi Santoso");
    expect(screen.queryByRole("button", { name: /Hapus/ })).not.toBeInTheDocument();
    expect(screen.queryByRole("link", { name: /Ubah Budi/ })).not.toBeInTheDocument();
    expect(screen.queryByRole("link", { name: /Tambah Karyawan/ })).not.toBeInTheDocument();
  });

  it("form tambah mengirim POST dan menampilkan galat PIN mesin", async () => {
    const { calls } = mockApi({
      "/admin/employees/create": {
        view: "admin.employees.create",
        flash: [],
        data: { employee: null, positions: [{ id: 1, name: "Staf Gudang", role_id: null }], code: "K-0003", users: [], shifts: [shift], defaultMethod: "machine" },
      },
      "POST /admin/employees": () => json(422, { message: "PIN sudah dipakai.", errors: { machine_pin: ["PIN mesin sudah dipakai karyawan lain."] }, flash: {} }),
    });
    const u = userEvent.setup();
    renderPage(<CreateEmployeePage />, { url: "/employees/create" });
    await u.type(await screen.findByRole("textbox", { name: /Nama/ }), "Rina Lestari");
    await u.click(screen.getAllByRole("button", { name: /Simpan/ })[0]);
    await waitFor(() => expect(screen.getByText("PIN mesin sudah dipakai karyawan lain.")).toBeInTheDocument());
    expect(calls.find((c) => c.method === "POST")?.body).toMatchObject({ name: "Rina Lestari" });
  });
});
