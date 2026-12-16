import { screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { FilterBar } from "../filter-bar";
import { mockApi, renderPage } from "@/test/render";
import { currentLocation } from "@/test/navigation";

const filters = [
  { kind: "select" as const, key: "supplier", label: "Pemasok", options: [{ value: "1", label: "PT Jaya" }], primary: true },
  { kind: "date" as const, label: "Tanggal" },
  { kind: "select" as const, key: "warehouse", label: "Gudang", options: [{ value: "2", label: "Gudang Surabaya" }] },
];

describe("FilterBar", () => {
  it("menampilkan filter aktif sebagai pil yang bisa dihapus satu per satu atau sekaligus", async () => {
    mockApi({});
    const u = userEvent.setup();
    renderPage(<FilterBar search="Cari…" filters={filters} chips={{ key: "status", chips: [{ value: "draft", label: "Draft" }] }} />, {
      url: "/purchase-orders?supplier=1&warehouse=2&from=2026-12-01&to=2026-12-05&status=draft&search=abc&page=3",
    });

    expect(screen.getByRole("button", { name: "Hapus filter Pemasok: PT Jaya" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Hapus filter Gudang: Gudang Surabaya" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /Hapus filter Tanggal: 1–5 Des 2026/ })).toBeInTheDocument();
    // Dua filter sekunder aktif ditandai di tombol Filter.
    expect(screen.getByRole("button", { name: "Filter lainnya (2 aktif)" })).toBeInTheDocument();

    await u.click(screen.getByRole("button", { name: "Hapus filter Gudang: Gudang Surabaya" }));
    expect(currentLocation()).toBe("/purchase-orders?supplier=1&from=2026-12-01&to=2026-12-05&status=draft&search=abc");

    await u.click(screen.getByRole("button", { name: "Reset semua" }));
    expect(currentLocation()).toBe("/purchase-orders");
  });

  it("tanggal bawaan hari ini tidak dihitung sebagai filter, semua tanggal dihitung", () => {
    mockApi({});
    renderPage(<FilterBar filters={[{ kind: "date", label: "Tanggal", defaultToday: true, primary: true }]} />, { url: "/inbounds?range=semua" });
    expect(screen.getByRole("button", { name: "Hapus filter Tanggal: semua" })).toBeInTheDocument();
  });

  it("bulan bawaan server tidak dihitung sebagai filter, bulan lain dihitung", () => {
    mockApi({});
    const def = [{ kind: "month" as const, key: "month", label: "Bulan", primary: true, fallback: "2026-12" }];
    const first = renderPage(<FilterBar filters={def} />, { url: "/overtimes?month=2026-12" });
    expect(screen.queryByRole("button", { name: /Hapus filter Bulan/ })).not.toBeInTheDocument();
    first.unmount();
    renderPage(<FilterBar filters={def} />, { url: "/overtimes?month=2026-11" });
    expect(screen.getByRole("button", { name: /Hapus filter Bulan: / })).toBeInTheDocument();
  });

  it("filter tersembunyi (mis. gudang bila hanya satu) tidak tampil", () => {
    mockApi({});
    renderPage(<FilterBar filters={[{ ...filters[2], primary: true, hidden: true }]} />, { url: "/x?warehouse=2" });
    expect(screen.queryByRole("button", { name: /Gudang/ })).not.toBeInTheDocument();
    expect(screen.queryByText("Reset semua")).not.toBeInTheDocument();
  });
});
