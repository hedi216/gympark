import { test, expect } from "@playwright/test";
import { randomUUID } from "node:crypto";

test("real member login, irregular room, booking, dashboard, cancellation and logout", async ({ page, playwright }, testInfo) => {
  const api = "http://localhost:5155/api";
  const staff = await playwright.request.newContext({ extraHTTPHeaders: { "X-GymPark-Request": "1" } });
  const initial = process.env.GYMPARK_BOOTSTRAP_ADMIN_TEMP_PASSWORD!;
  const changed = initial + "Changed!";
  let login = await staff.post(`${api}/auth/login`, { data: { email: process.env.GYMPARK_BOOTSTRAP_ADMIN_EMAIL, password: changed } });
  if (!login.ok()) {
    login = await staff.post(`${api}/auth/login`, { data: { email: process.env.GYMPARK_BOOTSTRAP_ADMIN_EMAIL, password: initial } });
    expect(login.ok()).toBeTruthy();
    const update = await staff.post(`${api}/auth/change-password`, { data: { currentPassword: initial, newPassword: changed, confirmPassword: changed } });
    expect(update.ok()).toBeTruthy();
  }
  const create = async (path: string, data: unknown) => {
    const result = await staff.post(`${api}/${path}`, { data });
    expect(result.ok(), await result.text()).toBeTruthy();
    return result.json();
  };
  const email = `bike-${randomUUID()}@test.local`;
  const member = await create("members", { email });
  const layout = await create("spinning/layouts", { bikes: [
    { row: 0, column: 0 }, { row: 0, column: 1 },
    ...Array.from({ length: 9 }, (_, column) => ({ row: 1, column })),
    { row: 2, column: 0 },
  ] });
  const start = new Date(Date.now() + (10 + (testInfo.project.name === "iphone" ? 1 : testInfo.project.name === "android" ? 2 : 0)) * 86400000); start.setUTCHours(17, 0, 0, 0);
  const session = await create("spinning/sessions", { layoutId: layout.id, startsAt: start.toISOString(), endsAt: new Date(+start + 3600000).toISOString() });
  const policy = await staff.put(`${api}/spinning/policy`, { data: { cancellationEnabled: true, cancellationDeadlineHours: 1 } });
  expect(policy.ok()).toBeTruthy();
  const errors: string[] = [];
  page.on("pageerror", error => errors.push(error.message));
  await page.goto("/connexion");
  await page.getByLabel(/^Username ou e-mail(?: \*)?$/).fill(email);
  await page.getByLabel(/^Mot de passe(?: \*)?$/).fill(member.temporaryPassword);
  await page.getByRole("button", { name: "Se connecter", exact: true }).click();
  await expect(page).toHaveURL(/changer-mot-de-passe/);
  await page.getByLabel(/^Mot de passe temporaire \/ actuel(?: \*)?$/).fill(member.temporaryPassword);
  await page.getByLabel(/^Nouveau mot de passe(?: \*)?$/).fill(changed);
  await page.getByLabel(/^Confirmer le nouveau mot de passe(?: \*)?$/).fill(changed);
  await page.getByRole("button", { name: "Enregistrer mon mot de passe", exact: true }).click();
  await expect(page).toHaveURL(/\/espace-membre$/);
  await expect(page.locator('link[rel="manifest"]')).toHaveAttribute("href", "/member.webmanifest");
  const appManifest = await page.request.get("/member.webmanifest");
  expect((await appManifest.json()).start_url).toBe("/connexion");
  const nav = page.getByRole("navigation", { name: "Navigation adhérent" });
  await expect(nav.getByRole("link")).toHaveCount(3);
  await nav.getByRole("link", { name: "Réserver", exact: true }).click();
  await page.getByLabel("Choisir une date").fill(start.toISOString().slice(0, 10));
  // Scope to the session created by this test, even when previous projects share the database.
  await page.locator(`[data-session-id="${session.id}"]`).click();
  await expect(page.locator(`[data-session-id="${session.id}"]`)).toContainText("18:00 – 19:00");
  await expect(page.getByText("COACH", { exact: true })).toBeVisible();
  await expect(page.getByRole("button", { name: /^Vélo \d+, disponible$/ })).toHaveCount(12);
  await expect(page.locator('[data-room-row]')).toHaveCount(3);
  for (const [row, count] of [[0, 2], [1, 9], [2, 1]]) {
    await expect(page.locator(`[data-room-row="${row}"] button`)).toHaveCount(count);
  }
  await page.getByRole("button", { name: "Vélo 1, disponible", exact: true }).click();
  await page.getByRole("button", { name: "CONFIRMER LE VÉLO N°1", exact: true }).click();
  await expect(page.getByText(/Réservation confirmée/).first()).toBeVisible();
  await expect(page.getByRole("button", { name: "Vélo 1, ma réservation", exact: true })).toBeDisabled();
  await nav.getByRole("link", { name: "Accueil", exact: true }).click();
  await expect(page.getByText(/Mon prochain cours/)).toBeVisible();
  await expect(page.getByText(/Vélo (?:n°)?\s*1/i).first()).toBeVisible();
  await page.screenshot({ path: `artifacts/spinning-${testInfo.project.name}-home.png`, fullPage: true });
  await nav.getByRole("link", { name: "Mes réservations", exact: true }).click();
  await staff.put(`${api}/spinning/policy`, { data: { cancellationEnabled: false, cancellationDeadlineHours: 1 } });
  await page.reload();
  await expect(page.getByText("Les annulations sont désactivées par le club.")).toBeVisible();
  await expect(page.getByRole("button", { name: "Annuler ma réservation" })).toHaveCount(0);
  await staff.put(`${api}/spinning/policy`, { data: { cancellationEnabled: true, cancellationDeadlineHours: 1 } });
  await page.reload();
  await page.getByRole("button", { name: /Annuler/, exact: false }).first().click();
  await expect(page.getByRole("dialog")).toBeVisible();
  await page.getByRole("button", { name: "Confirmer l’annulation", exact: true }).click();
  await expect(page.getByRole("dialog")).not.toBeVisible();
  await expect(page.getByText("Annulée", { exact: true }).first()).toBeVisible();
  await nav.getByRole("link", { name: "Réserver", exact: true }).click();
  await page.getByLabel("Choisir une date").fill(start.toISOString().slice(0, 10));
  await page.locator(`[data-session-id="${session.id}"]`).click();
  await expect(page.getByRole("button", { name: "Vélo 1, disponible", exact: true })).toBeEnabled();
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
  await page.screenshot({ path: `artifacts/spinning-${testInfo.project.name}-room.png`, fullPage: true });
  // Old member screens no longer expose demos or payment/profile navigation.
  await page.goto("/espace-membre/fidelite");
  await expect(page).toHaveURL(/\/espace-membre$/);
  await page.getByRole("button", { name: "Déconnexion", exact: true }).click();
  await expect(page).toHaveURL(/connexion/);
  expect(errors).toEqual([]);
  await staff.dispose();
});
