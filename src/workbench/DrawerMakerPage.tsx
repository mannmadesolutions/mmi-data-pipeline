/**
 * The product drawer's Maker page part (owner 2026-11-30, on a product with no picture: "launch from here to either the
 * vendor URL (and be able to set it if it isn't) and/or go to the vendor product page so the user can set up a map for
 * all product layouts for this vendor layout").
 *
 * With a page: it opens in the MannMade extension with its panel (openPick with no part), where the product's pictures
 * are picked and the Layout switch maps every page laid out like it; without the extension the page opens in a plain
 * tab. Without one: paste the page (POST urls/{id}/set, the route Maker pages uses, which reads it at once), or look on
 * the brand's maker site in the extension's site overview. Owner 2026-12-14 (Plugin Station's editions all have
 * pluginstation.app's home page): the brand's other products with no page are listed under the field, and the ticked
 * ones get the same page (POST urls/set-many). A page just set is followed as it is read, part by part (ReadTracker).
 */
import { forwardRef, useEffect, useState } from "react";
import { ApiError } from "./api";
import { openPick, openSite, watchExtension } from "./extension";
import { rest, type TitleRulesConfig } from "./titleRulesApi";
import { BusyButton, Dashicon } from "./ui";
import { ReadTracker } from "./ReadTracker";
import type { MakerPageInfo } from "./waitingApi";

const MESSAGES = {
  saved: "Maker page saved. What its page gives shows below as it is read.",
  panel: "With the MannMade extension connected, its panel opens there: pick this product's pictures, or switch it to Layout to map every page laid out like this one.",
  none: "Marked as having no maker page. Saving one here undoes that.",
  noSite: "No maker site is known for its brand.",
  savedMany: "Maker page saved for %n products. They are read now, and the picture runner then tries their pictures.",
  notSaved: "The maker page wasn't saved.",
  othersHead: "The same page for other products",
  othersHelp: "Some makers keep several products on one page (every edition of a product, or a whole site on its home page). Tick the ones this page is also for.",
};

const msg = (e: unknown) => (e instanceof ApiError ? e.message : e instanceof Error ? e.message : String(e));

/** The page without its scheme or "www.", for the link text. */
const shortUrl = (url: string) => url.replace(/^https?:\/\/(www\.)?/, "");

export const DrawerMakerPage = forwardRef<HTMLInputElement, {
  cfg: TitleRulesConfig;
  productId: number;
  page: MakerPageInfo;
  onSaved: (text: string) => void;
  /** Its page has been read: the product has changed. */
  onRead: () => void;
}>(function DrawerMakerPage({ cfg, productId, page, onSaved, onRead }, inputRef) {
  const [editing, setEditing] = useState(!page.url);
  const [url, setUrl] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [also, setAlso] = useState<Set<number>>(new Set());
  const others = page.url ? [] : page.others ?? [];
  useEffect(watchExtension, []);
  useEffect(() => { setEditing(!page.url); setUrl(""); setError(""); setAlso(new Set()); }, [productId, page.url]);

  const tick = (id: number, on: boolean) => setAlso((set) => {
    const next = new Set(set);
    if (on) next.add(id); else next.delete(id);
    return next;
  });

  const save = async () => {
    if (!url.trim()) return;
    setBusy(true);
    setError("");
    try {
      if (also.size) {
        const ids = [productId, ...others.filter((o) => also.has(o.id)).map((o) => o.id)];
        const res = await rest<{ done: number[]; errors: Record<string, string> }>(cfg, "POST", "urls/set-many", { items: ids.map((id) => ({ id, url: url.trim() })) });
        const failed = Object.values(res.errors ?? {});
        if (!res.done.includes(productId)) throw new Error(res.errors?.[productId] ?? failed[0] ?? MESSAGES.notSaved);
        onSaved([MESSAGES.savedMany.replace("%n", String(res.done.length)), ...new Set(failed)].join(" "));
      } else {
        await rest(cfg, "POST", `urls/${productId}/set`, { url: url.trim() });
        onSaved(MESSAGES.saved);
      }
    } catch (e) { setError(msg(e)); } finally { setBusy(false); }
  };

  return (
    <div className="mmi-wb-dr-maker">
      {page.url && (
        <>
          <div className="mmi-wb-dr-maker-now">
            <a href={page.url} target="_blank" rel="noreferrer">{shortUrl(page.url)}</a>
            <span className={`mmi-badge ${page.verified ? "success" : ""}`}>{page.verified ? "Confirmed" : "Not confirmed"}</span>
          </div>
          <div className="mmi-wb-dr-actions">
            <button type="button" className="button button-primary" data-maker-open={page.url} onClick={() => openPick(page.url, "")}>Open in the MannMade extension ↗</button>
            <button type="button" className="button-link" aria-expanded={editing} onClick={() => setEditing(!editing)}>Change</button>
          </div>
          {page.reading && <ReadTracker key={`${productId}|${page.url}`} cfg={cfg} productId={productId} start={page.reading} onRead={onRead} />}
          <p className="description">{MESSAGES.panel}</p>
        </>
      )}
      {!page.url && page.none && <p className="description">{MESSAGES.none}</p>}
      {editing && (
        <div className="mmi-wb-dr-edit">
          <label className="screen-reader-text" htmlFor="mmi-wb-dr-maker-url">The maker's page for this product</label>
          <input type="url" id="mmi-wb-dr-maker-url" ref={inputRef} value={url} placeholder="https://… the maker's page for this product"
            onChange={(e) => setUrl(e.target.value)}
            onKeyDown={(e) => { if (e.key === "Enter") { e.preventDefault(); void save(); } if (e.key === "Escape" && page.url) { e.stopPropagation(); setEditing(false); } }} />
          <BusyButton className="button button-primary" busy={busy} icon="saved" label="Save" busyLabel="Saving…" disabled={!url.trim()} onClick={() => void save()} />
          {!page.url && (page.site
            ? <button type="button" className="button" data-maker-site={page.site} onClick={() => openSite(page.site)}><Dashicon name="search" /> Look on {page.site} ↗</button>
            : <span className="description">{MESSAGES.noSite}</span>)}
        </div>
      )}
      {editing && others.length > 0 && (
        <fieldset className="mmi-wb-dr-others">
          <legend>{MESSAGES.othersHead}</legend>
          <p className="description">{MESSAGES.othersHelp}</p>
          {others.map((o) => (
            <label key={o.id}>
              <input type="checkbox" checked={also.has(o.id)} onChange={(e) => tick(o.id, e.target.checked)} />
              <span>{o.title} <span className="description">#{o.id}</span></span>
            </label>
          ))}
        </fieldset>
      )}
      {error && <div className="notice notice-error inline"><p>{error}</p></div>}
    </div>
  );
});
