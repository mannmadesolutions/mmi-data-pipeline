/**
 * Mocked Product Data routes for the Workbench's Maker pages section: GET page-list (groups worked out from each
 * product's state as PageList does), the /urls/* decisions, /urls/evidence, /pages/queue and page-list/{id}/keep.
 * TitleRulesMock hands it every path it doesn't know.
 */
import type { Proposal } from "../../../src/workbench/mapsApi";

interface MockPage {
  id: number; title: string; current: string; verified: boolean; proposed: string; status: string; conf: number | null;
  broken?: boolean; wrong?: string; kept?: boolean; noPage?: boolean; final?: string; reason?: string;
}

const REASONS: Record<string, string> = { sku_slug: "The page's address is the product's own part number", sitemap_slug: "Found by name in the maker's sitemap (weak match)", manual: "Decided by a person" };
const WRONG: Record<string, string> = { home: "The maker's home page: no product data is read from it." };

export class MakerPagesMock {
  /** The next evidence request answers as the server does under load. */
  busyOnce = false;
  /** urls/decide answers after a pause, so a test can act on another row meanwhile. */
  slowDecide = false;
  pages: MockPage[] = [
    { id: 4001, title: "Acme Synth 1 (Download)", current: "", verified: false, proposed: "https://maker.example/synth-1", status: "candidate", conf: 92, reason: "sku_slug" },
    { id: 4002, title: "Acme Synth 2 (Download)", current: "https://maker.example/synths", verified: true, proposed: "https://maker.example/synth-2", status: "candidate", conf: 60, reason: "sitemap_slug" },
    { id: 4003, title: "Acme Drum 1 (Download)", current: "https://maker.example/old-drum", verified: true, proposed: "", status: "none", conf: 40, broken: true, final: "https://www.maker.example/drum-1" },
    { id: 4004, title: "Acme Cable 10 ft", current: "", verified: false, proposed: "", status: "none", conf: null },
    { id: 4005, title: "Acme Year Pack (Download)", current: "https://maker.example/", verified: true, proposed: "", status: "none", conf: 0, wrong: "home" },
    { id: 4006, title: "Acme Mic Pack", current: "https://maker.example/mic-pack", verified: true, proposed: "https://maker.example/mic-pack", status: "approved", conf: null, reason: "manual" },
    { id: 4007, title: "Acme Bass (Download)", current: "https://maker.example/bass", verified: true, proposed: "https://shop.example/bass", status: "rejected", conf: null, reason: "sitemap_slug" },
  ];

