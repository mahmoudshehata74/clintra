import { describe, expect, it } from "vitest";
import { longestSideFor, scaledSize, sizeWords, sniffKind } from "./attachmentImage";

describe("scaledSize", () => {
  it("scales the longest side down to the limit, never up", () => {
    expect(scaledSize(4000, 3000, 2000)).toEqual({ width: 2000, height: 1500 });
    expect(scaledSize(3000, 4000, 2000)).toEqual({ width: 1500, height: 2000 });
    expect(scaledSize(1200, 800, 2000)).toEqual({ width: 1200, height: 800 });
    expect(scaledSize(10000, 1, 320)).toEqual({ width: 320, height: 1 });
  });

  it("gives an x-ray more room than a photo", () => {
    expect(longestSideFor("xray")).toBe(2600);
    expect(longestSideFor("photo")).toBe(2000);
  });
});

describe("sniffKind", () => {
  const bytes = (...values: (number | string)[]) =>
    new Uint8Array(values.flatMap((value) => (typeof value === "string" ? [...value].map((c) => c.charCodeAt(0)) : [value])));

  it("reads the type from the first bytes", () => {
    expect(sniffKind(bytes(0xff, 0xd8, 0xff, 0xe0))).toBe("jpeg");
    expect(sniffKind(bytes(0x89, "PNG", 0x0d, 0x0a))).toBe("png");
    expect(sniffKind(bytes("RIFF", 0, 0, 0, 0, "WEBP"))).toBe("webp");
    expect(sniffKind(bytes("%PDF-1.7"))).toBe("pdf");
    expect(sniffKind(bytes(0, 0, 0, 0x18, "ftypheic"))).toBe("heic");
    expect(sniffKind(bytes("GIF89a"))).toBeNull();
  });
});

it("says a size in words", () => {
  expect(sizeWords(3.2 * 1024 * 1024)).toBe("3.2 ميجا");
  expect(sizeWords(8 * 1024 * 1024)).toBe("8 ميجا");
  expect(sizeWords(850 * 1024)).toBe("850 كيلو");
});
