import { expect, test as base } from "@playwright/test";
import { loadFixtures } from "./operator-fixtures.js";

export const test = base.extend({
  fx: async ({}, use, testInfo) => {
    const caseId = ["B-01", "B-02", "B-03", "B-04", "B-05", "B-06", "B-07", "B-08", "B-09"].find((id) => testInfo.title.startsWith(id + " ")) ?? null;
    if (!caseId) throw new Error("Unknown browser fixture case.");
    await use(await loadFixtures(caseId));
  },
});

export { expect };

export async function login(page, user, destination = "/reception") {
  await page.goto("/login");
  await page.getByPlaceholder("ban@example.com").fill(user.email);
  await page.locator('input[type="password"]').fill(user.password);
  await page.getByRole("button", { name: "Đăng nhập", exact: true }).click();
  await expect(page).toHaveURL(new RegExp(destination.replaceAll("/", "\\/")));
}
