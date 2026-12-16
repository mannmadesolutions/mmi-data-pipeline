/**
 * Small building blocks rendered with the suite's shared classes
 * (mmi-suite-common.css): page sections, spinner buttons, multi-select
 * filters, the shared pager, and Island, which hosts server-rendered jQuery
 * markup inside the React tree.
 */
import { useContext, useEffect, useLayoutEffect, useRef, useState, type ButtonHTMLAttributes, type CSSProperties, type KeyboardEvent as ReactKeyboardEvent, type ReactNode, type RefObject } from "react";
import { page } from "./globals";
import { SectionEmbedContext } from "./nav";
import { ROW_OPTIONS } from "./rows";
import type { Thumb } from "./waitingApi";

export const Dashicon = ({ name }: { name: string }) => <span className={`dashicons dashicons-${name}`} aria-hidden="true" />;

/**
 * A button whose idle and busy states have the same structure (icon + label),
 * so toggling never changes its height (AGENTS.md → Button Loading).
 */
export function BusyButton({ busy, icon, label, busyLabel, className = "button", ...rest }:
  { busy: boolean; icon: string; label: string; busyLabel: string } & ButtonHTMLAttributes<HTMLButtonElement>) {
  return (
    <button type="button" {...rest} className={`${className}${busy ? " mmi-is-loading" : ""}`} disabled={rest.disabled || busy}>
      {busy ? <span className="mmi-loading" aria-hidden="true" /> : <Dashicon name={icon} />} {busy ? busyLabel : label}
    </button>
  );
}

/** A page section's header band (the suite's Page Section standard). */
export function Section({ id, icon, title, desc, actions, children }:
  { id: string; icon: string; title: string; desc: string; actions?: ReactNode; children: ReactNode }) {
  // Shown inside another section (a review queue under Needs a decision's pill): no card, no title, the pill names it.
  if (useContext(SectionEmbedContext)) {
    return (
      <div className="mmi-wb-embedded" id={id} aria-label={title}>
        <div className="mmi-wb-embedded-head">
          <p className="description">{desc}</p>
          {actions ? <div className="mmi-wb-section-actions">{actions}</div> : null}
        </div>
        {children}
      </div>
    );
  }
  return (
    <div className="mmi-process-section" id={id}>
      <div className="mmi-section-header">
        <div>
          <h3 className="mmi-process-section-header"><Dashicon name={icon} /> {title}</h3>
          <p className="mmi-process-section-description">{desc}</p>
        </div>
        {actions ? <div className="mmi-wb-section-actions">{actions}</div> : null}
      </div>
      <div className="mmi-section-content">{children}</div>
    </div>
  );
}

/** One choice of a MultiSelect; depth is its level in a tree, listed parent first. */
export interface MultiSelectOption { value: string; label: string; depth?: number }

/** A list longer than this gets a search box. */
const SEARCH_FROM = 8;

/** The choices a search keeps, each with its parents (the shared library's mmi-term-select.js). */
function searched(list: MultiSelectOption[], query: string): MultiSelectOption[] {
  const kept = query.trim() ? page().MMITermSelect?.search(list.map((o) => ({ text: o.label, depth: o.depth ?? 0 })), query) : undefined;
  return kept ? list.filter((_, i) => kept.has(i)) : list;
}

/**
 * The shared .mmi-multiselect checkbox dropdown. The trigger reads the filter
 * name, the one ticked option, or "Name" with a count badge. Choices with a
 * depth (terms) are indented as a tree. Closes on an outside click or Escape.
 */
