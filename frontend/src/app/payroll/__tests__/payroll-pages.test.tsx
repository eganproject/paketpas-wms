import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import PayrollPage from "../page";
import PayrollTaxPage from "../../payroll-tax/page";
import PayrollComponentsPage from "../../payroll-components/page";
import { makeSession, mockApi, renderPage } from "@/test/render";

const meta = { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 };

const run = {
  id: 7,
  code: "GJ-202611-0001",
  period: "2026-11",
  period_label: "November 2026",
  period_start: "2026-11-01",
  period_end: "2026-11-30",
  pay_date: null,
  status: "draft",
  status_label: "Draft",
  notes: null,
  employees_count: 3,
  total_earnings: 30000000,
  total_deductions: 1500000,
  total_net_pay: 28500000,
  total_employer_contributions: 2000000,
  total_pph21: 600000,
  approved_at: null,
  paid_at: null,
};

const config = {
  bpjs_kesehatan: true,
  bpjs_ketenagakerjaan: false,
  programs: [],
  pph21: false,
  pph21_method: "Gross",
  pph21_dtp: false,
  absence_deduction: "Prorata",
  late_deduction: "Tidak dipotong",
  use_cutoff: false,
  cutoff_day: 25,
  overtime: true,
};

const index = (extra: Record<string, unknown> = {}) => ({
  view: "admin.payroll.index",
  flash: [],
  data: {
    runs: { data: [run], meta },
    years: ["2026"],
    suggestedPeriod: "2026-12",
    suggestedRange: { start: "2026-12-01", end: "2026-12-31" },
    setup: { employees_with_profile: 3, employees_without_profile: 1 },
    config,
    ...extra,
  },
});

describe("halaman Proses Gaji", () => {
  it("menampilkan daftar, aturan yang dipakai, dan peringatan profil gaji", async () => {
    mockApi({ "/admin/payroll": index() });
    renderPage(<PayrollPage />, { url: "/payroll" });

    expect((await screen.findAllByText("November 2026")).length).toBeGreaterThan(0);
    expect(screen.getByText("1 karyawan aktif belum punya profil gaji")).toBeInTheDocument();
    expect(screen.getByText("BPJS Kesehatan aktif")).toBeInTheDocument();
    expect(screen.getByText("BPJS Ketenagakerjaan mati")).toBeInTheDocument();
    expect(screen.getByText("PPh 21 tidak dipotong")).toBeInTheDocument();
  });

  it("membuat proses gaji baru untuk bulan yang disarankan", async () => {
    const { calls } = mockApi({
      "/admin/payroll": index(),
      "POST /admin/payroll": { redirect: "/admin/payroll/8", flash: [{ type: "success", message: "Dibuat" }] },
    });
    const user = userEvent.setup();
    renderPage(<PayrollPage />, { url: "/payroll" });
    await screen.findAllByText("November 2026");

    await user.click(screen.getAllByRole("button", { name: /Proses Gaji Baru/ })[0]);
    const dialog = await screen.findByRole("dialog");
    await user.click(within(dialog).getByRole("button", { name: /Buat & hitung/ }));

    await waitFor(() => expect(calls.some((c) => c.method === "POST" && c.path === "/admin/payroll")).toBe(true));
    const post = calls.find((c) => c.method === "POST" && c.path === "/admin/payroll");
    expect((post?.body as Record<string, unknown>).period).toBe("2026-12");
  });

  it("tanpa izin kelola, tombol proses gaji tidak muncul", async () => {
    mockApi({ "/admin/payroll": index() }, makeSession({}, ["payroll.view"]));
    renderPage(<PayrollPage />, { url: "/payroll" });
    await screen.findAllByText("November 2026");
    expect(screen.queryByRole("button", { name: /Proses Gaji Baru/ })).not.toBeInTheDocument();
    expect(screen.queryByRole("link", { name: /Ubah pengaturan/ })).not.toBeInTheDocument();
  });
});

