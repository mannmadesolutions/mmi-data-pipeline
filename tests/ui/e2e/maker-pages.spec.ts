/**
 * The Workbench's Maker pages section (Product pages) in a real browser, WebKit first, with the REST routes
 * mocked (maker-pages-mock.ts); the workspace's fresh build.
 */
import { expect, test, type Page } from "./fixtures.mjs";
import { MockBackend } from "./mock-backend";
import { openSection } from "./shell";
import { TitleRulesMock } from "./title-rules-mock";

async function open(page: Page, key = "pages") {
  const errors: string[] = [];
  page.on("pageerror", (e) => errors.push(e.message));
  page.on("console", (m) => { if (m.type() === "error" && !/status of 40[034]/.test(m.text())) errors.push(m.text()); });
  await page.route("**/mmi-data-pipeline/build/workbench.js*", (r) => r.fulfill({ path: "build/workbench.js", contentType: "text/javascript" }));
  await new MockBackend().attach(page);
  const api = new TitleRulesMock();
  await api.attach(page);
  await page.goto("/");
  await openSection(page, key);
  const sec = page.locator("#mmi-wb-maker-pages");
  await expect(sec.locator("#mmi-wb-mp-rows tr[data-id]")).toHaveCount(5);
  return { api, errors, sec };
}
const row = (page: Page, id: number) => page.locator(`#mmi-wb-mp-rows tr[data-id="${id}"]`);

test("waiting products with their page now and the page proposed; counts per group", async ({ page }) => {
  const { sec, errors } = await open(page);
  await expect(sec.locator('[data-group="waiting"]')).toContainText("5");
  await expect(sec.locator('[data-group="open"]')).toContainText("2");
  await expect(sec.locator('[data-group="every"]')).toContainText("7");
  await expect(sec.locator('[data-conf="high"]')).toContainText("1");
  const r = row(page, 4001);
  await expect(r.locator(".mmi-wb-mp-proposed")).toContainText("https://maker.example/synth-1");
  await expect(r.locator(".mmi-wb-mp-proposed")).toContainText("Confidence 92");
  await expect(r.locator(".mmi-wb-mp-proposed")).not.toContainText("Would add");
  await expect(r.locator(".mmi-wb-mp-now")).toContainText("Current");
  await expect(r.locator(".mmi-wb-mp-now")).toContainText("No maker page yet.");
  // Each URL's buttons sit beside it: the current URL's, the proposed URL's, then the product's own.
  await expect(r.locator('[data-action]')).toHaveText(["Set the page", "Use proposed URL", "Reject proposed URL", "Maker doesn't publish it"]);
  await expect(r.locator('.mmi-wb-mp-proposed [data-action]')).toHaveText(["Use proposed URL", "Reject proposed URL"]);
  await expect(row(page, 4005).locator(".mmi-wb-mp-warn")).toHaveText(/home page/);
  await sec.locator('[data-conf="high"]').click();
  await expect(sec.locator("#mmi-wb-mp-rows tr[data-id]")).toHaveCount(1);
  expect(errors).toEqual([]);
});

test("use a proposed page: decided in place, the row leaves the list, counts follow; Why? shows the evidence", async ({ page }) => {
  const { api, sec } = await open(page);
  await row(page, 4002).getByRole("button", { name: "Why?" }).click();
  await expect(row(page, 4002).locator(".mmi-wb-mp-evidence")).toContainText("Its title names it (+25)");
  await expect(row(page, 4002).locator(".mmi-wb-mp-evidence")).toContainText("Confidence 60");
  const lists = api.callsTo("page-list").length;
  await row(page, 4001).getByRole("button", { name: "Use proposed URL" }).click();
  await expect(row(page, 4001)).toHaveClass(/mmi-wb-mp-gone/);
  await expect(row(page, 4001).locator(".notice")).toHaveText("Approved: now its maker page; reading it. It leaves this list.");
  await expect(row(page, 4001).locator("[data-action]")).toHaveCount(0);
  expect(api.callsTo("urls/decide")[0]!.body).toEqual({ action: "approve", ids: [4001] });
  await expect(sec.locator('[data-group="open"]')).toContainText("1");
  await expect(sec.locator('[data-group="approved"]')).toContainText("2");
  // The row is read again once (that reply carries the counts too), then fades and leaves; its outcome stays in the notice.
  await expect(row(page, 4001)).toHaveCount(0, { timeout: 3_000 });
  await expect(sec.locator("#mmi-wb-mp-rows tr[data-id]")).toHaveCount(4);
  await expect(page.locator("#mmi-wb-mp-notice")).toHaveText("Acme Synth 1 (Download): Approved: now its maker page; reading it.");
  expect(api.callsTo("page-list").length - lists).toBe(1);
});

