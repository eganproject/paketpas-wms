import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import ProductCreatePage from "../create/page";
import ProductEditPage from "../detail/edit/page";
import ProductImportPage from "../import/page";
import ProductLabelsPage from "../labels/page";
import ProductGroupEditPage from "../variants/detail/edit/page";
import ProductGroupShowPage from "../variants/detail/page";
import { currentLocation } from "@/test/navigation";
import { chooseOption, json, makeSession, mockApi, renderPage } from "@/test/render";

const catalog = [
  { id: 1, sku: "KAOS-H", name: "Kaos Hitam", unit: "pcs", stock: 10 },
  { id: 2, sku: "TOPI", name: "Topi", unit: "pcs", stock: 4 },
];

const createPage = { view: "admin.products.create", flash: [], data: { catalog } };

const editable = {
  id: 2,
  sku: "TOPI",
  barcode: null,
  name: "Topi",
  category: "Aksesoris",
  unit: "pcs",
  location: "R1",
  stock: 4,
  min_stock: 1,
  is_active: true,
  type: "single",
  option1: null,
  option2: null,
  cost: 15000,
  image_url: null,
  is_bundle: false,
  is_variant: false,
  group: null,
  bundle_components: [],
};

const group = {
  id: 5,
  name: "Kaos Polos",
  category: "Kaos",
  unit: "pcs",
  description: "Katun 30s",
  option1_name: "Warna",
  option2_name: "Ukuran",
  is_active: true,
  image_url: null,
  has_second_option: true,
};

const variant = (id: number, sku: string, label: string) => ({
  id,
  sku,
  name: `Kaos Polos - ${label}`,
  location: null,
  stock: 3,
  is_active: true,
  variant_label: label,
  image_url: null,
  stock_status: "aman",
  group,
});

const groupShow = {
  view: "admin.products.groups.show",
  flash: [],
  data: {
    group: { ...group, variants: [variant(41, "KP-M-L", "Merah / L"), variant(42, "KP-B-L", "Biru / L")] },
    committed: { "41": 2 },
    candidates: [{ id: 2, sku: "TOPI", name: "Topi" }],
  },
};

const labels = {
  view: "admin.products.labels",
  flash: [],
  data: {
    items: [{ id: 2, sku: "TOPI", name: "Topi", variant: "", copies: 1 }],
    catalog: [{ id: 2, sku: "TOPI", name: "Topi", is_variant: false, variant_label: "", group: null }],
    groups: [{ id: 5, name: "Kaos Polos", variants: [{ id: 41, sku: "KP-M-L", name: "Kaos Polos", variant: "Merah / L" }, { id: 42, sku: "KP-B-L", name: "Kaos Polos", variant: "Biru / L" }] }],
    layouts: {
      "a4-40": { key: "a4-40", label: "A4 – 40 label (4 × 10)", hint: "Label kecil", sheet: true, cols: 4, per_page: 40, gap_x: 0, stacked: false },
      "thermal-33x15-2": { key: "thermal-33x15-2", label: "Thermal 33 × 15 mm – 2 kolom", hint: "Rol 2 line", sheet: false, cols: 2, per_page: 2, gap_x: 2, stacked: false },
    },
    defaultLayout: "a4-40",
    maxLabels: 1000,
    maxCopies: 500,
  },
};

beforeEach(() => window.localStorage.clear());

