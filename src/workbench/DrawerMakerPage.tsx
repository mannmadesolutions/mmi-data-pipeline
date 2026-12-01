/**
 * The product drawer's Maker page part (owner 2026-11-30, on a product with no picture: "launch from here to either the
 * vendor URL (and be able to set it if it isn't) and/or go to the vendor product page so the user can set up a map for
 * all product layouts for this vendor layout").
 *
 * With a page: it opens in the MannMade extension with its panel (openPick with no part), where the product's pictures
 * are picked and the Layout switch maps every page laid out like it; without the extension the page opens in a plain
 * tab. Without one: paste the page (POST urls/{id}/set, the route Maker pages uses, which reads it at once), or look on
 * the brand's maker site in the extension's site overview.
 */
import { forwardRef, useEffect, useState } from "react";
import { ApiError } from "./api";
import { openPick, openSite, watchExtension } from "./extension";
import { rest, type TitleRulesConfig } from "./titleRulesApi";
import { BusyButton, Dashicon } from "./ui";
import type { MakerPageInfo } from "./waitingApi";

const MESSAGES = {
  saved: "Maker page saved. It is read now, and the picture runner then tries its pictures.",
  panel: "With the MannMade extension connected, its panel opens there: pick this product's pictures, or switch it to Layout to map every page laid out like this one.",
  none: "Marked as having no maker page. Saving one here undoes that.",
  noSite: "No maker site is known for its brand.",
};

const msg = (e: unknown) => (e instanceof ApiError ? e.message : e instanceof Error ? e.message : String(e));

/** The page without its scheme or "www.", for the link text. */
const shortUrl = (url: string) => url.replace(/^https?:\/\/(www\.)?/, "");

export const DrawerMakerPage = forwardRef<HTMLInputElement, {
  cfg: TitleRulesConfig;
  productId: number;
  page: MakerPageInfo;
  onSaved: (text: string) => void;
}>(function DrawerMakerPage({ cfg, productId, page, onSaved }, inputRef) {
  const [editing, setEditing] = useState(!page.url);
  const [url, setUrl] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  useEffect(watchExtension, []);
  useEffect(() => { setEditing(!page.url); setUrl(""); setError(""); }, [productId, page.url]);

  const save = async () => {
    if (!url.trim()) return;
    setBusy(true);
    setError("");
    try {
      await rest(cfg, "POST", `urls/${productId}/set`, { url: url.trim() });
      onSaved(MESSAGES.saved);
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
      {error && <div className="notice notice-error inline"><p>{error}</p></div>}
    </div>
  );
});
