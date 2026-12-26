#!/usr/bin/env bash
# Runs the React UI toolchain outside the web root, so node_modules never sits
# where nginx could serve it: mirrors the UI sources to a workspace, runs npm
# there, and copies back what belongs in the plugin (build/, package-lock.json).
#
#   scripts/ui.sh install | build | test | typecheck | check | e2e | e2e-same
#   scripts/ui.sh e2e-bundle <out.tgz> | e2e-keep <served.txt>
#
# e2e renders the Workbench tab's markup and assets with WP-CLI (needs this
# plugin active on the site; WB_VIEW=<file> tests a staged view) and runs the
# browser tests against it with mocked AJAX. A pass of the whole suite is kept with
# what it loaded; e2e-same says whether a run now would load exactly the same
# (tests/ui/e2e/inputs.mjs), which lets `mmi-git check` keep that pass.
#
# e2e-bundle packs the same run for another machine (tests/ui/e2e/bundle.mjs).
# After that machine passed the whole suite, e2e-keep keeps the pass as e2e does,
# from the list of files its test server sent, unless anything changed meanwhile.
set -euo pipefail
PLUGIN="$(cd "$(dirname "$0")/.." && pwd)"
WORK="${MMI_UI_WORKDIR:-$HOME/.cache/mmi-ui-build/$(basename "$PLUGIN")}"
mkdir -p "$WORK"
rsync -a --delete --exclude node_modules --exclude build \
  --include 'package.json' --include 'package-lock.json' --include 'tsconfig.json' --include 'vitest.config.mts' --include 'playwright.config.ts' \
  --include 'src/***' --include 'tests/' --include 'tests/ui/***' --include 'scripts/' --include 'scripts/build-ui.mjs' \
  --exclude '*' "$PLUGIN/" "$WORK/"
cd "$WORK"
if [ ! -d node_modules ] || [ package.json -nt node_modules ] || { [ -f package-lock.json ] && [ package-lock.json -nt node_modules ]; }; then
  # A changed package.json updates the lockfile; otherwise install exactly what it pins.
  if [ ! -f package-lock.json ] || [ package.json -nt package-lock.json ]; then npm install --no-audit --no-fund; else npm ci --no-audit --no-fund; fi
  touch node_modules
  cp package-lock.json "$PLUGIN/package-lock.json"
fi

# Editors check tsconfig.json in the plugin and look for node_modules in its
# parent folders. Link the workspace's node_modules into the nearest one outside
# the web root ($HOME by default; MMI_UI_EDITOR_LINK="" to skip), so types and
# imports resolve in the editor too. An existing folder or foreign link is left alone.
EDITOR_LINK="${MMI_UI_EDITOR_LINK-$HOME/node_modules}"
if [ -n "$EDITOR_LINK" ] && case "$PLUGIN/" in "$(dirname "$EDITOR_LINK")"/*) true;; *) false;; esac; then
  if [ ! -e "$EDITOR_LINK" ] && [ ! -L "$EDITOR_LINK" ]; then
    ln -s "$WORK/node_modules" "$EDITOR_LINK"
  elif [ -L "$EDITOR_LINK" ] && [ "$(readlink "$EDITOR_LINK")" != "$WORK/node_modules" ] && [[ "$(readlink "$EDITOR_LINK")" == *"/mmi-ui-build/"* ]]; then
    ln -sfn "$WORK/node_modules" "$EDITOR_LINK"
  elif [ "$(readlink "$EDITOR_LINK" 2>/dev/null)" != "$WORK/node_modules" ]; then
    echo "note: $EDITOR_LINK exists and isn't this workspace's; editor type checks may not find the UI packages" >&2
  fi
fi

cmd="${1:-check}"
[ "$cmd" = install ] && exit 0
if [[ "$cmd" =~ ^e2e(-same|-bundle|-keep)?$ ]]; then
  SITE="$(cd "$PLUGIN/../../.." && pwd)"
  (cd "$SITE" && wp eval-file "$PLUGIN/tests/ui/harness/render-harness.php" 2>/dev/null) | grep '^{' > "$WORK/harness.json"
  export HARNESS_JSON="$WORK/harness.json" SITE_ROOT="$SITE" BUILD_DIR="$PLUGIN/build" SERVED_LOG="$WORK/served.txt" PASS_JSON="$WORK/e2e-pass.json"
  inputs() { node tests/ui/e2e/inputs.mjs "$@"; }
  if [ "$cmd" = e2e-same ]; then inputs same; exit; fi
  if [ "$cmd" = e2e-bundle ]; then
    { inputs hash; git -C "$PLUGIN" rev-parse HEAD; } > "$WORK/bundled.txt"
    node tests/ui/e2e/bundle.mjs "$2"
    exit
  fi
  if [ "$cmd" = e2e-keep ]; then
    cp "$2" "$SERVED_LOG"
    { read -r BEFORE; read -r COMMIT; } < "$WORK/bundled.txt"
    inputs save "$BEFORE" "$COMMIT"
    exit
  fi
  # Testing the kept pass's own inputs again: this run's result replaces it, whatever it is.
  case "$(inputs same)" in '{"same":true'*) rm -f "$PASS_JSON" ;; esac
  BEFORE="$(inputs hash)"
  COMMIT="$(git -C "$PLUGIN" rev-parse HEAD 2>/dev/null || true)"
  : > "$SERVED_LOG"
  # A free port each run: a fixed one failed as "already used" when another run, or a server a killed run left behind, held it.
  PORT="${PORT:-$(node -e 'const s=require("net").createServer().listen(0,"127.0.0.1",()=>{console.log(s.address().port);s.close();})')}"
  PORT="$PORT" npx playwright test "${@:2}"
  if [ $# -le 1 ] && [ -n "$COMMIT" ]; then # a filtered run proves only what it ran
    inputs save "$BEFORE" "$COMMIT" || echo "note: this pass is not kept for e2e-same" >&2
  fi
  exit 0
fi
npm run "$cmd"
if [ "$cmd" = build ] || [ "$cmd" = check ]; then
  mkdir -p "$PLUGIN/build"
  rsync -a --delete "$WORK/build/" "$PLUGIN/build/"
fi
