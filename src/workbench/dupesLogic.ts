/**
 * Duplicates (a pill of Needs a decision): the pure part. Groups of listings that look like one product, from the
 * scans in CanonicalCandidatesController.php, folded into one row per product, sorted into To decide (by lane: what a
 * customer can buy now) and Settled (a ruling, DuplicateRulings.php), filtered, and priced. Duplicates.tsx draws
 * them; dupesApi.ts asks the server.
 */

/* ── Shapes the scans return ─────────────────────────────────────────────── */

/** ruled: listings a person ruled different products, or left as they are (the Settled tab only). */
export type Source = "candidate" | "mpn" | "legacy" | "title" | "older" | "ruled";

export interface RulingEvent { at: number; by: string; what: string }

/** What a person decided about a set of listings (DuplicateRulings.php). */
export interface Ruling {
  id: string;
  verdict: "one" | "different" | "leave";
  ids: number[];
  /** One product: the listing customers see, the duplicates hidden behind it, any listing that is another product. */
  kept: number;
  hidden: number[];
  apart: number[];
  /** Unix seconds; "" when the person is unknown. */
  at: number;
  by: string;
  history: RulingEvent[];
}

/** A listing's stored values for the fields a canonical listing can take from another (asset_snapshot()). */
export interface Assets {
  title?: string;
  has_image?: boolean;
  image_id?: number;
  image_thumb_url?: string;
  gallery_count?: number;
  gallery_key?: string;
  gallery_thumbs?: string[];
  has_content?: boolean;
  content_preview?: string;
  content_words?: number;
  content_hash?: string;
  has_excerpt?: boolean;
  excerpt_preview?: string;
  excerpt_words?: number;
  excerpt_hash?: string;
}

export interface Member {
  supplier: string;
  sku: string;
  vendor?: string;
  dealer_price: number;
  map_price?: number;
  /** 0 = in a feed, not imported yet. */
  wc_product_id: number;
  is_canonical?: boolean;
  is_recommended?: boolean;
  product_name?: string;
  stock_status?: string;
  visibility?: string;
  /** true: its supplier's feed lists it; false: dropped; null: no feed read for it. */
  in_feed?: boolean | null;
  held_by?: string;
  assets?: Assets;
  store_price?: number;
  list_price?: number;
  list_price_source?: "map" | "store" | "";
  price_stale?: boolean;
}

export interface Group {
  group_key: string;
  source: Source;
  brand: string;
  name: string;
  members: Member[];
  price_min: number;
  price_max: number;
  price_spread: number;
  price_count: number;
  price_stale: number;
  price_match: boolean;
  already_linked: boolean;
  canonical_product_id?: number;
  nothing_on_sale?: boolean;
  sale_candidate_id?: number;
  recommended_product_id?: number | null;
  brand_thumbnail_url?: string;
  image_url?: string;
  /** Same MPN: the part number. */
  match?: string;
  multiple_canonicals?: boolean;
  /** Settled: its ruling (null on a link made before rulings were recorded). */
  ruling?: Ruling | null;
  /** To decide: a ruling names some of its listings, and it holds one the ruling doesn't. */
  reopens?: Ruling;
}

/** A queue row: a group plus what folding gave it (see fold()). */
export interface Row extends Group {
  availability: GroupAvailability;
  /** How each group this row holds is named in its review hint. */
  covers: string[];
  /** The sources of the groups it holds. */
  alsoSources: Source[];
  /** Their keys, so Not a duplicate dismisses every one. */
  coveredKeys: string[];
  /** Nothing on sale, from a held linked group: its canonical. */
  no_sale_canonical_id?: number;
}

/** Confirmed collisions: two products holding one supplier tracking key. */
export interface CollisionMember {
  product_id: number;
  product_name: string;
  product_url: string;
  sku: string;
  regular_price: string;
  stock_status: string;
  post_status: string;
  is_recommended: boolean;
  reverb_listing_id: string;
  reverb_sync: boolean;
}

