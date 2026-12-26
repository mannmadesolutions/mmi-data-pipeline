// Packs a browser-test run for another machine (scripts/ui.sh e2e-bundle): the tests, the build, the rendered page and
// the site files the test server may send. AJAX is mocked, so that machine needs no WordPress and no database.
//   HARNESS_JSON=… SITE_ROOT=… BUILD_DIR=… node bundle.mjs <out.tgz>
// In it: tools/ (package.json and a lockfile holding only Playwright), work/ (the tests as scripts/ui.sh lays them out,
// harness.json, site/). Beside it, <out.tgz>.files.json: { "<served path>": sha256 }, to hold against what was served.
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { cpSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, extname, join } from "node:path";

const { HARNESS_JSON, SITE_ROOT, BUILD_DIR } = process.env;
const OUT = process.argv[2];
const TYPES = new Set([".js", ".css", ".woff", ".woff2", ".png", ".svg", ".gif"]); // what serve.mjs sends
const PLAYWRIGHT = /(^|\/)node_modules\/(@playwright\/test|playwright|playwright-core|fsevents)$/;

const stage = mkdtempSync(join(tmpdir(), "ui-e2e-bundle-"));
try {
  const page = readFileSync(HARNESS_JSON, "utf8").replaceAll("\\/", "/");
  const plugins = [...new Set([...page.matchAll(/wp-content\/plugins\/([\w-]+)/g)].map((m) => m[1]))];
  const files = {};
  const take = (path) => {
    for (const entry of readdirSync(join(SITE_ROOT, path), { withFileTypes: true })) {
      const at = `${path}/${entry.name}`;
      if (entry.isDirectory()) {
        if (entry.name !== "node_modules" && !entry.name.startsWith(".")) take(at);
      } else if (entry.isFile() && TYPES.has(extname(entry.name))) {
        const data = readFileSync(join(SITE_ROOT, at));
        mkdirSync(join(stage, "work/site", dirname(at)), { recursive: true });
        writeFileSync(join(stage, "work/site", at), data);
        files[`/${at}`] = createHash("sha256").update(data).digest("hex");
      }
    }
  };
  ["wp-includes", "wp-admin/css", "wp-admin/js", ...plugins.map((p) => `wp-content/plugins/${p}`)].forEach(take);

  for (const path of ["package.json", "tsconfig.json", "playwright.config.ts", "src", "tests/ui"]) cpSync(path, join(stage, "work", path), { recursive: true });
  cpSync(BUILD_DIR, join(stage, "work/build"), { recursive: true });
  cpSync(HARNESS_JSON, join(stage, "work/harness.json"));

  const lock = JSON.parse(readFileSync("package-lock.json", "utf8"));
  const root = { name: "ui-e2e-tools", version: "1.0.0", private: true, devDependencies: { "@playwright/test": lock.packages["node_modules/@playwright/test"].version } };
  const packages = Object.fromEntries(Object.entries(lock.packages).filter(([path]) => PLAYWRIGHT.test(path)));
  mkdirSync(join(stage, "tools"));
  writeFileSync(join(stage, "tools/package.json"), JSON.stringify(root, null, 1));
  writeFileSync(join(stage, "tools/package-lock.json"), JSON.stringify({ name: root.name, version: root.version, lockfileVersion: lock.lockfileVersion, requires: true, packages: { "": root, ...packages } }, null, 1));

  execFileSync("tar", ["-czf", OUT, "-C", stage, "tools", "work"]);
  writeFileSync(`${OUT}.files.json`, JSON.stringify(files));
} finally {
  rmSync(stage, { recursive: true, force: true });
}
