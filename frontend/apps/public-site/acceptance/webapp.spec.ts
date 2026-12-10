import {
  test,
  expect,
  type APIRequestContext,
  type Page,
} from "@playwright/test";
import { randomUUID } from "node:crypto";

const api = "http://localhost:5155/api";
const headers = { "X-GymPark-Request": "1" };
const personalPassword = () =>
  process.env.GYMPARK_BOOTSTRAP_ADMIN_TEMP_PASSWORD! + "Changed!";

async function adminLogin(client: APIRequestContext) {
  let result = await client.post(`${api}/auth/login`, {
    headers,
    data: {
      email: process.env.GYMPARK_BOOTSTRAP_ADMIN_EMAIL,
      password: personalPassword(),
    },
  });
  if (!result.ok()) {
    result = await client.post(`${api}/auth/login`, {
      headers,
      data: {
        email: process.env.GYMPARK_BOOTSTRAP_ADMIN_EMAIL,
        password: process.env.GYMPARK_BOOTSTRAP_ADMIN_TEMP_PASSWORD,
      },
    });
    expect(result.ok()).toBeTruthy();
    expect(
      (
        await client.post(`${api}/auth/change-password`, {
          headers,
          data: {
            currentPassword: process.env.GYMPARK_BOOTSTRAP_ADMIN_TEMP_PASSWORD,
            newPassword: personalPassword(),
            confirmPassword: personalPassword(),
          },
        })
      ).ok(),
    ).toBeTruthy();
  }
}
async function iosStandalone(page: Page) {
  await page.addInitScript(() =>
    Object.defineProperty(navigator, "standalone", {
      value: true,
      configurable: true,
    }),
  );
}

test("initial HTML advertises a stable login manifest before JavaScript runs", async ({
  page,
}) => {
  const html = await (await page.request.get("/connexion")).text();
  expect(html).toMatch(/rel="manifest" href="\/site.webmanifest"/);
  expect(html).toContain('name="apple-mobile-web-app-capable" content="yes"');
  expect(html).toContain(
    'rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png"',
  );
  for (const path of ["/site.webmanifest", "/member.webmanifest"]) {
    const response = await page.request.get(path);
    expect(response.ok()).toBeTruthy();
    const manifest = await response.json();
    expect(manifest.start_url).toBe("/connexion");
    expect(manifest.display).toBe("standalone");
    expect(manifest.scope).toBe("/");
    expect(manifest.short_name).toBe("Gym Park");
    expect(manifest.icons.map((icon: { src: string }) => icon.src)).toEqual([
      "/icons/icon-192.png",
      "/icons/icon-512.png",
    ]);
  }
  for (const [path, size] of [
    ["/apple-touch-icon.png", 180],
    ["/icons/icon-192.png", 192],
    ["/icons/icon-512.png", 512],
  ] as const) {
    const response = await page.request.get(path);
    expect(response.ok()).toBeTruthy();
    const png = await response.body();
    expect(png.readUInt32BE(16)).toBe(size);
    expect(png.readUInt32BE(20)).toBe(size);
  }
});

test("browser root remains the public site and its manifest never switches", async ({
  page,
}) => {
  await page.goto("/");
  await expect(page.locator(".site-header")).toBeVisible();
  await expect(page.locator("#accueil")).toBeVisible();
  await expect(page.locator('link[rel="manifest"]')).toHaveAttribute(
    "href",
    "/site.webmanifest",
  );
  await page.goto("/connexion");
  await expect(
    page.getByRole("heading", { name: "Connexion", exact: true }),
  ).toBeVisible();
  await expect(page.locator(".site-header")).toHaveCount(0);
  await expect(page.locator('link[rel="manifest"]')).toHaveAttribute(
    "href",
    "/site.webmanifest",
  );
  await page.goBack();
  await expect(page.locator("#accueil")).toBeVisible();
});

test("old iOS installed root shortcuts open login without the public navbar", async ({
  page,
}) => {
  await iosStandalone(page);
  await page.goto("/");
  await expect(page).toHaveURL(/\/connexion$/);
  await expect(
    page.getByRole("heading", { name: "Connexion", exact: true }),
  ).toBeVisible();
  await expect(page.locator(".site-header")).toHaveCount(0);
  await page.reload();
  await expect(page).toHaveURL(/\/connexion$/);
});

