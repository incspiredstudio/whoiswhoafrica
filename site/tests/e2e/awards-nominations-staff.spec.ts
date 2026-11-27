import { test, expect } from "@playwright/test";
import { expectNoA11yViolations } from "./helpers/a11y";
import { assertNoHorizontalScroll } from "./helpers/page";
import { adminUrl, loginAs, removeStaff, runHelper, seedStaff, staffReady, STAFF_SKIP_REASON } from "./helpers/staff-users";

// Awards > Nominations for staff (REQ-267, REQ-031, REQ-202, REQ-266): "Add to nominations" (its own screen) is a type-ahead combobox
// (arrow keys, Enter, Escape, a live count, no page reload) that shows the picked profile as a card with Change and warns when the
// profile is already nominated in the chosen category; the filters have an award group that narrows the grouped category select,
// with counts; the list has the staff-only "Nominated by" column. Runs at 360 and 1280 px and passes axe. Fictional names only;
// seed-staff-ui-b.php makes one category with two nominated, reviewed organisations per width and removes them. Needs
// WIW_THEME_READY=1, WIW_SECRETS_FILE, WIW_E2E_TEST_MODE=1 and E2E_STAFF_PASS; skips without them.

type Seed = { category: number; nominations: number[]; profiles: number[]; names: string[] };

