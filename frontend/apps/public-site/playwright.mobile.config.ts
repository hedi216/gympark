import { defineConfig, devices } from "@playwright/test";
import config from "./playwright.config";

export default defineConfig({
  ...config,
  use: { ...config.use, channel: undefined },
  testMatch: "single-page.spec.ts",
  projects: [
    {
      name: "iphone-webkit",
      use: { ...devices["iPhone 13"], channel: undefined },
    },
    {
      name: "android-chrome",
      use: { ...devices["Pixel 7"], channel: "chrome" },
    },
  ],
});
