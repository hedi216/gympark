import { test, expect, type Page } from "@playwright/test";

const app = "http://localhost:5196";
const site = "http://127.0.0.1:5196";

async function signedInAs(page: Page, role: "ADMIN" | "EMPLOYEE" | null) {
  await page.route("**/api/**", (route) => {
    if (!route.request().url().endsWith("/api/auth/me"))
      return route.fulfill({ status: 503, json: {} });
    return role
      ? route.fulfill({
          json: { id: "1", email: "team@test.local", role, mustChangePassword: false },
        })
      : route.fulfill({ status: 401, json: {} });
  });
}

for (const role of ["ADMIN", "EMPLOYEE"] as const)
  test(`the ${role} logo opens the dashboard inside the application`, async ({ page }) => {
    await signedInAs(page, role);
    await page.goto(`${app}/equipe/adherents`);
    await page.evaluate(() => Object.assign(window, { sameDocument: true }));
    await page.getByRole("link", { name: "Gym Park", exact: true }).click();
    await expect(page).toHaveURL(`${app}/equipe`);
    expect(await page.evaluate(() => "sameDocument" in window)).toBe(true);
    await expect(page.getByRole("navigation", { name: "Navigation équipe" })).toBeVisible();
  });

test("the public host never renders the sign-in form itself", async ({ page }) => {
  await signedInAs(page, null);
  await page.goto(`${site}/rejoindre`);
  await page.getByRole("link", { name: "J’ai déjà mes accès" }).click();
  await expect(page).toHaveURL(`${app}/connexion`);
  await expect(page.getByRole("heading", { name: "Connexion", exact: true })).toBeVisible();
});

test("an installed app opened on the public host moves to the application host", async ({ page }) => {
  await signedInAs(page, null);
  await page.addInitScript(() =>
    Object.defineProperty(navigator, "standalone", { value: true }),
  );
  await page.goto(`${site}/`);
  await expect(page).toHaveURL(`${app}/connexion`);
});

test("the public site stays on its own host", async ({ page }) => {
  await signedInAs(page, null);
  await page.goto(`${site}/`);
  await expect(page.locator("#accueil")).toBeVisible();
  expect(new URL(page.url()).origin).toBe(site);
});