test.describe("Awards > Nominations staff tools", () => {
  test.skip(!staffReady(), STAFF_SKIP_REASON);
  test.skip(({ viewport }) => ![360, 1280].includes(viewport?.width ?? 0), "runs in the 360 and 1280 px projects");
  test.describe.configure({ mode: "serial" });
  test.setTimeout(120_000);

  let seed: Seed;
  let width = 0;

  test.beforeAll(() => {
    seedStaff();
  });
  test.beforeEach(({ viewport }) => {
    width = viewport?.width ?? 0;
    seed = runHelper<Seed>("seed-staff-ui-b.php", `n${width}`);
  });
  test.afterAll(({}, info) => {
    runHelper("seed-staff-ui-b.php", `n${info.project.name.replace(/\D/g, "")}`, "remove");
    removeStaff();
  });

  const nominationsUrl = (extra = "") => adminUrl(`admin.php?page=wiw-nominations${extra}`);
  const addUrl = () => adminUrl("admin.php?page=wiw-nomination-add");

  test("type-ahead: keyboard picks a profile without a reload, shows its card, and warns about a duplicate", async ({ page, baseURL }) => {
    await loginAs(page, baseURL as string, "editor");
    await page.goto(addUrl());
    const box = page.getByRole("combobox", { name: "Find a profile" });
    const list = page.getByRole("listbox", { name: "Matching profiles" });
    const status = page.locator("[data-wiw-picker-status]");
    await expect(box).toHaveAttribute("aria-expanded", "false");
    // The no-script Search button is hidden once the script runs.
    await expect(page.locator("#wiw-add-nominee .wiw-awards-nojs")).toBeHidden();

    let reloaded = false;
    page.on("framenavigated", (frame) => {
      if (frame === page.mainFrame()) reloaded = true;
    });
    await box.fill(seed.names[0].slice(0, 14));
    await expect(list).toBeVisible();
    await expect(box).toHaveAttribute("aria-expanded", "true");
    await expect(status).toContainText(/profiles? found/);
    expect(await list.getByRole("option").count()).toBeLessThanOrEqual(10);

    // Narrow to the one profile, then choose it with the keyboard.
    await box.fill(seed.names[0]);
    await expect(list.getByRole("option")).toHaveCount(1);
    await expect(status).toContainText("1 profile found");
    await box.press("ArrowDown");
    const option = list.getByRole("option").first();
    await expect(option).toHaveAttribute("aria-selected", "true");
    await expect(box).toHaveAttribute("aria-activedescendant", (await option.getAttribute("id")) as string);
    await box.press("Enter");
    await expect(list).toBeHidden();
    await expect(box).toHaveAttribute("aria-expanded", "false");
    const card = page.locator("[data-wiw-picked]");
    await expect(card).toBeVisible();
    await expect(card.locator("[data-wiw-picked-name]")).toHaveText(seed.names[0]);
    await expect(card.locator("[data-wiw-picked-state]")).toHaveText("Public");
    await expect(page.locator("[data-wiw-unreviewed]")).toBeHidden();
    expect(reloaded, "picking a profile does not reload the page").toBe(false);

    // The grouped category select; the profile is already nominated in the seeded category.
    const category = page.locator("#wiw-f-nominee-category");
    await expect(category.locator("optgroup")).not.toHaveCount(0);
    await category.selectOption(String(seed.category));
    await expect(page.locator("[data-wiw-duplicate]")).toBeVisible();
    await expect(page.locator("[data-wiw-duplicate]")).toHaveText("Already nominated in this category.");
    await expectNoA11yViolations(page);
    await assertNoHorizontalScroll(page);

    // The server refuses it too, and says so.
    await page.getByRole("button", { name: "Add to nominations" }).click();
    await expect(page.locator(".notice-info")).toContainText("Already nominated in this category.");

    // Change clears the pick and puts the focus back in the search box.
    await page.goto(addUrl());
    await box.fill(seed.names[1]);
    await expect(list.getByRole("option")).toHaveCount(1);
    await list.getByRole("option").first().click();
    await expect(card).toBeVisible();
    await card.getByRole("link", { name: /Change/ }).click();
    await expect(card).toBeHidden();
    await expect(box).toBeFocused();
    await expect(box).toHaveValue("");
  });

  test("type-ahead: Escape closes the list; no match offers Create profile", async ({ page, baseURL }) => {
    await loginAs(page, baseURL as string, "editor");
    await page.goto(addUrl());
    const box = page.getByRole("combobox", { name: "Find a profile" });
    const list = page.getByRole("listbox", { name: "Matching profiles" });
    await box.fill(seed.names[0]);
    await expect(list).toBeVisible();
    await box.press("Escape");
    await expect(list).toBeHidden();
    await expect(box).toHaveAttribute("aria-expanded", "false");

    await box.fill("Zzqx Nobody Fictional");
    await expect(page.locator("[data-wiw-picker-status]")).toHaveText("No profile found.");
    await expect(page.locator("[data-wiw-none]")).toBeVisible();
    const create = page.getByRole("link", { name: "Create profile" });
    await expect(create).toBeVisible();
    await expect(create).toHaveAttribute("href", /page=wiw-profile-add.*return=nominations.*name=Zzqx/);
    await expectNoA11yViolations(page);
  });

  test("filters: the award group narrows the grouped category select, counts show, and Nominated by is listed", async ({ page, baseURL }) => {
    await loginAs(page, baseURL as string, "editor");
    await page.goto(nominationsUrl());
    // Add to nominations is a button to its own screen, and the page switch is a switch.
    await expect(page.getByRole("link", { name: "Add to nominations" })).toHaveAttribute("href", /page=wiw-nomination-add/);
    await expect(page.locator("#wiw-add-nominee")).toHaveCount(0);
    await expect(page.getByRole("switch", { name: "Nominations page" })).toBeVisible();
    const group = page.locator("#wiw-filter-group");
    const category = page.locator("#wiw-filter-category");
    await group.selectOption("technology-innovation");
    await expect(category.locator('optgroup[data-group="technology-innovation"]')).toHaveJSProperty("disabled", false);
    for (const other of await category.locator("optgroup").all()) {
      if ((await other.getAttribute("data-group")) !== "technology-innovation") await expect(other).toHaveJSProperty("disabled", true);
    }
    await expect(category.locator(`option[value="${seed.category}"]`)).toContainText("(2)");
    await category.selectOption(String(seed.category));
    await page.getByRole("button", { name: "Filter" }).click();
    await expect(page).toHaveURL(new RegExp(`group=technology-innovation.*category=${seed.category}`));
    await expect(page.locator(".wiw-awards-summary")).toContainText("2");
    for (const name of seed.names) await expect(page.locator("tr", { hasText: name })).toHaveCount(1);
    // Staff only: who nominated. Below 782 px WordPress folds the column into the row until it is opened.
    await expect(page.locator("th#nominated_by, th.column-nominated_by").first()).toBeAttached();
    await expect(page.locator("tr", { hasText: seed.names[0] }).locator(".column-nominated_by .wiw-awards-by")).not.toBeEmpty();
    await expectNoA11yViolations(page);
    await assertNoHorizontalScroll(page);
  });
});
