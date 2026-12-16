import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import ImportsPage from "../page";
import BatchesPage from "../batches/page";
import ImportDetailPage from "../detail/page";
import CreateImportPage from "../create/page";
import DailyPage from "../daily/page";
import CouriersPage from "../couriers/page";
import { makeSession, mockApi, renderPage } from "@/test/render";
import { currentLocation } from "@/test/navigation";
import { meta, order } from "../../orders/__tests__/fixtures";
import { uploadImportFile } from "@/components/imports/upload";

vi.mock("@/components/imports/upload", async (importOriginal) => {
  const actual = await importOriginal<typeof import("@/components/imports/upload")>();
  return { ...actual, uploadImportFile: vi.fn() };
});

const batch = (extra: Record<string, unknown> = {}) => ({
  id: 3,
  filename: "tiktok-desember.xlsx",
  source: "tiktok",
  row_count: 12,
  order_count: 10,
  item_count: 14,
  unmatched_sku_count: 2,
  failed_row_count: 1,
  skipped_count: 0,
  detected_columns: ["Tracking ID", "Seller SKU"],
  created_at: "2026-12-15T02:00:00Z",
  user: { id: 1, name: "Admin" },
  failure_summary: [{ reason: "Resi kosong", total: 1 }],
  ...extra,
});

describe("Import Resi", () => {
  it("menampilkan ringkasan dan daftar resi, saringan masuk ke URL", async () => {
    mockApi({
      "/admin/imports": {
        view: "admin.imports.index",
        flash: [],
        data: { orders: { data: [order(1), order(2, { unmatched_skus: ["ASING"], is_fully_matched: false })], meta: meta(2) }, marketplaces: ["TikTok Shop"], couriers: ["JNE"], summary: { orders: 2, items: 3, unmatched: 1, batches: 1 } },
      },
    });
    const user = userEvent.setup();
    renderPage(<ImportsPage />, { url: "/imports" });
    const list = await screen.findByRole("list", { name: "Daftar resi" });
    expect(within(list).getAllByText("JX00001").length).toBeGreaterThan(0);
    expect(screen.getByRole("navigation", { name: "Bagian Import Resi" })).toBeInTheDocument();
    await user.selectOptions(screen.getByRole("combobox", { name: "Ekspedisi" }), "JNE");
    await waitFor(() => expect(currentLocation()).toBe("/imports?courier=JNE"));
  });
});

describe("Riwayat import", () => {
  it("menghapus batch setelah konfirmasi", async () => {
    const { calls } = mockApi({
      "/admin/imports/batches": { view: "admin.imports.batches", flash: [], data: { imports: { data: [batch()], meta: meta(1) } } },
      "DELETE /admin/imports/3": { redirect: "/admin/imports/batches", flash: { success: "Data import dihapus." } },
    });
    const user = userEvent.setup();
    renderPage(<BatchesPage />, { url: "/imports/batches" });
    expect((await screen.findAllByText("tiktok-desember.xlsx")).length).toBeGreaterThan(0);
    expect(screen.getAllByRole("link", { name: "1 gagal" })[0]).toHaveAttribute("href", "/admin/imports/3/failures");
    await user.click(screen.getAllByRole("button", { name: "Hapus tiktok-desember.xlsx" })[0]);
    const dialog = await screen.findByRole("alertdialog").catch(() => screen.findByRole("dialog"));
    expect(within(dialog).getByText("Hapus data import ini?")).toBeInTheDocument();
    await user.click(within(dialog).getByRole("button", { name: "Hapus" }));
    await waitFor(() => expect(calls.some((c) => c.method === "DELETE" && c.path === "/admin/imports/3")).toBe(true));
  });

  it("tanpa izin hapus, tombol hapus tidak tampil", async () => {
    mockApi({ "/admin/imports/batches": { view: "admin.imports.batches", flash: [], data: { imports: { data: [batch()], meta: meta(1) } } } }, makeSession({}, ["imports.view"]));
    renderPage(<BatchesPage />, { url: "/imports/batches" });
    await screen.findAllByText("tiktok-desember.xlsx");
    expect(screen.queryByRole("button", { name: "Hapus tiktok-desember.xlsx" })).not.toBeInTheDocument();
  });

  it("riwayat kosong menampilkan pesan", async () => {
    mockApi({ "/admin/imports/batches": { view: "admin.imports.batches", flash: [], data: { imports: { data: [], meta: meta(0) } } } });
    renderPage(<BatchesPage />, { url: "/imports/batches" });
    expect(await screen.findByText("Belum ada riwayat import")).toBeInTheDocument();
  });
});

describe("Detail import", () => {
  it("memuat batch dari id dan menampilkan alasan gagal serta resi", async () => {
    const { calls } = mockApi({
      "/admin/imports/3": { view: "admin.imports.show", flash: [], data: { import: batch(), orders: { data: [order(1)], meta: meta(1) } } },
    });
    renderPage(<ImportDetailPage />, { url: "/imports/detail?id=3" });
    expect((await screen.findAllByText("tiktok-desember.xlsx")).length).toBeGreaterThan(0);
    expect(calls[0].path).toBe("/admin/imports/3");
    expect(screen.getAllByText(/Resi kosong/).length).toBeGreaterThan(0);
    expect(screen.getByRole("link", { name: /Unduh Gagal Import/ })).toHaveAttribute("href", "/admin/imports/3/failures");
    expect(within(screen.getByRole("list", { name: "Resi pada berkas ini" })).getAllByText("JX00001").length).toBeGreaterThan(0);
  });
});

