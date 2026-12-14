import { defineConfig } from "@playwright/test";
// The two production hosts, played by two local origins served by one dev server (the API is stubbed).
export default defineConfig({
  testDir: "./hosts",
  use: { channel: "chrome", headless: true },
  webServer: {
    command: "npm run dev -- --host 127.0.0.1 --port 5196",
    env: {
      VITE_APP_URL: "http://localhost:5196",
      VITE_PUBLIC_SITE_URL: "http://127.0.0.1:5196",
      VITE_API_BASE_URL: "/api",
    },
    url: "http://127.0.0.1:5196",
    reuseExistingServer: false,
  },
  reporter: "list",
});
