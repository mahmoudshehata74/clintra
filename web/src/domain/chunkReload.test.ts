import { describe, expect, it, vi } from "vitest";

import { CHUNK_RELOAD_KEY, handleChunkLoadError } from "./chunkReload";

function memoryStorage(initial: Record<string, string> = {}) {
  const values = new Map(Object.entries(initial));
  return {
    getItem: (key: string) => values.get(key) ?? null,
    setItem: (key: string, value: string) => void values.set(key, value),
    values,
  };
}

function preloadError(): Event {
  return new Event("vite:preloadError", { cancelable: true });
}

describe("handleChunkLoadError", () => {
  it("reloads once when a chunk of an older release is gone, and keeps the error from surfacing", () => {
    const storage = memoryStorage();
    const reload = vi.fn();
    const event = preloadError();
    handleChunkLoadError(event, storage, reload, 1_000_000);
    expect(reload).toHaveBeenCalledTimes(1);
    expect(event.defaultPrevented).toBe(true);
    expect(storage.values.get(CHUNK_RELOAD_KEY)).toBe("1000000");
  });

  it("lets the error through instead of reloading again within a minute, so a missing chunk cannot loop", () => {
    const storage = memoryStorage({ [CHUNK_RELOAD_KEY]: "1000000" });
    const reload = vi.fn();
    const event = preloadError();
    handleChunkLoadError(event, storage, reload, 1_059_999);
    expect(reload).not.toHaveBeenCalled();
    expect(event.defaultPrevented).toBe(false);
  });

  it("reloads again once a minute has passed since the last reload", () => {
    const storage = memoryStorage({ [CHUNK_RELOAD_KEY]: "1000000" });
    const reload = vi.fn();
    handleChunkLoadError(preloadError(), storage, reload, 1_060_000);
    expect(reload).toHaveBeenCalledTimes(1);
  });

  it("does not reload when session storage is blocked, since nothing could stop a reload loop", () => {
    const blocked = {
      getItem: () => {
        throw new Error("blocked");
      },
      setItem: () => {
        throw new Error("blocked");
      },
    };
    const reload = vi.fn();
    const event = preloadError();
    handleChunkLoadError(event, blocked, reload, 1_000_000);
    expect(reload).not.toHaveBeenCalled();
    expect(event.defaultPrevented).toBe(false);
  });
});
