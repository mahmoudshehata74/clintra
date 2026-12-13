import { defineConfig } from "vitest/config";

export default defineConfig({
  // Unit tests never read a developer's .env / .env.local: a local
  // VITE_API_BASE_URL would otherwise change what the transport tests see.
  // CI has no env files, so this is the same environment everywhere.
  envDir: false,
  test: {
    include: ["src/**/*.test.ts", "tests/browserArtifacts.test.ts"],
    setupFiles: ["src/test/setupIndexedDb.ts"],
  },
});