export interface Collision {
  supplier: string;
  value: string;
  members: CollisionMember[];
  canonical_id: number;
  resolved: boolean;
  recommended_id: number;
}

/* ── Views ───────────────────────────────────────────────────────────────── */

/** To decide (no ruling yet), Settled (a ruling holds), Shared tracking keys (two products, one supplier key). */
export type Tab = "decide" | "settled" | "keys";
export type SettledFilter = "all" | "one" | "different" | "leave" | "no_sale" | "unrecorded";
export interface View { tab: Tab; settled: SettledFilter }

/** A wb_dupes value → the view. The old chips (new, linked, no_sale, not_sold, older, all, collisions) land where their groups are now. */
export function viewOf(raw: string): View {
  switch (raw) {
    case "settled": case "linked": return { tab: "settled", settled: "all" };
    case "no_sale": return { tab: "settled", settled: "no_sale" };
    case "keys": case "collisions": return { tab: "keys", settled: "all" };
    default: return { tab: "decide", settled: "all" };
  }
}

/** The view as wb_dupes keeps it. */
export const viewParam = (v: View): string => (v.tab === "settled" && v.settled === "no_sale" ? "no_sale" : v.tab);

/** A ruling holds on it: a link (with or without a record), or listings ruled different products or left as they are. */
export const isSettled = (r: Row): boolean => r.already_linked || r.source === "ruled";

/* ── Availability ────────────────────────────────────────────────────────── */

export type MemberAvailability = "instock" | "backorder" | "held" | "out" | "gone" | "ruled" | "unimported";
export type GroupAvailability = "onsale" | "sellable" | "out" | "notsold";

export const SUPPLIER_LABELS: Record<string, string> = { xchange: "XChange", skuport: "SkuPort", plugivery: "Plugivery" };
export const supplierName = (m: Member): string => SUPPLIER_LABELS[m.supplier] ?? (m.supplier || "supplier");

/** Whether a listing can be bought, and whether its supplier still sells it. */
export function memberAvailability(m: Member): MemberAvailability {
  if (!m.wc_product_id) return "unimported";
  if (m.stock_status === "instock") return "instock";
  if (m.stock_status === "onbackorder") return "backorder";
  if (m.in_feed === false) return "gone";
  if (m.held_by) return "ruled";
  return m.in_feed == null ? "out" : "held";
}

export const MEMBER_AVAILABILITY: Record<MemberAvailability, { badge: string; label: (s: string) => string; title: (s: string, m: Member) => string }> = {
  instock: { badge: "success", label: () => "In stock", title: () => "Customers can buy this listing" },
  backorder: { badge: "success", label: () => "On backorder", title: () => "Customers can order this listing" },
  held: { badge: "warning", label: (s) => `Out of stock · ${s} sells it`, title: (s) => `Out of stock here, but the ${s} feed still lists it, so it can go back on sale` },
  out: { badge: "error", label: () => "Out of stock", title: () => "Out of stock, and not from a supplier feed this screen reads" },
  gone: { badge: "", label: () => "No longer sold", title: (s) => `Out of stock, and the ${s} feed no longer lists it: the supplier doesn’t sell it any more` },
  ruled: { badge: "", label: () => "Held out by rule", title: (s, m) => `Out of stock: ${m.held_by} keeps it off sale, although the ${s} feed lists it` },
  unimported: { badge: "info", label: () => "Not imported", title: (s) => `In the ${s} feed, not imported into the store yet` },
};

/** Something on sale; nothing on sale but a supplier still sells one; nothing anyone sells; otherwise out. */
export function groupAvailability(g: Pick<Group, "members">): GroupAvailability {
  const keys = g.members.map(memberAvailability);
  if (keys.some((k) => k === "instock" || k === "backorder")) return "onsale";
  if (keys.some((k) => k === "held" || k === "unimported")) return "sellable";
  return keys.every((k) => k === "gone" || k === "ruled") ? "notsold" : "out";
}

