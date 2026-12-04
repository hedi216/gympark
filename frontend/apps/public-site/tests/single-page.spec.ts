import { test, expect, type Page } from "@playwright/test";

async function expectAligned(page: Page, anchor: string) {
  await expect.poll(() => page.evaluate(id => {
    const top = document.getElementById(id)!.getBoundingClientRect().top;
    const offset = id === "accueil" ? 0 : document.querySelector("header")!.getBoundingClientRect().height + 24;
    return Math.abs(top - offset);
  }, anchor)).toBeLessThan(2);
}

for (const width of [1440, 1024, 768, 390, 320]) {
  test(`public anchors, SVG icons and mobile dismissal at ${width}px`, async ({ page }) => {
    await page.setViewportSize({ width, height: 844 });
    await page.goto("/");
    await expect(page.locator("h1")).toHaveCount(1);
    const documentToken = await page.evaluate(() => {
      const token = Math.random().toString();
      document.documentElement.dataset.navigationTest = token;
      return token;
    });
    for (const [index, anchor] of ["accueil", "club", "abonnements", "contact"].entries()) {
      if (width < 850) await page.getByRole("button", { name: "Ouvrir le menu" }).click();
      const nav = page.locator(width < 850 ? ".mobile-menu nav" : ".desktop-nav");
      await expect(nav.locator("a")).toHaveCount(4);
      await nav.locator("a").nth(index).click();
      await expect(page).toHaveURL(new RegExp(`/#${anchor}$`));
      await expect(page.getByRole("dialog")).not.toBeVisible();
      await expectAligned(page, anchor);
      await expect(page.locator(`.desktop-nav a[href="/#${anchor}"]`)).toHaveAttribute("aria-current", "location");
      expect(await page.locator("header").evaluate(el => el.getBoundingClientRect().top)).toBe(0);
      expect(await page.evaluate(() => document.documentElement.dataset.navigationTest)).toBe(documentToken);
      expect(await page.evaluate(() => document.body.style.overflow)).not.toBe("hidden");
    }
    const text = await page.locator("body").innerText();
    expect(text).not.toMatch(/(?:\p{Extended_Pictographic}|[\u2190-\u21ff\u2600-\u27bf]|\ufe0f)/u);
    await expect(page.locator(".activity-art svg")).toHaveCount(6);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
  });
}

test("deep links, repeated anchors and browser history keep the same page", async ({ page }) => {
  await page.goto("/#club");
  await expectAligned(page, "club");
  await page.locator(".why-section .text-link").click();
  await expectAligned(page, "club");
  await page.locator(".header-actions .gp-button").click();
  await expect(page).toHaveURL(/\/#contact$/);
  await expectAligned(page, "contact");
  await page.goBack();
  await expect(page).toHaveURL(/\/#club$/);
  await expectAligned(page, "club");
});

for (const width of [1440, 768, 390]) {
  test(`manual scroll updates active section and hash without extra scrolling at ${width}px`, async ({ page }) => {
    await page.setViewportSize({ width, height: 844 });
    await page.goto("/");
    await expect(page).toHaveURL(/#accueil$/);
    await page.evaluate(() => document.fonts.ready);
    const historyLength = await page.evaluate(() => history.length);
    for (const anchor of ["club", "abonnements", "contact", "abonnements", "club", "accueil"]) {
      const position = await page.evaluate(id => {
        const section = document.getElementById(id)!;
        const top = id === "accueil" ? 0 : section.offsetTop + 150;
        window.scrollTo({ top, behavior: "instant" });
        return window.scrollY;
      }, anchor);
      await expect(page).toHaveURL(new RegExp(`#${anchor}$`));
      await expect(page.locator(`.desktop-nav a[href="/#${anchor}"]`)).toHaveAttribute("aria-current", "location");
      await expect(page.locator(`.mobile-menu a[href="/#${anchor}"]`)).toHaveAttribute("aria-current", "location");
      await expect(page.locator(".desktop-nav [aria-current]")).toHaveCount(1);
      if (width >= 850) {
        await expect.poll(() => page.evaluate(() => {
          const link = document.querySelector('.desktop-nav [aria-current]')!.getBoundingClientRect();
          const line = document.querySelector('.nav-indicator')!.getBoundingClientRect();
          return Math.abs(link.left - line.left) + Math.abs(link.width - line.width);
        })).toBeLessThan(2);
      }
      expect(await page.evaluate(() => window.scrollY)).toBe(position);
      expect(await page.evaluate(() => history.length)).toBe(historyLength);
      expect(await page.locator("header").evaluate(el => el.getBoundingClientRect().top)).toBe(0);
      await expect(page.locator("header")).toHaveClass(anchor === "accueil" ? /over-hero\s*$/ : /is-scrolled/);
    }
    // A link must still work after replaceState has synced a manual scroll.
    if (width < 850) await page.getByRole("button", { name: "Ouvrir le menu" }).click();
    await page.locator(`${width < 850 ? ".mobile-menu" : ".desktop-nav"} a[href="/#club"]`).click();
    await expectAligned(page, "club");
    await expect(page.getByRole("dialog")).not.toBeVisible();
    await page.screenshot({ path: test.info().outputPath(`sticky-${width}.png`) });
  });
}

test("smooth navigation settles on the requested section with normal motion", async ({ page }) => {
  await page.emulateMedia({ reducedMotion: "no-preference" });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto("/");
  await page.evaluate(() => document.fonts.ready);
  for (const anchor of ["contact", "club", "accueil"]) {
    await page.locator(`.desktop-nav a[href="/#${anchor}"]`).click();
    await expectAligned(page, anchor);
    await expect(page).toHaveURL(new RegExp(`#${anchor}$`));
    await expect(page.locator(`.desktop-nav a[href="/#${anchor}"]`)).toHaveAttribute("aria-current", "location");
  }
});

test("hidden subscriptions adapt deep links and manual ScrollSpy without stale anchors", async ({ page }) => {
  await page.route("**/api/public/pricing", route => route.fulfill({ json: { visible: false, promotionEnabled: false, promotionTitle: "", promotionMode: "Custom", percentage: 0, prices: [] } }));
  await page.goto("/abonnements");
  await expect(page.locator("#abonnements")).toHaveCount(0);
  await expect(page).toHaveURL(/\/#contact$/);
  await expect(page.locator('.desktop-nav a[href="/#contact"]')).toContainText("03");
  for (const id of ["club", "accueil", "contact", "club"]) {
    await page.evaluate(anchor => document.getElementById(anchor)!.scrollIntoView({ behavior: "instant" }), id);
    await expect(page.locator(`.desktop-nav a[href="/#${id}"]`)).toHaveAttribute("aria-current", "location");
    await expect(page).toHaveURL(new RegExp(`#${id}$`));
    expect(await page.locator("header").evaluate(el => el.getBoundingClientRect().top)).toBe(0);
  }
  await page.goto("/#abonnements");
  await expect(page).toHaveURL(/\/#contact$/);
  await expect(page.locator('a[href="/#abonnements"], a[href="#abonnements"]')).toHaveCount(0);
  const icon = await page.request.get("/apple-touch-icon.png");
  expect(icon.ok()).toBe(true);
  const bytes = await icon.body();
  expect(bytes.readUInt32BE(16)).toBe(180);
  expect(bytes.readUInt32BE(20)).toBe(180);
});