describe("Unggah berkas resi", () => {
  it("menolak berkas dengan ekstensi salah tanpa mengunggah", async () => {
    mockApi({});
    const user = userEvent.setup({ applyAccept: false });
    const { container } = renderPage(<CreateImportPage />, { url: "/imports/create" });
    await screen.findByRole("button", { name: /Proses Berkas/ });
    await user.upload(container.querySelector('input[type="file"]') as HTMLInputElement, new File(["x"], "foto.png"));
    await user.click(screen.getByRole("button", { name: /Proses Berkas/ }));
    expect(await screen.findByText(/Berkas harus berakhiran .xlsx/)).toBeInTheDocument();
    expect(uploadImportFile).not.toHaveBeenCalled();
  });

  it("berhasil mengunggah lalu pindah ke halaman detail import", async () => {
    vi.mocked(uploadImportFile).mockResolvedValueOnce({ status: 200, data: { redirect: "http://localhost/admin/imports/7", message: "ok" } });
    mockApi({});
    const user = userEvent.setup();
    const { container } = renderPage(<CreateImportPage />, { url: "/imports/create" });
    await screen.findByRole("button", { name: /Proses Berkas/ });
    await user.upload(container.querySelector('input[type="file"]') as HTMLInputElement, new File(["x"], "tiktok.xlsx"));
    await user.click(screen.getByRole("button", { name: /Proses Berkas/ }));
    await waitFor(() => expect(currentLocation()).toBe("/imports/detail?id=7"));
  });

  it("galat validasi dari server ditampilkan", async () => {
    vi.mocked(uploadImportFile).mockResolvedValueOnce({ status: 422, data: { message: "Data tidak valid.", errors: { file: ["Kolom Tracking ID tidak ditemukan."] } } });
    mockApi({});
    const user = userEvent.setup();
    const { container } = renderPage(<CreateImportPage />, { url: "/imports/create" });
    await screen.findByRole("button", { name: /Proses Berkas/ });
    await user.upload(container.querySelector('input[type="file"]') as HTMLInputElement, new File(["x"], "tiktok.xlsx"));
    await user.click(screen.getByRole("button", { name: /Proses Berkas/ }));
    expect(await screen.findByText("Kolom Tracking ID tidak ditemukan.")).toBeInTheDocument();
  });

  it("tanpa izin import, form unggah tidak tampil", async () => {
    mockApi({}, makeSession({}, ["imports.view"]));
    renderPage(<CreateImportPage />, { url: "/imports/create" });
    await waitFor(() => expect(screen.queryByRole("button", { name: /Proses Berkas/ })).not.toBeInTheDocument());
  });
});

const stage = { awaiting: 3, checked: 1, shipped: 5, cancelled: 1, total: 10 };

describe("Laporan harian", () => {
  it("menampilkan baris per tanggal, ekspor membawa saringan", async () => {
    mockApi({
      "/admin/imports/daily": {
        view: "admin.imports.daily",
        flash: [],
        data: {
          filters: { range: { from: "2026-12-01", to: "2026-12-15" }, search: null, courier: "JNE" },
          rows: { data: [{ date: "2026-12-15", units: 14, couriers: 1, ...stage }], meta: meta(1) },
          summary: { days: 1, period_days: 15, orders: 10, average_per_day: 10, units: 14, ...stage },
          couriers: ["JNE"],
        },
      },
    });
    renderPage(<DailyPage />, { url: "/imports/daily?courier=JNE" });
    expect((await screen.findAllByText(/15 Des/)).length).toBeGreaterThan(0);
    expect(screen.getByRole("link", { name: /Unduh|Excel|Ekspor/ })).toHaveAttribute("href", "/admin/imports/daily/export?courier=JNE");
  });
});

describe("Per ekspedisi", () => {
  it("menampilkan ekspedisi dengan tautan ke resi yang membawa rentang", async () => {
    mockApi({
      "/admin/imports/couriers": {
        view: "admin.imports.couriers",
        flash: [],
        data: {
          range: { from: "2026-12-01", to: "2026-12-15" },
          couriers: { data: [{ courier: "JNE", units: 14, ...stage }], meta: meta(1) },
          totals: { couriers: 1, orders: 10, units: 14, ...stage },
        },
      },
    });
    renderPage(<CouriersPage />, { url: "/imports/couriers?from=2026-12-01&to=2026-12-15" });
    expect((await screen.findAllByText("JNE")).length).toBeGreaterThan(0);
    const links = screen.getAllByRole("link").map((a) => a.getAttribute("href") ?? "");
    expect(links.some((href) => href.startsWith("/orders?") && href.includes("courier=JNE") && href.includes("from=2026-12-01"))).toBe(true);
  });
});
