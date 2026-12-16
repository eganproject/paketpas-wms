import { dateInputValue, formatDate, formatNumber, formatPercent, formatRelative, formatRupiah, formatRupiahShort, toNumber } from "../format";

describe("format angka dan tanggal", () => {
  it("angka gaya Indonesia", () => {
    expect(formatNumber(1234567)).toBe("1.234.567");
    expect(formatNumber("12.5")).toBe("12,5");
    expect(formatNumber(null)).toBe("0");
    expect(toNumber("abc")).toBeNull();
  });

  it("rupiah", () => {
    expect(formatRupiah(15000)).toBe("Rp 15.000");
    expect(formatRupiah(null)).toBe("-");
    expect(formatRupiahShort(2840000)).toBe("Rp 2,84 jt");
    expect(formatRupiahShort(1200000000)).toBe("Rp 1,2 M");
    expect(formatPercent(12.345, 1)).toBe("12,3%");
  });

  it("tanggal di zona Asia/Jakarta", () => {
    expect(formatDate("2026-12-15")).toBe("15 Des 2026");
    // 20:00 UTC = 03:00 WIB keesokan harinya
    expect(formatDate("2026-12-15T20:00:00Z")).toBe("16 Des 2026");
    expect(formatDate(null)).toBe("-");
  });

  it("waktu relatif", () => {
    const now = new Date("2026-12-15T10:00:00Z");
    expect(formatRelative("2026-12-15T09:59:30Z", now)).toBe("baru saja");
    expect(formatRelative("2026-12-15T09:30:00Z", now)).toBe("30 menit lalu");
    expect(formatRelative("2026-12-14T09:00:00Z", now)).toBe("kemarin");
  });

  it("nilai input tanggal memakai hari di Jakarta", () => {
    expect(dateInputValue("2026-12-16")).toBe("2026-12-16");
    expect(dateInputValue("2026-12-16T06:30:00+07:00")).toBe("2026-12-16");
    expect(dateInputValue("2026-12-15T17:00:00Z")).toBe("2026-12-16");
    expect(dateInputValue(null)).toBe("");
  });
});