  brands = [
    { id: 20, name: "Acme Audio", website: "https://acme.example", url: "https://acme.example", logo: "", products: 7, open: 2, failed_open: 1, no_url: 1, no_page: 0, gone: false, bundles: 2, bundles_none: 2,
      moves: [{ from: "acme.example", to: "acme-audio.example", n: 2, role: "" }],
      sites: [{ host: "acme.example", n: 5, read: 4, unread: 0, failed: 1, unverified: 0, better: 0, bundles: 0, open: 2, role: "official", why: "", saved: true, map: "", shared: 0 },
        { host: "shop.example", n: 1, read: 1, unread: 0, failed: 0, unverified: 0, better: 1, bundles: 0, open: 0, role: "", why: "", saved: false, map: "", shared: 0 },
        { host: "old.example", n: 0, read: 0, unread: 0, failed: 0, unverified: 0, better: 0, bundles: 0, open: 0, role: "reseller", why: "", saved: true, map: "", shared: 0 }] },
    { id: 21, name: "Example Sound", website: "", url: "", logo: "", products: 3, open: 0, failed_open: 0, no_url: 3, no_page: 0, gone: false, bundles: 0, bundles_none: 0,
      sites: [{ host: "resell.example", n: 3, read: 3, unread: 0, failed: 0, unverified: 0, better: 0, bundles: 0, open: 0, role: "reseller", why: "", saved: true, map: "", shared: 0 }] },
    { id: 22, name: "Old Maker", website: "", url: "", logo: "", products: 2, open: 0, failed_open: 0, no_url: 0, no_page: 2, gone: true, bundles: 0, bundles_none: 0, sites: [] },
  ];
  sites = [
    { host: "acme.example", status: "draft", pattern: "/products/{slug}", render: 0, stats: { products: 3, pages: 3, read: 2, refused: 0, blocked: 0, at: "" }, gaps: { products: 3, gain: 2, fields: 3, proposals: 0, pending: 0, at: "" }, map_at: "2026-11-01 10:00:00", checked: "" },
    { host: "fine.example", status: "confirmed", pattern: "/{slug}", render: 0, stats: { products: 4, pages: 4, read: 4, refused: 0, blocked: 0, at: "" }, gaps: { products: 4, gain: 0, fields: 0, proposals: 0, pending: 0, at: "" }, map_at: "", checked: "" },
    { host: "wall.example", status: "refused", pattern: "", render: 0, stats: { products: 2, pages: 2, read: 0, refused: 2, blocked: 2, at: "" }, gaps: [], map_at: "", checked: "" },
  ];
  filled = false;
  undone = false;
  issueAsks = 0; // layout-issues answers in two steps, as a check of every page does
  skipped: string[] = []; // pictures marked as not product pictures
  layoutCommitted = false; // acme's Layout A map, committed from the extension (LayoutMaps)
  proposals: Proposal[] = [
    { id: 27, host: "acme.example", field: "pictures", layout: -1, scope: "site", sel: "section#hero img", mode: "img", found: 3, of: 3, note: "Checked: the product's banner picture.", checked: "claude", status: "proposed",
      samples: [{ id: 4001, title: "Acme Synth 1 (Download)", url: "https://acme.example/products/synth-1", short: "1 picture", urls: ["https://acme.example/img/hero-1.webp"] }] },
    { id: 28, host: "acme.example", field: "manual", layout: -1, scope: "site", sel: "a.manual", mode: "links", found: 2, of: 3, note: "", checked: "", status: "proposed",
      samples: [{ id: 4001, title: "Acme Synth 1 (Download)", url: "https://acme.example/products/synth-1", short: "1 manual" }] },
    { id: 29, host: "fine.example", field: "description", layout: -1, scope: "site", sel: "div.desc", mode: "text", found: 4, of: 4, note: "", checked: "", status: "approved", samples: [] },
  ];
  noneFields = new Set<string>(); // "id:field" a person closed
  reqDecided = false;
  skips: string[] = [];
  reqPages: { url: string; sel: string; words: string; add: number[]; drop: number[]; by: string; at: string }[] = [];
  /** Picture choices: id → { kind, scope, product, key }. */
  choices = new Map<number, { kind: string; scope: string; product: number; key: string }>();
  nextChoice = 1;
  private pics(product: number) {
    const all = [
      { url: "https://acme.example/img/logo.png", key: "logo", att: 0 },
      { url: "https://acme.example/img/shot-" + product + ".jpg", key: "shot" + product, att: 0 },
      { url: "https://store.example/own-" + product + ".jpg", key: "own" + product, att: 500 + product },
    ];
    const vetoOf = (key: string) => [...this.choices.entries()].find(([, c]) => c.kind === "veto" && c.key === key && (c.scope === "site" || c.product === product))?.[0] ?? 0;
    const feat = [...this.choices.entries()].find(([, c]) => c.kind === "featured" && c.product === product);
    let final = all.filter((p) => !vetoOf(p.key)).map((p) => ({ url: p.url, src: p.att ? "" : p.url, kind: p.att ? "kept" : "new", att: p.att, key: p.key, choice: 0 }));
    if (feat) { const i = final.findIndex((p) => p.key === feat[1].key); if (i > 0) { const [f] = final.splice(i, 1); final = [{ ...f!, choice: feat[0] }, ...final]; } }
    const page = all.filter((p) => !p.att).map((p) => ({ url: p.url, kind: vetoOf(p.key) ? "vetoed" : "new", key: p.key, choice: vetoOf(p.key) }));
    return { final, page, featured: feat?.[0] ?? 0, counts: {}, summary: `${final.filter((p) => p.kind === "new").length} new · ${final.filter((p) => p.kind === "kept").length} kept` };
  }

  /** Reading a maker site's product list: the first ask answers "still reading". */
  readsLeft = 1;

  group(p: MockPage): string {
    if (p.status === "candidate" && p.proposed) return "open";
    if (p.noPage) return "";
    if (p.current && p.broken) return "broken";
    if (p.current && p.wrong && !p.kept) return "wrong";
    if (!p.current) return "none";
    return "";
  }

  /** UrlQueue::bulk_held(): a proposal over a different verified page waits for its own row's decision. */
  private heldInBulk(p: MockPage): boolean {
    return p.status === "candidate" && !!p.proposed && p.verified && !!p.current && p.current !== p.proposed;
  }

