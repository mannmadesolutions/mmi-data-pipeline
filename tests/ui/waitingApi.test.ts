import { describe, expect, it } from "vitest";
import { alertKeys, EMPTY_WAIT, nextSort, readSaid, readSettled, step, waitingQuery, type PageRead, type WaitKey } from "../../src/workbench/waitingApi";

describe("waitingApi", () => {
  it("asks for the server's order unless a heading was clicked", () => {
    expect(waitingQuery(EMPTY_WAIT)).toBe("page=1&per_page=25");
    expect(waitingQuery({ ...EMPTY_WAIT, kind: "key:no_picture", q: " freq ", page: 2, per_page: 500, orderby: "brand", order: "asc" })).toBe("page=2&per_page=500&kind=key%3Ano_picture&q=freq&orderby=brand&order=asc");
  });
  it("a heading sorts, flips, then goes back to errors first", () => {
    const a = nextSort(EMPTY_WAIT, "title");
    expect(a).toEqual({ orderby: "title", order: "asc" });
    const b = nextSort({ ...EMPTY_WAIT, ...a }, "title");
    expect(b).toEqual({ orderby: "title", order: "desc" });
    expect(nextSort({ ...EMPTY_WAIT, ...b }, "title")).toEqual({ orderby: "", order: "desc" });
    expect(nextSort(EMPTY_WAIT, "waiting")).toEqual({ orderby: "waiting", order: "desc" });
  });
  it("steps through the rows on screen, stopping at the ends", () => {
    const rows = [{ id: 5 }, { id: 9 }, { id: 2 }];
    expect(step(rows, 9, 1)).toBe(2);
    expect(step(rows, 9, -1)).toBe(5);
    expect(step(rows, 2, 1)).toBeNull();
    expect(step(rows, 5, -1)).toBeNull();
    expect(step(rows, 77, 1)).toBe(5);   // opened from a link: › starts the list
    expect(step(rows, 77, -1)).toBeNull();
  });
  it("gives every alert its own pill, never the queues', and keeps the one a person is on", () => {
    const keys: WaitKey[] = [
      { key: "no_category", label: "No category", tone: "error", n: 2, issue: "category" },
      { key: "description", label: "Description", tone: "info", n: 9, issue: "description" },
      { key: "no_picture", label: "No picture", tone: "warning", n: 5, issue: "no_picture" },
      { key: "page", label: "Maker page", tone: "info", n: 4, issue: "page" },
    ];
    expect(alertKeys(keys, "").map((k) => k.key)).toEqual(["no_category", "no_picture"]);
    const kept = alertKeys(keys, "key:flag:bundle_not_in_category");
    expect(kept.at(-1)).toMatchObject({ key: "flag:bundle_not_in_category", n: 0, label: "Bundle not in category", issue: "bundle_not_in_category" });
  });
  it("says where a maker page's read stands, and what it came to", () => {
    const part = (label: string, state: PageRead["parts"][0]["state"]) => ({ key: label.toLowerCase(), label, state, word: "", mapped: false });
    const r: PageRead = { state: "waiting", ahead: 1, busy: true, result: null, host: "maker.example", note: "", parts: [part("Description", "wait"), part("Pictures", "wait")] };
    expect(readSaid(r)).toBe("Waiting to read its page on maker.example: 1 page ahead. The server is busy, so reading waits for it.");
    expect(readSaid({ ...r, state: "reading" })).toContain("Reading its page on maker.example");
    const parts = [part("Description", "added"), part("Pictures", "wait"), part("Features", "none")];
    expect(readSettled({ ...r, parts })).toBe(2);
    expect(readSaid({ ...r, state: "pictures", parts })).toContain("Its pictures are on their way");
    expect(readSaid({ ...r, state: "done", parts: [part("Description", "added"), part("Pictures", "added")] })).toBe("Its page is read. Added: Description, Pictures.");
    expect(readSaid({ ...r, state: "done", parts: [part("Description", "has")] })).toBe("Its page is read. It added nothing new.");
    expect(readSaid({ ...r, state: "done", parts: [], result: { kind: "missing", word: "Page gone" } })).toBe("Page gone.");
  });
});