export const GROUP_AVAILABILITY: Record<GroupAvailability, { rank: number; badge: string; label: string; title: string }> = {
  onsale: { rank: 0, badge: "success", label: "In stock", title: "At least one listing can be bought" },
  sellable: { rank: 1, badge: "warning", label: "Supplier sells it", title: "Nothing is in stock, but a supplier feed still lists one of these listings" },
  out: { rank: 2, badge: "error", label: "Out of stock", title: "Nothing is in stock" },
  notsold: { rank: 3, badge: "", label: "Not sold", title: "No listing can be sold: each is gone from its supplier’s feed or held out by a stock rule, so which one is canonical changes nothing customers can buy" },
};

export const onSale = (m: Member): boolean => { const a = memberAvailability(m); return a === "instock" || a === "backorder"; };
export const inStockCount = (g: Pick<Group, "members">): number => g.members.filter(onSale).length;

/* ── Lanes: To decide, by what a customer can buy now ────────────────────── */

export type Lane = "twice" | "older" | "oneoff" | "nosale" | "dead";

export const LANES: { key: Lane; label: string; desc: string }[] = [
  { key: "twice", label: "On sale twice", desc: "Customers can buy either listing right now. Two prices first, the biggest gap at the top." },
  { key: "older", label: "Old listing of a product on sale", desc: "The old listing is out of stock and in no supplier feed. Settling changes nothing customers can buy." },
  { key: "oneoff", label: "One on sale, the other off sale", desc: "Customers see one listing. The other could come back on sale at the next import." },
  { key: "nosale", label: "Nothing on sale", desc: "A supplier still sells one of these, but no listing is in stock." },
  { key: "dead", label: "Nothing can be sold", desc: "Every listing is gone from its supplier's feed or held out by a stock rule. Nothing to gain by choosing." },
];

export function laneOf(r: Row): Lane {
  const on = inStockCount(r);
  if (on >= 2) return "twice";
  if (r.source === "older" || r.alsoSources.includes("older")) return "older";
  if (on === 1) return "oneoff";
  return r.availability === "notsold" ? "dead" : "nosale";
}

/** On sale at two different prices right now: the customer's price depends on which listing they find. */
export const twoPrices = (r: Group): boolean => inStockCount(r) >= 2 && Number(r.price_count) >= 2 && Number(r.price_spread) > 0;

/** Pairs the review table can settle: on sale twice, two listings, both imported. */
export const reviewable = (r: Row): boolean => laneOf(r) === "twice" && r.members.length === 2 && r.members.every((m) => m.wc_product_id);

/* ── Sources ─────────────────────────────────────────────────────────────── */

export const SOURCE_BADGES: Record<Source, { cls: string; label: string; title: (g: Group) => string }> = {
  legacy: { cls: "success", label: "Linked", title: () => "Linked as one product: customers see one listing, the others are hidden duplicates" },
  mpn: { cls: "success", label: "Same part number", title: (g) => `Same brand and manufacturer part number (${g.match ?? ""}): the strongest evidence of one product listed more than once` },
  older: { cls: "info", label: "Old listing", title: () => "An old listing no supplier carries any more, beside a listing of the same product on sale" },
  title: { cls: "warning", label: "Same title", title: () => "Listed under the same brand and title in this store; nothing else groups them, so check they are one product" },
  candidate: { cls: "warning", label: "Same name in the feeds", title: () => "Two supplier feeds list the same brand and product name" },
  ruled: { cls: "", label: "Ruled", title: () => "A person ruled on these listings" },
};

/** Why a group was matched, for the reason filter (the sources a person can tell apart). */
export const MATCH_REASONS: { value: Source; label: string }[] = [
  { value: "candidate", label: "Same name in the feeds" },
  { value: "title", label: "Same title in this store" },
  { value: "mpn", label: "Same part number" },
  { value: "older", label: "Old listing" },
];

