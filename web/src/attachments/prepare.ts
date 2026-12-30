import {
  ATTACHMENT_MAX_BYTES,
  JPEG_QUALITY,
  longestSideFor,
  scaledSize,
  sniffKind,
  THUMB_LONGEST_SIDE,
  THUMB_MAX_BYTES,
} from "../domain/attachmentImage";
import type { AttachmentMime } from "../db/types";

/** Why a picked file cannot be attached; each has its line (screens/patient/strings.ts). */
export const PrepareError = {
  /** Not an image the browser can draw, nor a PDF. */
  Unsupported: "attachment_unsupported",
  /** A HEIC photo this browser cannot draw. */
  Heic: "attachment_heic",
  /** Over 8 MB (a PDF, or an image still over after redrawing). */
  TooLarge: "attachment_too_large",
} as const;

/** A file ready to store: its bytes as saved, its thumbnail, and what the metadata row records. */
export interface PreparedFile {
  file: Blob;
  thumb: Blob | null;
  mime: AttachmentMime;
  size: number;
  sha256: string;
  width: number | null;
  height: number | null;
}

/** Lower-case hex SHA-256 of the bytes, as the server checks them. */
export async function sha256Hex(blob: Blob): Promise<string> {
  const digest = await crypto.subtle.digest("SHA-256", await blob.arrayBuffer());
  return [...new Uint8Array(digest)].map((byte) => byte.toString(16).padStart(2, "0")).join("");
}

async function drawJpeg(image: ImageBitmap, longest: number, quality: number): Promise<{ blob: Blob; width: number; height: number }> {
  const { width, height } = scaledSize(image.width, image.height, longest);
  const canvas = document.createElement("canvas");
  canvas.width = width;
  canvas.height = height;
  const context = canvas.getContext("2d");
  if (!context) {
    throw new Error(PrepareError.Unsupported);
  }
  // A white ground under a transparent PNG, as JPEG has no transparency.
  context.fillStyle = "#ffffff";
  context.fillRect(0, 0, width, height);
  context.drawImage(image, 0, 0, width, height);
  const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, "image/jpeg", quality));
  if (!blob) {
    throw new Error(PrepareError.Unsupported);
  }
  return { blob, width, height };
}

/** A thumbnail under the server's 60 KB: lower quality until it fits. */
async function drawThumb(image: ImageBitmap): Promise<Blob | null> {
  for (const quality of [0.8, 0.6, 0.4]) {
    const { blob } = await drawJpeg(image, THUMB_LONGEST_SIDE, quality);
    if (blob.size <= THUMB_MAX_BYTES) {
      return blob;
    }
  }
  return null;
}

/**
 * Prepares a picked or photographed file (docs/design-phase-2-4.md, P7): an
 * image is redrawn as a JPEG (the longest side 2000 px, 2600 for an x-ray,
 * quality 0.85 — dropping EXIF and location) with a 320 px thumbnail; a
 * PDF is kept as it is, up to 8 MB. The type is read from the bytes, never
 * from the file's name. Runs outside any database transaction.
 */
export async function prepareAttachment(picked: Blob, kind: string): Promise<PreparedFile> {
  const type = sniffKind(new Uint8Array(await picked.slice(0, 16).arrayBuffer()));
  if (type === "pdf") {
    if (picked.size > ATTACHMENT_MAX_BYTES) {
      throw new Error(PrepareError.TooLarge);
    }
    const file = new Blob([await picked.arrayBuffer()], { type: "application/pdf" });
    return { file, thumb: null, mime: "application/pdf", size: file.size, sha256: await sha256Hex(file), width: null, height: null };
  }
  if (type === null) {
    throw new Error(PrepareError.Unsupported);
  }
  let image: ImageBitmap;
  try {
    // imageOrientation applies the EXIF rotation before it is dropped.
    image = await createImageBitmap(picked, { imageOrientation: "from-image" });
  } catch {
    throw new Error(type === "heic" ? PrepareError.Heic : PrepareError.Unsupported);
  }
  try {
    const drawn = await drawJpeg(image, longestSideFor(kind), JPEG_QUALITY);
    if (drawn.blob.size > ATTACHMENT_MAX_BYTES) {
      throw new Error(PrepareError.TooLarge);
    }
    return {
      file: drawn.blob,
      thumb: await drawThumb(image),
      mime: "image/jpeg",
      size: drawn.blob.size,
      sha256: await sha256Hex(drawn.blob),
      width: drawn.width,
      height: drawn.height,
    };
  } finally {
    image.close();
  }
}