describe("halaman Tabel Pajak", () => {
  const tax = {
    view: "admin.payroll-tax.index",
    flash: [],
    data: {
      tables: [
        { code: "ter_a", label: "TER Kategori A", is_custom: false, rows: [{ upper_limit: 5400000, rate: 0 }, { upper_limit: null, rate: 34 }] },
        { code: "pasal17", label: "Tarif Pasal 17", is_custom: false, rows: [{ upper_limit: 60000000, rate: 5 }, { upper_limit: null, rate: 35 }] },
      ],
      ptkp: { "TK/0": "A", "K/0": "A" },
      source: "PP 58/2023",
    },
  };

  it("tombol Ubah hanya membuka mode ubah, tidak langsung menyimpan", async () => {
    const { calls } = mockApi({
      "/admin/payroll-tax": tax,
      "PUT /admin/payroll-tax/ter_a": { redirect: "/admin/payroll-tax", flash: [] },
    });
    const user = userEvent.setup();
    renderPage(<PayrollTaxPage />, { url: "/payroll-tax" });
    await screen.findByText(/PP 58\/2023/);

    // Di Chromium, bila React memakai ulang elemen tombol "Ubah" sebagai tombol
    // submit di tengah klik, form langsung terkirim. jsdom tidak meniru itu,
    // jadi dicek bahwa elemennya memang diganti, bukan dipakai ulang.
    const edit = screen.getAllByRole("button", { name: /Ubah/ })[0];
    await user.click(edit);
    expect(await screen.findByRole("spinbutton", { name: "Tarif baris 1" })).toBeInTheDocument();
    expect(edit.isConnected && edit.getAttribute("type") === "submit").toBe(false);
    expect(calls.some((c) => c.method === "PUT")).toBe(false);

    await user.clear(screen.getByRole("spinbutton", { name: "Tarif baris 1" }));
    await user.type(screen.getByRole("spinbutton", { name: "Tarif baris 1" }), "0.5");
    await user.click(screen.getByRole("button", { name: /Simpan tabel/ }));
    await waitFor(() => expect(calls.filter((c) => c.method === "PUT")).toHaveLength(1));
    expect((calls.find((c) => c.method === "PUT")?.body as { rows: Array<{ rate: string }> }).rows[0].rate).toBe("0.5");
  });

  it("menyimpan baris tabel yang diubah", async () => {
    const { calls } = mockApi({
      "/admin/payroll-tax": tax,
      "PUT /admin/payroll-tax/ter_a": { redirect: "/admin/payroll-tax", flash: [] },
    });
    const user = userEvent.setup();
    renderPage(<PayrollTaxPage />, { url: "/payroll-tax" });
    expect(await screen.findByText(/PP 58\/2023/)).toBeInTheDocument();

    await user.click(screen.getAllByRole("button", { name: /Ubah/ })[0]);
    await user.click(screen.getByRole("button", { name: /Simpan tabel/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "PUT" && c.path === "/admin/payroll-tax/ter_a")).toBe(true));
    const put = calls.find((c) => c.method === "PUT");
    expect((put?.body as { rows: unknown[] }).rows).toEqual([
      { upper_limit: "5400000", rate: "0" },
      { upper_limit: null, rate: "34" },
    ]);
  });
});

describe("halaman Komponen Gaji", () => {
  it("menampilkan komponen dan ringkasan pengaturan", async () => {
    mockApi({
      "/admin/payroll-components": {
        view: "admin.payroll-components.index",
        flash: [],
        data: {
          components: [
            {
              id: 1,
              code: "uang-makan",
              name: "Uang Makan",
              kind: "earning",
              kind_label: "Tunjangan",
              calculation: "per_present_day",
              calculation_label: "Per hari hadir",
              default_amount: 25000,
              is_fixed: false,
              is_taxable: true,
              applies_to_all: true,
              is_active: true,
              sort: 0,
              assignments_count: 0,
            },
          ],
          kinds: [
            { value: "earning", label: "Tunjangan" },
            { value: "deduction", label: "Potongan" },
          ],
          calculations: [
            { value: "fixed", label: "Tetap per bulan" },
            { value: "per_present_day", label: "Per hari hadir" },
            { value: "percent_of_base", label: "Persen gaji pokok" },
          ],
          settings: { "payroll.bpjs_kesehatan": true, "payroll.pph21": true, "payroll.pph21_method": "gross" },
          labels: { tax_methods: { gross: "Gross" }, absence: {}, late: {}, bpjs_bases: {} },
        },
      },
    });
    renderPage(<PayrollComponentsPage />, { url: "/payroll-components" });
    expect((await screen.findAllByText("Uang Makan")).length).toBeGreaterThan(0);
  });
});
