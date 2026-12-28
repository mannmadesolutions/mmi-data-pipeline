/**
 * What a layout's commit waits on, in Makers (owner 2026-12-28: "The user needs to see an accurate summary of affected
 * products upon click with corresponding UIs built to manage this type of issue in the site backend"): the same answer as
 * the extension's review of the layout (LayoutMaps::issues(), browser-extension/issues.js). Every page of the layout is
 * checked, a step per request, then each part has its products, one row each: the page, what changes there and what is left
 * out. Pictures that aren't the product's are marked here, with Undo; a pick is corrected on the maker's page, opened in the
 * extension with the saved pick kept.
 */
import { useCallback, useEffect, useRef, useState } from "react";
import { openPick } from "./extension";
import { issueRows, type IssueCol, type IssuePart, type LayoutIssues as Issues, type LayoutMap } from "./mapsApi";
import { msg, type Notice } from "./pageRows";
import { rest, type TitleRulesConfig } from "./titleRulesApi";
import { SortTh, useColumnResize } from "./ui";

const BUSY_MS = 5000; // the server is busy: asked again this much later
const STEPS_MAX = 200; // a step checks at least one page: this ends whatever the server says
const enc = encodeURIComponent;
const plural = (n: number, one: string, many = `${one}s`) => `${n.toLocaleString("en-US")} ${n === 1 ? one : many}`;
type Picks = Record<string, boolean>;

export function LayoutIssues({ cfg, host, map, onChanged }: { cfg: TitleRulesConfig; host: string; map: LayoutMap; onChanged: () => Promise<void> }) {
  const [data, setData] = useState<Issues | null>(null);
  const [busy, setBusy] = useState(true);
  const [notice, setNotice] = useState<Notice | null>(null);
  const [marked, setMarked] = useState<string[]>([]);
  const [saving, setSaving] = useState(false);
  const run = useRef(0);

  const load = useCallback(async () => {
    const mine = ++run.current;
    setBusy(true);
    try {
      for (let n = 0; n < STEPS_MAX; n++) {
        const d = await rest<Issues>(cfg, "GET", `maps/${enc(host)}/layout-issues?layout=${map.i}`);
        if (run.current !== mine) return;
        setData(d);
        if (!d.more) break;
        if (d.busy) do await new Promise((go) => setTimeout(go, BUSY_MS)); while (document.hidden && run.current === mine);
        if (run.current !== mine) return;
      }
    } catch (e) {
      if (run.current === mine) setNotice({ text: msg(e), kind: "error" });
    }
    if (run.current === mine) setBusy(false);
  }, [cfg, host, map.i]);
  useEffect(() => { void load(); return () => { run.current++; }; }, [load]);

  const mark = async (pictures: string[], undo: boolean) => {
    setSaving(true);
    try {
      const d = await rest<{ message: string }>(cfg, "POST", `maps/${enc(host)}/picture-skip`, { pictures, undo });
      setNotice({ text: d.message, kind: "ok" });
      setMarked(undo ? [] : pictures);
      await load();
      await onChanged(); // its pages wait to be read again now: the site's numbers say so
    } catch (e) {
      setNotice({ text: msg(e), kind: "error" });
    } finally {
      setSaving(false);
    }
  };

  const parts = data ? Object.values(data.parts) : [];
  const settled = data ? Object.values(data.settled) : [];
  return (
    <div className="mmi-wb-li" data-layout-issues={map.letter} aria-busy={busy}>
      {notice && (
        <div className={`notice notice-${notice.kind === "error" ? "error" : "success"} inline`} role="status">
          <p>{notice.text} {marked.length > 0 && notice.kind !== "error" && <button type="button" className="button-link" data-action="unmark" disabled={saving} onClick={() => void mark(marked, true)}>Undo</button>}</p>
        </div>
      )}
      {busy && <p className="description" role="status"><span className="mmi-loading" aria-hidden="true" /> {data?.busy ? `The server is busy, so the check waits for it: ${data.checked} of ${data.of} pages checked. It goes on by itself.` : data?.complete ? "Looking at what is left out…" : `Checking every page: ${data?.checked ?? 0} of ${data?.of ?? map.pages}…`}</p>}
      {data && !parts.length && data.complete && <p className="mmi-wb-li-ok">Checked on all {plural(data.checked, "page")}: this map leaves out nothing that is needed.{data.waits ? ` ${data.waits}` : ""}</p>}
      {parts.map((p) => <Part key={p.part} p={p} letter={map.letter} off={saving || (busy && !data?.busy)} onMark={(urls) => void mark(urls, false)} />)}
      {settled.map((p) => <p key={p.part} className="description" data-settled={p.part}>{p.text}</p>)}
    </div>
  );
}