export function MultiSelect({ id, label, options, checked, onChange, before }: {
  id: string;
  label: string;
  options: Record<string, string> | MultiSelectOption[];
  checked: string[];
  onChange: (next: string[]) => void;
  before?: ReactNode;
}) {
  const [open, setOpen] = useState(false);
  const ref = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (!open) return;
    const onDoc = (e: MouseEvent) => { if (!ref.current?.contains(e.target as Node)) setOpen(false); };
    const onKey = (e: KeyboardEvent) => { if (e.key === "Escape") setOpen(false); };
    document.addEventListener("click", onDoc);
    document.addEventListener("keydown", onKey);
    return () => { document.removeEventListener("click", onDoc); document.removeEventListener("keydown", onKey); };
  }, [open]);

  const [query, setQuery] = useState("");
  const list = Array.isArray(options) ? options : Object.entries(options).map(([value, text]) => ({ value, label: text }) as MultiSelectOption);
  const one = checked.length === 1 ? list.find((o) => o.value === checked[0])?.label : undefined;
  return (
    <div ref={ref} className={`mmi-multiselect mmi-wb-filter${open ? " is-open" : ""}${checked.length ? " has-value" : ""}`} id={id}>
      <button type="button" className="mmi-ms-trigger" aria-expanded={open} aria-haspopup="true" onClick={() => setOpen((o) => !o)}>
        <span className="mmi-ms-label">{one ? `${label}: ${one}` : label}</span>
        <span className="mmi-ms-badge" hidden={checked.length < 2}>{checked.length}</span>
        <span className="mmi-ms-caret" aria-hidden="true">▼</span>
      </button>
      <div className="mmi-ms-menu" hidden={!open}>
        {before}
        {list.length > SEARCH_FROM && <input type="search" className="mmi-ms-search" placeholder="Search…" aria-label={`Search ${label}`} value={query} onChange={(e) => setQuery(e.target.value)} />}
        {searched(list, query).map(({ value, label: text, depth }) => (
          <label key={value} className="mmi-ms-option mmi-ms-option--check" data-depth={depth || undefined} style={depth ? { "--mmi-ms-depth": depth } as CSSProperties : undefined}>
            <input type="checkbox" value={value} checked={checked.includes(value)}
              onChange={(e) => onChange(e.target.checked ? [...checked, value] : checked.filter((v) => v !== value))} />
            {" "}<span className="mmi-ms-opt-label">{text}</span>
          </label>
        ))}
      </div>
    </div>
  );
}

/**
 * A toolbar button that opens a menu below it, in the .mmi-multiselect
 * look. Closes on an outside click, Escape, or when the content calls close().
 */
export function MenuButton({ id, label, count, title, children }: {
  id: string;
  label: string;
  /** Shown as a badge when above 0. */
  count?: number;
  title?: string;
  children: (close: () => void) => ReactNode;
}) {
  const [open, setOpen] = useState(false);
  const ref = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (!open) return;
    const onDoc = (e: MouseEvent) => { if (!ref.current?.contains(e.target as Node)) setOpen(false); };
    const onKey = (e: KeyboardEvent) => { if (e.key === "Escape") setOpen(false); };
    document.addEventListener("click", onDoc);
    document.addEventListener("keydown", onKey);
    return () => { document.removeEventListener("click", onDoc); document.removeEventListener("keydown", onKey); };
  }, [open]);
  return (
    <div ref={ref} className={`mmi-multiselect mmi-wb-filter mmi-wb-menu${open ? " is-open" : ""}${count ? " has-value" : ""}`} id={id}>
      <button type="button" className="mmi-ms-trigger" aria-expanded={open} aria-haspopup="true" title={title} onClick={() => setOpen((o) => !o)}>
        <span className="mmi-ms-label">{label}</span>
        <span className="mmi-ms-badge" hidden={!count}>{count}</span>
        <span className="mmi-ms-caret" aria-hidden="true">▼</span>
      </button>
      <div className="mmi-ms-menu" hidden={!open}>{open ? children(() => setOpen(false)) : null}</div>
    </div>
  );
}

/**
 * Hosts server-rendered markup (by element id) inside the React tree. The
 * node is moved, not copied, so the jQuery component keeps its state and its
 * delegated handlers; on unmount it goes back to its hidden holder.
 */
export function Island({ sourceId, className }: { sourceId: string; className?: string }) {
  const slot = useRef<HTMLDivElement>(null);
  useLayoutEffect(() => {
    const node = document.getElementById(sourceId);
    const home = node?.parentElement;
    if (!node || !home || !slot.current) return;
    slot.current.appendChild(node);
    return () => { home.appendChild(node); };
  }, [sourceId]);
  return <div ref={slot} className={className} />;
}

/**
 * A sortable column heading, the same on every Workbench table: the label,
 * then ↕ (unsorted), ↑ or ↓. Enter and Space sort like a click. The column's
 * key names it for the shared resizer's saved widths too.
 */
