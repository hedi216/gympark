import { defineConfig, devices } from "@playwright/test";
import config from "./playwright.acceptance.config";
export default defineConfig({
  ...config,
  testMatch: "spinning.spec.ts",
  use: { ...config.use, channel: undefined },
  projects: [
    { name: "desktop", use: { channel: "chrome", viewport: { width: 1440, height: 1000 } } },
    { name: "iphone", use: { ...devices["iPhone 13"], channel: undefined } },
    { name: "android", use: { ...devices["Pixel 7"], channel: "chrome" } },
  ],
});
