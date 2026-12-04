import { test, expect, type Page } from "@playwright/test";
import { execFileSync } from "node:child_process";
import { randomUUID } from "node:crypto";
const adminURL = "http://localhost:5190/equipe",
  publicURL = "http://localhost:5190",
  api = "http://localhost:5155/api";
const password = () =>
  process.env.GYMPARK_BOOTSTRAP_ADMIN_TEMP_PASSWORD! + "Changed!";
async function login(
  page: Page,
  url: string,
  username: string,
  secret: string,
) {
  await page.goto(new URL("/connexion", url).href);
  await expect(page.locator(".site-header, .site-footer")).toHaveCount(0);
  await expect(page.locator('link[rel="manifest"]')).toHaveAttribute(
    "href",
    "/member.webmanifest",
  );
  await page.getByLabel(/^Username ou e-mail/).fill(username);
  await page.getByLabel(/^Mot de passe(?: \*)?$/).fill(secret);
  await page.getByRole("button", { name: "Se connecter", exact: true }).click();
  await expect(page).not.toHaveURL(/\/connexion$/);
  expect(new URL(page.url()).origin).toBe(publicURL);
}
async function change(page: Page, secret: string) {
  await expect(page).toHaveURL(/changer-mot-de-passe/);
  await page.getByLabel(/^Mot de passe temporaire/).fill(secret);
  await page.getByLabel(/^Nouveau mot de passe/).fill(password());
  await page.getByLabel(/^Confirmer le nouveau/).fill(password());
  await page
    .getByRole("button", { name: "Enregistrer mon mot de passe" })
    .click();
}
async function create(
  page: Page,
  kind: "adherents" | "employes",
  username: string,
) {
  await page.goto(`${adminURL}/${kind}`);
  await page
    .getByRole("button", {
      name: kind === "adherents" ? "Créer un adhérent" : "Créer un employé",
      exact: true,
    })
    .click();
  const modal = page.getByRole("dialog");
  await modal.getByLabel("Prénom(s)", { exact: true }).fill("Hédi");
  await modal.getByLabel("Nom de famille", { exact: true }).fill("Test");
  await modal.getByLabel("Username", { exact: true }).fill(username);
  await modal
    .getByLabel("Adresse e-mail", { exact: true })
    .fill(`${username}@test.local`);
  await modal
    .getByLabel("Numéro de téléphone", { exact: true })
    .fill("20123456");
  await modal
    .getByRole("button", { name: "Créer le compte", exact: true })
    .click();
  await expect(page.locator(".secret-value")).toBeVisible();
  await expect(
    modal.getByRole("link", { name: "Envoyer via WhatsApp" }),
  ).toHaveAttribute(
    "href",
    new RegExp(encodeURIComponent(publicURL + "/connexion")),
  );
  const secret = (await page.locator(".secret-value").textContent())!;
  await expect(
    page.getByRole("link", { name: "Envoyer via WhatsApp" }),
  ).toHaveAttribute("href", /wa.me\/21620123456/);
  await page.getByRole("button", { name: "Envoyer par e-mail" }).click();
  await expect(page.getByRole("alert")).toContainText("n’est pas configuré");
  await modal.getByRole("button", { name: "Fermer", exact: true }).click();
  await expect(page.locator(".secret-value")).toHaveCount(0);
  return secret;
}
test("phase 2 real staff management, room, recurrence, booking and live public settings", async ({
  page,
  browser,
  playwright,
}, info) => {
  const suffix = randomUUID().slice(0, 8),
    employee = `staff.${suffix}`,
    member = `member.${suffix}`;
  const admin = await playwright.request.newContext({
    extraHTTPHeaders: { "X-GymPark-Request": "1" },
  });
  let response = await admin.post(`${api}/auth/login`, {
    data: {
      email: process.env.GYMPARK_BOOTSTRAP_ADMIN_EMAIL,
      password: password(),
    },
  });
  if (!response.ok()) {
    response = await admin.post(`${api}/auth/login`, {
      data: {
        email: process.env.GYMPARK_BOOTSTRAP_ADMIN_EMAIL,
        password: process.env.GYMPARK_BOOTSTRAP_ADMIN_TEMP_PASSWORD,
      },
    });
    expect(response.ok()).toBeTruthy();
    expect(
      (
        await admin.post(`${api}/auth/change-password`, {
          data: {
            currentPassword: process.env.GYMPARK_BOOTSTRAP_ADMIN_TEMP_PASSWORD,
            newPassword: password(),
            confirmPassword: password(),
          },
        })
      ).ok(),
    ).toBeTruthy();
  }
  async function savePricing() {
    const response = page.waitForResponse(
      (r) =>
        r.url().endsWith("/api/settings/pricing") &&
        r.request().method() === "PUT",
    );
    await page
      .getByRole("button", { name: "Enregistrer les tarifs et promotions" })
      .click();
    expect((await response).ok()).toBeTruthy();
  }
  const errors: string[] = [];
  page.on("pageerror", (e) => errors.push(e.message));
  await login(
    page,
    adminURL,
    process.env.GYMPARK_BOOTSTRAP_ADMIN_EMAIL!,
    password(),
  );
  await expect(
    page.getByRole("heading", { name: "Tableau de bord" }),
  ).toBeVisible();
  await expect(page).toHaveURL(adminURL);
  await expect(page.locator(".site-header, .site-footer")).toHaveCount(0);
  await page.reload();
  await expect(
    page.getByRole("heading", { name: "Tableau de bord" }),
  ).toBeVisible();
  // Old entry URL is only a redirect to this application's route.
  await page.goto("http://localhost:5192/salle");
  await expect(page).toHaveURL(`${adminURL}/salle`);
  await page.goto(`${publicURL}/espace-membre`);
  await expect(page).toHaveURL(adminURL);
  const employeeSecret = await create(page, "employes", employee);
  await page.getByRole("button", { name: "Se déconnecter" }).click();
  await expect(page).toHaveURL(/\/connexion$/);
  await login(page, adminURL, employee, employeeSecret);
  await change(page, employeeSecret);
  await expect(
    page.getByRole("heading", { name: "Tableau de bord" }),
  ).toBeVisible();
  if ((page.viewportSize()?.width || 1440) < 800)
    await page
      .getByRole("button", { name: "Ouvrir le menu", exact: true })
      .click();
  const nav = page.getByRole("navigation", { name: "Navigation équipe" });
  await expect(nav.getByRole("link")).toHaveCount(5);
  await expect(
    nav.getByRole("link", { name: "Paramètres", exact: true }),
  ).toHaveCount(0);
  for (const path of ["employes", "parametres", "historique"]) {
    await page.goto(`${adminURL}/${path}`);
    await expect(
      page.getByRole("heading", { name: "Accès refusé" }),
    ).toBeVisible();
  }
  const memberSecret = await create(page, "adherents", member);
  await page.goto(`${adminURL}/salle`);
  await expect(
    page.getByRole("heading", { name: "Salle de Spinning" }),
  ).toBeVisible();
  // Keep stable existing identities between device runs, then extend/remove a new row.
  await expect(
    page.getByRole("button", { name: "Ajouter une ligne derrière" }),
  ).toBeVisible();
  const count = await page.getByRole("button", { name: /^Vélo \d+$/ }).count();
  await page
    .getByRole("button", { name: "Ajouter une ligne derrière" })
    .click();
  let rows = await page.locator("[data-room-row]").count();
  await page
    .getByRole("button", {
      name: `Ajouter un vélo à la ligne ${rows}`,
      exact: true,
    })
    .click();
  await page
    .getByRole("button", {
      name: `Ajouter un vélo à la ligne ${rows}`,
      exact: true,
    })
    .click();
  await page
    .getByRole("button", { name: `Vélo ${count + 2}`, exact: true })
    .click();
  await page
    .getByRole("button", { name: "Supprimer le vélo sélectionné" })
    .click();
  await expect(page.getByRole("button", { name: /^Vélo \d+$/ })).toHaveCount(
    count + 2,
  );
  await page
    .getByRole("button", { name: "Ajouter une ligne derrière" })
    .click();
  rows++;
  for (let i = 0; i < 4; i++)
    await page
      .getByRole("button", {
        name: `Ajouter un vélo à la ligne ${rows}`,
        exact: true,
      })
      .click();
  await page.getByRole("button", { name: "Enregistrer le plan" }).click();
  await expect(page.getByRole("status")).toContainText(
    "Enregistrement effectué",
  );
  await page.screenshot({
    path: `artifacts/admin-${info.project.name}-room.png`,
    fullPage: true,
  });
  await page.goto(`${adminURL}/seances`);
  const date = new Date(
    Date.now() +
      (20 +
        ((
          { iphone: 10, android: 20, tablet: 30, narrow: 40 } as Record<
            string,
            number
          >
        )[info.project.name] || 0)) *
        86400000,
  )
    .toISOString()
    .slice(0, 10);
  await page.getByLabel("Date du cours", { exact: true }).fill(date);
  await expect(
    page.getByRole("button", { name: "CRÉER LA SÉANCE", exact: true }),
  ).toBeEnabled();
  await page
    .getByRole("button", { name: "CRÉER LA SÉANCE", exact: true })
    .click();
  await expect(page.getByRole("status")).toContainText("Séances créées");
  await page.getByLabel("Séances récurrentes", { exact: true }).check();
  await page.getByLabel("Date de début", { exact: true }).fill(date);
  const end = new Date(`${date}T12:00:00Z`);
  end.setUTCDate(end.getUTCDate() + 2);
  await page
    .getByLabel("Date de fin", { exact: true })
    .fill(end.toISOString().slice(0, 10));
  await page.getByLabel("Heure de début", { exact: true }).fill("20:00");
  await page.getByLabel("Heure de fin", { exact: true }).fill("21:00");
  for (const day of ["Dim", "Mar", "Jeu", "Sam"])
    await page.getByRole("button", { name: day, exact: true }).click();
  await expect(
    page.getByRole("button", { name: "CRÉER LES 3 SÉANCES", exact: true }),
  ).toBeEnabled();
  await page
    .getByRole("button", { name: "CRÉER LES 3 SÉANCES", exact: true })
    .click();
  await expect(page.getByRole("status")).toContainText("Séances créées");
  await page.screenshot({
    path: `artifacts/admin-${info.project.name}-sessions.png`,
    fullPage: true,
  });
  const sessions = await (
    await admin.get(
      `${api}/spinning/manage/sessions?from=${date}&to=${end.toISOString().slice(0, 10)}`,
    )
  ).json();
  expect(sessions).toHaveLength(4);
  const session = sessions.find(
    (s: { startsAt: string }) =>
      s.startsAt.startsWith(date) && s.startsAt.includes("T17:00"),
  );
  await page.goto(`${adminURL}/reservations?session=${session.id}`);
  await page.getByLabel("Rechercher l’adhérent", { exact: true }).fill(member);
  await page.getByRole("button", { name: new RegExp(member) }).click();
  await page
    .getByRole("button", { name: "Vélo 1, disponible", exact: true })
    .click();
  await page.getByRole("button", { name: /Confirmer la réservation/ }).click();
  await expect(page.getByRole("status")).toContainText("Réservation confirmée");
  await expect(
    page.getByRole("button", { name: "Vélo 1, occupé", exact: true }),
  ).toBeDisabled();
  const memberContext = await browser.newContext({
      viewport: { width: 390, height: 844 },
    }),
    memberPage = await memberContext.newPage();
  await login(memberPage, publicURL, member, memberSecret);
  await change(memberPage, memberSecret);
  await expect(memberPage).toHaveURL(`${publicURL}/espace-membre`);
  await memberPage.goto(`${adminURL}/parametres`);
  await expect(memberPage).toHaveURL(`${publicURL}/espace-membre`);
  await memberPage.reload();
  await expect(
    memberPage.getByRole("navigation", { name: "Navigation adhérent" }),
  ).toBeVisible();
  await expect(
    memberPage.getByText("Mon prochain cours", { exact: true }),
  ).toBeVisible();
  await expect(memberPage.getByText("Vélo n°1", { exact: true })).toBeVisible();
  await page.getByRole("button", { name: "Se déconnecter" }).click();
  await expect(page).toHaveURL(/\/connexion$/);
  await login(
    page,
    adminURL,
    process.env.GYMPARK_BOOTSTRAP_ADMIN_EMAIL!,
    password(),
  );
  await page.goto(`${adminURL}/parametres`);
  await page.getByLabel("Nombre d’absences avant blocage").fill("5");
  await page
    .getByRole("button", { name: "Enregistrer les politiques", exact: true })
    .click();
  await expect(page.getByRole("status")).toContainText(
    "Enregistrement effectué",
  );
  await memberPage.evaluate(() => window.dispatchEvent(new Event("focus")));
  await expect(memberPage.getByText(/\/ 5 absences de sanction/)).toBeVisible();
  const publicContext = await browser.newContext({
      viewport: { width: 390, height: 844 },
    }),
    publicPage = await publicContext.newPage();
  await publicPage.goto(publicURL);
  await expect(publicPage.locator("#abonnements")).toBeVisible();
  await page.getByLabel("Tarif standard libre-1", { exact: true }).fill("100");
  await page.getByLabel("Activer une promotion", { exact: true }).check();
  await page
    .getByLabel("Intitulé de la promotion")
    .fill("Promotion test Gym Park");
  await page.getByLabel("Réduction en pourcentage", { exact: true }).check();
  await page.getByLabel("Pourcentage de réduction").fill("20");
  await savePricing();
  await expect(
    page.getByText("Paramètres enregistrés.", { exact: false }),
  ).toBeVisible();
  await publicPage.evaluate(() => window.dispatchEvent(new Event("focus")));
  await expect(publicPage.locator(".promotion-block h2")).toHaveText(
    "Promotion test Gym Park",
  );
  await expect(
    publicPage.locator(".plan-card.featured .price-row").first(),
  ).toContainText("80");
  await expect(
    publicPage.locator(".plan-card.featured .price-row del").first(),
  ).toHaveText("100 DT");
  await page.getByLabel("Nouveaux prix personnalisés", { exact: true }).check();
  await page
    .getByLabel("Prix promotionnel libre-1", { exact: true })
    .fill("85");
  await savePricing();
  await publicPage.evaluate(() => window.dispatchEvent(new Event("focus")));
  await expect(
    publicPage.locator(".plan-card.featured .price-row").first(),
  ).toContainText("85");
  await page
    .getByLabel("Afficher la section Abonnements sur le site vitrine", {
      exact: true,
    })
    .uncheck();
  await savePricing();
  await publicPage.evaluate(() => window.dispatchEvent(new Event("focus")));
  await expect(publicPage.locator("#abonnements")).toHaveCount(0);
  await expect(
    publicPage.locator('.desktop-nav a[href="/#contact"]'),
  ).toContainText("03");
  await publicPage.getByRole("button", { name: "Ouvrir le menu" }).click();
  await expect(publicPage.locator(".mobile-menu nav a")).toHaveCount(3);
  await publicPage.locator('.mobile-menu a[href="/#contact"]').click();
  await expect(publicPage.getByRole("dialog")).not.toBeVisible();
  await expect(publicPage).toHaveURL(/#contact$/);
  await expect(
    publicPage.locator('.desktop-nav a[href="/#contact"]'),
  ).toHaveAttribute("aria-current", "location");
  await page
    .getByLabel("Afficher la section Abonnements sur le site vitrine", {
      exact: true,
    })
    .check();
  await page.getByLabel("Activer une promotion", { exact: true }).uncheck();
  await savePricing();
  await publicPage.evaluate(() => window.dispatchEvent(new Event("focus")));
  await expect(publicPage.locator("#abonnements")).toHaveCount(1);
  await expect(
    publicPage.locator('.desktop-nav a[href="/#contact"]'),
  ).toContainText("04");
  await expect(publicPage.locator(".promotion-block")).toHaveCount(0);
  await expect(
    publicPage.locator(".plan-card.featured .price-row").first(),
  ).toContainText("100");
  await expect(publicPage.locator(".plan-prices del")).toHaveCount(0);
  await page.screenshot({
    path: `artifacts/admin-${info.project.name}-settings.png`,
    fullPage: true,
  });
  await page.goto(`${adminURL}/historique`);
  await expect(
    page.getByRole("heading", { name: "Historique des actions" }),
  ).toBeVisible();
  await expect(
    page.getByText("Réservation pour un adhérent", { exact: true }).first(),
  ).toBeVisible();
  // Move only an isolated test occurrence into the past to exercise the real attendance UI.
  const attendanceSession = sessions.find(
    (s: { id: string }) => s.id !== session.id,
  );
  const accounts = await (
    await admin.get(`${api}/members?search=${member}`)
  ).json();
  const memberAccount = accounts.items[0];
  const attendanceRoom = await (
    await admin.get(`${api}/spinning/sessions/${attendanceSession.id}`)
  ).json();
  expect(
    (
      await admin.post(
        `${api}/spinning/sessions/${attendanceSession.id}/staff-reservations`,
        {
          data: {
            memberId: memberAccount.memberId,
            bikeId: attendanceRoom.bikes[0].bikeId,
          },
        },
      )
    ).ok(),
  ).toBeTruthy();
  const database = /Database=(gympark_web_[a-f0-9]{16})(?:;|$)/.exec(
    process.env.ConnectionStrings__GymDb || "",
  )?.[1];
  if (!database) throw new Error("Isolated test database required");
  if (!/^[a-f0-9-]{36}$/.test(attendanceSession.id))
    throw new Error("Invalid test session");
  execFileSync(
    "psql",
    [
      "-h",
      "127.0.0.1",
      "-p",
      "55432",
      "-U",
      "gympark",
      "-d",
      database,
      "-v",
      "ON_ERROR_STOP=1",
    ],
    {
      input: `UPDATE "SpinSessions" SET "StartsAt"=CURRENT_TIMESTAMP - interval '2 hours', "EndsAt"=CURRENT_TIMESTAMP - interval '1 hour' WHERE "Id"='${attendanceSession.id}';`,
      stdio: ["pipe", "pipe", "pipe"],
    },
  );
  await page.goto(`${adminURL}/reservations?session=${attendanceSession.id}`);
  await page.getByRole("button", { name: "Absent", exact: true }).click();
  await page
    .getByRole("button", { name: "ENREGISTRER LES PRÉSENCES", exact: true })
    .click();
  await page
    .getByRole("button", { name: "Confirmer les présences", exact: true })
    .click();
  await expect(page.getByRole("dialog")).not.toBeVisible();
  await expect(
    page.getByRole("button", { name: "Absent", exact: true }),
  ).toHaveAttribute("aria-pressed", "true");
  await page.screenshot({
    path: `artifacts/admin-${info.project.name}-attendance.png`,
    fullPage: true,
  });
  await page.goto(`${adminURL}/adherents`);
  await page
    .getByRole("textbox", { name: "Rechercher un compte" })
    .fill(member);
  await page.getByRole("button", { name: "Détails", exact: true }).click();
  await page
    .getByRole("button", { name: "Réinitialiser la sanction", exact: true })
    .click();
  await page.getByRole("button", { name: "Confirmer", exact: true }).click();
  await expect(page.getByRole("dialog")).not.toBeVisible();
  await page.goto(`${adminURL}/reservations?session=${attendanceSession.id}`);
  await page.getByRole("button", { name: "Présent", exact: true }).click();
  await page
    .getByRole("button", { name: "ENREGISTRER LES PRÉSENCES", exact: true })
    .click();
  await page
    .getByRole("button", { name: "Confirmer les présences", exact: true })
    .click();
  await expect(page.getByRole("dialog")).not.toBeVisible();
  await expect(
    page.getByRole("button", { name: "Présent", exact: true }),
  ).toHaveAttribute("aria-pressed", "true");
  const counters = await (
    await admin.get(`${api}/spinning/members/${memberAccount.memberId}`)
  ).json();
  expect(counters.overview.totalAbsences).toBe(0);
  expect(counters.overview.sanctionAbsences).toBe(0);
  expect(counters.completedCourses).toBe(1);
  // Cancel at club level and verify the member history without generating an absence.
  expect(
    (await admin.post(`${api}/spinning/sessions/${session.id}/cancel`)).ok(),
  ).toBeTruthy();
  await memberPage.goto(`${publicURL}/espace-membre/reservations`);
  await expect(memberPage.getByText("Annulée", { exact: true })).toBeVisible();
  if ((page.viewportSize()?.width || 1440) < 800) {
    await page
      .getByRole("button", { name: "Ouvrir le menu", exact: true })
      .click();
    await page
      .getByRole("navigation", { name: "Navigation équipe" })
      .getByRole("link", { name: "Salle de Spinning", exact: true })
      .click();
    await expect(
      page.getByRole("button", { name: "Ouvrir le menu", exact: true }),
    ).toBeVisible();
  }
  expect(
    await page.evaluate(
      () => document.documentElement.scrollWidth <= innerWidth + 1,
    ),
  ).toBe(true);
  expect(errors).toEqual([]);
  await memberContext.close();
  await publicContext.close();
  await admin.dispose();
});
