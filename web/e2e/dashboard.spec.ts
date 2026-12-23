import { expect, test, type Page } from "@playwright/test";
import { shotDirectory } from "./browserArtifacts";
import { seedRichDashboard } from "./dashboardRichSeed";
import { AUTH, enterPin, lockOverlay, login, OWNER_NAME, OWNER_PIN, QUEUE_DR, sidebar, SIDEBAR } from "./support";

async function expectActiveMobileNavVisible(page: Page) {
  if (page.viewportSize()!.width >= 640) return;
  await expect.poll(() => sidebar(page).evaluate((nav) => {
    const active = nav.querySelector('[aria-current="page"]');
    if (!active) return false;
    const rail = nav.getBoundingClientRect();
    const item = active.getBoundingClientRect();
    return item.left >= rail.left - 1 && item.right <= rail.right + 1;
  })).toBe(true);
}

async function openOwnerDashboard(page: Page) {
  await page.goto("/?seedDay=1");
  await login(page, { name: OWNER_NAME, pin: OWNER_PIN });
  await expect(sidebar(page).getByRole("button", { name: SIDEBAR.navDay, exact: true })).toHaveAttribute("aria-current", "page");
  await expectActiveMobileNavVisible(page);
  const labels = (await sidebar(page).getByRole("button").allTextContents()).map((label) => label.trim());
  expect(labels.indexOf(SIDEBAR.navDashboard)).toBe(labels.indexOf(SIDEBAR.navReports) + 1);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navDashboard, exact: true }).evaluate((button) => (button as HTMLButtonElement).click());
  await expect(sidebar(page).getByRole("button", { name: SIDEBAR.navDashboard, exact: true })).toHaveAttribute("aria-current", "page");
  await expectActiveMobileNavVisible(page);
  await expect(page.getByRole("region", { name: SIDEBAR.navDashboard })).toBeVisible();
}

async function reloadRichDashboard(page: Page) {
  await seedRichDashboard(page);
  await page.reload();
  await login(page, { name: OWNER_NAME, pin: OWNER_PIN });
  await sidebar(page).getByRole("button", { name: SIDEBAR.navDashboard, exact: true }).evaluate((button) => (button as HTMLButtonElement).click());
  await expectActiveMobileNavVisible(page);
  await expect(page.getByRole("region", { name: SIDEBAR.navDashboard }).getByText("مفيش بيانات في الفترة دي")).toHaveCount(0);
}

