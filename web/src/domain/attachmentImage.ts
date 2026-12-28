/**
 * How an attachment's image is redrawn before it is saved
 * (docs/design-phase-2-4.md, P7): the longest side at most 2000 px (2600
 * for an x-ray, whose detail matters), never enlarged; a 320 px thumbnail;
 * JPEG at 0.85, which also drops EXIF and the place the photo was taken.
 * Pure, so the sizes are tested without a browser.
 */

export const ATTACHMENT_MAX_BYTES = 8 * 1024 * 1024;
export const THUMB_MAX_BYTES = 60 * 1024;
export const JPEG_QUALITY = 0.85;
export const THUMB_LONGEST_SIDE = 320;

export function longestSideFor(kind: string): number {
  return kind === "xray" ? 2600 : 2000;
}

/** The size an image is drawn at: its own, or scaled down so its longest side is `longest`; whole pixels, at least 1. */
export function scaledSize(width: number, height: number, longest: number): { width: number; height: number } {
  const scale = Math.min(1, longest / Math.max(width, height));
  return { width: Math.max(1, Math.round(width * scale)), height: Math.max(1, Math.round(height * scale)) };
}

/** What a picked file is, from its first bytes: an image the browser may draw, a PDF kept as it is, or neither. */
export function sniffKind(head: Uint8Array): "jpeg" | "png" | "webp" | "pdf" | "heic" | null {
  const ascii = (from: number, to: number) => String.fromCharCode(...head.slice(from, to));
  if (head[0] === 0xff && head[1] === 0xd8 && head[2] === 0xff) return "jpeg";
  if (head[0] === 0x89 && ascii(1, 4) === "PNG") return "png";
  if (ascii(0, 4) === "RIFF" && ascii(8, 12) === "WEBP") return "webp";
  if (ascii(0, 5) === "%PDF-") return "pdf";
  if (ascii(4, 8) === "ftyp" && ["heic", "heix", "mif1", "msf1", "hevc"].includes(ascii(8, 12))) return "heic";
  return null;
}

/** "3.2 ميجا" / "850 كيلو": a size in the words screen 29 uses. */
export function sizeWords(bytes: number): string {
  return bytes >= 1024 * 1024 ? `${(bytes / (1024 * 1024)).toFixed(1).replace(/\.0$/, "")} ميجا` : `${Math.max(1, Math.round(bytes / 1024))} كيلو`;
}
