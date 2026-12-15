import { adminToApp, appToAdmin, bladeUrl, isDownload, linkHref } from "../routes";

describe("pemetaan alamat /admin ↔ /app", () => {
  it.each([
    ["/admin", "/app"],
    ["/admin/products", "/app/products"],
    ["/admin/products?search=kaos&page=2", "/app/products?search=kaos&page=2"],
    ["/admin/products/5", "/app/products/detail?id=5"],
    ["/admin/products/5/edit", "/app/products/detail/edit?id=5"],
    ["/admin/orders/po-deadlines/2026-12-01", "/app/orders/po-deadlines/detail?id=2026-12-01"],
    ["http://paketpas.test/admin/inbounds/12/edit", "/app/inbounds/detail/edit?id=12"],
  ])("%s → %s", (admin, app) => {
    expect(adminToApp(admin)).toBe(app);
  });

  it("unduhan dan alamat di luar admin tidak dipetakan", () => {
    expect(adminToApp("/admin/products/export")).toBeNull();
    expect(adminToApp("/admin/billing/invoices/4/pdf")).toBeNull();
    expect(adminToApp("/login")).toBeNull();
    expect(isDownload("/admin/disposals/3/surat-jalan")).toBe(true);
    expect(isDownload("/admin/disposals/3")).toBe(false);
  });

  it.each([
    ["/app", "/admin"],
    ["/app/products", "/admin/products"],
    ["/app/products/detail?id=5", "/admin/products/5"],
    ["/app/products/detail/edit?id=5&tab=stok", "/admin/products/5/edit?tab=stok"],
    ["/products/detail?id=9", "/admin/products/9"],
  ])("%s → %s", (app, admin) => {
    expect(appToAdmin(app)).toBe(admin);
  });

  it("bolak-balik menghasilkan alamat yang sama", () => {
    for (const path of ["/admin/products/5/edit", "/admin/returns/7/scan", "/admin/opnames/3/station/progress"]) {
      expect(appToAdmin(adminToApp(path) as string)).toBe(path);
    }
  });

  it("linkHref membuang basePath karena next/link menambahkannya sendiri", () => {
    expect(linkHref("/admin")).toBe("/");
    expect(linkHref("/admin/products/5")).toBe("/products/detail?id=5");
    expect(linkHref("/app/orders")).toBe("/orders");
    expect(linkHref("/admin/products/export")).toBe("/admin/products/export");
  });

  it("bladeUrl membuka halaman lama yang sama", () => {
    expect(bladeUrl("/app/products/detail", "?id=5")).toBe("/admin/products/5");
    expect(bladeUrl("/app/orders", "status=baru")).toBe("/admin/orders?status=baru");
  });
});
