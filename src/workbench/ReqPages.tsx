/**
 * A maker site's system requirements pages (Product Data's ReqPages; owner 2026-12-13): pages that keep some products'
 * requirements apart from their product pages, such as Overloud's TH-U compatibility page, which its rig libraries
 * "for TH-U" share. Each page is for the products whose title has its words, plus products added by hand, less
 * those left out; those products read their requirements there instead of from their own page. The Chrome extension
 * sets the same thing on the page itself. A change waits for Read pages again, like any map change.
 */
import { useCallback, useEffect, useRef, useState } from "react";
import { type ReqPage, type ReqPreview } from "./mapsApi";
import { msg, type Notice } from "./pageRows";
import { rest, type TitleRulesConfig } from "./titleRulesApi";

const enc = encodeURIComponent;
const TYPE_MS = 400; // words and searches are sent after a pause this long (Server Load: debounce ≥ 400 ms)
const SHOWN = 100; // products a page's list shows before "and N more"
const plural = (n: number, one: string, many = `${one}s`) => `${n.toLocaleString("en-US")} ${n === 1 ? one : many}`;
const short = (url: string) => url.replace(/^https?:\/\/(www\.)?/, "");

/** What some words or a search would choose, asked once the typing pauses. */
function usePreview(cfg: TitleRulesConfig, host: string, words: string, q = ""): ReqPreview | null {
  const [seen, setSeen] = useState<ReqPreview | null>(null);
  const seq = useRef(0);
  useEffect(() => {
    if (!words.trim() && !q.trim()) { setSeen(null); return; }
    const mine = ++seq.current;
    const t = window.setTimeout(async () => {
      try {
        const d = await rest<ReqPreview>(cfg, "GET", `maps/${enc(host)}/req-pages/preview?words=${enc(words)}&q=${enc(q)}`);
        if (mine === seq.current) setSeen(d);
      } catch { if (mine === seq.current) setSeen(null); }
    }, TYPE_MS);
    return () => window.clearTimeout(t);
  }, [cfg, host, words, q]);
  return seen;
}

