import assert from "node:assert/strict";
import { mkdir, writeFile } from "node:fs/promises";
import { createRequire } from "node:module";
import { join } from "node:path";

const [url, playwrightPath, executablePath, output] = process.argv.slice(2);
const require = createRequire(import.meta.url);
const { chromium } = require(playwrightPath);
await mkdir(output, { recursive: true });
const browser = await chromium.launch({ executablePath, headless: true });
const errors = [];
const screen = { width: 1366, height: 900 };
const requestTimeout = { timeout: 10000 };
const site = (name, params = {}) => url + "index.php?" + new URLSearchParams({ page: name, ...params });
const load = async (page, name, params) => {
  const response = await page.goto(site(name, params), { waitUntil: "networkidle" });
  assert.equal(response.status(), 200);
};
const watch = (page) => {
  page.on("pageerror", (error) => errors.push(error.message));
  return page;
};
const fits = (page) => page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1);

try {
  const desktop = watch(await browser.newPage({ viewport: screen, deviceScaleFactor: 1 }));
  await load(desktop, "home");
  assert(await desktop.locator(".hero-art img").evaluate((image) => image.naturalWidth === 1756));
  await desktop.locator(".language-switch").click();
  assert.match(await desktop.locator("h1").innerText(), /共享资源/);
  await desktop.screenshot({ path: join(output, "home-desktop.png") });
  await desktop.locator(".top-nav a").filter({ hasText: "资源目录" }).click();
  assert.match(await desktop.locator("h1").innerText(), /浏览资源/);
  await desktop.locator(".language-switch").click();
  assert.equal(await desktop.locator("h1").innerText(), "Browse resources");
  await desktop.goBack();
  assert.match(await desktop.locator("h1").innerText(), /Shared resources/);

  const student = watch(await browser.newPage({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true }));
  await load(student, "register");
  await student.locator('input[name="account"]').fill("browser_student");
  await student.locator('input[name="password"]').fill("Demo-browser-111");
  await student.locator('input[name="confirm"]').fill("Demo-browser-111");
  await student.locator('main button[type="submit"], main form button').first().click();
  await student.waitForURL("**page=login", requestTimeout);
  await student.locator('input[name="account"]').fill("browser_student");
  await student.locator('input[name="password"]').fill("Demo-browser-111");
  await student.locator("main button").first().click();
  await student.waitForURL("**page=my-reservations", requestTimeout);
  await load(student, "catalog", { q: "Camera" });
  const nextDay = new Date(Date.now() + 24 * 60 * 60 * 1000);
  const formatter = new Intl.DateTimeFormat("en-CA", { timeZone: "Asia/Hong_Kong", year: "numeric", month: "2-digit", day: "2-digit" });
  const dateParts = formatter.formatToParts(nextDay);
  const part = (type) => dateParts.find((p) => p.type === type).value;
  const date = [part("year"), part("month"), part("day")].join("-");
  await student.locator('input[name="start"]').fill(date + "T18:00");
  await student.locator('input[name="end"]').fill(date + "T19:00");
  await student.getByRole("button", { name: "Search", exact: true }).click();
  await student.getByRole("link", { name: "LabLink Camera", exact: true }).click();
  await student.locator('input[type="checkbox"][value="3"]').check();
  await student.getByRole("button", { name: "Add selected units" }).click();
  await student.waitForURL("**page=reservation-create", requestTimeout);
  await student.locator('textarea[name="purpose"]').fill("Browser integration test");
  await student.getByRole("button", { name: "Confirm reservation" }).click();
  await student.waitForURL("**page=reservation-detail&id=*", requestTimeout);
  assert.match(await student.locator("main").innerText(), /Browser integration test/);
  assert(await fits(student), "reservation page overflows the mobile viewport");
  await student.locator(".language-switch").click();
  assert.match(await student.locator("h1").innerText(), /预约详情/);
  await student.screenshot({ path: join(output, "reservation-mobile.png"), fullPage: true });
  await student.getByRole("button", { name: "取消预约" }).click();
  await student.getByText("预约已取消，时段已释放。", { exact: true }).waitFor(requestTimeout);

  const staff = watch(await browser.newPage({ viewport: screen }));
  await load(staff, "login");
  await staff.locator('input[name="account"]').fill("lab_staff");
  await staff.locator('input[name="password"]').fill("Demo-workflow-74");
  await staff.locator("main button").first().click();
  await staff.waitForURL("**page=admin-dashboard", requestTimeout);
  await load(staff, "admin-assets", { view: "add-unit" });
  const assetInput = staff.locator('input[name="asset_tag"]');
  await assetInput.fill("DRAFT-ASSET");
  await staff.locator(".skip").focus();
  await staff.keyboard.press("Enter");
  assert.equal(await assetInput.inputValue(), "DRAFT-ASSET");
  assert(await assetInput.isVisible());
  assert.equal(await staff.evaluate(() => document.activeElement.id), "main");
  await load(staff, "admin-analytics");
  assert(await staff.locator("[data-query-time]").isVisible());
  await staff.screenshot({ path: join(output, "reports-desktop.png"), fullPage: true });
  assert.deepEqual(errors, []);
  const evidence = { browser: browser.version(), desktop: screen, mobile: { width: 390, height: 844 },
    passed: ["home image and bilingual back navigation", "register and login", "mobile catalogue and unit selection",
      "reservation and cancellation", "keyboard skip retains inventory form fields", "query time displayed"],
    page_errors: errors };
  await writeFile(join(output, "browser-result.json"), JSON.stringify(evidence, null, 2) + "\n");
} finally {
  await browser.close();
}