test("display-mode standalone also repairs old root shortcuts", async ({
  page,
}) => {
  await page.addInitScript(() => {
    const original = window.matchMedia.bind(window);
    window.matchMedia = (query) => {
      const result = original(query);
      if (query === "(display-mode: standalone)")
        Object.defineProperty(result, "matches", { value: true });
      return result;
    };
  });
  await page.goto("/");
  await expect(page).toHaveURL(/\/connexion$/);
});

for (const role of ["ADMIN", "EMPLOYEE", "MEMBER"] as const) {
  test(`installed launch restores the authenticated ${role} space`, async ({
    page,
    playwright,
  }) => {
    const client = await playwright.request.newContext();
    await adminLogin(client);
    let email = process.env.GYMPARK_BOOTSTRAP_ADMIN_EMAIL!;
    let secret = personalPassword();
    if (role !== "ADMIN") {
      email = `launch-${randomUUID()}@test.local`;
      const created = await client.post(
        `${api}/${role === "MEMBER" ? "members" : "employees"}`,
        {
          headers,
          data: { email, firstName: "Test", lastName: "Webapp" },
        },
      );
      expect(created.ok()).toBeTruthy();
      secret = (await created.json()).temporaryPassword;
    }
    expect(
      (
        await page.request.post(`${api}/auth/login`, {
          headers,
          data: { email, password: secret },
        })
      ).ok(),
    ).toBeTruthy();
    if (role !== "ADMIN")
      expect(
        (
          await page.request.post(`${api}/auth/change-password`, {
            headers,
            data: {
              currentPassword: secret,
              newPassword: personalPassword(),
              confirmPassword: personalPassword(),
            },
          })
        ).ok(),
      ).toBeTruthy();
    await iosStandalone(page);
    const target = role === "MEMBER" ? /\/espace-membre$/ : /\/equipe$/;
    // Both a fresh manifest start and an older root bookmark resolve through the same login.
    for (const path of ["/connexion", "/"]) {
      await page.goto(path);
      await expect(page).toHaveURL(target);
      await expect(page.locator(".site-header")).toHaveCount(0);
      await expect(
        page.getByRole("navigation", {
          name: role === "MEMBER" ? "Navigation adhérent" : "Navigation équipe",
          includeHidden: true,
        }),
      ).toBeAttached();
    }
    await page.reload();
    await expect(page).toHaveURL(target);
    await page.context().clearCookies();
    await page.goto("/");
    await expect(page).toHaveURL(/\/connexion$/);
    await client.dispose();
  });
}

test("temporary credentials still require a password change on installed launch", async ({
  page,
  playwright,
}) => {
  const client = await playwright.request.newContext();
  await adminLogin(client);
  const email = `temporary-${randomUUID()}@test.local`;
  const result = await client.post(`${api}/members`, {
    headers,
    data: { email },
  });
  expect(result.ok()).toBeTruthy();
  const secret = (await result.json()).temporaryPassword;
  expect(
    (
      await page.request.post(`${api}/auth/login`, {
        headers,
        data: { email, password: secret },
      })
    ).ok(),
  ).toBeTruthy();
  await iosStandalone(page);
  await page.goto("/");
  await expect(page).toHaveURL(/\/changer-mot-de-passe$/);
  await expect(page.getByLabel(/^Nouveau mot de passe/)).toBeVisible();
  await client.dispose();
});

test("future dedicated app host opens login even in a regular browser", async ({
  page,
}) => {
  await page.goto("http://localhost:5193/");
  await expect(page).toHaveURL("http://localhost:5193/connexion");
  await expect(
    page.getByRole("heading", { name: "Connexion", exact: true }),
  ).toBeVisible();
  await expect(page.locator(".site-header")).toHaveCount(0);
  const manifest = await (
    await page.request.get("http://localhost:5193/site.webmanifest")
  ).json();
  expect(new URL(manifest.start_url, page.url()).href).toBe(
    "http://localhost:5193/connexion",
  );
});
