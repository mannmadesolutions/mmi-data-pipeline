/**
 * A maker page just set, followed as it is read (owner 2026-12-25: the drawer "should display either spinners or a progress
 * tracker showing that it is fetching the mapped meta"): what is going on now, a bar, and each part with a spinner until it is
 * settled, then what became of it. The read itself runs on the server (PageRead); this asks about it, one request at a time
 * and only while the tab is seen, and stops when it is done.
 */
import { useEffect, useRef, useState } from "react";
import { rest, type TitleRulesConfig } from "./titleRulesApi";
import { Dashicon } from "./ui";
import { readSaid, readSettled, type PageRead, type ReadPart } from "./waitingApi";

const POLL = { ms: 2500, picturesMs: 6000, lost: 5 };
const ICONS: Record<Exclude<ReadPart["state"], "wait">, string> = { added: "yes", review: "visibility", has: "saved", none: "minus", held: "clock" };
const MESSAGES = {
  mapped: "Read by a pick on the site's map",
  lost: "Lost touch with the store, so this no longer follows the read. It goes on there: open the product again to see it.",
};

export function ReadTracker({ cfg, productId, start, onRead }: {
  cfg: TitleRulesConfig;
  productId: number;
  start: PageRead;
  /** Called once when the page has been read, and again when its pictures have settled. */
  onRead: () => void;
}) {
  const [read, setRead] = useState(start);
  const [lost, setLost] = useState(false);
  const told = useRef(onRead);
  told.current = onRead;
  const state = read.state;

  useEffect(() => {
    if (state === "done") return;
    let off = false;
    let timer = 0;
    let misses = 0;
    const again = () => { timer = window.setTimeout(() => void ask(), state === "pictures" ? POLL.picturesMs : POLL.ms); };
    const ask = async () => {
      if (document.hidden) { again(); return; }
      try {
        const d = await rest<{ read: PageRead | null }>(cfg, "GET", `products/${productId}/page-read`);
        if (off) return;
        misses = 0;
        const next = d.read ?? { ...read, state: "done" as const, parts: [] };
        setRead(next);
        const wasReading = state === "waiting" || state === "reading";
        const isReading = next.state === "waiting" || next.state === "reading";
        if (next.state === "done" || (wasReading && !isReading)) told.current();
        if (next.state === state) again(); // another state starts this effect afresh
      } catch {
        if (off) return;
        misses += 1;
        if (misses >= POLL.lost) setLost(true); else again();
      }
    };
    again();
    return () => { off = true; window.clearTimeout(timer); };
  }, [cfg, productId, state]); // eslint-disable-line react-hooks/exhaustive-deps

  const going = state !== "done" && !lost;
  return (
    <div className="mmi-wb-dr-read" data-state={lost ? "lost" : state}>
      <p role="status">{going && <span className="mmi-loading" aria-hidden="true" />} {lost ? MESSAGES.lost : readSaid(read)}</p>
      {going && read.parts.length > 0 && <progress max={read.parts.length} value={state === "pictures" ? readSettled(read) : undefined} aria-label="Parts read" />}
      {read.parts.length > 0 && !lost && (
        <ul>
          {read.parts.map((p) => (
            <li key={p.key} data-part={p.key} data-state={p.state}>
              {p.state === "wait" ? <span className="mmi-loading" aria-hidden="true" /> : <Dashicon name={ICONS[p.state]} />}
              <span>{p.label}</span>
              <span className="description" title={p.mapped ? MESSAGES.mapped : undefined}>{p.word || (p.mapped ? "Mapped" : "")}</span>
            </li>
          ))}
        </ul>
      )}
      {read.note && <p className="description">{read.note}</p>}
    </div>
  );
}
