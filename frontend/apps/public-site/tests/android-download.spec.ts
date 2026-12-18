import { test, expect, devices } from "@playwright/test";
import { readFile, stat } from "node:fs/promises";
import { createHash } from "node:crypto";
const source = new URL("../../../../android/webview/build/outputs/apk/debug/GymPark-debug-reseau-actuel.apk", import.meta.url);
const digest = (data: Buffer) => createHash("sha256").update(data).digest("hex");

test("APK headers, bytes, HEAD and range requests match the existing signed file", async ({ request }) => {
  const original = await readFile(source);
  const result = await request.get("/downloads/GymPark.apk");
  expect(result.status()).toBe(200);
  expect(result.headers()["content-type"]).toBe("application/vnd.android.package-archive");
  expect(result.headers()["content-disposition"]).toBe('attachment; filename="GymPark.apk"');
  expect(result.headers()["x-content-type-options"]).toBe("nosniff");
  expect(result.headers()["cache-control"]).toBe("no-cache");
  expect(Number(result.headers()["content-length"])).toBe(original.length);
  expect(digest(await result.body())).toBe(digest(original));
  const head = await request.head("/downloads/GymPark.apk");
  expect(head.status()).toBe(200);
  expect(Number(head.headers()["content-length"])).toBe(original.length);
  expect((await head.body()).length).toBe(0);
  const partial = await request.get("/downloads/GymPark.apk", { headers: { Range: "bytes=0-31" } });
  expect(partial.status()).toBe(206);
  expect(partial.headers()["content-range"]).toBe(`bytes 0-31/${original.length}`);
  expect(await partial.body()).toEqual(original.subarray(0, 32));
  const suffix = await request.get("/downloads/GymPark.apk", { headers: { Range: "bytes=-16" } });
  expect(await suffix.body()).toEqual(original.subarray(-16));
  expect((await request.get("/downloads/GymPark.apk", { headers: { Range: "bytes=999999999-" } })).status()).toBe(416);
  expect((await request.post("/downloads/GymPark.apk")).status()).toBe(405);
});

test("Android Chrome button downloads the unchanged APK without leaving login", async ({ browser }) => {
  const context = await browser.newContext({ ...devices["Pixel 7"], acceptDownloads: true });
  const page = await context.newPage();
  await page.goto("http://localhost:5180/connexion");
  const before = await stat(source);
  await expect(page.getByRole("button", { name: "Télécharger pour Android" })).toBeVisible();
  const downloading = page.waitForEvent("download");
  await page.getByRole("button", { name: "Télécharger pour Android" }).click();
  const download = await downloading;
  expect(download.suggestedFilename()).toBe("GymPark.apk");
  expect(download.url()).toBe("http://localhost:5180/downloads/GymPark.apk");
  expect(await download.failure()).toBeNull();
  expect(digest(await readFile((await download.path())!))).toBe(digest(await readFile(source)));
  expect((await stat(source)).mtimeMs).toBe(before.mtimeMs);
  await expect(page).toHaveURL("http://localhost:5180/connexion");
  await expect(page.getByRole("dialog")).toHaveCount(0);
  await context.close();
});

test("existing APK WebView hides both app download buttons", async ({ browser }) => {
  const context = await browser.newContext({ ...devices["Pixel 7"], userAgent: "Mozilla/5.0 (Linux; Android 13; Pixel 7 Build/TQ3A.230805.001; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0.0.0 Mobile Safari/537.36" });
  const page = await context.newPage();
  await page.goto("http://localhost:5180/connexion");
  await expect(page.getByRole("heading", { name: "Connexion", exact: true })).toBeVisible();
  await expect(page.locator(".app-downloads")).toHaveCount(0);
  await expect(page.getByRole("button", { name: "Se connecter", exact: true })).toBeVisible();
  await context.close();
});

test("the home-screen application hides both app download buttons", async ({ browser }) => {
  for (const installed of [true, false]) {
    const context = await browser.newContext({ ...devices["iPhone 13"] });
    // Safari sets this only when the page is opened from its home-screen icon.
    await context.addInitScript((value) => Object.defineProperty(navigator, "standalone", { value }), installed);
    const page = await context.newPage();
    await page.goto("http://localhost:5180/connexion");
    await expect(page.getByRole("button", { name: "Se connecter", exact: true })).toBeVisible();
    await expect(page.locator(".app-downloads")).toHaveCount(installed ? 0 : 1);
    await context.close();
  }
});
