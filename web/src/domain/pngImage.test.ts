import { inflateSync } from "node:zlib";
import { expect, it } from "vitest";
import { demoPicture, makePng } from "./pngImage";

it("makes a PNG a decoder reads back pixel for pixel", () => {
  const png = makePng(3, 2, (x, y) => [x * 10, y * 20, 7]);
  expect([...png.slice(0, 8)]).toEqual([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);
  const view = new DataView(png.buffer);
  expect([view.getUint32(16), view.getUint32(20)]).toEqual([3, 2]);
  // The IDAT chunk follows the 13-byte IHDR (8 + 4 + 4 + 13 + 4).
  const idatLength = view.getUint32(33);
  const pixels = inflateSync(png.slice(41, 41 + idatLength));
  expect([...pixels]).toEqual([0, 0, 0, 7, 10, 0, 7, 20, 0, 7, 0, 0, 20, 7, 10, 20, 7, 20, 20, 7]);
});

it("draws the demo picture at the size asked", () => {
  const png = demoPicture(40, 30);
  const view = new DataView(png.buffer);
  expect([view.getUint32(16), view.getUint32(20)]).toEqual([40, 30]);
});