export function SortTh<K extends string>({ col, label, title, active, desc, onSort, className }: {
  col: K;
  label: ReactNode;
  title?: string;
  active: boolean;
  desc: boolean;
  onSort: (col: K) => void;
  className?: string;
}) {
  return (
    <th data-col={col} data-resize-col={col} tabIndex={0} title={title}
      className={`mmi-wb-job-sortable${active ? " is-active" : ""}${active && desc ? " is-desc" : ""}${className ? ` ${className}` : ""}`}
      aria-sort={active ? (desc ? "descending" : "ascending") : "none"}
      onClick={() => onSort(col)}
      onKeyDown={(e: ReactKeyboardEvent<HTMLTableCellElement>) => { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); onSort(col); } }}>
      {label} <span className="sort-icon" />
    </th>
  );
}

/**
 * The width a cell needs when its content runs past it, else 0. Measures the
 * content itself, not scrollWidth: a right-aligned number spills to the left,
 * which scrollWidth never counts, and Chromium can report a fixed-layout cell's
 * scrollWidth as its own width. Duplicates' "#" was squeezed to 16px that way
 * under a saved Product width, its count spilling under the price. A heading's
 * resize handle sits out of flow at its edge, so out-of-flow children are skipped.
 */
function overflowNeed(cell: HTMLElement, range: Range): number {
  let left = Infinity;
  let right = -Infinity;
  for (const node of Array.from(cell.childNodes)) {
    if (node instanceof Element ? ["absolute", "fixed"].includes(getComputedStyle(node).position) : !node.textContent?.trim()) continue;
    range.selectNode(node);
    const r = range.getBoundingClientRect();
    if (r.width <= 0) continue;
    left = Math.min(left, r.left);
    right = Math.max(right, r.right);
  }
  if (right <= left) return 0;
  const content = right - left;
  const s = getComputedStyle(cell);
  const pad = parseFloat(s.paddingLeft) + parseFloat(s.paddingRight);
  return content > cell.clientWidth - pad + 0.5 ? Math.ceil(content + pad) + 1 : 0;
}

/**
 * Writes each visible heading's width as its share of the table, so a fixed
 * layout keeps the widths and they still scale when the box narrows (Needs a
 * decision's drawer). Hidden headings keep what they have.
 *
 * A column whose cells can't wrap (a row's buttons) keeps the width its widest
 * cell needs, and the other columns share what is left; otherwise the buttons
 * spill past the table's edge (Chromium sized Standing rules' five buttons
 * 24px short). After a drag, the dragged column (keep) keeps its new width too,
 * and the others share what is left of the box.
 */
function widthsAsShares(table: HTMLTableElement, heads: HTMLElement[], widths = heads.map((h) => h.getBoundingClientRect().width), keep?: HTMLElement): number[] | null {
  const sumOf = widths.reduce((a, b) => a + b, 0);
  let total = keep ? (table.parentElement?.clientWidth || sumOf) : sumOf;
  if (total <= 0) return null;
  const rows = Array.from(table.tBodies).flatMap((b) => Array.from(b.rows)).filter((row) => row.cells.length === heads.length).slice(0, 100); // not a lane heading or notice spanning the table
  const need = heads.map(() => 0);
  const fixed = heads.map(() => false);
  const range = document.createRange(); // one for every cell: overflowNeed only reads through it
  let px = widths;
  let sum = sumOf;
  // A column that fit before the others made room can overflow once it is scaled down; the next pass keeps it too,
  // and so on until no cell overflows (each pass keeps at least one more column, so it ends). Titles' row buttons
  // fit the first two passes and were squeezed past the table's edge by the second's scaling.
  // Later passes start from the widths the shares gave: saved widths wider than the box widen the table (WebKit) until they are shares.
  for (let pass = 0; pass <= heads.length; pass++) {
    let over = false;
    for (const cells of [heads, ...rows.map((row) => Array.from(row.cells))]) {
      cells.forEach((c, i) => { const n = overflowNeed(c, range); if (n > 0) over = true; need[i] = Math.max(need[i]!, n); });
    }
    if (pass > 1 && !over) break;
    if (pass) {
      const shown = table.getBoundingClientRect().width;
      widths = px.map((x) => (x / sum) * shown);
      total = shown;
    }
    heads.forEach((h, i) => { if (h === keep) need[i] = Math.max(need[i]!, widths[i]!); });
    const before = fixed.filter(Boolean).length;
    widths.forEach((w, i) => { fixed[i] = fixed[i] || need[i]! > w || heads[i] === keep; });
    if (pass > 1 && fixed.filter(Boolean).length === before) break; // only a cell of a kept column overflowed (rounding): the shares wouldn't change
    const kept = widths.reduce((s, _w, i) => s + (fixed[i] ? need[i]! : 0), 0);
    const rest = widths.reduce((s, w, i) => s + (fixed[i] ? 0 : w), 0);
    const scale = kept < total && rest > 0 ? (total - kept) / rest : 1;
    px = widths.map((w, i) => (fixed[i] && kept < total ? need[i]! : w * scale));
    sum = px.reduce((a, b) => a + b, 0);
    // Border-box widths: Chromium adds a content-box cell's padding on top of a percentage and WebKit
    // doesn't, so only border-box reads the same in both. It is also what the resizer measures and saves (outerWidth).
    heads.forEach((h, i) => {
      if (widths[i]! <= 0) return;
      h.style.boxSizing = "border-box";
      h.style.width = `${((px[i]! / sum) * 100).toFixed(3)}%`;
    });
    if (pass && kept >= total) break; // the kept columns fill the box: another pass changes nothing
  }
  return px.map((x, i) => (widths[i]! > 0 ? x / sum : 0));
}