test("a row's action waits only in that row: the next row can be decided meanwhile", async ({ page }) => {
  const { api } = await open(page);
  api.makerPages.slowDecide = true;
  await row(page, 4001).getByRole("button", { name: "Reject proposed URL" }).click();
  await expect(row(page, 4001).getByRole("button", { name: "Use proposed URL" })).toBeDisabled();
  await expect(row(page, 4002).getByRole("button", { name: "Use proposed URL" })).toBeEnabled();
  await expect(row(page, 4005).getByRole("button", { name: "Keep this page" })).toBeEnabled();
  await row(page, 4005).getByRole("button", { name: "Keep this page" }).click();
  await expect(row(page, 4005).locator(".notice")).toHaveText("Kept: this is its page. It leaves this list.");
  await expect(row(page, 4001).locator(".notice")).toContainText("Rejected");
});

test("bulk: when every ticked proposal has a verified page, Use proposed URL is off and says why", async ({ page }) => {
  await open(page);
  await page.locator("#mmi-wb-mp-table thead input[type=checkbox]").check();
  await expect(page.locator("#mmi-wb-mp-use-ticked")).toHaveText("Use proposed URL (1)");
  await row(page, 4001).getByRole("checkbox").uncheck();
  await expect(page.locator("#mmi-wb-mp-use-ticked")).toHaveText("Use proposed URL (0)");
  await expect(page.locator("#mmi-wb-mp-use-ticked")).toBeDisabled();
  await expect(page.locator("#mmi-wb-mp-held")).toContainText("1 ticked has a different verified page");
});

test("Keep current URL turns the proposal down and offers the same for the brand's products alike", async ({ page }) => {
  const { api } = await open(page);
  // #4001 gets a verified page too, so it is in the same state as #4002.
  Object.assign(api.makerPages.pages.find((p) => p.id === 4001)!, { current: "https://maker.example/synth-one", verified: true });
  const r = row(page, 4002);
  await expect(r.locator(".mmi-wb-mp-now [data-action]")).toHaveText(["Keep current URL", "Change current URL"]);
  await expect(r.locator(".mmi-wb-mp-actions [data-action]")).toHaveText(["Maker doesn't publish it"]);
  await r.getByRole("button", { name: "Keep current URL" }).click();
  await expect(r.locator(".notice-success")).toHaveText("Kept: the current URL is its page, and the proposed URL is turned down. It leaves this list.");
  expect(api.callsTo("urls/keep-current")[0]!.body).toEqual({ ids: [4002], alike: true });
  const offer = r.locator(".mmi-wb-mp-offer");
  await expect(offer).toContainText("1 other Acme Audio product has a proposed URL waiting over a verified current URL on maker.example.");
  await offer.getByText("See it").click();
  await expect(offer.locator("li")).toHaveText(["#4001 Acme Synth 1 (Download) (proposed: https://maker.example/synth-1)"]);
  await offer.getByRole("button", { name: "Keep current URL for it" }).click();
  expect(api.callsTo("urls/keep-current")[1]!.body).toEqual({ ids: [4001] });
  await expect(offer).toHaveCount(0);
  await expect(r.locator(".notice-success")).toContainText("1 more Acme Audio product kept its current URL.");
  await expect(row(page, 4001)).toHaveClass(/mmi-wb-mp-gone/);
});

test("a moved page, a home page, a product with none: new address, keep, set with checks", async ({ page }) => {
  const { api } = await open(page);
  await expect(row(page, 4003).locator("[data-action]").first()).toHaveText("Use its new address");
  await row(page, 4003).getByRole("button", { name: "Use its new address" }).click();
  await expect(row(page, 4003).locator(".notice")).toContainText("Saved its new address");
  expect(api.callsTo("urls/4003/set")[0]!.body).toEqual({ url: "https://www.maker.example/drum-1" });

  await row(page, 4005).getByRole("button", { name: "Keep this page" }).click();
  await expect(row(page, 4005).locator(".notice")).toHaveText("Kept: this is its page. It leaves this list.");
  expect(api.callsTo("page-list/4005/keep")).toHaveLength(1);
  // #4003 (just above #4004) and #4005 fade and leave: wait for the list to settle, or #4004 moves mid-click.
  await expect(row(page, 4003)).toHaveCount(0);
  await expect(row(page, 4005)).toHaveCount(0);

  await row(page, 4004).getByRole("button", { name: "Set the page" }).click();
  const input = row(page, 4004).getByRole("combobox");
  await input.fill("maker.example/cable");
  await row(page, 4004).getByRole("button", { name: "Save" }).click();
  await expect(row(page, 4004).getByRole("alert")).toHaveText("That isn't a web address.");
  expect(api.callsTo("urls/4004/set")).toHaveLength(0);
  await input.fill("https://maker.example/cable-10");
  await input.press("Enter");
  await expect(row(page, 4004).locator(".notice")).toContainText("Saved: now its maker page");
  expect(api.callsTo("urls/4004/set")[0]!.body).toEqual({ url: "https://maker.example/cable-10" });
});

