import { describe, expect, it } from "vitest";
import {
  brandKey, earnings, fieldOptions, fold, groupAvailability, isSettled, keepRuleOf, laneOf, memberAvailability, nextSort, olderLinkCount, defaultPick, pickReason, preselectCanonical, priceCell,
  reviewable, settledMatches, twoPrices, viewOf, viewParam, visibleRows, winnerDefaults, type Group, type Member, type Ruling,
} from "../../src/workbench/dupesLogic";

const any = () => true;
const none = { brand: "", reason: "" as const, q: "" };

const member = (id: number, o: Partial<Member> = {}): Member => ({ supplier: "xchange", sku: `S${id}`, dealer_price: 0, wc_product_id: id, stock_status: "instock", in_feed: true, ...o });

const group = (key: string, source: Group["source"], members: Member[], o: Partial<Group> = {}): Group => ({
  group_key: key, source, brand: "Moog", name: `Group ${key}`, members, price_min: 0, price_max: 0, price_spread: 0, price_count: 0, price_stale: 0,
  price_match: false, already_linked: false, ...o,
});

describe("dupesLogic", () => {
  it("says whether a listing can be bought and whether its supplier still sells it", () => {
    expect(memberAvailability(member(1))).toBe("instock");
    expect(memberAvailability(member(1, { stock_status: "onbackorder" }))).toBe("backorder");
    expect(memberAvailability(member(1, { stock_status: "outofstock", in_feed: false }))).toBe("gone");
    expect(memberAvailability(member(1, { stock_status: "outofstock", held_by: "Out of Stock Rule" }))).toBe("ruled");
    expect(memberAvailability(member(1, { stock_status: "outofstock", in_feed: null }))).toBe("out");
    expect(memberAvailability(member(1, { stock_status: "outofstock" }))).toBe("held");
    expect(memberAvailability(member(0))).toBe("unimported");
  });

  it("calls a group not sold only when every listing is gone or held out by a rule", () => {
    const gone = member(1, { stock_status: "outofstock", in_feed: false });
    const ruled = member(2, { stock_status: "outofstock", held_by: "rule" });
    expect(groupAvailability({ members: [gone, ruled] })).toBe("notsold");
    expect(groupAvailability({ members: [gone, member(3, { stock_status: "outofstock" })] })).toBe("sellable");
    expect(groupAvailability({ members: [gone, member(4)] })).toBe("onsale");
    expect(groupAvailability({ members: [gone, member(5, { stock_status: "outofstock", in_feed: null })] })).toBe("out");
  });

  it("folds a row whose listings all sit in a bigger one, keeping what it replaced", () => {
    const rows = fold([
      group("mpn-1", "mpn", [member(7403), member(18553)], { match: "999-1" }),
      group("cand-1", "candidate", [member(7403), member(18553)]),
      group("title-1", "title", [member(7403), member(18553), member(20000)]),
      group("older-1", "older", [member(7403), member(30000)]),
    ]);
    expect(rows.map((r) => r.group_key)).toEqual(["title-1", "older-1"]);
    const holder = rows[0]!;
    expect(holder.alsoSources.sort()).toEqual(["candidate", "mpn"]);
    expect(holder.coveredKeys.sort()).toEqual(["cand-1", "mpn-1"]);
    expect(holder.covers).toContain("the same part number match (999-1)");
  });

  it("prefers the stronger source on a tie, and a linked group holds only linked rows", () => {
    const tie = fold([group("cand-2", "candidate", [member(1), member(2)]), group("mpn-2", "mpn", [member(1), member(2)])]);
    expect(tie.map((r) => r.group_key)).toEqual(["mpn-2"]);
    const toDecide = fold([group("legacy-1", "legacy", [member(1), member(2), member(3)], { already_linked: true }), group("cand-3", "candidate", [member(1), member(2)])]);
    expect(toDecide).toHaveLength(2);
    const linked = fold([group("legacy-1", "legacy", [member(1), member(2), member(3)], { already_linked: true }), group("cand-3", "candidate", [member(1), member(2)], { already_linked: true })]);
    expect(linked.map((r) => r.group_key)).toEqual(["legacy-1"]);
  });

  it("never folds a group with a listing not imported yet", () => {
    const rows = fold([group("cand-4", "candidate", [member(1), member(0)]), group("title-4", "title", [member(1), member(2), member(3)])]);
    expect(rows).toHaveLength(2);
  });

  it("splits To decide from Settled, and filters by brand, match reason and search", () => {
    const ruling: Ruling = { id: "7,8", verdict: "different", ids: [7, 8], kept: 0, hidden: [], apart: [7, 8], at: 1, by: "M", history: [] };
    const rows = fold([
      group("a", "candidate", [member(1), member(2)], { brand: "Moog", name: "Mother-32" }),
      group("b", "legacy", [member(3), member(4)], { brand: "Acme", name: "Pro Tools", already_linked: true, nothing_on_sale: true }),
      group("c", "older", [member(5), member(6, { stock_status: "outofstock", in_feed: false })], { brand: "Acme", name: "Sibelius" }),
      group("ruled-7-8", "ruled", [member(7), member(8)], { brand: "Acme", name: "Two things", ruling }),
    ]);
    expect(rows.filter((r) => !isSettled(r)).map((r) => r.group_key)).toEqual(["a", "c"]);
    expect(rows.filter(isSettled).map((r) => r.group_key)).toEqual(["b", "ruled-7-8"]);
    expect(visibleRows(rows, any, { ...none, brand: "acme" }, null).map((r) => r.group_key)).toEqual(["b", "c", "ruled-7-8"]);
    expect(visibleRows(rows, any, { ...none, q: "s3" }, null).map((r) => r.group_key)).toEqual(["b"]);
    expect(visibleRows(rows, any, { ...none, q: "5" }, null).map((r) => r.group_key)).toEqual(["c"]);
    expect(visibleRows(rows, any, { ...none, reason: "older" }, null).map((r) => r.group_key)).toEqual(["c"]);
    expect(olderLinkCount(rows)).toBe(1);
    // The Settled filters overlap: a link with nothing on sale is also one product, and has no record.
    const b = rows.find((r) => r.group_key === "b")!;
    expect(["one", "no_sale", "unrecorded", "different"].map((f) => settledMatches(b, f as never))).toEqual([true, true, true, false]);
    expect(settledMatches(rows.find((r) => r.source === "ruled")!, "different")).toBe(true);
  });

  it("maps old chip addresses to the tab that now holds their groups", () => {
    expect(viewOf("new")).toEqual({ tab: "decide", settled: "all" });
    expect(viewOf("linked").tab).toBe("settled");
    expect(viewOf("no_sale")).toEqual({ tab: "settled", settled: "no_sale" });
    expect(viewOf("collisions").tab).toBe("keys");
    expect(viewParam(viewOf("no_sale"))).toBe("no_sale");
    expect(viewParam({ tab: "settled", settled: "one" })).toBe("settled");
  });

  it("puts each group to decide in the lane of what a customer can buy now", () => {
    const out = { stock_status: "outofstock" };
    const gone = { stock_status: "outofstock", in_feed: false };
    const [twice, older, oneoff, nosale, dead] = fold([
      group("t", "candidate", [member(1, { list_price: 99 }), member(2, { list_price: 29 })], { price_count: 2, price_spread: 70 }),
      group("o", "older", [member(3), member(4, gone)]),
      group("1", "title", [member(5), member(6, out)]),
      group("n", "title", [member(7, out), member(8, gone)]),
      group("d", "title", [member(9, gone), member(10, gone)]),
    ]);
    expect([twice, older, oneoff, nosale, dead].map((r) => laneOf(r!))).toEqual(["twice", "older", "oneoff", "nosale", "dead"]);
    expect(twoPrices(twice!)).toBe(true);
    expect(reviewable(twice!)).toBe(true);
    expect(reviewable(older!)).toBe(false);
  });

  it("lets an older-listing row hold its same-title twin, never be held", () => {
    const rows = fold([group("older-5", "older", [member(5), member(6)]), group("title-x", "title", [member(5), member(6)])]);
    expect(rows.map((r) => r.group_key)).toEqual(["older-5"]);
    expect(rows[0]!.coveredKeys).toEqual(["title-x"]);
    const bigger = fold([group("older-5", "older", [member(5), member(6)]), group("title-y", "title", [member(5), member(6), member(9)])]);
    expect(bigger).toHaveLength(2);
  });

  it("sorts price by spread with unpriced groups last either way, and headings cycle back to none", () => {
    const rows = fold([
      group("p0", "candidate", [member(1), member(2)], { price_count: 1 }),
      group("p5", "candidate", [member(3), member(4)], { price_count: 2, price_spread: 5 }),
      group("p9", "candidate", [member(5), member(6)], { price_count: 2, price_spread: 9 }),
    ]);
    expect(visibleRows(rows, any, none, { col: "price", desc: true }).map((r) => r.group_key)).toEqual(["p9", "p5", "p0"]);
    expect(visibleRows(rows, any, none, { col: "price", desc: false }).map((r) => r.group_key)).toEqual(["p5", "p9", "p0"]);
    const a = nextSort(null, "price");
    expect(a).toEqual({ col: "price", desc: true });
    const b = nextSort(a, "price");
    expect(b).toEqual({ col: "price", desc: false });
    expect(nextSort(b, "price")).toBeNull();
    expect(nextSort(null, "name")).toEqual({ col: "name", desc: false });
  });

  it("words the list's price cell", () => {
    const g = group("v", "candidate", [member(1, { list_price: 99 }), member(2, { list_price: 120 })], { price_count: 2, price_min: 99, price_max: 120, price_spread: 21 });
    expect(priceCell(g).text).toBe("$99.00 – $120.00");
    expect(priceCell({ ...g, price_spread: 0, price_max: 99, price_match: true })).toMatchObject({ text: "$99.00", same: true });
    expect(priceCell({ ...g, price_count: 0 }).text).toBe("—");
  });

  it("preselects by the keep rule: lowest cost, most earned per sale, or lowest price to customers", () => {
    // AIR Delay Pro, 2026-11-29: XChange $99 at cost $69.30, Plugivery $29 at cost $21.75.
    const air = group("air", "candidate", [member(214244, { list_price: 99, dealer_price: 69.3 }), member(19533, { list_price: 29, dealer_price: 21.75, is_recommended: true })]);
    expect(preselectCanonical(air, "cost")).toBe(19533);
    expect(preselectCanonical(air, "earnings")).toBe(214244);
    expect(preselectCanonical(air, "price")).toBe(19533);
    expect(earnings(air.members[0]!)).toBeCloseTo(29.7);
    expect(earnings(member(1, { list_price: 55, dealer_price: 10, price_stale: true }))).toBeNull();
    // A listing on sale wins over a cheaper one that isn't; an old listing's group keeps the one on sale.
    const off = group("off", "title", [member(1, { dealer_price: 10, stock_status: "outofstock", in_feed: false }), member(2, { dealer_price: 50 })]);
    expect(preselectCanonical(off, "cost")).toBe(2);
    expect(preselectCanonical(group("older-3", "older", [member(3), member(4, { dealer_price: 1 })], { recommended_product_id: 3 }), "cost")).toBe(3);
    // No cost anywhere: the server's pick, then an existing canonical.
    expect(preselectCanonical(group("x", "candidate", [member(1, { is_canonical: true }), member(2, { is_recommended: true })]))).toBe(2);
    expect(preselectCanonical(group("x", "candidate", [member(1, { is_canonical: true }), member(2)]))).toBe(1);
    expect(keepRuleOf("earnings")).toBe("earnings");
    expect(keepRuleOf("nope")).toBe("cost");
  });

  it("opens a brand's groups with its own supplier's listing while that one is on sale", () => {
    const prefs = { "air music tech": "plugivery", "a&b": "skuport" };
    const air = group("air", "candidate", [
      member(214273, { supplier: "xchange", dealer_price: 139.3, list_price: 199 }),
      member(19604, { supplier: "plugivery", dealer_price: 149.25, list_price: 199 }),
    ], { brand: "AIR Music Tech" });
    // Plugivery's regular cost is higher, so the rule alone picks XChange; the brand's choice wins under every rule.
    expect(preselectCanonical(air, "cost")).toBe(214273);
    expect(defaultPick(air, "cost", prefs)).toEqual({ id: 19604, reason: "the Plugivery listing, your choice for this brand" });
    for (const rule of ["cost", "earnings", "price"] as const) expect(preselectCanonical(air, rule, "plugivery")).toBe(19604);
    expect(pickReason(air, 19604, "cost", "plugivery")).toBe("the Plugivery listing, your choice for this brand");
    expect(pickReason(air, 214273, "cost", "plugivery")).toBe("lowest cost");
    // Out of stock: the rule decides among the listings on sale.
    const gone = { ...air, members: [air.members[0]!, { ...air.members[1]!, stock_status: "outofstock" }] };
    expect(preselectCanonical(gone, "cost", "plugivery")).toBe(214273);
    // Brand names stored with an escaped ampersand still find their choice.
    const ab = group("ab", "candidate", [member(1, { supplier: "xchange", dealer_price: 5 }), member(2, { supplier: "skuport", dealer_price: 9 })], { brand: "A&amp;B " });
    expect(defaultPick(ab, "cost", prefs).id).toBe(2);
    expect(brandKey("A&#038;B")).toBe("a&b");
    expect(defaultPick({ ...air, brand: "Moog" }, "cost", prefs)).toEqual({ id: 214273, reason: "lowest cost" });
  });

  it("opens a brand's groups by its own rule (price, cost or gross profit), whatever the default", () => {
    const prefs = { moog: "earnings" };
    const dfam = group("dfam", "candidate", [
      member(103, { supplier: "plugivery", dealer_price: 400, list_price: 799 }),
      member(104, { supplier: "xchange", dealer_price: 380, list_price: 599, is_recommended: true }),
    ], { brand: "Moog" });
    expect(defaultPick(dfam, "cost", {})).toEqual({ id: 104, reason: "lowest cost" });
    expect(defaultPick(dfam, "cost", prefs)).toEqual({ id: 103, reason: "most gross profit per sale, your choice for this brand" });
    expect(defaultPick(dfam, "earnings", { moog: "price" }).id).toBe(104);
  });

  it("offers each field's cards, marks repeats, and defaults to the canonical's value", () => {
    const ms = [
      member(1, { assets: { title: "Same", has_image: true, image_id: 7 } }),
      member(2, { assets: { title: "Same", has_image: true, image_id: 8 }, is_recommended: true }),
      member(3, { assets: { title: "Other", has_image: true, image_id: 7 } }),
    ];
    const img = fieldOptions(ms, "image");
    expect(img.allSame).toBe(false);
    expect(img.options.map((o) => o.sameAs)).toEqual([0, 0, 1]);
    expect(fieldOptions(ms.slice(0, 2), "title").allSame).toBe(true);
    expect(winnerDefaults(ms, 3)).toMatchObject({ image: 3, title: 3, gallery: 0 });
    expect(winnerDefaults(ms, 9)).toMatchObject({ image: 2 });
  });
});
