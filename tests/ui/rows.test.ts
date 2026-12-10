import { afterEach, describe, expect, it } from "vitest";
import { clampRows, pageFor, readRows, ROW_OPTIONS, saveRows } from "../../src/workbench/rows";

describe("rows per page", () => {
  afterEach(() => window.localStorage.clear());
  it("offers 25 to 500", () => {
    expect([...ROW_OPTIONS]).toEqual([25, 50, 100, 200, 500]);
  });
  it("takes only a size from the list", () => {
    expect(clampRows(500, 25)).toBe(500);
    expect(clampRows("200", 25)).toBe(200);
    expect(clampRows(1000, 25)).toBe(25);
    expect(clampRows(undefined, 50)).toBe(50);
  });
  it("keeps each table's size in this browser", () => {
    expect(readRows("titles", 25)).toBe(25);
    saveRows("titles", 500);
    saveRows("pages", 100);
    expect(readRows("titles", 25)).toBe(500);
    expect(readRows("pages", 50)).toBe(100);
    window.localStorage.setItem("mmi_wb_rows", "not json");
    expect(readRows("titles", 25)).toBe(25);
  });
  it("keeps the first row on screen when the size changes", () => {
    expect(pageFor(3, 25, 100)).toBe(1); // rows 51–75 → page 1 of 100s
    expect(pageFor(5, 25, 100)).toBe(2); // row 101 → page 2
    expect(pageFor(2, 500, 25)).toBe(21); // row 501 → page 21 of 25s
    expect(pageFor(1, 25, 500)).toBe(1);
  });
});