  private row(p: MockPage, group: string) {
    const read = p.noPage ? "no_page" : p.broken ? "moved" : p.current ? "read" : "not_read";
    return {
      id: p.id, title: p.title, edit_url: `post.php?post=${p.id}&action=edit`, view_url: "#", image: "", sku: `SKU-${p.id}`, brand: { id: 20, name: "Acme Audio" },
      url: p.current, current: p.current, verified: p.verified, proposed: p.proposed, status: p.status, reason: p.reason ?? "", reason_label: REASONS[p.reason ?? ""] ?? "",
      score: p.conf ?? 0, note: "", vendor_name: "", page_title: p.proposed ? `${p.title} | Acme` : "", page_status: "ok", page_method: "http", offer_url: p.current,
      result: read, result_label: { no_page: "No vendor page", moved: "Moved: decide on its new address", read: "Read", not_read: "Not read yet" }[read],
      result_badge: read === "read" ? "success" : read === "moved" ? "warning" : "info", fetch_status: p.noPage ? "no_page" : p.broken ? "moved" : p.current ? "ok" : "",
      read_at: "", read_note: p.final ? `Now at ${p.final}` : "", read_final: p.final ?? "", bundle: null, proposals: [], pictures: null, queued: "", map: "",
      coverage: { score: 1, attrs: [{ key: "images", label: "Images", icon: "", state: "missing", detail: "", page: "2 images", fills: true }] },
      op_group: group, op_conf: p.conf, op_wrong: p.wrong && !p.kept ? p.wrong : "", op_wrong_note: p.wrong && !p.kept ? WRONG[p.wrong] : "",
      op_bulk_held: this.heldInBulk(p) ? "verified" : "",
    };
  }