/**
 * Column resizing for a Workbench table, through the shared column-resizer.js
 * (widths kept per column name in this browser). Starts once the table has
 * rows, so the widths it starts from are the ones its content gave it; a saved
 * width wins over those. After a drag the widths become shares of the table
 * again, so the table always fits its box. A table in a hidden section has no
 * widths to start from, so it starts when it is first shown.
 *
 * During a drag the other columns hold their widths in pixels and the table
 * follows the drag: with the others as shares, Chromium gave the space a
 * narrowing column let go straight back to it, so no column could be narrowed.
 *
 * When the box changes width (Needs a decision's drawer opens), the columns
 * take their chosen shares of the new width again, and a column whose cells
 * can't wrap (IDs, row buttons) keeps what they need.
 */
export function useColumnResize(table: RefObject<HTMLTableElement>, ready: boolean): void {
  const started = useRef<HTMLTableElement | null>(null);
  useLayoutEffect(() => {
    const el = table.current;
    const w = page();
    if (!el || !ready || started.current === el || !w.jQuery || !w.MMI_ColumnResizer) return;
    const $ = w.jQuery;
    const resizer = w.MMI_ColumnResizer;
    let base: number[] | null = null; // the chosen shares: from the content, a saved width or the last drag
    let dragging = false;
    const onDown = (e: MouseEvent) => {
      const dragged = (e.target as Element | null)?.closest(".mmi-resize-handle")?.closest("th, td") as HTMLElement | null | undefined;
      if (!dragged) return;
      dragging = true;
      const shown = heads.filter((h) => h.getBoundingClientRect().width > 0);
      shown.forEach((h) => { h.style.width = `${h.getBoundingClientRect().width}px`; });
      // The resizer's own document handlers were bound first, so the dragged width is set when this runs.
      const follow = () => { el.style.width = `${shown.reduce((sum, h) => sum + h.getBoundingClientRect().width, 0)}px`; };
      follow();
      document.addEventListener("mousemove", follow);
      document.addEventListener("mouseup", () => {
        document.removeEventListener("mousemove", follow);
        window.setTimeout(() => {
          const widths = heads.map((h) => h.getBoundingClientRect().width);
          el.style.width = "";
          base = widthsAsShares(el, heads, widths, dragged) ?? base;
          dragging = false;
          // The resizer saved on release, before the other columns made room; save what the table shows now.
          const id = resizer.getTableId?.($(el));
          if (id) resizer.saveColumnWidths?.($(el), `mmi_column_widths_${id}`);
        }, 0);
      }, { once: true });
    };
    const heads = Array.from(el.tHead?.rows[0]?.cells ?? []) as HTMLElement[];
    const start = () => {
      started.current = el;
      widthsAsShares(el, heads);
      el.style.tableLayout = "fixed";
      const $t = $(el);
      const id = resizer.getTableId?.($t);
      if (id) $(document).off(`.mmi-resizer-${id}`);
      resizer.initTable($t);
      base = widthsAsShares(el, heads);
      el.addEventListener("mousedown", onDown);
      const box = el.parentElement;
      if (!box) return;
      let last = box.clientWidth;
      new ResizeObserver(() => {
        const W = box.clientWidth;
        if (dragging || !base || !W || W === last) return;
        last = W;
        const visible = heads.map((h) => h.getBoundingClientRect().width > 0);
        const known = base.filter((f, i) => visible[i] && f > 0);
        const fill = known.length ? known.reduce((a, b) => a + b, 0) / known.length : 1; // a column first seen now
        const f = base.map((x, i) => (visible[i] ? x || fill : 0));
        const sum = f.reduce((a, b) => a + b, 0);
        if (sum > 0) widthsAsShares(el, heads, f.map((x) => (x / sum) * W));
      }).observe(box);
    };
    let shown: ResizeObserver | null = null;
    if (el.getClientRects().length) start();
    else {
      shown = new ResizeObserver(() => { if (el.getClientRects().length) { shown?.disconnect(); start(); } });
      shown.observe(el);
    }
    // The drag and box listeners stay for the table's life: a reload toggles ready, and the table keeps its handles.
    return () => shown?.disconnect();
  }, [table, ready]);
}

