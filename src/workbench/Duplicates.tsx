/**
 * Duplicates, a pill of Needs a decision: listings that look like one product, one ruling a row (redesigned
 * 2026-11-30 from the owner's "settled law" brief and design A). Three tabs:
 *
 * - To decide: groups no ruling covers, in lanes by what a customer can buy now (on sale twice, an old listing of a
 *   product on sale, one on sale, nothing on sale, nothing sellable). The open group shows its listings side by side
 *   (price, cost, what a sale earns, stock, product data) and ends in one ruling: one product (which listing
 *   customers see; with three or more listings, each listing's own answer) or different products. On sale twice
 *   also opens as a review table, where ticked pairs settle in one go; old listings and unsellable groups settle by
 *   lane.
 * - Settled: every ruling, with who made it and when (DuplicateRulings.php); a link made before rulings were kept
 *   says so. A ruling reopens only when a listing it doesn't name turns up, or by hand (Unlink / Reopen).
 * - Shared keys: two products holding one supplier tracking key; Keep this one settles it.
 *
 * Which listing a ruling opens with follows the keep rule (lowest cost, most gross profit per sale, or lowest price to
 * customers), the owner's call, set in the section's header; a brand can name its own rule or supplier instead (AIR
 * Music Tech → Plugivery), set while the list is filtered to that brand. The review table picks for a whole brand at
 * once by any of those (price, gross profit, distributor), and ticked pairs settle together. The two scans read the supplier feeds (cached 10
 * minutes server side) and run when the pill is first opened, never with the page: two requests at once, the
 * auto-fired limit. Decisions that change stock or reopen ask for a second click on the same button (no dialogs).
 */
import { useCallback, useEffect, useMemo, useRef, useState, type CSSProperties, type ReactNode } from "react";
import { ApiError } from "./api";
import { dupesApi, OLDER_BATCH, SETTLE_BATCH, type GroupChange, type Settled, type SettleItem } from "./dupesApi";
import {
  asRow, assetMeta, brandKey, brandsOf, catalogKey, catalogUrl, compareKeys, defaultPick, earnings, fieldOptions, fold, formatPrice, isKeepRule, isSettled, KEEP_RULES, keepRuleOf,
  laneOf, LANES, lowestCostId, MATCH_REASONS, matchBasis, MEMBER_AVAILABILITY, memberAvailability, nextSort, olderLinkCount,
  preselectCanonical, priceCell, reviewable, SETTLED_FILTERS, settledMatches, SUPPLIER_LABELS, supplierName, twoPrices, viewOf, viewParam, visibleAssetFields, visibleRows, winnerDefaults,
  type AssetField, type BrandPicks, type Catalog, type Collision, type Group, type KeepRule, type Lane, type Member, type Row, type Ruling, type SettledFilter, type Sort,
  type SortCol, type Source, type Tab, type View,
} from "./dupesLogic";
import { page } from "./globals";
import { landing } from "./landing";
import { DUPES_GROUP_EVENT, refreshCounts, takeDupesGroup, useSectionVisible } from "./nav";
import { Dashicon, deckKeys, KeyHints, press, Section, SortTh, SplitTabs, useAddressParam, useColumnResize, useListKeys } from "./ui";

interface Notice { text: string; kind: "ok" | "error" | "warning" }

/** The work pane's review table for On sale twice (an open key no group has). */
const REVIEW_KEY = "review:twice";
/** On sale twice opens with the biggest price gap first. */
const GAP_FIRST: Sort = { col: "price", desc: true };
/** Rulings are dated by the store's clock (Sale Times: Chicago). */
const STORE_TZ = "America/Chicago";

const msg = (e: unknown) => (e instanceof ApiError ? e.message : String(e));
const plural = (n: number, one: string, many = `${one}s`) => `${n.toLocaleString("en-US")} ${n === 1 ? one : many}`;
const editUrl = (id: number) => `post.php?post=${id}&action=edit`;
const VISIBILITY_LABELS: Record<string, string> = { catalog: "shop only", search: "search only", hidden: "hidden" };
const when = (at: number) => (at ? new Date(at * 1000).toLocaleString("en-US", { month: "long", day: "numeric", year: "numeric", hour: "numeric", minute: "2-digit", timeZone: STORE_TZ }) : "");
const day = (at: number) => (at ? new Date(at * 1000).toLocaleDateString("en-US", { month: "short", day: "numeric", timeZone: STORE_TZ }) : "");
const ids = (r: Group) => r.members.map((m) => m.wc_product_id).filter(Boolean);
const list = (xs: number[]) => xs.map((x) => `#${x}`).join(", ").replace(/, ([^,]*)$/, " and $1");
/** Every group key a row holds, so its ruling settles each source's group. */
const keysOf = (r: Row) => [...new Set([r.group_key, ...r.coveredKeys])];
/** A same part number or title group can hold a second canonical: linking folds it in. */
const mergeOf = (r: Row) => [r.source, ...r.alsoSources].some((s) => s === "mpn" || s === "title");
const findRow = (rows: Row[], key: string) => rows.find((r) => r.group_key === key) ?? rows.find((r) => r.coveredKeys.includes(key)) ?? null;

/** Names stored with get_the_title() arrive with "&#038;": decoded once (a textarea decodes without running anything). */
function decode(s: string): string {
  const el = document.createElement("textarea");
  el.innerHTML = s;
  return el.value;
}

const collisionKey = (c: Collision) => `${c.supplier}:${c.value}`;

const VERDICT_LABELS: Record<Ruling["verdict"], string> = { one: "One product", different: "Different products", leave: "Left as they are" };
const verdictOf = (r: Row): Ruling["verdict"] => (r.source === "ruled" ? r.ruling?.verdict ?? "different" : "one");

/** A brand's own pick in words: the default, a keep rule, or a supplier's listing. */
function pickLabel(pick: string): string {
  if (isKeepRule(pick)) return `the listing that ${KEEP_RULES.find((k) => k.value === pick)!.label.toLowerCase()}`;
  return SUPPLIER_LABELS[pick] ? `the ${SUPPLIER_LABELS[pick]} listing when it's on sale` : "the listing your default picks";
}

/** The filtered brand's own pick: by price or gross profit, or by distributor. */
function BrandPickSelect({ brandName, value, busy, onPick }: { brandName: string; value: string; busy: boolean; onPick: (pick: string) => void }) {
  return (
    <label title="Which listing this brand's groups open with, before you pick. Settled groups don't change">
      <span>{brandName}: customers see</span>
      <select id="mmi-wb-du-brand-pick" value={value} disabled={busy} onChange={(e) => onPick(e.target.value)}>
        <option value="">{pickLabel("")}</option>
        <optgroup label="By price or gross profit">{KEEP_RULES.map((k) => <option key={k.value} value={k.value}>{pickLabel(k.value)}</option>)}</optgroup>
        <optgroup label="By distributor">{Object.keys(SUPPLIER_LABELS).map((k) => <option key={k} value={k}>{pickLabel(k)}</option>)}</optgroup>
      </select>
    </label>
  );
}

