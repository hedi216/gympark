import { defineConfig } from "@playwright/test";
import config from "./playwright.spinning.config";
export default defineConfig({
  ...config,
  testMatch: "real-flow.spec.ts",
  timeout: 180000,
  projects: [
    ...config.projects!,
    { name: "tablet", use: { channel: "chrome", viewport: { width: 820, height: 1180 } } },
    { name: "narrow", use: { channel: "chrome", viewport: { width: 320, height: 844 } } },
  ],
});
