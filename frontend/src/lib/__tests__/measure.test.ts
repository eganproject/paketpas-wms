import { describe, expect, it } from "vitest";
import { cbmOf, cbmToVolume, formatVolume, formatWeight, volumeToCbm, volumetricKg, weightToKg } from "@/lib/measure";

describe("measure", () => {
  it("menghitung CBM dan berat volumetrik dari P×L×T", () => {
    expect(cbmOf(50, 40, 20)).toBeCloseTo(0.04);
    expect(cbmOf(50, "", 20)).toBeNull();
    expect(volumetricKg(0.04)).toBeCloseTo(6.6667, 3);
    expect(volumetricKg(0.04, 4000)).toBeCloseTo(10);
  });

  it("menampilkan volume dan berat menurut satuan pengaturan", () => {
    expect(formatVolume(0.125)).toBe("0,125 m³");
    expect(formatVolume(0.125, "liter")).toBe("125 L");
    expect(formatVolume(0.001, "cm3")).toBe("1.000 cm³");
    expect(formatVolume(1, "cft")).toBe("35,31 ft³");
    expect(formatWeight(1.5)).toBe("1,5 kg");
    expect(formatWeight(1.5, "gram")).toBe("1.500 g");
    expect(formatWeight(null)).toBe("-");
  });

  it("mengubah isian kapasitas ke m³ dan kg untuk disimpan", () => {
    expect(volumeToCbm(500, "liter")).toBeCloseTo(0.5);
    expect(cbmToVolume(0.5, "liter")).toBeCloseTo(500);
    expect(weightToKg(2, "ton")).toBeCloseTo(2000);
  });
});
