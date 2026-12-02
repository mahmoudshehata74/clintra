import { expect, test, type Page } from "@playwright/test";
import { shotDirectory } from "./browserArtifacts";
import { AUTH, enterPin, lockOverlay, login, OWNER_NAME, OWNER_PIN, QUEUE_DR, sidebar, SIDEBAR } from "./support";

async function openOwnerDashboard(page: Page) {
  await page.goto("/?seedDay=1");
  await login(page, { name: OWNER_NAME, pin: OWNER_PIN });
  await expect(sidebar(page).getByRole("button", { name: SIDEBAR.navDashboard, exact: true })).toHaveAttribute("aria-current", "page");
  await expect(page.getByRole("region", { name: SIDEBAR.navDashboard })).toBeVisible();
}

for (const colorScheme of ["light", "dark"] as const) {
  test.describe(colorScheme, () => {
    test.use({ colorScheme });
    test("owner lands on dashboard and filters all figures and charts", async ({ page }) => {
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
    test("new dashboard states @screenshot", async ({ page }, info) => {
      await openOwnerDashboard(page);
      const folder = shotDirectory("e2e/screenshots");
      const capture = async (state: string) => page.screenshot({ path: `${folder}/owner-dashboard-${state}-${info.project.name}-${colorScheme}.png`, fullPage: true, animations: "disabled" });
      await capture("default");
      await page.getByRole("group", { name: "الفترة" }).getByRole("button", { name: "آخر 30 يوم" }).click();
      await capture("last-30-days");
      await page.getByRole("group", { name: "الطبيب" }).getByRole("button", { name: QUEUE_DR }).click();
      await capture("doctor");
    });
  });
}
