import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { CommandPalette, paletteFilter } from "../command-palette";
import { Sidebar } from "../sidebar";
import { findActive } from "../nav-utils";
import { makeSession, mockApi, renderPage } from "@/test/render";
import { currentLocation } from "@/test/navigation";
import type { NavSection } from "@/lib/types";

const page = (label: string, href: string, icon = "box") => ({ label, icon, href, badge: null, keywords: "", create: null, tabs: [] });

const sections: NavSection[] = [
  { key: "home", label: null, icon: null, items: [page("Beranda", "/admin", "home")] },
  { key: "marketplace", label: "Penjualan", icon: "marketplace", items: [page("Pesanan", "/admin/orders", "shopping-cart")] },
  { key: "master", label: "Master Data", icon: "box", items: [page("Barang", "/admin/products"), page("Pemasok", "/admin/suppliers", "supplier")] },
];

beforeEach(() => window.localStorage.clear());

describe("Menu samping", () => {
  it("hanya kelompok halaman yang sedang dibuka yang terbuka; kelompok lain dibuka dengan klik", async () => {
    mockApi({});
    const u = userEvent.setup();
    const session = makeSession({ navigation: sections });
    renderPage(<Sidebar session={session} active={findActive(sections, "/app/orders")} onSearch={() => {}} />, { url: "/orders" });

    expect(screen.getByRole("link", { name: "Pesanan" })).toBeInTheDocument();
    expect(screen.queryByRole("link", { name: "Barang" })).not.toBeInTheDocument();

    await u.click(screen.getByRole("button", { name: /Master Data/ }));
    expect(screen.getByRole("link", { name: "Barang" })).toBeInTheDocument();
  });

  it("menu bisa disematkan di atas dan dilepas lagi", async () => {
    mockApi({});
    const u = userEvent.setup();
    const session = makeSession({ navigation: sections });
    renderPage(<Sidebar session={session} active={findActive(sections, "/app/orders")} onSearch={() => {}} />, { url: "/orders" });

    await u.click(screen.getByRole("button", { name: "Sematkan Pesanan" }));
    const pinned = screen.getByText("Disematkan").closest("div") as HTMLElement;
    expect(within(pinned).getByRole("link", { name: "Pesanan" })).toBeInTheDocument();

    await u.click(within(pinned).getByRole("button", { name: "Lepas sematan Pesanan" }));
    expect(screen.queryByText("Disematkan")).not.toBeInTheDocument();
  });

  it("sematan halaman yang tidak boleh dibuka lagi (modul dimatikan) tidak tampil", () => {
    mockApi({});
    window.localStorage.setItem("paketpas.nav.prefs.1", JSON.stringify({ pins: [{ href: "/admin/payroll", label: "Proses Gaji", icon: "wallet" }], recent: [] }));
    const session = makeSession({ navigation: sections });
    renderPage(<Sidebar session={session} active={findActive(sections, "/app/orders")} onSearch={() => {}} />, { url: "/orders" });
    expect(screen.queryByText("Disematkan")).not.toBeInTheDocument();
  });
});

describe("Pencarian cepat (Ctrl K)", () => {
  it("mencari data di server dan membuka hasilnya", async () => {
    const { calls } = mockApi({
      "/admin/frontend/search": {
        query: "JX00",
        groups: [{ key: "orders", label: "Pesanan", items: [{ id: "order-5", title: "JX0001234", subtitle: "2612AB · Rina", href: "/admin/orders?search=JX0001234&range=semua&buka=5", icon: "shopping-cart" }] }],
      },
    });
    const u = userEvent.setup();
    renderPage(<CommandPalette open onOpenChange={() => {}} sections={sections} />, { url: "/" });

    await u.type(screen.getByRole("combobox"), "JX00");
    const result = await screen.findByText("JX0001234");
    expect(calls.find((c) => c.path === "/admin/frontend/search")?.search.get("q")).toBe("JX00");

    await u.click(result);
    await waitFor(() => expect(currentLocation()).toBe("/orders?search=JX0001234&range=semua&buka=5"));
  });

  it("menampilkan halaman terakhir dibuka yang masih boleh dibuka", () => {
    mockApi({});
    renderPage(
      <CommandPalette
        open
        onOpenChange={() => {}}
        sections={sections}
        recent={[
          { href: "/admin/suppliers", label: "Pemasok", icon: "supplier", group: "Master Data" },
          { href: "/admin/payroll", label: "Proses Gaji", icon: "wallet", group: "Absensi" },
        ]}
      />,
      { url: "/" },
    );
    const recent = screen.getByText("Terakhir dibuka").closest("[cmdk-group]") as HTMLElement;
    expect(within(recent).getByText("Pemasok")).toBeInTheDocument();
    expect(within(recent).queryByText("Proses Gaji")).not.toBeInTheDocument();
  });

  it("kata yang diketik harus cocok utuh; halaman terkait muncul paling atas", async () => {
    mockApi({ "/admin/frontend/search": { query: "lembur", groups: [] } });
    const u = userEvent.setup();
    const tab = (label: string, href: string, keywords: string) => ({ label, icon: "box", href, badge: null, keywords, create: null });
    const nav: NavSection[] = [
      {
        key: "marketplace", label: "Penjualan", icon: "marketplace",
        items: [{ ...page("Pesanan", "/admin/orders"), keywords: "pesanan order marketplace shopee tiktok resi status resi lacak duplikat kembar batal proses", tabs: [tab("Daftar Pesanan", "/admin/orders", "pesanan order marketplace shopee tiktok resi status resi lacak duplikat kembar batal proses")] }],
      },
      {
        key: "hr", label: "Absensi", icon: "clock",
        items: [{ ...page("Cuti & Lembur", "/admin/leaves"), keywords: "izin sakit cuti lembur overtime", tabs: [tab("Izin & Cuti", "/admin/leaves", "izin sakit cuti"), tab("Lembur", "/admin/overtime", "lembur overtime jam lembur")] }],
      },
    ];
    renderPage(<CommandPalette open onOpenChange={() => {}} sections={nav} />, { url: "/" });

    await u.type(screen.getByRole("combobox"), "lembur");
    const options = await screen.findAllByRole("option");
    const labels = options.map((o) => o.textContent);
    expect(labels[0]).toBe("LemburAbsensi");
    expect(labels).not.toContain("Daftar PesananPenjualan");

    await u.keyboard("{Enter}");
    await waitFor(() => expect(currentLocation()).toBe("/overtime"));
  });

  it("penyaring: nama halaman diutamakan, huruf acak tidak dihitung cocok", () => {
    expect(paletteFilter("p:/a", "lembur", ["Daftar Pesanan", "Penjualan", "pesanan order marketplace shopee tiktok resi status"])).toBe(0);
    const byLabel = paletteFilter("p:/b", "lembur", ["Lembur", "Absensi", "overtime"]);
    const byKeyword = paletteFilter("p:/c", "lembur", ["Proses Gaji", "Penggajian", "gaji thr bonus lembur"]);
    expect(byLabel).toBeGreaterThan(byKeyword);
    expect(byKeyword).toBeGreaterThan(0);
    expect(paletteFilter("p:/d", "tabel pajak", ["Tabel Pajak", "Penggajian", "pph 21 ter"])).toBe(1);
  });
});