export function Duplicates() {
  const cfg = page().mmiWorkbench?.duplicates;
  const catalog: Catalog | null = cfg?.catalog?.url ? cfg.catalog : null;
  const visible = useSectionVisible();
  const [enabled, setEnabled] = useState(!!cfg?.enabled);
  const [keepRule, setKeepRule] = useState<KeepRule>(() => keepRuleOf(cfg?.keepRule));
  const [brandPicks, setBrandPicks] = useState<BrandPicks>(() => cfg?.brandPicks ?? {});
  const [candidates, setCandidates] = useState<Group[] | null>(null);
  const [existing, setExisting] = useState<Group[] | null>(null);
  const [collisions, setCollisions] = useState<Collision[] | null>(null);
  const [scanning, setScanning] = useState(0);
  // A group the product drawer asked for before this pill was drawn: it opens in the tab that holds it.
  const [fromDrawer] = useState(takeDupesGroup);
  const [view, setView] = useState<View>(() => viewOf(fromDrawer ? "" : landing().dupes));
  const [open, setOpen] = useState<string | null>(() => fromDrawer || landing().dupesGroup || null);
  // An asked-for group (a link, the drawer) moves the view to the tab holding it once the scans land.
  const follow = useRef(!!fromDrawer || (!!landing().dupesGroup && viewOf(landing().dupes).tab !== "keys"));
  useEffect(() => {
    const on = (e: Event) => { takeDupesGroup(); follow.current = true; setView((v) => ({ ...v, tab: "decide" })); setOpen((e as CustomEvent<string>).detail); };
    window.addEventListener(DUPES_GROUP_EVENT, on);
    return () => window.removeEventListener(DUPES_GROUP_EVENT, on);
  }, []);
  // A link's brand waits until a scan includes it (the two scans land separately).
  const [brand, setBrand] = useState("");
  const wantBrand = useRef(landing().dupesBrand.toLowerCase());
  const [reason, setReason] = useState<Source | "">("");
  const [q, setQ] = useState("");
  const [sort, setSort] = useState<Sort | null>(null);
  const [closed, setClosed] = useState<Set<Lane>>(() => new Set());
  const [armedLane, setArmedLane] = useState<Lane | null>(null);
  const [notice, setNotice] = useState<Notice | null>(null);
  const [busy, setBusy] = useState(false);

  const scan = useCallback((fresh: boolean) => {
    setScanning((n) => n + 2);
    dupesApi.existing(fresh).then((d) => setExisting(d.groups ?? [])).catch((e) => { setExisting((x) => x ?? []); setNotice({ text: `Linked groups: ${msg(e)}`, kind: "error" }); })
      .finally(() => setScanning((n) => n - 1));
    dupesApi.candidates(fresh).then((d) => setCandidates((d.groups ?? []).map((g) => ({ ...g, source: "candidate" as const })))).catch((e) => { setCandidates((x) => x ?? []); setNotice({ text: `Feed matches: ${msg(e)}`, kind: "error" }); })
      .finally(() => setScanning((n) => n - 1));
  }, []);
  const scanCollisions = useCallback((fresh: boolean) => {
    setScanning((n) => n + 1);
    dupesApi.collisions(fresh).then((d) => setCollisions(d.groups ?? [])).catch((e) => { setCollisions((x) => x ?? []); setNotice({ text: msg(e), kind: "error" }); })
      .finally(() => setScanning((n) => n - 1));
  }, []);

  // Seen with scanning on: each scan set runs once, the groups' when a groups tab is shown, the keys' with theirs.
  const asked = useRef({ groups: false, collisions: false });
  useEffect(() => {
    if (!visible || !enabled) return;
    if (view.tab === "keys" ? asked.current.collisions : asked.current.groups) return;
    if (view.tab === "keys") { asked.current.collisions = true; scanCollisions(false); } else { asked.current.groups = true; scan(false); }
  }, [visible, enabled, view.tab, scan, scanCollisions]);

  const rows = useMemo(() => (candidates || existing ? fold([...(existing ?? []), ...(candidates ?? [])]) : null), [candidates, existing]);
  const brands = useMemo(() => (rows ? brandsOf(rows) : []), [rows]);
  useEffect(() => {
    if (wantBrand.current && brands.some(([k]) => k === wantBrand.current)) { setBrand(wantBrand.current); wantBrand.current = ""; }
  }, [brands]);
  useEffect(() => {
    if (!follow.current || !rows || !open || !candidates || !existing) return;
    follow.current = false;
    const r = findRow(rows, open);
    if (r) { setView((v) => ({ ...v, tab: isSettled(r) ? "settled" : "decide" })); setOpen(r.group_key); }
  }, [rows, open, candidates, existing]);

  const filters = { brand, reason, q };
  const decideRows = useMemo(() => (rows ?? []).filter((r) => !isSettled(r)), [rows]);
  const settledRows = useMemo(() => (rows ?? []).filter(isSettled), [rows]);
  const lanes = LANES.map((l) => ({ ...l, rows: visibleRows(decideRows, (r) => laneOf(r) === l.key, filters, sort ?? (l.key === "twice" ? GAP_FIRST : null)) }))
    .filter((l) => l.rows.length);
  // Newest ruling first; links with no record after them, by name.
  const settledList = useMemo(() => {
    const l = visibleRows(settledRows, (r) => settledMatches(r, view.settled), filters, sort);
    return sort ? l : [...l].sort((a, b) => (b.ruling?.at ?? 0) - (a.ruling?.at ?? 0));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [settledRows, view.settled, brand, reason, q, sort]);
  const reviewRows = visibleRows(decideRows, reviewable, filters, GAP_FIRST);
  const reviewBrands = useMemo(() => brandsOf(decideRows.filter(reviewable)), [decideRows]);
  const unresolved = collisions ? collisions.filter((c) => !c.resolved).length : null;

  const openRow = view.tab !== "keys" && open && rows ? findRow(rows, open) : null;
  const openCollision = view.tab === "keys" ? collisions?.find((c) => collisionKey(c) === open) ?? null : null;

  useAddressParam("wb_dupes", viewParam(view), visible);
  useAddressParam("wb_dupes_group", open, visible);

  const showTab = (t: Tab) => { setView((v) => ({ ...v, tab: t })); setOpen(null); setNotice(null); setSort(null); setArmedLane(null); };
  const showSettled = (f: SettledFilter) => { setView({ tab: "settled", settled: f }); setOpen(null); };

  /* ── The list's keys (↑ ↓ and "3 of 124") ────────────────────────────── */

  // Shared keys: to decide first, then by key, unless a heading says otherwise.
  const [cSort, setCSort] = useState<{ col: "key" | "n"; desc: boolean } | null>(null);
  const sortCollisionsBy = (col: "key" | "n") => setCSort((s) => (!s || s.col !== col ? { col, desc: col === "n" } : s.desc === (col === "n") ? { col, desc: !s.desc } : null));
  const collisionList = useMemo(() => {
    const l = [...(collisions ?? [])];
    const dir = cSort?.desc ? -1 : 1;
    if (cSort?.col === "n") return l.sort((a, b) => (a.members.length - b.members.length) * dir || collisionKey(a).localeCompare(collisionKey(b)));
    if (cSort?.col === "key") return l.sort((a, b) => collisionKey(a).localeCompare(collisionKey(b)) * dir);
    return l.sort((a, b) => Number(a.resolved) - Number(b.resolved) || collisionKey(a).localeCompare(collisionKey(b)));
  }, [collisions, cSort]);
  const listKeys = view.tab === "keys" ? collisionList.map(collisionKey)
    : view.tab === "settled" ? settledList.map((r) => r.group_key)
    : lanes.flatMap((l) => (closed.has(l.key) ? [] : l.rows.map((r) => r.group_key)));
  const tableRef = useRef<HTMLTableElement>(null);
  useColumnResize(tableRef, listKeys.length > 0);
  const onKeys = useListKeys(tableRef, listKeys, open, setOpen);
  const sortBy = (col: SortCol) => setSort((s) => nextSort(s, col));
  const at = openRow ? listKeys.indexOf(openRow.group_key) : -1;
  const step = (d: 1 | -1) => { const k = listKeys[at + d]; if (k) setOpen(k); };
  /** Where a settled group's place goes: the next row, else the one before. */
  const after = (key: string) => { const i = listKeys.indexOf(key); return listKeys[i + 1] ?? listKeys[i - 1] ?? null; };

  /* ── Changes, kept in step with the lists ─────────────────────────────── */

  const run = async (work: () => Promise<void>) => {
    setBusy(true);
    setNotice(null);
    try { await work(); } catch (e) { setNotice({ text: msg(e), kind: "error" }); } finally { setBusy(false); }
  };

  /** A linked group re-read by the server replaces its row (null: it's gone). */
  const replaceGroup = (oldKey: string, g: Group | null) => {
    const swap = (l: Group[] | null) => (l ? (g ? l.map((x) => (x.group_key === oldKey ? g : x)) : l.filter((x) => x.group_key !== oldKey)) : l);
    setExisting(swap);
    setCandidates(swap);
    if (open === oldKey) setOpen(g ? g.group_key : null);
  };
  const groupDone = (oldKey: string) => (d: GroupChange) => {
    setNotice({ text: d.message, kind: "ok" });
    replaceGroup(d.old_group_key || oldKey, d.group ? asRow(d.group) : null);
    refreshCounts();
  };

  /**
   * Rulings the server made, applied to the lists: every group whose listings a ruling names leaves To decide; a link
   * becomes a linked row, listings ruled apart or left become a ruled row (both under Settled).
   */
  const applySettled = (done: Settled[], from: Row[]) => {
    const made: Group[] = [];
    const byKey = new Map(from.map((r) => [r.group_key, r]));
    for (const s of done) {
      const ruling = s.ruling;
      const src = byKey.get(s.key) ?? (from.length === 1 ? from[0] : undefined);
      if (!ruling || !src) continue;
      made.push(s.verdict === "one"
        ? { ...src, group_key: `legacy-${s.kept}`, source: "legacy", already_linked: true, canonical_product_id: s.kept, ruling, reopens: undefined, nothing_on_sale: false,
          members: src.members.map((m) => ({ ...m, is_canonical: m.wc_product_id === s.kept })) }
        : { ...src, group_key: `ruled-${ruling.id.replace(/,/g, "-")}`, source: "ruled", already_linked: false, ruling, reopens: undefined });
    }
    // Each listing → every ruling naming it (two can, in one batch): a group is settled when one ruling names every listing it holds.
    const rulingsOf = new Map<number, Set<number>>();
    done.forEach((s, i) => s.ruling?.ids.forEach((id) => rulingsOf.set(id, (rulingsOf.get(id) ?? new Set<number>()).add(i))));
    const settled = (g: Group) => {
      const first = rulingsOf.get(g.members[0]?.wc_product_id ?? 0);
      return !!first && [...first].some((i) => g.members.every((m) => m.wc_product_id && rulingsOf.get(m.wc_product_id)?.has(i)));
    };
    const keep = (l: Group[] | null) => (l ? l.filter((g) => !settled(g) && !made.some((m) => m.group_key === g.group_key)) : l);
    setExisting((l) => [...(keep(l) ?? []), ...made]);
    setCandidates(keep);
  };

  const settle = (items: SettleItem[], from: Row[], label: string, next?: string | null) => run(async () => {
    const settled: Settled[] = [];
    const skipped: { why: string }[] = [];
    for (let i = 0; i < items.length; i += SETTLE_BATCH) {
      if (items.length > SETTLE_BATCH) setNotice({ text: `Settling… ${i} of ${items.length}`, kind: "ok" });
      try {
        const d = await dupesApi.settle(items.slice(i, i + SETTLE_BATCH));
        settled.push(...d.settled);
        skipped.push(...d.skipped);
      } catch (e) {
        applySettled(settled, from);
        setNotice({ text: `Stopped after ${plural(settled.length, "group")}: ${msg(e)}`, kind: "error" });
        refreshCounts();
        return;
      }
    }
    applySettled(settled, from);
    if (settled.length && next !== undefined) setOpen(next);
    const why = [...new Set(skipped.map((s) => s.why))].join(" ");
    if (!settled.length) setNotice({ text: why || "Nothing was settled.", kind: "error" });
    else {
      const head = items.length === 1 ? settled[0]!.message || `${label}.` : `${label}: ${plural(settled.length, "group")} settled.`;
      setNotice({ text: `${head}${skipped.length ? ` ${plural(skipped.length, "group")} left to decide one at a time: ${why}` : ""}`, kind: skipped.length ? "warning" : "ok" });
    }
    refreshCounts();
  });

  const linkOlder = (lane: Row[]) => run(async () => {
    const keys = lane.filter((r) => r.source === "older").map((r) => r.group_key);
    let linked = 0;
    const skipped: Record<string, string> = {};
    try {
      for (let i = 0; i < keys.length; i += OLDER_BATCH) {
        setNotice({ text: `Settling… ${i} of ${keys.length} groups`, kind: "ok" });
        const d = await dupesApi.linkOlder(keys.slice(i, i + OLDER_BATCH));
        linked += d.linked;
        Object.assign(skipped, d.skipped);
      }
    } catch (e) {
      setNotice({ text: `Stopped after ${linked}: ${msg(e)}`, kind: "error" });
      scan(true);
      return;
    }
    const left = Object.keys(skipped).length;
    setNotice({ text: `Settled ${plural(linked, "old listing")} as one product with the listing on sale.${left ? ` ${left} left to do one at a time: ${[...new Set(Object.values(skipped))].join(" ")}` : ""}`, kind: left ? "warning" : "ok" });
    refreshCounts();
    scan(true);
  });
  const leaveLane = (lane: Row[]) => settle(lane.map((r) => ({ verdict: "leave", ids: ids(r), keys: keysOf(r), bulk: true })), lane, "Left as they are");
  const laneAction = (l: Lane, lane: Row[]) => {
    if (armedLane !== l) { setArmedLane(l); return; }
    setArmedLane(null);
    if (l === "older") void linkOlder(lane); else void leaveLane(lane);
  };

  const keepCollision = (c: Collision, keepId: number) => run(async () => {
    const others = c.members.filter((m) => m.product_id !== keepId).map((m) => m.product_id);
    const d = await dupesApi.settle([{ verdict: "one", ids: c.members.map((m) => m.product_id), kept: keepId, hidden: others, keys: [] }]);
    if (!d.settled.length) throw new Error(d.skipped[0]?.why ?? "Not settled.");
    setNotice({ text: `#${keepId} kept: the other product${others.length === 1 ? " is" : "s are"} now out of stock and off the shop search.`, kind: "ok" });
    scanCollisions(true);
    refreshCounts();
  });
  const toggle = (on: boolean) => run(async () => {
    const d = await dupesApi.setEnabled(on);
    setEnabled(d.enabled);
  });
  const chooseRule = (rule: KeepRule) => run(async () => {
    const d = await dupesApi.keepRule(rule);
    setKeepRule(d.rule);
    setNotice({ text: `New groups now open with the listing that ${KEEP_RULES.find((k) => k.value === d.rule)!.label.toLowerCase()} preselected. Nothing already settled changes.`, kind: "ok" });
  });

  const brandName = brand ? decode(brands.find(([k]) => k === brand)?.[1] ?? "") : "";
  const brandPref = brandName ? brandPicks[brandKey(brandName)] ?? "" : "";
  const chooseBrandPick = (pick: string) => run(async () => {
    const d = await dupesApi.brandPick(brandName, pick);
    setBrandPicks(d.brands);
    setNotice({ text: `${brandName} groups now open with ${pickLabel(pick)}${SUPPLIER_LABELS[pick] ? "; otherwise your default picks" : ""}. Nothing already settled changes.`, kind: "ok" });
  });

  /* ── Drawing ──────────────────────────────────────────────────────────── */

  const loading = scanning > 0;
  const reviewing = open === REVIEW_KEY && view.tab === "decide";
  const actions = (
    <>
      <label className="mmi-wb-du-rule" title="Which listing a group opens with, before you pick. Your call: it decides the price customers pay where the listings differ.">
        Customers see by default
        <select id="mmi-wb-du-keep-rule" value={keepRule} disabled={busy} onChange={(e) => void chooseRule(keepRuleOf(e.target.value))}>
          {KEEP_RULES.map((k) => <option key={k.value} value={k.value}>the listing that {k.label.toLowerCase()}</option>)}
        </select>
      </label>
      {enabled && (
        <button type="button" className={`button${loading ? " mmi-is-loading" : ""}`} id="mmi-wb-du-reload" disabled={loading || busy}
          title="Scan the supplier feeds and the links in the database again" onClick={() => (view.tab === "keys" ? scanCollisions(true) : scan(true))}>
          {loading ? <span className="mmi-loading" aria-hidden="true" /> : <Dashicon name="update" />} {loading ? "Scanning…" : "Reload"}
        </button>
      )}
      <label className="mmi-wb-du-switch" title="Off: the supplier feeds aren't scanned for duplicates">
        <input type="checkbox" id="mmi-wb-du-enabled" checked={enabled} disabled={busy} onChange={(e) => void toggle(e.target.checked)} /> Scanning on
      </label>
    </>
  );
  const count = (n: number | null) => (n === null ? "…" : n.toLocaleString("en-US"));
  const settledCount = (f: SettledFilter) => settledRows.filter((r) => settledMatches(r, f)).length;

  return (
    <Section id="mmi-wb-duplicates" icon="randomize" title="Duplicates" actions={actions}
      desc="The same product listed more than once. Each row is one decision: which listing customers see, or that the listings are different products. A decision stays settled until a new listing of that product turns up">
      {notice && <div className={`notice notice-${notice.kind === "error" ? "error" : notice.kind === "warning" ? "warning" : "success"} inline`} role="status" id="mmi-wb-du-notice"><p>{notice.text}</p></div>}
      {!enabled ? (
        <div className="mmi-wb-split-empty" id="mmi-wb-du-off">
          <p><strong>Scanning for duplicates is off.</strong></p>
          <p className="description">Switch it on above to scan the supplier feeds and the links in the database.</p>
        </div>
      ) : (
        <div className={`mmi-wb-split mmi-wb-du-split${reviewing ? " is-reviewing" : ""}`}>
          <div className="mmi-wb-split-list" id="mmi-wb-du-list" hidden={reviewing}>
            <SplitTabs id="mmi-wb-du" label="Duplicates" active={view.tab} onTab={showTab} tabs={[
              { key: "decide", label: "To decide", count: count(rows ? decideRows.length : null), dot: decideRows.length > 0 },
              { key: "settled", label: "Settled", count: count(rows ? settledRows.length : null) },
              { key: "keys", label: "Shared keys", count: count(unresolved), dot: !!unresolved },
            ]} />
            {view.tab === "settled" && (
              <div className="mmi-filter-pills mmi-wb-du-filters" role="group" aria-label="Which rulings">
                {SETTLED_FILTERS.map((f) => (
                  <button key={f.value} type="button" className={`mmi-pill${view.settled === f.value ? " active" : ""}`} aria-pressed={view.settled === f.value} data-settled={f.value} title={f.hint} onClick={() => showSettled(f.value)}>
                    {f.label} <span className="mmi-pill-count">{count(rows ? settledCount(f.value) : null)}</span>
                  </button>
                ))}
              </div>
            )}
            {view.tab !== "keys" && (
              <div className="mmi-wb-split-filters">
                <select id="mmi-wb-du-brand" className="mmi-term-select" aria-label="Brand" value={brand} onChange={(e) => setBrand(e.target.value)}>
                  <option value="">Every brand ({brands.length})</option>
                  {brands.map(([k, name]) => <option key={k} value={k}>{name}</option>)}
                </select>
                {view.tab === "decide" && (
                  <select id="mmi-wb-du-reason" aria-label="Why matched" value={reason} onChange={(e) => setReason(e.target.value as Source | "")}>
                    <option value="">Any match reason</option>
                    {MATCH_REASONS.map((m) => <option key={m.value} value={m.value}>{m.label}</option>)}
                  </select>
                )}
                <input type="search" id="mmi-wb-du-q" aria-label="Find groups" placeholder="Name, SKU or ID" value={q} onChange={(e) => setQ(e.target.value)} />
              </div>
            )}
            {view.tab === "decide" && brandName && (
              <div className="mmi-wb-split-filters mmi-wb-du-brandpick" id="mmi-wb-du-brandpick">
                <BrandPickSelect brandName={brandName} value={brandPref} busy={busy} onPick={(p) => void chooseBrandPick(p)} />
              </div>
            )}
            <div className="mmi-table-scroll-wrapper mmi-wb-split-scroll" id="mmi-wb-du-tabpanel" role="tabpanel" aria-labelledby={`mmi-wb-du-tab-${view.tab}`}>
              {view.tab === "keys" ? (
                <table ref={tableRef} className="wp-list-table widefat striped mmi-wb-pr-table" id="mmi-wb-du-collisions">
                  <thead><tr><SortTh col="key" label="Tracking key" active={cSort?.col === "key"} desc={!!cSort?.desc} onSort={sortCollisionsBy} /><SortTh col="n" label="Products" active={cSort?.col === "n"} desc={!!cSort?.desc} onSort={sortCollisionsBy} className="mmi-wb-split-num" /></tr></thead>
                  <tbody onKeyDown={onKeys}>
                    {!collisions && <tr><td colSpan={2} className="mmi-wb-empty-cell">Looking for shared tracking keys…</td></tr>}
                    {collisions && !collisions.length && <tr><td colSpan={2} className="mmi-wb-empty-cell">No two products share a tracking key.</td></tr>}
                    {collisionList.map((c) => (
                      <tr key={collisionKey(c)} data-key={collisionKey(c)} className={`mmi-wb-split-row${open === collisionKey(c) ? " is-open" : ""}`} onClick={() => setOpen(collisionKey(c))}>
                        <td>
                          <button type="button" className="button-link mmi-wb-split-name" aria-current={open === collisionKey(c) ? "true" : undefined}><code>{c.value}</code></button>
                          <div className="mmi-wb-split-meta"><span>{c.supplier}</span><span className={`mmi-badge inline ${c.resolved ? "success" : "warning"}`}>{c.resolved ? "Settled" : "To decide"}</span></div>
                        </td>
                        <td className="mmi-wb-split-num">{c.members.length}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              ) : (
                <table ref={tableRef} className="wp-list-table widefat mmi-wb-pr-table mmi-wb-du-table" id="mmi-wb-du-table">
                  <thead>
                    <tr>
                      <SortTh col="name" label="Product" active={sort?.col === "name"} desc={!!sort?.desc} onSort={sortBy} />
                      <SortTh col="price" label="Price" title="MAP from the supplier feed, else the store price. Sorts by how far apart the listings' prices are" active={sort?.col === "price"} desc={!!sort?.desc} onSort={sortBy} className="mmi-wb-du-col-price" />
                      <SortTh col="members" label="#" title="Listings in the group" active={sort?.col === "members"} desc={!!sort?.desc} onSort={sortBy} className="mmi-wb-split-num" />
                    </tr>
                  </thead>
                  {!rows ? <tbody><tr><td colSpan={3} className="mmi-wb-empty-cell">Scanning the supplier feeds and the links in the database…</td></tr></tbody>
                    : view.tab === "settled" ? (
                      <tbody id="mmi-wb-du-rows" onKeyDown={onKeys}>
                        {!settledList.length && <tr><td colSpan={3} className="mmi-wb-empty-cell">Nothing here.</td></tr>}
                        {settledList.map((r) => <SettledRow key={r.group_key} r={r} open={openRow?.group_key === r.group_key} onOpen={() => setOpen(r.group_key)} />)}
                      </tbody>
                    ) : !lanes.length ? (
                      <tbody id="mmi-wb-du-rows"><tr><td colSpan={3} className="mmi-wb-empty-cell">{brand || q || reason ? "Nothing here." : "Nothing waits on you: every group is settled."}</td></tr></tbody>
                    ) : lanes.map((l) => {
                      const two = l.key === "twice" ? l.rows.filter(twoPrices).length : 0;
                      const shut = closed.has(l.key);
                      const bulk = l.key === "older" ? olderLinkCount(l.rows) : l.key === "dead" ? l.rows.length : 0;
                      return (
                        <tbody key={l.key} data-lane={l.key} onKeyDown={onKeys}>
                          <tr className={`mmi-wb-du-lane is-${l.key}`}>
                            <th colSpan={3} scope="rowgroup">
                              <button type="button" className="mmi-wb-du-lane-toggle" aria-expanded={!shut}
                                onClick={() => setClosed((s) => { const n = new Set(s); if (shut) n.delete(l.key); else n.add(l.key); return n; })}>
                                <Dashicon name={shut ? "arrow-right" : "arrow-down"} /><span className="mmi-wb-du-lane-name">{l.label}</span><span className="mmi-wb-du-lane-count">{l.rows.length}</span>
                              </button>
                              <span className="mmi-wb-du-lane-desc">{l.key === "twice" && two ? `${plural(two, "is", "are")} at two different prices. ` : ""}{l.desc}</span>
                              {l.key === "twice" && reviewRows.length > 1 && (
                                <span className="mmi-wb-du-lane-actions">
                                  <button type="button" className={`button button-small${open === REVIEW_KEY ? " is-active" : ""}`} id="mmi-wb-du-review-open" onClick={() => setOpen(REVIEW_KEY)}>Review and settle in a table</button>
                                </span>
                              )}
                              {bulk > 0 && (
                                <span className="mmi-wb-du-lane-actions">
                                  <button type="button" className={`button button-small${armedLane === l.key ? " is-armed" : ""}`} data-lane-action={l.key} disabled={busy}
                                    title={l.key === "older" ? "Hides each old listing behind the listing on sale. Changes nothing a customer can buy" : "Records that nothing is chosen: these return only if a listing goes back on sale"}
                                    onClick={() => laneAction(l.key, l.rows)}>
                                    {armedLane === l.key ? `Click again: settle ${plural(l.rows.length, "group")}`
                                      : l.key === "older" ? `Settle all ${l.rows.length} as one product` : `Leave all ${l.rows.length} as they are`}
                                  </button>
                                </span>
                              )}
                            </th>
                          </tr>
                          {!shut && l.rows.map((r) => <DecideRow key={r.group_key} r={r} open={openRow?.group_key === r.group_key} onOpen={() => setOpen(r.group_key)} />)}
                        </tbody>
                      );
                    })}
                </table>
              )}
            </div>
            {listKeys.length > 1 && <p className="description mmi-wb-split-keys">↑ and ↓ move between groups.</p>}
          </div>

          <div className="mmi-wb-split-work" id="mmi-wb-du-work">
            {reviewing ? (
              <ReviewTable rows={reviewRows} rule={keepRule} prefs={brandPicks} busy={busy} brand={brand} brands={reviewBrands} brandName={brandName}
                onBrand={setBrand} onBrandPick={(p) => void chooseBrandPick(p)} onOpenRow={setOpen} onBack={() => setOpen(null)}
                onSettle={(items, from) => void settle(items, from, "Settled from the table")} />
            ) : openRow ? (isSettled(openRow)
              ? <SettledPanel key={openRow.group_key} r={openRow} catalog={catalog} busy={busy}
                  onWinners={(w) => void run(async () => groupDone(openRow.group_key)(await dupesApi.applyWinners(openRow.canonical_product_id ?? 0, w)))}
                  onMakeCanonical={(id) => void run(async () => groupDone(openRow.group_key)(await dupesApi.makeCanonical(openRow.canonical_product_id ?? 0, id)))}
                  onRemove={(id) => void run(async () => groupDone(openRow.group_key)(await dupesApi.removeMember(openRow.canonical_product_id ?? 0, id)))}
                  onReopen={() => void run(async () => {
                    const d = openRow.source === "ruled" ? await dupesApi.reopen(openRow.ruling?.id ?? "") : await dupesApi.unlink(openRow.canonical_product_id ?? 0);
                    replaceGroup(openRow.group_key, null);
                    setNotice({ text: `${d.message} They are back under To decide.`, kind: "ok" });
                    refreshCounts();
                    scan(true);
                  })} />
              : <RulingPanel key={`${openRow.group_key}:${defaultPick(openRow, keepRule, brandPicks).id}`} r={openRow} pick={defaultPick(openRow, keepRule, brandPicks)} catalog={catalog} busy={busy}
                  place={at >= 0 ? { at: at + 1, of: listKeys.length } : null} onStep={step}
                  onSettle={(item) => void settle([item], [openRow], "Settled", after(openRow.group_key))} />)
              : openCollision ? <CollisionPanel key={collisionKey(openCollision)} c={openCollision} busy={busy} onKeep={(id) => void keepCollision(openCollision, id)} />
              : (
                <div className="mmi-wb-split-empty" id="mmi-wb-du-empty">
                  <p><strong>{view.tab === "keys" ? "Choose a tracking key on the left." : "Choose a group on the left."}</strong></p>
                  <p className="description">{view.tab === "keys"
                    ? "It opens here with the products that share it. Only one of them gets the feed's price and stock; keep that one live."
                    : view.tab === "settled" ? "It opens here with its ruling: who made it, when, and what reopens it."
                    : "It opens here with its listings side by side: price, cost, what a sale earns, stock and product data, and one ruling."}</p>
                </div>
              )}
          </div>
        </div>
      )}
    </Section>
  );
}

/* ── The list's rows ──────────────────────────────────────────────────────── */

/** A listing's price as a list line says it: its price, an old one, or none. */
const shortPrice = (m: Member) => (m.price_stale ? "old price" : Number(m.list_price) > 0 ? formatPrice(m.list_price) : "no price");

function DecideRow({ r, open, onOpen }: { r: Row; open: boolean; onOpen: () => void }) {
  const two = twoPrices(r);
  const price = priceCell(r);
  const meta = r.members.length === 2 ? r.members.map((m) => `${supplierName(m)} ${shortPrice(m)}`).join(" · ") : plural(r.members.length, "listing");
  return (
    <tr data-key={r.group_key} className={`mmi-wb-split-row${open ? " is-open" : ""}${two ? " is-two-prices" : ""}`} onClick={onOpen}>
      <td>
        <button type="button" className="button-link mmi-wb-split-name" aria-current={open ? "true" : undefined}>{decode(r.name)}</button>
        <div className="mmi-wb-split-meta">
          {r.brand && <span>{decode(r.brand)}</span>}
          <span>{meta}</span>
          {r.reopens && <span className="mmi-badge info inline" title={`Settled ${day(r.reopens.at)}; holds a listing that ruling doesn't name`}>Reopened</span>}
        </div>
      </td>
      <td className="mmi-wb-du-col-price" title={price.title || undefined}>
        {two ? <span className="mmi-wb-du-gap">{formatPrice(r.price_spread)} apart</span> : price.text}
        {price.same && <div className="mmi-wb-du-same">Same price</div>}
      </td>
      <td className="mmi-wb-split-num">{r.members.length}</td>
    </tr>
  );
}

function SettledRow({ r, open, onOpen }: { r: Row; open: boolean; onOpen: () => void }) {
  const v = verdictOf(r);
  const price = priceCell(r);
  return (
    <tr data-key={r.group_key} className={`mmi-wb-split-row${open ? " is-open" : ""}`} onClick={onOpen}>
      <td>
        <button type="button" className="button-link mmi-wb-split-name" aria-current={open ? "true" : undefined}>{decode(r.name)}</button>
        <div className="mmi-wb-split-meta">
          <span className={`mmi-badge inline ${v === "one" ? "success" : v === "different" ? "info" : ""}`}>{VERDICT_LABELS[v]}</span>
          <span>{r.ruling ? `${r.ruling.by || "Someone"} · ${day(r.ruling.at)}` : "before rulings were recorded"}</span>
          {r.nothing_on_sale && <span className="mmi-badge warning inline">Nothing on sale</span>}
        </div>
      </td>
      <td className="mmi-wb-du-col-price" title={price.title || undefined}>{price.text}</td>
      <td className="mmi-wb-split-num">{r.members.length}</td>
    </tr>
  );
}

/* ── One listing's head: picture, title, number, supplier, stock ──────────── */

function ListingHead({ m, catalog, n }: { m: Member; catalog: Catalog | null; n?: number }) {
  const id = m.wc_product_id;
  const avail = memberAvailability(m);
  const def = MEMBER_AVAILABILITY[avail];
  const title = decode(m.assets?.title || m.product_name || "");
  const key = catalogKey(catalog, m);
  const facts = [supplierName(m), m.vendor].filter(Boolean).join(" · ");
  return (
    <div className={`mmi-wb-du-head is-avail-${avail}`} data-product={id || undefined}>
      <div className="mmi-wb-du-thumb">{m.assets?.image_thumb_url ? <img src={m.assets.image_thumb_url} alt="" loading="lazy" /> : <Dashicon name="format-image" />}</div>
      <div className="mmi-wb-du-head-text">
        <span className="mmi-wb-du-name-head">
          {n ? <kbd className="mmi-wb-du-n" title={`Key ${n} picks this listing`}>{n}</kbd> : null}
          {id ? <a className="mmi-wb-du-title" href={editUrl(id)} target="_blank" rel="noopener noreferrer">{title || `#${id}`}</a> : <span className="mmi-wb-du-title">{title || "Not imported yet"}</span>}
          {id ? <span className="mmi-wb-du-id">#{id}</span> : null}
        </span>
        <span className="mmi-wb-du-meta">
          {facts}
          {m.sku && (
            <span className="mmi-wb-du-sku">{facts ? " · " : ""}SKU {m.sku}
              {catalog && key && (
                <a className="mmi-wb-du-catalog" target="_blank" rel="noopener noreferrer" title={`Open SKU ${m.sku} in the Distributors catalog (new tab)`} aria-label={`Open SKU ${m.sku} in the Distributors catalog (new tab)`}
                  href={catalogUrl(catalog, [["fc_q", m.sku], ["fc[source][]", catalog.sources[m.supplier]!], ["fc_open", key]])}><Dashicon name="products" /></a>
              )}
            </span>
          )}
          {id && m.visibility && m.visibility !== "visible" ? ` · ${VISIBILITY_LABELS[m.visibility] ?? m.visibility}` : ""}
        </span>
        <span className={`mmi-badge inline ${def.badge}`} title={def.title(supplierName(m), m)}>{def.label(supplierName(m))}</span>
      </div>
    </div>
  );
}

/* ── To decide: the open group ────────────────────────────────────────────── */

type Role = "keep" | "hide" | "apart";
const ROLE_LABELS: Record<Role, string> = { keep: "Customers see this one", hide: "Same product: hide it", apart: "Different product" };

/** What a group's lane says about it, above its listings. */
function LaneAlert({ r }: { r: Row }) {
  const lane = laneOf(r);
  const priced = r.members.filter((m) => !m.price_stale && Number(m.list_price) > 0);
  if (lane === "twice" && twoPrices(r)) {
    return (
      <div className="mmi-wb-du-alert is-warn" role="status"><Dashicon name="warning" />
        <span><strong>On sale twice, at two prices.</strong> A customer can buy this today for {[...new Set(priced.map((m) => formatPrice(m.list_price)))].join(" or ")}, depending on which listing they find. The listing you keep sets the price.</span>
      </div>
    );
  }
  const text: Record<Lane, ReactNode> = {
    twice: <><strong>On sale twice, at the same price.</strong> Keeping either listing changes nothing a customer pays.</>,
    older: <><strong>An old listing of a product on sale.</strong> It is out of stock and in no supplier feed; settling changes nothing customers can buy.</>,
    oneoff: r.members.length > 2
      ? <><strong>One listing on sale, the rest off sale.</strong> They could come back on sale at the next import; hiding them keeps them off.</>
      : <><strong>One listing on sale, the other off sale.</strong> The other could come back on sale at the next import; settling keeps it off.</>,
    nosale: <><strong>Nothing on sale.</strong> No listing is in stock, but a supplier feed still lists one: the listing you keep goes back on sale at the next catalog run.</>,
    dead: <><strong>Nothing can be sold.</strong> Every listing is gone from its supplier's feed or held out by a stock rule, so which one is kept changes nothing customers can buy. It can be left as it is.</>,
  };
  return <div className={`mmi-wb-du-alert${lane === "dead" ? " is-not-sold" : " is-info"}`} role="status"><Dashicon name="info-outline" /><span>{text[lane]}</span></div>;
}

/** A group with no ruling yet: its listings side by side, each one's role, and the ruling. */
function RulingPanel({ r, pick, catalog, busy, place, onStep, onSettle }: {
  r: Row; pick: { id: number; reason: string }; catalog: Catalog | null; busy: boolean; place: { at: number; of: number } | null; onStep: (d: 1 | -1) => void; onSettle: (item: SettleItem) => void;
}) {
  const imported = r.members.filter((m) => m.wc_product_id);
  const many = imported.length > 2;
  const { id: first, reason } = pick;
  const [roles, setRoles] = useState<Record<number, Role>>(() => Object.fromEntries(imported.map((m) => [m.wc_product_id, m.wc_product_id === first ? "keep" : "hide"])));
  const [winners, setWinners] = useState(() => winnerDefaults(r.members, first));
  const [picked, setPicked] = useState(false);
  const [armed, setArmed] = useState<"one" | "different" | null>(null);
  const [said, setSaid] = useState("");
  const box = useRef<HTMLDivElement>(null);
  const withRole = (role: Role) => imported.map((m) => m.wc_product_id).filter((id) => roles[id] === role);
  const kept = withRole("keep")[0] ?? 0;
  const hidden = withRole("hide");
  const apart = withRole("apart");
  const blocked = r.members.some((m) => !m.wc_product_id) ? "A listing isn't imported yet, so this group can't be settled until it is." : "";

  const setRole = (id: number, role: Role) => {
    setArmed(null);
    setSaid("");
    setRoles((prev) => {
      const next = { ...prev };
      if (role === "keep") for (const k of Object.keys(next)) if (next[+k] === "keep") next[+k] = "hide";
      next[id] = role;
      return next;
    });
    if (role === "keep" && !picked) setWinners(winnerDefaults(r.members, id));
  };
  const one = () => {
    if (!kept) { setSaid("Pick the listing customers see."); return; }
    if (!hidden.length) { setSaid("Mark at least one listing “Same product: hide it”, or settle them as different products."); return; }
    if (armed !== "one") { setArmed("one"); setSaid(""); return; }
    setArmed(null);
    const w: Record<string, number> = {};
    for (const [k, v] of Object.entries(winners)) if (v) w[k] = v;
    onSettle({ verdict: "one", ids: ids(r), kept, hidden, keys: keysOf(r), winners: w, merge: mergeOf(r) });
  };
  const different = () => {
    if (armed !== "different") { setArmed("different"); setSaid(""); return; }
    setArmed(null);
    onSettle({ verdict: "different", ids: ids(r), keys: keysOf(r) });
  };
  const keys = deckKeys({
    ...Object.fromEntries(imported.slice(0, 9).map((m, i) => [String(i + 1), () => setRole(m.wc_product_id, "keep")])),
    s: () => { press(box.current, "#mmi-wb-du-settle"); },
    d: () => { press(box.current, "#mmi-wb-du-apart"); },
  });
  const keptMember = imported.find((m) => m.wc_product_id === kept);
  const keptPrice = keptMember && !keptMember.price_stale && Number(keptMember.list_price) > 0 ? ` at ${formatPrice(keptMember.list_price)}` : "";
  const reopened = r.reopens ? ids(r).filter((id) => !r.reopens!.ids.includes(id)) : [];
  const hints = [
    r.multiple_canonicals ? "More than one is marked canonical: settling keeps the one customers see and folds the other's links into it." : "",
    r.covers.length ? `This row also holds ${r.covers.join(" and ")}; settling here settles them too.` : "",
  ].filter(Boolean);

  return (
    <div className="mmi-wb-du-review" data-group={r.group_key} ref={box} onKeyDown={keys}>
      <div className="mmi-wb-split-head">
        <div className="mmi-wb-split-title">
          <h4>{r.brand_thumbnail_url && <img src={r.brand_thumbnail_url} alt="" loading="lazy" />}{decode(r.name)}</h4>
          <p className="description">{[r.brand && decode(r.brand), plural(r.members.length, "listing"), `matched because: ${matchBasis(r).toLowerCase()}`].filter(Boolean).join(" · ")}</p>
        </div>
        {place && (
          <div className="mmi-wb-du-nav">
            <span>{place.at} of {place.of}</span>
            <button type="button" className="button button-small" aria-label="Previous group" disabled={place.at <= 1} onClick={() => onStep(-1)}><Dashicon name="arrow-up-alt2" /></button>
            <button type="button" className="button button-small" aria-label="Next group" disabled={place.at >= place.of} onClick={() => onStep(1)}><Dashicon name="arrow-down-alt2" /></button>
          </div>
        )}
      </div>
      <LaneAlert r={r} />
      {r.reopens && (
        <div className="mmi-wb-du-alert is-info" role="status"><Dashicon name="backup" />
          <span><strong>Reopened.</strong> {r.reopens.by || "Someone"} settled {list(r.reopens.ids)} as {VERDICT_LABELS[r.reopens.verdict].toLowerCase()} on {when(r.reopens.at)}. {reopened.length ? `${list(reopened)} ${reopened.length === 1 ? "isn't" : "aren't"} in that ruling.` : ""}</span>
        </div>
      )}
      {hints.map((h) => <p key={h} className="mmi-wb-du-hint">{h}</p>)}
      {many
        ? <ListingCards r={r} roles={roles} first={first} reason={reason} catalog={catalog} onRole={setRole} />
        : <CompareGrid r={r} roles={roles} first={first} reason={reason} catalog={catalog} onRole={setRole} />}
      {catalog && compareKeys(catalog, r).length >= 2 && (
        <p className="mmi-wb-du-compare">
          <a className="button button-small" target="_blank" rel="noopener noreferrer" href={catalogUrl(catalog, [["fc_compare", compareKeys(catalog, r).join(",")]])}><Dashicon name="columns" /> Every feed field side by side</a>
          <span className="description">Opens the Distributors catalog in a new tab, differences highlighted.</span>
        </p>
      )}
      {visibleAssetFields(r.members).length > 0 && (
        <details className="mmi-wb-du-more">
          <summary>Choose the product data field by field</summary>
          <FieldPickers r={r} winners={winners} onPick={(f, id) => { setPicked(true); setWinners((w) => ({ ...w, [f]: id })); }}
            hint="For each field, pick whose value the listing customers see keeps. Fields left empty on it are filled from the others." />
        </details>
      )}
      {blocked && <p className="mmi-wb-du-said" role="alert">{blocked}</p>}
      {said && <p className="mmi-wb-du-said" role="alert">{said}</p>}
      <div className="mmi-wb-du-ruling">
        <p>
          <strong>{kept && hidden.length ? "Your ruling: one product." : "Your ruling."}</strong>{" "}
          {kept && hidden.length
            ? <>Customers see #{kept}{keptPrice}. {list(hidden)} {hidden.length === 1 ? "goes" : "go"} out of stock and off the shop search right away.{apart.length ? ` ${list(apart)} ${apart.length === 1 ? "is a different product, left as it is" : "are different products, left as they are"}.` : ""} Scans won't ask about these listings again.</>
            : "Pick the listing customers see and mark the ones that are the same product, or settle them as different products."}
        </p>
        <div className="mmi-wb-du-actions">
          <button type="button" className={`button${armed === "different" ? " is-armed" : ""}`} id="mmi-wb-du-apart" disabled={busy || !!blocked}
            title="Not the same product: every listing stays as it is, and scans never group them again" onClick={different}>
            <Dashicon name="no-alt" /> {armed === "different" ? "Click again: never group these again" : "Settle: different products"}
          </button>
          <button type="button" className={`button button-primary${armed === "one" ? " is-armed" : ""}`} id="mmi-wb-du-settle" disabled={busy || !!blocked}
            title="The hidden listings go out of stock and off the shop search right away" onClick={one}>
            <Dashicon name="yes-alt" /> {armed === "one" ? `Click again: hide ${plural(hidden.length, "listing")} behind #${kept}` : kept ? `Settle: one product, keep #${kept}` : "Settle: one product"}
          </button>
        </div>
        <KeyHints keys={[[`1–${Math.min(9, imported.length)}`, "customers see that listing"], ["S", "settle as one product"], ["D", "different products"]]} />
      </div>
    </div>
  );
}

/** A listing's price and what is said under it. */
function priceFacts(m: Member): { amount: string; sub: string } {
  const p = Number(m.list_price) || 0;
  if (!p) return { amount: "—", sub: "No price" };
  return { amount: formatPrice(p), sub: m.price_stale ? "Old price, nobody can pay it" : m.list_price_source === "map" ? "MAP" : "Store price" };
}

/** A listing's product data in a line: description, picture, gallery. */
function assetSummary(m: Member): string {
  const a = m.assets ?? {};
  return [
    a.content_words ? `${a.content_words.toLocaleString("en-US")}-word description` : "no description",
    a.has_image ? "picture" : "no picture",
    a.gallery_count ? plural(a.gallery_count, "gallery picture") : "",
  ].filter(Boolean).join(" · ");
}

/** Prices that differ, as a row's tint: more than one distinct non-zero value. */
const differs = (xs: (number | null)[]) => new Set(xs.filter((x): x is number => x !== null && x > 0).map((x) => x.toFixed(2))).size > 1;

/** The listings side by side, a column each; rows where they differ are tinted. */
function CompareGrid({ r, roles, first, reason, catalog, onRole }: {
  r: Row; roles: Record<number, Role>; first: number; reason: string; catalog: Catalog | null; onRole: (id: number, role: Role) => void;
}) {
  const cols = r.members;
  const order = new Map(cols.filter((m) => m.wc_product_id).map((m, i) => [m.wc_product_id, i + 1]));
  const lowest = lowestCostId(cols);
  const earn = cols.map(earnings);
  const most = Math.max(...earn.map((e) => e ?? -Infinity));
  const prices = cols.map((m) => (m.price_stale ? 0 : Number(m.list_price) || 0));
  const costs = cols.map((m) => Number(m.dealer_price) || 0);
  const fields = visibleAssetFields(cols);
  const allSame = fields.every((f) => fieldOptions(cols, f.key).allSame);
  const roleOf = (m: Member) => (m.wc_product_id ? roles[m.wc_product_id] ?? "hide" : "none");
  const cell = (m: Member, i: number, body: ReactNode) => (
    <div key={m.wc_product_id || `feed-${i}`} role="cell" className={`mmi-wb-du-cell is-${roleOf(m)}`}>{body}</div>
  );
  return (
    <div className="mmi-wb-du-grid-wrap">
      <div className="mmi-wb-du-grid" role="table" aria-label="The listings side by side" style={{ "--mmi-wb-du-cols": String(cols.length) } as CSSProperties}>
        <div role="row" className="mmi-wb-du-grid-row is-head">
          <div role="columnheader" className="mmi-wb-du-grid-label"><span className="screen-reader-text">Listing</span></div>
          {cols.map((m, i) => (
            <div key={m.wc_product_id || `feed-${i}`} role="columnheader" className={`mmi-wb-du-cell is-${roleOf(m)}`}>
              <ListingHead m={m} catalog={catalog} n={order.get(m.wc_product_id)} />
            </div>
          ))}
        </div>
        <div role="row" className="mmi-wb-du-grid-row is-role">
          <div role="rowheader" className="mmi-wb-du-grid-label">Customers see</div>
          {cols.map((m, i) => {
            const id = m.wc_product_id;
            if (!id) return cell(m, i, <span className="description">Not imported yet</span>);
            return cell(m, i, (
              <>
                <label className="mmi-wb-du-keep">
                  <input type="radio" name={`mmi-wb-du-keep-${r.group_key}`} data-product={id} checked={roles[id] === "keep"} onChange={() => onRole(id, "keep")} /> This one
                </label>
                {first === id && <span className="mmi-wb-du-pickmark">Default pick: {reason}</span>}
              </>
            ));
          })}
        </div>
        <div role="row" className={`mmi-wb-du-grid-row${differs(prices) ? " is-differs" : ""}`} data-row="price">
          <div role="rowheader" className="mmi-wb-du-grid-label" title="MAP from the supplier feed, else the store price">Price</div>
          {cols.map((m, i) => { const p = priceFacts(m); return cell(m, i, <><span className="mmi-wb-du-amount">{p.amount}</span><span className="mmi-wb-du-sub">{p.sub}</span></>); })}
        </div>
        <div role="row" className={`mmi-wb-du-grid-row${differs(costs) ? " is-differs" : ""}`} data-row="cost">
          <div role="rowheader" className="mmi-wb-du-grid-label">Cost</div>
          {cols.map((m, i) => cell(m, i, costs[i] ? <>{formatPrice(costs[i])}{m.wc_product_id === lowest && <span className="mmi-wb-du-mark">lowest</span>}</> : <span className="description">unknown</span>))}
        </div>
        <div role="row" className={`mmi-wb-du-grid-row${differs(earn) ? " is-differs" : ""}`} data-row="earnings">
          <div role="rowheader" className="mmi-wb-du-grid-label" title="The price less the cost, before payment and marketplace fees">Gross profit per sale</div>
          {cols.map((m, i) => {
            const e = earn[i];
            if (e === null || e === undefined) return cell(m, i, <span className="description">unknown</span>);
            const pct = prices[i] ? Math.round((e / prices[i]!) * 100) : 0;
            return cell(m, i, <>{formatPrice(e)} <span className="mmi-wb-du-sub">{pct}% of the price</span>{e === most && differs(earn) && <span className="mmi-wb-du-mark">most</span>}</>);
          })}
        </div>
        {fields.length > 0 && (
          <div role="row" className={`mmi-wb-du-grid-row${allSame ? "" : " is-differs"}`} data-row="data">
            <div role="rowheader" className="mmi-wb-du-grid-label">Product data</div>
            {allSame
              ? <div role="cell" className="mmi-wb-du-cell is-span">Same on every listing · {assetSummary(cols.find((m) => m.wc_product_id) ?? cols[0]!)}</div>
              : cols.map((m, i) => cell(m, i, m.wc_product_id ? assetSummary(m) : ""))}
          </div>
        )}
      </div>
    </div>
  );
}

/** Three or more listings: a card each, with its facts and its own answer (mockup A3). */
function ListingCards({ r, roles, first, reason, catalog, onRole }: {
  r: Row; roles: Record<number, Role>; first: number; reason: string; catalog: Catalog | null; onRole: (id: number, role: Role) => void;
}) {
  const order = new Map(r.members.filter((m) => m.wc_product_id).map((m, i) => [m.wc_product_id, i + 1]));
  const lowest = lowestCostId(r.members);
  return (
    <ul className="mmi-wb-du-cards">
      {r.members.map((m, i) => {
        const id = m.wc_product_id;
        const role = id ? roles[id] ?? "hide" : "none";
        const p = priceFacts(m);
        const e = earnings(m);
        const cost = Number(m.dealer_price) || 0;
        return (
          <li key={id || `feed-${i}`} className={`mmi-wb-du-card is-${role}`} data-product={id || undefined}>
            <div className="mmi-wb-du-card-top">
              <ListingHead m={m} catalog={catalog} n={order.get(id)} />
              <div className="mmi-wb-du-card-figure"><span className="mmi-wb-du-amount">{p.amount}</span><span className="mmi-wb-du-sub">{p.sub}</span></div>
            </div>
            <div className="mmi-wb-du-card-facts">
              {cost ? `Cost ${formatPrice(cost)}${id === lowest ? " (lowest)" : ""}` : "Cost unknown"} · {e !== null ? `gross profit ${formatPrice(e)} a sale` : "gross profit unknown"} · {assetSummary(m)}
            </div>
            {id ? (
              <div role="radiogroup" aria-label={`Listing #${id}`} className="mmi-wb-du-roles">
                {(["keep", "hide", "apart"] as Role[]).map((x) => (
                  <button key={x} type="button" role="radio" aria-checked={roles[id] === x} data-role={x} data-product={id}
                    className={`mmi-wb-du-role${roles[id] === x ? " is-on" : ""}`} onClick={() => onRole(id, x)}>{ROLE_LABELS[x]}</button>
                ))}
              </div>
            ) : <span className="description">Not imported yet: it can't be settled until it is.</span>}
            {first === id && <span className="mmi-wb-du-pickmark">Default pick: {reason}</span>}
          </li>
        );
      })}
    </ul>
  );
}

/** Per field, one card per listing that has a value, the value shown so the cards compare side by side. */
function FieldPickers({ r, winners, onPick, hint }: { r: Row; winners: Record<AssetField, number>; onPick: (f: AssetField, id: number) => void; hint: string }) {
  const fields = visibleAssetFields(r.members);
  if (!fields.length) return null;
  return (
    <section className="mmi-wb-du-fields" aria-label="Product data">
      <p className="description">{hint}</p>
      {fields.map((f) => {
        const { allSame, options } = fieldOptions(r.members, f.key);
        return (
          <div key={f.key} className="mmi-wb-du-field" data-field={f.key}>
            <div className="mmi-wb-du-field-label"><span>{f.label}</span>{allSame && <span className="description">Same on every listing</span>}</div>
            <div className="mmi-wb-du-picks" role="radiogroup" aria-label={f.label}>
              {options.map(({ member: m, sameAs }) => {
                const picked = winners[f.key] === m.wc_product_id;
                return (
                  <label key={m.wc_product_id} className={`mmi-wb-du-pick${picked ? " is-picked" : ""}`}>
                    <span className="mmi-wb-du-pick-head">
                      <input type="radio" name={`mmi-wb-du-w-${r.group_key}-${f.key}`} checked={picked} onChange={() => onPick(f.key, m.wc_product_id)} />
                      <strong>#{m.wc_product_id}</strong>
                      <span className="description">{assetMeta(m, f.key)}</span>
                      {sameAs > 0 && <span className="mmi-wb-du-pick-same">Same as #{sameAs}</span>}
                    </span>
                    <PickPreview m={m} f={f.key} />
                  </label>
                );
              })}
            </div>
          </div>
        );
      })}
    </section>
  );
}

function PickPreview({ m, f }: { m: Member; f: AssetField }) {
  const a = m.assets ?? {};
  if (f === "image") return a.image_thumb_url ? <img className="mmi-wb-du-pick-image" src={a.image_thumb_url} alt="" loading="lazy" /> : null;
  if (f === "gallery") {
    const thumbs = a.gallery_thumbs ?? [];
    if (!thumbs.length) return null;
    const more = (a.gallery_count ?? 0) - thumbs.length;
    return <div className="mmi-wb-du-pick-gallery">{thumbs.map((u) => <img key={u} src={u} alt="" loading="lazy" />)}{more > 0 && <span className="description">+{more}</span>}</div>;
  }
  const text = f === "content" ? a.content_preview : f === "excerpt" ? a.excerpt_preview : a.title;
  return <p className={`mmi-wb-du-pick-text${f === "title" ? " is-title" : ""}`}>{text ?? ""}</p>;
}

/* ── Settled: a ruling and what can change it ─────────────────────────────── */

/** A linked group whose listing customers see is out of stock while its duplicates are held off sale. */
function SaleAlert({ r }: { r: Row }) {
  if (!r.nothing_on_sale) return null;
  const cand = r.members.find((m) => m.wc_product_id === r.sale_candidate_id);
  return (
    <div className="mmi-wb-du-alert is-warn" role="status">
      <Dashicon name="warning" />
      <span><strong>Nothing in this group is on sale.</strong> #{r.no_sale_canonical_id || r.canonical_product_id}, the listing customers see, is out of stock, and its duplicates are held out of stock.{" "}
        {cand ? `#${cand.wc_product_id} is still in the ${supplierName(cand)} feed: “Customers see this one instead” on it puts the product back on sale at the next catalog run.`
          : "None of its listings is in a supplier feed now, so there is no listing to switch to."}</span>
    </div>
  );
}

function SettledPanel({ r, catalog, busy, onWinners, onMakeCanonical, onRemove, onReopen }: {
  r: Row; catalog: Catalog | null; busy: boolean; onWinners: (w: Record<string, number>) => void; onMakeCanonical: (id: number) => void; onRemove: (id: number) => void; onReopen: () => void;
}) {
  const v = verdictOf(r);
  const ruling = r.ruling ?? null;
  const kept = v === "one" ? r.canonical_product_id ?? 0 : 0;
  const [winners, setWinners] = useState(() => winnerDefaults(r.members, kept));
  const [armed, setArmed] = useState<string | null>(null);
  const arm = (key: string, go: () => void) => { if (armed !== key) { setArmed(key); return; } setArmed(null); go(); };
  const fields = v === "one" ? visibleAssetFields(r.members) : [];
  const shown = new Set(r.members.map((m) => m.wc_product_id));
  const apartElsewhere = (ruling?.apart ?? []).filter((id) => !shown.has(id));
  const role = (m: Member): [string, string] => {
    if (v === "leave") return ["Left as it is", ""];
    if (v === "different") return ["Different product", "is-apart"];
    return m.wc_product_id === kept ? ["Customers see this one", "is-keep"] : ["Hidden duplicate", "is-hide"];
  };
  return (
    <div className="mmi-wb-du-review" data-group={r.group_key}>
      <div className="mmi-wb-split-head">
        <div className="mmi-wb-split-title">
          <h4>{r.brand_thumbnail_url && <img src={r.brand_thumbnail_url} alt="" loading="lazy" />}{decode(r.name)}</h4>
          <p className="description">{[r.brand && decode(r.brand), plural(r.members.length, "listing")].filter(Boolean).join(" · ")}</p>
        </div>
      </div>
      <div className={`mmi-wb-du-seal is-${v}`} role="status" id="mmi-wb-du-seal">
        <Dashicon name={v === "one" ? "yes-alt" : v === "different" ? "randomize" : "minus"} />
        <div>
          <strong>Settled: {VERDICT_LABELS[v].toLowerCase()}</strong>
          <span>{ruling ? `Ruled by ${ruling.by || "someone"} on ${when(ruling.at)}.` : "Linked before rulings were recorded: nobody's name or date is on it."} Scans no longer ask about these listings.</span>
        </div>
      </div>
      <SaleAlert r={r} />
      <ul className="mmi-wb-du-settled-list">
        {r.members.map((m, i) => {
          const [label, cls] = role(m);
          const p = priceFacts(m);
          const id = m.wc_product_id;
          return (
            <li key={id || `feed-${i}`} className={`mmi-wb-du-settled-item ${cls}`} data-product={id || undefined}>
              <span className={`mmi-wb-du-role-badge ${cls}`}>{label}</span>
              <div className="mmi-wb-du-settled-body">
                <ListingHead m={m} catalog={catalog} />
                <span className="mmi-wb-du-facts"><strong>{p.amount}</strong> {p.sub}{Number(m.dealer_price) > 0 ? ` · cost ${formatPrice(m.dealer_price)}` : ""}</span>
              </div>
              {v === "one" && id && id !== kept && (
                <div className="mmi-wb-du-controls">
                  <button type="button" className={`button button-small${id === r.sale_candidate_id ? " button-primary" : ""}${armed === `c:${id}` ? " is-armed" : ""}`}
                    data-make-canonical={id} disabled={busy} title="Customers see this listing; the others go out of stock and off the shop search right away"
                    onClick={() => arm(`c:${id}`, () => onMakeCanonical(id))}>
                    {armed === `c:${id}` ? `Click again: customers see #${id}` : "Customers see this one instead"}
                  </button>
                  <button type="button" className={`button button-small${armed === `r:${id}` ? " is-armed" : ""}`} data-remove={id} disabled={busy}
                    title="Unlink this listing; a scan can ask about it again" onClick={() => arm(`r:${id}`, () => onRemove(id))}>
                    {armed === `r:${id}` ? "Click again to take it out" : "Take out of the group"}
                  </button>
                </div>
              )}
            </li>
          );
        })}
      </ul>
      {apartElsewhere.length > 0 && <p className="description">Also ruled a different product in this group: {list(apartElsewhere)}.</p>}
      {fields.length > 0 && (
        <details className="mmi-wb-du-more">
          <summary>Product data: change what the listing customers see keeps</summary>
          <FieldPickers r={r} winners={winners} onPick={(f, id) => setWinners((w) => ({ ...w, [f]: id }))}
            hint="Pick a value for any field, then Apply picked data copies it onto the listing customers see." />
          <div className="mmi-wb-du-actions">
            <button type="button" className="button button-primary" id="mmi-wb-du-apply" disabled={busy} title="Copy each picked value onto the listing customers see"
              onClick={() => { const w: Record<string, number> = {}; for (const [k, x] of Object.entries(winners)) if (x) w[k] = x; onWinners(w); }}>
              <Dashicon name="yes-alt" /> Apply picked data
            </button>
          </div>
        </details>
      )}
      <div className="mmi-wb-du-explain">
        <div><strong>What keeps it settled</strong><p>The ruling names these listing numbers. A rescan, a rule change or an import can't put them back under To decide.</p></div>
        <div><strong>What reopens it</strong><p>{v === "leave" ? "A listing going back on sale, or" : "Only"} a listing this ruling doesn't name: the group returns to To decide marked Reopened, asking about the new listing. Or Reopen below.</p></div>
      </div>
      {ruling && ruling.history.length > 0 && (
        <div className="mmi-wb-du-history">
          <strong>History</strong>
          <ol>{[...ruling.history].reverse().map((h, i) => <li key={i}>{when(h.at)} · {h.by || "Someone"}: {h.what}</li>)}</ol>
        </div>
      )}
      <div className="mmi-wb-du-ruling">
        <div className="mmi-wb-du-actions">
          <button type="button" className={`button${armed === "reopen" ? " is-armed" : ""}`} id="mmi-wb-du-reopen" disabled={busy} onClick={() => arm("reopen", onReopen)}>
            <Dashicon name="backup" /> {armed === "reopen" ? (v === "one" ? "Click again: unlink every listing and reopen" : "Click again: reopen") : "Reopen this ruling"}
          </button>
        </div>
        <p className="description">{v === "one" ? "Reopening unlinks the listings: the hidden ones stay out of stock until their next import, and the group goes back to To decide." : "Reopening sends these listings back to To decide."}</p>
      </div>
    </div>
  );
}

/* ── On sale twice, as a table: many pairs settled in one go ──────────────── */

type ReviewCol = "name" | "a" | "b" | "gap" | "keep";

/** One sale of each product in a set, if customers saw the listing a rule picks: what they pay, the gross profit. */
function totalsOf(rows: Row[], pick: (r: Row) => number) {
  let pay = 0;
  let earn = 0;
  let unknown = 0;
  for (const r of rows) {
    const m = r.members.find((x) => x.wc_product_id === pick(r));
    if (!m) continue;
    pay += Number(m.list_price) || 0;
    const e = earnings(m);
    if (e === null) unknown++; else earn += e;
  }
  return { pay, earn, unknown };
}

/** A way to pick in every pair shown: a keep rule (price, cost, gross profit), or one distributor's listing (null: the pair has none). */
interface Choice { key: string; label: string; pickFor: (r: Row) => number | null }

function choicesFor(rows: Row[]): Choice[] {
  const suppliers = Object.keys(SUPPLIER_LABELS).filter((s) => rows.some((r) => r.members.some((m) => m.supplier === s)));
  return [
    ...KEEP_RULES.map((k) => ({ key: k.value, label: k.label, pickFor: (r: Row) => preselectCanonical(r, k.value) })),
    ...suppliers.map((s) => ({ key: s, label: `The ${SUPPLIER_LABELS[s]} listing`, pickFor: (r: Row) => r.members.find((m) => m.supplier === s)?.wc_product_id ?? null })),
  ];
}

function ReviewTable({ rows, rule, prefs, busy, brand, brands, brandName, onBrand, onBrandPick, onOpenRow, onBack, onSettle }: {
  rows: Row[]; rule: KeepRule; prefs: BrandPicks; busy: boolean; brand: string; brands: [string, string][]; brandName: string;
  onBrand: (brand: string) => void; onBrandPick: (pick: string) => void; onOpenRow: (key: string) => void; onBack: () => void; onSettle: (items: SettleItem[], from: Row[]) => void;
}) {
  const two = useMemo(() => rows.filter(twoPrices), [rows]);
  const same = useMemo(() => rows.filter((r) => !twoPrices(r)), [rows]);
  const [which, setWhich] = useState<"two" | "same">(two.length ? "two" : "same");
  // Another brand, or a settle that empties one side, may leave pairs only at one price or only at two: show the side that has some.
  useEffect(() => { setWhich((w) => (w === "two" ? (two.length || !same.length ? w : "same") : (same.length || !two.length ? w : "two"))); }, [brand, two.length, same.length]);
  const shown = which === "two" ? two : same;
  const [picks, setPicks] = useState<Record<string, number>>({});
  const defaults = useMemo(() => new Map(shown.map((r) => [r.group_key, defaultPick(r, rule, prefs).id])), [shown, rule, prefs]);
  const pickOf = (r: Row) => picks[r.group_key] ?? defaults.get(r.group_key) ?? defaultPick(r, rule, prefs).id;
  const [applied, setApplied] = useState<string | null>(null);
  const [ticked, setTicked] = useState<Set<string>>(() => new Set());
  const [armed, setArmed] = useState(false);
  const [sort, setSort] = useState<{ col: ReviewCol; desc: boolean } | null>(null);
  const sortBy = (col: ReviewCol) => setSort((s) => (!s || s.col !== col ? { col, desc: col === "gap" } : s.desc === (col === "gap") ? { col, desc: !s.desc } : null));
  const priceAt = (r: Row, i: number) => Number(r.members[i]?.list_price) || 0;
  const sorted = useMemo(() => {
    if (!sort) return shown;
    const dir = sort.desc ? -1 : 1;
    const key = (r: Row): number | string => sort.col === "name" ? r.name.toLowerCase() : sort.col === "a" ? priceAt(r, 0) : sort.col === "b" ? priceAt(r, 1)
      : sort.col === "gap" ? r.price_spread : earnings(r.members.find((m) => m.wc_product_id === pickOf(r))!) ?? -Infinity;
    return [...shown].sort((x, y) => { const a = key(x); const b = key(y); return a < b ? -dir : a > b ? dir : 0; });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [shown, sort, picks, rule, prefs]);
  const tableRef = useRef<HTMLTableElement>(null);
  useColumnResize(tableRef, sorted.length > 0);
  const live = shown.filter((r) => ticked.has(r.group_key));
  const allTicked = shown.length > 0 && live.length === shown.length;
  const tick = (key: string, on: boolean) => { setArmed(false); setTicked((s) => { const n = new Set(s); if (on) n.add(key); else n.delete(key); return n; }); };
  const tickAll = (on: boolean) => { setArmed(false); setTicked(on ? new Set(shown.map((r) => r.group_key)) : new Set()); };
  const pickOne = (key: string, id: number) => { setArmed(false); setApplied(null); setPicks((p) => ({ ...p, [key]: id })); };
  const apply = (c: Choice) => {
    setArmed(false);
    setApplied(c.key);
    setPicks((p) => {
      const n = { ...p };
      for (const r of shown) { const id = c.pickFor(r); if (id) n[r.group_key] = id; }
      return n;
    });
  };
  const showWhich = (w: "two" | "same") => { setWhich(w); setArmed(false); setApplied(null); };
  const settleTicked = () => {
    if (!live.length) return;
    if (!armed) { setArmed(true); return; }
    setArmed(false);
    onSettle(live.map((r) => { const kept = pickOf(r); return { verdict: "one", ids: ids(r), kept, hidden: ids(r).filter((id) => id !== kept), keys: keysOf(r), merge: mergeOf(r), bulk: true }; }), live);
    setTicked(new Set());
  };
  const listing = (r: Row, i: number) => {
    const m = r.members[i]!;
    const e = earnings(m);
    return (
      <>
        <div><span className="mmi-wb-du-amount">{priceFacts(m).amount}</span> <a href={editUrl(m.wc_product_id)} target="_blank" rel="noopener noreferrer">#{m.wc_product_id}</a> {supplierName(m)}</div>
        <div className="mmi-wb-du-sub">{Number(m.dealer_price) > 0 ? `cost ${formatPrice(m.dealer_price)}` : "cost unknown"}{e !== null ? `, gross profit ${formatPrice(e)}` : ""}</div>
      </>
    );
  };
  const choices = useMemo(() => choicesFor(shown), [shown]);
  const brandOwn = brandName ? prefs[brandKey(brandName)] ?? "" : "";
  const defaultKey = brandOwn || rule;
  const mine = totalsOf(shown, pickOf);
  const brandOptions = brand && !brands.some(([k]) => k === brand) ? [[brand, brandName] as [string, string], ...brands] : brands;
  return (
    <div className="mmi-wb-du-review" id="mmi-wb-du-review">
      <div className="mmi-wb-split-head">
        <div className="mmi-wb-split-title">
          <h4>On sale twice: review and settle{brandName ? `, ${brandName}` : ""}</h4>
          <p className="description">Each pair is on sale twice right now. Choose a brand, pick the listing customers see in every pair at once (by price, gross profit or distributor) or pair by pair, then tick the pairs that are one product and settle them together. A product's name opens it on its own, side by side.</p>
        </div>
        <button type="button" className="button" id="mmi-wb-du-review-back" onClick={onBack}><Dashicon name="arrow-left-alt2" /> Back to the list</button>
      </div>
      <div className="mmi-wb-du-review-bar">
        <select id="mmi-wb-du-review-brand" className="mmi-term-select" aria-label="Brand" value={brand} onChange={(e) => { setArmed(false); setApplied(null); onBrand(e.target.value); }}>
          <option value="">Every brand ({brands.length})</option>
          {brandOptions.map(([k, name]) => <option key={k} value={k}>{decode(name)}</option>)}
        </select>
        <div className="mmi-wb-du-segment" role="group" aria-label="Which pairs">
          <button type="button" className={`button${which === "two" ? " is-active" : ""}`} aria-pressed={which === "two"} data-which="two" onClick={() => showWhich("two")}>At two prices <span className="mmi-pill-count">{two.length}</span></button>
          <button type="button" className={`button${which === "same" ? " is-active" : ""}`} aria-pressed={which === "same"} data-which="same" onClick={() => showWhich("same")}>Same price <span className="mmi-pill-count">{same.length}</span></button>
        </div>
      </div>
      {shown.length > 0 && (
        <div className="mmi-wb-du-rules" aria-label="Pick in every pair shown">
          <p className="mmi-wb-du-rules-head">One sale of each of these {plural(shown.length, "product")}, picked each way. “Pick in…” sets the listing customers see in every pair shown; nothing changes until ticked pairs are settled.</p>
          {choices.map((c) => {
            const covered = shown.filter((r) => c.pickFor(r)).length;
            const t = totalsOf(shown, (r) => c.pickFor(r) ?? pickOf(r));
            return (
              <div key={c.key} className={`mmi-wb-du-rule-card${c.key === defaultKey ? " is-default" : ""}${applied === c.key ? " is-applied" : ""}`} data-rule={c.key}>
                <strong>{c.label}</strong>
                {c.key === defaultKey && <span className="mmi-badge success inline">{brandOwn ? `${brandName}'s default` : "Your default"}</span>}
                <span>Customers pay {formatPrice(t.pay)}</span>
                <span>Gross profit {formatPrice(t.earn)}{t.unknown ? ` (${t.unknown} without a cost)` : ""}</span>
                {covered < shown.length && <span className="mmi-wb-du-sub">{covered ? `In ${covered} of ${shown.length} pairs; the rest keep their pick` : "No pair shown has one"}</span>}
                <button type="button" className={`button button-small${applied === c.key ? " is-active" : ""}`} data-apply={c.key} disabled={!covered} onClick={() => apply(c)}>
                  {applied === c.key ? <><Dashicon name="yes" /> Picked in {plural(covered, "pair")}</> : `Pick in ${plural(covered, "pair")}`}
                </button>
              </div>
            );
          })}
          <p className="description">
            Your picks below: customers pay {formatPrice(mine.pay)}, gross profit {formatPrice(mine.earn)}.{" "}
            {which === "same" ? "Same price on both: customers pay the same either way, and the listing that costs least earns the most gross profit. " : ""}
            Pairs not picked by hand follow {brandOwn ? `${brandName}'s own default` : "the default in the section's header"}.
          </p>
          {brandName && applied && applied !== brandOwn && (
            <p className="mmi-wb-du-brand-default">
              <button type="button" className="button button-small" id="mmi-wb-du-brand-default" disabled={busy} onClick={() => onBrandPick(applied)}>
                <Dashicon name="admin-generic" /> Open new {brandName} groups this way too
              </button>
              <span className="description">Makes {pickLabel(applied)} {brandName}'s default; nothing settled changes.</span>
            </p>
          )}
        </div>
      )}
      <div className="mmi-table-scroll-wrapper mmi-wb-du-review-scroll">
        <table ref={tableRef} className="wp-list-table widefat striped mmi-wb-pr-table" id="mmi-wb-du-review-table">
          <thead>
            <tr>
              <td className="check-column"><input type="checkbox" aria-label="Tick every pair shown" checked={allTicked} onChange={(e) => tickAll(e.target.checked)} /></td>
              <SortTh col="name" label="Product" active={sort?.col === "name"} desc={!!sort?.desc} onSort={sortBy} />
              <SortTh col="a" label="Listing A" active={sort?.col === "a"} desc={!!sort?.desc} onSort={sortBy} />
              <SortTh col="b" label="Listing B" active={sort?.col === "b"} desc={!!sort?.desc} onSort={sortBy} />
              <SortTh col="gap" label="Gap" title="How far apart the two prices are" active={sort?.col === "gap"} desc={!!sort?.desc} onSort={sortBy} />
              <SortTh col="keep" label="Customers see" title="Sorts by the gross profit of a sale of the picked listing" active={sort?.col === "keep"} desc={!!sort?.desc} onSort={sortBy} />
            </tr>
          </thead>
          <tbody>
            {!sorted.length && <tr><td colSpan={6} className="mmi-wb-empty-cell">Nothing here.</td></tr>}
            {sorted.map((r) => {
              const kept = pickOf(r);
              const m = r.members.find((x) => x.wc_product_id === kept);
              return (
                <tr key={r.group_key} data-key={r.group_key}>
                  <th scope="row" className="check-column"><input type="checkbox" aria-label={`Tick ${decode(r.name)}`} checked={ticked.has(r.group_key)} onChange={(e) => tick(r.group_key, e.target.checked)} /></th>
                  <td><button type="button" className="button-link mmi-wb-split-name" onClick={() => onOpenRow(r.group_key)}>{decode(r.name)}</button><div className="mmi-wb-split-meta">{r.brand && decode(r.brand)}</div></td>
                  <td>{listing(r, 0)}</td>
                  <td>{listing(r, 1)}</td>
                  <td className="mmi-wb-du-gap">{r.price_spread > 0 ? formatPrice(r.price_spread) : "—"}</td>
                  <td>
                    <div className="mmi-wb-du-pickbtns" role="radiogroup" aria-label={`Customers see, ${decode(r.name)}`}>
                      {r.members.map((x) => (
                        <button key={x.wc_product_id} type="button" role="radio" aria-checked={x.wc_product_id === kept} data-pick={x.wc_product_id}
                          className={`button button-small${x.wc_product_id === kept ? " is-active" : ""}`} title={supplierName(x)}
                          onClick={() => pickOne(r.group_key, x.wc_product_id)}>#{x.wc_product_id}</button>
                      ))}
                    </div>
                    {m && <div className="mmi-wb-du-sub">{supplierName(m)}, customers pay {priceFacts(m).amount}</div>}
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
      <div className="mmi-wb-du-ruling">
        <p className="description">The listing not picked goes out of stock and off the shop search right away. A pair whose picked listing went out of stock since the scan is skipped and stays to decide.</p>
        <div className="mmi-wb-du-actions">
          <button type="button" className={`button button-primary${armed ? " is-armed" : ""}`} id="mmi-wb-du-settle-ticked" disabled={busy || !live.length} onClick={settleTicked}>
            <Dashicon name="yes-alt" /> {armed ? `Click again: settle ${plural(live.length, "pair")} as one product` : live.length ? `Settle ${plural(live.length, "ticked pair")}` : "Tick the pairs to settle"}
          </button>
        </div>
      </div>
    </div>
  );
}

/* ── Shared keys ──────────────────────────────────────────────────────────── */

/** Products sharing one supplier tracking key: keep one live, the others go out of stock and hidden. */
function CollisionPanel({ c, busy, onKeep }: { c: Collision; busy: boolean; onKeep: (id: number) => void }) {
  const [armed, setArmed] = useState<number | null>(null);
  return (
    <div className="mmi-wb-du-review" data-collision={collisionKey(c)}>
      <div className="mmi-wb-split-head">
        <div className="mmi-wb-split-title">
          <h4><code>{c.value}</code></h4>
          <p className="description">{c.supplier} tracking key · {plural(c.members.length, "product")}. Only one of them gets the feed's price and stock; the other stops updating.</p>
        </div>
      </div>
      <ul className="mmi-wb-du-collision-list">
        {c.members.map((m) => {
          const kept = c.resolved && c.canonical_id === m.product_id;
          const others = c.members.filter((x) => x.product_id !== m.product_id);
          const reverb = others.filter((x) => x.reverb_sync).length;
          return (
            <li key={m.product_id} className={`mmi-wb-du-collision${kept ? " is-canonical" : ""}`} data-product={m.product_id}>
              <div>
                <a href={m.product_url} target="_blank" rel="noopener noreferrer"><strong>{m.product_name || "(untitled)"}</strong></a> <span className="description">#{m.product_id}</span>
                <div className="description">SKU {m.sku || "—"} · ${m.regular_price || "0"} · {m.stock_status || "—"}{m.post_status !== "publish" ? ` · ${m.post_status}` : ""}</div>
                {m.reverb_sync && <span className="mmi-badge warning inline" title={`Synced to its own Reverb listing (#${m.reverb_listing_id})`}>Reverb-synced</span>}
              </div>
              <div className="mmi-wb-du-controls">
                {kept ? <span className="mmi-badge success inline">✓ Kept</span>
                  : c.resolved ? <span className="description">Held out of stock, hidden</span>
                  : (
                    <button type="button" className={`button button-small${m.is_recommended ? " button-primary" : ""}${armed === m.product_id ? " is-armed" : ""}`} disabled={busy}
                      data-keep={m.product_id} title={m.is_recommended ? "The one every import already resolves to" : undefined}
                      onClick={() => { if (armed !== m.product_id) { setArmed(m.product_id); return; } setArmed(null); onKeep(m.product_id); }}>
                      {armed === m.product_id
                        ? `Click again: keep #${m.product_id}, hide ${others.map((x) => `#${x.product_id}`).join(", ")}${reverb ? ` (${reverb} Reverb listing${reverb === 1 ? "" : "s"} unpublished)` : ""}`
                        : `Keep this one${m.is_recommended ? " (recommended)" : ""}`}
                    </button>
                  )}
              </div>
            </li>
          );
        })}
      </ul>
    </div>
  );
}