describe("Tambah & ubah barang", () => {
  it("mengirim barang baru dan menampilkan galat validasi", async () => {
    const { calls } = mockApi({
      "/admin/products/create": createPage,
      "POST /admin/products": () => json(422, { message: "SKU sudah dipakai.", errors: { sku: ["SKU sudah dipakai."] } }),
    });
    const user = userEvent.setup();
    renderPage(<ProductCreatePage />, { url: "/products/create" });

    await user.type(await screen.findByLabelText(/Nama Barang/), "Kaos Putih");
    await user.type(screen.getByLabelText(/^SKU/), "KAOS-P");
    await user.click(screen.getByRole("button", { name: /Simpan Barang/ }));

    expect(await screen.findAllByText("SKU sudah dipakai.")).not.toHaveLength(0);
    const post = calls.find((c) => c.method === "POST" && c.path === "/admin/products");
    const body = post?.body as FormData;
    expect(body.get("name")).toBe("Kaos Putih");
    expect(body.get("sku")).toBe("KAOS-P");
    expect(body.get("type")).toBe("single");
  });

  it("membuat produk bervarian dari opsi variasi seperti di Seller Centre", async () => {
    const { calls } = mockApi({
      "/admin/products/create": createPage,
      "POST /admin/products/variants": { redirect: "/admin/products/variants/9", flash: { success: "Produk dibuat." } },
    });
    const user = userEvent.setup();
    renderPage(<ProductCreatePage />, { url: "/products/create" });

    await user.type(await screen.findByLabelText(/Nama Barang/), "Kaos Polos");
    await user.click(screen.getByLabelText(/Aktifkan variasi/));
    await user.type(screen.getByLabelText("Tambah opsi Warna"), "Hitam");
    await user.type(screen.getByLabelText("Tambah opsi Warna"), "Putih");
    await user.click(screen.getByRole("button", { name: /Tambah Variasi 2/ }));
    // Menempel daftar langsung menjadi beberapa opsi.
    await user.click(screen.getByLabelText("Tambah opsi Ukuran"));
    await user.paste("M, L");

    expect(screen.getByText(/4 dari 4 kombinasi aktif/)).toBeInTheDocument();
    await user.type(screen.getByLabelText("Awalan SKU"), "kaos");
    expect(screen.getByLabelText("SKU Hitam / M")).toHaveAttribute("placeholder", "KAOS-HITAM-M");
    await user.type(screen.getByLabelText("SKU Putih / L"), "KP-PTH-L");
    await user.click(screen.getByLabelText("Aktifkan varian Putih / M"));

    await user.click(screen.getByRole("button", { name: /Simpan Barang/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "POST" && c.path === "/admin/products/variants")).toBe(true));
    const body = calls.find((c) => c.path === "/admin/products/variants")?.body as FormData;
    expect(body.get("option1_name")).toBe("Warna");
    expect(body.get("option2_name")).toBe("Ukuran");
    expect(body.get("options1[1][value]")).toBe("Putih");
    expect(body.get("options2[1][value]")).toBe("L");
    expect(body.get("variants[0][sku]")).toBe("KAOS-HITAM-M");
    expect(body.get("variants[2][sku]")).toBe("KP-PTH-L");
    expect(body.get("variants[3][sku]")).toBeNull();
  });

  it("menolak opsi variasi kembar sebelum mengirim", async () => {
    const { calls } = mockApi({ "/admin/products/create": createPage });
    const user = userEvent.setup();
    renderPage(<ProductCreatePage />, { url: "/products/create" });

    await user.type(await screen.findByLabelText(/Nama Barang/), "Kaos");
    await user.click(screen.getByLabelText(/Aktifkan variasi/));
    await user.type(screen.getByLabelText("Tambah opsi Warna"), "Hitam");
    await user.type(screen.getByLabelText("Tambah opsi Warna"), "hitam");
    expect(screen.getAllByText("Opsi ini sudah ada.").length).toBeGreaterThan(0);
    await user.click(screen.getByRole("button", { name: /Simpan Barang/ }));
    expect(screen.getByText(/ditulis dua kali/)).toBeInTheDocument();
    expect(calls.some((c) => c.method === "POST")).toBe(false);
  });

  it("barang yang sudah punya stok tidak bisa dijadikan paket", async () => {
    const { calls } = mockApi({
      "/admin/products/2/edit": { view: "admin.products.edit", flash: [], data: { product: editable, catalog, locked_to_single: true } },
      "POST /admin/products/2": { redirect: "/admin/products/2", flash: { success: "Barang diperbarui." } },
    });
    const user = userEvent.setup();
    renderPage(<ProductEditPage />, { url: "/products/detail/edit?id=2" });

    expect(await screen.findByText(/tidak bisa dijadikan paket/)).toBeInTheDocument();
    expect(screen.queryByRole("radiogroup", { name: "Jenis barang" })).not.toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: /Simpan Perubahan/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "PUT" && c.path === "/admin/products/2")).toBe(true));
    await waitFor(() => expect(currentLocation()).toBe("/products/detail?id=2"));
  });
});