for (const colorScheme of ["light", "dark"] as const) {
  test.describe(colorScheme, () => {
    test.use({ colorScheme });
    test("owner lands on day, then filters dashboard figures and charts", async ({ page }) => {
      await openOwnerDashboard(page);
      const dashboard = page.getByRole("region", { name: SIDEBAR.navDashboard });
      for (const label of ["زيارات اكتملت", "مرضى جداد", "التحصيل", "مستحقات الفواتير", "نسبة عدم الحضور", "أكتر الخدمات دخلاً", "التحصيل حسب طريقة الدفع", "مرضى جداد ومتابعة", "زيارات مكتملة حسب الطبيب"]) {
        await expect(dashboard.getByText(label, { exact: true }).first()).toBeVisible();
      }
      await page.getByRole("group", { name: "الفترة" }).getByRole("button", { name: "آخر 30 يوم" }).click();
      await expect(page.getByRole("group", { name: "الفترة" }).getByRole("button", { name: "آخر 30 يوم" })).toHaveAttribute("aria-pressed", "true");
      await page.getByRole("group", { name: "الطبيب" }).getByRole("button", { name: QUEUE_DR }).click();
      await expect(page.getByRole("group", { name: "الطبيب" }).getByRole("button", { name: QUEUE_DR })).toHaveAttribute("aria-pressed", "true");
      await expect(dashboard.getByText("زيارات مكتملة حسب الطبيب")).toHaveCount(0);
      if (page.viewportSize()!.width >= 1024) {
        const patientCard = dashboard.getByRole("heading", { name: "مرضى جداد ومتابعة" }).locator("../../..");
        await expect(patientCard).toHaveCSS("grid-column-end", "span 2");
      }
      await sidebar(page).getByRole("button", { name: SIDEBAR.navReports, exact: true }).click();
      await expect(page.getByRole("region", { name: SIDEBAR.navDashboard })).toHaveCount(0);
      await page.getByRole("button", { name: AUTH.lockButtonLabel, exact: true }).click();
      await expect(lockOverlay(page)).toBeVisible();
      await enterPin(page, OWNER_PIN);
      await expect(lockOverlay(page)).toBeHidden();
      await expect(sidebar(page).getByRole("button", { name: SIDEBAR.navReports, exact: true })).toHaveAttribute("aria-current", "page");
    });
    test("non-owner has no dashboard rail item", async ({ page }) => {
      await page.goto("/?seedDay=1");
      await login(page);
      await expect(sidebar(page).getByRole("button", { name: SIDEBAR.navDashboard, exact: true })).toHaveCount(0);
    });
    test("keeps chart labels clear and switches daily bars to a monthly line", async ({ page }, info) => {
      if (info.project.name === "mobile") await page.setViewportSize({ width: 375, height: 844 });
      await openOwnerDashboard(page);
      await reloadRichDashboard(page);
      const checkGutters = async () => {
        const charts = page.getByRole("region", { name: SIDEBAR.navDashboard }).locator('svg[role="img"]:visible');
        await expect(charts).toHaveCount(3);
        const positions = await charts.evaluateAll((svgs) => svgs.map((svg) => {
          const bounds = svg.getBoundingClientRect();
          const axes = [...svg.querySelectorAll('text[text-anchor="end"]')].map((element) => element.getBoundingClientRect());
          // A zero-height bar (an empty day) has an empty box, which Chromium 161 places at the
          // SVG's origin; it draws nothing, so only boxes with an extent mark the plot's edge.
          const plots = [...svg.querySelectorAll("rect, path")].map((element) => element.getBoundingClientRect())
            .filter((box) => box.width > 0 || box.height > 0);
          const labels = [...svg.querySelectorAll('text[y="190"]')].map((element) => element.getBoundingClientRect());
          return { axisRight: Math.max(...axes.map((box) => box.right)), plotLeft: Math.min(...plots.map((box) => box.left)),
            labelsInside: labels.every((box) => box.left >= bounds.left - 1 && box.right <= bounds.right + 1) };
        }));
        for (const position of positions) {
          expect(position.axisRight + 4).toBeLessThan(position.plotLeft);
          expect(position.labelsInside).toBe(true);
        }
      };
      const collection = page.getByRole("img", { name: "التحصيل", exact: true });
      await expect(collection.locator("rect").first()).toBeVisible();
      await expect(collection.locator("path")).toHaveCount(0);
      await checkGutters();
      await page.getByRole("group", { name: "الفترة" }).getByRole("button", { name: "آخر 6 شهور" }).click();
      await expect(collection.locator("path")).toHaveCount(1);
      await expect(collection.locator("rect")).toHaveCount(0);
      await checkGutters();
      const november = await page.getByRole("img", { name: "مرضى جداد ومتابعة" }).evaluate((svg) => {
        const groups = [...svg.querySelectorAll("g")].filter((group) => group.querySelectorAll("rect").length === 2);
        const [returning, newcomer] = groups.at(-1)!.querySelectorAll("rect");
        const left = returning.getBoundingClientRect();
        const right = newcomer.getBoundingClientRect();
        return { returningHeight: left.height, newHeight: right.height, grouped: left.right < right.left };
      });
      expect(november.returningHeight).toBeGreaterThan(0);
      expect(november.newHeight).toBeGreaterThan(0);
      expect(november.grouped).toBe(true);
    });
    test("new dashboard states @screenshot", async ({ page }, info) => {
      await openOwnerDashboard(page);
      await reloadRichDashboard(page);
      if (info.project.name === "mobile") await page.setViewportSize({ width: 375, height: 844 });
      const folder = shotDirectory("e2e/screenshots");
      const capture = async (state: string) => page.screenshot({ path: `${folder}/owner-dashboard-${state}-${info.project.name}-${colorScheme}.png`, fullPage: true, animations: "disabled" });
      await capture("rich-daily-bars");
      await page.getByRole("group", { name: "الفترة" }).getByRole("button", { name: "آخر 6 شهور" }).click();
      await capture("rich-monthly-grouped");
    });
  });
}
