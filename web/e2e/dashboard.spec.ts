import { expect, test, type Page } from "@playwright/test";
import { shotDirectory } from "./browserArtifacts";
import { seedRichDashboard } from "./dashboardRichSeed";
import { AUTH, enterPin, lockOverlay, login, OWNER_NAME, OWNER_PIN, QUEUE_DR, sidebar, SIDEBAR } from "./support";

async function openOwnerDashboard(page: Page) {
  await page.goto("/?seedDay=1");
  await login(page, { name: OWNER_NAME, pin: OWNER_PIN });
  await expect(sidebar(page).getByRole("button", { name: SIDEBAR.navDay, exact: true })).toHaveAttribute("aria-current", "page");
  const labels = (await sidebar(page).getByRole("button").allTextContents()).map((label) => label.trim());
  expect(labels.indexOf(SIDEBAR.navDashboard)).toBe(labels.indexOf(SIDEBAR.navReports) + 1);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navDashboard, exact: true }).click();
  await expect(sidebar(page).getByRole("button", { name: SIDEBAR.navDashboard, exact: true })).toHaveAttribute("aria-current", "page");
  await expect(page.getByRole("region", { name: SIDEBAR.navDashboard })).toBeVisible();
}

async function reloadRichDashboard(page: Page) {
  await seedRichDashboard(page);
  await page.reload();
  await login(page, { name: OWNER_NAME, pin: OWNER_PIN });
  await sidebar(page).getByRole("button", { name: SIDEBAR.navDashboard, exact: true }).click();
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
    test("keeps mobile chart labels inside the chart at 375px", async ({ page }, info) => {
      test.skip(info.project.name !== "mobile");
      await page.setViewportSize({ width: 375, height: 844 });
      await openOwnerDashboard(page);
      await reloadRichDashboard(page);
      const chart = page.getByRole("img", { name: "التحصيل", exact: true }).first();
      await expect(chart).toBeVisible();
      const positions = await chart.evaluate((svg) => {
        const bounds = svg.getBoundingClientRect();
        return [...svg.querySelectorAll('text[y="190"]')].map((label) => {
          const box = label.getBoundingClientRect();
          return { left: box.left, right: box.right, chartLeft: bounds.left, chartRight: bounds.right };
        });
      });
      expect(positions).toHaveLength(3);
      for (const position of positions) {
        expect(position.left).toBeGreaterThanOrEqual(position.chartLeft);
        expect(position.right).toBeLessThanOrEqual(position.chartRight);
      }
    });
    test("new dashboard states @screenshot", async ({ page }, info) => {
      await openOwnerDashboard(page);
      await reloadRichDashboard(page);
      if (info.project.name === "mobile") await page.setViewportSize({ width: 375, height: 844 });
      const folder = shotDirectory("e2e/screenshots");
      const capture = async (state: string) => page.screenshot({ path: `${folder}/owner-dashboard-${state}-${info.project.name}-${colorScheme}.png`, fullPage: true, animations: "disabled" });
      await capture("rich-this-month");
      await page.getByRole("group", { name: "الفترة" }).getByRole("button", { name: "آخر 6 شهور" }).click();
      await capture("rich-6-months");
    });
  });
}