/**
 * A paged table's footer: ‹ Previous, the page, Next ›, and Rows per page (25 to 500, rows.ts). Shown once there is
 * more than one page, or more rows than the smallest size, so the size can be raised or lowered.
 */
export function TablePager({ id, page: at, pages, total, perPage, loading, note, onPage, onRows }: {
  id: string; page: number; pages: number; total: number; perPage: number; loading: boolean; note?: string;
  onPage: (p: number) => void; onRows: (n: number) => void;
}) {
  if (pages <= 1 && total <= ROW_OPTIONS[0]) return null;
  const where = [pages > 1 ? `Page ${at} of ${pages}` : "", note ?? ""].filter(Boolean).join(" · ");
  return (
    <div className="mmi-wb-pr-pager" id={id}>
      {pages > 1 && <button type="button" className="button button-small" disabled={at <= 1 || loading} onClick={() => onPage(at - 1)}>‹ Previous</button>}
      {where && <span>{where}</span>}
      {pages > 1 && <button type="button" className="button button-small" disabled={at >= pages || loading} onClick={() => onPage(at + 1)}>Next ›</button>}
      <label className="mmi-pagination-size-label mmi-wb-rows">Rows per page{" "}
        <select className="mmi-pagination-size" value={perPage} disabled={loading} onChange={(e) => onRows(Number(e.target.value))}>
          {ROW_OPTIONS.map((n) => <option key={n} value={n}>{n}</option>)}
        </select>
      </label>
    </div>
  );
}

/** The shared prev/next pager (mmi-pagination.js), kept in step with the search. */
export function Pager({ pages, current, onPage }: { pages: number; current: number; onPage: (p: number) => void }) {
  const box = useRef<HTMLDivElement>(null);
  const pager = useRef<ReturnType<NonNullable<ReturnType<typeof page>["MMIPagination"]>["init"]> | null>(null);
  const onPageRef = useRef(onPage);
  onPageRef.current = onPage;
  useEffect(() => {
    if (!box.current || !page().MMIPagination) return;
    if (!pager.current) {
      pager.current = page().MMIPagination!.init({ container: box.current, totalPages: pages, page: current, onPageChange: (p) => onPageRef.current(p) });
    } else {
      pager.current.setTotalPages(pages);
      pager.current.setPage(current);
    }
  }, [pages, current]);
  return <div ref={box} id="mmi-wb-pager" />;
}

const pics = (n: number) => `${n} picture${n === 1 ? "" : "s"}`;

/** The product's picture at the front of its row. */
export function ProductThumb({ thumb, size = 40 }: { thumb: Thumb | null; size?: number }) {
  if (!thumb) {
    return <span className="mmi-wb-thumb is-none" style={{ width: size, height: size }} title="No picture: the shop shows a placeholder"><Dashicon name="format-image" /></span>;
  }
  const title = thumb.featured
    ? pics(thumb.count)
    : `No featured picture: the shop shows a placeholder. Its gallery has ${pics(thumb.count)}.`;
  return (
    <span className={`mmi-wb-thumb${thumb.featured ? "" : " is-unfeatured"}`} style={{ width: size, height: size }} title={title}>
      <img src={thumb.url} alt="" loading="lazy" width={size} height={size} />
      {thumb.count > 1 && <span className="mmi-wb-thumb-n" aria-label={pics(thumb.count)}>{thumb.count}</span>}
    </span>
  );
}