/** Why these listings were grouped, under the verdict's headline. */
export function matchBasis(g: Group): string {
  if (g.source === "mpn") return `Same ${g.brand} part number, ${g.match ?? ""}`;
  if (g.source === "legacy") return `Linked: customers see #${g.canonical_product_id ?? 0}`;
  if (g.source === "ruled") return g.ruling?.verdict === "leave" ? "Left as they are: nothing could be sold" : "Ruled different products";
  if (g.source === "older") return "Same product: the other listings are out of stock and in no supplier feed";
  if (g.source === "title") return "Same brand and product title in this store (no feed match or part number groups them)";
  return "Same brand and product name in the supplier feeds";
}

/* ── Folding: one row per product ────────────────────────────────────────── */

/** Which row holds a product when several sources group the same listings: the strongest evidence first. */
const SOURCE_RANK: Partial<Record<Source, number>> = { mpn: 0, legacy: 1, candidate: 2, older: 3, title: 4 };

const COVER_LABELS: Record<Source, (g: Group) => string> = {
  mpn: (g) => `the same part number match (${g.match ?? ""})`,
  legacy: (g) => `the existing linked group of #${g.canonical_product_id ?? 0}`,
  candidate: () => "the brand + name match",
  title: () => "the same-title match",
  older: () => "the older-listing match",
  ruled: () => "a ruling",
};

const idsOf = (g: Group): number[] => g.members.map((m) => m.wc_product_id).filter(Boolean);

/**
 * The scans' groups as queue rows. A row whose listings all sit in another row folds into it, so one product is one
 * row (a feed match, a same-title and a same-MPN row all holding #7403 and #18553 was the 2026-09-30 report). The
 * holder is the row with the most listings, the stronger source on a tie; a linked group holds only rows already
 * linked (a row still to decide stays its own). An older-listing row can hold its same-title twin but is never held:
 * its bulk link works on it as it is. The holder keeps what it replaced: covers (review hint), alsoSources (Source badges), coveredKeys (Dismiss).
 * The pill's count folds the review index by the same rule server side: mmi_canonical_candidates_waiting()
 * (CanonicalCandidatesController.php). Change one, change the other.
 */
export function fold(groups: Group[]): Row[] {
  const rows: Row[] = groups.map((g) => ({
    ...g, covers: [], alsoSources: [], coveredKeys: [], availability: groupAvailability(g),
    ...(g.source === "legacy" ? {} : { nothing_on_sale: false, sale_candidate_id: 0 }),
  }));
  // A group with a listing not imported yet can't be judged as contained, or hold another.
  const foldable = (r: Row) => r.source in SOURCE_RANK && r.members.length > 0 && r.members.every((m) => m.wc_product_id);
  const entries = rows.filter(foldable).map((r) => ({ row: r, ids: idsOf(r), set: new Set(idsOf(r)) }));
  type Entry = (typeof entries)[number];
  const byId = new Map<number, Entry[]>();
  for (const e of entries) for (const id of e.ids) byId.set(id, [...(byId.get(id) ?? []), e]);
  const rank = (e: Entry) => SOURCE_RANK[e.row.source] ?? 9;
  const outranks = (a: Entry, b: Entry) => a.set.size !== b.set.size ? a.set.size > b.set.size
    : rank(a) !== rank(b) ? rank(a) < rank(b) : a.row.group_key < b.row.group_key;
  const canHold = (o: Entry, e: Entry) => o.row.source !== "legacy" || e.row.already_linked;
  const holderOf = new Map<Row, Row>();
  for (const e of entries) {
    if (e.row.source === "older") continue;
    let best: Entry | null = null;
    for (const o of byId.get(e.ids[0]!) ?? []) {
      if (o !== e && canHold(o, e) && outranks(o, e) && e.ids.every((id) => o.set.has(id)) && (!best || outranks(o, best))) best = o;
    }
    if (best) holderOf.set(e.row, best.row);
  }
  return rows.filter((r) => {
    const owner = holderOf.get(r);
    if (!owner) return true;
    owner.covers.push(COVER_LABELS[r.source](r));
    if (!owner.alsoSources.includes(r.source)) owner.alsoSources.push(r.source);
    if (r.source !== "legacy") owner.coveredKeys.push(r.group_key);
    if (r.nothing_on_sale) {
      owner.nothing_on_sale = true;
      owner.no_sale_canonical_id = r.canonical_product_id;
      owner.sale_candidate_id = owner.sale_candidate_id || r.sale_candidate_id;
    }
    return false;
  });
}