describe("Import barang", () => {
  it("meminta berkas sebelum mengirim", async () => {
    const { calls } = mockApi({ "/admin/products/import": { view: "admin.products.import", flash: [], data: { history: [] } } });
    const user = userEvent.setup();
    renderPage(<ProductImportPage />, { url: "/products/import" });
    await user.click(await screen.findByRole("button", { name: /Impor Sekarang/ }));
    expect(screen.getByText("Pilih berkas Excel yang akan diimport.")).toBeInTheDocument();
    expect(calls.some((c) => c.method === "POST")).toBe(false);
    expect(screen.getAllByRole("link", { name: /Unduh Template/ })[0]).toHaveAttribute("href", "/admin/products/import/template");
  });

  it("menampilkan galat dari berkas", async () => {
    mockApi({
      "/admin/products/import": { view: "admin.products.import", flash: [], data: { history: [] } },
      "POST /admin/products/import": () => json(422, { message: "Baris 3: SKU wajib diisi.", errors: { file: ["Baris 3: SKU wajib diisi.", "Baris 4: Nama wajib diisi."] } }),
    });
    const user = userEvent.setup();
    renderPage(<ProductImportPage />, { url: "/products/import" });
    const input = await screen.findByLabelText("Berkas Excel");
    await user.upload(input, new File(["a"], "barang.xlsx"));
    await user.click(screen.getByRole("button", { name: /Impor Sekarang/ }));
    expect(await screen.findByText("Baris 4: Nama wajib diisi.")).toBeInTheDocument();
  });
});

describe("Cetak label QR", () => {
  it("menambah semua varian dari produk induk dan menghitung total", async () => {
    mockApi({ "/admin/products/labels": labels });
    const user = userEvent.setup();
    renderPage(<ProductLabelsPage />, { url: "/products/labels?ids[]=2" });

    expect(await screen.findByText("TOPI")).toBeInTheDocument();
    const picker = screen.getByRole("combobox", { name: "Cari barang untuk dicetak" });
    await user.type(picker, "kaos");
    await user.click(screen.getByRole("option", { name: /Kaos Polos — semua varian \(2\)/ }));

    expect(screen.getByText("KP-M-L")).toBeInTheDocument();
    expect(screen.getByText("KP-B-L")).toBeInTheDocument();
    expect(screen.getByText("3 barang")).toBeInTheDocument();

    const form = picker.closest("form") as HTMLFormElement;
    expect(form).toHaveAttribute("action", "/admin/products/labels/pdf");
    expect(form).toHaveAttribute("target", "_blank");
    expect(within(form).getByDisplayValue("token")).toHaveAttribute("name", "_token");
  });

  it("ids[] diteruskan ke Laravel tanpa kurung ganda", async () => {
    const { calls } = mockApi({ "/admin/products/labels": labels });
    renderPage(<ProductLabelsPage />, { url: "/products/labels?ids[]=2&ids[]=3" });
    await screen.findByText("TOPI");
    const get = calls.find((c) => c.path === "/admin/products/labels");
    expect(get?.search.getAll("ids[]")).toEqual(["2", "3"]);
  });

  it("rol berkolom menampilkan jarak kolom dan petunjuk Zebra; terlalu banyak label menonaktifkan tombol", async () => {
    mockApi({ "/admin/products/labels": labels });
    const user = userEvent.setup();
    renderPage(<ProductLabelsPage />, { url: "/products/labels" });
    await screen.findByText("TOPI");

    await user.click(screen.getByRole("radio", { name: /Thermal 33 × 15 mm – 2 kolom/ }));
    expect(screen.getByLabelText(/Jarak antar kolom/)).toHaveValue(2);
    expect(screen.getByText(/Zebra ZD230/)).toBeInTheDocument();
    expect(window.localStorage.getItem("qr-label-layout")).toBe("thermal-33x15-2");

    const copies = screen.getByLabelText("Jumlah label TOPI");
    await user.clear(copies);
    await user.type(copies, "1001");
    expect(screen.getByText(/Maksimal 1\.000 label sekali cetak/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /Buat PDF Label/ })).toBeDisabled();
  });

  it("barcode garis dan isi barcode pabrik ikut dikirim dan diingat", async () => {
    mockApi({ "/admin/products/labels": labels });
    const user = userEvent.setup();
    renderPage(<ProductLabelsPage />, { url: "/products/labels" });
    await screen.findByText("TOPI");

    await user.click(screen.getByRole("radio", { name: /Barcode garis/ }));
    expect(window.localStorage.getItem("qr-label-code")).toBe("barcode");
    expect(screen.getByText("Posisi tulisan SKU & nama").closest("fieldset")).toHaveClass("hidden");
    const form = screen.getByRole("button", { name: /Buat PDF Label/ }).closest("form") as HTMLFormElement;
    expect(new FormData(form).get("code")).toBe("barcode");
    expect(new FormData(form).get("content")).toBe("sku");
  });
});

