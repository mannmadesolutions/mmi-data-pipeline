/**
 * Duplicates (Duplicates.tsx), a pill of Needs a decision, redesigned 2026-11-30: To decide (groups in lanes by what a
 * customer can buy now), Settled (rulings, with who and when), Shared keys. The scans run when the pill opens,
 * overlapping groups fold into one row, the open group shows its listings side by side and ends in one ruling, and
 * rulings that change stock wait for a second click. The scans and rulings are admin-ajax actions answered here.
 */
import { expect, test, type Page, type Route } from "@playwright/test";
import { MockBackend } from "./mock-backend";
import { openSection } from "./shell";
import { TitleRulesMock } from "./title-rules-mock";

const member = (id: number, o: Record<string, unknown> = {}) => ({
  supplier: "xchange", sku: `S-${id}`, vendor: "Moog Music", dealer_price: 0, wc_product_id: id, is_canonical: false, is_recommended: false,
  product_name: `Listing ${id}`, stock_status: "instock", visibility: "visible", in_feed: true, held_by: "", list_price: 499, list_price_source: "map", store_price: 499, price_stale: false,
  assets: { title: `Listing ${id}`, has_image: false, gallery_count: 0, has_content: true, content_preview: `Text of ${id}`, content_words: 40, content_hash: id === 102 ? "b" : "a", has_excerpt: false },
  ...o,
});
const group = (key: string, source: string, members: unknown[], o: Record<string, unknown> = {}) => ({
  group_key: key, source, brand: "Moog", name: `Mother-32 (${key})`, members, price_min: 499, price_max: 499, price_spread: 0, price_count: members.length, price_stale: 0,
  price_match: true, already_linked: false, brand_thumbnail_url: "", image_url: "", ...o,
});

// DFAM: on sale twice at two prices. #104 costs least and customers pay least; #103 earns more per sale ($399 to $219).
const DFAM = group("moog-dfam", "candidate", [member(103, { list_price: 799, dealer_price: 400, supplier: "plugivery" }), member(104, { list_price: 599, dealer_price: 380, is_recommended: true })],
  { name: "DFAM", price_min: 599, price_max: 799, price_spread: 200, price_match: false });
const CANDIDATES = [
  group("moog-mother-32", "candidate", [member(101, { dealer_price: 300, is_recommended: true }), member(102, { dealer_price: 320 })]),
  DFAM,
];
const EXISTING = [
  // The same two listings by part number: the feed match folds into this row (same size, stronger evidence).
  group("mpn-moog-1", "mpn", [member(101, { dealer_price: 300, is_recommended: true }), member(102, { dealer_price: 320 })], { match: "MOOG-32" }),
  group("legacy-201", "legacy", [member(201, { is_canonical: true, stock_status: "outofstock" }), member(202, { stock_status: "outofstock" })],
    { brand: "Acme", name: "Pro Tools Studio", already_linked: true, canonical_product_id: 201, nothing_on_sale: true, sale_candidate_id: 202, ruling: null }),
];

