import { defineConfig } from "vite";
import react from "@vitejs/plugin-react";
import { apkDownload } from "./build-tools/apkDownload.ts";

export default defineConfig({
  plugins: [react(), apkDownload()],
  server: { port: 5180, strictPort: true },
});
