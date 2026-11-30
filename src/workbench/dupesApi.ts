/**
 * Duplicates' endpoints: admin-ajax actions in CanonicalCandidatesController.php, CanonicalOlderListings.php and DuplicateRulings.php,
 * checked against their own nonce (mmi_pipeline_canonical_candidates), which the page prints in
 * mmiWorkbench.duplicates and MMINonces keeps fresh.
 */
import { post, type FormValue } from "./api";
import type { BrandSuppliers, Collision, Group, KeepRule, Ruling } from "./dupesLogic";
import { page } from "./globals";

export const DUPES_NONCE_ACTION = "mmi_pipeline_canonical_candidates";

function call<T>(action: string, data: Record<string, FormValue> = {}): Promise<T> {
  return post<T>(action, data, undefined, { action: DUPES_NONCE_ACTION, value: page().mmiWorkbench?.duplicates?.nonce ?? "" });
}

/** A linked group's action: what happened, and the group as it is now (null: it's gone). */
export interface GroupChange { message: string; group: Group | null; old_group_key?: string }

/**
 * One group's ruling. one: kept is the listing customers see, hidden the duplicates behind it (any other listing
 * is a different product); different / leave: every listing stays as it is. keys: the group keys the row holds.
 * bulk: ticked in a list, not decided in the open group (refused if the kept listing went out of stock).
 */
export interface SettleItem {
  verdict: Ruling["verdict"];
  ids: number[];
  kept?: number;
  hidden?: number[];
  keys: string[];
  winners?: Record<string, number>;
  merge?: boolean;
  bulk?: boolean;
}
/** key: the first group key the item sent (its row's own key), so a batch's results find their rows. */
export interface Settled { key: string; verdict: Ruling["verdict"]; ids: number[]; kept: number; message: string; ruling: Ruling | null }
export interface SettleResult { settled: Settled[]; skipped: { ids: number[]; why: string }[] }

export const dupesApi = {
  /** Brand + name matches across the supplier feeds (cached 10 minutes; fresh rescans). */
  candidates: (fresh: boolean) => call<{ groups: Group[] }>("mmi_scan_duplicate_candidates", { force_refresh: fresh ? 1 : 0 }),
  /** Linked groups, plus same-MPN, same-title and older-listing groups (one request: the ≤2 auto-fired limit). */
  existing: (fresh: boolean) => call<{ groups: Group[] }>("mmi_scan_existing_canonical_groups", { force_refresh: fresh ? 1 : 0 }),
  collisions: (fresh: boolean) => call<{ groups: Collision[] }>("mmi_scan_pk_collisions", { force_refresh: fresh ? 1 : 0 }),

  /** Settle up to SETTLE_BATCH groups: link them as one product, or rule them different products or left as they are. */
  settle: (items: SettleItem[]) => call<SettleResult>("mmi_dupes_settle", { items: JSON.stringify(items) }),
  /** Reopen a different-products or left-as-is ruling (a link reopens with unlink). */
  reopen: (rulingId: string) => call<{ message: string }>("mmi_dupes_reopen", { ruling: rulingId }),
  /** Which listing customers see when nobody has picked one. */
  keepRule: (rule: KeepRule) => call<{ rule: KeepRule }>("mmi_dupes_keep_rule", { rule }),
  /** The supplier a brand's groups open with ("" clears it); answers every brand's. */
  brandSupplier: (brand: string, supplier: string) => call<{ brands: BrandSuppliers }>("mmi_dupes_brand_supplier", { brand, supplier }),

  applyWinners: (canonicalId: number, winners: Record<string, number>) =>
    call<GroupChange>("mmi_canonical_apply_field_winners", { canonical_product_id: canonicalId, field_winners: JSON.stringify(winners) }),
  makeCanonical: (canonicalId: number, newCanonicalId: number) =>
    call<GroupChange>("mmi_canonical_reassign_canonical", { canonical_product_id: canonicalId, new_canonical_id: newCanonicalId }),
  removeMember: (canonicalId: number, memberId: number) =>
    call<GroupChange>("mmi_canonical_remove_group_member", { canonical_product_id: canonicalId, member_product_id: memberId }),
  unlink: (canonicalId: number) => call<GroupChange>("mmi_canonical_unlink_group", { canonical_product_id: canonicalId }),

  /** Older listings, up to 25 groups a request. */
  linkOlder: (groupKeys: string[]) => call<{ linked: number; skipped: Record<string, string> }>("mmi_link_older_listings", { group_keys: groupKeys }),

  /** The scan switch. */
  setEnabled: (on: boolean) => call<{ enabled: boolean }>("mmi_toggle_duplicate_products", { enabled: on ? "1" : "" }),
};

/** Older listings go 25 groups to a request, so a whole catalog can't outrun one. */
export const OLDER_BATCH = 25;
/** Rulings go 25 to a request (MMI_DUPES_SETTLE_BATCH). */
export const SETTLE_BATCH = 25;
