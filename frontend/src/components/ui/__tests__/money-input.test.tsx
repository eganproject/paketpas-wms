import { useState } from "react";
import { describe, expect, it } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { MoneyInput, formatMoneyInput, parseMoneyInput } from "../money-input";

describe("formatMoneyInput", () => {
  it("memberi titik ribuan", () => {
    expect(formatMoneyInput("45000")).toBe("45.000");
    expect(formatMoneyInput(1250000)).toBe("1.250.000");
    expect(formatMoneyInput("")).toBe("");
    expect(formatMoneyInput(null)).toBe("");
    expect(formatMoneyInput("0")).toBe("0");
  });
  it("membaca angka desimal dari server", () => {
    expect(formatMoneyInput("45000.00")).toBe("45.000");
    expect(formatMoneyInput("45000.60")).toBe("45.001");
    expect(formatMoneyInput("1250.5", 2)).toBe("1.250,5");
    expect(formatMoneyInput("12.", 2)).toBe("12,");
    expect(formatMoneyInput("-1500", 0)).toBe("-1.500");
  });
});

describe("parseMoneyInput", () => {
  it("membuang awalan dan titik ribuan", () => {
    expect(parseMoneyInput("Rp 45.000")).toBe("45000");
    expect(parseMoneyInput("045")).toBe("45");
    expect(parseMoneyInput("")).toBe("");
  });
  it("koma menjadi desimal bila diizinkan", () => {
    expect(parseMoneyInput("1.250,5", 2)).toBe("1250.5");
    expect(parseMoneyInput("1,257", 2)).toBe("1.25");
    expect(parseMoneyInput(",5", 2)).toBe("0.5");
    expect(parseMoneyInput("1,5", 0)).toBe("15");
  });
  it("tanda minus hanya bila diizinkan", () => {
    expect(parseMoneyInput("-2.000", 0, true)).toBe("-2000");
    expect(parseMoneyInput("-2.000")).toBe("2000");
  });
});

function Harness({ initial = "" }: { initial?: string }) {
  const [value, setValue] = useState(initial);
  return (
    <>
      <MoneyInput aria-label="Harga" value={value} onValueChange={setValue} />
      <output data-testid="raw">{value}</output>
    </>
  );
}

describe("MoneyInput", () => {
  it("menampilkan format rupiah tetapi menyimpan angka mentah", async () => {
    render(<Harness />);
    const input = screen.getByLabelText("Harga");
    await userEvent.type(input, "45000");
    expect(input).toHaveValue("45.000");
    expect(screen.getByTestId("raw")).toHaveTextContent("45000");
    expect(screen.getByText("Rp")).toBeInTheDocument();
  });
  it("bisa dikosongkan lagi", async () => {
    render(<Harness initial="1500" />);
    const input = screen.getByLabelText("Harga");
    expect(input).toHaveValue("1.500");
    await userEvent.clear(input);
    expect(screen.getByTestId("raw")).toHaveTextContent("");
  });
});
