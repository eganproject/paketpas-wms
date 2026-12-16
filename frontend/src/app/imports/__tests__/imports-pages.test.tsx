import { screen } from "@testing-library/react";
import DailyPage from "../daily/page";
import CouriersPage from "../couriers/page";
import { mockApi, renderPage } from "@/test/render";
import { meta } from "../../orders/__tests__/fixtures";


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
