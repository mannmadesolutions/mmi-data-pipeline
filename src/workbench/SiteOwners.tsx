/**
 * Whose site an open site is (Makers, listed by site; owner 2026-12-21: a brand saved with the wrong website could be put
 * right only on its own screen). The brands that list it, then the brands whose products' pages are here without it
 * being listed, each with the two ways to put that right: make it the brand website, or list it as one more of the brand's
 * sites. Any other brand is found by name. The Chrome extension's panel offers the same on the site itself.
 */
import { useId, useState } from "react";
import { hostOf, isListed, isWebsite, rolesBody, unlistedBrands, websiteUnused, type Brand } from "./brandsApi";
import { msg, type Notice } from "./pageRows";
import { rest, type TitleRulesConfig } from "./titleRulesApi";

/** Brands offered at once; a distributor's site may hold many brands' pages. */
const SHOWN = 5;

export function SiteOwners({ cfg, host, brands, onBrand, onOpen }: {
  cfg: TitleRulesConfig; host: string; brands: Brand[]; onBrand: (b: Brand) => void;
  /** Open a brand on this site's map, or on its Sites tab. */
  onOpen: (id: number, tab: "map" | "sites") => void;
}) {
  const [busy, setBusy] = useState(false);
  const [said, setSaid] = useState<Notice | null>(null);
  const [finding, setFinding] = useState(false);
  const [name, setName] = useState("");
  const names = useId();
  const own = brands.filter((b) => isListed(b, host));
  const unlisted = unlistedBrands(brands, host);
  const picked = brands.find((b) => b.name.toLowerCase() === name.trim().toLowerCase()) ?? null;

  const save = async (b: Brand, body: Record<string, unknown>, done: string) => {
    setBusy(true);
    setSaid(null);
    try {
      const d = await rest<{ brand: Brand }>(cfg, "POST", `brand-sites/${b.id}`, body);
      onBrand(d.brand);
      setSaid({ text: done, kind: "ok" });
      setFinding(false);
      setName("");
    } catch (e) { setSaid({ text: msg(e), kind: "error" }); } finally { setBusy(false); }
  };
  const fixes = (b: Brand, lead: boolean) => (
    <span className="mmi-wb-mk-fixes">
      {!isWebsite(b, host) && (
        <button type="button" className={`button button-small${lead ? " button-primary" : ""}`} data-fix="main" disabled={busy}
          onClick={() => void save(b, { main: host }, `${host} is ${b.name}'s brand website now.`)}>Make it the brand website</button>
      )}
      {!isListed(b, host) && (
        <button type="button" className="button button-small" data-fix="add" disabled={busy}
          onClick={() => void save(b, rolesBody(host, "official"), `${host} is listed as one of ${b.name}'s sites.`)}>Add it as another of its sites</button>
      )}
    </span>
  );
  const website = (b: Brand) => (b.website ? <>its brand website is saved as {hostOf(b.website)}</> : <>it has no brand website saved</>);

  return (
    <div className="mmi-wb-mk-whose" id="mmi-wb-mk-whose">
      <p className="description mmi-wb-mk-owners" id="mmi-wb-mk-owners">
        {own.length
          ? <>The maker's site of {own.map((b, i) => <span key={b.id}>{i ? ", " : ""}<button type="button" className="button-link" data-owner={b.id} title={`Open ${b.name} on this site's map`} onClick={() => onOpen(b.id, "map")}>{b.name}</button></span>)}.</>
          : "No brand has this saved as its maker's site."}
      </p>
      {own.filter((b) => !isWebsite(b, host)).map((b) => (
        <p key={b.id} className="description mmi-wb-mk-owner-line" data-listed={b.id}>One of {b.name}'s sites; {website(b)}. {fixes(b, false)}</p>
      ))}
      {unlisted.slice(0, SHOWN).map(({ brand: b, n }) => (
        <div key={b.id} className={`notice ${websiteUnused(b) ? "notice-warning" : "notice-info"} inline mmi-wb-mk-unlisted`} data-unlisted={b.id}>
          <p>{n === 1 ? `1 of ${b.name}'s products has its page here` : `${n} of ${b.name}'s products have their pages here`}, but {website(b)}. {fixes(b, websiteUnused(b))}</p>
        </div>
      ))}
      {unlisted.length > SHOWN && <p className="description">And {unlisted.length - SHOWN} more brands with products here.</p>}
      {said && <div className={`notice notice-${said.kind === "error" ? "error" : "success"} inline`} role="status" id="mmi-wb-mk-whose-said"><p>{said.text}</p></div>}
      <p className="mmi-wb-mk-owner-line">
        {own.length === 1 && <button type="button" className="button-link" data-manage={own[0]!.id} onClick={() => onOpen(own[0]!.id, "sites")}>Change {own[0]!.name}'s website and sites</button>}
        <button type="button" className="button-link" id="mmi-wb-mk-other" aria-expanded={finding} onClick={() => setFinding(!finding)}>{own.length || unlisted.length ? "Set it for another brand" : "Set whose site it is"}</button>
      </p>
      {finding && (
        <p className="mmi-wb-mk-owner-line">
          <input type="search" id="mmi-wb-mk-brand" aria-label="Which brand's site is this?" placeholder="Brand name" list={names} value={name} onChange={(e) => setName(e.target.value)} />
          <datalist id={names}>{brands.map((b) => <option key={b.id} value={b.name} />)}</datalist>
          {picked && (isWebsite(picked, host) ? <span className="description">It is already {picked.name}'s brand website.</span> : <>{fixes(picked, false)} <span className="description">Now {website(picked)}.</span></>)}
        </p>
      )}
    </div>
  );
}
