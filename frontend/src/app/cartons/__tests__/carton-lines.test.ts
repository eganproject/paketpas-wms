import { describe, expect, it } from "vitest";
import { lineRow, lineSummary, rowQuantity, rowsPayload, type CatalogItem } from "@/components/inbounds/line-items";

const catalog: CatalogItem[] = [
  { id: 1, sku: "MIE-01", name: "Mie Goreng", unit: "pcs", stock: 0, is_bundle: false, units_per_carton: 40 },
  { id: 2, sku: "SBN-01", name: "Sabun", unit: "botol", stock: 0, is_bundle: false, units_per_carton: null },
];

describe("baris penerimaan per koli", () => {
  it("menghitung total pcs dari koli × isi + pcs lepas", () => {
    const row = lineRow({ product_id: 1, cartons: 3, loose: 5, quantity: 1 });
    expect(rowQuantity(row, catalog, "inbound")).toBe(125);
    expect(rowsPayload([row], "inbound", catalog)[0]).toMatchObject({ quantity: 125, carton_quantity: 3, loose_quantity: 5 });
  });

  it("barang tanpa isi per koli tetap memakai jumlah biasa", () => {
    const row = lineRow({ product_id: 2, quantity: 7 });
    expect(rowQuantity(row, catalog, "inbound")).toBe(7);
    expect(rowsPayload([row], "inbound", catalog)[0]).not.toHaveProperty("carton_quantity");
  });

  it("barang keluar tidak memakai koli", () => {
    const row = lineRow({ product_id: 1, cartons: 3, quantity: 2 });
    expect(rowQuantity(row, catalog, "outbound")).toBe(2);
  });

  it("ringkasan menjumlah koli dan pcs", () => {
    const summary = lineSummary([lineRow({ product_id: 1, cartons: 2, loose: 0 }), lineRow({ product_id: 2, quantity: 4 })], catalog, "inbound");
    expect(summary.total).toBe(84);
    expect(summary.cartons).toBe(2);
  });
});
