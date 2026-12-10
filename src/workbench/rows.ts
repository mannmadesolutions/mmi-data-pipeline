/**
 * Rows per page for the Workbench's paged tables (Needs a decision: All waiting and the alert pills, Title proposals,
 * Descriptions, Pictures to pick, Maker pages). Owner 2026-12-10: every one lets the person choose, up to 500. The
 * choice is kept per table in this browser, so each opens at the size it was left at.
 *
 * The writers' batch sizes are separate (Settings under each queue): showing more rows never writes more at once.
 */

export const ROW_OPTIONS = [25, 50, 100, 200, 500] as const;
const KEY = "mmi_wb_rows";

/** A size from the list, or the table's own default. */
export function clampRows(n: unknown, fallback: number): number {
  const v = Number(n);
  return (ROW_OPTIONS as readonly number[]).includes(v) ? v : fallback;
}

/** The size this table was left at in this browser. */
export function readRows(table: string, fallback: number): number {
  try {
    return clampRows(JSON.parse(window.localStorage.getItem(KEY) ?? "{}")[table], fallback);
  } catch {
    return fallback;
  }
}

export function saveRows(table: string, n: number): void {
  try {
    const all = JSON.parse(window.localStorage.getItem(KEY) ?? "{}");
    window.localStorage.setItem(KEY, JSON.stringify({ ...all, [table]: n }));
  } catch { /* private browsing: the choice lasts this visit */ }
}

/** The page that still shows the first row on screen once the size changes from `from` to `to`. */
export function pageFor(page: number, from: number, to: number): number {
  return Math.floor(((Math.max(1, page) - 1) * from) / to) + 1;
}
