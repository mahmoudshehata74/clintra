// Phases 2 and 4's pages load as chunks of their own (docs/hardening.md). A page still running an older release
// after a deploy can ask for a chunk the new service worker has already dropped from its cache and the server no
// longer has: Vite then fires "vite:preloadError" on window. Reloading picks up the new release and its chunks;
// the timestamp in session storage keeps a chunk that is truly missing from reloading the page in a loop.

export const CHUNK_RELOAD_KEY = "clintra.chunkReload";
const RELOAD_GAP_MS = 60_000;

type SessionStore = Pick<Storage, "getItem" | "setItem">;

export function handleChunkLoadError(event: Event, storage: SessionStore, reload: () => void, now: number): void {
  try {
    const last = Number(storage.getItem(CHUNK_RELOAD_KEY));
    if (Number.isFinite(last) && last > 0 && now - last < RELOAD_GAP_MS) return;
    storage.setItem(CHUNK_RELOAD_KEY, String(now));
  } catch {
    // Without session storage nothing could stop a reload loop: let the error surface instead.
    return;
  }
  event.preventDefault();
  reload();
}

export function installChunkReload(): void {
  window.addEventListener("vite:preloadError", (event) => {
    let storage: SessionStore;
    try {
      storage = window.sessionStorage;
    } catch {
      return;
    }
    handleChunkLoadError(event, storage, () => window.location.reload(), Date.now());
  });
}