describe("Produk bervarian", () => {
  it("menampilkan varian dan melepas varian setelah konfirmasi", async () => {
    const { calls } = mockApi({
      "/admin/products/variants/5": groupShow,
      "DELETE /admin/products/variants/5/variants/41": { redirect: "/app/products/variants/detail?id=5", flash: { success: "KP-M-L dilepas." } },
    });
    const user = userEvent.setup();
    renderPage(<ProductGroupShowPage />, { url: "/products/variants/detail?id=5" });

    expect((await screen.findAllByText("Merah / L")).length).toBeGreaterThan(0);
    expect(screen.getByText("Variasi: Warna × Ukuran")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: /Cetak QR Varian/ })).toHaveAttribute("href", "/products/labels?group=5");

    await user.click(screen.getAllByRole("button", { name: "Lepas KP-M-L dari produk" })[0]);
    const dialog = await screen.findByRole("dialog");
    await user.click(within(dialog).getByRole("button", { name: "Lepas" }));
    await waitFor(() => expect(calls.some((c) => c.method === "DELETE" && c.path === "/admin/products/variants/5/variants/41")).toBe(true));
    // Redirect "back" tidak membuat halaman dimuat ulang.
    expect(currentLocation()).toBe("/products/variants/detail?id=5");
  });

  it("menggabungkan barang yang ada sebagai varian", async () => {
    const { calls } = mockApi({
      "/admin/products/variants/5": groupShow,
      "POST /admin/products/variants/5/attach": () => json(422, { message: "Varian Merah / L sudah ada di Kaos Polos.", errors: { option1: ["Varian Merah / L sudah ada di Kaos Polos."] } }),
    });
    const user = userEvent.setup();
    renderPage(<ProductGroupShowPage />, { url: "/products/variants/detail?id=5" });
    await screen.findAllByText("Merah / L");

    const form = within(screen.getByRole("button", { name: /Jadikan Varian/ }).closest("form") as HTMLFormElement);
    await chooseOption(user, form.getByLabelText(/^Barang/), "TOPI — Topi");
    await user.type(form.getByLabelText(/^Warna/), "Merah");
    await user.type(form.getByLabelText(/^Ukuran/), "L");
    await user.click(form.getByRole("button", { name: /Jadikan Varian/ }));

    expect(await screen.findByText("Varian Merah / L sudah ada di Kaos Polos.")).toBeInTheDocument();
    expect(calls.find((c) => c.path === "/admin/products/variants/5/attach")?.body).toEqual({ product_id: "2", option1: "Merah", option2: "L" });
  });

  it("tanpa izin ubah/hapus tombolnya disembunyikan", async () => {
    mockApi({ "/admin/products/variants/5": groupShow }, makeSession({}, ["products.view"]));
    renderPage(<ProductGroupShowPage />, { url: "/products/variants/detail?id=5" });
    await screen.findAllByText("Merah / L");
    expect(screen.queryByRole("button", { name: /Hapus/ })).not.toBeInTheDocument();
    expect(screen.queryByText("Gabungkan Barang yang Ada")).not.toBeInTheDocument();
    expect(screen.queryByText("Tambah Varian Baru")).not.toBeInTheDocument();
  });

  it("mengubah variasi: ganti nama opsi tetap memakai SKU lama, opsi baru jadi SKU baru", async () => {
    const existing = (id: number, option1: string, option2: string, sku: string, stock: number) => ({
      id,
      option1,
      option2,
      sku,
      barcode: null,
      location: null,
      min_stock: 0,
      units_per_carton: null,
      cost: null,
      stock,
      is_active: true,
    });
    const { calls } = mockApi({
      "/admin/products/variants/5/edit": {
        view: "admin.products.groups.edit",
        flash: [],
        data: {
          group,
          options: { option1: [{ value: "Merah", image_url: null }, { value: "Biru", image_url: null }], option2: [{ value: "L" }] },
          variants: [existing(41, "Merah", "L", "KP-M-L", 7), existing(42, "Biru", "L", "KP-B-L", 3)],
          location_codes: ["A-01-01", "A-01-02"],
        },
      },
      "POST /admin/products/variants/5": { redirect: "/admin/products/variants/5", flash: { success: "Variasi disimpan." } },
    });
    const user = userEvent.setup();
    renderPage(<ProductGroupEditPage />, { url: "/products/variants/detail/edit?id=5" });

    // Stok lama tampil di tabel.
    expect(await screen.findByDisplayValue("KP-M-L")).toBeInTheDocument();
    expect(screen.getByText("7")).toBeInTheDocument();
    // Modul Lokasi Rak aktif: kolom lokasi menyarankan kode rak.
    expect(screen.getByRole("columnheader", { name: "Rak Utama" })).toBeInTheDocument();
    expect(document.querySelectorAll("#location-code-options option")).toHaveLength(2);
    expect(screen.getByLabelText("Lokasi rak Merah / L")).toHaveAttribute("list", "location-code-options");

    const merah = screen.getByDisplayValue("Merah");
    await user.clear(merah);
    await user.type(merah, "Maroon");
    await user.type(screen.getByLabelText("Tambah opsi Ukuran"), "XL");

    // Tabel: Maroon/L (SKU lama), Maroon/XL & Biru/XL (baru, saran SKU).
    expect(screen.getByLabelText("SKU Maroon / L")).toHaveValue("KP-M-L");
    expect(screen.getByLabelText("SKU Maroon / XL")).toHaveAttribute("placeholder", "KP-MAROON-XL");
    await user.click(screen.getByLabelText("Aktifkan varian Biru / XL"));

    // Atur sekaligus: stok minimum ke semua varian.
    await user.type(screen.getByLabelText("Stok minimum sekaligus"), "5");
    await user.click(screen.getByRole("button", { name: "Terapkan" }));
    expect(screen.getByLabelText("Stok minimum Biru / L")).toHaveValue(5);

    await user.click(screen.getByRole("button", { name: /Simpan Perubahan/ }));
    await waitFor(() => expect(calls.some((c) => c.method === "PUT" && c.path === "/admin/products/variants/5")).toBe(true));
    const body = calls.find((c) => c.method === "PUT")?.body as FormData;
    expect(body.get("structure")).toBe("1");
    expect(body.get("option2_name")).toBe("Ukuran");
    expect(body.get("options1[0][value]")).toBe("Maroon");
    expect(body.get("options1[0][original]")).toBe("Merah");
    expect(body.get("options2[1][value]")).toBe("XL");
    // Maroon/L, Maroon/XL, Biru/L — Biru/XL dimatikan dan tidak dikirim.
    expect(body.get("variants[0][id]")).toBe("41");
    expect(body.get("variants[0][option1]")).toBe("Maroon");
    expect(body.get("variants[1][sku]")).toBe("KP-MAROON-XL");
    expect(body.get("variants[1][id]")).toBeNull();
    expect(body.get("variants[2][id]")).toBe("42");
    expect(body.get("variants[3][sku]")).toBeNull();
    expect(body.get("variants[2][min_stock]")).toBe("5");
    await waitFor(() => expect(currentLocation()).toBe("/products/variants/detail?id=5"));
  });

});
