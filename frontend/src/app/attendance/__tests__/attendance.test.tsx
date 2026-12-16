import { screen, within } from "@testing-library/react";
import AttendancePage from "../page";
import { day, employee, punch } from "./fixtures";
import { makeSession, mockApi, renderPage } from "@/test/render";

const budi = employee(1, "Budi Santoso");
const siti = employee(2, "Siti Aminah", { attendance_method: "phone", method_label: "HP", machine_pin: null });
const rina = employee(3, "Rina Lestari");

const index = {
  view: "admin.attendance.index",
  flash: [],
  data: {
    date: "2026-12-15T00:00:00+07:00",
    days: {
      data: [
        day(budi, { checkIn: punch(1, "2026-12-15T00:55:00.000000Z") }),
        day(siti, {
          label: "Telat 20 mnt",
          variant: "warning",
          lateMinutes: 20,
          checkIn: punch(2, "2026-12-15T01:20:00.000000Z", { employee_id: 2, source: "phone", source_label: "HP", has_selfie: true }),
        }),
        day(rina, { status: "tidak_hadir", label: "Tidak hadir", variant: "danger" }),
      ],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 3, from: 1, to: 3 },
    },
    stats: { scheduled: 3, present: 2, late: 1, not_yet: 0, leave: 0, izin: 0, sakit: 0, cuti: 0, absent: 1 },
    statusFilters: { hadir: "Hadir tepat waktu", telat: "Telat", tidak_hadir: "Tidak hadir" },
    hasEmployees: true,
  },
};

describe("Absensi Harian", () => {
  it("menampilkan karyawan, statistik, tautan selfie ke URL admin, dan unduhan", async () => {
    mockApi({ "/admin/attendance": index });
    renderPage(<AttendancePage />, { url: "/attendance?date=2026-12-15" });
    expect((await screen.findAllByText("Budi Santoso")).length).toBeGreaterThan(0);
    expect(screen.getAllByText("Siti Aminah").length).toBeGreaterThan(0);
    expect(screen.getAllByText("Telat 20 mnt").length).toBeGreaterThan(0);

    const selfie = screen.getAllByRole("link").find((a) => a.getAttribute("href") === "/admin/attendance/punches/2/selfie");
    expect(selfie).toBeDefined();
    const exportLink = screen.getAllByRole("link").find((a) => a.getAttribute("href")?.startsWith("/admin/attendance/export"));
    expect(exportLink).toBeDefined();
    // Karyawan tidak hadir bisa langsung dicatat izinnya.
    expect(screen.getByRole("link", { name: "Catat izin / sakit / cuti untuk Rina Lestari" })).toBeInTheDocument();
  });

  it("tanpa izin leaves.create tombol catat izin disembunyikan", async () => {
    mockApi({ "/admin/attendance": index }, makeSession({}, ["attendance.view"]));
    renderPage(<AttendancePage />, { url: "/attendance" });
    await screen.findAllByText("Rina Lestari");
    expect(screen.queryByRole("link", { name: /Catat izin/ })).not.toBeInTheDocument();
  });

  it("membuka panel detail karyawan dari query buka", async () => {
    mockApi({ "/admin/attendance": index });
    renderPage(<AttendancePage />, { url: "/attendance?buka=2" });
    const dialog = await screen.findByRole("dialog");
    expect((await within(dialog).findAllByText("Siti Aminah")).length).toBeGreaterThan(0);
    expect(within(dialog).getAllByText("Telat 20 mnt").length).toBeGreaterThan(0);
  });
});
