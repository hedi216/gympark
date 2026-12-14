import { test, expect, devices, type Page } from "@playwright/test";

const chrome = [
  ["Appuyez sur l’icône de partage de votre navigateur.", "01-partager"],
  ["Sélectionnez Ajouter à l’écran d’accueil dans le menu de partage.", "02-ajouter-ecran-accueil"],
  ["Conservez l’option Ouvrir en tant que Web App activée, puis appuyez sur Ajouter.", "03-confirmer-ajout"],
  ["Retrouvez l’icône Gym Park sur votre écran d’accueil et ouvrez l’application.", "04-ouvrir-gym-park"],
  ["Votre application Gym Park est prête à être utilisée.", "05-application-ouverte"],
];

async function open(page: Page) {
  await page.goto("/connexion");
  await page.getByRole("button", { name: "Télécharger pour iOS" }).click();
  return page.getByRole("dialog");
}
const loaded = (page: Page) =>
  expect.poll(() => page.locator(".ios-guide-figure img").evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth)).toBe(512);

for (const [width, height] of [[1440, 900], [768, 1024], [390, 844], [320, 568]]) {
  test(`iOS guide steps, pictures and closing at ${width}px`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    const external: string[] = [];
    page.on("request", (r) => { if (!/^(http:\/\/localhost|data:)/.test(r.url()) && !/fonts\.(googleapis|gstatic)/.test(r.url())) external.push(r.url()); });
    const dialog = await open(page);
    await expect(dialog.getByRole("heading", { name: "Installer Gym Park" })).toBeVisible();
    await expect(dialog.getByRole("button", { name: "Chrome" })).toHaveAttribute("aria-pressed", "true");
    const previous = dialog.getByRole("button", { name: "Étape précédente" });
    await expect(previous).toBeDisabled();
    for (const [i, [text, image]] of chrome.entries()) {
      await expect(dialog).toContainText(text);
      await expect(dialog).toContainText(i < 4 ? `Étape ${i + 1} sur 4` : "Terminé");
      await expect(dialog.locator(".ios-guide-figure img")).toHaveAttribute("src", `/ios-guide/${image}.png`);
      await loaded(page);
      await expect(dialog.locator(".ios-guide-progress li.done")).toHaveCount(i + 1);
      // Everything fits: no sideways scrolling and the arrows stay on screen.
      expect(await page.evaluate(() => document.querySelector("dialog")!.scrollWidth - document.querySelector("dialog")!.clientWidth)).toBe(0);
      if (height >= 800) await expect(dialog.locator(".ios-guide-nav")).toBeInViewport({ ratio: 1 });
      if (i < 4) await dialog.getByRole("button", { name: "Étape suivante" }).click();
    }
    await previous.click();
    await expect(dialog).toContainText(chrome[3][0]);
    await page.keyboard.press("ArrowRight");
    await dialog.getByRole("button", { name: "Terminer" }).click();
    await expect(page.getByRole("dialog")).toHaveCount(0);
    for (const close of [() => page.getByRole("button", { name: "Fermer" }).click(), () => page.keyboard.press("Escape")]) {
      await page.getByRole("button", { name: "Télécharger pour iOS" }).click();
      await expect(page.getByRole("dialog")).toContainText("Étape 1 sur 4");
      await close();
      await expect(page.getByRole("dialog")).toHaveCount(0);
    }
    await expect(page).toHaveURL(/\/connexion$/);
    await page.getByLabel("Username ou e-mail").fill("essai");
    await expect(page.getByRole("button", { name: "Se connecter", exact: true })).toBeEnabled();
    expect(external).toEqual([]);
  });
}

const safari = [
  ["puis sélectionnez « Partager ».", "01-safari-partager"],
  ["Sélectionnez « Sur l’écran d’accueil » dans le menu de partage.", "02-safari-ajouter-ecran-accueil"],
  ["Conservez le nom Gym Park, laissez « Ouvrir comme app web » activé", "03-safari-confirmer-ajout"],
  [chrome[3][0], "04-safari-ouvrir-gym-park"],
  chrome[4],
];

for (const device of ["iPhone 13", "iPhone SE"]) {
  test(`Chrome comes first, Safari shows its own screenshots on ${device}`, async ({ browser }) => {
    const context = await browser.newContext({ ...devices[device], defaultBrowserType: undefined });
    const page = await context.newPage();
    await page.goto("http://localhost:5180/connexion");
    await page.getByRole("button", { name: "Télécharger pour iOS" }).tap();
    const dialog = page.getByRole("dialog");
    // Even in Safari, the guide opens on Chrome, listed first.
    await expect(dialog.getByRole("group", { name: "Votre navigateur" }).getByRole("button")).toHaveText(["Chrome", "Safari"]);
    await expect(dialog.getByRole("button", { name: "Chrome" })).toHaveAttribute("aria-pressed", "true");
    await dialog.getByRole("button", { name: "Safari" }).tap();
    const picture = dialog.locator(".ios-guide-figure img");
    for (const [i, [text, image]] of safari.entries()) {
      await expect(dialog).toContainText(text);
      await expect(dialog).toContainText(i < 4 ? `Étape ${i + 1} sur 4` : "Terminé");
      await expect(picture).toHaveAttribute("src", `/ios-guide/${image}.png`);
      await expect.poll(() => picture.evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth > 0)).toBe(true);
      expect(await page.evaluate(() => document.querySelector("dialog")!.scrollWidth - document.querySelector("dialog")!.clientWidth)).toBe(0);
      if (i < 4) await dialog.getByRole("button", { name: "Étape suivante" }).tap();
    }
    await dialog.getByRole("button", { name: "Chrome" }).tap();
    await expect(picture).toHaveAttribute("src", "/ios-guide/01-partager.png");
    await dialog.getByRole("button", { name: "Fermer" }).tap();
    await page.getByRole("button", { name: "Télécharger pour iOS" }).tap();
    await expect(dialog.getByRole("button", { name: "Chrome" })).toHaveAttribute("aria-pressed", "true");
    await context.close();
  });
}
