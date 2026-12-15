import { ApiError, buildUrl, request, toFormData } from "../api";

describe("buildUrl", () => {
  it("mengabaikan nilai kosong dan menulis array sebagai key[]", () => {
    expect(buildUrl("/admin/products", { search: "kaos", page: 2, empty: "", nothing: null, ids: [1, 2], active: true, off: false })).toBe(
      "/admin/products?search=kaos&page=2&ids%5B%5D=1&ids%5B%5D=2&active=1",
    );
  });

  it("menggabungkan query yang sudah ada", () => {
    expect(buildUrl("/admin/orders?status=baru", { page: 3 })).toBe("/admin/orders?status=baru&page=3");
  });
});

describe("toFormData", () => {
  it("objek bertingkat menjadi key[sub] dan boolean menjadi 1/0", () => {
    const form = toFormData({ name: "Kaos", active: true, items: [{ product_id: 3, qty: 2 }], tags: ["a", "b"], note: null });
    expect(form.get("name")).toBe("Kaos");
    expect(form.get("active")).toBe("1");
    expect(form.get("items[0][product_id]")).toBe("3");
    expect(form.get("items[0][qty]")).toBe("2");
    expect(form.getAll("tags[]")).toEqual(["a", "b"]);
    expect(form.get("note")).toBe("");
  });
});

describe("request", () => {
  const fetchMock = vi.fn();
  beforeEach(() => {
    fetchMock.mockReset();
    vi.stubGlobal("fetch", fetchMock);
    document.cookie = "XSRF-TOKEN=abc%3D";
  });
  afterEach(() => vi.unstubAllGlobals());

  const json = (status: number, body: unknown) =>
    new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } });

  it("mengirim header tampilan baru dan token CSRF", async () => {
    fetchMock.mockResolvedValueOnce(json(200, { view: "x", data: {} }));
    await request("POST", "/admin/products", { name: "A" });
    const [, init] = fetchMock.mock.calls[0];
    expect(init.headers["X-Paketpas-Client"]).toBe("next");
    expect(init.headers["X-XSRF-TOKEN"]).toBe("abc=");
    expect(init.credentials).toBe("same-origin");
  });

  it("422 menjadi ApiError dengan daftar kesalahan", async () => {
    fetchMock.mockResolvedValueOnce(json(422, { message: "Data belum benar.", errors: { name: ["Nama wajib diisi."] } }));
    const error = (await request("POST", "/admin/products", {}).catch((e: unknown) => e)) as ApiError;
    expect(error).toBeInstanceOf(ApiError);
    expect(error.isValidation).toBe(true);
    expect(error.errors.name[0]).toBe("Nama wajib diisi.");
  });

  it("423 ditandai sebagai mode baca saja", async () => {
    fetchMock.mockResolvedValueOnce(json(423, { message: "Langganan berakhir.", read_only: true }));
    const error = (await request("POST", "/admin/products", {}).catch((e: unknown) => e)) as ApiError;
    expect(error.isReadOnly).toBe(true);
  });
});