  /** The reply to a path this mock knows, else null. */
  handle(method: string, url: URL, path: string, body: Record<string, unknown>): { data: unknown; status?: number; delay?: number } | null {
    const find = (id: number) => this.pages.find((p) => p.id === id)!;
    if (path === "page-list" && method === "GET") {
      const g = url.searchParams.get("group") ?? "";
      const conf = url.searchParams.get("conf") ?? "";
      const q = (url.searchParams.get("q") ?? "").toLowerCase();
      const ids = url.searchParams.getAll("ids[]").map(Number);
      const scope = this.pages.filter((p) => !q || p.title.toLowerCase().includes(q) || String(p.id) === q);
      const sets: Record<string, MockPage[]> = { open: [], broken: [], none: [], wrong: [] };
      for (const p of scope) { const k = this.group(p); if (k) sets[k]!.push(p); }
      sets.approved = scope.filter((p) => p.status === "approved");
      sets.rejected = scope.filter((p) => p.status === "rejected");
      sets.every = scope;
      const waiting = [...sets.open!, ...sets.broken!, ...sets.none!, ...sets.wrong!];
      let list = g ? sets[g]! : waiting;
      const band = (n: number | null) => (n === null ? "unrated" : n >= 85 ? "high" : n >= 70 ? "mid" : n >= 55 ? "low" : "bad");
      const rated = !["approved", "rejected", "every"].includes(g);
      const cc: Record<string, number> = { high: 0, mid: 0, low: 0, bad: 0, unrated: 0 };
      if (rated) for (const p of list) if (p.conf !== null) cc[band(p.conf)]!++;
      if (conf) list = list.filter((p) => p.conf !== null && band(p.conf) === conf);
      const slice = ids.length ? list.filter((p) => ids.includes(p.id)) : list;
      const why = (p: MockPage) => (["approved", "rejected", "every"].includes(g) ? g : this.group(p));
      return {
        data: {
          rows: url.searchParams.get("rows") === "0" ? [] : slice.map((p) => this.row(p, why(p))), total: list.length, page: 1, pages: 1,
          counts: Object.fromEntries(Object.entries(sets).map(([k, v]) => [k, v.length])), conf_counts: cc, group: g, conf,
          reasons: [{ key: "sku_slug", label: REASONS.sku_slug, n: 1 }, { key: "sitemap_slug", label: REASONS.sitemap_slug, n: 1 }],
          results: [{ key: "read", label: "Read", n: 3 }, { key: "moved", label: "Moved: decide on its new address", n: 1 }],
        },
      };
    }
    const keep = path.match(/^page-list\/(\d+)\/keep$/);
    if (keep) { find(Number(keep[1])).kept = true; return { data: { kept: find(Number(keep[1])).current } }; }
    const one = path.match(/^urls\/(\d+)\/(set|clear|none|look)$/);
    if (one) {
      const p = find(Number(one[1]));
      switch (one[2]) {
        case "set":
          if (!/^https?:\/\//.test(String(body.url))) return { data: { message: "That address can't be read." }, status: 400 };
          Object.assign(p, { current: String(body.url), verified: true, status: "approved", broken: false, wrong: undefined, final: undefined, proposed: String(body.url) });
          break;
        case "clear": Object.assign(p, { current: "", verified: false, status: "rejected", broken: false, wrong: undefined }); break;
        case "none": Object.assign(p, { current: "", verified: false, status: "rejected", noPage: true, broken: false, wrong: undefined }); break;
        case "look":
          if (!p.noPage) return { data: { message: "This product isn’t marked as having no vendor page." }, status: 400 };
          p.noPage = false; p.status = "none"; break;
      }
      return { data: { rows: [] } };
    }
    switch (path) {
      case "urls/decide": {
        const ids = body.ids as number[];
        const skipped: number[] = [];
        let done = 0;
        for (const id of ids) {
          const p = find(id);
          if (body.action === "approve" && ids.length > 1 && this.heldInBulk(p)) { skipped.push(id); continue; }
          if (body.action === "approve") Object.assign(p, { status: "approved", current: p.proposed, verified: true });
          else if (body.action === "reject") p.status = "rejected";
          else p.status = "candidate";
          done++;
        }
        return { data: { done, skipped, offsite: {}, status: body.action, rows: [], queue: null }, delay: this.slowDecide ? 1500 : 0 };
      }
      case "urls/keep-current": {
        const ids = body.ids as number[];
        const many = ids.length > 1;
        const done: number[] = [];
        for (const id of ids) {
          const p = find(id);
          if (p.status !== "candidate" || !p.current || (many && !p.verified)) continue;
          Object.assign(p, { status: "rejected", verified: true });
          done.push(id);
        }
        const alike = !many && done.length && body.alike
          ? this.pages.filter((p) => p.id !== done[0] && p.status === "candidate" && p.current && p.verified) : [];
        return { data: { done, skipped: ids.filter((id) => !done.includes(id)),
          alike: alike.length ? { brand: "Acme Audio", host: "maker.example", ids: alike.map((p) => p.id), rows: alike.map((p) => ({ id: p.id, title: p.title, proposed: p.proposed })) } : null } };
      }
      case "urls/none-many": {
        const done: number[] = [];
        const kept: number[] = [];
        for (const id of body.ids as number[]) {
          const p = find(id);
          if (p.verified && p.current && !p.broken && !p.wrong) { kept.push(id); continue; }
          Object.assign(p, { current: "", verified: false, status: "rejected", noPage: true, broken: false, wrong: undefined });
          done.push(id);
        }
        return { data: { done, kept } };
      }
      case "urls/evidence": {
        if (this.busyOnce) { this.busyOnce = false; return { data: { message: "The server is busy right now. Try again in a minute." }, status: 503 }; }
        const rows: Record<string, unknown> = {};
        for (const id of body.ids as number[]) {
          const p = find(id);
          rows[id] = p.status === "candidate" ? {
            ours: { image: "", pictures: 0, chars: 0 },
            proposed: { url: p.proposed, host: "maker.example", images: [], text: `All about ${p.title}.`, chars: 1234, status: "ok", title: `${p.title} | Acme`, stored_at: "2026-11-05 18:50:04", pending: false },
            reason_label: REASONS[p.reason ?? ""] ?? "", score: p.conf ?? 0,
            notes: [["good", "Its title names it", 25], ["info", "Its text 1,234 characters; ours 0"]],
            confidence: { n: p.conf ?? 0, why: ["+25 Its title names it"] },
          } : null;
        }
        return { data: { rows } };
      }
      case "pages/queue": return { data: { queued: (body.ids as number[]).length, started: true, status: {}, states: {}, ...(body.mode === "pictures" ? { pictures: null } : {}) } };
      case "brand-sites": return { data: { brands: this.brands, shared: {}, find: {} } };
      case "map-proposals": return { data: { rows: this.proposals } };
      case "map-proposals/site": {
        const only = (body.ids as number[] | undefined) ?? [];
        const mine = this.proposals.filter((x) => x.host === body.host && x.status === "proposed" && (!only.length || only.includes(x.id)));
        mine.forEach((x) => { x.status = "approved"; });
        return { data: { approved: mine.length, failed: [], rows: [] } };
      }
      case "maps": return { data: { rows: this.sites.map((x) => (x.host === "acme.example" ? { ...x, layouts: { layouts: 1, committed: this.layoutCommitted ? 1 : 0 } } : x)), fields: {}, modes: {}, fills: [], reasons: {}, runner: { running: false, waiting: 0, note: "", finished_at: "" } } };
      case "urls/set-many": {
        const done: number[] = [];
        for (const it of body.items as { id: number; url: string }[]) { Object.assign(find(it.id), { current: it.url, verified: true, status: "approved", broken: false, wrong: undefined }); done.push(it.id); }
        return { data: { done, errors: {}, queue: null } };
      }
    }
    if (path === "pictures/choices" && method === "POST") {
      const product = Number(body.product);
      const p = this.pics(product);
      const it = ([...p.final, ...p.page] as { url: string; key: string; att?: number; src?: string }[]).find((x) => (body.att && x.att === body.att) || (!body.att && (x.src === body.url || x.url === body.url)));
      if (!it) return { data: { message: "That picture can’t be read." }, status: 400 };
      if (body.kind === "featured") for (const [id, c] of this.choices) if (c.kind === "featured" && c.product === product) this.choices.delete(id);
      const id = this.nextChoice++;
      this.choices.set(id, { kind: String(body.kind), scope: String(body.scope), product, key: it.key });
      return { data: { id, kind: body.kind, scope: body.scope } };
    }
    const prop = path.match(/^map-proposals\/(\d+)$/);
    if (prop && method === "POST") { const x = this.proposals.find((y) => y.id === Number(prop[1]))!; x.status = body.decision === "approve" ? "approved" : "rejected"; return { data: { id: x.id, status: x.status } }; }
    const del = path.match(/^pictures\/choices\/(\d+)$/);
    if (del && method === "DELETE") { const c = this.choices.get(Number(del[1])); this.choices.delete(Number(del[1])); return { data: { removed: Number(del[1]), kind: c?.kind, scope: c?.scope } }; }
    const mprod = path.match(/^maps\/([a-z0-9.-]+)\/(product|pictures)$/);
    if (mprod) {
      if (mprod[2] === "product") {
        const id = Number(url.searchParams.get("id"));
        return { data: { id, title: `Product ${id}`, fields: { pictures: { action: "merge", why: "", merge: this.pics(id) } }, writes: {}, written: {} } };
      }
      const ids = (url.searchParams.get("ids") ?? "").split(",").map(Number).filter(Boolean);
      const groups = new Map<string, { key: string; thumb: string; att: number; url: string; products: number[]; kinds: Record<string, number>; veto: number; featured: number }>();
      for (const id of ids) for (const p of [...this.pics(id).final, ...this.pics(id).page.filter((x) => x.kind === "vetoed")]) {
        const g = groups.get(p.key) ?? { key: p.key, thumb: p.url, att: (p as { att?: number }).att ?? 0, url: p.url, products: [], kinds: {}, veto: 0, featured: 0 };
        if (!g.products.includes(id)) g.products.push(id);
        g.kinds[p.kind] = (g.kinds[p.kind] ?? 0) + 1;
        if (p.kind === "vetoed") g.veto = p.choice ?? 0;
        groups.set(p.key, g);
      }
      return { data: { groups: [...groups.values()], products: {}, next: null, of: ids.length } };
    }
    const rq = path.match(/^maps\/([a-z0-9.-]+)\/req-pages(?:\/(remove|preview))?$/);
    if (rq) { // ReqPages: the site's system requirements pages, and the products each is for (by title words, added, left out)
      const titles: Record<number, string> = { 4001: "Acme Synth 1 (Download)", 4002: "Acme Synth 2 (Download)", 4003: "Acme Drum 1 (Download)" };
      const has = (words: string, t: string) => words.split(",").map((w) => w.trim().toLowerCase()).some((w) => w !== "" && t.toLowerCase().includes(w));
      const view = () => this.reqPages.map((e) => {
        const hits = Object.keys(titles).map(Number).filter((id) => !e.drop.includes(id) && (e.add.includes(id) || has(e.words, titles[id]!)));
        return { ...e, stored: true, found: true, summary: "Mac: macOS 12 or later · Windows: Windows 10 or later", n: hits.length,
          by_words: hits.filter((id) => !e.add.includes(id)).length, products: hits.map((id) => ({ id, title: titles[id]!, how: e.add.includes(id) ? "added" : "words" })),
          left: e.drop.map((id) => ({ id, title: titles[id]! })) };
      });
      if (rq[2] === "preview") {
        const words = url.searchParams.get("words") ?? "";
        const q = (url.searchParams.get("q") ?? "").toLowerCase();
        const sample = Object.entries(titles).filter(([, t]) => (q ? t.toLowerCase().includes(q) : has(words, t))).map(([id, title]) => ({ id: Number(id), title }));
        return { data: { n: sample.length, of: 3, sample } };
      }
      if (rq[2] === "remove") { this.reqPages = this.reqPages.filter((e) => e.url !== body.url); return { data: { pages: view() } }; }
      if (method === "POST") {
        const at = this.reqPages.find((e) => e.url === body.url);
        const e = at ?? { url: String(body.url), sel: "body", words: "synth", add: [], drop: [], by: "Pat Owner", at: "2026-12-14 02:00:00" };
        if (body.words !== undefined) e.words = String(body.words);
        if (body.add !== undefined) e.add = body.add as number[];
        if (body.drop !== undefined) e.drop = body.drop as number[];
        if (!at) this.reqPages.push(e);
      }
      return { data: { pages: view() } };
    }
    const mp = path.match(/^maps\/([a-z0-9.-]+)\/(gaps|fills|fill|fills\/undo|reading|reread|off|reopen|requirements|none|text|text-skip|settings|layout-issues|picture-skip)$/);
    if (mp) {
      const host = decodeURIComponent(mp[1]!);
      const s = this.sites.find((x) => x.host === host)!;
      const cell = (c: string, now = "") => [c, "", now, ""];
      switch (mp[2]) {
        case "gaps": {
          const done = this.filled;
          const rows = [
            { id: 4001, title: "Acme Synth 1 (Download)", url: "https://acme.example/products/synth-1", edit: "post.php?post=4001", page: "read", status: "ok", note: "", none: [], req: this.reqDecided ? "" : "differs", cells: { images: cell(done ? "H" : "A", "No images"), description: cell("H"), os: cell(this.reqDecided ? "H" : "R", "Mac and Windows"), manual: cell(done ? "H" : "A"), size: cell("-") } },
            { id: 4002, title: "Acme Synth 2 (Download)", url: "https://acme.example/products/synth-2", edit: "post.php?post=4002", page: "read", status: "ok", note: "", none: this.noneFields.has("4002:description") ? ["description"] : [], cells: { images: cell(done ? "H" : "A"), description: cell(this.noneFields.has("4002:description") ? "-" : "G"), size: cell("-") } },
            { id: 4003, title: "Acme Drum 1 (Download)", url: "https://acme.example/products/drum-1", edit: "post.php?post=4003", page: "unread", status: "", note: "", cells: { images: cell("U"), description: cell("U"), size: cell("-") } },
          ];
          const fill = done || host !== "acme.example"
            ? { confirm: false, products: 0, fields: 0, per: [], waiting: 0, why: "Nothing to fill: every gain the pages offer is written.", scrape: 0, pictures: 0 }
            : { confirm: s.status === "draft", products: 2, fields: 3, per: { images: 2, manual: 1 }, waiting: 0, why: "", scrape: 1, pictures: 2 };
          // MapSteps::of(): acme's map needs its pictures picked for the site (none yet), then a Fill confirms it.
          const steps = host !== "acme.example" || done ? [] : [
            { key: "pick:pictures", title: "Pick its pictures for the whole site on a Layout A page (2 of its 3 pages)", why: "Without a pick the reader finds a gallery (2 or more pictures) on 0 of its 3 stored pages.", done: false, where: "page", url: "https://acme.example/products/synth-1", part: "pictures", layout: 0 },
            { key: "fill", title: "Confirm the map with a Fill", why: "In Makers → Fill: it writes what the pages add to 2 products, and its first run confirms the map.", done: false, where: "makers", tab: "fill" },
          ];
          const part = (label: string, source: string, counts: Record<string, number>) => ({ label, source, sel: source === "site" ? "section#hero img" : "", found: source === "site" ? 3 : 0, of: 3, counts: { adds: 0, has: 0, gap: 0, unread: 0, none: 0, ...counts }, pickable: true });
          const layoutMaps = host !== "acme.example" ? [] : [{
            i: 0, letter: "A", pages: 2, url: "https://acme.example/products/synth-1", products: 2, fills: this.layoutCommitted ? 0 : 2,
            parts: { pictures: part("Pictures", "site", { adds: 2 }), description: part("Description", "generic", { has: 2 }), requirements: part("System requirements", "none", { none: 2 }) },
            status: this.layoutCommitted ? "committed" : "draft",
            committed: this.layoutCommitted ? { at: "2026-11-15 04:12:00", who: "Pat Owner", products: 2, scrape: 0, pictures: 2, run: "20261115041200-abcd" } : null,
          }];
          return { data: { host, status: s.status, products: 3, no_card: 0, ready: { read: 2, blocked: 0, unread: 1, broken: 0 }, pending: 0, rows, totals: { images: { A: 2, U: 1 } }, layouts: [], parts: {}, writes: {}, at: "", ms: 1, fill, steps, aside: host === "acme.example" ? { title: "2 products without a maker page", why: "2 have a stored page the site no longer has (404). You can finish the map without them.", open: 2 } : null, layout_maps: layoutMaps } };
        }
        case "layout-issues": { // LayoutMaps::issues(): every page checked in two steps, then nothing left out once its pictures are marked
          const more = this.issueAsks++ === 0;
          const on = (n: number) => ({ id: 4000 + n, title: `Acme Synth ${n} (Download)`, edit: `post.php?post=${4000 + n}` });
          const row = (n: number, was: number, now: number, left: string[]) => ({ url: `https://acme.example/products/synth-${n}`, path: `acme.example/products/synth-${n}`, was, now, left, products: [on(n)] });
          const pictures = { part: "pictures", label: "Pictures", unit: "pictures", cause: "pictures", by: "Pictures", pages: 2, products: 2, text: "Pictures: Layout A’s pick reads fewer pictures than the general reader on 2 of Layout A’s 2 pages.", do: "Look at the pictures it leaves out.", rows: [{ ...row(1, 5, 1, ["https://acme.example/arrow.svg", "https://acme.example/face.png"]), takes: ["https://acme.example/hero.png"] }, { ...row(2, 3, 1, ["https://acme.example/arrow.svg"]), takes: [] }],
            pictures: [{ url: "https://acme.example/arrow.svg", pages: 24, why: "Slider button" }, { url: "https://acme.example/face.png", pages: 1, why: "" }] };
          const description = { part: "description", label: "Description", unit: "characters", cause: "description", by: "Description", pages: 1, products: 1, text: "Description: Layout A’s pick reads too little text on 1 of Layout A’s 2 pages.", do: "Open one of those pages.", rows: [row(2, 590, 167, ["Whether you’re crafting house"])] };
          return { data: { letter: "A", more, waits: "", checked: more ? 1 : 2, of: 2, complete: !more, parts: { ...(this.skipped.length ? {} : { pictures }), description }, settled: { features: { part: "features", label: "Features", unit: "features", pages: 1, products: 1, text: "Features: marked not on Layout A, so nothing waits on it.", rows: [row(1, 12, 0, [])] } } } };
        }
        case "picture-skip": {
          const urls = (body.pictures as string[]) ?? [];
          this.skipped = body.undo ? this.skipped.filter((u) => !urls.includes(u)) : [...this.skipped, ...urls];
          return { data: { message: body.undo ? "1 picture can be read as product pictures on acme.example again." : "1 picture marked not product pictures on acme.example." } };
        }
        case "fill": {
          this.filled = true; s.status = "confirmed";
          const skip = (body.skip as number[]) ?? [];
          return { data: { confirmed: true, scrape: skip.includes(4001) ? 0 : 1, pictures: 2 - skip.length, started: true, since: "2026-11-09 23:00:00", per: {}, products: 2 - skip.length } };
        }
        case "fills": return { data: { runs: this.filled && !this.undone ? [{ run: "20261109230000-abcd", at: "2026-11-09 23:00:00", items: [
          { id: 4001, title: "Acme Synth 1 (Download)", edit: "", state: "written", wrote: ["manual"], pictures: "2 added", pics: null, undo: null, undoable: true },
          { id: 4002, title: "Acme Synth 2 (Download)", edit: "", state: "queued", wrote: [], pictures: "", pics: null, undo: null, undoable: false }] }] : [] } };
        case "fills/undo": this.undone = true; this.filled = false; return { data: { undone: 1, kept: 0, queued: 0, items: [], runs: [] } };
        case "reading": return { data: { products: 3, stored: 3, waiting: 0, working: 0, done: 1, read: 1, failed: 0, running: false, busy: false } };
        case "reread": return { data: { started: true } };
        case "requirements": this.reqDecided = true; return { data: { state: "done", note: body.choice === "use" ? "The page's requirements are written." : "Ours kept." } };
        case "none": { const k = `${body.id}:${body.field}`; if (body.undo) this.noneFields.delete(k); else this.noneFields.add(k); return { data: { state: "done", note: body.undo ? "Taken back: the gap is open again." : "Closed: its page has none of this.", ids: [body.id] } }; }
        case "text":
          if (method === "GET") return { data: { skips: this.skips, scan: null } };
          return { data: { skips: this.skips, scan: { host, checked: 3, pages: 3, partial: false, repeated: [{ text: "Add to cart", pages: 3 }, { text: "Free shipping over $50", pages: 3 }], auto: [], at: "" } } };
        case "text-skip": this.skips = [...this.skips.filter((s) => !((body.remove as string[]) ?? []).includes(s)), ...((body.add as string[]) ?? [])]; return { data: { skips: this.skips, scan: null } };
        case "settings": s.pattern = String(body.pattern); s.render = body.render ? 1 : 0; return { data: { saved: true } };
        case "off": s.status = "off"; return { data: { status: "off" } };
        case "reopen": s.status = "draft"; return { data: { status: "draft" } };
      }
    }
    const bs = path.match(/^brand-sites\/(\d+)(?:\/(products|pages|move|to-own|bundles-none))?$/);
    if (bs) {
      const b = this.brands.find((x) => x.id === Number(bs[1]))! as (typeof this.brands)[number] & { moves?: { from: string; to: string; n: number; role: string }[] };
      if (bs[2] === "move") { b.moves = []; return { data: { done: 2, brand: b } }; }
      if (bs[2] === "to-own") { const s = b.sites.find((x) => x.host === body.from)!; const n = s.better; s.better = 0; return { data: { done: n, brand: b } }; }
      if (bs[2] === "bundles-none") { const n = b.bundles_none; b.bundles_none = 0; return { data: { done: n, brand: b } }; }
      if (!bs[2] && method === "POST" && body.remove) { b.sites = b.sites.filter((x) => x.host !== body.remove); return { data: { brand: b, find: null, marked: 0, left: 0 } }; }
      if (!bs[2] && method === "POST") {
        if (body.website !== undefined) b.website = String(body.website);
        if (body.main !== undefined) { // as BrandSites::save(): listed as the maker's; the website it replaces leaves the list when nothing links there
          const was = b.website.replace(/^https?:\/\/(www\.)?/, "").replace(/\/$/, "");
          b.website = String(body.main);
          b.url = `https://www.${String(body.main)}/`;
          b.sites = b.sites.filter((x) => x.host !== was || x.saved || x.n > 0);
          (body.roles ??= {}) as Record<string, string>;
          (body.roles as Record<string, string>)[String(body.main)] = "official";
        }
        if (body.gone !== undefined) b.gone = !!body.gone;
        for (const [host, role] of Object.entries((body.roles ?? {}) as Record<string, string>)) {
          const s = b.sites.find((x) => x.host === host);
          if (s) Object.assign(s, { role: role === "unknown" ? "" : role, saved: role !== "unknown", why: "" }); else b.sites.push({ host, n: 0, read: 0, unread: 0, failed: 0, unverified: 0, better: 0, bundles: 0, open: 0, role, why: "", saved: true, map: "", shared: 0 });
        }
        return { data: { brand: b, find: null } };
      }
      if (bs[2] === "products") {
        const g = url.searchParams.get("group") ?? "work";
        const mine = b.id === 20 ? this.pages : [];
        const rows = mine.filter((p) => (g === "all" ? true : g === "nopub" ? !!p.noPage : g === "work" ? ["open", "broken", "none", "wrong"].includes(this.group(p)) : false))
          .map((p) => { const r = this.row(p, ""); return { ...r, op_group: undefined, op_conf: undefined, op_wrong: undefined, op_wrong_note: undefined, bs: { kind: "site" }, groups: ["all"], shared: null }; });
        return { data: { group: g, rows, total: rows.length, page: 1, per_page: 50, brand: b } };
      }
      if (bs[2] === "pages") {
        const host = url.searchParams.get("host") ?? "";
        if (this.readsLeft > 0) { this.readsLeft--; return { data: { pending: true, hosts: [host || "acme.example"], host: host || "acme.example", reading: { at: "", source: "sitemap", page: 2 } } }; }
        const ids = url.searchParams.getAll("ids[]").map(Number);
        const known: Record<number, { url: string; name: string; score: number; why: string }> = {
          4004: { url: "https://acme.example/cable-10", name: "Cable 10 ft", score: 88, why: "its name names it" },
          4001: { url: "https://acme.example/synth-one", name: "Synth One", score: 62, why: "a weak match" },
        };
        const items = url.searchParams.get("list") === "0" ? null : [{ url: "https://acme.example/cable-10", name: "Cable 10 ft" }, { url: "https://acme.example/synth-one", name: "Synth One" }, { url: "https://acme.example/drum-one", name: "Drum One" }];
        return { data: { hosts: [host], host: host || "acme.example", source: "sitemap", blocked: false, base: "https://acme.example/", items, cards: [], matches: Object.fromEntries(ids.map((id) => [id, known[id] ?? null])) } };
      }
    }
    return null;
  }
}
