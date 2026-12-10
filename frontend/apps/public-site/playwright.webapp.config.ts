import { defineConfig } from "@playwright/test";
import config from "./playwright.spinning.config";
export default defineConfig({
  ...config,
  testMatch: "webapp.spec.ts",
  webServer: [
    {
      command: "npm run dev -- --host 127.0.0.1 --port 5190",
      url: "http://localhost:5190",
      reuseExistingServer: false,
    },
    {
      command: "npm run dev -- --host 127.0.0.1 --port 5193",
      env: { VITE_APP_MODE: "app", VITE_APP_URL: "http://localhost:5193" },
      url: "http://localhost:5193",
      reuseExistingServer: false,
    },
  ],
});