export function ReqPagesPanel({ cfg, host, onSaved }: { cfg: TitleRulesConfig; host: string; onSaved: () => Promise<void> }) {
  const [pages, setPages] = useState<ReqPage[] | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [notice, setNotice] = useState<Notice | null>(null);
  const [newUrl, setNewUrl] = useState("");
  const [newWords, setNewWords] = useState("");
  const preview = usePreview(cfg, host, newWords);

  const load = useCallback(async () => {
    try { setPages((await rest<{ pages: ReqPage[] }>(cfg, "GET", `maps/${enc(host)}/req-pages`)).pages); } catch (e) { setNotice({ text: msg(e), kind: "error" }); }
  }, [cfg, host]);
  useEffect(() => { void load(); }, [load]);

  /** Save a page (the Makers route upserts by address), then the site's numbers: its pages wait for Read pages again. */
  const send = async (key: string, path: string, body: Record<string, unknown>, said: string) => {
    setBusy(key);
    setNotice(null);
    try {
      const d = await rest<{ pages: ReqPage[] }>(cfg, "POST", path, body);
      setPages(d.pages);
      await onSaved();
      setNotice({ text: said, kind: "ok" });
      return true;
    } catch (e) { setNotice({ text: msg(e), kind: "error" }); return false; } finally { setBusy(null); }
  };
  const save = (p: ReqPage, change: Partial<Pick<ReqPage, "words" | "add" | "drop">>, said: string) =>
    send(`save:${p.url}`, `maps/${enc(host)}/req-pages`, { url: p.url, ...change }, said);

  return (
    <div className="mmi-wb-rq" id="mmi-wb-sm-req">
      <p className="description">Pages that keep some products' system requirements apart from their product pages, such as one product's compatibility page that its add-ons share. The products a page is for read their requirements there instead of from their own page. A change waits for Read pages again, like any map change.</p>
      {notice && <div className={`notice notice-${notice.kind === "error" ? "error" : "success"} inline`} role="status"><p>{notice.text}</p></div>}
      {!pages && <p className="mmi-wb-empty-cell">Loading…</p>}
      {pages && !pages.length && <p className="description">None yet.</p>}
      {pages?.map((p) => <ReqPageCard key={p.url} cfg={cfg} host={host} page={p} busy={busy} save={save}
        remove={() => void send(`remove:${p.url}`, `maps/${enc(host)}/req-pages/remove`, { url: p.url }, `${short(p.url)} is no longer read for system requirements.`)} />)}

      <form className="mmi-wb-rq-add" onSubmit={async (e) => {
        e.preventDefault();
        if (await send("add", `maps/${enc(host)}/req-pages`, { url: newUrl.trim(), ...(newWords.trim() ? { words: newWords.trim() } : {}) }, "Saved: Read pages again to see what it changes.")) { setNewUrl(""); setNewWords(""); }
      }}>
        <h4>Add a requirements page</h4>
        <label htmlFor="mmi-wb-rq-url">Its address</label>
        <input id="mmi-wb-rq-url" type="url" placeholder={`https://${host}/products/…/compatibility`} value={newUrl} onChange={(e) => setNewUrl(e.target.value)} />
        <label htmlFor="mmi-wb-rq-words">For the products whose title has</label>
        <input id="mmi-wb-rq-words" type="text" placeholder="Left empty: the name in its address" value={newWords} onChange={(e) => setNewWords(e.target.value)} />
        {preview && <p className="description" role="status">{previewText(preview)}</p>}
        <button type="submit" className="button" disabled={busy !== null || !/^https?:\/\//.test(newUrl.trim())}>{busy === "add" ? "Reading the page…" : "Add the page"}</button>
      </form>
    </div>
  );
}

const previewText = (p: ReqPreview) => p.n
  ? `${plural(p.n, "product")} of ${p.of.toLocaleString("en-US")}, such as ${p.sample.slice(0, 3).map((s) => s.title).join(" · ")}`
  : "None of the site's products has these words in its title.";

/** One requirements page: what is read there, its words, its products (Leave out / Put back), a product added by hand, Stop using it. */
function ReqPageCard({ cfg, host, page, busy, save, remove }: {
  cfg: TitleRulesConfig; host: string; page: ReqPage; busy: string | null;
  save: (p: ReqPage, change: Partial<Pick<ReqPage, "words" | "add" | "drop">>, said: string) => Promise<boolean>; remove: () => void;
}) {
  const [words, setWords] = useState(page.words);
  const [open, setOpen] = useState(false);
  const [q, setQ] = useState("");
  const changed = words.trim() !== page.words;
  const wordsSeen = usePreview(cfg, host, changed ? words : "");
  const found = usePreview(cfg, host, "", q);
  const listed = new Set(page.products.map((x) => x.id));
  const off = busy !== null;
  const leaveOut = (id: number, title: string) => void save(page, { add: page.add.filter((x) => x !== id), drop: [...page.drop.filter((x) => x !== id), id] }, `${title} reads its requirements from its own page again.`);
  const putBack = (id: number, title: string) => void save(page, { drop: page.drop.filter((x) => x !== id) }, `${title} is back on this page's list.`);
  const add = (id: number, title: string) => void save(page, { add: [...page.add.filter((x) => x !== id), id], drop: page.drop.filter((x) => x !== id) }, `${title} reads its requirements from this page now.`);
  return (
    <section className="mmi-wb-rq-page">
      <h4><a href={page.url} target="_blank" rel="noreferrer">{short(page.url)}</a></h4>
      <p className={`mmi-wb-split-why ${page.summary ? "is-info" : "is-blocked"}`}>
        {page.summary ? `Read here: ${page.summary}` : page.stored ? "Nothing on this page reads as system requirements yet." : "The page isn't stored yet: it is read when its products are next read, or store it from the Chrome extension."}
      </p>
      <form className="mmi-wb-rq-words" onSubmit={(e) => { e.preventDefault(); if (changed) void save(page, { words: words.trim() }, "Words saved: Read pages again to see what they change."); }}>
        <label htmlFor={`mmi-wb-rq-w-${page.url}`}>For the products whose title has</label>
        <input id={`mmi-wb-rq-w-${page.url}`} type="text" value={words} onChange={(e) => setWords(e.target.value)} />
        <button type="submit" className="button button-small" disabled={off || !changed}>Save words</button>
        <button type="button" className="button button-small" disabled={off} onClick={remove}>Stop using this page</button>
      </form>
      <p className="description" role="status">
        {changed && wordsSeen ? `With these words: ${previewText(wordsSeen)}` : `${plural(page.n, "product")} read their requirements here${page.n > page.by_words ? ` (${page.n - page.by_words} added by hand)` : ""}${page.left.length ? `, ${page.left.length} left out` : ""}.`}
        {" "}<button type="button" className="button-link" aria-expanded={open} onClick={() => setOpen((v) => !v)}>{open ? "Hide them" : "Show them"}</button>
        {page.by ? <> · set by {page.by}</> : null}
      </p>
      {open && (
        <>
          <ul className="mmi-wb-rq-list">
            {page.products.slice(0, SHOWN).map((x) => (
              <li key={x.id}>#{x.id} {x.title}{x.how === "added" && <span className="description"> · added by hand</span>}{" "}
                <button type="button" className="button-link" disabled={off} onClick={() => leaveOut(x.id, x.title)}>Leave out</button></li>
            ))}
            {page.products.length > SHOWN && <li className="description">and {page.products.length - SHOWN} more</li>}
          </ul>
          {page.left.length > 0 && (
            <>
              <h5>Left out</h5>
              <ul className="mmi-wb-rq-list">{page.left.map((x) => <li key={x.id}>#{x.id} {x.title} <button type="button" className="button-link" disabled={off} onClick={() => putBack(x.id, x.title)}>Put back</button></li>)}</ul>
            </>
          )}
          <label htmlFor={`mmi-wb-rq-q-${page.url}`}>Add a product</label>{" "}
          <input id={`mmi-wb-rq-q-${page.url}`} type="search" placeholder="Name or #ID" value={q} onChange={(e) => setQ(e.target.value)} />
          {found && (
            <ul className="mmi-wb-rq-list">
              {found.sample.filter((x) => !listed.has(x.id)).map((x) => <li key={x.id}>#{x.id} {x.title} <button type="button" className="button-link" disabled={off} onClick={() => { add(x.id, x.title); setQ(""); }}>Add</button></li>)}
              {!found.sample.some((x) => !listed.has(x.id)) && <li className="description">No other product of the site matches.</li>}
            </ul>
          )}
        </>
      )}
    </section>
  );
}