/** A row the server re-read after a change to a linked group (its fold state starts empty). */
export function asRow(g: Group): Row {
  return { ...g, covers: [], alsoSources: [], coveredKeys: [], availability: groupAvailability(g) };
}

/* ── Filters and sort ────────────────────────────────────────────────────── */

/** Brands present (lowercased key → name, by name); groups with no brand aren't bucketed. */
export function brandsOf(rows: Row[]): [string, string][] {
  const m = new Map<string, string>();
  for (const r of rows) { const n = (r.brand || "").trim(); if (n) m.set(n.toLowerCase(), n); }
  return [...m.entries()].sort((a, b) => a[1].localeCompare(b[1]));
}

export type SortCol = "name" | "brand" | "members" | "price" | "stock" | "source";
export interface Sort { col: SortCol; desc: boolean }

export interface Filters { brand: string; reason: Source | ""; q: string }

/** Which settled rows a Settled filter shows (they overlap: a link with nothing on sale is also one product). */
export function settledMatches(r: Row, f: SettledFilter): boolean {
  const verdict = r.source === "ruled" ? r.ruling?.verdict : "one";
  switch (f) {
    case "one": case "different": case "leave": return verdict === f;
    case "no_sale": return !!r.nothing_on_sale;
    case "unrecorded": return r.source !== "ruled" && !r.ruling;
    default: return true;
  }
}

export const SETTLED_FILTERS: { value: SettledFilter; label: string; hint: string }[] = [
  { value: "all", label: "Every ruling", hint: "Every settled group" },
  { value: "one", label: "One product", hint: "Linked: customers see one listing, the others are hidden duplicates" },
  { value: "different", label: "Different products", hint: "Ruled different products: never grouped again" },
  { value: "leave", label: "Left as they are", hint: "Nothing could be sold, so nothing was chosen" },
  { value: "no_sale", label: "Nothing on sale", hint: "Linked, but the listing customers see is out of stock while its duplicates are held off sale: a second look, not a new ruling" },
  { value: "unrecorded", label: "Before rulings were recorded", hint: "Linked before this screen kept who settled a group and when" },
];

/** The rows a filter and the brand, reason and search leave, in the chosen order (name A–Z when none). */
export function visibleRows(rows: Row[], keep: (r: Row) => boolean, f: Filters, sort: Sort | null): Row[] {
  const { brand, reason } = f;
  const needle = f.q.trim().toLowerCase();
  const list = rows.filter((r) => keep(r)
    && (!brand || (r.brand || "").toLowerCase() === brand)
    && (!reason || r.source === reason || r.alsoSources.includes(reason))
    && (!needle || r.name.toLowerCase().includes(needle) || (r.brand || "").toLowerCase().includes(needle)
      || r.members.some((m) => String(m.wc_product_id) === needle || (m.sku || "").toLowerCase() === needle)));
  const s = sort ?? { col: "name", desc: false };
  const dir = s.desc ? -1 : 1;
  const key = (r: Row): number | string => {
    switch (s.col) {
      case "members": return r.members.length;
      case "price": return r.price_spread;
      case "stock": return GROUP_AVAILABILITY[r.availability].rank;
      case "source": return r.source;
      case "brand": return (r.brand || "").toLowerCase();
      default: return r.name.toLowerCase();
    }
  };
  return [...list].sort((a, b) => {
    // Price sorts by spread; a group with fewer than two prices has nothing to compare and stays last either way.
    if (s.col === "price") {
      const na = a.price_count < 2;
      const nb = b.price_count < 2;
      if (na !== nb) return na ? 1 : -1;
    }
    const va = key(a);
    const vb = key(b);
    return va < vb ? -dir : va > vb ? dir : a.group_key < b.group_key ? -1 : 1;
  });
}

