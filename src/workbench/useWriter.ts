/**
 * A background writer's status for the strip above its queue (Title proposals' titles, Descriptions' and Pictures to
 * pick's rows): read every 5 s while it works, every 30 s otherwise, only while its section is on screen and the
 * browser tab is shown (AGENTS.md → Server Load: admin screens poll only while seen). `now` follows the server's
 * clock and ticks every second while a batch is queued, for the strip's countdown.
 *
 * `mark` says what a read means for the list (rows written, rows queued): when it differs from the read before,
 * onMoved runs, so the rows on screen follow the writer.
 */
import { useCallback, useEffect, useRef, useState } from "react";

export interface WriterState { phase: string; now: number; next_at: number | null }

const ACTIVE_MS = 5000;
const IDLE_MS = 30000;
const TICK_MS = 1000;

/** Whether the browser tab is shown, following visibilitychange. */
function usePageShown(): boolean {
  const [shown, setShown] = useState(() => !document.hidden);
  useEffect(() => {
    const on = () => setShown(!document.hidden);
    document.addEventListener("visibilitychange", on);
    return () => document.removeEventListener("visibilitychange", on);
  }, []);
  return shown;
}

export function useWriter<T extends WriterState>(read: () => Promise<T>, mark: (s: T) => string, onMoved: () => void, visible: boolean) {
  const [status, setStatus] = useState<T | null>(null);
  const [now, setNow] = useState(() => Date.now() / 1000);
  const skew = useRef(0);
  const last = useRef<string | null>(null);
  const calls = useRef({ read, mark, onMoved });
  calls.current = { read, mark, onMoved };
  const shown = usePageShown();
  const seen = visible && shown;

  const poll = useCallback(async () => {
    try {
      const s = await calls.current.read();
      skew.current = Date.now() / 1000 - s.now;
      const before = last.current;
      last.current = calls.current.mark(s);
      setStatus(s);
      if (before !== null && before !== last.current) calls.current.onMoved();
    } catch { /* the strip keeps its last state */ }
  }, []);

  const phase = status?.phase;
  useEffect(() => {
    if (!seen) return;
    void poll();
    const t = window.setInterval(() => void poll(), phase === "running" || phase === "waiting" ? ACTIVE_MS : IDLE_MS);
    return () => window.clearInterval(t);
  }, [poll, phase, seen]);

  useEffect(() => {
    if (phase !== "waiting" || !seen) return;
    const tick = () => setNow(Date.now() / 1000 - skew.current);
    tick();
    const t = window.setInterval(tick, TICK_MS);
    return () => window.clearInterval(t);
  }, [phase, seen]);

  return { status, setStatus, now, poll };
}
