import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import ProfilePage from "../page";
import { json, mockApi, renderPage } from "@/test/render";

const profile = {
  view: "profile.edit",
  flash: [],
  data: {
    user: {
      id: 1,
      name: "Admin Gudang",
      email: "admin@paketpas.test",
      phone: "0811",
      role_id: 1,
      is_active: true,
      last_login_at: null,
      created_at: "2026-12-01T00:00:00Z",
      updated_at: "2026-12-01T00:00:00Z",
      initials: "AG",
      role: { id: 1, name: "Super Admin", slug: "super-admin", description: null, is_super_admin: true },
    },
  },
};

describe("Profil Saya", () => {
  it("menampilkan ringkasan dan galat sandi per kolom", async () => {
    const { calls } = mockApi({
      "/profile": profile,
      "PUT /password": () => json(422, { message: "Kata sandi salah.", errors: { current_password: ["Kata sandi yang dimasukkan salah."], password: ["Minimal 8 karakter."] }, flash: {} }),
    });
    const u = userEvent.setup();
    renderPage(<ProfilePage />, { url: "/profile" });
    expect(await screen.findByText("Super Admin")).toBeInTheDocument();
    expect(screen.getByText("0811")).toBeInTheDocument();
    await u.click(screen.getByRole("button", { name: /Perbarui Kata Sandi/ }));
    expect(await screen.findByText("Kata sandi yang dimasukkan salah.")).toBeInTheDocument();
    expect(screen.getByText("Minimal 8 karakter.")).toBeInTheDocument();
    expect(calls.find((c) => c.method === "PUT")?.path).toBe("/password");
  });

  it("simpan profil mengirim PATCH /profile dan menampilkan Tersimpan", async () => {
    const { calls } = mockApi({ "/profile": profile, "PATCH /profile": { redirect: "/profile", flash: { status: "profile-updated" } } });
    const u = userEvent.setup();
    renderPage(<ProfilePage />, { url: "/profile" });
    const name = await screen.findByRole("textbox", { name: /Nama Lengkap/ });
    await u.clear(name);
    await u.type(name, "Admin Baru");
    await u.click(screen.getByRole("button", { name: /^Simpan$/ }));
    await waitFor(() => expect(screen.getByText("Tersimpan.")).toBeInTheDocument());
    expect(calls.find((c) => c.method === "PATCH")?.body).toMatchObject({ name: "Admin Baru", email: "admin@paketpas.test", phone: "0811" });
  });
});