/** Click a heading: ascending (members and price start descending), then flipped, then back to none. */
export function nextSort(s: Sort | null, col: SortCol): Sort | null {
  const firstDesc = col === "members" || col === "price";
  if (!s || s.col !== col) return { col, desc: firstDesc };
  return s.desc === firstDesc ? { col, desc: !s.desc } : null;
}

/* ── Price check ─────────────────────────────────────────────────────────── */

export const formatPrice = (v: number | undefined): string =>
  `$${(Number(v) || 0).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

/** The list's Price cell: one price ("Same price" when every listing matches), the range when they differ, a dash. */
export function priceCell(g: Group): { text: string; same: boolean; title: string } {
  const count = Number(g.price_count) || 0;
  const stale = Number(g.price_stale) || 0;
  if (!count) return { text: "—", same: false, title: stale ? "The only prices are old ones nobody can pay (out of stock, gone from the supplier’s feed)" : "No listing in this group has a MAP or store price" };
  const title = count < g.members.length && g.source !== "older"
    ? `${count} of ${g.members.length} listings have a current price${stale ? `; ${stale} old price${stale === 1 ? "" : "s"} not compared` : ""}` : "";
  if (g.price_spread > 0) return { text: `${formatPrice(g.price_min)} – ${formatPrice(g.price_max)}`, same: false, title };
  return { text: formatPrice(g.price_min), same: !!g.price_match, title };
}

/** The group's lowest non-zero cost listing (the server's recommendation, when it has a real cost); 0 when none. */
export function lowestCostId(members: Member[]): number {
  return members.find((m) => m.is_recommended && m.wc_product_id && Number(m.dealer_price) > 0)?.wc_product_id ?? 0;
}

/* ── Which listing customers see ─────────────────────────────────────────── */

/** What a sale leaves after the listing's cost: its price (MAP, else the store's) less its cost. Null when either is unknown or the price is a leftover. */
export function earnings(m: Member): number | null {
  const price = Number(m.list_price) || 0;
  const cost = Number(m.dealer_price) || 0;
  return !m.price_stale && price > 0 && cost > 0 ? price - cost : null;
}

/** The default pick when nobody has chosen (DuplicateRulings.php MMI_DUPES_KEEP_RULES). Owner's call; lowest cost since 2026-09-30. */
export type KeepRule = "cost" | "earnings" | "price";
export const KEEP_RULES: { value: KeepRule; label: string; reason: string }[] = [
  { value: "cost", label: "Costs us least", reason: "lowest cost" },
  { value: "earnings", label: "Earns the most gross profit", reason: "most gross profit per sale" },
  { value: "price", label: "Customers pay least", reason: "lowest price" },
];
export const keepRuleOf = (raw: unknown): KeepRule => (KEEP_RULES.some((k) => k.value === raw) ? raw as KeepRule : "cost");

/**
 * Brands whose groups open their own way, whatever the default (DuplicateRulings.php mmi_dupes_brand_picks()): lowercased
 * brand → a supplier (its listing wins while on sale) or a keep rule. AIR Music Tech → Plugivery (owner 2026-11-30: its
 * promotional pricing is what the market prices by).
 */
export type BrandPicks = Record<string, string>;
export const brandKey = (brand: string): string => brand.replace(/&amp;|&#0?38;/g, "&").trim().toLowerCase();
export const brandPickOf = (g: Pick<Group, "brand">, prefs: BrandPicks): string => prefs[brandKey(g.brand || "")] ?? "";
export const isKeepRule = (v: string): v is KeepRule => KEEP_RULES.some((k) => k.value === v);

/** The listing a group opens with and why: the brand's own supplier or rule, else the default rule. */
export function defaultPick(g: Group, rule: KeepRule, prefs: BrandPicks): { id: number; reason: string } {
  const own = brandPickOf(g, prefs);
  const id = isKeepRule(own) ? preselectCanonical(g, own) : preselectCanonical(g, rule, own);
  return { id, reason: pickReason(g, id, rule, own) };
}

/** Why a group opens with the listing it does: the brand's own rule or supplier, else the default rule. */
export function pickReason(g: Group, first: number, rule: KeepRule, prefer: string): string {
  if (isKeepRule(prefer)) return `${KEEP_RULES.find((k) => k.value === prefer)!.reason}, your choice for this brand`;
  const m = g.members.find((x) => x.wc_product_id === first);
  return prefer && m?.supplier === prefer ? `the ${SUPPLIER_LABELS[prefer] ?? prefer} listing, your choice for this brand` : KEEP_RULES.find((k) => k.value === rule)!.reason;
}

/** How a listing scores under a rule: higher wins; null when the rule can't judge it (no cost, no price). */
function keepScore(m: Member, rule: KeepRule): number | null {
  const cost = Number(m.dealer_price) || 0;
  const price = m.price_stale ? 0 : Number(m.list_price) || 0;
  if (rule === "earnings") return earnings(m);
  if (rule === "price") return price > 0 ? -price : null;
  return cost > 0 ? -cost : null;
}

/**
 * The listing a group's ruling opens with. An older-listing group: the listing on sale. Otherwise, of the listings
 * that can be sold (on sale, else still in a feed, else any imported one), the brand's supplier's (prefer), else the
 * one the rule picks; a tie or a listing the rule can't judge goes to the server's pick (lowest cost), then an
 * existing canonical.
 */
export function preselectCanonical(g: Group, rule: KeepRule = "cost", prefer = ""): number {
  const imported = g.members.filter((m) => m.wc_product_id);
  if (g.source === "older") return g.recommended_product_id || imported[0]?.wc_product_id || 0;
  const pool = [imported.filter(onSale), imported.filter((m) => memberAvailability(m) === "held"), imported].find((l) => l.length) ?? [];
  const preferred = prefer ? pool.find((m) => m.supplier === prefer) : undefined;
  if (preferred) return preferred.wc_product_id;
  let best: Member | null = null;
  let bestScore = -Infinity;
  for (const m of pool) {
    const s = keepScore(m, rule);
    if (s === null) continue;
    if (s > bestScore + 0.005 || (Math.abs(s - bestScore) <= 0.005 && m.is_recommended)) { best = m; bestScore = s; }
  }
  return best?.wc_product_id
    || pool.find((m) => m.is_recommended)?.wc_product_id
    || pool.find((m) => m.is_canonical)?.wc_product_id
    || pool[0]?.wc_product_id
    || 0;
}

/* ── Product data winners ────────────────────────────────────────────────── */

/** The fields a canonical listing can take from another: CanonicalCandidatesController's asset_field_defs(), same keys and order. */
export const ASSET_FIELDS: { key: AssetField; label: string }[] = [
  { key: "image", label: "Image" },
  { key: "gallery", label: "Gallery" },
  { key: "content", label: "Description" },
  { key: "title", label: "Title" },
  { key: "excerpt", label: "Short Desc" },
];
export type AssetField = "image" | "gallery" | "content" | "title" | "excerpt";

export function memberHasAsset(m: Member, f: AssetField): boolean {
  const a = m.assets;
  if (!a) return false;
  switch (f) {
    case "image": return !!a.has_image;
    case "gallery": return (a.gallery_count ?? 0) > 0;
    case "content": return !!a.has_content;
    case "title": return !!(a.title && a.title.trim());
    case "excerpt": return !!a.has_excerpt;
  }
}

/** What makes two listings' values the same (attachment ids, text fingerprints), for "Same as #…"; "" when unknown. */
export function assetValueKey(m: Member, f: AssetField): string {
  const a = m.assets ?? {};
  switch (f) {
    case "image": return a.image_id ? String(a.image_id) : "";
    case "gallery": return a.gallery_key ?? "";
    case "content": return a.content_hash ?? "";
    case "excerpt": return a.excerpt_hash ?? "";
    case "title": return (a.title ?? "").trim();
  }
}

/** The small fact beside a card's id: length or count. */
export function assetMeta(m: Member, f: AssetField): string {
  const a = m.assets ?? {};
  const plural = (n: number, w: string) => `${n} ${w}${n === 1 ? "" : "s"}`;
  switch (f) {
    case "gallery": return plural(a.gallery_count ?? 0, "picture");
    case "content": return a.content_words ? plural(a.content_words, "word") : "";
    case "excerpt": return a.excerpt_words ? plural(a.excerpt_words, "word") : "";
    case "title": return a.title ? plural(a.title.trim().length, "character") : "";
    default: return "";
  }
}

/** Fields at least one imported listing has a value for (no column of nothing but dashes). */
export const visibleAssetFields = (members: Member[]) => ASSET_FIELDS.filter((f) => members.some((m) => m.wc_product_id && memberHasAsset(m, f.key)));

/** Each field's default winner: the canonical if it has the field, else the recommended listing, else the first that does; 0 = none. */
export function winnerDefaults(members: Member[], canonicalId: number): Record<AssetField, number> {
  const out = {} as Record<AssetField, number>;
  const resolved = members.filter((m) => m.wc_product_id && m.assets);
  for (const f of ASSET_FIELDS) {
    const withField = resolved.filter((m) => memberHasAsset(m, f.key));
    out[f.key] = (withField.find((m) => m.wc_product_id === canonicalId) ?? withField.find((m) => m.is_recommended) ?? withField[0])?.wc_product_id ?? 0;
  }
  return out;
}

/** The cards of one field: each listing with a value, whether all are the same, and which earlier card a card repeats. */
export function fieldOptions(members: Member[], f: AssetField): { allSame: boolean; options: { member: Member; sameAs: number }[] } {
  const options = members.filter((m) => m.wc_product_id && memberHasAsset(m, f));
  const keys = options.map((m) => assetValueKey(m, f));
  const allSame = options.length > 1 && keys[0] !== "" && keys.every((k) => k === keys[0]);
  return {
    allSame,
    options: options.map((m, i) => {
      const first = keys[i] !== "" ? options[keys.indexOf(keys[i]!)] : undefined;
      return { member: m, sameAs: !allSame && first && first !== m ? first.wc_product_id : 0 };
    }),
  };
}

/* ── The Distributors catalog (mmi-distributors), when it's there ────────── */

export interface Catalog { url: string; sources: Record<string, string> }

/** A listing's row key in the Distributors catalog ("xchange:1175-251"), or "" when it has none. */
export const catalogKey = (c: Catalog | null, m: Member): string => (c && m.sku && c.sources[m.supplier] ? `${m.supplier}:${m.sku}` : "");

export function catalogUrl(c: Catalog, args: [string, string][]): string {
  const u = new URL(c.url, window.location.origin);
  for (const [k, v] of args) u.searchParams.append(k, v);
  return u.toString();
}

/** The group's feed listings side by side in the catalog: needs two listings it has; at most six. */
export function compareKeys(c: Catalog | null, g: Group): string[] {
  return [...new Set(g.members.map((m) => catalogKey(c, m)).filter(Boolean))].slice(0, 6);
}

/** Listings an older-listings Link would link: every member but the live one, over the groups given. */
export const olderLinkCount = (rows: Row[]): number => rows.filter((r) => r.source === "older").reduce((n, r) => n + r.members.length - 1, 0);