async function open(page: Page, query = "", drawer: TitleRulesMock["duplicatesOf"] = {}) {
  const errors: string[] = [];
  page.on("pageerror", (e) => errors.push(e.message));
  page.on("console", (m) => { if (m.type() === "error" && !/status of 40[0349]/.test(m.text())) errors.push(m.text()); });
  await page.route("**/mmi-data-pipeline/build/workbench.js*", (r) => r.fulfill({ path: "build/workbench.js", contentType: "text/javascript" }));
  const backend = new MockBackend();
  await backend.attach(page);
  const api = new TitleRulesMock();
  api.waitingOn = true;
  api.duplicatesOf = drawer;
  await api.attach(page);
  const calls: { action: string; body: URLSearchParams }[] = [];
  let existing = structuredClone(EXISTING);
  await page.route("**/wp-admin/admin-ajax.php", (route: Route) => {
    const body = new URLSearchParams(route.request().postData() ?? "");
    const action = body.get("action") ?? "";
    const reply = (data: unknown) => route.fulfill({ contentType: "application/json", body: JSON.stringify({ success: true, data }) });
    if (!action.startsWith("mmi_scan_") && !action.startsWith("mmi_canonical_") && !action.startsWith("mmi_dupes_")) return route.fallback();
    calls.push({ action, body });
    switch (action) {
      case "mmi_scan_duplicate_candidates": return reply({ groups: CANDIDATES, total: CANDIDATES.length });
      case "mmi_scan_existing_canonical_groups": return reply({ groups: existing, total: existing.length });
      case "mmi_scan_pk_collisions": return reply({ groups: [{ supplier: "xchange", value: "123-45", canonical_id: 0, resolved: false, recommended_id: 301,
        members: [301, 302].map((id) => ({ product_id: id, product_name: `Collider ${id}`, product_url: "#", sku: `C${id}`, regular_price: "10", stock_status: "instock", post_status: "publish", is_recommended: id === 301, reverb_listing_id: "", reverb_sync: id === 302 })) }] });
      case "mmi_dupes_settle": {
        const items = JSON.parse(body.get("items") ?? "[]") as { verdict: string; ids: number[]; kept?: number; hidden?: number[]; keys: string[] }[];
        return reply({ skipped: [], settled: items.map((it) => ({ key: it.keys[0] ?? "", verdict: it.verdict, ids: it.ids, kept: it.kept ?? 0, message: it.verdict === "one" ? `Settled: customers see #${it.kept}.` : "",
          ruling: { id: [...it.ids].sort((a, b) => a - b).join(","), verdict: it.verdict, ids: it.ids, kept: it.kept ?? 0, hidden: it.hidden ?? [], apart: it.verdict === "one" ? [] : it.ids, at: 1795994000, by: "Michael Mann", history: [] } })) });
      }
      case "mmi_dupes_keep_rule": return reply({ rule: body.get("rule") });
      case "mmi_dupes_brand_pick": return reply({ brands: body.get("pick") ? { [(body.get("brand") ?? "").toLowerCase()]: body.get("pick") } : {} });
      case "mmi_canonical_reassign_canonical": {
        const g = structuredClone(existing[1]!) as Record<string, unknown> & { members: Record<string, unknown>[] };
        g.group_key = "legacy-202"; g.canonical_product_id = 202; g.nothing_on_sale = false;
        g.ruling = { id: "201,202", verdict: "one", ids: [201, 202], kept: 202, hidden: [201], apart: [], at: 1795994000, by: "Michael Mann", history: [{ at: 1795994000, by: "Michael Mann", what: "Customers now see #202 instead of #201" }] };
        g.members = g.members.map((m) => ({ ...m, is_canonical: m.wc_product_id === 202, stock_status: m.wc_product_id === 202 ? "instock" : "outofstock" }));
        existing = [existing[0]!, g as never];
        return reply({ message: "#202 is now the canonical listing.", group: g, old_group_key: "legacy-201" });
      }
      default: return route.fallback();
    }
  });
  await page.goto(`/${query}`);
  return { calls, errors };
}

const rows = (page: Page) => page.locator("#mmi-wb-du-table tr[data-key]");
const tab = (page: Page, t: string) => page.locator(`#mmi-wb-du-tab-${t}`);
const work = (page: Page) => page.locator("#mmi-wb-du-work");
const settleItems = (calls: { action: string; body: URLSearchParams }[]) =>
  calls.filter((c) => c.action === "mmi_dupes_settle").map((c) => JSON.parse(c.body.get("items") ?? "[]") as Record<string, unknown>[]);

test("opens on the pill: both scans at once, lanes by what customers can buy, the open group side by side", async ({ page }) => {
  const { calls, errors } = await open(page);
  expect(calls.filter((c) => c.action.startsWith("mmi_scan_"))).toHaveLength(0); // nothing scans until the pill opens
  await openSection(page, "duplicates");
  expect(calls.filter((c) => c.action.startsWith("mmi_scan_")).map((c) => c.action).sort()).toEqual(["mmi_scan_duplicate_candidates", "mmi_scan_existing_canonical_groups"]);
  expect(calls[0]!.body.get("nonce")).toBeTruthy(); // Duplicates' own nonce, not the Workbench's
  await expect(tab(page, "decide").locator(".mmi-pill-count")).toHaveText("2");
  await expect(tab(page, "settled").locator(".mmi-pill-count")).toHaveText("1");
  // One lane, On sale twice; the two-price pair first, then the MPN row holding the feed match's listings.
  await expect(page.locator("#mmi-wb-du-table tbody[data-lane]")).toHaveCount(1);
  await expect(page.locator('#mmi-wb-du-table tbody[data-lane="twice"] .mmi-wb-du-lane-desc')).toContainText("1 is at two different prices");
  await expect(rows(page)).toHaveCount(2);
  await expect(rows(page).first()).toHaveAttribute("data-key", "moog-dfam");
  await expect(rows(page).first().locator(".mmi-wb-du-gap")).toHaveText("$200.00 apart");
  await expect(rows(page).nth(1)).toHaveAttribute("data-key", "mpn-moog-1");
  await rows(page).nth(1).click();
  await expect(work(page).locator(".mmi-wb-du-alert")).toContainText("On sale twice, at the same price");
  await expect(work(page).locator(".mmi-wb-du-grid-row.is-head .mmi-wb-du-cell")).toHaveCount(2);
  await expect(work(page).locator('input[data-product="101"]')).toBeChecked(); // lowest cost preselected
  await expect(work(page).locator(".mmi-wb-du-pickmark")).toHaveText("Default pick: lowest cost");
  await expect(work(page).locator('[data-row="cost"]')).toHaveClass(/is-differs/);
  await expect(work(page).locator('[data-row="price"]')).not.toHaveClass(/is-differs/);
  expect(new URL(page.url()).searchParams.get("wb_dupes_group")).toBe("mpn-moog-1");
  expect(errors).toEqual([]);
});

