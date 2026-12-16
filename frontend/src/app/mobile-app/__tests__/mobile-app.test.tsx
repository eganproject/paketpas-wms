import { screen } from "@testing-library/react";
import MobileAppPage from "../page";
import { makeSession, mockApi, renderPage } from "@/test/render";

const release = { id: 3, version_name: "1.0.16", version_code: 16, file_size: 31457280, notes: "Scan lebih cepat", is_required: true, is_active: true, created_at: "2026-12-15T01:00:00Z", uploader: null };
const page = {
  view: "admin.mobile-app.index",
  flash: [],
  data: {
    releases: { data: [release], meta: { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 } },
    latest: release,
    requiredCode: 16,
    downloadUrl: "http://localhost/mobile/app-download",
    pageUrl: "http://localhost/app",
    maxUploadMb: 20,
    pageQrSvg: "PHN2Zz48L3N2Zz4=",
  },
};

const platformSession = makeSession({ user: { id: 1, name: "Admin", email: "admin@paketpas.test", initials: "AD", role: "Super Admin", is_super_admin: true, is_platform_admin: true } });

describe("Aplikasi Android", () => {
  it("admin platform melihat form unggah, versi yang ditawarkan, QR, dan unduhan", async () => {
    mockApi({ "/admin/mobile-app": page }, platformSession);
    renderPage(<MobileAppPage />, { url: "/mobile-app" });
    expect(await screen.findByText("Unggah versi baru")).toBeInTheDocument();
    expect(screen.getByText(/Batas upload server hanya 20 MB/)).toBeInTheDocument();
    expect(screen.getByText("HP di bawah kode 16 wajib memperbarui.")).toBeInTheDocument();
    expect(screen.getByAltText("QR halaman unduh aplikasi")).toHaveAttribute("src", "data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=");
    expect(screen.getByRole("link", { name: "Unduh APK 1.0.16" })).toHaveAttribute("href", "/admin/mobile-app/3/download");
    expect(screen.getAllByText("30,0 MB").length).toBeGreaterThan(0);
    expect(screen.getByRole("button", { name: "Hapus versi 1.0.16" })).toBeInTheDocument();
  });

  it("bukan admin platform: tidak ada unggah, ubah, atau hapus (izin tenant tidak berlaku)", async () => {
    mockApi({ "/admin/mobile-app": page }, makeSession({}, ["*"]));
    renderPage(<MobileAppPage />, { url: "/mobile-app" });
    await screen.findByText("Versi yang ditawarkan ke HP");
    expect(screen.queryByText("Unggah versi baru")).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Hapus versi/ })).not.toBeInTheDocument();
  });
});