/* ── Split view (owner 2026-11-14: Site maps, then Brands & sites): the list stays on the left, the open item beside it ── */

/** The open item is kept in the address (wb_site, wb_brand…), so a reload or a shared link opens it. */
export function useAddressParam(name: string, value: string | null, visible: boolean): void {
  useEffect(() => {
    if (!visible) return;
    const u = new URL(window.location.href);
    if (value) u.searchParams.set(name, value);
    else u.searchParams.delete(name);
    if (u.toString() !== window.location.href) window.history.replaceState(window.history.state, "", u.toString());
  }, [name, value, visible]);
}

/**
 * ↑ and ↓ in a split view's list open the row above or below and keep the focus on its button. Rows carry
 * `data-key`; bind the returned handler to the list's tbody.
 */
export function useListKeys(table: RefObject<HTMLTableElement>, keys: string[], open: string | null, onOpen: (key: string) => void) {
  return (e: ReactKeyboardEvent<HTMLTableSectionElement>) => {
    if (e.key !== "ArrowDown" && e.key !== "ArrowUp") return;
    const at = open === null ? -1 : keys.indexOf(open);
    const next = keys[Math.min(keys.length - 1, Math.max(0, at < 0 ? 0 : at + (e.key === "ArrowDown" ? 1 : -1)))];
    if (next === undefined) return;
    e.preventDefault();
    onOpen(next);
    window.requestAnimationFrame(() => {
      const btn = table.current?.querySelector<HTMLButtonElement>(`tr[data-key="${CSS.escape(next)}"] button`);
      btn?.focus();
      btn?.closest("tr")?.scrollIntoView({ block: "nearest" });
    });
  };
}

export interface SplitTab<K extends string> { key: K; label: string; count?: string; dot?: boolean }
/** The open item's tabs: WordPress's nav tabs at a section's size, a count each, a dot on what waits on you. */
export function SplitTabs<K extends string>({ id, label, tabs, active, onTab }: { id: string; label: string; tabs: SplitTab<K>[]; active: K; onTab: (k: K) => void }) {
  return (
    <nav className="nav-tab-wrapper mmi-wb-split-tabs" role="tablist" aria-label={label}>
      {tabs.map((t) => (
        <button key={t.key} type="button" role="tab" id={`${id}-tab-${t.key}`} aria-selected={active === t.key} aria-controls={`${id}-tabpanel`} data-stab={t.key}
          className={`nav-tab${active === t.key ? " nav-tab-active" : ""}`} onClick={() => onTab(t.key)}>
          {t.label}{t.count ? <span className="mmi-pill-count">{t.count}</span> : null}
          {t.dot ? <span className="mmi-wb-split-dot" title="Waits on you" aria-label="waits on you" /> : null}
        </button>
      ))}
    </nav>
  );
}

/* ── One at a time (owner 2026-11-14, Makers step 5): an inspector decided from the keyboard ── */

/**
 * Keys for an inspector: bind the result to its container's onKeyDown. Keys are single letters (and "escape"); a key
 * typed into a text field, a select or with a modifier is left alone, so typing an address never decides anything.
 */
export function deckKeys(handlers: Record<string, () => void>) {
  return (e: ReactKeyboardEvent<HTMLElement>) => {
    if (e.metaKey || e.ctrlKey || e.altKey) return;
    const t = e.target as HTMLElement;
    if (t.closest("input:not([type=checkbox]):not([type=radio]), textarea, select, [contenteditable='true']")) return;
    const h = handlers[e.key === "Escape" ? "escape" : e.key.toLowerCase()];
    if (!h) return;
    e.preventDefault();
    h();
  };
}

/** Press the button an inspector already shows (so a key decides exactly as a click does, armed confirmations included). */
export function press(box: HTMLElement | null, selector: string): boolean {
  const b = box?.querySelector<HTMLButtonElement>(selector);
  if (!b || b.disabled) return false;
  b.click();
  return true;
}

/** The keys an inspector takes, said under it. */
export const KeyHints = ({ keys }: { keys: [string, string][] }) => (
  <p className="description mmi-wb-keys" aria-label="Keyboard">
    {keys.map(([k, what]) => <span key={k}><kbd>{k}</kbd> {what}</span>)}
  </p>
);
