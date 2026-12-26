// What a browser-test run loads, so a commit that changes none of it can keep the last pass (scripts/ui.sh e2e-same,
// asked by `mmi-git check`). AJAX is mocked, so the page, the files serve.mjs sends, the build and the tests are all
// a run reads of the plugin.
//   node inputs.mjs hash                                 print the hash of everything but the served files
//   node inputs.mjs save <hash before the run> <commit>  after a full pass: keep it, unless something changed during it
//   node inputs.mjs same                                 {"same", "commit", "why"} against the kept pass
// Run in the workspace, with HARNESS_JSON, SITE_ROOT, BUILD_DIR (the plugin's build/), SERVED_LOG and PASS_JSON set.
import { createHash } from "node:crypto";
import { existsSync, readdirSync, readFileSync, statSync, writeFileSync } from "node:fs";
import { join } from "node:path";

const { HARNESS_JSON, SITE_ROOT, BUILD_DIR, SERVED_LOG, PASS_JSON } = process.env;
const sha = (data) => createHash("sha256").update(data).digest("hex");
const files = (path) => !existsSync(path) ? [] : !statSync(path).isDirectory() ? [path]
  : readdirSync(path).sort().flatMap((name) => files(join(path, name)));

/** Hash per part, so a difference can be named. Nonces, the page's clock (10 digits) and ?ver= change with no change to what is tested. */
function parts() {
  const page = readFileSync(HARNESS_JSON, "utf8").replace(/\b[0-9a-f]{10}\b/g, "").replace(/([?&]ver=)[^"'&\\]+/g, "$1");
  const tree = (...paths) => sha(paths.flatMap(files).map((f) => `${sha(readFileSync(f))} ${f}\n`).join(""));
  return {
    "the rendered page": sha(page),
    "the build": tree("build", BUILD_DIR),
    "the tests or src/": tree("src", "tests/ui/e2e", "playwright.config.ts"),
    "the test packages": sha(readFileSync("package-lock.json") + process.version),
  };
}

const [cmd, before, commit] = process.argv.slice(2);
if (cmd === "hash") console.log(sha(JSON.stringify(parts())));
if (cmd === "save") {
  const now = parts();
  const served = {};
  let moved = sha(JSON.stringify(now)) !== before;
  for (const line of readFileSync(SERVED_LOG, "utf8").split("\n").filter(Boolean)) {
    const [hash, path] = [line.slice(0, line.indexOf(" ")), line.slice(line.indexOf(" ") + 1)];
    if (path in served && served[path] !== hash) moved = true;
    served[path] = hash;
  }
  if (!moved && Object.keys(served).length) writeFileSync(PASS_JSON, JSON.stringify({ commit, parts: now, served }));
}
if (cmd === "same") {
  const say = (why, passed = "") => { console.log(JSON.stringify({ same: !why, commit: passed, why })); process.exit(0); };
  if (!existsSync(PASS_JSON)) say("no full pass is kept to compare with");
  const pass = JSON.parse(readFileSync(PASS_JSON, "utf8"));
  const now = parts();
  const part = Object.keys(now).find((k) => now[k] !== pass.parts[k]);
  if (part) say(`${part} changed since ${pass.commit.slice(0, 7)}`);
  const file = Object.keys(pass.served).find((p) => {
    const f = join(SITE_ROOT, p);
    return (existsSync(f) && statSync(f).isFile() ? sha(readFileSync(f)) : "missing") !== pass.served[p];
  });
  say(file ? `${file} changed since ${pass.commit.slice(0, 7)}` : "", pass.commit);
}