test("Maker doesn't publish it asks for a second click, and Look again undoes it", async ({ page }) => {
  const { api, sec } = await open(page);
  const btn = row(page, 4004).getByRole("button", { name: "Maker doesn't publish it" });
  await btn.click();
  expect(api.callsTo("urls/4004/none")).toHaveLength(0);
  await row(page, 4004).getByRole("button", { name: "Click again: the maker doesn't publish it" }).click();
  await expect(row(page, 4004).locator(".notice")).toContainText("Marked: the maker doesn't publish a page for it.");
  expect(api.callsTo("urls/4004/none")).toHaveLength(1);
  await sec.locator('[data-group="every"]').click();
  await expect(row(page, 4004).locator(".mmi-wb-mp-now")).toContainText("The maker doesn't publish a page for it.");
  await row(page, 4004).getByRole("button", { name: "Look for its page again" }).click();
  await expect(row(page, 4004).locator(".notice")).toContainText("The finder will look for its page again.");
  expect(api.callsTo("urls/4004/look")).toHaveLength(1);
});

test("bulk: Use proposed URL counts and sends only what it approves, never a verified page; Read again queues the ticked", async ({ page }) => {
  const { api } = await open(page);
  await row(page, 4001).getByRole("checkbox").check();
  await row(page, 4002).getByRole("checkbox").check();
  await row(page, 4003).getByRole("checkbox").check();
  // #4002's proposal would replace its verified page: not counted, said why, left for its own row.
  await expect(page.locator("#mmi-wb-mp-use-ticked")).toHaveText("Use proposed URL (1)");
  await expect(page.locator("#mmi-wb-mp-reject-ticked")).toHaveText("Not this page (2)");
  await expect(page.locator("#mmi-wb-mp-held")).toHaveText("1 ticked has a different verified page: use its proposed URL in its row.");
  await page.locator("#mmi-wb-mp-use-ticked").click();
  await expect(page.locator("#mmi-wb-mp-notice")).toHaveText("1 page approved and being read. 1 left as it is: it has a different verified page, so use its proposed URL in its row.");
  expect(api.callsTo("urls/decide")[0]!.body).toEqual({ action: "approve", ids: [4001] });
  await expect(page.locator("#mmi-wb-mp-rows tr[data-id]")).toHaveCount(4);
  await row(page, 4003).getByRole("checkbox").check();
  await page.locator("#mmi-wb-mp-read-ticked").click();
  await expect(page.locator("#mmi-wb-mp-notice")).toHaveText("1 product queued to read again.");
  expect(api.callsTo("pages/queue")[0]!.body).toEqual({ ids: [4003], mode: "read" });
});

test("Stored copy opens the page's stored copy with the REST nonce", async ({ page, context }) => {
  await context.route("**/wp-admin/admin-ajax.php?action=mmpt_url_page*", (r) => r.fulfill({ body: "<html><body>stored copy</body></html>", contentType: "text/html" }));
  await open(page);
  const [popup] = await Promise.all([page.waitForEvent("popup"), row(page, 4001).locator(".mmi-wb-mp-proposed").getByRole("button", { name: "Stored copy" }).click()]);
  await expect.poll(() => popup.url()).toContain("action=mmpt_url_page");
  const u = new URL(popup.url());
  expect([u.searchParams.get("id"), u.searchParams.get("which"), u.searchParams.get("_wpnonce")]).toEqual(["4001", "proposed", "rn-1"]);
});

test("evidence refused while the server is busy says so and asks again", async ({ page }) => {
  const { api } = await open(page);
  api.makerPages.busyOnce = true;
  await row(page, 4001).getByRole("button", { name: "Why?" }).click();
  await expect(row(page, 4001).locator(".mmi-wb-mp-evidence")).toContainText("The server is busy right now.");
  await row(page, 4001).getByRole("button", { name: "Try again" }).click();
  await expect(row(page, 4001).locator(".mmi-wb-mp-notes li").first()).toHaveText(/Its title names it/);
  expect(api.callsTo("urls/evidence")).toHaveLength(2);
});

test("the address editor offers the maker site's pages and the one that names the product best", async ({ page }) => {
  const { api } = await open(page);
  await row(page, 4004).getByRole("button", { name: "Set the page" }).click();
  await expect(row(page, 4004).locator(".mmi-wb-mp-pick")).toContainText("Reading acme.example's product list (page 2)");
  await expect(row(page, 4004).locator(".mmi-wb-mp-best")).toContainText("Names it best: Cable 10 ft (88%)", { timeout: 10_000 });
  await expect(row(page, 4004).locator(".mmi-wb-mp-pick")).toContainText("Type to pick from the 3 pages on acme.example");
  await expect(row(page, 4004).locator("datalist option")).toHaveCount(3);
  await row(page, 4004).getByRole("button", { name: "Use this page" }).click();
  await expect(row(page, 4004).getByRole("combobox")).toHaveValue("https://acme.example/cable-10");
  await row(page, 4004).getByRole("button", { name: "Save" }).click();
  await expect(row(page, 4004).locator(".notice")).toContainText("Saved: now its maker page");
  expect(api.callsTo("urls/4004/set")[0]!.body).toEqual({ url: "https://acme.example/cable-10" });
});
