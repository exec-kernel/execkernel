import { defineConfig } from "cf/config";

// Assets-only Worker: this repo contains no Worker entrypoint. The static
// directory is supplied explicitly to "cf deploy ./dist/docs" after Astro
// assembles documentation from a compatible Core/API source pair.
export default defineConfig({
  worker: {
    name: "execkernel-docs",
    compatibilityDate: "2026-12-05",
  },
});