test("Settle: one product asks for a second click, then records the ruling and moves the group to Settled", async ({ page }) => {
  const { calls } = await open(page, "?wb_sec=duplicates&wb_dupes_group=mpn-moog-1");
  const settle = page.locator("#mmi-wb-du-settle");
  await expect(settle).toHaveText(/Settle: one product, keep #101/);
  await expect(work(page).locator(".mmi-wb-du-ruling")).toContainText("Customers see #101 at $499.00. #102 goes out of stock");
  await settle.click();
  await expect(settle).toHaveText(/Click again: hide 1 listing behind #101/);
  expect(settleItems(calls)).toHaveLength(0);
  await settle.click();
  await expect(page.locator("#mmi-wb-du-notice")).toContainText("Settled: customers see #101.");
  const [item] = settleItems(calls)[0]!;
  expect(item).toMatchObject({ verdict: "one", ids: [101, 102], kept: 101, hidden: [102], merge: true, winners: { content: 101, title: 101 } });
  expect((item!.keys as string[]).sort()).toEqual(["moog-mother-32", "mpn-moog-1"]);
  // Settled: the next group opens, and the row moved tabs.
  await expect(rows(page)).toHaveCount(1);
  await expect(work(page).locator("h4")).toHaveText("DFAM");
  await expect(tab(page, "settled").locator(".mmi-pill-count")).toHaveText("2");
  await tab(page, "settled").click();
  await page.locator('#mmi-wb-du-table tr[data-key="legacy-101"]').click();
  await expect(page.locator("#mmi-wb-du-seal")).toContainText("Ruled by Michael Mann on");
});

test("the D key settles different products, every source's group the row holds", async ({ page }) => {
  const { calls } = await open(page, "?wb_sec=duplicates&wb_dupes_group=mpn-moog-1");
  const panel = work(page).locator(".mmi-wb-du-review");
  await panel.locator('input[data-product="102"]').focus();
  await page.keyboard.press("d");
  await expect(page.locator("#mmi-wb-du-apart")).toHaveText(/Click again: never group these again/);
  await page.keyboard.press("d");
  await expect(rows(page)).toHaveCount(1);
  const [item] = settleItems(calls)[0]!;
  expect(item).toMatchObject({ verdict: "different", ids: [101, 102] });
  expect((item!.keys as string[]).sort()).toEqual(["moog-mother-32", "mpn-moog-1"]);
});

test("the keep rule is the owner's call: switching it changes which listing an open group preselects", async ({ page }) => {
  const { calls } = await open(page, "?wb_sec=duplicates&wb_dupes_group=moog-dfam");
  await expect(work(page).locator(".mmi-wb-du-alert")).toContainText("On sale twice, at two prices");
  await expect(work(page).locator('input[data-product="104"]')).toBeChecked(); // costs least
  await expect(work(page).locator('[data-row="earnings"] .mmi-wb-du-mark')).toHaveText("most");
  await page.locator("#mmi-wb-du-keep-rule").selectOption("earnings");
  await expect(page.locator("#mmi-wb-du-notice")).toContainText("earns the most gross profit preselected");
  expect(calls.find((c) => c.action === "mmi_dupes_keep_rule")!.body.get("rule")).toBe("earnings");
  await expect(work(page).locator('input[data-product="103"]')).toBeChecked();
  await expect(work(page).locator(".mmi-wb-du-pickmark")).toHaveText("Default pick: most gross profit per sale");
});

test("a brand can name its own supplier: its groups open with that supplier's listing, whatever the default", async ({ page }) => {
  const { calls } = await open(page, "?wb_sec=duplicates&wb_dupes_group=moog-dfam");
  await expect(work(page).locator('input[data-product="104"]')).toBeChecked(); // the default: costs least
  await expect(page.locator("#mmi-wb-du-brandpick")).toHaveCount(0);
  await page.locator("#mmi-wb-du-brand").selectOption("moog");
  await page.locator("#mmi-wb-du-brand-pick").selectOption("plugivery");
  await expect(page.locator("#mmi-wb-du-notice")).toContainText("Moog groups now open with the Plugivery listing when it's on sale");
  const call = calls.find((c) => c.action === "mmi_dupes_brand_pick")!;
  expect([call.body.get("brand"), call.body.get("pick")]).toEqual(["Moog", "plugivery"]);
  await expect(work(page).locator('input[data-product="103"]')).toBeChecked();
  await expect(work(page).locator(".mmi-wb-du-pickmark")).toHaveText("Default pick: the Plugivery listing, your choice for this brand");
  // Or a rule of its own: customers pay least.
  await page.locator("#mmi-wb-du-brand-pick").selectOption("price");
  await expect(page.locator("#mmi-wb-du-notice")).toContainText("Moog groups now open with the listing that customers pay least.");
  await expect(work(page).locator('input[data-product="104"]')).toBeChecked();
  await expect(work(page).locator(".mmi-wb-du-pickmark")).toHaveText("Default pick: lowest price, your choice for this brand");
});

test("On sale twice opens as a table: each default's totals, then ticked pairs settle together", async ({ page }) => {
  const { calls } = await open(page, "?wb_sec=duplicates");
  await openSection(page, "duplicates");
  await page.locator("#mmi-wb-du-review-open").click();
  const review = page.locator("#mmi-wb-du-review");
  await expect(review.locator('[data-which="two"] .mmi-pill-count')).toHaveText("1");
  await expect(review.locator('[data-rule="cost"]')).toContainText("Customers pay $599.00");
  await expect(review.locator('[data-rule="cost"]')).toContainText("Gross profit $219.00");
  await expect(review.locator('[data-rule="earnings"]')).toContainText("Gross profit $399.00");
  await expect(review.locator('[data-rule="cost"] .mmi-badge')).toHaveText("Your default");
  await review.locator('tr[data-key="moog-dfam"] [data-pick="103"]').click();
  await review.locator('tr[data-key="moog-dfam"] input[type="checkbox"]').check();
  const go = page.locator("#mmi-wb-du-settle-ticked");
  await go.click();
  await expect(go).toHaveText(/Click again: settle 1 pair as one product/);
  await go.click();
  await expect(page.locator("#mmi-wb-du-notice")).toContainText("Settled: customers see #103.");
  expect(settleItems(calls)[0]).toEqual([expect.objectContaining({ verdict: "one", ids: [103, 104], kept: 103, hidden: [104], bulk: true })]);
});

test("the review table picks for a whole brand at once, by gross profit or distributor, and can make that the brand's default", async ({ page }) => {
  const { calls } = await open(page, "?wb_sec=duplicates");
  await openSection(page, "duplicates");
  await page.locator("#mmi-wb-du-review-open").click();
  const review = page.locator("#mmi-wb-du-review");
  await page.locator("#mmi-wb-du-review-brand").selectOption("moog");
  await expect(review.locator("h4")).toHaveText("On sale twice: review and settle, Moog");
  await expect(review.locator('[data-pick="104"]')).toHaveAttribute("aria-checked", "true"); // the default: costs least
  // A distributor card for each supplier in the pairs shown.
  await expect(review.locator('[data-rule="plugivery"]')).toContainText("Customers pay $799.00");
  await expect(review.locator('[data-rule="skuport"]')).toHaveCount(0);
  await review.locator('[data-apply="earnings"]').click();
  await expect(review.locator('[data-apply="earnings"]')).toHaveText("Picked in 1 pair");
  await expect(review.locator('[data-pick="103"]')).toHaveAttribute("aria-checked", "true");
  await review.locator('[data-apply="xchange"]').click();
  await expect(review.locator('[data-pick="104"]')).toHaveAttribute("aria-checked", "true");
  await page.locator("#mmi-wb-du-brand-default").click();
  const call = calls.find((c) => c.action === "mmi_dupes_brand_pick")!;
  expect([call.body.get("brand"), call.body.get("pick")]).toEqual(["Moog", "xchange"]);
  await expect(review.locator('[data-rule="xchange"] .mmi-badge')).toHaveText("Moog's default");
  await expect(page.locator("#mmi-wb-du-brand-default")).toHaveCount(0);
  // Nothing settles until pairs are ticked and the button is clicked twice.
  expect(settleItems(calls)).toHaveLength(0);
  await review.locator('input[aria-label="Tick every pair shown"]').check();
  await page.locator("#mmi-wb-du-settle-ticked").click();
  await page.locator("#mmi-wb-du-settle-ticked").click();
  expect(settleItems(calls)[0]).toEqual([expect.objectContaining({ verdict: "one", ids: [103, 104], kept: 104, hidden: [103], bulk: true })]);
});

test("a settled link with nothing on sale: its seal says it predates rulings, and the suggested listing replaces it in place", async ({ page }) => {
  const { calls } = await open(page, "?wb_sec=duplicates&wb_dupes=no_sale");
  await expect(tab(page, "settled")).toHaveAttribute("aria-selected", "true");
  await expect(page.locator('[data-settled="no_sale"]')).toHaveAttribute("aria-pressed", "true");
  await expect(rows(page)).toHaveCount(1);
  await rows(page).first().click();
  await expect(page.locator("#mmi-wb-du-seal")).toContainText("Linked before rulings were recorded");
  await expect(work(page).locator(".mmi-wb-du-alert")).toContainText("Nothing in this group is on sale");
  const make = work(page).locator('[data-make-canonical="202"]');
  await expect(make).toHaveClass(/button-primary/); // the duplicate still in a feed
  await make.click();
  await make.click();
  await expect(page.locator("#mmi-wb-du-notice")).toContainText("#202 is now the canonical listing");
  expect(calls.find((c) => c.action === "mmi_canonical_reassign_canonical")!.body.get("new_canonical_id")).toBe("202");
  await page.locator('[data-settled="all"]').click();
  await page.locator('#mmi-wb-du-table tr[data-key="legacy-202"]').click();
  await expect(page.locator("#mmi-wb-du-seal")).toContainText("Ruled by Michael Mann");
  await expect(work(page).locator(".mmi-wb-du-history")).toContainText("Customers now see #202 instead of #201");
});

test("an old Import tab link's collision lands on Shared keys with the key open", async ({ page }) => {
  const { calls } = await open(page, "?wb_dupes=collisions&wb_dupes_group=xchange%3A123-45");
  await expect(page.locator('#mmi-wb-decide [data-kind="duplicates"]')).toHaveAttribute("aria-pressed", "true");
  await expect(tab(page, "keys")).toHaveAttribute("aria-selected", "true");
  await expect(page.locator('#mmi-wb-du-collisions tr[data-key="xchange:123-45"]')).toHaveClass(/is-open/);
  expect(calls.map((c) => c.action)).toEqual(["mmi_scan_pk_collisions"]); // the groups' scans wait for their tabs
  const keep = page.locator('#mmi-wb-du-work [data-keep="301"]');
  await keep.click();
  await expect(keep).toContainText("1 Reverb listing unpublished");
});

test("the product drawer names a product's group and opens it in Duplicates, folded into the row holding it", async ({ page }) => {
  const { errors } = await open(page, "?wb_product=2012", { 2012: { groups: [{ key: "moog-mother-32", source: "candidate", others: [102] }], linked: [] } });
  const part = page.locator('#mmi-wb-drawer [data-part="duplicates"]');
  await expect(part).toContainText("Listed with #102, waiting for a decision");
  await part.locator('[data-dupes-group="moog-mother-32"]').click();
  await expect(page.locator('#mmi-wb-decide [data-kind="duplicates"]')).toHaveAttribute("aria-pressed", "true");
  await expect(tab(page, "decide")).toHaveAttribute("aria-selected", "true");
  // The feed match folded into the same-MPN row: that row opens.
  await expect(page.locator('#mmi-wb-du-table tr[data-key="mpn-moog-1"]')).toHaveClass(/is-open/);
  await expect(work(page).locator(".mmi-wb-du-grid-row.is-head .mmi-wb-du-cell")).toHaveCount(2);
  expect(errors).toEqual([]);
});
