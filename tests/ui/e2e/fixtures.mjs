/**
 * Playwright's test, waiting before each test while the machine is busy. Every spec imports `test` and `expect` from here.
 *
 * MMI_CHECK_PAUSE names a flag file. While it is there and fresh, the next test doesn't start, so the browsers sit
 * idle; the wait doesn't count toward the test's timeout. Whoever sets the flag touches it every few seconds: one
 * older than STALE_MS was left by a run that was killed and is ignored. Unset, nothing waits.
 *
 * Plain JavaScript: the UI's type check has no Node types. fixtures.d.mts says it offers what @playwright/test does.
 */
import { statSync } from "node:fs";
import { test as base } from "@playwright/test";

export * from "@playwright/test";

const FLAG = process.env.MMI_CHECK_PAUSE ?? "";
const STALE_MS = 60_000;
const LOOK_MS = 2_000;

function held() {
  try {
    return Date.now() - statSync(FLAG).mtimeMs < STALE_MS;
  } catch {
    return false; // no flag
  }
}

export const test = base.extend({
  quietMachine: [async ({}, use, testInfo) => {
    if (FLAG && held()) {
      const { timeout } = testInfo;
      const from = Date.now();
      testInfo.setTimeout(0);
      while (held()) await new Promise((done) => setTimeout(done, LOOK_MS));
      testInfo.setTimeout(timeout && timeout + Date.now() - from);
    }
    await use();
  }, { auto: true }],
});
