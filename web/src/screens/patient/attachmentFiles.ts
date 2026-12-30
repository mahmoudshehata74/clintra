import { useEffect, useState } from "react";
import { db } from "../../db/database";
import { resolveAttachmentTransport, type AttachmentPart } from "../../sync/attachmentTransport";

export type AttachmentFileState =
  | { kind: "loading" }
  | { kind: "ready"; url: string; blob: Blob }
  | { kind: "unavailable" }
  | { kind: "denied" };

/**
 * An attachment's file or thumbnail for display: this device's copy when it
 * has one (waiting, refused or cached), else downloaded and kept as a cached
 * copy (sync/attachmentUploader.ts trims the cache). The object URL is
 * revoked when the caller unmounts. `enabled` false loads nothing — the front
 * desk never asks for the content.
 */
export function useAttachmentFile(attachmentId: string | null, part: AttachmentPart, enabled: boolean): AttachmentFileState {
  const [state, setState] = useState<{ key: string; value: AttachmentFileState } | null>(null);
  const key = `${attachmentId}:${part}`;

  useEffect(() => {
    if (!enabled || attachmentId === null) {
      return;
    }
    let cancelled = false;
    let url: string | null = null;
    void (async () => {
      const local = await db.attachment_blobs.get(`${attachmentId}:${part}`);
      let blob = local?.blob ?? null;
      if (local) {
        await db.attachment_blobs.update(local.id, { used_at: new Date().toISOString() });
      } else {
        const result = await (await resolveAttachmentTransport(db)).download(attachmentId, part);
        if (result.kind !== "found") {
          if (!cancelled) setState({ key, value: { kind: result.kind === "denied" ? "denied" : "unavailable" } });
          return;
        }
        blob = result.blob;
        await db.attachment_blobs.put({
          id: `${attachmentId}:${part}`, attachment_id: attachmentId, part, blob, size: blob.size, state: "uploaded", refusal: null,
          used_at: new Date().toISOString(),
        });
      }
      if (cancelled || blob === null) {
        return;
      }
      url = URL.createObjectURL(blob);
      setState({ key, value: { kind: "ready", url, blob } });
    })();
    return () => {
      cancelled = true;
      if (url) URL.revokeObjectURL(url);
    };
  }, [attachmentId, part, enabled, key]);

  return state?.key === key ? state.value : { kind: "loading" };
}
