import { screen } from "@testing-library/react";
import AttendanceSettingsPage from "../page";
import { makeSession, mockApi, renderPage } from "@/test/render";

const page = {
  view: "admin.attendance-settings.index",
  flash: [],
  data: {
    locations: [{ id: 1, name: "Gudang Utama", latitude: "-6.2", longitude: "106.8", radius_meters: 150, is_active: true }],
    devices: [{ id: 1, name: "Mesin Pintu", serial_number: "SN-1", is_active: true, last_seen_at: "2026-12-15T02:00:00Z", is_online: true, today_count: 12 }],
    unmatchedPins: [{ machine_pin: "999", total: 3, last_at: "2026-12-15T01:01:00Z" }],
    requireSelfie: true,
    allowOutside: false,
    defaultMethod: "machine",
    serverHost: "wms.contoh.id",
    serverPort: 443,
    serverSecure: true,
  },
};

describe("Lokasi & Mesin Absen", () => {
  it("menampilkan lokasi, mesin, PIN tak dikenal, dan alamat server", async () => {
    mockApi({ "/admin/attendance-settings": page });
    renderPage(<AttendanceSettingsPage />, { url: "/attendance-settings" });
    expect((await screen.findAllByText("Gudang Utama")).length).toBeGreaterThan(0);
    expect(screen.getAllByText("Mesin Pintu").length).toBeGreaterThan(0);
    expect(screen.getAllByText(/PIN 999/).length).toBeGreaterThan(0);
    expect(screen.getAllByText(/wms\.contoh\.id/).length).toBeGreaterThan(0);
    expect(screen.getByRole("button", { name: "Hapus mesin Mesin Pintu" })).toBeInTheDocument();
  });

  it("hanya-lihat: tanpa tombol ubah dan hapus", async () => {
    mockApi({ "/admin/attendance-settings": page }, makeSession({}, ["attendance-settings.view"]));
    renderPage(<AttendanceSettingsPage />, { url: "/attendance-settings" });
    await screen.findAllByText("Gudang Utama");
    expect(screen.queryByRole("button", { name: /Hapus mesin/ })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Ubah lokasi/ })).not.toBeInTheDocument();
  });
});