/** One part the commit waits on: what does it, the pictures to mark, and its products. */
function Part({ p, letter, off, onMark }: { p: IssuePart; letter: string; off: boolean; onMark: (urls: string[]) => void }) {
  const [sort, setSort] = useState<{ col: IssueCol; desc: boolean } | null>(null);
  const table = useRef<HTMLTableElement>(null);
  const rows = issueRows(p, sort);
  useColumnResize(table, rows.length > 0);
  const sortBy = (col: IssueCol) => setSort((s) => (s?.col === col ? (s.desc ? null : { col, desc: true }) : { col, desc: false }));
  const th = (col: IssueCol, label: string, className?: string) => <SortTh col={col} label={label} active={sort?.col === col} desc={!!sort?.desc} onSort={sortBy} className={className} />;
  return (
    <section className="mmi-wb-li-part" data-issue={p.part}>
      <p className="mmi-wb-li-head"><strong>{p.label}</strong> <span className="mmi-badge warning inline">{plural(p.pages, "page")} · {plural(p.products, "product")}</span></p>
      <p>{p.text} {p.do}</p>
      {p.part === "pictures" && p.pictures && p.pictures.length > 0 && <Pictures list={p.pictures} off={off} onMark={onMark} />}
      <div className="mmi-table-scroll-wrapper">
        <table ref={table} className="wp-list-table widefat striped" id={`mmi-wb-li-${letter}-${p.part}`}>
          <thead><tr>
            {th("id", "ID", "mmi-wb-col-id")}{th("title", "Product")}{th("page", "Page")}{th("lost", p.unit ? `Now read (${p.unit})` : "Now read")}
            {p.part !== "pictures" && <th>Left out</th>}
            <th className="mmi-wb-job-actions"><span className="screen-reader-text">Correct it</span></th>
          </tr></thead>
          <tbody>
            {rows.map((r) => (
              <tr key={`${r.id}-${r.url}`} data-id={r.id}>
                <td className="mmi-wb-col-id">{r.id}</td>
                <td><a href={r.edit} target="_blank" rel="noreferrer">{r.title}</a></td>
                <td><a href={r.url} target="_blank" rel="noreferrer">{r.path}</a></td>
                <td>{p.unit ? `${r.was.toLocaleString("en-US")} → ${r.now.toLocaleString("en-US")}` : "Not found by the pick"}</td>
                {p.part !== "pictures" && <td className="mmi-wb-li-left">{r.left.length ? <ul>{r.left.slice(0, 4).map((t, i) => <li key={i}>{t}</li>)}</ul> : "–"}</td>}
                <td className="mmi-wb-job-actions"><button type="button" className="button button-small" data-fix={r.url} title={`Opens the page in the MannMade extension on ${p.by || p.label}, with the saved pick kept`}
                  onClick={() => openPick(r.url, p.cause || p.part, "layout", true)}>Correct it ↗</button></td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </section>
  );
}

/** Every picture the pick leaves out, the most repeated first and those chosen already: most likely the site's own. */
function Pictures({ list, off, onMark }: { list: NonNullable<IssuePart["pictures"]>; off: boolean; onMark: (urls: string[]) => void }) {
  const [said, setSaid] = useState<Picks>({});
  const on = (x: { url: string; shared: boolean }) => said[x.url] ?? x.shared;
  const chosen = list.filter(on).map((x) => x.url);
  const all = chosen.length === list.length;
  return (
    <div className="mmi-wb-li-pics">
      <p>Left out by the pick. Choose the ones that aren't pictures of the product:</p>
      <div className="mmi-wb-li-grid">
        {list.map((x) => (
          <button key={x.url} type="button" className="mmi-wb-li-pic" aria-pressed={on(x)} title={x.url} onClick={() => setSaid((s) => ({ ...s, [x.url]: !on(x) }))}>
            <img src={x.url} alt="" loading="lazy" referrerPolicy="no-referrer" /><span>on {plural(x.pages, "page")}</span>
          </button>
        ))}
      </div>
      <p>
        <button type="button" className="button button-primary" data-action="mark" disabled={off || !chosen.length} onClick={() => onMark(chosen)}>{chosen.length ? `Mark ${chosen.length} as not product pictures` : "Choose pictures to mark"}</button>{" "}
        <button type="button" className="button-link" onClick={() => setSaid(Object.fromEntries(list.map((x) => [x.url, !all])))}>{all ? "Choose none" : "Choose all"}</button>{" "}
        <span className="description">It counts for the whole site. What your products already have stays.</span>
      </p>
    </div>
  );
}
