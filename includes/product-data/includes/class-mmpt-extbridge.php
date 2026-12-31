<?php
/**
 * Product Data's part of the MannMade Chrome extension, on the server (docs/VENDOR_BROWSER_EXTENSION_PLAN.md; owner
 * 2026-11-01: "Use Chrome for everything", mapping starts with a product, the live browser plan shelved).
 *
 * The extension is a dumb agent in the owner's Chrome: on a maker's page it draws a panel this class describes
 * (panel()), and sends the page as the browser shows it to be stored (snapshot()). Everything that decides
 * anything stays here: storing (PageStore), reading, Save's guards, writing products.
 *
 * Product first (phases 2–3): the panel shows one product's before/after on this page (ProductPreview::plan(), the
 * map editor's own preview), with Write to this product (ProductPreview::write_start(), Undo), picking a part on the
 * page (the live mapper, assets/js/live-mapper.js, bundled into the download with map-select.js and talking to
 * LiveMapper through /ext/map), and pictures and videos picked on the page (Pictures::pick(): the runner's normal
 * merge, add-only). Every Test, Save and Write sends the page as drawn, stored by the keep-better-copy rule.
 *
 * Moving through a site (protocol 3): a page picture can be vetoed for the product from its thumbnail
 * (PictureChoices), the page can be linked to a product of the site's brands (UrlQueue::set_one(), a verified
 * page replaced only on a second click, Undo), Next product with work on this site opens the next product's page
 * in the same tab (SiteGaps::matrix()), and Send this site sends a site that refuses the server from this tab
 * (Capture's calls through /ext/send).
 *
 * Auth: the extension's shell (MMI_Browser_Extension, shared library) holds the per-browser keys and the sign-in; this
 * module registers its part there with its routes (TOKEN_ROUTES), so a key signs in on them and nowhere else, and only
 * while the person has Rest::CAP. pair, tokens and revoke here are the shell's, kept at this module's old address. The extension sends no cookies (fetch credentials: 'omit'), so the
 * login cookie and its nonce check never meet the token.
 *
 * REST (Rest::NS):
 *   POST /ext/pair {label}          cookie: a new token for this browser (shown once)
 *   GET  /ext/tokens                cookie: this person's connected browsers
 *   POST /ext/revoke {id}           cookie: disconnect one
 *   POST /ext/hello                 token:  who is connected, the protocol
 *   POST /ext/page {url}            token:  the panel for a maker's page
 * The token routes are POST only: nginx and Cloudflare never cache a POST, and these requests carry no login cookie
 * for their caches' logged-in bypass to see.
 *   POST /ext/snapshot {url, html, dry}  token: store the page as drawn (dry: check only)
 *   POST /ext/map {url, op, …}            token: the live mapper's hello / test / save (LiveMapper)
 *   POST /ext/write {url, product, expect, html, dry}  token: store the page, then Write to this product
 *   POST /ext/undo {url, product, what}   token: undo the last write, picture run or videos added
 *   POST /ext/pictures {url, product, pictures, videos, html, dry, also}  token: picked pictures and videos to the product;
 *        also {id: [pictures]}: pictures for the page's other products (protocol 15)
 *        how replace: the pictures are the product's whole set, kept ones as "att:ID" (PictureSet); op how {how}: how the
 *        product follows its page. /ext/write takes a set too (gallery, how), and /ext/group one for several products
 *        op check {url, product, pictures}: which of these pictures the product has already (the merge's own rules), and on
 *        a page several products share which products read each one (owners) and their names (products)
 *   POST /ext/block {url, product, sel, html}  token: the product's block on this page, marked by a person ('' takes it away)
 *   POST /ext/veto {url, product, picture}  token: a page picture never goes on this product (PictureChoices)
 *   POST /ext/products {url, q}            token: products of the site's brands, to link this page to
 *   POST /ext/link {url, product, confirm, html, dry}  token: this page becomes the product's vendor URL
 *   POST /ext/next {url, product}          token: the site's next product with work on its page
 *   POST /ext/held {url, product}          token: the product in hand as this store shows it (reads only)
 *   POST /ext/scrape {url, product, dry}   token: from our product page, its linked page read again; answers with what it gives
 *   POST /ext/send {url, op, …}            token: Send this site (op site / list / page / queue: Capture's routes)
 *   POST /ext/layout {url, op, part, …}    token: the page's layout's own part (plan §13 S2b): op plan (one slice of
 *        PartFill::layout_plan(), kept), write (to the layout's products the plan writes to, Undo), undo, confirm
 * Two windows, or two people, on the same thing (owner 2026-12-29): each request that replaces something says what its
 * window was shown (map `seen`, a pick's word from hello; write and pictures `had`, the product's pictures; disclaimer
 * `was`; assign's items' `was`), and is refused with 409 when that has changed since, instead of replacing it unseen. A
 * copy from before it sends none and isn't checked. Which other tabs of this browser are at work the extension asks them
 * itself (sw-part.js whoElse()).
 * dry=1 (the browser check's copy of the extension) on snapshot, write, pictures, veto, link, layout's write and send's
 * list / page / queue runs every check and changes nothing.
 *
 * A layout's picks (protocol 5, plan §13 S2b): on a page of a layout with 2+ pages the panel shows that layout's own
 * picks, how many of its pages each reads, and on request what writing it does to the layout's products, with Write,
 * Undo and Confirm. The product's heading carries Preview on the store (ProductPreview::signed_url(): the product
 * page with what this page gives it) and Open on the store.
 *
 * Protocol 6 (owner 2026-11-02, plan §13 F3): each before/after row opens picking for its part (ROW_PICK): the live
 * mapper on that part, or the picker for Pictures, Videos and Audio demos, in place of the two Pick buttons. Audio
 * demos (SoundCloud tracks and sets, named by SoundCloud's oEmbed) are a row, and the picker adds them add-only, Undo.
 * Headers: X-MMI-Ext-Protocol (PROTOCOL), X-MMI-Ext-Build (build(): the download it came from; an older one is told
 * to update), X-MMI-Ext-Version (the extension's version, kept with its key: a newer one disconnects this person's
 * browsers on older versions, retire_older()).
 * The extension's shell (MMI_Browser_Extension, shared library) owns the Chrome extension page, the download and the
 * Web Store package; this module is its part `product-data` (extension_files(): browser-extension/ and the mapper's two
 * scripts, carried under parts/product-data/), and adds the Reference library section to that page.
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ExtBridge {

	const PROTOCOL     = 15;
	const START_PAGES  = 5;                       // stored pages up to which a site's map starts by itself as the picker opens (starts_itself())
	const OWNERS_MAX   = 3;                       // brands a site may belong to that are offered at once (whose_site()); any other is searched for
	const SITE_OPS     = [ 'brands', 'main', 'site', 'offsite' ]; // mapping()'s operations on a brand's website and sites, on our product pages and makers' pages
	/** Protocol 12 asking (LayoutMaps: a layout's map, committed as a whole). */
	private static bool $v12 = false;                      // the panel description and routes the extension speaks (EXT_PROTOCOL in sw.js)
	/** Protocol 13 asking (one_list(): a product's parts listed once, for this product or its layout). */
	private static bool $v13 = false;
	/** Protocol 14 asking (owner 2026-11-15): every part in one order whatever its outcome, each row a form field with Undo, Redo and "not here"; the re-read a commit waits on as a progress bar; one store link. */
	private static bool $v14 = false;
	/** The copy asking is the current download (fresh()): it draws what this version of the panel describes. */
	private static bool $current = false;
	/** Owner 2026-12-06: a section's rows by tier (LayoutMaps::TIER_WORDS), as the panel groups them; `fold`: shut until opened. */
	const TIERS = [ [ 'id' => 'blocked', 'title' => 'Blocked' ], [ 'id' => 'hand', 'title' => 'Needs you' ], [ 'id' => 'auto', 'title' => 'Found automatically', 'fold' => true ], [ 'id' => 'option', 'title' => 'Optional', 'fold' => true ] ];
	/** With the layouts' chooser (owner 2026-12-17) a layout's parts are in the open, and the site's other steps are one fold under them. */
	const ELSEWHERE = [ [ 'id' => 'site', 'title' => 'Also to do on this site', 'fold' => true ] ];
	const UNLINKED_MAX = 50; // products marked as having no maker page in one press
	/** Protocol 13: the groups a part falls in, per scope: [ key, heading, folded ]. */
	const GROUPS = [
		'product' => [ [ 'change', 'Will change', false ], [ 'look', 'Needs a look', false ], [ 'done', 'Up to date', true ] ],
		'layout'  => [ [ 'fills', 'Fills products', false ], [ 'look', 'Needs a pick', false ], [ 'done', 'Nothing to fill', true ], [ 'only', 'This product only', true ] ],
	];
	const SHARED_OPEN_MAX = 4;                    // a page this few products use opens on the first of them (sharing_of()); more is a listing, which asks which
	const MIN_PROTOCOL = 1;                       // the oldest extension still answered
	/** The routes the extension's key signs in on (MMI_Browser_Extension, this module's part). */
	const TOKEN_ROUTES = [ 'hello', 'page', 'snapshot', 'map', 'write', 'undo', 'pictures', 'block', 'veto', 'products', 'link', 'next', 'send', 'layout', 'site', 'example', 'disclaimer', 'mapping', 'sitepart', 'held', 'scrape', 'library', 'layoutmap', 'reqpage', 'group', 'backup', 'assign', 'settings' ];
	const MAX_PRODUCTS = 20;                      // product rows in one panel
	const HELD_WORDS   = 40;                      // words of the product's text on the Finding the page card
	const ENDS_MAX     = 150;                     // blocks of a description the panel outlines on the page (block_ends())
	const ENDS_CHARS   = 40;                      // characters of each block's opening and closing words sent for that
	const SAME_TEXT    = 120;                     // opening characters of a description that must be on a page to count as its text
	const BUNDLED      = [ 'map-select.js', 'live-mapper.js' ]; // assets/js files this part of the extension carries
	const JOB_SHOWN    = 900;                     // seconds after a write or a read of its page that our product page still opens on it, with its answer
	const POLL_MS      = 4000;                    // the panel asks again this often while a write or picture run is under way
	const MAX_VIDEOS   = 20;
	const VIDEOS_META  = '_mmpt_ext_videos';      // videos the extension added to a product last { added[], at }, for Undo
	const AUDIO_META   = '_mmpt_ext_audio';       // audio demos the extension added to a product last { added[] keys, at }, for Undo
	const MAX_AUDIO    = 20;
	/** Protocol 6: a before/after row opens picking for its part (owner 2026-11-02: the rows, not buttons). */
	const ROW_PICK     = [ 'Description' => [ 'map', 'description' ], 'Pictures' => [ 'pictures', 'pictures' ], 'System requirements' => [ 'map', 'requirements' ], 'Features' => [ 'map', 'features' ], 'Manuals' => [ 'map', 'manual' ], 'Videos' => [ 'pictures', 'videos' ], 'Audio demos' => [ 'pictures', 'audio' ], 'Disclaimer' => [ 'map', 'disclaimer' ] ];
	/** Protocol 7: each row is a part with its criteria (the pick that reads it), committed to this product or the layout's products. */
	const ROW_PART     = [ 'Description' => 'description', 'Pictures' => 'pictures', 'System requirements' => 'requirements', 'Features' => 'features', 'Manuals' => 'manual', 'Videos' => 'videos', 'Audio demos' => 'audio', 'Disclaimer' => 'disclaimer' ];
	const DISCLAIMER_META = '_mmpt_ext_disclaimer'; // the disclaimer before a person typed one here { was, now, at }, for Undo
	const DISCLAIMER_MAX  = 1000;
	const PAGE_OK      = '_mmpt_page_ok';        // the address a person said is the product's own page (it leaves the check until the address changes)
	/** UrlReview's rating as a person reads it. It is evidence, not a verdict: right pages with short titles rate low too. */
	const MATCH_FINE   = 70;                      // from here it looks right
	const MATCH_DOUBT  = 40;                      // under this it is doubtful
	const MATCH_LIST   = 60;                      // under this it is on the site's check
	const MATCH_ROWS   = 200;
	const MATCH_WAIT_S = 12;                      // ratings worked out in one look; the rest are queued
	const LIKELY_MAX   = 3;                       // pages suggested for a product
	/** Words an address carries that name nothing. */
	const SLUG_STOP    = [ 'for', 'the', 'and', 'by', 'of', 'with', 'in', 'to', 'a', 'an', 'html', 'php', 'en', 'us', 'product', 'products' ];
	const VETOES_META  = '_mmpt_ext_vetoes';      // pictures vetoed from the panel { rules[], at }, for Undo
	const LINK_META    = '_mmpt_ext_link';        // the page this panel linked the product to { url, was, was_verified, at }, for Undo
	const UNDO_DAYS    = 1;                       // a link's Undo is offered this long
	const SEARCH_MAX   = 12;
	const CHECK_MAX    = 60;                      // page pictures one picker check compares with the product's
	const SITE_CACHE_S = 600;                     // the site section, per site and map stamp (plan §13 S1)
	const SITE_POLL_MS = 8000;
	const HOME_CACHE_S = 600;                     // the site's home view's numbers (home_data()), per site and what they are built from
	const HOME_BUSY_S  = 30;                      // the same while the site's map runs: a few polls share them, and they follow its progress
	const RECHECK_STALL_S = 900;                  // recheck_wait(): no page read this long (and not paused for load) is said as a warning
	const RECHECK_AGAIN_S = 120;                  // a re-read that stopped part-way is queued again once the runner has been idle this long                    // the panel asks again this often while the site's map is started or its layouts grouped
	const LAYOUT_S     = HOUR_IN_SECONDS;         // a layout part's plan (what writing it does), per pick and stored pages
	const REVIEW_MAX   = 300;                     // products a review names per outcome
	const EXAMPLE_CHARS = 6000;                   // text an example shows per side
	const EXAMPLE_PICS  = 40;                     // pictures an example shows per side
	/**
	 * PartFill's decision for a product, as a person reads it (owner 2026-11-04: the report's language was "ambiguous at
	 * best"): [ tone, name, what it means, what to do ]. change: a commit writes it. look: it won't reach the product, and
	 * a person may want to know why. same: nothing needed. %s: the part, in lower case.
	 */
	const OUTCOMES = [
		'fill'          => [ 'change', 'Filled in', 'They have no %s now, so they get what their page gives.' ],
		'refresh'       => [ 'change', 'Rewritten', 'Their %s came from this site before. The new reading replaces it.' ],
		'maker'         => [ 'change', 'Replaced by the maker’s words', 'Their %s is other text. The maker’s own text replaces it.' ],
		'merge'         => [ 'change', 'Added to', 'They keep what they have, and get what they don’t have yet from their page.' ],
		'replace'       => [ 'change', 'Replaced', 'What their page gives replaces their %s.' ],
		'review'        => [ 'change', 'Sent to Review', 'Nothing changes on the product yet: a proposal waits in the Product Workbench’s proposals.' ],
		'not_read'      => [ 'look', 'Pick finds nothing on their pages', 'They keep what they have.', 'Open one of these pages, click the part in the panel and add to the pick.' ],
		'taken_once'    => [ 'look', 'Pictures taken from their page once already', 'A page’s pictures are taken only once, so these get nothing new from this pick.', 'To add more to one product, click Pictures on its page, then pick them for that product only.' ],
		'other_version' => [ 'look', 'Their page is about another version', 'They keep what they have.', 'If the page is the wrong one, link the right page to the product.' ],
		'in_place'      => [ 'look', 'Their page’s pictures can’t be used', 'Too few or too small, so they keep what they have.' ],
		'too_little'    => [ 'look', 'Too little text on their pages', 'The pick reads too little to use, so they keep what they have.', 'Check that the pick is on the text itself.' ],
		'no_page'       => [ 'look', 'No stored copy of their page', 'The store has nothing to read for them.', 'Open the page and use Store this page.' ],
		'no_card'       => [ 'look', 'Their page doesn’t name them', 'The page lists several products and none of its cards names this one.', 'Link a page of its own to the product, if it has one.' ],
		'same'          => [ 'same', 'Already the same', 'Their page gives exactly what they have.' ],
		'general_same'  => [ 'same', 'Already right without the pick', 'The pick doesn’t reach their pages, but the general reader finds nothing different from what they have. Nothing to do.' ],
		'kept'          => [ 'same', 'Keep their own', 'Product Data fills gaps and refreshes its own copy. It doesn’t replace what these have.' ],
		'person_picked' => [ 'same', 'A person chose their pictures', 'Those choices stay.' ],
		'locked'        => [ 'same', 'Locked', 'A person locked this field, so it is never written.' ],
		'skip'          => [ 'same', 'Left alone', 'Not published, excluded, or a person wrote their copy.' ],
		'none'          => [ 'same', 'Nothing to do', 'Their page gives nothing to write.' ],
	];
	/** A part's status on the product, in words (owner 2026-11-04: the coloured dots said neither what they meant nor what to do): tone, word, what it means and what to do. */
	const STATUS = [
		'add'     => [ 'kind' => 'change', 'word' => 'Will change', 'help' => 'Ticked, so a commit writes it. Untick it to leave it out.' ],
		'ok'      => [ 'kind' => 'ok', 'word' => 'No change needed', 'help' => 'The product has it and this page gives nothing new. Nothing to do.' ],
		'missing' => [ 'kind' => 'missing', 'word' => 'Missing', 'help' => 'The product has none, and nothing is read from this page. If it’s on the page, click the part and pick it.' ],
		'warn'    => [ 'kind' => 'review', 'word' => 'Goes to Review', 'help' => 'A commit sends a proposal to the Product Workbench’s proposals. The product doesn’t change until it’s approved.' ],
		'old'     => [ 'kind' => 'review', 'word' => 'From another page', 'help' => 'It was read from a page that is no longer this product’s. Check it, and correct it on the product’s edit screen if it’s wrong.' ],
		'auto'    => [ 'kind' => 'ok', 'word' => 'Automatic', 'help' => 'Done when the product page is shown. Nothing to commit.' ],
		'doubt'   => [ 'kind' => 'review', 'word' => 'Page in doubt', 'help' => 'Settle the page first: it may not be this product’s.' ],
		'away'    => [ 'kind' => 'review', 'word' => 'Kept on another page', 'help' => 'The page it’s on has to be stored, by you, with the part that applies picked. The server can’t read it, or hasn’t yet.' ],
		'copied'  => [ 'kind' => 'review', 'word' => 'Text from this page', 'help' => 'The product’s description is on this page. If this page is another product’s, that text is wrong too: use the right page, then commit Description from there to replace it.' ],
	];
	/** Owner 2026-12-08: the product statuses that mean what is read from the page isn't right: [ red word, what to do ]. The rest show OK. */
	const RED = [
		'missing' => [ 'Not found', 'Nothing is read from this page. Pick it, or mark it not on this product’s page.' ],
		'doubt'   => [ 'Wrong page?', 'This page may be another product’s. Settle the page first.' ],
		'old'     => [ 'Wrong page?', 'It was read from a page that is no longer this product’s.' ],
		'away'    => [ 'On another page', 'It is kept on another page: open that page and pick it there.' ],
	];
	/** Gap cells (SiteGaps) that mean work on the product's page: a write fills it (A), the page shows it and nothing reads it (S), only a mapped part writes it (P). */
	const WORK_CELLS   = [ 'A' => 'to write', 'S' => 'on the page, nothing reads it', 'P' => 'on the page, needs a part' ];
	const WORK_FIELDS  = [ 'images', 'description', 'features', 'os', 'manual', 'videos' ];
	const THUMBS       = 6;
	const HAS_MAX      = 12;  // items an open row lists of what the product has (evidence())
	const HAS_CHARS    = 240; // a text item's length there
	const HAS_KEY      = 12;  // an address path shorter than this finds too much on a page to outline (find_key())
	const SKIPS        = [
		'not_published' => 'It isn’t published, so Product Data leaves it alone.',
		'excluded'      => 'It is excluded in Rules, or not sold, so Product Data leaves it alone.',
		'manual'        => 'A person wrote its copy, so its page is never read over it.',
		'no_page'       => 'It is marked as having no vendor page.',
	];
	/** Pages that may hold the owner's own account details on a maker's site: never stored. */
	const PRIVATE_PATH = '#/(my-?account|account|login|log-in|signin|sign-in|register|cart|basket|checkout|wishlist|orders?)(/|$|\?)#i';
	/** Page-store statuses that mean the site refused or challenged the server (Capture::REFUSED's read side). */
	const REFUSED      = [ 'http_401', 'http_403', 'http_405', 'http_429', 'http_202', 'http_503' ];

	/** @var array<string,string[]> a site's page list, for this request */
	private static $pages = [];

	public static function register_hooks(): void {
		\MMI_Browser_Extension::init(); // keys, the sign-in and hello: the extension's shell, shared by every plugin with a part
		\MMI_Browser_Extension::register_part(
			[
				'id'       => 'product-data',
				'name'     => __( 'Product Data', 'mmi-data-pipeline' ),
				'ns'       => Rest::NS,
				'routes'   => self::TOKEN_ROUTES,
				'cap'      => Rest::CAP,
				'sites'    => [ '*' ], // a maker's site can't be known in advance: any page no other part claims (mmi-shared/browser-extension/sw.js partFor: a named host wins over '*' in any registration order)
				'protocol' => self::PROTOCOL,
				'legacy'   => true, // copies from before the shell send every call to these routes
				'files'    => [ __CLASS__, 'extension_files' ],
			]
		);
		add_action( 'rest_api_init', [ __CLASS__, 'routes' ] );
		add_action( 'mmi_browser_extension_sections', [ Library::class, 'render_section' ] ); // the shell's Chrome extension page
	}

	/* ── Routes ─────────────────────────────────────────────────────────── */

	public static function routes(): void {
		$admin = static fn() => current_user_can( Rest::CAP );
		$token = static fn() => \MMI_Browser_Extension::signed_in( Rest::CAP );
		register_rest_route( Rest::NS, '/ext/pair', [ 'methods' => 'POST', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'pair' ] ] );
		register_rest_route( Rest::NS, '/ext/tokens', [ 'methods' => 'GET', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'tokens' ] ] );
		register_rest_route( Rest::NS, '/ext/revoke', [ 'methods' => 'POST', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'revoke' ] ] );
		register_rest_route( Rest::NS, '/ext/hello', [ 'methods' => 'POST', 'permission_callback' => $token, 'callback' => [ __CLASS__, 'hello' ] ] );
		register_rest_route( Rest::NS, '/ext/page', [ 'methods' => 'POST', 'permission_callback' => $token, 'callback' => [ __CLASS__, 'page' ] ] );
		register_rest_route( Rest::NS, '/ext/snapshot', [ 'methods' => 'POST', 'permission_callback' => $token, 'callback' => [ __CLASS__, 'snapshot' ] ] );
		register_rest_route( Rest::NS, '/ext/map', [ 'methods' => 'POST', 'permission_callback' => $token, 'callback' => [ __CLASS__, 'map' ] ] );
		register_rest_route( Rest::NS, '/ext/write', [ 'methods' => 'POST', 'permission_callback' => $token, 'callback' => [ __CLASS__, 'write' ] ] );
		register_rest_route( Rest::NS, '/ext/undo', [ 'methods' => 'POST', 'permission_callback' => $token, 'callback' => [ __CLASS__, 'undo' ] ] );
		register_rest_route( Rest::NS, '/ext/pictures', [ 'methods' => 'POST', 'permission_callback' => $token, 'callback' => [ __CLASS__, 'pictures' ] ] );
		register_rest_route( Rest::NS, '/ext/library', [ 'methods' => 'POST', 'permission_callback' => $token, 'callback' => [ Library::class, 'ext' ] ] ); // the reference library: pages kept as they are read
		foreach ( [ 'veto', 'block', 'products', 'link', 'next', 'send', 'layout', 'site', 'example', 'disclaimer', 'mapping', 'sitepart', 'held', 'scrape', 'layoutmap', 'reqpage', 'group', 'backup', 'assign', 'settings' ] as $route ) {
			register_rest_route( Rest::NS, '/ext/' . $route, [ 'methods' => 'POST', 'permission_callback' => $token, 'callback' => [ __CLASS__, $route ] ] );
		}
	}

	/** POST /ext/pair {label}: the shell's pair under this module's old address (extension 1.1.x), with its protocol. */
	public static function pair( \WP_REST_Request $r ): \WP_REST_Response {
		$res  = \MMI_Browser_Extension::pair( $r );
		$data             = (array) $res->get_data();
		$data['protocol'] = self::PROTOCOL; // this module's, always: not the shell's if it ever sends one
		$res->set_data( $data );
		return $res;
	}

	/** GET /ext/tokens: the shell's list of this person's connected browsers. */
	public static function tokens(): \WP_REST_Response {
		return \MMI_Browser_Extension::tokens();
	}

	/** POST /ext/revoke {id}: the shell's disconnect. */
	public static function revoke( \WP_REST_Request $r ): \WP_REST_Response {
		return \MMI_Browser_Extension::revoke( $r );
	}

	/** POST /ext/hello: who this browser is connected as. */
	public static function hello( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$u = wp_get_current_user();
		return rest_ensure_response( [ 'user' => $u->display_name, 'site' => home_url(), 'protocol' => self::PROTOCOL, 'page' => \MMI_Browser_Extension::page_url(), 'parts' => \MMI_Browser_Extension::parts_for_user() ] );
	}

	/** An extension older than MIN_PROTOCOL is told to update instead of being half answered. */
	private static function too_old( \WP_REST_Request $r ): ?\WP_REST_Response {
		$p = (int) $r->get_header( 'x_mmi_ext_protocol' );
		return $p >= self::MIN_PROTOCOL ? null : new \WP_REST_Response( [ 'message' => \MMI_Browser_Extension::update_help( 'This copy of the extension is too old.' ), 'update' => true ], 426 );
	}

	/* ── The panel ──────────────────────────────────────────────────────── */

	/** POST /ext/page {url, product}: the panel for this page, about one of its products when there is one. */
	public static function page( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		return rest_ensure_response( self::panel( (string) $r->get_param( 'url' ), (int) $r->get_param( 'product' ), self::client( $r ) + [ 'site' => (bool) $r->get_param( 'site' ), 'look' => (bool) $r->get_param( 'look' ), 'title' => sanitize_text_field( (string) $r->get_param( 'title' ) ), 'drill' => sanitize_text_field( (string) $r->get_param( 'drill' ) ) ] ) );
	}

	const SEARCH_PAGE = 'These are search results. Open the page that has the product, and use that one.';

	/** A page of no brand's maker site, no product of ours and no site map: one a person may take a product's pictures and facts from (BackupSource). */
	private static function is_backup( string $url ): bool {
		$host = VendorMaps::host( $url );
		return ! LiveMapper::same_page( $url ) && ! self::proposed_for( $url ) && ! VendorMaps::get( $host ) && ! self::brands_for( $host ) && self::requirements_for( $url ) === '';
	}

	/** The product a person works on from a backup source: one Product Data may change, and they may edit. */
	private static function backup_product( int $id ): bool {
		return $id && get_post_type( $id ) === 'product' && ! in_array( ProductPreview::skip( $id ), [ 'not_published', 'excluded' ], true ) && current_user_can( 'edit_post', $id );
	}

	/** The panel on a backup source: the product to choose, then what can be taken for it. */
	private static function backup_panel( string $url, string $host, int $product, array $client ): array {
		$id      = self::backup_product( $product ) ? $product : 0;
		$notices = [];
		$actions = [];
		self::say_stale( $client, $notices, $actions );
		$sections = BackupSource::sections( $id );
		$out      = [ 'title' => self::store_name() . ' · ' . $host, 'href' => Module::workbench_url(), 'subtitle' => self::short_url( $url ) . ' · backup source', 'backup' => true, 'searching' => PictureSources::is_search( $url ), 'linkable' => ! BrandSites::is_shop( $host ) && ! preg_match( '/(?:^|\.)soundcloud\.com$/', $host ), 'product' => $id ]; // linkable: it may be a maker's site no brand lists yet
		if ( $id ) {
			$pics        = self::picture_state( $id );
			$out['back'] = [ 'label' => 'Another product', 'drill' => 'backup' ];
			if ( $pics['busy'] ) {
				$sections[0]['busy'] = $pics['text'];
				$out['poll']         = self::POLL_MS;
			} elseif ( $pics['text'] !== '' ) {
				$notices[] = [ 'kind' => 'ok', 'text' => $pics['text'] ];
			}
			if ( $pics['undo'] ) {
				$sections[0]['undo'][] = [ 'text' => 'Its pictures, as you last picked them.', 'action' => [ 'id' => 'undo-pictures', 'label' => 'Undo', 'kind' => 'undo', 'product' => $id, 'what' => 'pictures' ] ];
			}
			$aud = get_post_meta( $id, self::AUDIO_META, true );
			if ( is_array( $aud ) && ! empty( $aud['added'] ) ) {
				$sections[0]['undo'][] = [ 'text' => sprintf( 'You added %d audio demo(s) to this product.', count( (array) $aud['added'] ) ), 'action' => [ 'id' => 'undo-audio', 'label' => 'Undo', 'kind' => 'undo', 'product' => $id, 'what' => 'audio' ] ];
			}
			if ( UrlFinder::same_url( BackupSource::page( $id ), $url ) ) {
				$notices[] = [ 'kind' => 'ok', 'text' => 'This page is kept as the product’s page elsewhere.' ];
			}
			$actions[] = [ 'id' => 'open', 'label' => 'Open the product', 'kind' => 'open', 'href' => (string) get_permalink( $id ) ];
		} elseif ( $product ) {
			$notices[] = [ 'kind' => 'warn', 'text' => 'Product Data leaves that product alone (not published, or excluded), or you can’t edit it.' ];
		}
		return $out + [ 'notices' => $notices, 'sections' => $sections, 'actions' => $actions ];
	}

	/**
	 * POST /ext/backup {url, product, part, html, op}: the facts a person selected on a backup source's page. op check: before
	 * and after, nothing written; op write: what the same selection gives now is written. op keep: the page becomes the
	 * product's page elsewhere.
	 */
	public static function backup( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$url = self::page_url( (string) $r->get_param( 'url' ) );
		$id  = absint( $r->get_param( 'product' ) );
		if ( is_wp_error( $url ) || ! self::is_backup( $url ) || ! self::backup_product( $id ) ) {
			return new \WP_REST_Response( [ 'message' => is_wp_error( $url ) ? $url->get_error_message() : 'This page can’t be used as a backup source for that product.' ], 400 );
		}
		if ( (string) $r->get_param( 'op' ) === 'keep' ) {
			if ( PictureSources::is_search( $url ) ) {
				return new \WP_REST_Response( [ 'message' => self::SEARCH_PAGE ], 400 );
			}
			if ( ! $r->get_param( 'dry' ) ) {
				self::keep_elsewhere( [ $id => $url ] );
			}
			return rest_ensure_response( [ 'dry' => (bool) $r->get_param( 'dry' ), 'message' => 'Kept as the product’s page elsewhere.' ] );
		}
		$part = sanitize_key( (string) $r->get_param( 'part' ) );
		$new  = BackupSource::read( $id, $part, (string) $r->get_param( 'html' ) );
		if ( is_wp_error( $new ) ) {
			return new \WP_REST_Response( [ 'message' => $new->get_error_message() ], 409 );
		}
		if ( (string) $r->get_param( 'op' ) !== 'write' ) {
			return rest_ensure_response( [ 'part' => BackupSource::example( $id, $part, $new ) ] );
		}
		if ( ! $r->get_param( 'dry' ) ) {
			BackupSource::write( $id, $part, $new, $url );
		}
		return rest_ensure_response( [ 'dry' => (bool) $r->get_param( 'dry' ), 'message' => $r->get_param( 'dry' ) ? 'Checked, nothing written.' : BackupSource::PARTS[ $part ] . ' added to the product.', 'panel' => self::panel( $url, $id, self::client( $r ) ) ] );
	}

	/** Keeps each product's page elsewhere (checked by the caller), as one entry in the audit log. @param array<int,string> $pages product => address */
	private static function keep_elsewhere( array $pages ): void {
		foreach ( $pages as $id => $url ) {
			BackupSource::keep( $id, $url );
		}
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', 'product_data.backup_page', [ 'object_type' => 'product', 'details' => [ 'hosts' => array_values( array_unique( array_map( [ BrandSites::class, 'host' ], $pages ) ) ), 'ids' => array_keys( $pages ) ] ] );
		}
	}

	/** The extension asking: its protocol and the download it came from. @return array{protocol:int,build:string} */
	private static function client( \WP_REST_Request $r ): array {
		return [ 'protocol' => (int) $r->get_header( 'x_mmi_ext_protocol' ), 'build' => sanitize_key( (string) $r->get_header( 'x_mmi_ext_build' ) ) ];
	}

	/** What the asking extension speaks, set once before any panel is drawn (store_panel() for our own products, panel() for every other page). */
	private static function asking( array $client ): void {
		self::$v12 = (int) $client['protocol'] >= 12; // the layout's map commits its parts, the site's picks with them
		self::$v13 = (int) $client['protocol'] >= 13; // the product's parts once, for this product or its layout
		self::$v14 = (int) $client['protocol'] >= 14; // the parts as a form in one order, with Undo / Redo / not here; the re-read as a bar
		self::$current = self::fresh( $client );
	}

	/** The asking copy is the current download (its build is the store's): what it draws can't be told by protocol, which the store hands out (sw.js). */
	private static function fresh( array $client ): bool {
		return ( $client['build'] ?? '' ) !== '' && $client['build'] === \MMI_Browser_Extension::build();
	}

	/**
	 * The panel as data. Protocol 1: { title, subtitle, notices[{kind,text}], sections[{title, rows[{label, value,
	 * state, href}], text}], actions[{id, label, kind, primary, href}] }. Protocol 2 adds: a section's own `actions`
	 * and `busy` line, a row's `action` (clicking it) and `thumbs` (picture addresses), and `poll` (ask again in ms).
	 * The extension draws text as text and opens links only to this site. Action kinds: snapshot (store the page as
	 * drawn), open (href in a new tab), reload, and in protocol 2 focus {product}, write {product, expect}, undo
	 * {product, what}, map (the picker), pictures {product} (pick pictures and videos). Protocol 9 (owner 2026-11-04: the
	 * commit bar, the section's buttons and the footer "have competing actions"): one footer. A section's `commit` draws
	 * there and opens the review; `more` and the panel's `actions` that aren't primary go in its More list, each with a
	 * `help` line; `undo` [{text, action}] lists what can be put back; a row's `status` {kind, word, help} says its state
	 * in words, and `key` explains them. Protocol 10 (owner 2026-11-04: on one of our product pages, link and map in reverse):
	 * store_panel(), with a row's `brand`, `site` and a match's `store`, `empty`, `marked`, and the `hand` action.
	 * Protocol 11: the site's map steps (steps_section()). Protocol 12 (owner 2026-11-15): on a page of a layout, its map
	 * (template_section(), LayoutMaps), with a row's `also` (layoutnone) and the section's layoutcommit; the footer's
	 * commit is for this product only there. Protocol 13 (owner 2026-11-15): on a product's page, one_list(): each part
	 * once (`parts`, `scopes`, `groups`), `check`, `progress`, `links`, `undo`, `busy` and `commit` {product, layout};
	 * no ticks, no layout or steps sections, no "This page" section.
	 * $product: the product to show (one that uses this page); 0 = the only one, when there is only one.
	 */
	public static function panel( string $raw, int $product = 0, array $client = [ 'protocol' => self::PROTOCOL, 'build' => '' ] ): array {
		$own = (int) $client['protocol'] >= 10 ? self::store_product( $raw ) : 0;
		$set = self::fresh( $client ) ? [ 'settings' => self::settings_view() ] : [];
		if ( $own ) {
			return self::store_panel( $own, $raw, $client ) + $set;
		}
		self::asking( $client );
		$url = self::page_url( $raw );
		if ( is_wp_error( $url ) ) {
			return [ 'title' => self::store_name(), 'subtitle' => '', 'notices' => [ [ 'kind' => 'error', 'text' => $url->get_error_message() ] ], 'sections' => [], 'actions' => [] ];
		}
		$out = self::site_panel( $raw, $url, $product, $client );
		if ( self::fresh( $client ) && empty( $out['back'] ) ) { // a view opened from a row is about that row
			$whose = self::whose_site( $url, (int) ( $out['product'] ?? 0 ) );
			if ( $whose['fold'] ) {
				$out['sections'][] = $whose;
			} else {
				array_unshift( $out['sections'], $whose ); // nothing can be linked here until a person says whose site it is
			}
		}
		return self::seo_home( $out, $url ) + $set;
	}

	/**
	 * A brand's home page that refused the server, whose copy MMI SEO waits for to write the brand's page from (seam
	 * `mmi_seo_brand_page_wanted`; owner 2026-12-31: it was one of More's actions): Store this page is the panel's
	 * button, and once it is stored, the next such brand's home page, which opens in a tab beside this one.
	 */
	private static function seo_home( array $out, string $url ): array {
		$want = empty( $out['back'] ) ? apply_filters( 'mmi_seo_brand_page_wanted', null, $url ) : null;
		if ( ! is_array( $want ) ) {
			return $out;
		}
		if ( ! $want['stored'] ) {
			$text = sprintf( '%s’s SEO is written from this home page, and the site refuses the server. Close any pop-up here, then press Store this page.', $want['brand'] );
			$main = [ 'id' => 'store', 'label' => 'Store this page', 'help' => 'Keeps a copy of the page as you see it now, for the store to read.', 'kind' => 'snapshot' ];
		} elseif ( $want['next'] ) {
			$text = sprintf( '%s’s home page is stored. Its SEO source is read from this copy within minutes.', $want['brand'] );
			$main = [ 'id' => 'seonext', 'label' => sprintf( 'Next: %s (%d left)', $want['next']['brand'], $want['left'] ), 'help' => 'Opens the next brand’s home page the server couldn’t read.', 'kind' => 'hand', 'op' => 'visit', 'url' => $want['next']['url'], 'product' => 0, 'title' => '' ];
		} else {
			$text = sprintf( '%s’s home page is stored, and it was the last one MMI SEO waited for.', $want['brand'] );
			$main = null;
		}
		$out['notices'][] = [ 'kind' => $want['stored'] ? 'ok' : 'info', 'text' => $text ];
		if ( $main ) {
			$rest           = array_column( array_filter( $out['actions'], static fn( $a ) => ( $a['id'] ?? '' ) !== $main['id'] ), null, 'label' ); // the button it takes over from is often one of More's as well
			$out['actions'] = array_merge( [ $main + [ 'primary' => true ] ], array_map( static fn( $a ) => ( $a['id'] ?? '' ) === 'update' ? $a : array_merge( $a, [ 'primary' => false ] ), array_values( $rest ) ) );
		}
		return $out;
	}

	/** What the panel's Settings shows (owner 2026-12-26): the store's switches, and the Workbench's screen that has them too. */
	private static function settings_view(): array {
		return [ 'items' => [ LayoutMaps::auto_setting() ], 'note' => 'These are the store’s settings: they apply to everyone who uses the extension with it.', 'link' => [ 'label' => 'Settings in the Product Workbench', 'href' => Module::workbench_url( [ 'sec' => 'makers' ] ) ] ];
	}

	/** POST /ext/settings {url, key, on}: one of settings_view()'s switches, with the panel as it is after it. */
	public static function settings( \WP_REST_Request $r ): \WP_REST_Response {
		if ( sanitize_key( (string) $r->get_param( 'key' ) ) !== 'auto_commit' ) {
			return new \WP_REST_Response( [ 'message' => 'That setting isn’t known.' ], 400 );
		}
		$on = rest_sanitize_boolean( $r->get_param( 'on' ) );
		if ( empty( $r->get_param( 'dry' ) ) ) { // dry: the browser check changes nothing
			LayoutMaps::set_auto( $on );
		}
		return rest_ensure_response( [ 'message' => $on ? 'On: layouts whose pictures and description are found are committed by themselves.' : 'Off: every commit waits for you.', 'panel' => self::panel( (string) $r->get_param( 'url' ), (int) $r->get_param( 'product' ), self::client( $r ) + [ 'drill' => sanitize_text_field( (string) $r->get_param( 'drill' ) ) ] ) ] );
	}

	/** The panel on any page but our own ($url: page_url( $raw )): a maker's site, or a page a person takes facts from by hand. */
	private static function site_panel( string $raw, string $url, int $product, array $client ): array {
		$host   = VendorMaps::host( $url );
		$same   = LiveMapper::same_page( $url );
		$ids    = array_values( array_unique( array_merge( [], ...array_values( $same ) ) ) );
		$propos = array_values( array_diff( self::proposed_for( $url ), $ids ) );
		$brands = self::brands_for( $host );
		$map    = VendorMaps::get( $host );
		$twin   = $same ? (string) array_key_first( $same ) : $url;
		$stored = PageStore::row( $twin ) ?? PageStore::row( $url );
		$known  = $ids || $propos || $brands || $map;
		$v2     = (int) $client['protocol'] >= 2;
		$v3     = (int) $client['protocol'] >= 3;
		$v4     = (int) $client['protocol'] >= 4;
		$focus  = in_array( $product, $ids, true ) ? $product : ( count( $ids ) === 1 ? (int) $ids[0] : SharedPages::by_anchor( $ids, (string) wp_parse_url( $raw, PHP_URL_FRAGMENT ) ) );
		$drill  = (string) ( $client['drill'] ?? '' );
		LayoutMaps::auto_ask( $host, $map );
		$groups = count( $ids ) >= 2 && self::fresh( $client ) ? PageGroups::on( array_map( 'strval', array_keys( $same ) ) ) : []; // the ways to buy one product (owner 2026-12-16); group.js came with this download
		if ( $groups && ! in_array( $product, $ids, true ) && str_starts_with( $drill, 'group:' ) ) {
			$focus = 0; // back on the group from one of its products, whatever the address's anchor names
		}
		$kin = []; // the product in focus's other ways to buy: its way back is their view
		foreach ( $focus ? $groups : [] as $g ) {
			$kin = in_array( $focus, $g['ids'], true ) ? $g : $kin; // audit-ok: the few groups of one page
		}
		if ( $groups && ! $focus ) {
			$view = self::group_panel( $url, $host, $groups, $ids, $propos, $brands, $map, $stored, $client );
			if ( $view ) {
				return $view;
			}
		}
		if ( ! $focus && ! $groups && count( $ids ) >= 2 && count( $ids ) <= self::SHARED_OPEN_MAX && self::fresh( $client ) && $drill === '' && empty( $client['site'] ) ) {
			$focus = (int) self::sharing_of( $ids, 0 )['items'][0]['product']; // owner 2026-12-22: the page's first product, the others a press away at the top
		}
		if ( ! $ids && $v2 && ChoiceBundles::base_of( $url ) !== $url ) { // another page of a choice bundle's list of choices
			$listed = self::choice_list_panel( $url, $host, $product );
			if ( $listed ) {
				return $listed;
			}
		}

		$notices = [];
		$actions = [];
		self::say_stale( $client, $notices, $actions );
		$maker = ! $known ? self::requirements_for( $url ) : '';
		if ( ! $known && $maker === '' && self::fresh( $client ) ) { // owner 2026-12-17: a retailer's page, for what a person takes from it by hand
			return self::backup_panel( $url, $host, $product, $client );
		}
		if ( $maker !== '' ) {
			$notices[] = [ 'kind' => 'info', 'text' => 'This page keeps ' . $maker . '’s system requirements, and may list many products. Pick the part that applies to ours: only that part is read, for all of them.' ];
		} elseif ( ! $known ) {
			$notices[] = [ 'kind' => 'info', 'text' => 'No product uses this page, and this site isn’t one of a brand’s maker sites. Add the site under its brand’s Sites tab in the Product Workbench’s Makers to work on it here.' ];
		} elseif ( ! $ids && ! $propos && ( (int) $client['protocol'] < 11 || ! ( $brands || $map ) ) ) { // protocol 11: the site's steps say what to do here
			$notices[] = [ 'kind' => 'info', 'text' => 'No product uses this page as its vendor URL yet.' ];
		}
		if ( $map && ! $brands && $v3 && ! self::fresh( $client ) ) { // whose_site() asks it in place; our products' pages live here, but no brand names the site: Link can't be offered (2026-12-13, plugandmix.com)
			$notices[] = [ 'kind' => 'warn', 'text' => 'No brand has ' . $host . ' as its maker site, so this page can’t be linked to a product. Add the site under its brand’s Sites tab in the Product Workbench’s Makers; then Link this page to a product shows here.' ];
		}
		if ( $stored && in_array( (string) $stored['status'], self::REFUSED, true ) ) {
			$notices[] = [ 'kind' => 'warn', 'text' => 'This site refuses the server, so the readers have nothing from this page. Store this page gives them the page as you see it.' ];
		}

		$sections = [];
		$poll     = 0;
		$here     = $map ? MapTypes::layout_of( $host, $url ) : null; // owner 2026-11-03: say which layout the page is part of
		$lone     = self::fresh( $client ) && $map ? self::layout_asked( $drill, $here ) : null; // the layouts alone, one of them open (owner 2026-12-17), on a product's page too (2026-12-26); not a site's home, which has them in its own section
		if ( $lone !== null && ! self::home_data( $host, $map, self::site_busy( $host ) === '' )['layouts'] ) {
			$lone = null; // grouped again since the panel offered them: none left to choose
		}
		if ( $v2 && $focus && $lone === null ) {
			$sections[] = self::product_section( $host, $url, $focus, $poll, (int) $client['protocol'] >= 6, (int) $client['protocol'] >= 7 );
			$choice     = ChoiceBundles::section( $focus, $url ); // the buyer chooses what it holds: its list of choices
			if ( $choice ) {
				$sections[] = $choice;
			}
		}
		$layout = (int) $client['protocol'] >= 5 && $map && ! ( $focus && (int) $client['protocol'] >= 7 ) && ! self::$v12 ? self::layout_section( $host, $url ) : null; // protocol 7: the product's commit bar commits to the layout; 12: the layout's map does
		if ( $layout ) {
			$sections[] = $layout;
		}
		$site = $v4 && ( $brands || $map ) && ( ! $focus || ! empty( $client['site'] ) ); // a home, listing or unused page, or asked for
		$page = [
			'title' => 'This page',
			'rows'  => array_values(
				array_filter(
					[
						$v4 && ( $brands || $map ) ? self::layout_here_row( $here, (bool) $map, (bool) ( $ids || $propos ) ) : null,
						[ 'label' => 'Stored copy', 'value' => self::stored_text( $stored ), 'state' => self::stored_state( $stored ) ],
						$brands ? [ 'label' => 'Maker site of', 'value' => implode( ', ', $brands ), 'state' => '' ] : null,
						$site ? null : [ 'label' => 'Site map', 'value' => self::map_text( $map ), 'state' => $map && VendorMaps::status_of( $map ) === 'confirmed' ? 'ok' : '' ], // the site section says it, with Start
					]
				)
			),
			'text'  => '',
		];
		$v11   = (int) $client['protocol'] >= 11;
		$one   = self::$v13 && $focus && ! empty( $sections[0]['commit'] ); // protocol 13: one_list() says the layout, the steps and the page once (the site overview, when asked, follows)
		$ours  = $ids || $propos;
		$steps = ! $one && $v11 && ( $brands || $map ) ? MapSteps::of( $host ) : [];
		$tmpl  = ! $one && self::$v12 && $map && $here && (int) $here['pages'] >= 2 ? self::template_section( $host, $url, (int) $here['i'], $here, $steps, self::fresh( $client ) ) : null;
		$next  = ! $tmpl && $steps ? self::steps_section( $host, $url, $here, (bool) $focus && ! $site, $steps ) : null;
		$home  = $site && ! $focus && ! $tmpl && $maker === '' && self::fresh( $client ); // owner 2026-12-14: home(); this download draws a row's view and Back
		if ( self::fresh( $client ) && ( $tmpl || ( $lone !== null && ! $home ) ) ) { // a page of no layout (built like no other) has the others to choose from
			$tmpl = self::layouts_section( $host, $map, $here, $lone ?? (int) $here['i'], $tmpl );
			$busy = $tmpl ? self::site_busy( $host ) : '';
			if ( $busy !== '' ) { // a commit or a regrouping under way: the layouts follow it
				$tmpl['busy'] = $busy;
				$poll         = self::SITE_POLL_MS;
			}
			$poll = $tmpl ? self::wait_poll( $tmpl, $poll ) : $poll;
		}
		// Owner 2026-12-06 ("too much for a user to keep an eye on"): the site and its layouts, the products linked to this
		// address, then this page's layout's map with what needs a person first; each section folds.
		if ( $site && ! $home ) {
			$whole = self::mark_layout( self::site_section( $host, $poll, (int) $client['protocol'] >= 8 ), $here );
			if ( $focus ) { // the product's own Next is in the panel's More
				$whole['actions'] = array_values( array_filter( $whole['actions'], static fn( $a ) => $a['id'] !== 'next' ) );
			}
			if ( $tmpl || $next ) { // the step's button is the one to press; Next stays, plain
				$whole['actions'] = array_map( static fn( $a ) => array_merge( $a, [ 'primary' => false ] ), $whole['actions'] );
			}
			$status     = $map ? VendorMaps::status_of( $map ) : '';
			$sections[] = array_merge(
				$whole,
				[
					'id'    => 'site',
					'fold'    => $ours && empty( $client['site'] ), // on a product's page the site is context (open when asked for); on its home or a listing it is the work
					'summary' => trim( ( $brands ? 'Maker site of ' . implode( ', ', $brands ) . ' · ' : '' ) . (string) ( $whole['summary'] ?? '' ), ' ·' ),
					'badge' => isset( VendorMaps::STATUS_WORDS[ $status ] ) ? [ 'word' => VendorMaps::STATUS_WORDS[ $status ][0], 'kind' => VendorMaps::STATUS_WORDS[ $status ][1] ] : null,
					'rows'  => array_merge( $whole['rows'], self::page_rows( $page['rows'] ) ),
				]
			);
		} elseif ( ! $one && ! $home ) {
			$sections[] = $page + [ 'id' => 'page', 'fold' => true ];
		}

		$shares = (int) $client['protocol'] >= 15 && count( $ids ) >= 2 && ! ( $kin && count( $kin['ids'] ) >= count( SharedPages::members( $kin['url'] ) ) ) && $stored && $stored['status'] === 'ok' ? SharedPages::states( $twin, PageStore::read( (string) $stored['html_file'] ) ) : [];
		$sold   = $shares && SharedPages::kind_set( $twin ) === 'one'; // a person said the products are one product sold different ways: no blocks
		$switch = $shares && self::fresh( $client ); // the switch needs this copy's panel.js and sw-part.js (they send `kind`)
		if ( $shares && $focus ) {
			$sections[] = self::shares_section( $shares, $sold, $switch ) + [ 'id' => 'shares', 'fold' => true ];
		}
		$mine = []; // home(): the sections about this page, in the view its This page row opens
		$in     = $kin ? $kin['ids'] : ( $groups ? array_merge( [], ...array_column( $groups, 'ids' ) ) : [] ); // shown as their group's row, or on the view the back link opens
		if ( $in && ! $focus ) {
			$mine[] = self::groups_section( $groups );
			if ( ! $home ) {
				$sections[] = end( $mine );
			}
		}
		$sharing = $focus && count( $ids ) >= 2 && self::fresh( $client ); // owner 2026-12-22: the page's products are switched between at the top (sharing_of())
		$linked  = self::linked_section( array_values( array_diff( array_filter( array_merge( $ids, $propos ), static fn( $id ) => (int) $id !== $focus ), $in, $sharing ? $ids : [] ) ), $ids, $focus, $v2, $focus ? [] : $shares, $sold, $switch, ! $focus && (int) $client['protocol'] >= 3 && $brands && trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ) !== '' ); // the field on a page that may be a product's, not the maker's home
		if ( $linked && $home ) {
			$mine[] = $linked;
		} elseif ( $linked ) {
			$sections[] = $linked;
		}
		$onepage = $v3 && $brands ? self::onepage_section( $url, $ids, $focus, (string) ( $client['title'] ?? '' ) ?: (string) ( $stored['title'] ?? '' ), self::fresh( $client ) ) : null;
		if ( $onepage && ! $home ) {
			$sections[] = $onepage;
		}
		if ( $tmpl ) {
			$sections[] = $tmpl; // protocol 12: this page's layout's map, with its commit and the site's steps for it
		} elseif ( $next && ! $home ) { // home(): the next step is the footer's button
			$sections[] = $next;
		}
		$back = false;
		if ( $tmpl && $lone !== null && ! $home ) { // the layouts alone, opened from a row
			$sections = [ array_merge( $tmpl, [ 'fold' => false ] ) ];
			$back     = true;
		}
		if ( $home ) {
			[ 'sections' => $more, 'back' => $back ] = self::home( $host, $url, (string) ( $client['drill'] ?? '' ), $ids, $mine, $onepage, $map, $poll );
			$sections = array_merge( $sections, $more );
		}
		$side = self::fresh( $client ) && $brands && ! $focus && ! $back ? self::side_section( $url, $ids, $product, $poll ) : null; // owner 2026-12-17: a maker's other page may hold a product's best pictures
		if ( $side ) {
			$sections = array_map( static fn( $s ) => ( $s['title'] ?? '' ) === 'This site' ? array_merge( $s, [ 'id' => 'home', 'fold' => true ] ) : $s, $sections ); // the page is for picking from: the site is one press away
			array_unshift( $sections, array_diff_key( $side, [ 'product' => 1 ] ) );
		}

		if ( $known ) {
			$fresh     = $stored && $stored['status'] === 'ok';
			$actions[] = [ 'id' => 'store', 'label' => 'Store this page', 'help' => 'Keeps a copy of the page as you see it now, for the store to read.', 'kind' => 'snapshot', 'primary' => ! $focus && ( ! $fresh || (string) ( $stored['method'] ?? '' ) !== 'capture' ) && ( ! $v11 || $ids || $propos || ! $map ) ]; // protocol 11: a home or listing page isn't what a map reads
		}
		$list = Store::state( VendorCatalog::STATE . '_hosts' )[ $host ] ?? [];
		if ( $v3 && ( ( $stored && in_array( (string) $stored['status'], self::REFUSED, true ) ) || ! empty( $list['blocked'] ) || ( $map && VendorMaps::status_of( $map ) === 'refused' ) ) ) { // a refusing site, from any of its pages
			$actions[] = [ 'id' => 'send', 'label' => 'Send this site', 'kind' => 'send', 'primary' => true ];
		}
		if ( $v2 && $map && ! $focus ) {
			$actions[] = [ 'id' => 'map', 'label' => 'Pick a part on this page', 'help' => 'Choose what a part reads on this site’s pages.', 'kind' => 'map' ];
		}
		if ( $v3 && $brands && ! ( self::fresh( $client ) && ! empty( $linked['find'] ) ) ) { // the linked products' section has the field
			$actions[] = [ 'id' => 'link', 'label' => self::fresh( $client ) ? 'Link this page to a product, or pick its pictures here…' : 'Link this page to a product…', 'help' => self::fresh( $client ) ? 'Search for a product, then make this page its vendor page, or only take pictures from it.' : 'Makes this page the vendor page of a product you search for.', 'kind' => 'search', 'placeholder' => 'Product name, SKU or #ID' ];
		}
		if ( $v3 && ! $v4 && $map && ! $focus ) {
			$actions[] = [ 'id' => 'next', 'label' => 'Next product with work on this site →', 'kind' => 'next', 'product' => 0 ];
		}
		if ( $brands && self::$current ) {
			$actions[] = [ 'id' => 'assign', 'label' => 'Assign products to pages', 'help' => 'Lists the brand’s products beside the site’s own pages: link the ones with none, or change the page one has.', 'kind' => 'assign' ];
		}
		if ( (int) $client['protocol'] >= 9 && ( $brands || $map ) ) {
			$actions[] = [ 'id' => 'links', 'label' => 'Check this site’s product links', 'help' => 'Lists the products whose vendor page may be the wrong one, worst first, to confirm or correct.', 'kind' => 'links' ];
		}
		if ( $v4 && ! $site && ( $brands || $map ) ) {
			$actions[] = [ 'id' => 'thissite', 'label' => 'Show the site overview', 'help' => 'Lists the site’s pages, its layouts and the work left, here in the panel.', 'kind' => 'site' ];
		}
		if ( $brands || $map ) {
			$actions[] = [ 'id' => 'site', 'label' => 'Show this site in the Workbench', 'help' => 'Opens this site in the Product Workbench’s Makers, in a new tab.', 'kind' => 'open', 'href' => Module::workbench_url( [ 'site' => $host ] ) ];
		}
		if ( $maker !== '' ) {
			$picked = (bool) VendorMaps::kept_pick( $maker, $url );
			$others = array_map( static fn( $p ) => self::short_url( $p['src'] ), array_filter( VendorMaps::kept_pages( $maker ), static fn( $p ) => ! UrlFinder::same_url( $p['src'], $url ) ) );
			$rows   = [ [ 'label' => 'Read for its products', 'value' => $picked ? 'Your pick on this page' : 'Nothing yet: no part of this page is picked', 'state' => '' ] ];
			if ( $others ) {
				$rows[] = [ 'label' => 'Read with it', 'value' => implode( ', ', $others ), 'state' => '' ];
			}
			$sections[] = [ 'title' => 'System requirements for ' . $maker, 'text' => '', 'rows' => $rows ];
			$actions[]  = [ 'id' => 'map', 'label' => $picked ? 'Change the part' : ( $others ? 'Add the part from this page' : 'Pick the part that applies' ), 'help' => 'Opens the mapper on this page. The page is stored with your pick.', 'kind' => 'map', 'part' => 'requirements', 'primary' => true ];
		}
		self::req_page_section( $url, $host, $map, $ids, $focus, $client, $sections, $notices, $actions );
		$first = $side ? null : self::first_hand( $tmpl ?? $next );
		$every = self::fresh( $client ) && $map && ! $side && ( $home || $tmpl ) ? self::site_commit( $map, self::home_data( $host, $map, self::site_busy( $host ) === '' ) ) : null;
		$open  = $back ? ( array_values( array_filter( (array) ( $sections[0]['actions'] ?? [] ), static fn( $a ) => $a['id'] === 'layoutpage' ) )[0] ?? null ) : null;
		if ( $every ) { // owner 2026-12-26: the whole site in one press, whichever layout is open
			$first = $every;
		} elseif ( $open ) { // another layout is chosen: opening one of its pages is the footer's button, not a step of this page's
			$sections[0]['actions'] = [];
			$first                  = $open;
		}
		if ( $first ) { // owner 2026-12-06: the footer's button is the first thing that needs you
			$actions = array_merge( [ $first ], array_map( static fn( $a ) => ( $a['id'] ?? '' ) === 'update' ? $a : array_merge( $a, [ 'primary' => false ] ), $actions ) );
		}
		$out = [ 'title' => self::store_name() . ' · ' . $host, 'href' => Module::workbench_url( [ 'site' => $host ] ), 'subtitle' => self::short_url( $url ) . ( $here && (int) $here['pages'] >= 2 ? ' · Layout ' . self::letter( (int) $here['i'] ) : '' ), 'notices' => $notices, 'sections' => $sections, 'actions' => $actions, 'product' => $focus ?: (int) ( $side['product'] ?? 0 ) ];
		$out['place'] = self::place( $url, self::short_url( $url ), $host, $here && (int) $here['pages'] >= 2 ? 'Layout ' . self::letter( (int) $here['i'] ) : '', $here );
		$out['on'] = [ 'layout' => $here ? (int) $here['i'] : -1 ]; // for panel.js elsewhere(): which layout this window works on
		if ( $back ) {
			$out['back'] = [ 'label' => $home ? 'This site' : 'This page' ];
		} elseif ( $kin ) {
			$out['back'] = [ 'label' => sprintf( 'Your %d %s products', count( $kin['ids'] ), $kin['name'] ), 'drill' => 'group:' . $kin['key'] ];
		}
		if ( $one ) {
			$out = self::one_list( $out, $host, $url, $map && $here && (int) $here['pages'] >= 2 ? $here : null, $here, $stored );
		}
		if ( $sharing && ! $back ) { // the layouts are the site's, whichever product is in focus
			$out['sharing'] = self::sharing_of( $ids, $focus );
		}
		return $poll ? $out + [ 'poll' => $poll ] : $out;
	}

	/**
	 * Owner 2026-12-26 (uaudio.com, 8 layouts to commit and nothing to press): the line under the panel's title in parts,
	 * for panel.js placeOf(). $said, the maker's address as shown, starts with $host, which opens the site's home page, where
	 * the panel shows the whole site (a page's path after it, `tail`, is plain words); $layout, this page's layout in words,
	 * opens the site's layouts to choose from. `subtitle` stays for older copies.
	 * @return array<int,array{label:string,help?:string,url?:string,tail?:string,drill?:string}>
	 */
	private static function place( string $url, string $said, string $host, string $layout, ?array $here ): array {
		$at    = (array) wp_parse_url( $url );
		$tail  = str_starts_with( $said, $host ) ? substr( $said, strlen( $host ) ) : '';
		$place = [ [ 'label' => $host, 'tail' => $tail === '/' ? '' : $tail, 'url' => ( $at['scheme'] ?? 'https' ) . '://' . ( $at['host'] ?? '' ) . '/', 'help' => 'Open the site’s home page, where this panel shows the whole site' ] ];
		if ( $layout !== '' ) {
			$n       = LayoutMaps::tally( $host )['layouts'];
			$place[] = [ 'label' => $layout ] + ( $n ? [ 'drill' => $here && (int) $here['pages'] >= 2 ? 'layout:' . (int) $here['i'] : 'map', 'help' => sprintf( 'Show the site’s %s and what each one needs', self::counted( $n, 'layout', 'layouts' ) ) ] : [] );
		}
		return $place;
	}

	/**
	 * Owner 2026-12-22 (ayaicinc.com/m3-breakouts is the page of both MD/E and MLP): on a page several of our products
	 * use, the panel shows one of them, so it says at its top which they are and switches between them (panel.js
	 * sharingOf(), a `focus` each). Each is named by what tells it apart from the others: the words every title starts
	 * and ends with are left out ("AyaicWare MD/E (Download)" → "MD/E"), unless that leaves one with no name.
	 * @param int[] $ids the products whose vendor URL this page is
	 * @return array{text:string,items:array<int,array{product:int,label:string,title:string,current:bool}>}
	 */
	private static function sharing_of( array $ids, int $focus ): array {
		$titles = [];
		foreach ( array_slice( array_unique( array_filter( array_merge( [ $focus ], $ids ) ) ), 0, self::MAX_PRODUCTS ) as $id ) { // the one shown always among them
			$titles[ (int) $id ] = html_entity_decode( get_the_title( (int) $id ), ENT_QUOTES, 'UTF-8' );
		}
		asort( $titles, SORT_NATURAL | SORT_FLAG_CASE );
		$words = array_map( static fn( $t ) => preg_split( '/\s+/u', trim( $t ) ) ?: [], $titles );
		$lists = array_values( $words );
		$lead  = 0;
		while ( isset( $lists[0][ $lead ] ) && count( array_unique( array_map( static fn( $w ) => mb_strtolower( (string) ( $w[ $lead ] ?? "\0" ) ), $lists ) ) ) === 1 ) {
			++$lead;
		}
		$tail = 0;
		while ( isset( $lists[0][ count( $lists[0] ) - 1 - $tail ] ) && count( array_unique( array_map( static fn( $w ) => mb_strtolower( (string) ( $w[ count( $w ) - 1 - $tail ] ?? "\0" ) ), $lists ) ) ) === 1 ) {
			++$tail;
		}
		$short = array_map( static fn( $w ) => implode( ' ', array_slice( $w, $lead, max( 0, count( $w ) - $lead - $tail ) ) ), $words );
		if ( in_array( '', $short, true ) ) {
			$short = $titles; // "Rhodes V8" beside "Rhodes V8 Pro": a name of its own for each, or the whole titles
		}
		$twice = array_filter( array_count_values( $short ), static fn( $n ) => $n > 1 );
		$items = [];
		foreach ( $titles as $id => $title ) {
			$items[] = [ 'product' => $id, 'label' => $short[ $id ] . ( isset( $twice[ $short[ $id ] ] ) ? ' · #' . $id : '' ), 'title' => sprintf( '%s · #%d', $title, $id ), 'current' => $id === $focus ];
		}
		$text = sprintf( '%d of your products use this page', count( $ids ) );
		return [ 'text' => count( $items ) < count( $ids ) ? sprintf( '%s · %d listed', $text, count( $items ) ) : $text, 'items' => $items ];
	}

	/* ── One product sold several ways (owner 2026-12-16) ───────────────── */

	/**
	 * The panel on a page whose products are mostly the ways to buy one product, or a few: the group's own view (GroupPanel,
	 * drawn by group.js), or its groups as rows to open. Null when the page is better shown another way: the site's overview
	 * was asked for, it is the maker's home, its layout's map was opened, or most of its products are different ones (the
	 * panel then lists the groups beside them).
	 */
	private static function group_panel( string $url, string $host, array $groups, array $ids, array $propos, array $brands, ?array $map, ?array $stored, array $client ): ?array {
		$drill = (string) ( $client['drill'] ?? '' );
		$g     = str_starts_with( $drill, 'group:' ) ? ( array_column( $groups, null, 'key' )[ substr( $drill, 6 ) ] ?? null ) : null;
		$in    = array_merge( [], ...array_column( $groups, 'ids' ) );
		$left  = array_values( array_filter( array_diff( $ids, $in ), static fn( $id ) => ProductPreview::skip( (int) $id ) !== '' ) );
		$home  = PageEvents::is_home( $url );
		$most  = empty( $client['site'] ) && count( $in ) * 2 > count( $ids ) - count( $left ); // the page is mostly about them
		if ( ! $g ) {
			if ( ! $most || $drill === 'map' || str_starts_with( $drill, 'layout:' ) || ( $home && $drill !== 'page' ) ) {
				return null;
			}
			$g = count( $groups ) === 1 ? $groups[0] : null;
		}
		$asked = $g && ! ( $most && count( $groups ) === 1 ); // opened from its row: the page's other products are on the view before
		$notices = [];
		$actions = [];
		self::say_stale( $client, $notices, $actions );
		$read = $stored && $stored['status'] === 'ok';
		if ( ! $read ) {
			$notices[] = [ 'kind' => 'warn', 'text' => $stored && in_array( (string) $stored['status'], self::REFUSED, true ) ? 'This site refuses the server, so the readers have nothing from this page. Store this page gives them the page as you see it.' : 'The store has no readable copy of this page yet: Store this page first.' ];
		}
		$out = [ 'title' => self::store_name() . ' · ' . $host, 'href' => Module::workbench_url( [ 'site' => $host ] ), 'subtitle' => self::short_url( $url ), 'product' => 0, 'sections' => [] ];
		if ( $g ) {
			$out['title']    = $g['name'];
			$out['subtitle'] = sprintf( '%s · %d of your products use this page', $host, count( $g['ids'] ) );
			$out['place']    = array_merge( self::place( $url, $host, $host, '', null ), [ [ 'label' => sprintf( '%d of your products use this page', count( $g['ids'] ) ) ] ] );
			$out['group']    = GroupPanel::data( $host, $g + [ 'brand' => (string) ( $brands[0] ?? '' ) ], $read ? PageStore::read( (string) $stored['html_file'] ) : '', (bool) $map );
			if ( isset( $out['group']['busy'] ) || array_filter( $out['group']['parts'], static fn( $p ) => ! empty( $p['gallery']['detail']['busy'] ) ) ) {
				$out['poll'] = GroupPanel::POLL_MS;
			}
		} else {
			$out['sections'][] = self::groups_section( $groups );
		}
		if ( ! $asked ) {
			$other = self::linked_section( array_values( array_diff( array_merge( $ids, $propos ), $in, $left ) ), $ids, 0, true, [], false, false, false );
			if ( $other ) {
				$out['sections'][] = array_merge( $other, [ 'title' => sprintf( 'Other products linked to this address (%d)', count( $other['rows'] ) ) ] );
			}
			if ( $left ) {
				$out['sections'][] = [
					'id'    => 'left',
					'fold'  => true,
					'title' => sprintf( 'Left alone (%d)', count( $left ) ),
					'rows'  => array_map( static fn( $id ) => [ 'label' => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ), 'value' => '#' . $id . ' · ' . ( self::SKIPS[ ProductPreview::skip( (int) $id ) ] ?? '' ), 'state' => '', 'stock' => self::stock_of( (int) $id, $left ), 'href' => Module::workbench_url( [ 'q' => (string) $id ] ) ], array_slice( $left, 0, self::MAX_PRODUCTS ) ),
				];
			}
			$more = $brands ? self::onepage_section( $url, $ids, 0, (string) ( $client['title'] ?? '' ), true ) : null;
			if ( $more ) {
				$out['sections'][] = $more;
			}
		}
		$here = $map ? MapTypes::layout_of( $host, $url ) : null;
		if ( $here && (int) $here['pages'] >= 2 ) {
			$done              = LayoutMaps::entry( $host, (int) $here['i'] )['commit'] ?? null;
			$out['sections'][] = [ 'title' => 'How this page is read', 'rows' => [ [ 'label' => sprintf( 'Layout %s’s map', self::letter( (int) $here['i'] ) ), 'value' => sprintf( 'One of %d pages built alike · %s on this site', (int) $here['pages'], self::counted( LayoutMaps::tally( $host )['layouts'], 'layout', 'layouts' ) ), 'status' => $done ? [ 'kind' => 'ok', 'word' => 'Committed' ] : [ 'kind' => 'review', 'word' => 'Not committed' ], 'action' => [ 'kind' => 'drill', 'drill' => 'map' ], 'hint' => 'Open' ] ] ];
		}
		$actions[] = [ 'id' => 'store', 'label' => 'Store this page', 'help' => 'Stored copy: ' . self::stored_text( $stored ) . '. Keeps a copy of the page as you see it now, for the store to read.', 'kind' => 'snapshot', 'primary' => ! $read ];
		if ( $brands ) {
			$actions[] = [ 'id' => 'link', 'label' => 'Link this page to a product…', 'help' => 'Makes this page the vendor page of a product you search for.', 'kind' => 'search', 'placeholder' => 'Product name, SKU or #ID' ];
		}
		$actions[] = [ 'id' => 'links', 'label' => 'Check this site’s product links', 'help' => 'Lists the products whose vendor page may be the wrong one, worst first, to confirm or correct.', 'kind' => 'links' ];
		$actions[] = [ 'id' => 'thissite', 'label' => 'Show the site overview', 'help' => 'Lists the site’s pages, its layouts and the work left, here in the panel.', 'kind' => 'site' ];
		$actions[] = [ 'id' => 'site', 'label' => 'Show this site in the Workbench', 'help' => 'Opens this site in the Product Workbench’s Makers, in a new tab.', 'kind' => 'open', 'href' => Module::workbench_url( [ 'site' => $host ] ) ];
		if ( $home || $asked ) {
			$out['back'] = [ 'label' => $home ? 'This site' : 'This page' ];
		}
		return $out + [ 'notices' => $notices, 'actions' => $actions ];
	}

	/** The page's groups, a row each that opens its own view. */
	private static function groups_section( array $groups ): array {
		return [
			'id'    => 'groups',
			'title' => sprintf( 'Sold more than one way (%d)', count( $groups ) ),
			'rows'  => array_map(
				static fn( $g ) => [
					'label'  => $g['name'],
					'value'  => sprintf( '%d of your products', count( $g['ids'] ) ),
					'status' => $g['confirmed'] ? [ 'kind' => 'ok', 'word' => 'Page confirmed' ] : [ 'kind' => 'review', 'word' => 'To confirm' ],
					'action' => [ 'kind' => 'drill', 'drill' => 'group:' . $g['key'] ],
					'hint'   => 'Set what they share, and what sets each apart',
				],
				$groups
			),
		];
	}

	/**
	 * POST /ext/group {url, key, op}: the ways to buy one product on this page (PageGroups). op confirm / unconfirm: the page
	 * is the page of all of them, and they are one product. op review {src, only, facts, gallery, html}: the page as drawn is stored, and
	 * what those choices would do is answered, kept for the write. op write {token}: writes what that review showed. op
	 * undo: takes the last write back. dry: nothing is stored, saved or written.
	 */
	public static function group( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$url = self::page_url( (string) $r->get_param( 'url' ) );
		if ( is_wp_error( $url ) ) {
			return new \WP_REST_Response( [ 'message' => $url->get_error_message() ], 400 );
		}
		$key  = sanitize_key( (string) $r->get_param( 'key' ) );
		$g    = array_column( PageGroups::on( array_map( 'strval', array_keys( LiveMapper::same_page( $url ) ) ) ), null, 'key' )[ $key ] ?? null;
		$say  = static fn( string $text, int $code = 200, array $more = [] ) => new \WP_REST_Response( [ 'message' => $text ] + $more, $code );
		if ( ! $g ) {
			return $say( 'These products aren’t together on this page any more. Reload the page.', 409 );
		}
		foreach ( $g['ids'] as $id ) {
			if ( ! current_user_can( 'edit_post', $id ) ) {
				return $say( sprintf( 'You can’t edit product #%d, so nothing was changed.', $id ), 403 );
			}
		}
		$op    = sanitize_key( (string) $r->get_param( 'op' ) );
		$dry   = (bool) $r->get_param( 'dry' );
		$host  = VendorMaps::host( $url );
		$panel = static fn() => [ 'panel' => self::panel( $url, 0, self::client( $r ) + [ 'drill' => 'group:' . $key ] ) ];
		$n     = count( $g['ids'] );
		if ( $op === 'confirm' || $op === 'unconfirm' ) {
			if ( ! $dry ) {
				PageGroups::confirm( $g, $op === 'confirm' );
			}
			$drawn = $panel();
			if ( $dry && isset( $drawn['panel']['group'] ) ) {
				$drawn['panel']['group']['confirmed'] = $op === 'confirm'; // a check goes on as if it were saved
			}
			return $say( ( $dry ? 'Checked, nothing saved: ' : '' ) . ( $op === 'confirm' ? sprintf( 'This is the page for all %d, and they read it as one product.', $n ) : 'Put back: each is checked and read on its own again.' ), 200, ( $dry ? [ 'dry' => true ] : [] ) + $drawn );
		}
		if ( in_array( $op, [ 'review', 'write' ], true ) && ! $g['confirmed'] && ! $dry ) { // a name can match by chance: a person says they are one before one's content goes to another
			return $say( 'Say whether this is the page for all of them first.', 409, $panel() );
		}
		if ( $op === 'review' ) {
			$html = (string) $r->get_param( 'html' );
			$bad  = $html !== '' ? self::bad_html( $html ) : '';
			$st   = $bad === '' && $html !== '' && ! $dry ? self::store( $url, $html ) : null;
			if ( $bad !== '' || is_wp_error( $st ) ) {
				return $say( $bad !== '' ? $bad : $st->get_error_message(), 400 );
			}
			$c = GroupPanel::chosen( $host, $g, array_map( 'sanitize_key', (array) $r->get_param( 'src' ) ), (array) $r->get_param( 'only' ), (array) $r->get_param( 'facts' ), (array) $r->get_param( 'gallery' ) );
			if ( is_wp_error( $c ) ) {
				return $say( $c->get_error_message(), 409 );
			}
			$token = wp_generate_password( 20, false, false );
			set_transient( 'mmpt_group_' . $token, [ 'key' => $key, 'user' => get_current_user_id(), 'todo' => $c['todo'], 'facts' => $c['facts'] ], HOUR_IN_SECONDS );
			$parts = [];
			foreach ( $c['todo'] as $k => $t ) {
				$parts[] = GroupPanel::part_said( $k, $t, $c ) + [ 'example' => self::group_example( $k, $t, $c ) ];
			}
			return rest_ensure_response( [ 'token' => $token, 'parts' => $parts, 'facts' => GroupPanel::facts_said( $c ), 'products' => count( array_unique( array_merge( array_keys( $c['facts'] ), ...array_values( array_column( $c['todo'], 'ids' ) ) ) ) ) ] );
		}
		if ( $op === 'write' ) {
			$token = preg_replace( '/[^A-Za-z0-9]/', '', (string) $r->get_param( 'token' ) );
			$kept  = get_transient( 'mmpt_group_' . $token );
			if ( ! is_array( $kept ) || $kept['key'] !== $key || $kept['user'] !== get_current_user_id() ) {
				return $say( 'That review is out of date. Review the changes again.', 409, $panel() );
			}
			foreach ( array_unique( array_merge( array_keys( $kept['facts'] ), ...array_values( array_column( $kept['todo'], 'ids' ) ) ) ) as $id ) { // the group may have changed since the review
				if ( ! current_user_can( 'edit_post', (int) $id ) ) {
					return $say( sprintf( 'You can’t edit product #%d, so nothing was changed.', $id ), 403 );
				}
			}
			if ( $dry ) {
				return $say( 'Checked, nothing committed: ' . implode( ', ', array_map( static fn( $k, $t ) => strtolower( PageGroups::PARTS[ $k ] ) . ' to ' . count( $t['ids'] ), array_keys( $kept['todo'] ), $kept['todo'] ) ) . sprintf( '; %d product(s) corrected.', count( $kept['facts'] ) ), 200, [ 'dry' => true ] + $panel() );
			}
			delete_transient( 'mmpt_group_' . $token ); // once
			$res = PageGroups::start( $g, $kept['todo'], $kept['facts'] );
			if ( is_wp_error( $res ) ) {
				return $say( $res->get_error_message(), (int) ( $res->get_error_data()['status'] ?? 409 ), $panel() );
			}
			return $say( $res['of'] ? sprintf( 'Committing to %d products. This panel says when it’s done.', $res['of'] ) : 'Saved.', 200, $panel() );
		}
		if ( $op === 'undo' ) {
			$res = $dry ? [ 'undone' => 0, 'kept' => 0 ] : PageGroups::undo( $g );
			return is_wp_error( $res ) ? $say( $res->get_error_message(), 409, $panel() ) : $say( sprintf( 'Put back on %d products.', $res['undone'] ) . ( $res['kept'] ? sprintf( ' %d kept what was changed since.', $res['kept'] ) : '' ), 200, $panel() );
		}
		return $say( 'Unknown request.', 400 );
	}

	/** One product of a reviewed part, as it is and as the write leaves it, in example()'s shape. */
	private static function group_example( string $k, array $t, array $c ): array {
		$id    = (int) $t['ids'][0];
		$plan  = $c['shared']['plans'][ $id ];
		$label = PageGroups::PARTS[ $k ];
		if ( $t['from'] === 'page' ) {
			$part = self::example_part( $plan, $k, $label, (string) ( ProductPreview::writes( $plan )[ $k ] ?? '' ) );
		} elseif ( $t['from'] === 'same' ) {
			$mine  = PictureSet::tokens( array_column( (array) ( $plan['fields']['pictures']['current']['images'] ?? [] ), 'id' ) );
			$tiles = static fn( array $set, array $other, string $tag ) => array_map( static fn( $x ) => [ 'url' => PictureSet::att( $x ) ? (string) wp_get_attachment_image_url( PictureSet::att( $x ), 'woocommerce_thumbnail' ) : $x, 'tag' => isset( $other[ $x ] ) ? '' : $tag ], $set );
			$part  = [ 'key' => $k, 'label' => $label, 'will' => 'write', 'kind' => 'pictures', 'now' => $tiles( $mine, array_flip( $t['set'] ), 'Comes off' ), 'after' => $tiles( $t['set'], array_flip( $mine ), 'New' ), 'now_n' => count( $mine ), 'after_n' => count( $t['set'] ) ];
		} else {
			$has  = self::example_part( $plan, $k, $label, '' );
			$give = self::example_part( $c['shared']['plans'][ $t['holder'] ], $k, $label, '' );
			$part = [ 'will' => 'write', 'after' => $give['now'] ] + $has;
			if ( $k === 'pictures' ) {
				$new           = array_map( static fn( $att ) => [ 'url' => (string) wp_get_attachment_image_url( $att, 'woocommerce_thumbnail' ), 'tag' => 'New' ], PageGroups::missing_pictures( $id, (int) $t['holder'] ) );
				$part['after'] = array_slice( array_merge( $has['now'], $new ), 0, self::EXAMPLE_PICS );
				$part['after_n'] = $has['now_n'] + count( $new );
			} elseif ( $k === 'description' ) {
				$part['after_chars'] = $give['now_chars'];
			}
		}
		return [ 'part' => $part, 'product' => [ 'id' => $id, 'title' => (string) $plan['title'], 'page' => (string) $plan['url'], 'view' => (string) $plan['view'] ] ];
	}

	/* ── One list of the product's parts (protocol 13) ──────────────────── */

	/**
	 * Owner 2026-11-15 (the panel on Sick Noise Instruments' STARDRIFT: the product box and "Layout A's map" felt
	 * duplicative, what a row's tick did was unclear, and "Next for this site's map" repeated a part): on a product's page
	 * the panel says each part once. The header is the product (Preview and Open beside it), with the site and its layout
	 * under it; whether this is its page is the line under that (`check`); the site's map steps are one progress line
	 * (`progress`), their part's row tagged; `parts` holds each part's row as This product sees it and as its layout's
	 * map sees it (`scopes`), grouped by outcome (GROUPS); one footer commit follows the scope (`commit`): this product
	 * through the review of its changes, or the layout's map through a review of what committing it writes. No ticks:
	 * a part is left out in the review. $out: the panel as panel() built it, its product's section first.
	 * $lay: the page's layout when it has 2+ pages; $here: its layout whatever its size; $stored: the page's stored copy.
	 */
	private static function one_list( array $out, string $host, string $url, ?array $lay, ?array $here, ?array $stored ): array {
		$prod  = array_shift( $out['sections'] );
		$id    = (int) $out['product'];
		$name  = $lay ? 'Layout ' . self::letter( (int) $lay['i'] ) : '';
		$view  = $lay ? LayoutMaps::view( $host, (int) $lay['i'], null, LayoutMaps::CHECK_PAGES ) : null;
		$lrows = $view ? self::layout_rows( $view, (int) $lay['i'], $url ) : null;
		$steps = MapSteps::of( $host );
		$now   = MapSteps::now( $steps );
		$step  = $now ? self::step_action( $host, $url, $here, $now ) : null;
		$spart = $step && $step['kind'] === 'map' ? (string) $step['part'] : ''; // the step is a part on this page: its row is the step
		$snum  = $now ? (int) array_search( $now, $steps, true ) + 1 : 0;
		$saves = $name !== '' ? $name : 'the whole site'; // the mapper's default (live-mapper.js): this page's layout, else the site

		/** A row that opens the mapper says where its pick is saved; the step's part saves for the whole site, as the step asks. */
		$aim   = static function ( array &$r, string $k ) use ( $spart, $snum, $saves ): void {
			if ( ( $r['action']['kind'] ?? '' ) !== 'map' ) {
				return;
			}
			if ( $k === $spart ) { // owner 2026-11-15: the step's own button saved for the site, the row for the layout, and neither said so
				$r['action']['scope'] = 'site';
				$r['hint']            = sprintf( 'Step %d: pick it for the whole site', $snum );
				return;
			}
			$r['hint'] = (string) ( $r['hint'] ?? '' ) . ' · saves for ' . $saves;
		};
		$check = [];
		$parts = [];
		foreach ( (array) $prod['rows'] as $row ) {
			$k = (string) ( self::ROW_PART[ $row['label'] ] ?? ( $row['label'] === 'Links in the description' ? 'links' : '' ) );
			if ( $k === '' ) { // Is this its page?, Its card on this page: about the page, not a part
				$check[] = $row;
				continue;
			}
			$done = empty( $row['commit']['checked'] );
			if ( ! $done && ( $row['status']['kind'] ?? '' ) === 'change' ) {
				$row['status']['help'] = 'Committing this product writes it. The review lets you leave it out.';
			}
			$row['group'] = ! $done ? 'change' : ( in_array( $row['status']['kind'] ?? '', [ 'missing', 'review' ], true ) ? 'look' : 'done' );
			unset( $row['commit'] );
			$l = $lrows['rows'][ $k ] ?? null;
			if ( ! $l && $view ) {
				$l = [ 'label' => $row['label'], 'value' => sprintf( 'Not part of %s’s map: it’s picked and committed for each product, under This product.', $name ), 'state' => '', 'status' => [ 'kind' => '', 'word' => 'This product only', 'help' => '' ], 'group' => 'only' ];
			}
			$aim( $row, $k );
			if ( $l ) {
				$aim( $l, $k );
			}
			$parts[] =[ 'key' => $k, 'tag' => $k === $spart ? sprintf( 'Step %d', $snum ) : '', 'product' => $row ] + ( $l ? [ 'layout' => $l ] : [] );
		}
		if ( self::$v14 ) {
			$parts = self::as_form( $parts, $host, $id, $here, $view, $name );
		}
		foreach ( $parts as &$p ) {
			foreach ( [ 'product', 'layout' ] as $scope ) {
				if ( isset( $p[ $scope ] ) ) {
					$p[ $scope ] = self::badged( $p[ $scope ], $scope, in_array( $p['key'], LayoutMaps::REQUIRED, true ) );
				}
			}
		}
		unset( $p );
		if ( self::$v14 ) {
			$out['meter'] = self::meter( $parts );
		}
		$out['tiers']  = self::TIERS;
		$out['parts']  = $parts;
		$out['scopes'] = [ [ 'key' => 'product', 'label' => 'This product' ] ];
		$out['groups'] = self::GROUPS;
		$out['check']  = $check;
		$out['commit'] = [ 'product' => $prod['commit'] ];
		if ( $view && $lrows ) {
			$out['scopes'][]         = [ 'key' => 'layout', 'label' => sprintf( '%s · your %d %s', $name, $view['products'], $view['products'] === 1 ? 'product' : 'products' ), 'text' => $lrows['said'] ];
			$out['commit']['layout'] = $lrows['commit'];
		}

		$out['title']    = (string) $prod['title'];
		$out['href']     = (string) ( $prod['href'] ?? $out['href'] );
		$out['links']    = (array) ( $prod['links'] ?? [] );
		if ( self::$v14 ) { // owner 2026-11-15: Preview and Open side by side read as one link twice. Open stays; Preview is the review's (what committing makes of it)
			foreach ( $out['links'] as $k => $l ) {
				if ( str_starts_with( (string) $l['label'], 'Preview on ' ) ) {
					$out['commit']['product']['preview'] = [ 'label' => 'Preview it on ' . self::store_host(), 'href' => (string) $l['href'] ];
					unset( $out['links'][ $k ] );
				}
			}
			$out['links'] = array_values( $out['links'] );
			if ( $view && ! empty( $view['losses'] ) && isset( $out['commit']['layout'] ) ) {
				$fix = array_map( static fn( $k ) => VendorMaps::FIELDS[ $k ][0] ?? $k, array_keys( (array) $view['losses'] ) );
				$out['commit']['layout']['label'] = sprintf( 'Commit waits on %s', self::listed( $fix ) );
				$out['commit']['layout']['fix']   = true; // its review says why, part by part
			}
			if ( $view && ! empty( $view['recheck'] ) ) {
				$out['wait'] = self::recheck_wait( $host, (array) $view['recheck'] );
				if ( ! $out['wait']['held'] ) {
					$out['poll'] = self::SITE_POLL_MS; // the bar moves as the runner reads; a held re-read moves only when a person starts it
				}
				if ( isset( $out['commit']['layout'] ) ) {
					$out['commit']['layout']['wait']  = $out['wait'];
					$out['commit']['layout']['label'] = $out['wait']['held']
						? sprintf( 'Commit opens after Read pages again (%d pages)', $out['wait']['left'] )
						: sprintf( 'Commit opens after the re-read (%d of %d pages)', $out['wait']['done'], $out['wait']['of'] );
				}
				// Read pages again / Stop at the foot too, where every copy of the panel draws a primary button (older ones
				// don't draw the bar's own); `wait` tells a panel that draws them in the bar it may leave these out.
				$out['actions'] = array_merge( (array) $out['actions'], array_map( static fn( $a ) => $a + [ 'wait' => true ], $out['wait']['actions'] ) );
			}
		}
		$whose           = $lay ? sprintf( '%s, one of its %d pages', $name, (int) $lay['pages'] ) : ( $here ? 'a layout of its own' : '' );
		$out['subtitle'] = $host . ( $whose !== '' ? ' · ' . $whose : '' );
		$out['place']    = self::place( $url, $host, $host, $whose, $here );
		$out['undo']     = (array) ( $prod['undo'] ?? [] );
		if ( ! empty( $prod['busy'] ) ) {
			$out['busy'] = (string) $prod['busy'];
		}
		if ( (string) ( $prod['text'] ?? '' ) !== '' ) {
			array_unshift( $out['notices'], [ 'kind' => 'info', 'text' => (string) $prod['text'] ] );
		}
		$out['actions'] = array_merge(
			array_map(
				static fn( $a ) => ( $a['id'] ?? '' ) === 'store' ? array_merge( $a, [ 'help' => 'Stored copy: ' . self::stored_text( $stored ) . '. Keeps a copy of the page as you see it now, for the store to read.' ] ) : $a,
				(array) $out['actions']
			),
			(array) ( $prod['more'] ?? [] )
		);
		if ( $now ) {
			$out['progress'] = [
				'n'     => $snum,
				'of'    => count( $steps ),
				'done'  => count( array_filter( $steps, static fn( $s ) => $s['done'] ) ),
				'title' => (string) $now['title'],
				'why'   => (string) $now['why'],
				'part'  => $spart,
				'href'  => Module::workbench_url( [ 'site' => $host ] ),
				'steps' => array_map( static fn( $s ) => [ 'title' => (string) $s['title'], 'done' => (bool) $s['done'], 'now' => $s['key'] === $now['key'], 'action' => self::step_open( $host, $url, $here, $s ) ], $steps ),
			];
			$aside = MapSteps::aside( self::brand_terms( $host ) );
			if ( $aside ) {
				$aside['action'] = self::pages_action( $host );
				if ( self::$current ) {
					$out['progress']['aside'] = $aside;
				} else { // an earlier download draws the steps only: last among them, and not counted
					$out['progress']['steps'][] = [ 'title' => 'Optional: ' . $aside['title'], 'done' => false, 'now' => false, 'action' => $aside['action'] ];
				}
			}
			if ( $spart === '' && $step ) {
				$out['progress']['action'] = $step;
			} elseif ( $spart === '' && $view && isset( $now['layout'] ) && (int) $now['layout'] === (int) $lay['i'] ) { // committing this page's layout: its review
				$out['progress']['action'] = [ 'kind' => 'review', 'scope' => 'layout', 'label' => sprintf( 'Review %s’s commit', $name ) ];
			}
		}
		return $out;
	}

	/**
	 * Protocol 14 (owner 2026-11-15: "committed sitemapping should remain visible and in order at all times … The product
	 * meta template is a form which must be brought into compliance"): each part keeps its place whatever its outcome,
	 * its chip says the outcome, and its row carries Put back and "not here" for its scope (part_controls()).
	 */
	private static function as_form( array $parts, string $host, int $id, ?array $here, ?array $view, string $name ): array {
		$sig     = $here ? (array) ( MapTypes::layout_pages( $host )[ (int) $here['i'] ]['sig'] ?? [] ) : null;
		$decided = $id ? get_post_meta( $id, SiteGaps::NONE_META, true ) : [];
		$decided = is_array( $decided ) ? $decided : [];
		$cells   = $id ? (array) ( SiteGaps::cells_for( [ $id ] )[ $id ]['cells'] ?? [] ) : [];
		$outcome = [ 'fills' => 'change', 'look' => 'review', 'done' => 'ok', 'only' => '' ];
		foreach ( $parts as &$p ) {
			$k   = (string) $p['key'];
			$col  = PartHistory::PRODUCT_COLS[ $k ] ?? '';
			$cell = (string) ( $cells[ $col ][0] ?? '' );
			if ( $cell === '-' && ( $p['product']['group'] ?? '' ) === 'look' ) { // its page has none of it (decided for the product or its layout): in order, nothing to pick
				$p['product']['group']  = 'done';
				$p['product']['status'] = [ 'kind' => 'same', 'word' => 'Not on its page', 'help' => (string) ( $cells[ $col ][3] ?? '' ) ];
			}
			$none = null;
			if ( $col !== '' && isset( $decided[ $col ] ) ) {
				$none = [ 'label' => 'It is on this product’s page', 'on' => true, 'action' => [ 'kind' => 'pagenone', 'part' => $k, 'undo' => 1 ] ];
			} elseif ( $col !== '' && in_array( $cell, SiteGaps::EMPTY, true ) ) {
				$none = [ 'label' => 'Not on this product’s page', 'action' => [ 'kind' => 'pagenone', 'part' => $k ] ];
			}
			$p['product']['ctl'] = self::part_controls( $host, $k, $sig, $id, $none );
			if ( isset( $p['layout'] ) ) {
				$l    = &$p['layout'];
				$also = $l['also'] ?? null;
				unset( $l['also'] );
				$g        = (string) ( $l['group'] ?? '' );
				$l['ctl'] = $g === 'only'
					? self::only_controls( $k, $name )
					: self::part_controls( $host, $k, $sig, $id, $also ? [ 'label' => $also['label'] === 'Not on this layout' ? sprintf( 'Not on %s’s pages', $name ) : sprintf( 'It is on %s’s pages', $name ), 'on' => ! empty( $also['action']['undo'] ), 'action' => $also['action'] ] : null );
				if ( isset( $outcome[ $g ] ) ) {
					$n           = (int) ( $view['parts'][ $k ]['counts']['adds'] ?? 0 );
					$word        = [ 'fills' => sprintf( 'Fills %d', $n ), 'look' => 'Needs a pick', 'done' => ( $view['parts'][ $k ]['source'] ?? '' ) === 'none' ? 'Not on its pages' : 'Nothing to fill', 'only' => 'This product only' ][ $g ];
					$l['status'] = [ 'kind' => $outcome[ $g ], 'word' => $word, 'help' => (string) ( $l['status']['help'] ?? '' ) ];
				}
				if ( ! empty( $view['losses'][ $k ] ) ) { // the commit waits on this part: its row says why, and what to do
					$l['group']  = 'look';
					$l['tier']   = 'blocked';
					$l['status'] = [ 'kind' => 'missing', 'word' => 'Leaves some out', 'help' => (string) $view['losses'][ $k ] ];
				}
				unset( $l );
			}
		}
		unset( $p );
		return $parts;
	}

	/**
	 * Owner 2026-12-08 ("Either they were successful (green/ok badge) or not (red)"): a part's chip says whether what is read
	 * from the page is right. Green: OK, the old outcome kept for the tooltip. Red: a word saying what's wrong, and one line
	 * saying what to do. Red parts are the ones that need you (tier blocked: the layout's commit waits on it; hand). A part
	 * that isn't $required and is simply not there is Optional (owner 2026-12-26: only pictures and a description are).
	 */
	private static function badged( array $row, string $scope, bool $required ): array {
		$s   = (array) ( $row['status'] ?? [] );
		$red = null;
		if ( ( $row['tier'] ?? '' ) === 'option' || ( $scope === 'product' && ! $required && ( $s['key'] ?? '' ) === 'missing' && empty( $row['pick']['missed'] ) ) ) {
			$row['status'] = [ 'kind' => 'same', 'word' => 'Optional', 'help' => 'Nothing is read for it here. If it is on the page, pick it; otherwise there is nothing to do.' ];
			$row['tier']   = 'auto';
			return $row;
		}
		if ( $scope === 'layout' ) {
			if ( ( $row['group'] ?? '' ) === 'only' ) {
				$row['status'] = [ 'kind' => 'same', 'word' => 'Per product', 'help' => (string) ( $s['help'] ?? '' ) ];
				$row['tier']   = 'auto';
				return $row;
			}
			if ( ( $row['tier'] ?? '' ) === 'blocked' ) {
				$red = [ (string) ( $s['word'] ?? 'Leaves some out' ), (string) ( $s['help'] ?? '' ), 'blocked' ]; // as_form's word, or LayoutMaps::TIER_WORDS' in the older layout section
			} elseif ( ( $row['group'] ?? '' ) === 'look' || ( $row['tier'] ?? '' ) === 'hand' ) {
				$red = [ 'Needs a pick', 'Nothing reads it on some of this layout’s pages. Pick it, or mark it not on its pages.', 'hand' ];
			}
		} else {
			$key = (string) ( $s['key'] ?? '' );
			if ( ! empty( $row['pick']['missed'] ) && ( $key === 'missing' || ! isset( self::RED[ $key ] ) ) ) { // owner 2026-12-14: "Not found … Pick it" read as if the pick hadn't been made
				$red = [ 'Pick missed', 'Your pick finds nothing on this page, so the general reader reads it here. Pick again, or switch to Reader.', 'hand' ];
			} elseif ( isset( self::RED[ $key ] ) ) {
				$red = [ self::RED[ $key ][0], self::RED[ $key ][1], 'hand' ];
			}
		}
		if ( $red ) {
			$row['status'] = [ 'kind' => 'missing', 'word' => $red[0], 'help' => $red[1] ];
			$row['tier']   = $red[2];
		} else {
			$was           = trim( (string) ( $s['word'] ?? '' ) . ( ! empty( $s['help'] ) ? ': ' . $s['help'] : '' ) );
			$row['status'] = [ 'kind' => 'ok', 'word' => 'OK', 'help' => $was ];
			$row['tier']   = 'auto';
		}
		return $row;
	}

	/** Protocol 14: how many parts are OK, per scope: [ scope => { ok, of, text } ] (a part picked per product isn't the layout's). */
	private static function meter( array $parts ): array {
		$out = [];
		foreach ( [ 'product', 'layout' ] as $scope ) {
			$n = [ 'ok' => 0, 'missing' => 0 ];
			foreach ( $parts as $p ) {
				$k = (string) ( $p[ $scope ]['status']['kind'] ?? '' );
				if ( isset( $n[ $k ] ) ) {
					++$n[ $k ];
				}
			}
			$of = $n['ok'] + $n['missing'];
			if ( $of ) {
				$out[ $scope ] = [ 'ok' => $n['ok'], 'of' => $of, 'text' => $n['missing'] ? sprintf( '%d of %d parts OK', $n['ok'], $of ) : sprintf( 'All %d parts OK', $of ) ];
			}
		}
		return $out;
	}

	/**
	 * Protocol 14: the re-read a layout's commit waits on, as the panel's progress bar says it (owner 2026-11-15: "Why not?
	 * What needs to happen …? What's happening in the background? … show me a progress bar"). Owner 2026-12-13: when it's
	 * slow, say why and how slow, so a slow read doesn't look frozen: the server's load against the limit it reads under,
	 * pages read lately and when the last one was, and a warning when none has been read for a while. Owner 2026-12-14: a
	 * pick no longer starts it ("runs too often without admin input"); it waits for Read pages again, and Stop stops it
	 * (`actions`, SiteGaps::reread_op()). A re-read a person started that stopped part way is queued again here.
	 */
	private static function recheck_wait( string $host, array $re ): array {
		$of   = max( 1, (int) $re['of'] );
		$left = (int) $re['left'];
		$on   = SiteGaps::reread_on( $host );
		if ( ! $on && (int) ( $re['held'] ?? 0 ) > 0 ) { // the map changed and nobody started the re-read yet
			return [
				'title'   => 'The map changed: its pages wait to be read again',
				'why'     => sprintf( 'How this site’s pages are read changed since they were read (a pick, or the reader itself). Its %d stored pages are read again with the map as it is now when you press Read pages again, so Commit’s review shows what committing really writes. It reads while the server isn’t busy, goes on if you close this panel, and Stop stops it; what’s read stays.', $of ),
				'done'    => $of - $left,
				'of'      => $of,
				'left'    => $left,
				'now'     => sprintf( 'Waiting for you: %d %s to read again. Make your other picks first, then read them once.', $left, $left === 1 ? 'page' : 'pages' ),
				'pace'    => '',
				'stalled' => false,
				'held'    => true,
				'actions' => [ self::reread_action( 'start', $left ) ],
			];
		}
		$rs    = VendorMaps::runner_state();
		$ended = $rs['finished_at'] !== '' ? time() - (int) strtotime( $rs['finished_at'] . ' UTC' ) : PHP_INT_MAX;
		$gave  = $on && VendorMaps::gave_up( $host ); // its passes read nothing GAPS_IDLE times in a row: queuing it again would only repeat that
		$again = $on && ! $gave && ! $rs['running'] && ! $rs['waiting'] && $ended > self::RECHECK_AGAIN_S; // not every poll: a page that won't read fresh would read the site over and over
		if ( $again ) {
			VendorMaps::queue( 'gaps', $host ); // the unread pages only: the refresh before it already measured the site
		}
		$note  = (string) $rs['note'];
		$ahead = count( array_diff( $rs['tasks'], [ 'gaps:' . $host, 'refresh:' . $host ] ) ); // its own pass isn't ahead of it
		$now   = match ( true ) {
			$gave                               => sprintf( 'Stopped: its last %d passes read no page. Read pages again tries once more.', VendorMaps::GAPS_IDLE ),
			$again                              => 'It had stopped part-way, so it was started again just now.',
			str_starts_with( $note, 'waiting' ) => sprintf( 'Paused: the server is busy%s. It carries on by itself when it’s quieter.', PageStore::busy_words() ),
			$rs['running'] && $note !== ''      => 'Reading now.',
			$ahead > 0                          => sprintf( 'Queued: %d %s ahead of it.', $ahead, $ahead === 1 ? 'job' : 'jobs' ),
			$rs['waiting'] > 0                  => 'Starting.',
			default                             => 'Between passes: the next one starts within two minutes.',
		};
		if ( $on && $on['by'] !== '' ) {
			$now .= sprintf( ' Started by %s %s ago.', $on['by'], human_time_diff( (int) strtotime( $on['at'] . ' UTC' ) ) );
		}
		$p    = SiteGaps::pace( $host );
		$ago  = $p['last'] !== '' ? time() - (int) strtotime( $p['last'] . ' UTC' ) : PHP_INT_MAX;
		$pace = '';
		if ( $p['last'] !== '' ) {
			$pace = sprintf( 'Last page read %s ago; %d in the last %d minutes.', human_time_diff( time() - $ago ), $p['recent'], SiteGaps::PACE_S / MINUTE_IN_SECONDS );
			if ( $p['recent'] > 0 && $left > 0 ) {
				$mins  = (int) ceil( $left / $p['recent'] * SiteGaps::PACE_S / MINUTE_IN_SECONDS );
				$pace .= sprintf( ' At this pace, about %s to go.', human_time_diff( 0, $mins * MINUTE_IN_SECONDS ) );
			}
		}
		$stalled = $ago > self::RECHECK_STALL_S && ! str_starts_with( $note, 'waiting' );
		if ( $stalled ) {
			$pace = sprintf( 'No page has been read for %s. ', $p['last'] !== '' ? human_time_diff( time() - $ago ) : 'a while' ) . ( $rs['running'] ? 'The runner is busy with other work first.' : 'It is started again when this panel next asks; if this stays, the reader may be failing on this site.' );
		}
		return [
			'title'   => 'Reading the site’s pages again',
			'why'     => sprintf( 'A pick changed how this site’s pages are read, so its %d stored pages are read again with the map as it is now. Commit opens when that’s done, so its review shows what committing really writes. It goes on even if you close this panel; Stop stops it, and what’s read so far stays.', $of ),
			'done'    => $of - $left,
			'of'      => $of,
			'left'    => $left,
			'now'     => $now,
			'pace'    => $pace,
			'stalled' => $stalled || $gave,
			'held'    => false,
			'actions' => array_merge(
				$gave ? [ self::reread_action( 'start', $left ) ] : ( $on ? [ self::reread_action( 'stop', $left ) ] : [] ), // pages that changed copy are read by themselves: nothing to stop
				str_starts_with( $note, 'waiting' ) && current_user_can( \MMI_Server_Load::CAP ) ? [ [ 'id' => 'load-limit', 'kind' => 'open', 'href' => \MMI_Server_Load::url(), 'label' => 'Change the limit', 'help' => 'Opens your store’s Server load setting, in a new tab: how busy the server may be before background work waits.' ] ] : []
			),
		];
	}

	/** Read pages again / Stop, as the panel's buttons (op `reread`, `reread_stop` of ext/sitepart). */
	private static function reread_action( string $op, int $left ): array {
		return $op === 'stop'
			? [ 'id' => 'reread-stop', 'kind' => 'sitepart', 'op' => 'reread_stop', 'label' => 'Stop the re-read', 'help' => 'Stops it within a second. What’s read so far stays; Read pages again goes on from there.', 'primary' => true ]
			: [ 'id' => 'reread', 'kind' => 'sitepart', 'op' => 'reread', 'label' => sprintf( 'Read pages again (%d)', $left ), 'help' => 'Reads the site’s stored pages again with the map as it is now, in the background, while the server isn’t busy.', 'primary' => true ];
	}

	/** The panel on another page of a choice bundle's list ("…?…[page]=2"): its list section only. null when no choice bundle lists here. */
	private static function choice_list_panel( string $url, string $host, int $product ): ?array {
		$id  = ChoiceBundles::product_for( $url, $product );
		$sec = $id ? ChoiceBundles::section( $id, $url ) : null;
		if ( ! $sec ) {
			return null;
		}
		$title = html_entity_decode( get_the_title( $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return [
			'title'    => self::store_name() . ' · ' . $host,
			'href'     => Module::workbench_url( [ 'site' => $host ] ),
			'subtitle' => self::short_url( $url ),
			'notices'  => [ [ 'kind' => 'info', 'text' => sprintf( 'Page %d of the choices for %s. Its other parts are read on the product’s own page.', ChoiceBundles::page_no( $url ), $title ) ] ],
			'sections' => [ $sec ],
			'actions'  => [],
			'product'  => $id,
		];
	}

	/** What reading a page's choices did, in words. */
	private static function choice_said( array $c ): string {
		if ( ! $c['read'] ) {
			return 'No cards of choices were found on this page as shown. Show the list (its grid of cards), then read it again.';
		}
		$next = '';
		foreach ( (array) $c['pages'] as $u ) {
			if ( ChoiceBundles::page_no( (string) $u ) > (int) $c['page'] ) {
				$next = (string) $u;
				break;
			}
		}
		return sprintf( 'Read %d choices on this page, %d of them new: %d in the list.', $c['read'], $c['added'], $c['total'] ) . ( $next !== '' ? sprintf( ' The maker lists more: open list page %d and read it there.', ChoiceBundles::page_no( $next ) ) : '' );
	}

	/** The maker site this page keeps system requirements for ('' when it doesn't): on another of its hosts, named as requirements. */
	private static function requirements_for( string $url ): string {
		$site = VendorMaps::site_of( $url );
		return $site !== VendorMaps::host( $url ) && preg_match( VendorMaps::REQ_TEXT, $url ) ? $site : '';
	}

	/**
	 * Owner 2026-12-13: system requirements a maker keeps on a page of their own (ReqPages). On such a page, or one that
	 * may be one (no product of ours uses it and its address says requirements or compatibility), a section says which
	 * products read their requirements here, with the words that choose them (a form, in a copy of the extension that
	 * has it; the Workbench otherwise). On a product's own page, a line says where its requirements are read from, and
	 * the product can be left out of that page or put on one of the site's pages.
	 * @param int[] $ids the products that use this page
	 */
	private static function req_page_section( string $url, string $host, ?array $map, array $ids, int $focus, array $client, array &$sections, array &$notices, array &$actions ): void {
		if ( ! $map || (int) $client['protocol'] < 4 ) {
			return;
		}
		$site  = VendorMaps::site_of( $url );
		$form  = self::fresh( $client ); // the form and its message need this copy's panel.js and service worker
		$entry = ReqPages::find( $url );
		if ( $focus ) { // a product's own page
			$on = ReqPages::for_product( $focus, $site );
			if ( $on ) {
				$why = $on['how'] === 'added' ? 'added by hand' : sprintf( 'its title has “%s”', $on['words'] );
				$notices[] = [ 'kind' => 'info', 'text' => sprintf( 'Its system requirements are read from %s (%s), not from this page.', self::short_url( $on['url'] ), $why ) ];
				if ( $form ) {
					$actions[] = [ 'id' => 'req-drop', 'label' => 'Read its requirements from its own page', 'help' => sprintf( 'Leaves this product off %s’s list.', self::short_url( $on['url'] ) ), 'kind' => 'reqpage', 'op' => 'drop', 'page' => $on['url'], 'product' => $focus ];
				}
			} elseif ( $form ) {
				foreach ( array_slice( ReqPages::all( $site ), 0, 3 ) as $e ) {
					$actions[] = [ 'id' => 'req-add-' . substr( md5( $e['url'] ), 0, 6 ), 'label' => sprintf( 'Read its requirements from %s', self::short_url( $e['url'] ) ), 'help' => 'Puts this product on that requirements page’s list.', 'kind' => 'reqpage', 'op' => 'add', 'page' => $e['url'], 'product' => $focus ];
				}
			}
			return;
		}
		$asked = ! $entry && ! $ids && $form && self::req_form_open( $url );
		if ( ! $entry && ! $asked && ( $ids || ! preg_match( VendorMaps::REQ_TEXT, (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) ) {
			if ( ! $ids && $form ) { // any other page of the site may be one: offered under More
				$actions[] = [ 'id' => 'req-use', 'label' => 'Use this page for system requirements…', 'help' => 'For a page that keeps some products’ system requirements: say which products read them here.', 'kind' => 'reqpage', 'op' => 'form' ];
			}
			return;
		}
		$sec = [ 'title' => 'System requirements page', 'rows' => [], 'text' => '', 'actions' => [] ];
		if ( $entry ) {
			$d = ReqPages::describe( $entry, ReqPages::products( $site ) );
			$for = $entry['words'] !== '' ? sprintf( '%d products whose title has “%s”', $d['by_words'], $entry['words'] ) : 'no words';
			$for .= count( $entry['add'] ) ? sprintf( ', %d added by hand', $d['n'] - $d['by_words'] ) : '';
			$for .= $d['left'] ? sprintf( ', %d left out', count( $d['left'] ) ) : '';
			$sec['rows'][] = [ 'label' => 'Read for', 'value' => $for, 'state' => '' ];
			$sec['rows'][] = [ 'label' => 'Read here', 'value' => $d['summary'] !== '' ? $d['summary'] : ( $d['stored'] ? 'Nothing the reader recognises as requirements yet' : 'Not stored yet: change the words or Store this page' ), 'state' => $d['summary'] !== '' ? 'ok' : 'warn' ];
			$sec['rows'][] = [ 'label' => 'Set by', 'value' => trim( $entry['by'] . ' ' . ( $entry['at'] !== '' ? mysql2date( 'M j, Y', $entry['at'] ) : '' ) ), 'state' => '' ];
			if ( $form ) {
				$sec['actions'][] = [ 'id' => 'req-remove', 'label' => 'Stop using this page', 'help' => 'Its products read their requirements from their own pages again.', 'kind' => 'reqpage', 'op' => 'remove' ];
			}
		} else {
			$sec['text'] = sprintf( 'This page looks like system requirements. If some of %s’s products keep theirs here (rig libraries for one host product, say), name them by the words in their titles: they then read their requirements from this page instead of their own.', $site );
		}
		if ( $form ) {
			$words          = $entry ? $entry['words'] : ReqPages::suggest( $url );
			$sec['reqform'] = [ 'words' => $words ] + ReqPages::preview( $site, $words );
		} elseif ( ! $form ) {
			$sec['actions'][] = [ 'id' => 'req-wb', 'label' => 'Set it in the Workbench', 'help' => 'Makers → this site → System requirements pages.', 'kind' => 'open', 'href' => Module::workbench_url( [ 'site' => $site ] ) ];
		}
		$sections[] = $sec;
	}

	/** A person asked for the requirements form on this page (op `form`), for a while. */
	private static function req_form_open( string $url ): bool {
		return (bool) get_transient( 'mmpt_ext_reqform_' . get_current_user_id() . '_' . md5( $url ) );
	}

	/**
	 * POST /ext/reqpage {url, op, words, page, product, html}: a system requirements page (ReqPages). match: what the words
	 * would choose; form: open the form on this page; save: this page, stored as shown, for the products the words choose;
	 * remove: stop using it; add / drop: a product (`product`) put on or left off the page `page`'s list.
	 */
	public static function reqpage( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$url = self::page_url( (string) $r->get_param( 'url' ) );
		if ( is_wp_error( $url ) ) {
			return new \WP_REST_Response( [ 'message' => $url->get_error_message() ], 400 );
		}
		$site    = VendorMaps::site_of( $url );
		$op      = sanitize_key( (string) $r->get_param( 'op' ) );
		$words   = sanitize_text_field( (string) $r->get_param( 'words' ) );
		$product = absint( $r->get_param( 'product' ) );
		$panel   = static fn() => self::panel( $url, $product, self::client( $r ) );
		$fail    = static fn( string $why ) => new \WP_REST_Response( [ 'message' => $why ], 409 );
		if ( ! VendorMaps::get( $site ) ) {
			return $fail( 'This site has no map yet: start its map first.' );
		}
		switch ( $op ) {
			case 'match':
				return rest_ensure_response( ReqPages::preview( $site, $words ) );
			case 'form':
				set_transient( 'mmpt_ext_reqform_' . get_current_user_id() . '_' . md5( $url ), 1, HOUR_IN_SECONDS );
				return rest_ensure_response( [ 'panel' => $panel() ] );
			case 'save':
				$html = (string) $r->get_param( 'html' );
				if ( $html !== '' && self::bad_html( $html ) === '' ) {
					$st = self::store( $url, $html ); // what the reader reads there: the page as shown
					if ( is_wp_error( $st ) ) {
						return $fail( $st->get_error_message() );
					}
				}
				$res = ReqPages::save( $site, [ 'url' => $url, 'words' => $words ] );
				if ( is_wp_error( $res ) ) {
					return $fail( $res->get_error_message() );
				}
				$n = count( ReqPages::matches( $res, ReqPages::products( $site ) ) );
				return rest_ensure_response( [ 'message' => sprintf( 'Saved: %d products read their system requirements from this page. Read pages again to see what that changes.', $n ), 'panel' => $panel() ] );
			case 'remove':
				return rest_ensure_response( [ 'message' => ReqPages::remove( $url ) ? 'This page is no longer read for system requirements.' : 'This page wasn’t one of the site’s requirements pages.', 'panel' => $panel() ] );
			case 'add':
			case 'drop':
				$page = esc_url_raw( (string) $r->get_param( 'page' ), [ 'http', 'https' ] );
				if ( ! $product || $page === '' || VendorMaps::site_of( $page ) !== $site ) {
					return $fail( 'Open the product’s own page to change where its requirements are read from.' );
				}
				$res = ReqPages::pick( $page, $product, $op === 'add' );
				if ( is_wp_error( $res ) ) {
					return $fail( $res->get_error_message() );
				}
				return rest_ensure_response( [ 'message' => $op === 'add' ? sprintf( 'Its system requirements are read from %s now.', self::short_url( $page ) ) : 'Its system requirements are read from its own page again.', 'panel' => $panel() ] );
		}
		return new \WP_REST_Response( [ 'message' => 'Unknown request.' ], 400 );
	}

	/** The extension asking is older than the one on offer: the panel says so, with the way to the new one. */
	private static function say_stale( array $client, array &$notices, array &$actions ): void {
		if ( (int) $client['protocol'] < 2 || ! self::fresh( $client ) ) {
			$notices[] = [ 'kind' => 'warn', 'text' => 'A newer version of the extension is out.' ]; // owner 2026-12-06: five lines of how-to on every page; the button's help says it
			$actions[] = [ 'id' => 'update', 'label' => 'Get the new version', 'help' => \MMI_Browser_Extension::update_help( '' ), 'kind' => 'open', 'primary' => true, 'href' => \MMI_Browser_Extension::page_url() ];
		}
	}

	/* ── One of our own product pages (protocol 10) ─────────────────────── */

	/** The product a page of this store shows, or 0. */
	private static function store_product( string $raw ): int {
		$url = esc_url_raw( trim( $raw ), [ 'http', 'https' ] );
		if ( $url === '' || BrandSites::host( $url ) !== BrandSites::host( home_url() ) ) {
			return 0;
		}
		$id = url_to_postid( (string) strtok( $url, '#' ) );
		return $id && get_post_type( $id ) === 'product' ? $id : 0;
	}

	/** The maker sites of these brands, host → where to start. A brand's site is never this store. @param \WP_Term[] $terms @return array<string,string> */
	private static function brand_sites( array $terms ): array {
		$roles = BrandSites::roles();
		$out   = [];
		foreach ( $terms as $t ) {
			$mine = $roles[ $t->term_id ] ?? [];
			$main = BrandSites::website_host( (int) $t->term_id );
			if ( $main !== '' && ! in_array( $mine[ $main ] ?? '', BrandSites::BAD, true ) ) {
				$out[ $main ] = (string) \MMI_Brand_Website::get( (int) $t->term_id );
			}
			foreach ( array_keys( array_intersect( $mine, [ 'official', 'partner' ] ) ) as $host ) {
				$out[ $host ] ??= 'https://' . $host . '/';
			}
		}
		unset( $out[ BrandSites::host( home_url() ) ] );
		return $out;
	}

	/**
	 * The panel on one of our own product pages: the same work as on a maker's page, from the other end (owner 2026-11-04).
	 * It starts from what the product lacks, in order: its brand, the brand's maker site, then its page there. Nothing but
	 * the choices made here is written, and the product's parts are still read and committed from its page on the maker's site.
	 */
	private static function store_panel( int $id, string $raw, array $client ): array {
		self::asking( $client );
		$title   = html_entity_decode( get_the_title( $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$terms   = wp_get_post_terms( $id, 'product_brand' );
		$terms   = is_array( $terms ) ? $terms : [];
		$names   = array_map( static fn( $t ) => html_entity_decode( $t->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $terms );
		$sites   = self::brand_sites( $terms );
		$page    = (string) get_post_meta( $id, 'vendor_product_url', true );
		$marked  = $page === '' && UrlFinder::is_no_page( $id );
		$left    = in_array( $id, Exclusions::ids(), true );
		$linked  = $page !== '' && in_array( strtoupper( (string) get_post_meta( $id, 'vendor_product_url_verified', true ) ), [ 'TRUE', '1' ], true );
		// What its page gives shows only once Scrape its page is pressed, or while a job of this product is under way
		// (owner 2026-11-17: 2026-11-16.12 opening it at once was a misreading of "that preview, if open").
		$client['look'] = $linked && ( ! empty( $client['look'] ) || self::job_here( $id, $page ) );
		$missing = static fn( string $help ) => [ 'kind' => 'missing', 'word' => 'Missing', 'help' => $help ];
		$notices = [];
		$actions = [];
		self::say_stale( $client, $notices, $actions );

		$rows = [
			[ 'label' => 'Brand', 'value' => $names ? implode( ', ', $names ) : 'None set', 'state' => '', 'status' => $names ? null : $missing( 'The brand says which maker’s site to look on.' ), 'brand' => [ 'product' => $id, 'open' => ! $names ] ],
		];
		if ( $terms ) {
			$term   = (int) $terms[0]->term_id;
			$gone   = ! $sites && BrandSites::is_gone( $term );
			$on     = $page !== '' ? BrandSites::host( $page ) : '';
			$away   = $on !== '' && ! isset( $sites[ $on ] ); // its page is on a site the brand doesn't list, so a page there would be refused
			$said   = $away ? ( BrandSites::roles()[ $term ][ $on ] ?? '' ) : '';
			$field  = [ 'product' => $id, 'term' => $term, 'name' => $names[0], 'gone' => $gone ];
			$manage = self::fresh( $client ) && ( $sites || $away || BrandSites::website_host( $term ) !== '' ); // this copy's panel.js draws it; a brand with no site keeps the field that can also say it has none
			$rows[] = [
				'label'  => 'Maker site',
				'value'  => $sites ? implode( ', ', array_keys( $sites ) ) : ( $gone ? 'This brand has no maker site' : 'None yet' ),
				// owner 2026-12-06: one maker site opens in a new tab from its name (the panel links a row's value_url).
				// Two or more stay plain text: the panel links the whole value, so the list of hosts would all open the first one.
				'value_url' => count( $sites ) === 1 ? esc_url_raw( (string) reset( $sites ) ) : '',
				'state'  => '',
				'status' => $away
					? [ 'kind' => 'review', 'word' => 'Worth checking', 'help' => 'Its page is on ' . $on . ', which ' . ( $said !== '' ? 'is saved as not ' . $names[0] . '’s own site.' : 'isn’t listed as ' . $names[0] . '’s site.' ) ]
					: ( $sites || $gone ? null : $missing( 'Without it there is nowhere to look for this product’s page.' ) ),
			] + match ( true ) {
				$manage                => [ 'website' => self::website_field( $term, $names[0], $away && $said === '' ? $on : '', '', $id ) ],
				$away && $said === ''  => [ 'site' => $field + [ 'add' => $on ] ],
				$sites || $away        => [],
				default                => [ 'site' => $field ],
			};
		}
		if ( $sites || $page !== '' ) {
			$rows[] = self::store_page_row( $id, $title, $page, $marked, $sites );
		}
		if ( $page !== '' ) {
			$host   = VendorMaps::host( $page );
			$rows[] = [ 'label' => 'Stored copy', 'value' => self::stored_text( PageStore::row( $page ) ), 'state' => self::stored_state( PageStore::row( $page ) ) ];
			$rows[] = [ 'label' => 'Site map', 'value' => self::map_text( VendorMaps::get( $host ) ), 'state' => '' ];
		}
		if ( ! $left && empty( $client['look'] ) && self::backup_product( $id ) ) { // with its page open, the Pictures row there has them
			$n      = count( Pictures::current( $id ) );
			$rows[] = [ 'label' => 'Pictures', 'value' => $n ? $n . ' now' : 'None now', 'state' => $n ? '' : 'missing', 'look' => PictureSources::of( $id ), 'look_lead' => PictureSources::lead( 'pictures' ) ];
			$n      = count( (array) \MMI_Product_Content_Registry::canonical_value( $id, 'audio' ) );
			$rows[] = [ 'label' => 'Audio demos', 'value' => $n ? $n . ' now' : 'None now', 'state' => $n ? '' : 'missing', 'look' => PictureSources::of( $id, '', 'audio' ), 'look_lead' => PictureSources::lead( 'audio' ) ];
		}

		$first = (string) array_key_first( $sites );
		if ( $left ) {
			$notices[] = [ 'kind' => 'warn', 'text' => self::SKIPS['excluded'] ];
		} elseif ( ! $terms ) {
			$notices[] = [ 'kind' => 'info', 'text' => 'Next: set its brand, so the panel knows which maker’s site to look on.' ];
		} elseif ( ! $sites && $page === '' ) {
			$notices[] = [ 'kind' => 'info', 'text' => $gone ? 'Its brand is set aside as having no maker site, so there is no page to link. If that’s wrong, add the site.' : 'Next: add ' . $names[0] . '’s site, or say it has none.' ];
		} elseif ( $page === '' && ! $marked ) {
			$notices[] = [ 'kind' => 'info', 'text' => 'Next: find this product’s page on ' . $first . '. A Link this URL button follows you there.' ];
		} elseif ( $page !== '' && self::open_proposal( $id, $page ) !== '' ) {
			$notices[] = [ 'kind' => 'info', 'text' => 'Next: decide the page proposed for it, under Vendor page. Then open its page to read or pick its parts.' ];
		} elseif ( $page !== '' && ! $linked ) {
			$notices[] = [ 'kind' => 'info', 'text' => 'Next: confirm its page under Vendor page. Then Scrape its page shows what it gives this product.' ];
		} elseif ( $page !== '' && empty( $client['look'] ) ) {
			$notices[] = [ 'kind' => 'info', 'text' => 'Scrape its page to see what it would bring here, before anything is written. To pick its parts, open its page: the panel there shows this product.' ];
		}

		$hand = static fn( string $op, string $to ) => [ 'kind' => 'hand', 'op' => $op, 'url' => $to, 'product' => $id, 'title' => $title ];
		if ( $page !== '' ) {
			$lead      = self::open_proposal( $id, $page ) === '';
			if ( $linked && empty( $client['look'] ) ) {
				$actions[] = [ 'id' => 'look', 'label' => 'Scrape its page', 'help' => 'Shows what its page gives this product. Nothing is written until you commit it.', 'kind' => 'look', 'primary' => $lead ];
			}
			$actions[] = [ 'id' => 'visit', 'label' => 'Open its page ↗', 'primary' => $lead && ! $linked ] + $hand( 'visit', SharedPages::anchored( $id, $page ) );
		}
		$look = ! empty( $client['look'] ) ? self::store_look( $id, $page, $notices, $actions ) : null;
		foreach ( $sites as $host => $start ) {
			$actions[] = [ 'id' => 'seek', 'label' => ( $page !== '' ? 'Find its right page on ' : 'Find its page on ' ) . $host . ' ↗', 'help' => 'Opens the site with this product in hand. A Link this URL button follows you there.', 'primary' => $page === '' && ! $marked && $host === $first ] + $hand( 'start', $start );
		}
		$actions[] = [ 'id' => 'data', 'label' => 'Show it in the Workbench', 'help' => 'Opens the Product Workbench on this product, in a new tab.', 'kind' => 'open', 'href' => Module::workbench_url( [ 'q' => (string) $id ] ) ];

		$wb  = Module::workbench_url( [ 'q' => (string) $id ] );
		$out = [ 'title' => self::store_name(), 'href' => $wb, 'subtitle' => self::short_url( (string) strtok( $raw, '#' ) ), 'notices' => $notices, 'sections' => [ [ 'title' => $title . ' · #' . $id, 'href' => $wb, 'rows' => $rows, 'text' => '' ] ], 'actions' => $actions, 'product' => $id ];
		if ( $look ) { // committed through the vendor page's address (`base`), never with this page's HTML
			$out['sections'][] = $look['section'];
			$out['base']       = $page;
			$out              += $look['poll'] ? [ 'poll' => $look['poll'] ] : [];
		}
		return $out;
	}

	/**
	 * A write or a read of this product under way or just over: the panel opens on it, so a job and its answer survive
	 * reloading the page (owner 2026-11-06). The server's record, not the page's memory.
	 */
	private static function job_here( int $id, string $page ): bool {
		$read = ProductPreview::scraped( VendorMaps::host( $page ), $id );
		$w    = ProductPreview::written( $id );
		return ( $read['state'] ?? '' ) === 'running' || ( $w && ( $w['state'] === 'running' || strtotime( (string) ( $w['at'] ?? '' ) . ' UTC' ) > time() - self::JOB_SHOWN ) );
	}

	/**
	 * What its linked page gives the product, on our own product page, once Scrape its page is pressed (owner 2026-11-06:
	 * to scrape from here, with a summary first): the maker's page's own rows, from the stored copy, for this one product.
	 * While it's open, a copy a day old or more is read again in the background once (ProductPreview::read_if_stale()),
	 * the list follows when it's done, and a commit in the maker's tab redraws it (owner 2026-11-16); a read never replaces
	 * a fuller copy from the person's browser (PageStore::get()). Picking parts stays on the maker's page.
	 * @return array{section:array,poll:int}
	 */
	private static function store_look( int $id, string $page, array &$notices, array &$actions ): array {
		$host = VendorMaps::host( $page );
		$poll = 0;
		$sec  = self::product_section( $host, $page, $id, $poll, false, true );
		if ( ( $sec['rows'][0]['label'] ?? '' ) === 'Is this its page?' ) {
			array_shift( $sec['rows'] ); // the Vendor page row above says it
		}
		foreach ( $sec['rows'] as &$row ) {
			unset( $row['action'], $row['hint'], $row['sel'], $row['find'], $row['ends'], $row['items'] ); // these work on the maker's page
			$row = self::shown_here( $id, $row );
			if ( isset( $row['status']['help'] ) ) {
				$row['status']['help'] = str_replace( 'If it’s on the page, click the part and pick it.', 'If it’s on the page, open its page to pick it.', (string) $row['status']['help'] );
			}
		}
		unset( $row );
		$sec['title']   = 'What its page gives';
		$sec['actions'] = [];
		$sec['more']    = [];
		unset( $sec['href'] );
		$sec['links'] = array_values( array_filter( (array) ( $sec['links'] ?? [] ), static fn( $l ) => str_starts_with( (string) ( $l['label'] ?? '' ), 'Preview' ) ) );
		if ( isset( $sec['commit'] ) ) {
			$sec['commit']['layout'] = null;
			$sec['commit']['site']   = null;
		}
		$read = ProductPreview::scraped( $host, $id ) ?? ProductPreview::read_if_stale( $host, $id );
		$just = ( $read['state'] ?? '' ) === 'done' && strtotime( (string) ( $read['at'] ?? '' ) . ' UTC' ) > time() - self::JOB_SHOWN;
		if ( ( $read['state'] ?? '' ) === 'running' ) {
			$notices[] = [ 'kind' => 'info', 'text' => 'Reading its page again, to see whether it has changed. This list follows when it’s done.' ];
			$poll      = $poll ?: self::POLL_MS;
		} elseif ( $just && ( $read['status'] ?? '' ) === 'ok' && ( $read['changed'] ?? null ) !== null ) {
			$notices[] = [ 'kind' => $read['changed'] ? 'ok' : 'info', 'text' => $read['changed'] ? 'Its page was read again just now and has changed: this list is from the new copy.' : 'Its page was read again just now: no change.' ];
		} elseif ( $just && ( $read['status'] ?? 'ok' ) !== 'ok' ) {
			$notices[] = [ 'kind' => 'warn', 'text' => 'The site didn’t give the server its page just now, so this list is from the stored copy. To refresh it, open its page and use Store this page.' ];
		}
		$notices[] = [ 'kind' => 'info', 'text' => 'This is what its page gives this product, from the stored copy (' . self::stored_text( PageStore::row( $page ) ) . '). Nothing is written until you ' . ( self::$v13 ? 'review its changes and commit them.' : 'tick parts and commit them.' ) ];
		$actions[] = [ 'id' => 'scrape', 'label' => 'Read its page again', 'help' => 'Fetches it now, if the site lets the server in, and updates this list.', 'kind' => 'scrape', 'product' => $id ];
		return [ 'section' => $sec, 'poll' => $poll ];
	}

	/** What finds a part on our own product page (owner 2026-12-16: pointing at a row there showed nothing): the product's text, list and pictures as it shows them. */
	private static function shown_here( int $id, array $row ): array {
		$part = self::ROW_PART[ $row['label'] ] ?? '';
		if ( $part === 'description' ) {
			$text = Descriptions::plain( (string) get_post_field( 'post_content', $id ) );
			if ( $text !== '' ) {
				$row['find'] = [ mb_substr( $text, 0, 60 ), mb_substr( $text, -60 ) ];
			}
		} elseif ( $part === 'features' ) {
			$row['items'] = array_column( (array) ( $row['has'] ?? [] ), 't' );
		} elseif ( $part === 'pictures' && isset( $row['gallery'] ) ) {
			$row['gallery']['now'] = PictureSet::own( Pictures::current( $id ), true );
		}
		return $row;
	}

	/** POST /ext/scrape {url, product, dry}: from our product page, its linked page read again (ProductPreview::scrape()); answers with what it gives. */
	public static function scrape( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$raw  = (string) $r->get_param( 'url' );
		$id   = absint( $r->get_param( 'product' ) );
		$page = (string) get_post_meta( $id, 'vendor_product_url', true );
		if ( ! $id || self::store_product( $raw ) !== $id || $page === '' ) {
			return new \WP_REST_Response( [ 'message' => 'This product has no linked page to read.' ], 400 );
		}
		$panel = static fn() => self::store_panel( $id, $raw, self::client( $r ) + [ 'look' => true ] );
		if ( $r->get_param( 'dry' ) ) {
			return rest_ensure_response( [ 'dry' => true, 'message' => 'Checked, nothing read: ' . self::short_url( $page ) . ' would be read again.', 'panel' => $panel() ] );
		}
		$res = ProductPreview::scrape( VendorMaps::host( $page ), $id );
		$say = match ( true ) {
			! $res                             => 'That page isn’t this product’s verified page.',
			$res['state'] === 'running'        => '',
			$res['state'] === 'error'          => (string) $res['note'],
			( $res['status'] ?? '' ) !== 'ok'  => 'The site didn’t give the server the page (' . (string) ( $res['status'] ?? '' ) . '). The stored copy stays: to refresh it, open the page and use Store this page.',
			default                            => ! empty( $res['changed'] ) ? 'Read again: the page has changed.' : 'Read again: no change.',
		};
		return rest_ensure_response( [ 'message' => $say, 'panel' => $panel() ] );
	}

	/** The product's page, from its own page here: what it is and what can be done about it, or what it could be. */
	private static function store_page_row( int $id, string $title, string $page, bool $marked, array $sites ): array {
		$m    = $page !== '' ? self::match_of( $id ) : null;
		$open = $m && ! $m['ok'] ? self::open_proposal( $id, $page ) : '';
		$like = ! $m || $m['kind'] !== 'ok' || $open !== '' ? array_values( array_column( array_merge( [], ...array_map( static fn( $h ) => self::likely_pages( $id, (string) $h ), array_keys( $sites ) ) ), null, 'url' ) ) : []; // a proposal leads each site's list: once
		return [
			'label'  => 'Vendor page',
			'value'  => $page !== '' ? '“' . self::page_title( $page ) . '” · ' . self::short_url( $page ) : ( $marked ? 'The maker doesn’t publish one' : 'None yet' ),
			'value_url' => $page !== '' ? esc_url_raw( $page ) : '', // owner 2026-11-16: the page itself, one click away
			'state'  => '',
			'status' => $open !== '' ? self::proposed_status( $open ) : ( $m ? [ 'kind' => $m['kind'], 'word' => $m['word'], 'help' => $m['help'] ] : ( $marked ? null : [ 'kind' => 'missing', 'word' => 'Missing', 'help' => 'Nothing can be read for this product until it has a page.' ] ) ),
			'match'  => [ 'product' => $id, 'title' => $title, 'ok' => $m ? $m['ok'] : false, 'likely' => array_slice( $like, 0, self::LIKELY_MAX ), 'store' => true, 'empty' => ! $m, 'marked' => $marked ],
		];
	}

	/**
	 * A brand's website and its other sites, for panel.js's websiteField(): what is saved, and the site in question
	 * ($here, '' for none) with the address to save it at. `main`: it may be offered as the brand website; `first`: it is
	 * the likely fix, since no product's page is on the website saved now. $state: BrandSites::website_state(), when already read.
	 */
	private static function website_field( int $term, string $name, string $here, string $address, int $product = 0, ?array $state = null ): array {
		$s = $state ?? BrandSites::website_state( $term );
		$main = $here !== '' && BrandSites::may_own( $term, $here );
		return [ 'term' => $term, 'name' => $name, 'product' => $product, 'here' => $here, 'address' => $address !== '' ? $address : $here, 'main' => $main, 'first' => $main && ! ( $s['linked'][ BrandSites::host( $s['website'] ) ] ?? 0 ), 'site' => $s['website'], 'sites' => $s['sites'] ];
	}

	/**
	 * Whose site this is (owner 2026-12-21: a brand saved with the wrong website could be put right only on the brand's
	 * own screen, while its products' pages were all on this site). Each brand that lists the site, or that it may belong
	 * to, with its website and what a person can change, then a search for any other brand. Closed unless a brand that
	 * doesn't list it has products here and no other brand lists it, or has none of its products' pages on the website saved now.
	 */
	private static function whose_site( string $url, int $product ): array {
		$host   = VendorMaps::host( $url );
		$listed = self::brand_terms( $host );
		$mine   = $product ? array_map( 'intval', (array) wp_get_post_terms( $product, 'product_brand', [ 'fields' => 'ids' ] ) ) : [];
		$likely = array_diff( $listed ? $mine : BrandSites::likely_owners( $host, array_map( 'intval', array_column( VendorMaps::site_products( $host ), 'id' ) ) ), $listed );
		$likely = array_slice( array_values( array_filter( $likely, static fn( $t ) => BrandSites::may_own( $t, $host ) ) ), 0, self::OWNERS_MAX );
		$at     = wp_parse_url( $url, PHP_URL_SCHEME ) . '://' . strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) . '/';
		$rows   = [];
		$sum    = [];
		$ask    = false;
		$lists  = array_flip( $listed );
		foreach ( array_merge( $likely, $listed ) as $t ) {
			$name  = html_entity_decode( (string) get_term_field( 'name', $t, 'product_brand' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$state = BrandSites::website_state( $t );
			$main  = BrandSites::host( $state['website'] );
			$n     = (int) ( $state['linked'][ $host ] ?? 0 );
			$ours  = in_array( $host, array_column( $state['sites'], 'host' ), true );
			$now   = $main === '' ? 'no brand website is saved' : 'its brand website is saved as ' . $main;
			if ( $ours && $main === $host ) {
				$say = [ 'This is its brand website.', [ 'kind' => 'ok', 'word' => 'Its website' ] ];
			} elseif ( $ours ) {
				$say = [ 'Listed as one of its sites; ' . $now . '.', [ 'kind' => 'ok', 'word' => 'Listed' ] ];
			} elseif ( isset( $lists[ $t ] ) ) {
				$say = [ 'Saved as not its own site; ' . $now . '.', [ 'kind' => '', 'word' => 'Not its own' ] ];
			} else {
				$say = [ ( $n ? sprintf( '%s here; ', $n === 1 ? '1 of its products has its page' : $n . ' of its products have their pages' ) : 'The site is named like it; ' ) . $now . '.', [ 'kind' => 'review', 'word' => 'Not listed' ] ];
			}
			$field  = self::website_field( $t, $name, $main === $host && $ours ? '' : $host, $at, 0, $state ) + [ 'listed' => $ours ];
			$ask    = $ask || ( ! $ours && ( $field['first'] || ( $n && ! $listed ) ) );
			$rows[] = [ 'label' => $name, 'value' => $say[0], 'state' => '', 'status' => $say[1], 'website' => $field ];
			$sum[]  = $name . ( $ours && $main === $host ? '' : ' (' . lcfirst( $say[1]['word'] ) . ')' );
		}
		$rows[] = [ 'label' => $rows ? 'Another brand' : 'Is this a maker’s site?', 'value' => $rows ? '' : 'Find the brand, then save this site as its website.', 'state' => '', 'website' => [ 'find' => true, 'open' => ! $sum, 'here' => $host, 'address' => $at ] ];
		return [ 'id' => 'whose', 'title' => 'Brand website', 'summary' => $sum ? implode( ', ', $sum ) : 'No brand lists this site', 'rows' => $rows, 'text' => '', 'fold' => ! $ask ];
	}

	/** A brand search, or a choice made on a product's page here or a maker's page ($id 0) (mapping()): the brand, or its sites. */
	private static function store_brand( \WP_REST_Request $r, string $op, int $id, callable $out ): \WP_REST_Response {
		$term = absint( $r->get_param( 'term' ) );
		$dry  = (bool) $r->get_param( 'dry' );
		if ( $op === 'brands' ) {
			$q     = trim( sanitize_text_field( (string) $r->get_param( 'q' ) ) );
			$found = mb_strlen( $q ) < 2 ? [] : get_terms( [ 'taxonomy' => 'product_brand', 'hide_empty' => false, 'name__like' => $q, 'number' => self::SEARCH_MAX, 'orderby' => 'name' ] );
			return rest_ensure_response( [ 'rows' => array_map( static fn( $t ) => [ 'term' => (int) $t->term_id, 'name' => html_entity_decode( $t->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'site' => BrandSites::website_host( (int) $t->term_id ) ], is_array( $found ) ? $found : [] ) ] );
		}
		$name = html_entity_decode( (string) get_term_field( 'name', $term, 'product_brand' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( ! $term || ! term_exists( $term, 'product_brand' ) ) {
			return new \WP_REST_Response( [ 'message' => 'That brand no longer exists.' ], 404 );
		}
		if ( $op === 'brand' ) {
			if ( $dry ) {
				return $out( 'Checked, nothing changed: its brand would be ' . $name . '.', [ 'dry' => true ] );
			}
			$set = new \WP_REST_Request( 'POST', '/' . Rest::NS . '/brands' );
			$set->set_param( 'id', $id );
			$set->set_param( 'ids', [ $term ] );
			$res = Rest::set_brands( $set ); // locked against imports, its title recomposed: the Review table's change
			if ( is_wp_error( $res ) ) {
				return new \WP_REST_Response( [ 'message' => $res->get_error_message() ], 400 );
			}
			return $out( 'Its brand is ' . $name . ' now.' );
		}
		if ( $id && ! in_array( $term, array_map( 'intval', (array) wp_get_post_terms( $id, 'product_brand', [ 'fields' => 'ids' ] ) ), true ) ) {
			return new \WP_REST_Response( [ 'message' => 'That isn’t this product’s brand.' ], 400 );
		}
		$save = new \WP_REST_Request( 'POST', '/' . Rest::NS . '/brands/sites' );
		$save->set_param( 'id', $term );
		if ( $op === 'nosite' ) {
			if ( $dry ) {
				return $out( 'Checked, nothing changed: ' . $name . ' would be set aside as having no maker site.', [ 'dry' => true ] );
			}
			$save->set_param( 'gone', true );
			$res = BrandSites::post( $save );
			return $res->get_status() < 300 ? $out( $name . ' is set aside as having no maker site.' ) : $res;
		}
		$site = trim( (string) $r->get_param( 'target' ) );
		$site = preg_match( '#^https?://#i', $site ) ? $site : 'https://' . $site; // "babyaudio.com" is fine
		$host = BrandSites::host( $site );
		if ( ! BrandSites::public_host( $host ) || $host === BrandSites::host( home_url() ) ) {
			return new \WP_REST_Response( [ 'message' => 'That is not a maker’s site: type it like https://babyaudio.com.' ], 400 );
		}
		$was = BrandSites::website_host( $term );
		if ( $op === 'offsite' ) {
			if ( $dry ) {
				return $out( 'Checked, nothing changed: ' . $host . ' would be off ' . $name . '’s sites.', [ 'dry' => true ] );
			}
			$save->set_param( 'remove', $host );
			$res = BrandSites::post( $save ); // refused while products link there
			$now = BrandSites::website_host( $term );
			return $res->get_status() < 300 ? $out( $host . ' is off ' . $name . '’s sites.' . ( $was === $host ? ( $now !== '' ? ' Its brand website is ' . $now . ' now.' : ' It has no brand website now.' ) : '' ) ) : $res;
		}
		if ( $op === 'main' ) {
			if ( $dry ) {
				return $out( 'Checked, nothing changed: ' . $host . ' would be ' . $name . '’s brand website.', [ 'dry' => true ] );
			}
			$typed = trim( (string) $r->get_param( 'target' ) );
			$save->set_param( str_contains( $typed, '://' ) ? 'website' : 'main', $typed ); // a bare site is saved at the address its products link to
			$res = BrandSites::post( $save );
			if ( $res->get_status() >= 300 ) {
				return $res;
			}
			$kept = $was !== '' && $was !== $host && in_array( $was, array_column( BrandSites::website_state( $term )['sites'], 'host' ), true );
			return $out( $host . ' is ' . $name . '’s brand website now' . ( $was !== '' && $was !== $host ? ', in place of ' . $was : '' ) . '.' . ( $kept ? ' ' . $was . ' stays listed as one of its sites.' : '' ) );
		}
		if ( $dry ) {
			return $out( 'Checked, nothing changed: ' . $host . ' would be ' . $name . '’s site.', [ 'dry' => true ] );
		}
		if ( self::brand_sites( [ get_term( $term, 'product_brand' ) ] ) ) { // a further site: the Brand website stays
			$save->set_param( 'roles', [ $host => 'official' ] );
		} else {
			$save->set_param( 'website', $site );
		}
		$res = BrandSites::post( $save );
		return $res->get_status() < 300 ? $out( $host . ' is ' . $name . '’s site now.' ) : $res;
	}

	/* ── One product on this page (protocol 2) ──────────────────────────── */

	/**
	 * Product $id's before/after on this page: each part as the product has it and what this page gives it, worded
	 * from ProductPreview::plan() (the map editor's preview, so the panel never disagrees with a write), and what can
	 * be done here. $poll is set when a write or the picture runner is under way.
	 */
	private static function product_section( string $host, string $url, int $id, int &$poll, bool $row_pick = false, bool $commit = false ): array {
		$title = html_entity_decode( get_the_title( $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$sec   = [ 'title' => $title . ' · #' . $id, 'href' => Module::workbench_url( [ 'q' => (string) $id ] ), 'rows' => [], 'text' => '', 'actions' => [], 'links' => [ [ 'label' => 'Open on ' . self::store_host(), 'href' => (string) get_permalink( $id ) ] ] ];
		$plan  = ProductPreview::plan( $host, $id, true );
		if ( $plan ) { // the product page with what this page gives it, as Write would leave it (owner 2026-11-02)
			array_unshift( $sec['links'], [ 'label' => 'Preview on ' . self::store_host(), 'href' => ProductPreview::signed_url( $host, $id ) ] );
		}
		if ( ! $plan ) {
			$sec['text'] = 'This page isn’t its verified vendor URL yet, so nothing is read from it for this product. Decide its page in Product Data first.';
			return $sec;
		}
		$f      = $plan['fields'];
		$writes = ProductPreview::writes( $plan );
		$status = (string) ( $plan['page']['status'] ?? '' );
		$notes  = [];
		if ( $status !== 'ok' ) {
			$notes[] = $status === 'no_card'
				? ( PageStore::row( (string) $plan['url'] ) && VendorPage::is_listing_page( PageStore::read( (string) PageStore::row( (string) $plan['url'] )['html_file'] ) ) ? 'This is a category page, not this product’s own page, so nothing is read from it. Link the product’s own page.' : 'This page lists several products and none of its cards names this one.' )
				: 'The store has no readable copy of this page yet: Store this page first.';
		}
		if ( $plan['skip'] !== '' ) {
			$notes[] = self::SKIPS[ $plan['skip'] ] ?? 'Product Data leaves this product alone.';
		}
		$sec['rows'] = array_values(
			array_filter(
				[
					self::row_card( $id, $url ),
					self::row_description( (array) $f['description'], $writes ),
					self::row_pictures( (array) $f['pictures'], $writes ),
					self::row_requirements( (array) $f['requirements'], $writes ),
					self::row_items( 'Features', (array) $f['features'], $writes['features'] ?? '' ),
					self::row_items( 'Manuals', (array) $f['manual'], $writes['manual'] ?? '' ),
					self::row_items( 'Videos', (array) $f['videos'], $writes['videos'] ?? '' ),
					isset( $f['audio'] ) ? self::row_items( 'Audio demos', (array) $f['audio'], $writes['audio'] ?? '' ) : null,
					isset( $f['disclaimer'] ) ? self::row_disclaimer( (array) $f['disclaimer'], $writes['disclaimer'] ?? '' ) : null,
					self::row_links( $id ),
				]
			)
		);
		$mapped = (bool) VendorMaps::get( $host );
		$picks  = $mapped || self::starts_itself( $host );
		if ( $row_pick && $plan['skip'] === '' ) {
			foreach ( $sec['rows'] as &$row ) {
				[ $kind, $part ] = self::ROW_PICK[ $row['label'] ] ?? [ '', '' ];
				if ( $kind === 'pictures' || ( $kind === 'map' && $picks ) ) {
					$row['action'] = [ 'kind' => $kind, 'part' => $part, 'product' => $id, 'title' => $title ];
					$row['hint']   = $kind === 'map' ? 'Pick it on this page' : ( $part === 'pictures' ? 'Pick pictures on this page' : 'Pick them on this page' );
				}
			}
			unset( $row );
		}
		foreach ( $sec['rows'] as $k => $row ) { // each part a page elsewhere may give: the maker's other pages and the shops (owner 2026-12-19)
			$for = PictureSources::FOR[ $row['label'] ] ?? '';
			if ( $for !== '' && $plan['skip'] === '' ) {
				$sec['rows'][ $k ]['look']      = PictureSources::of( $id, '', $for );
				$sec['rows'][ $k ]['look_lead'] = PictureSources::lead( $for );
			}
		}
		$lay = null;
		$lt  = null;
		if ( $commit ) {
			[ $lay, $lt ] = self::commit_parts( $sec, $host, $url, $id, $title, $writes, $plan['skip'] === '' && $mapped, $plan );
		}

		$written = ProductPreview::written( $id );
		$running = ( $written['state'] ?? '' ) === 'running';
		$pics    = self::picture_state( $id );
		if ( $running ) {
			$sec['busy'] = 'Writing to this product…';
			$poll        = self::POLL_MS;
		} elseif ( $pics['busy'] ) {
			$sec['busy'] = $pics['text'];
			$poll        = self::POLL_MS;
		} elseif ( PictureDetail::state( $id, Pictures::current( $id ) )['busy'] ) { // its Pictures row says so
			$poll = self::POLL_MS;
		}
		if ( ! $running && ( $written['state'] ?? '' ) === 'error' && ( $written['host'] ?? '' ) === $host ) {
			$notes[] = (string) ( $written['note'] ?? 'The last write didn’t finish.' );
		} elseif ( ! $running && ( $written['state'] ?? '' ) === 'done' && ( $written['host'] ?? '' ) === $host && empty( $written['wrote'] ) && ! empty( $written['note'] ) ) {
			$notes[] = 'The last commit changed nothing. ' . $written['note']; // said, not left to look done
		}
		if ( ! $pics['busy'] && $pics['text'] !== '' ) {
			$notes[] = $pics['text'];
		}
		$vetoes = get_post_meta( $id, self::VETOES_META, true );
		$vetoed = is_array( $vetoes ) ? count( (array) ( $vetoes['rules'] ?? [] ) ) : 0;
		$link   = self::link_record( $id );
		$canwrite = $writes && $plan['skip'] === '' && ! $running && $status === 'ok';
		if ( $commit && $plan['skip'] === '' && $status === 'ok' && self::$v13 ) { // protocol 13: the scope switch and the footer say it
			$notes[] = '';
		} elseif ( $commit && $plan['skip'] === '' && $status === 'ok' ) {
			$notes[] = 'Click a part to choose what it reads. Tick the parts to commit, then review them below: nothing is written until you commit in the review.';
		} elseif ( $canwrite ) {
			$will    = array_map( static fn( $p, $how ) => ucfirst( $p ) . ( $how === 'review' ? ' (a proposal for Review)' : '' ), array_keys( $writes ), $writes );
			$notes[] = 'Write to this product stores this page as you see it, then writes: ' . implode( ', ', $will ) . '. Undo puts back what it changed.';
		} elseif ( ! $running && $status === 'ok' && $plan['skip'] === '' ) {
			$notes[] = 'Nothing to write: the product already has what this page gives. Pick a part on the page for anything it misses.';
		}
		$sec['text'] = implode( ' ', array_filter( $notes, static fn( $n ) => $n !== '' ) );

		if ( $canwrite && ! $commit ) {
			$sec['actions'][] = [ 'id' => 'write', 'label' => 'Write to this product', 'kind' => 'write', 'product' => $id, 'expect' => array_keys( $writes ), 'primary' => true ];
		}
		foreach ( $sec['rows'] as &$row ) {
			if ( $row['label'] === 'Disclaimer' && $plan['skip'] === '' ) {
				$row['edit'] = [ 'product' => $id, 'value' => (string) ( ( (array) ( $f['disclaimer']['current']['items'] ?? [] ) )[0] ?? '' ) ];
			}
		}
		unset( $row );
		$sec['undo'] = [];
		$sec['more'] = [];
		$undo        = static function ( string $text, array $action ) use ( &$sec, $id ): void {
			$sec['undo'][] = [ 'text' => $text, 'action' => $action + [ 'kind' => 'undo', 'product' => $id, 'label' => 'Undo' ] ];
		};
		if ( $lt ) {
			$base = [ 'kind' => 'layout', 'layout' => $lay['i'] ];
			$last = get_transient( self::layout_run_key( $host, (string) $lt['type_key'] ) );
			if ( is_array( $last ) ) {
				$sec['undo'][] = self::layout_undo( $last, $base );
			}
			if ( $lt['status'] !== 'confirmed' && ! self::$v13 ) { // protocol 13: it wrote nothing, beside a commit that does; the layout's commit confirms it
				$sec['more'][] = self::layout_confirm( $base, self::letter( $lay['i'] ) );
			}
		}
		$whole = get_transient( self::layout_run_key( $host, 'site' ) );
		if ( is_array( $whole ) ) {
			$line          = self::layout_undo( $whole, [ 'kind' => 'sitepart' ] );
			$line['text']  = str_replace( 'to the layout', 'to the site', $line['text'] );
			$sec['undo'][] = $line;
		}
		if ( ! $running && ( $written['state'] ?? '' ) === 'done' && ( $written['host'] ?? '' ) === $host && ! empty( $written['wrote'] ) ) {
			$undo( 'Last write to this product: ' . implode( ', ', (array) $written['wrote'] ) . '.', [ 'id' => 'undo', 'what' => 'write' ] );
		}
		if ( $pics['undo'] ) {
			$undo( $pics['exact'] ? 'You set this product’s pictures.' : 'The pictures you picked were added to this product.', [ 'id' => 'undo-pictures', 'what' => 'pictures' ] );
		}
		if ( $vetoed ) {
			$undo( $vetoed === 1 ? 'You vetoed 1 picture, so it stays off this product.' : sprintf( 'You vetoed %d pictures, so they stay off this product.', $vetoed ), [ 'id' => 'undo-vetoes', 'what' => 'vetoes', 'label' => $vetoed === 1 ? 'Allow it again' : 'Allow them again' ] );
		}
		if ( $link ) {
			$undo( 'You linked this page to the product' . ( $link['was'] !== '' ? ' in place of ' . self::short_url( $link['was'] ) : '' ) . '.', [ 'id' => 'undo-link', 'what' => 'link' ] );
		}
		$vids = get_post_meta( $id, self::VIDEOS_META, true );
		if ( is_array( $vids ) && ! empty( $vids['added'] ) ) {
			$undo( sprintf( 'You added %d video(s) to this product.', count( (array) $vids['added'] ) ), [ 'id' => 'undo-videos', 'what' => 'videos' ] );
		}
		$note = get_post_meta( $id, self::DISCLAIMER_META, true );
		if ( is_array( $note ) ) {
			$undo( 'You typed this product’s disclaimer.', [ 'id' => 'undo-disclaimer', 'what' => 'disclaimer' ] );
		}
		$aud = get_post_meta( $id, self::AUDIO_META, true );
		if ( is_array( $aud ) && ! empty( $aud['added'] ) ) {
			$undo( sprintf( 'You added %d audio demo(s) to this product.', count( (array) $aud['added'] ) ), [ 'id' => 'undo-audio', 'what' => 'audio' ] );
		}
		if ( ! $row_pick && $plan['skip'] === '' ) {
			$sec['actions'][] = [ 'id' => 'pictures', 'label' => 'Pick pictures and videos', 'kind' => 'pictures', 'product' => $id, 'title' => $title ];
		}
		if ( ! $row_pick && $mapped ) {
			$sec['actions'][] = [ 'id' => 'map', 'label' => 'Pick a part on this page', 'kind' => 'map', 'product' => $id ];
		}
		if ( $mapped ) {
			$sec['more'][] = [ 'id' => 'next', 'label' => 'Next product with work on this site →', 'help' => 'Opens the next product’s page here, ready to work on.', 'kind' => 'next', 'product' => $id ];
		}
		$from  = (array) get_post_meta( $id, VendorMaps::FILL_SRC, true );
		$check = self::row_match( $id, $url );
		// Doubtful, or another page proposed: "No change needed" means nothing then (owner 2026-11-06). Not Worth checking: most
		// of those are right, versions sharing a page. A page a person confirmed is settled, as in row_match() (2026-12-09: Rhodes
		// V8 Pro, confirmed, still said "Wrong page?" on every part for a proposal of the same page with a tracking code).
		$doubt = ! $check['match']['ok'] && ( $check['status']['kind'] === 'missing' || self::open_proposal( $id, $url ) !== '' );
		foreach ( $sec['rows'] as &$row ) {
			$part = (string) ( self::ROW_PART[ $row['label'] ] ?? '' );
			$was  = (string) ( $from[ $part === 'manual' ? 'manual' : $part ] ?? '' );
			if ( $was !== '' && $row['state'] !== 'add' && self::short_url( $was ) !== self::short_url( $url ) ) {
				$row['state']  = 'old';
				$row['value'] .= ' · read from ' . self::short_url( $was );
			}
			$said = $doubt && $row['state'] === 'ok' ? ( $row['label'] === 'Description' && self::text_on_page( $id, $url ) ? 'copied' : 'doubt' ) : (string) $row['state'];
			$row['status'] = isset( self::STATUS[ $said ] ) ? self::STATUS[ $said ] + [ 'key' => $said ] : null; // its key rides along for badged(); a status replaced later drops it
		}
		unset( $row );
		$sec['key'] = array_values( self::STATUS );
		array_unshift( $sec['rows'], $check );
		return $sec;
	}

	/**
	 * Protocol 7 (owner 2026-11-03: "the user picks criteria for each product meta, then commits either to that product
	 * or to all products linked to any vendor URL in that layout"): each part's row says its criteria (the pick that
	 * reads it: the layout's own, the site's, or the general reader), opens the mapper to pick them, and carries a tick
	 * (on where this product gets a change); the section's commit says what can be committed where. A part commits to
	 * the layout's products only with a pick of the layout's own (PartFill writes the layout's own parts).
	 * @return array{0:?array,1:?array} the page's layout and its type
	 */
	private static function commit_parts( array &$sec, string $host, string $url, int $id, string $title, array $writes, bool $pickable, array $plan ): array {
		$lay  = MapTypes::layout_of( $host, $url );
		$lay  = $lay && $lay['pages'] >= 2 ? $lay : null;
		$t    = $lay ? MapTypes::for_layout( $host, $lay['i'] ) : null;
		$t    = $t && ! is_wp_error( $t ) ? $t : null;
		$site = VendorMaps::get( $host );
		$name = $lay ? 'Layout ' . self::letter( $lay['i'] ) : '';
		$prop = MapProposals::for_page( $host, $lay ? (int) $lay['i'] : null );
		$page = PageStore::row( (string) $plan['url'] );
		$html = $page && $page['status'] === 'ok' && $page['html_file'] !== '' ? PageStore::read( (string) $page['html_file'] ) : '';
		$own  = $html !== '' ? ProductPage::own_html( $id, (string) $plan['url'], $html ) : null;
		$read = Descriptions::plain( (string) ( $plan['raw']['description'] ?? '' ) );
		$parts = [];
		foreach ( $sec['rows'] as &$row ) {
			$k = self::ROW_PART[ $row['label'] ] ?? '';
			if ( $k === '' ) {
				continue;
			}
			$c      = self::criteria( $k, $t, $site, $name );
			$missed = $own !== null && ! empty( $c['sel'] ) && empty( VendorMaps::eval_field( $k, (string) $c['sel'], (string) ( $c['f']['mode'] ?? '' ), $own, (string) $plan['url'], false, (string) ( $c['f']['src'] ?? '' ) )['found'] );
			if ( $missed ) { // "found on 58 of 68" says nothing of this page, and it may be one of the other 10
				$c['text'] .= '. It finds nothing on this page, so the general reader reads it here';
				$c['sel']   = '';
			}
			$c               = self::proposed( $c, $prop[ $k ] ?? null, $name );
			$row['criteria'] = $c['text'];
			$row['pick']     = self::pick_switch( (string) $c['source'], $missed, $name );
			$row['sel']      = (string) ( $c['sel'] ?? '' ); // the panel outlines what it reads on the page while the row is hovered
			if ( $k === 'description' && $row['sel'] === '' && $read !== '' ) {
				$row['find'] = [ mb_substr( $read, 0, 60 ), mb_substr( $read, -60 ) ]; // no selector to follow: the text's two ends find what was read
			}
			if ( $k === 'description' && $read !== '' ) {
				$row['ends'] = self::block_ends( (string) $plan['raw']['description'] ); // what was read, and nothing the reader left out between
			}
			if ( $k === 'requirements' && $row['state'] === 'missing' && ( $c['f']['mode'] ?? '' ) === 'follow' && $own !== null ) { // it says where they are, and that page can't be read yet
				$went = VendorMaps::eval_field( $k, (string) $c['sel'], 'follow', $own, (string) $plan['url'], false );
				if ( ! empty( $went['link'] ) && empty( $went['stored'] ) ) {
					$row['state'] = 'away';
					$row['value'] = 'None · kept on ' . VendorMaps::host( (string) $went['link'] ) . ', not stored yet';
					$row['away']  = [ 'label' => 'Open it to pick the part ↗', 'url' => (string) $went['link'] ];
				}
			}
			if ( $k === 'features' && $row['sel'] === '' ) { // the lists on the page, no pick: each item is outlined, as they can come from more than one list
				$row['items'] = array_values( (array) ( ( $plan['fields']['features']['proposed']['items'] ?? [] ) ?: ( $plan['fields']['features']['current']['items'] ?? [] ) ) );
			}
			$row['has']      = self::evidence( $k, (array) ( $plan['fields'][ $k ] ?? [] ) );
			if ( $k === 'pictures' && $plan['skip'] === '' ) { // before and after, set here and committed with the rest (PictureSet)
				$row['gallery'] = PictureSet::view( $id, $host, (array) ( $plan['fields']['pictures'] ?? [] ), $c['source'] !== 'generic' && ! $missed, isset( $writes['pictures'] ) );
			}
			$row['commit']   = [ 'key' => $k, 'checked' => isset( $writes[ $k ] ) ];
			$parts[ $k ]     = [ 'label' => $row['label'], 'layout' => $lay && $c['source'] === 'layout' && isset( PartFill::PLAN_FIELD[ $k ] ), 'site' => ! empty( $site['fields'][ $k ]['sel'] ) && isset( PartFill::PLAN_FIELD[ $k ] ) ];
			if ( $pickable ) { // on a site with no map a row keeps the picker: there are no criteria to choose
				$row['action'] = [ 'kind' => 'map', 'part' => $k, 'product' => $id, 'title' => $title ];
				$row['hint']   = ! empty( $c['proposal'] ) ? 'Inspect the proposal' : ( $c['source'] === 'generic' ? 'Pick criteria' : 'Change criteria' );
			}
		}
		unset( $row );
		$sec['commit'] = [
			'product' => $id,
			'writes'  => array_keys( $writes ),
			'parts'   => $parts,
			'layout'  => $lay && ! self::$v12 ? [ 'i' => $lay['i'], 'name' => $name, 'products' => $t ? count( PartFill::layout_products( $host, $t ) ) : self::layout_count( $host, $lay['i'] ) ] : null, // protocol 12: the layout's map section commits its products
			'site'    => $site && ! ( self::$v12 && $lay ) ? [ 'products' => count( VendorMaps::site_products( $host ) ) ] : null,
		];
		return [ $lay, $t ];
	}

	/**
	 * The opening and closing words of each heading, paragraph and list item of a description, in order: the panel outlines
	 * those on the page. One box around the whole text also held what the reader leaves out (owner 2026-12-29,
	 * safariaudio.com: "Plugin Requirements" was outlined as part of the description).
	 * @return array<int,array{0:string,1:string}>
	 */
	private static function block_ends( string $html ): array {
		preg_match_all( '#<(h[1-6]|p|li)\b[^>]*>(.*?)</\1>#is', $html, $m );
		$text = array_filter( array_map( [ Descriptions::class, 'plain' ], array_slice( $m[2], 0, self::ENDS_MAX ) ), 'strlen' );
		return array_values( array_map( static fn( string $t ): array => [ mb_substr( $t, 0, self::ENDS_CHARS ), mb_substr( $t, -self::ENDS_CHARS ) ], $text ) );
	}

	/**
	 * Owner 2026-12-08 ("The user should be able to toggle between the 'general reader' and custom selections"): a row's
	 * Reader | My pick switch. mine: a pick reads it (the layout's or the site's); clears: which one Reader takes away.
	 */
	private static function pick_switch( string $source, bool $missed, string $name ): array {
		$mine = in_array( $source, [ 'layout', 'site' ], true );
		return [
			'mine'   => $mine,
			'missed' => $missed,
			'help'   => ! $mine ? 'The general reader reads it: no pick.' : ( $source === 'layout' ? sprintf( 'Removes %s’s pick, so the general reader reads it (or the site’s pick, if it has one).', $name ) : 'Removes the site’s pick, for every page of the site, so the general reader reads it.' ),
		];
	}

	/**
	 * Owner 2026-12-09 ("the user needs to be able to view what content makes that evaluation"): what the product has for a
	 * part, item by item, for its open row. t: the item in words; u: its link; i: its picture; m: what finds it on the page
	 * (a video's id, or an address's path), so the panel outlines each one and says when it isn't on the page as shown.
	 * @return list<array{t:string,u?:string,i?:string,m?:string}>
	 */
	private static function evidence( string $k, array $f ): array {
		$cur = (array) ( $f['current'] ?? [] );
		if ( $k === 'description' ) {
			$text = Descriptions::plain( (string) ( $cur['html'] ?? '' ) );
			return $text !== '' ? [ [ 't' => mb_strimwidth( $text, 0, self::HAS_CHARS, '…' ) ] ] : [];
		}
		if ( $k === 'pictures' ) {
			$imgs = array_slice( (array) ( $cur['images'] ?? [] ), 0, self::HAS_MAX );
			update_meta_cache( 'post', array_map( static fn( $p ) => (int) ( $p['id'] ?? 0 ), $imgs ) );
			return array_map(
				static function ( $p ) {
					$from = (string) get_post_meta( (int) ( $p['id'] ?? 0 ), \MMI_Media_Helper::SOURCE_URL_META_KEY, true );
					$url  = (string) ( $p['url'] ?? '' );
					return array_filter( [ 't' => $from !== '' ? 'From ' . VendorMaps::host( $from ) : 'Uploaded to the store', 'u' => $from, 'i' => (string) ( wp_get_attachment_image_url( (int) ( $p['id'] ?? 0 ), 'thumbnail' ) ?: $url ), 'm' => self::find_key( $from ) ] );
				},
				$imgs
			);
		}
		if ( $k === 'requirements' ) {
			$out = [];
			foreach ( [ 'mac' => 'Mac', 'windows' => 'Windows', 'linux' => 'Linux' ] as $os => $name ) {
				if ( isset( $cur[ $os ] ) ) {
					$say   = array_filter( [ (string) ( $cur[ $os ]['version'] ?? '' ), implode( ', ', array_map( static fn( $p ) => strtoupper( str_replace( '-', ' ', (string) $p ) ), (array) ( $cur[ $os ]['plugins'] ?? [] ) ) ) ] );
					$out[] = [ 't' => $name . ( $say ? ': ' . implode( ' · ', $say ) : '' ) ];
				}
			}
			return $out;
		}
		return array_map(
			static function ( $item ) {
				$item = (string) $item;
				if ( ! preg_match( '~https?://\S+~', $item, $m ) ) {
					return [ 't' => mb_strimwidth( $item, 0, self::HAS_CHARS, '…' ) ];
				}
				$said = trim( str_replace( $m[0], '', $item ) );
				$addr = VendorMaps::host( $m[0] ) . (string) wp_parse_url( $m[0], PHP_URL_PATH ) . ( (string) wp_parse_url( $m[0], PHP_URL_QUERY ) !== '' ? '?' . wp_parse_url( $m[0], PHP_URL_QUERY ) : '' );
				return array_filter( [ 't' => $said !== '' ? $said . ' · ' . $addr : $addr, 'u' => $m[0], 'm' => self::find_key( $m[0] ) ] );
			},
			array_slice( (array) ( $cur['items'] ?? [] ), 0, self::HAS_MAX )
		);
	}

	/** What finds an address on a page: a YouTube or Vimeo id, else its path (decoded, lower case), when long enough to be its own. */
	private static function find_key( string $url ): string {
		if ( preg_match( '~(?:youtube(?:-nocookie)?\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|v/)|youtu\.be/)([A-Za-z0-9_-]{11})~', $url, $m ) ) {
			return $m[1];
		}
		if ( preg_match( '~vimeo\.com/(?:video/)?(\d{6,})~', $url, $m ) ) {
			return $m[1];
		}
		$path = strtolower( trim( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ), '/' ) );
		return mb_strlen( $path ) >= self::HAS_KEY ? $path : '';
	}

	/** A part's criteria in words, and where they come from: layout (its own pick), site (the site map's pick) or generic. */
	private static function criteria( string $k, ?array $t, ?array $site, string $name ): array {
		$f = $t ? (array) ( $t['fields'][ $k ] ?? [] ) : [];
		if ( ! empty( $f['sel'] ) ) {
			$live = $t['status'] === 'confirmed' || ! empty( $f['live'] );
			return [ 'source' => 'layout', 'sel' => (string) $f['sel'], 'f' => $f, 'text' => sprintf( 'Criteria: %s’s pick, found on %d of %d stored pages%s', $name, (int) ( $f['found'] ?? 0 ), (int) ( $f['of'] ?? 0 ), $live ? '' : ' (in use once committed to the layout)' ) ];
		}
		$f = $site ? (array) ( $site['fields'][ $k ] ?? [] ) : [];
		if ( ! empty( $f['sel'] ) && empty( $f['health']['broken'] ) ) {
			return [ 'source' => 'site', 'sel' => (string) $f['sel'], 'f' => $f, 'text' => sprintf( 'Criteria: the site’s pick, found on %d of %d stored pages%s', (int) ( $f['found'] ?? 0 ), (int) ( $f['of'] ?? 0 ), $name !== '' && ! self::$v12 ? sprintf( '. Pick it for %s to commit it to the layout', $name ) : '' ) ];
		}
		return [ 'source' => 'generic', 'text' => $k === 'features' ? 'Criteria: the lists on this page' : 'Criteria: none picked; the general reader' ];
	}

	/** A part's criteria with Claude's proposal waiting for inspection (MapProposals). */
	private static function proposed( array $c, ?array $p, string $name ): array {
		if ( ! $p || $p['status'] !== 'proposed' || $c['source'] === 'layout' ) {
			return $c;
		}
		$c['text']    .= sprintf( '. Proposed by Claude for %s: found on %d of %d stored pages. Click to inspect it.', $p['layout'] < 0 ? 'the whole site' : $name, $p['found'], $p['of'] );
		$c['proposal'] = true;
		return $c;
	}

	/** The site's products whose verified page is one of layout $i's pages (before the layout has a type of its own). */
	private static function layout_count( string $host, int $i ): int {
		$key  = static fn( string $u ) => preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) ) ) . rtrim( strtolower( (string) wp_parse_url( $u, PHP_URL_PATH ) ), '/' );
		$urls = array_flip( array_map( $key, (array) ( MapTypes::layout_pages( $host )[ $i ]['urls'] ?? [] ) ) );
		return count( array_filter( VendorMaps::site_products( $host ), static fn( $p ) => isset( $urls[ $key( (string) $p['url'] ) ] ) ) );
	}

	/** The product's description is word for word on this stored page: how a wrong page's text shows on the product. */
	private static function text_on_page( int $id, string $url ): bool {
		$pg = PageStore::row( $url );
		if ( ! $pg || $pg['status'] !== 'ok' ) {
			return false;
		}
		$words = static fn( string $html ) => trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		$head  = mb_substr( $words( (string) get_post_field( 'post_content', $id ) ), 0, self::SAME_TEXT );
		return mb_strlen( $head ) === self::SAME_TEXT && mb_stripos( $words( PageStore::read( (string) $pg['html_file'] ) ), $head ) !== false;
	}

	/** A row's state: add (a write fills or changes it), ok (it has it), missing (it lacks it and this page gives none), warn. */
	private static function row_state( bool $has, string $write ): string {
		if ( $write === 'write' ) {
			return 'add';
		}
		if ( $write === 'review' ) {
			return 'warn';
		}
		return $has ? 'ok' : 'missing';
	}

	private static function row_description( array $f, array $writes ): array {
		$now  = (int) ( $f['current']['chars'] ?? 0 );
		$page = (int) ( $f['proposed']['chars'] ?? 0 );
		$has  = $now >= Enrichment::THIN_CHARS;
		$nowt = $now ? number_format( $now ) . ' characters' : 'None';
		$v    = match ( (string) ( $f['action'] ?? '' ) ) {
			'fill'       => $nowt . ' → ' . number_format( $page ) . ' from this page',
			'refresh'    => $nowt . ' (our earlier write) → ' . number_format( $page ) . ' from this page',
			'same'       => $nowt . ' · the same as this page gives',
			'maker'      => $nowt . ' → the maker’s ' . number_format( $page ) . ' from this page',
			'proposal'   => $nowt . ' → a ' . number_format( $page ) . '-character proposal from this page waits in Review',
			'too_little' => $nowt . ( $page ? ' · this page gives only ' . number_format( $page ) : ' · this page gives none' ),
			'no_page'    => $nowt,
			default      => $nowt . ( $page ? ' · kept (this page gives ' . number_format( $page ) . ')' : '' ),
		};
		return [ 'label' => 'Description', 'value' => $v, 'state' => self::row_state( $has, $writes['description'] ?? '' ) ];
	}

	private static function row_pictures( array $f, array $writes ): array {
		$now   = count( (array) ( $f['current']['images'] ?? [] ) );
		$merge = (array) ( $f['merge'] ?? [] );
		$found = (int) ( $f['proposed']['found'] ?? 0 );
		if ( $merge ) {
			$v = $now . ' now · ' . ( (string) ( $merge['summary'] ?? '' ) !== '' ? (string) $merge['summary'] : 'nothing new on this page' );
		} elseif ( ( $f['action'] ?? '' ) === 'no_page' ) {
			$v = $now . ' now';
		} else {
			$why = (string) ( $f['why'] ?? '' ); // settled already: no reason the page's couldn't be used
			$why = in_array( $why, [ 'already_standard', 'vendor_done', 'person_picked', 'nothing_to_add' ], true ) ? '' : ', not used: ' . ( Pictures::REASONS[ $why ] ?? 'kept as they are' );
			$v   = $now . ' now · ' . ( $found ? $found . ' on this page' . $why : 'no pictures read on this page' );
		}
		$new   = array_values( array_filter( (array) ( $merge['final'] ?? [] ), static fn( $p ) => ( $p['kind'] ?? '' ) === 'new' && empty( $p['att'] ) ) );
		$thumbs = array_slice( array_map( static fn( $p ) => (string) $p['url'], $new ), 0, self::THUMBS );
		$row    = [ 'label' => 'Pictures', 'value' => $v . ( $now ? '' : '. Pick them on the page.' ), 'state' => self::row_state( $now > 0, $writes['pictures'] ?? '' ) ];
		return $thumbs ? $row + [ 'thumbs' => $thumbs, 'thumb_action' => [ 'kind' => 'veto', 'label' => 'Don’t add this picture to the product' ] ] : $row;
	}

	private static function row_requirements( array $f, array $writes ): array {
		$names = [ 'mac' => 'Mac', 'windows' => 'Windows', 'linux' => 'Linux' ];
		$now   = array_values( array_intersect_key( $names, (array) ( $f['current'] ?? [] ) ) );
		$page  = array_values( array_intersect_key( $names, array_diff_key( (array) ( $f['proposed'] ?? [] ), [ 'platforms' => 1 ] ) ) );
		$plan  = $f['action'] ?? 'none';
		$v     = ( $now ? implode( ', ', $now ) : 'None' );
		if ( is_array( $plan ) ) {
			$say = [ 'fill' => 'added', 'same' => 'the same', 'locked' => 'locked', 'replace' => 'newer, for Review', 'review' => 'differs, for Review' ];
			$per = [];
			foreach ( $names as $os => $name ) {
				if ( isset( $plan[ $os ] ) && is_string( $plan[ $os ] ) ) {
					$per[] = $name . ' ' . ( $say[ $plan[ $os ] ] ?? $plan[ $os ] );
				}
			}
			$v .= ' · this page: ' . ( $per ? implode( ', ', $per ) : implode( ', ', $page ) );
		} elseif ( $plan === 'no_page' ) {
			$v .= '';
		} else {
			$v .= ' · none read from this page'; // not "names none": the layout's map may say the page shows them and nothing reads them
		}
		return [ 'label' => 'System requirements', 'value' => $v, 'state' => self::row_state( (bool) $now, $writes['requirements'] ?? '' ) ];
	}

	private static function row_items( string $label, array $f, string $write ): array {
		$now  = count( (array) ( $f['current']['items'] ?? [] ) );
		$page = count( (array) ( $f['proposed']['items'] ?? [] ) );
		$nowt = $now ? $now . ' now' : 'None';
		if ( $now && $label === 'Features' ) { // a count alone hid a pager stored as features (2026-11-04)
			$nowt .= ': ' . implode( ', ', array_map( static fn( $i ) => mb_strimwidth( (string) $i, 0, 44, '…' ), array_slice( (array) $f['current']['items'], 0, 3 ) ) ) . ( $now > 3 ? ', …' : '' );
		}
		$v    = match ( (string) ( $f['action'] ?? '' ) ) {
			'fill'        => $nowt . ' → ' . $page . ' from this page',
			'no_list'     => $nowt . ( $page ? ' · ' . $page . ' in this page’s lists' : ' · no feature list found on this page: pick it on the page' ),
			'not_mapped'  => $nowt . ( $now ? '' : ' · not mapped on this site: pick it on the page' ),
			'mapped_none' => $nowt . ' · the site map’s part finds none on this page',
			'no_page'     => $nowt,
			default       => $nowt . ( $page ? ' · kept (this page gives ' . $page . ')' : '' ),
		};
		return [ 'label' => $label, 'value' => $v, 'state' => self::row_state( $now > 0, $write ) ];
	}

	/** A product's note, shown as "Note:" on its page. Having none is normal, so it is never Missing. */
	private static function row_disclaimer( array $f, string $write ): array {
		$now  = (string) ( ( (array) ( $f['current']['items'] ?? [] ) )[0] ?? '' );
		$page = (string) ( ( (array) ( $f['proposed']['items'] ?? [] ) )[0] ?? '' );
		$v    = $now !== '' ? '“' . $now . '”' : 'None';
		if ( $write === 'write' ) {
			$v .= ' → “' . $page . '” from this page';
		} elseif ( $page !== '' && $page !== $now ) {
			$v .= ' · kept (this page says “' . $page . '”)';
		} elseif ( $now === '' ) {
			$v .= ' · nothing picked on this page';
		}
		return [ 'label' => 'Disclaimer', 'value' => $v, 'state' => $write === 'write' ? 'add' : 'ok' ];
	}

	/**
	 * How well a product's vendor page matches it (owner 2026-11-04: "The user needs to be able to check if a host URL
	 * product is mapped incorrectly to a vendor URL"): UrlReview's rating in words, or a person's word that it is right.
	 * @return array{n:?int,kind:string,word:string,help:string,ok:bool}
	 */
	private static function match_of( int $id, ?int $n = null ): array {
		$url = (string) get_post_meta( $id, 'vendor_product_url', true );
		if ( $url !== '' && (string) get_post_meta( $id, self::PAGE_OK, true ) === $url ) {
			return [ 'n' => null, 'kind' => 'ok', 'word' => 'Confirmed', 'help' => 'You said this is its page.', 'ok' => true ];
		}
		$e   = UrlReview::current( [ $id ], true )[ $id ] ?? null;
		$n ??= $e && $e['confidence'] ? (int) $e['confidence']['n'] : null;
		$why = implode( ' ', array_map( static fn( $x ) => preg_replace( '/^Its /', 'The page’s ', $x[1] ) . '.', array_filter( (array) ( $e['notes'] ?? [] ), static fn( $x ) => in_array( $x[0], [ 'caution', 'bad' ], true ) ) ) );
		if ( $n === null ) {
			return [ 'n' => null, 'kind' => '', 'word' => 'Not checked yet', 'help' => 'Its page hasn’t been compared with it yet.', 'ok' => false ];
		}
		return $n >= self::MATCH_FINE
			? [ 'n' => $n, 'kind' => 'ok', 'word' => 'Looks right', 'help' => 'The page’s title and address name this product.', 'ok' => false ]
			: [ 'n' => $n, 'kind' => $n < self::MATCH_DOUBT ? 'missing' : 'review', 'word' => $n < self::MATCH_DOUBT ? 'Doubtful' : 'Worth checking', 'help' => $why !== '' ? $why : 'The page doesn’t clearly name this product.', 'ok' => false ];
	}

	/** The page waiting for a decision as product $id's own, on any of its brand's sites, other than $url. '' when none is. */
	private static function open_proposal( int $id, string $url ): string {
		$row = UrlFinder::row( $id );
		return $row && $row['status'] === 'candidate' && str_starts_with( (string) $row['url'], 'http' ) && ! UrlFinder::same_url( (string) $row['url'], $url ) ? (string) $row['url'] : '';
	}

	/** The row's label when a page is proposed. */
	private static function proposed_status( string $open ): array {
		return [ 'kind' => 'review', 'word' => 'Other page proposed', 'help' => self::short_url( $open ) . ' is proposed as its page: use it below, or say this one’s right.' ];
	}

	/** On a page listing several products, which card is this one's: hovering the row outlines the card and brings it into view. */
	private static function row_card( int $id, string $url ): ?array {
		if ( SharedPages::relation( $id, $url )['kind'] !== 'several' ) {
			return null;
		}
		$pg   = PageStore::row( $url );
		$html = $pg && $pg['status'] === 'ok' ? PageStore::read( (string) $pg['html_file'] ) : '';
		$card = $html !== '' ? SharedPages::card( $html, $id, $url ) : null;
		if ( ! $card ) {
			return null;
		}
		$row = [ 'label' => 'Its card on this page', 'value' => (string) $card['name'], 'state' => 'ok' ];
		return (string) $card['id'] !== '' ? $row + [ 'sel' => '[id="' . $card['id'] . '"]' ] : $row;
	}

	/** The product's page, against it: first among its rows, with what can be done about it. */
	private static function row_match( int $id, string $url ): array {
		$m    = self::match_of( $id );
		$open = $m['ok'] ? '' : self::open_proposal( $id, $url );
		return [
			'label'  => 'Is this its page?',
			'value'  => '“' . self::page_title( $url ) . '”',
			'state'  => 'ok',
			'status' => $open !== '' ? self::proposed_status( $open ) : [ 'kind' => $m['kind'], 'word' => $m['word'], 'help' => $m['help'] ],
			'match'  => [ 'product' => $id, 'title' => html_entity_decode( get_the_title( $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'ok' => $m['ok'], 'likely' => $m['kind'] === 'ok' && $open === '' ? [] : self::likely_pages( $id, VendorMaps::host( $url ) ) ],
		];
	}

	/**
	 * Pages of the site's list that may be product $id's own, by what their addresses say: "caffeine-sound-pack-for-lounge-
	 * lizard-ep4", "bt-modern-wave". Its name's words must be in the address and the address's words in its title: one
	 * shared word ("cubase", "overloud-thu") is no match. UrlFinder's matcher reads the names a shop's list gives; a
	 * sitemap gives none. @return array<int,array{url:string,short:string}>
	 */
	private static function likely_pages( int $id, string $host ): array {
		global $wpdb;
		self::$pages[ $host ] ??= array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT url FROM ' . VendorCatalog::table() . ' WHERE host = %s', $host ) ) );
		$bare  = static fn( string $s ) => (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', mb_strtolower( $s ) );
		$words = static fn( string $s ) => array_values( array_filter( (array) preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $s ) ), static fn( $w ) => mb_strlen( (string) $w ) >= 2 && ! in_array( $w, self::SLUG_STOP, true ) ) );
		$title = html_entity_decode( get_the_title( $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$brand = wp_get_post_terms( $id, 'product_brand', [ 'fields' => 'names' ] );
		$name  = (string) preg_replace( '/^' . preg_quote( html_entity_decode( (string) ( is_array( $brand ) ? ( $brand[0] ?? '' ) : '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), '/' ) . '\s*/iu', '', $title );
		$head  = $words( (string) ( preg_split( '/\s[–—-]\s|\(|:/u', $name )[0] ?? '' ) );
		$all   = $bare( $title );
		$now   = (string) get_post_meta( $id, 'vendor_product_url', true );
		$hits = [];
		$row  = UrlFinder::row( $id );
		$lead = $row && $row['status'] === 'candidate' && str_starts_with( (string) $row['url'], 'http' ) && ! UrlFinder::same_url( (string) $row['url'], $now ) ? [ [ 'url' => (string) $row['url'], 'short' => self::short_url( (string) $row['url'] ), 'proposed' => true ] ] : [];
		foreach ( self::$pages[ $host ] as $u ) {
			$seg  = basename( rtrim( (string) wp_parse_url( $u, PHP_URL_PATH ), '/' ) );
			$slug = $bare( $seg );
			$own  = $words( (string) preg_replace( '/\.(?:html?|php)$/i', '', $seg ) );
			$miss = count( array_filter( $head, static fn( $w ) => ! str_contains( $slug, $w ) ) );
			$lost = count( array_filter( $own, static fn( $w ) => ! str_contains( $all, $w ) ) );
			if ( $own && ! UrlFinder::same_url( $u, $now ) && $miss <= ( count( $head ) >= 3 ? 1 : 0 ) && $lost <= ( count( $own ) >= 5 ? 1 : 0 ) ) {
				$hits[ $u ] = count( $own ) - $lost - $miss;
			}
		}
		arsort( $hits );
		$more = array_filter( array_keys( $hits ), static fn( $u ) => ! $lead || ! UrlFinder::same_url( (string) $u, (string) $lead[0]['url'] ) );
		return array_slice( array_merge( $lead, array_map( static fn( $u ) => [ 'url' => (string) $u, 'short' => self::short_url( (string) $u ) ], array_values( $more ) ) ), 0, self::LIKELY_MAX );
	}

	private static function page_title( string $url ): string {
		$pg = PageStore::row( $url );
		$t  = $pg ? trim( html_entity_decode( (string) $pg['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) : '';
		return $t !== '' ? $t : self::short_url( $url );
	}

	/** A bundle's links, which the product page draws by itself (DescLinks). Null for any other product. */
	private static function row_links( int $id ): ?array {
		if ( ! DescLinks::lists( $id ) ) {
			return null;
		}
		$m    = DescLinks::map( $id );
		$to   = array_values( array_unique( array_column( $m['links'], 'text' ) ) );
		$v    = $to ? 'Linked to their pages on the store: ' . implode( ', ', $to ) . '.' : 'None of this page’s links lead to a product we sell.';
		$left = array_slice( $m['none'], 0, 6 );
		$none = $left ? ' No product here for: ' . implode( ', ', $left ) . ( count( $m['none'] ) > 6 ? sprintf( ' and %d more', count( $m['none'] ) - 6 ) : '' ) . ', so those stay plain words.' : '';
		return [ 'label' => 'Links in the description', 'value' => $v . $none, 'state' => 'auto' ];
	}

	/**
	 * The pictures a person picked here: waiting for the runner (busy, its place), or what the runner did with them.
	 * @return array{busy:bool,text:string,undo:bool,exact:bool}
	 */
	private static function picture_state( int $id ): array {
		$meta = get_post_meta( $id, Pictures::PICKED_META, true );
		if ( ! is_array( $meta ) || empty( $meta['at'] ) ) {
			return [ 'busy' => false, 'text' => '', 'undo' => false, 'exact' => false ];
		}
		$exact = ! empty( $meta['exact'] );
		$q    = Pictures::queue_status( [ $id ] );
		$item = ( (array) $q['items'] )[ $id ] ?? null;
		$n    = count( (array) $meta['urls'] );
		if ( Pictures::picked( $id ) ) {
			$where = $item && $item['ahead'] ? sprintf( ' (%d ahead of it)', (int) $item['ahead'] ) : '';
			$when  = $item && $item['eta'] ? sprintf( ', in about %d min', max( 1, (int) round( $item['eta'] / 60 ) ) ) : '';
			$state = in_array( $q['runner']['mode'], [ 'paused', 'limit', 'stopped' ], true ) ? ' The picture runner is ' . $q['runner']['mode'] . ( $q['runner']['note'] !== '' ? ': ' . $q['runner']['note'] : '' ) . '.' : '';
			return [ 'busy' => true, 'text' => sprintf( $exact ? 'The %d picture(s) you set wait for the picture runner%s%s. Until then the product keeps what it has.' : 'The %d picture(s) you picked wait for the picture runner%s%s.', $n, $where, $when ) . $state, 'undo' => false, 'exact' => $exact ];
		}
		if ( ! $item || strtotime( (string) $meta['at'] . ' UTC' ) < time() - DAY_IN_SECONDS ) {
			return [ 'busy' => false, 'text' => '', 'undo' => false, 'exact' => $exact ];
		}
		$said = match ( $exact ? 'set:' . $item['status'] : $item['status'] ) {
			'set:applied' => 'The product has the pictures you set.',
			'set:skipped' => $item['reason'] === 'nothing_to_add' ? 'The product had exactly those pictures already.' : 'The pictures you set weren’t written: ' . ( Pictures::REASONS[ $item['reason'] ] ?? $item['reason'] ) . '.',
			'set:error'   => 'One of the pictures you set couldn’t be downloaded, so the product keeps the pictures it had.',
			'applied' => 'The picture runner added the pictures you picked that the product didn’t have.',
			'skipped' => 'The picture runner added none of the pictures you picked: ' . ( $item['reason'] === 'nothing_to_add' ? 'the product has them all already.' : ( Pictures::REASONS[ $item['reason'] ] ?? $item['reason'] ) . '.' ),
			'error'   => 'The picture runner couldn’t download the pictures you picked.',
			default   => '',
		};
		return [ 'busy' => false, 'text' => $said, 'undo' => $item['status'] === 'applied', 'exact' => $exact ];
	}

	/* ── A layout's map (protocol 12, LayoutMaps) ─────────────────────────── */

	/**
	 * Owner 2026-11-15: on a page of a layout (a vendor product page template), its map as a whole: each part picked here,
	 * the site's, the general reader's or not on its pages, with what it does on the layout's products; a part the pages
	 * don't have is marked so in one click; then Commit vendor product map, with what it will write, or why it can't.
	 */
	private static function template_section( string $host, string $url, int $i, ?array $here, array $steps, bool $pick = false ): ?array { // $pick: this copy draws the layouts' chooser, so the other layouts are no rows here
		$v = LayoutMaps::view( $host, $i, null, LayoutMaps::CHECK_PAGES );
		if ( ! $v ) {
			return null;
		}
		$l    = self::layout_rows( $v, $i, self::layout_page( $host, $url, $i ) );
		$name = 'Layout ' . $v['letter'];
		[ $rows, $done, $mine ] = self::with_steps( $l['rows'], $steps, $host, $url, $here, $i, $pick ); // $mine: an undone commit step it gave no row (said even when the commit can't run yet: $l['said'] tells why)
		foreach ( $pick ? $rows : [] as $k => $row ) { // the footer's button names the part
			if ( $row['tier'] === 'hand' && ( $row['action']['kind'] ?? '' ) === 'map' ) {
				$rows[ $k ]['action'] += [ 'label' => sprintf( 'Pick %s on this page', strtolower( (string) $row['label'] ) ) ];
			}
		}
		$wait = $v['recheck'] ? self::recheck_wait( $host, $v['recheck'] ) : null; // owner 2026-12-28: "I see no red areas". A re-read holds the commit too, and is no part's fault
		$why  = $v['losses'] ? ' It can’t be committed until the red parts are fixed.' : '';
		if ( $wait ) {
			$why = $wait['held'] ? ' The site’s pages have to be read again before it can be committed.' : ' Commit opens when the site’s pages have been read again.';
			$why .= $pick ? '' : ' ' . $wait['now']; // with the chooser, the bar says it (with_chooser())
		}
		$sec  = [
			'id'      => 'layout',
			'title'   => $pick ? sprintf( 'This page’s layout: %s', $v['letter'] ) : sprintf( '%s’s map · %d %s built like this one', $name, $v['products'], $v['products'] === 1 ? 'product' : 'products' ),
			'badge'   => [ 'committed' => [ 'word' => 'Committed', 'kind' => 'ok' ], 'changed' => [ 'word' => 'Changed since its commit', 'kind' => 'review' ] ][ $v['status'] ] ?? [ 'word' => 'Not committed', 'kind' => 'review' ],
			'summary' => $pick ? self::layout_holds( $v ) : ( $steps ? sprintf( 'This site’s map: %d of %d steps done', $done, count( $steps ) ) . ( $mine ? ' · one left is committing this map' : '' ) : '' ),
			'href'    => Module::workbench_url( [ 'site' => $host ] ),
			'rows'    => array_map( static fn( $r ) => array_diff_key( $r, [ 'group' => 1 ] ), $rows ),
			'groups'  => $pick ? self::ELSEWHERE : self::TIERS,
			'text'    => $l['said'] . $why,
			'actions' => $wait && ! $pick && self::$v14 ? $wait['actions'] : [],
		];
		if ( $l['commit']['can'] ) {
			$sec['actions'][] = [ 'id' => 'layoutcommit', 'kind' => 'layoutcommit', 'layout' => $i, 'label' => sprintf( 'Commit %s’s map to your %s', $name, self::counted( (int) $v['products'], 'product', 'products' ) ), 'confirm' => sprintf( 'Commit to %s’s %d products? Click again', $name, $v['products'] ), 'primary' => ! $pick ]; // with the chooser, the footer's button commits the site
		}
		if ( $v['losses'] && self::$current ) { // the panel's review of it: the pages, and the ways to settle each part
			$sec['actions'][] = [ 'id' => 'layoutissues', 'kind' => 'issues', 'label' => sprintf( 'See what %s waits on', $name ), 'map' => [ 'key' => self::layout_sig( $host, $i ) ] + $l['commit'], 'primary' => ! $pick ];
		}
		return $sec;
	}

	/**
	 * Owner 2026-12-06 ("there is simply too much for a user to keep an eye on"): the site's map steps are the layout's
	 * Needs you rows, not a list of their own beside its parts. A step for one of the layout's parts is that part's row
	 * (its tag, its why, its button: on another page, Open that page and pick); any other step left is a row of its own;
	 * the step that commits this layout is the section's commit. Rows come blocked first, then what needs you in step
	 * order, then what the readers do by themselves. @return array{0:array<int,array>,1:int,2:bool} rows, steps done, commit step left
	 */
	private static function with_steps( array $rows, array $steps, string $host, string $url, ?array $here, int $i, bool $pick = false ): array {
		$extra  = [];
		$mine   = $pick ? array_flip( array_map( [ self::class, 'page_key' ], (array) ( MapTypes::layout_pages( $host )[ $i ]['urls'] ?? [] ) ) ) : [];
		$commit = false;
		foreach ( $steps as $n => $s ) {
			$part = (string) ( $s['part'] ?? '' );
			if ( $s['done'] ) {
				continue;
			}
			if ( $part === '' && isset( $s['layout'] ) && (int) $s['layout'] === $i ) {
				$commit = true;
				continue; // this layout's commit: the section's own button
			}
			if ( $pick && $part === '' && isset( $s['layout'] ) ) {
				continue; // another layout's commit: that layout, in the chooser
			}
			$ours = ! $pick || ! isset( $s['url'] ) || ( $s['layout'] ?? -1 ) === $i || isset( $mine[ self::page_key( (string) $s['url'] ) ] ); // with the chooser, a step on another layout's page isn't this layout's part
			$act = self::step_action( $host, $url, $here, $s );
			$tag = $pick ? '' : sprintf( 'Step %d', $n + 1 ); // numbered only in the list that has every step
			$go  = $act ? [ 'action' => $act, 'hint' => $act['label'] ] : [];
			$ours = $ours && ( ! $pick || ( $rows[ $part ]['tier'] ?? '' ) !== 'auto' ); // read fine on this layout, so it isn't this layout's to fix: the chooser counts the same
			if ( $ours && $part !== '' && isset( $rows[ $part ] ) && ! isset( $rows[ $part ]['n'] ) ) {
				$r             = $rows[ $part ];
				$r['tag']      = $tag;
				$r['n']        = $n;
				$r['criteria'] = (string) $s['why'];
				if ( $r['tier'] !== 'blocked' ) {
					$r['tier']   = 'hand';
					$r['status'] = (string) ( $r['status']['kind'] ?? '' ) === 'review' ? $r['status'] : [ 'kind' => 'review', 'word' => 'Needs a pick', 'help' => '' ];
				}
				$rows[ $part ] = $go + $r;
				continue;
			}
			$extra[] = [ 'label' => (string) $s['title'], 'value' => (string) $s['why'], 'state' => '', 'tag' => $tag, 'n' => $n, 'tier' => $pick ? 'site' : 'hand', 'status' => $pick ? null : [ 'kind' => 'review', 'word' => 'Next', 'help' => '' ] ] + $go;
		}
		$rank = [ 'blocked' => 0, 'hand' => 1, 'auto' => 2 ];
		$all  = array_merge( array_values( $rows ), $extra );
		usort( $all, static fn( $a, $b ) => [ $rank[ $a['tier'] ?? 'auto' ] ?? 2, $a['n'] ?? 99 ] <=> [ $rank[ $b['tier'] ?? 'auto' ] ?? 2, $b['n'] ?? 99 ] );
		return [ array_map( static fn( $r ) => array_diff_key( $r, [ 'n' => 1 ] ), $all ), count( array_filter( $steps, static fn( $s ) => $s['done'] ) ), $commit ];
	}

	/* ── The site's layouts, one chosen at a time (owner 2026-12-17) ────── */

	/** The layout a view asks for: `map`, this page's; `layout:N`; null for any other view. -1: this page is of none. */
	private static function layout_asked( string $drill, ?array $here ): ?int {
		if ( $drill === 'map' ) {
			return $here && (int) $here['pages'] >= 2 ? (int) $here['i'] : -1;
		}
		return str_starts_with( $drill, 'layout:' ) ? (int) substr( $drill, 7 ) : null;
	}

	/**
	 * Owner 2026-12-17 ("different layouts don't pile up below as multiple lines … a mini UI allowing the user to select
	 * layouts of different relevances to be worked/populated with layout parameters below once selected"): the site's layouts
	 * as a chooser, with layout $on's parts under it. $tmpl: this page's own layout's section (template_section()), where its
	 * parts are picked and its map committed; another layout's parts open a page of it. Null $tmpl: the page is of no
	 * layout, so when $on isn't one either, the layout most of our products use is open.
	 */
	private static function layouts_section( string $host, ?array $map, ?array $here, int $on, ?array $tmpl ): ?array {
		$d   = self::home_data( $host, $map, self::site_busy( $host ) === '' );
		$all = array_column( $d['layouts'], null, 'i' );
		if ( ! $all ) {
			return $tmpl;
		}
		$mine = $tmpl ? (int) $here['i'] : -1;
		if ( ! isset( $all[ $on ] ) ) {
			$most = array_column( $all, 'products', 'i' );
			$on   = $tmpl ? $mine : (int) array_search( max( $most ), $most, true );
		}
		return self::with_chooser( $on === $mine ? $tmpl : self::home_layout( $all[ $on ], $host, $map, $d ), $host, $d, $on, $mine );
	}

	/**
	 * $sec, a layout's own section, under the chooser it was picked from, with the re-read its commit waits on as the
	 * panel's bar (`wait`). The bar goes by $d, as the footer's commit does (site_commit()), so one takes the other's place.
	 */
	private static function with_chooser( array $sec, string $host, array $d, int $on, int $mine ): array {
		return array_merge(
			$sec,
			[
				'id'      => 'layout',
				'title'   => sprintf( 'Layouts on %s (%d)', $host, count( $d['layouts'] ) ),
				'summary' => self::layouts_said( $d ),
				'badge'   => null,
				'picker'  => self::chooser( $host, $d, $on, $mine ),
				'chosen'  => [ 'title' => 'Layout ' . self::letter( $on ) . ( $on === $mine ? ' · this page' : '' ), 'badge' => $sec['badge'] ?? null, 'text' => (string) ( $sec['summary'] ?? '' ) ],
				'wait'    => $d['left'] ? self::recheck_wait( $host, $d ) : null,
			]
		);
	}

	/** How soon the panel asks again: while the re-read its commit waits on goes on, soon enough to follow it; one that waits for a person doesn't move by itself. */
	private static function wait_poll( array $sec, int $poll ): int {
		return ! empty( $sec['wait'] ) && ! $sec['wait']['held'] ? self::SITE_POLL_MS : $poll;
	}

	/** The layouts as the panel's chooser draws them, the one most of our products use first; $on: the one open (-1: none). */
	private static function chooser( string $host, array $d, int $on, int $mine ): array {
		$all = $d['layouts'];
		usort( $all, static fn( $a, $b ) => [ (int) $b['products'], (int) $a['i'] ] <=> [ (int) $a['products'], (int) $b['i'] ] );
		$listed = (int) ( Store::state( VendorCatalog::STATE . '_hosts' )[ $host ]['count'] ?? 0 );
		return [
			'label' => 'Choose a layout. Each says how many of your products use it.',
			'help'  => 'A layout is a group of pages built alike, so one map reads them all.' . ( $listed ? sprintf( ' The site lists %s pages; only the ones your products are linked to are grouped.', number_format( $listed ) ) : '' ),
			'items' => array_map(
				static function ( $l ) use ( $on, $mine ) {
					$fix = self::to_fix( $l );
					return [
						'name'   => 'Layout ' . $l['letter'],
						'count'  => self::counted( (int) $l['products'], 'product', 'products' ),
						'status' => self::home_status( $l, count( $fix ) ),
						'title'  => self::layout_holds( $l ) . ( $fix ? '. Needs ' . implode( ', ', $fix ) : '' ),
						'on'     => (int) $l['i'] === $on,
						'here'   => (int) $l['i'] === $mine,
						'drill'  => 'layout:' . (int) $l['i'],
					];
				},
				$all
			),
		];
	}

	/** Whose products the layouts hold, and how many of them (owner 2026-12-17: "is that how many products the brand site has … or how many product WE have"). */
	private static function layouts_said( array $d ): string {
		$in = array_sum( array_map( static fn( $l ) => (int) $l['products'], $d['layouts'] ) );
		return sprintf( '%d of your %s %s on them', $in, self::counted( (int) $d['linked'], 'linked product', 'linked products' ), $in === 1 ? 'is' : 'are' )
			. ( $d['ones'] ? sprintf( ' · %d on pages built like no other', $d['ones'] ) : '' );
	}

	/** "48 of your products are on 2 pages built this way, such as maker.example/product". $l: a LayoutMaps view. */
	private static function layout_holds( array $l ): string {
		return sprintf( '%d of your products %s on %s built this way', (int) $l['products'], (int) $l['products'] === 1 ? 'is' : 'are', self::counted( (int) $l['pages'], 'page', 'pages' ) ) . ( (string) $l['url'] !== '' ? ', such as ' . self::short_url( (string) $l['url'] ) : '' );
	}

	/** The parts of a layout that need a person, in words. @return string[] */
	private static function to_fix( array $l ): array {
		return array_values( array_map( static fn( $p ) => strtolower( (string) $p['label'] ), array_filter( (array) $l['parts'], static fn( $p ) => in_array( $p['tier'], [ 'hand', 'blocked' ], true ) ) ) );
	}

	/* ── Pictures from a maker's other page (owner 2026-12-17) ──────────── */

	/** May a person take product $id's pictures from $url, a page of its maker's site that isn't its own? */
	private static function side_product( string $url, int $id ): bool {
		return self::backup_product( $id ) && self::site_product( $url, $id );
	}

	/** Is product $id, published or not, of a brand this site is a maker site of, and one the person may edit? */
	private static function site_product( string $url, int $id ): bool {
		static $terms = [];
		$host = VendorMaps::host( $url );
		$terms[ $host ] ??= self::brand_terms( $host );
		return $terms[ $host ] && get_post_type( $id ) === 'product' && current_user_can( 'edit_post', $id ) && array_intersect( $terms[ $host ], array_map( 'intval', (array) wp_get_post_terms( $id, 'product_brand', [ 'fields' => 'ids' ] ) ) );
	}

	/** The picker on this page for product $id; its picks are added unless the person says they replace. */
	private static function side_pick( int $id ): array {
		return [ 'kind' => 'pictures', 'product' => $id, 'title' => html_entity_decode( (string) get_post_field( 'post_title', $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'how' => 'add' ];
	}

	/**
	 * On a page of a maker's site that is no product's own (its features, what is new in it): the products whose page it sits
	 * under, and the one in hand ($product), each a row that opens the picker here. Null when there are none.
	 */
	private static function side_section( string $url, array $ids, int $product, int &$poll ): ?array {
		$under = $ids ? [ 'page' => '', 'rows' => [] ] : PictureSources::under( $url );
		$asked = $product && ! in_array( $product, $ids, true ) && self::side_product( $url, $product ) ? $product : 0;
		$list  = $under['rows'];
		if ( $asked && ! in_array( $asked, array_column( $list, 'product' ), true ) ) {
			array_unshift( $list, [ 'name' => self::side_pick( $asked )['title'], 'n' => 1, 'product' => $asked ] );
		}
		$list = array_filter( $list, static fn( $x ) => self::side_product( $url, $x['product'] ) );
		if ( ! $list ) {
			return null;
		}
		$sec = [ 'title' => 'Pick pictures from this page', 'summary' => $under['page'] !== '' ? 'It sits under ' . self::short_url( $under['page'] ) . ', so it may show these products' : '', 'rows' => [], 'undo' => [], 'product' => $asked ];
		foreach ( $list as $x ) {
			$id    = (int) $x['product'];
			$state = self::picture_state( $id );
			$has   = self::counted( count( Pictures::current( $id ) ), 'picture', 'pictures' ) . ' now';
			$sec['rows'][] = [
				'label'    => $x['name'],
				'value'    => $x['n'] > 1 ? sprintf( '%d of your products. Picks go to %s (#%d, %s); their own page then gives the same set to all %d.', $x['n'], self::side_pick( $id )['title'], $id, $has, $x['n'] ) : sprintf( '#%d · %s', $id, $has ),
				'criteria' => $state['busy'] ? '' : $state['text'],
				'stock'    => $x['n'] > 1 ? null : self::stock_of( $id ),
				'action'   => self::side_pick( $id ),
				'hint'     => 'Pick pictures on this page',
			];
			if ( $state['busy'] ) {
				$sec['busy'] = $state['text'];
				$poll        = self::POLL_MS;
			}
			if ( $state['undo'] ) {
				$sec['undo'][] = [ 'text' => $x['name'] . ': the pictures you last picked.', 'action' => [ 'id' => 'undo-pictures', 'label' => 'Undo', 'kind' => 'undo', 'product' => $id, 'what' => 'pictures' ] ];
			}
		}
		return $sec;
	}

	/* ── Products the maker has no page for ─────────────────────────────── */

	/** Product $id's stock as its chip says it. $all: the list it is drawn in, looked up together. */
	private static function stock_of( int $id, array $all = [] ): ?array {
		static $known = [];
		if ( ! array_key_exists( $id, $known ) ) {
			$known += Store::stock_statuses( $all ?: [ $id ] ) + [ $id => '' ];
		}
		return $known[ $id ] !== '' ? Store::stock_said( [ $known[ $id ] ] ) : null;
	}

	/** A row's button saying its product has no maker page. */
	private static function none_button( int $id ): array {
		return [ 'label' => 'No maker page', 'help' => 'The maker has no page for it: nothing looks for one any more, and it leaves this list. It keeps what it has.', 'action' => [ 'kind' => 'nopage', 'products' => [ $id ] ] ];
	}

	/** One button for every product of a list that is out of stock (owner 2026-12-17). @param int[] $ids @return array<int,array> */
	private static function none_sold_out( array $ids ): array {
		$out = array_keys( array_filter( Store::stock_statuses( $ids ), static fn( $s ) => $s === 'outofstock' ) );
		$n   = count( $out );
		return $n ? [ [ 'id' => 'soldout', 'kind' => 'nopage', 'products' => array_map( 'intval', $out ), 'label' => $n === 1 ? 'No maker page for the 1 out of stock' : sprintf( 'No maker page for all %d out of stock', $n ), 'confirm' => sprintf( 'Mark %s? Click again', self::counted( $n, 'product', 'products' ) ), 'help' => 'Marks the out of stock products in this list as having no maker page. They keep what they have, and Undo follows.' ] ] : [];
	}

	/**
	 * POST /ext/mapping {op: nopage | haspage, products}: products of this site's brands that have no page, or one the site no
	 * longer has (404), are marked as having none, or that is taken back. `was`: the gone pages taken away, for Undo (putback).
	 */
	private static function mapping_none( \WP_REST_Request $r, string $url, bool $none ): \WP_REST_Response {
		$ids = array_slice( array_values( array_unique( array_map( 'absint', (array) $r->get_param( 'products' ) ) ) ), 0, self::UNLINKED_MAX );
		$was = [];
		foreach ( $none ? array_keys( PageAssign::gone( $ids ) ) : [] as $id ) {
			$was[ $id ] = (string) get_post_meta( $id, 'vendor_product_url', true );
		}
		$ids = array_values( array_filter( $ids, static fn( $id ) => self::site_product( $url, $id ) && ( isset( $was[ $id ] ) || ! str_starts_with( (string) get_post_meta( $id, 'vendor_product_url', true ), 'http' ) ) && UrlFinder::is_no_page( $id ) !== $none ) );
		$dry = (bool) $r->get_param( 'dry' );
		if ( ! $ids ) {
			return new \WP_REST_Response( [ 'message' => 'Nothing to change: those products are decided already, or have a page now.' ], 409 );
		}
		if ( ! $dry ) {
			$ask = new \WP_REST_Request( 'POST' );
			$ask->set_param( 'ids', $ids );
			$res = $none ? UrlQueue::none_many( $ask ) : UrlQueue::look_many( $ask );
			if ( $res->is_error() ) {
				return $res;
			}
			$ids = array_map( 'intval', (array) $res->get_data()['done'] );
		}
		$these = count( $ids ) === 1 ? html_entity_decode( get_the_title( $ids[0] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : count( $ids ) . ' products';
		$said  = $none ? sprintf( '%s: marked as having no maker page.', $these ) : sprintf( '%s: back on the list of products with no maker page yet.', $these );
		$more  = [ 'drill' => sanitize_text_field( (string) $r->get_param( 'drill' ) ), 'title' => sanitize_text_field( (string) $r->get_param( 'page_title' ) ) ];
		return rest_ensure_response( [ 'dry' => $dry, 'message' => $dry ? 'Checked, nothing changed. ' . $said : $said, 'nopage' => $none ? $ids : [], 'was' => (object) array_intersect_key( $was, array_flip( $ids ) ), 'panel' => self::panel( $url, 0, self::client( $r ) + $more ) ] );
	}

	/** POST /ext/mapping {op: putback, pages: {product: address}}: Undo of mapping_none()'s `was`. Only a product still marked as having no page gets its address back. */
	private static function mapping_putback( \WP_REST_Request $r, string $url ): \WP_REST_Response {
		$dry  = (bool) $r->get_param( 'dry' );
		$done = [];
		foreach ( array_slice( (array) $r->get_param( 'pages' ), 0, self::UNLINKED_MAX, true ) as $id => $page ) {
			$id = absint( $id );
			if ( self::site_product( $url, $id ) && UrlFinder::is_no_page( $id ) && ( $dry || UrlQueue::set_one( $id, esc_url_raw( (string) $page ) ) === '' ) ) {
				$done[] = $id;
			}
		}
		if ( ! $done ) {
			return new \WP_REST_Response( [ 'message' => 'There is nothing to put back: those products changed since.' ], 409 );
		}
		if ( ! $dry && class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', 'vendor_url.set', [ 'object_type' => 'product', 'details' => [ 'count' => count( $done ), 'ids' => $done, 'via' => 'extension undo' ] ] );
		}
		return rest_ensure_response( [ 'dry' => $dry, 'done' => $done, 'message' => ( $dry ? 'Checked, nothing changed. ' : '' ) . sprintf( '%s: the page from before is back.', self::counted( count( $done ), 'product', 'products' ) ) ] );
	}

	/** The first row a section's Needs you group can act on, as the footer's button (the store's update keeps its place). */
	private static function first_hand( ?array $sec ): ?array {
		foreach ( (array) ( $sec['rows'] ?? [] ) as $r ) {
			if ( ( $r['tier'] ?? '' ) === 'hand' && ! empty( $r['action'] ) && ! empty( $r['action']['label'] ) ) {
				return $r['action'] + [ 'id' => 'step', 'primary' => true ];
			}
		}
		return null;
	}

	/** A layout's parts that may be kept on another page of the maker's site, with the words before those pages' links. */
	const ELSEWHERE_LEADS = [ 'pictures' => 'Pictures may be on another page:', 'requirements' => 'Requirements may be on another page:' ];

	/** One of layout $i's pages to offer the pages under: this page when it is one, else its first. */
	private static function layout_page( string $host, string $url, int $i ): string {
		$here = MapTypes::layout_of( $host, $url );
		return $here && (int) $here['i'] === $i ? $url : (string) ( ( (array) ( MapTypes::layout_pages( $host )[ $i ]['urls'] ?? [] ) )[0] ?? '' );
	}

	/**
	 * A layout's map (LayoutMaps::view()) as rows by part, each with its group (GROUPS' layout ones), the line saying
	 * whether it is committed and what committing does, and the commit as protocol 13's review shows it.
	 * @return array{rows:array<string,array>,said:string,commit:array}
	 */
	private static function layout_rows( array $v, int $i, string $page = '' ): array { // $page: one of its pages, whose pages under it are offered for parts that may be elsewhere
		$name  = 'Layout ' . $v['letter'];
		$rows  = [];
		$adds  = [];
		$lines = [];
		foreach ( $v['parts'] as $part => $p ) {
			$n     = $p['counts'];
			$label = strtolower( $p['label'] );
			$bits  = array_filter(
				[
					$n['adds'] ? sprintf( 'adds it to %d', $n['adds'] ) : '',
					$n['has'] ? sprintf( '%d have it', $n['has'] ) : '',
					$n['unread'] ? sprintf( 'on %d %s, nothing reads it', $n['unread'], $n['unread'] === 1 ? 'page' : 'pages' ) : '',
					$n['gap'] ? ( $part === 'pictures' ? sprintf( '%d with too few pictures', $n['gap'] ) : sprintf( '%d without it', $n['gap'] ) ) : '', // a picture gap is fewer than a gallery, not none (owner 2026-11-15: it read as 27 without pictures)
					$n['none'] ? sprintf( '%d marked none', $n['none'] ) : '',
				]
			);
			$how   = [ 'layout' => sprintf( 'This layout’s pick, found on %d of %d of its pages', $p['found'], $p['of'] ), 'site' => sprintf( 'The site’s pick, found on %d of %d stored pages', $p['found'], $p['of'] ), 'generic' => $part === 'features' ? 'The lists on its pages' : 'Nothing picked: the general reader', 'none' => 'Not on its pages: its gaps are closed' ][ $p['source'] ];
			$row   = [
				'label'  => $p['label'],
				'value'  => $how . ( $bits ? ' · ' . implode( ', ', $bits ) : '' ),
				'state'  => '',
				'status' => [ 'kind' => $p['kind'], 'word' => $p['word'], 'help' => (string) ( $v['losses'][ $part ] ?? '' ) ],
				'sel'    => $p['sel'],
				'tier'   => $p['tier'],
				'group'  => $n['adds'] ? 'fills' : ( $p['tier'] === 'auto' ? 'done' : 'look' ),
			];
			if ( $p['source'] !== 'none' ) {
				$row['pick']   = self::pick_switch( (string) $p['source'], false, $name );
				$row['action'] = [ 'kind' => 'map', 'part' => $part, 'scope' => 'layout' ]; // owner 2026-12-18: a layout's pick is that layout's; the mapper doesn't offer the whole site here
				$row['hint']   = $p['source'] === 'generic' ? 'Pick it on this page' : 'Change the pick';
			}
			if ( $p['source'] === 'none' ) {
				$row['also'] = [ 'label' => 'It is on this layout', 'action' => [ 'kind' => 'layoutnone', 'layout' => $i, 'part' => $part, 'undo' => 1 ] ];
			} elseif ( $p['source'] === 'generic' && $n['gap'] ) {
				$row['also'] = [ 'label' => 'Not on this layout', 'action' => [ 'kind' => 'layoutnone', 'layout' => $i, 'part' => $part ] ];
			}
			$lead = self::ELSEWHERE_LEADS[ $part ] ?? '';
			$near = $lead !== '' && $page !== '' && ( $n['gap'] || $p['source'] === 'none' ) ? PictureSources::near( $page, $part ) : [];
			if ( $near ) { // owner 2026-12-18: Dorico's pictures are on its Features page, which nothing here led to
				$row['look']      = $near;
				$row['look_lead'] = $lead;
			}
			$rows[ $part ] = $row;
			if ( $n['adds'] ) {
				$adds[] = sprintf( '%s to %d', $label, $n['adds'] );
			}
			$lines[] = [ 'label' => $p['label'], 'kind' => $n['adds'] ? 'change' : 'same', 'word' => $n['adds'] ? sprintf( 'Fills %d', $n['adds'] ) : 'Nothing to fill', 'text' => $row['value'] ];
		}
		$c    = $v['committed'];
		$said = match ( $v['status'] ) {
			'committed' => sprintf( 'Committed %s%s.', mysql2date( 'M j, Y', (string) $c['at'] ), LayoutMaps::by( $c ) ),
			'changed'   => sprintf( 'Changed since its commit on %s.', mysql2date( 'M j, Y', (string) $c['at'] ) ),
			default     => 'Not committed yet.',
		};
		$will = sprintf( 'Commit puts this map in use on its %d pages', $v['pages'] ) . ( $v['fills'] ? sprintf( ' and fills %d of its products with what their pages add (%s), with Undo in Makers → Fill → Last fills.', $v['fills'], implode( ', ', $adds ) ) : ': its products already have what their pages give.' );
		$can  = ! $v['blocked'] && $v['status'] !== 'committed' && $v['products'];
		return [
			'rows'   => $rows,
			'said'   => $said, // owner 2026-12-08: too much copy; why it can't commit is on the red rows, what it does in its review
			'commit' => [
				'i'        => $i,
				'name'     => $name,
				'products' => (int) $v['products'],
				'pages'    => (int) $v['pages'],
				'fills'    => (int) $v['fills'],
				'can'      => (bool) $can,
				'said'     => $said,
				'will'     => $will,
				'blocked'  => array_values( (array) $v['blocked'] ),
				'issues'   => $v['losses'] || $v['recheck'], // the sheet asks for each one's pages and fixes (op issues), also while the site's pages wait to be read again
				'lines'    => $lines,
				'keeps'    => 'It fills what its products lack (a thin description counts as lacking) and adds new pictures, without replacing what they have. To replace one product’s copy, commit it under This product.',
				'label'    => $can ? sprintf( 'Review %s’s commit', $name ) : ( $v['status'] === 'committed' ? sprintf( '%s’s map is committed', $name ) : sprintf( '%s can’t be committed yet', $name ) ),
				'go'       => sprintf( 'Commit %s’s map', $name ),
			],
		];
	}

	/**
	 * POST /ext/layoutmap {url, layout, key, op, part, undo}: a part isn't on this page's layout (none, or undo), or commit the
	 * layout's map (LayoutMaps); with `key` (layout_sig()), a layout of the site this page isn't of. Op issues: what its
	 * commit waits on, page by page (LayoutMaps::issues()); skippics {pictures, undo}: pictures that aren't product
	 * pictures on this site. Op commitsite: every layout that is ready (commit_all()). Answers with what happened and the panel as it is now.
	 */
	public static function layoutmap( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$url = self::page_url( (string) $r->get_param( 'url' ) );
		if ( is_wp_error( $url ) ) {
			return new \WP_REST_Response( [ 'message' => $url->get_error_message() ], 400 );
		}
		$host  = VendorMaps::host( $url );
		$lay   = MapTypes::layout_of( $host, $url );
		$panel = static fn() => self::panel( $url, (int) $r->get_param( 'product' ), self::client( $r ) + [ 'drill' => sanitize_text_field( (string) $r->get_param( 'drill' ) ) ] ); // the view it was pressed in stays
		$op    = sanitize_key( (string) $r->get_param( 'op' ) );
		$key   = sanitize_key( (string) $r->get_param( 'key' ) );
		if ( $op === 'commitsite' ) {
			return self::commit_all( $host, ! empty( $r->get_param( 'dry' ) ), $panel );
		}
		if ( $op === 'skippics' ) {
			return self::skip_pictures( $r, $host, $panel );
		}
		if ( in_array( $op, [ 'none', 'commit', 'issues' ], true ) && $key !== '' ) { // a layout chosen in the panel, from any page of the site
			$i   = absint( $r->get_param( 'layout' ) );
			$lay = self::layout_sig( $host, $i ) === $key ? [ 'i' => $i, 'pages' => count( (array) ( MapTypes::layout_pages( $host )[ $i ]['urls'] ?? [] ) ) ] : null;
		}
		if ( in_array( $op, [ 'undo', 'redo', 'pagenone', 'reader' ], true ) ) { // protocol 14: a part's row, on any page of the site
			return self::part_op( $r, $url, $host, $lay, $op, $panel );
		}
		if ( ! $lay || (int) $lay['pages'] < 2 || (int) $lay['i'] !== (int) $r->get_param( 'layout' ) ) {
			return new \WP_REST_Response( [ 'message' => 'The site’s pages were grouped again since the panel showed this layout: look at it again.', 'panel' => $panel() ], 409 );
		}
		$name = 'Layout ' . self::letter( (int) $lay['i'] );
		if ( $op === 'issues' ) { // what its commit waits on, page by page (read only)
			$found = LayoutMaps::issues( $host, (int) $lay['i'] );
			return $found ? rest_ensure_response( $found ) : new \WP_REST_Response( [ 'message' => 'That layout is no longer measured.' ], 409 );
		}
		if ( $op === 'none' ) {
			$part = sanitize_key( (string) $r->get_param( 'part' ) );
			$undo = (bool) $r->get_param( 'undo' );
			if ( ! empty( $r->get_param( 'dry' ) ) ) { // the browser check: nothing marked
				return isset( LayoutMaps::PARTS[ $part ] )
					? rest_ensure_response( [ 'message' => sprintf( 'Checked, nothing changed: %s would be marked %s %s’s pages.', VendorMaps::FIELDS[ $part ][0] ?? $part, $undo ? 'on' : 'not on', $name ), 'dry' => true ] )
					: new \WP_REST_Response( [ 'message' => 'That part can’t be set for a layout.', 'dry' => true ], 400 );
			}
			$res  = LayoutMaps::set_none( $host, (int) $lay['i'], $part, ! $undo );
			if ( is_wp_error( $res ) ) {
				return new \WP_REST_Response( [ 'message' => $res->get_error_message(), 'panel' => $panel() ], 409 );
			}
			$label = VendorMaps::FIELDS[ $part ][0] ?? $part;
			return rest_ensure_response( [ 'message' => $undo ? sprintf( '%s is on %s’s pages again: its gaps there are open.', $label, $name ) : sprintf( '%s isn’t on %s’s pages: its products’ gaps for it are closed, and the map stops asking for it.', $label, $name ), 'panel' => $panel() ] );
		}
		if ( $op !== 'commit' ) {
			return new \WP_REST_Response( [ 'message' => 'Unknown layout action.' ], 400 );
		}
		if ( ! empty( $r->get_param( 'dry' ) ) ) { // the browser check: every guard, nothing committed or written
			$v = LayoutMaps::view( $host, (int) $lay['i'], null, 0 );
			return $v && ! $v['blocked']
				? rest_ensure_response( [ 'message' => sprintf( 'Checked: %s’s map would be committed and %d of its %d products filled.', $name, $v['fills'], $v['products'] ), 'dry' => true ] )
				: new \WP_REST_Response( [ 'message' => $v ? implode( ' ', $v['blocked'] ) : 'That layout is no longer measured.', 'dry' => true ], 409 );
		}
		$res = LayoutMaps::commit( $host, (int) $lay['i'] );
		if ( is_wp_error( $res ) ) {
			return new \WP_REST_Response( [ 'message' => $res->get_error_message(), 'panel' => $panel() ], 409 );
		}
		$wrote = $res['scrape'] || $res['pictures']
			? sprintf( ' Filling %d of its products now (their pages read %d, pictures %d); Makers → Fill → Last fills lists it, with Undo.', $res['fills'], $res['scrape'], $res['pictures'] )
			: ( ! $res['writes'] ? ' Nothing was written: writing from vendor pages is switched off (Product Data → Applying).' : ' Its products already have what its pages give.' );
		return rest_ensure_response( [ 'message' => sprintf( '%s’s map is committed: its %d products’ pages read with it.', $name, $res['products'] ) . $wrote, 'panel' => $panel() ] );
	}

	/**
	 * Pictures marked "not a product picture" on this site, or the mark taken back (undo): LayoutMaps::issues() shows the
	 * ones a pick leaves out, and a slider's arrows or a portrait would hold the commit for good otherwise (MapCheck::mark_pictures()).
	 * $panel: answers with the panel as it is now; null for the mapper, which isn't one.
	 */
	private static function skip_pictures( \WP_REST_Request $r, string $host, ?callable $panel ): \WP_REST_Response {
		$dry  = ! empty( $r->get_param( 'dry' ) ); // the browser check: nothing marked
		$said = MapCheck::mark_pictures( $host, (array) $r->get_param( 'pictures' ), (bool) $r->get_param( 'undo' ), $dry );
		if ( is_wp_error( $said ) ) {
			return new \WP_REST_Response( [ 'message' => $said->get_error_message() ], 400 );
		}
		return rest_ensure_response( [ 'message' => $said ] + ( $dry ? [ 'dry' => true ] : ( $panel ? [ 'panel' => $panel() ] : [] ) ) );
	}

	/**
	 * Owner 2026-12-26 ("commit an entire site including all layouts more easily"): the footer's button while a layout, or
	 * the site's own map, waits to be committed and nothing has to be read again first. $d: home_data(). Null: nothing to commit.
	 */
	private static function site_commit( array $map, array $d ): ?array {
		if ( $d['held'] || $d['left'] || ! in_array( VendorMaps::status_of( $map ), LayoutMaps::OPEN, true ) ) {
			return null;
		}
		$open  = array_filter( $d['layouts'], static fn( $l ) => (int) $l['products'] && $l['status'] !== 'committed' );
		$ready = array_filter( $open, static fn( $l ) => ! self::to_fix( $l ) );
		$parts = array_filter( (array) $map['fields'], static fn( $f ) => ! empty( $f['sel'] ) );
		$whole = count( $ready ) === count( $open ) && ( ! $parts || SiteGaps::confirm_block( $map ) === '' ); // its other pages go with it
		$act   = [ 'id' => 'sitecommit', 'kind' => 'sitecommit', 'primary' => true ];
		if ( $ready ) {
			$n     = count( $ready );
			$fills = array_sum( array_column( $ready, 'fills' ) ) + ( $whole ? $d['other'] : 0 );
			$one   = 'Commit Layout ' . reset( $ready )['letter'];
			return $act + [
				'label'   => $n < count( $open ) ? sprintf( 'Commit the %s that %s ready', self::counted( $n, 'layout', 'layouts' ), $n === 1 ? 'is' : 'are' ) : ( $n === 1 ? $one : sprintf( 'Commit all %d layouts', $n ) ),
				'confirm' => $fills ? sprintf( 'Fill %s? Click again', self::counted( $fills, 'product', 'products' ) ) : 'Nothing to fill. Commit? Click again',
			];
		}
		return ! $open && $parts && $whole ? $act + [ 'label' => 'Commit the site’s other pages', 'confirm' => $d['other'] ? sprintf( 'Fill %s? Click again', self::counted( $d['other'], 'product', 'products' ) ) : 'Use the site’s map on them? Click again' ] : null;
	}

	/** Op commitsite: LayoutMaps::commit_site() in words; `more` while its check of the pages goes on (the panel asks again). */
	private static function commit_all( string $host, bool $dry, callable $panel ): \WP_REST_Response {
		$res = LayoutMaps::commit_site( $host, false, $dry );
		if ( is_wp_error( $res ) ) {
			return new \WP_REST_Response( [ 'message' => $res->get_error_message() ] + ( $dry ? [ 'dry' => true ] : [ 'panel' => $panel() ] ), 409 );
		}
		if ( $res['more'] ) {
			return rest_ensure_response( [ 'more' => true, 'message' => sprintf( 'Checking what each map changes: %d of %d layouts…', $res['checked'], $res['of'] ) ] );
		}
		$n    = count( $res['done'] );
		$said = [];
		if ( $n || $res['site'] ) {
			$what   = $n ? ( $n === 1 ? 'Layout ' . $res['done'][0] . ' is' : sprintf( 'Layouts %s are', self::listed( $res['done'] ) ) ) . ' committed' . ( $res['site'] ? ', and the site’s map is in use on its other pages' : '' ) : 'The site’s map is in use on its other pages';
			$said[] = ( $dry ? 'Checked, nothing changed. It would say: ' : '' ) . $what . '.';
			$said[] = ! $res['writes'] ? 'Nothing was written: writing from vendor pages is switched off (Product Data → Applying).' : ( $res['fills'] ? sprintf( 'Filling %s now; Makers → Fill → Last fills lists what is written, with Undo.', self::counted( $res['fills'], 'product', 'products' ) ) : 'Its products already have what their pages give.' );
		}
		foreach ( $res['left'] as $letter => $why ) {
			$said[] = sprintf( 'Layout %s is left: %s', $letter, $why );
		}
		if ( $res['site_why'] !== '' ) {
			$said[] = 'The site’s other pages wait: ' . $res['site_why'];
		}
		return new \WP_REST_Response( [ 'message' => $said ? implode( ' ', $said ) : 'Nothing is waiting to be committed.' ] + ( $dry ? [ 'dry' => true ] : [ 'panel' => $panel() ] ), $n || $res['site'] ? 200 : 409 );
	}

	/** "B, C and D". @param string[] $words */
	private static function listed( array $words ): string {
		$last = array_pop( $words );
		return $words ? implode( ', ', $words ) . ' and ' . $last : (string) $last;
	}

	/**
	 * Protocol 14: a part's row undoes or redoes the newest change this page reads it through (PartHistory), or says the
	 * part isn't on this product's page (or is, undo). Answers with what happened and the panel as it is now.
	 */
	private static function part_op( \WP_REST_Request $r, string $url, string $host, ?array $lay, string $op, callable $panel ): \WP_REST_Response {
		$part = sanitize_key( (string) $r->get_param( 'part' ) );
		$id   = absint( $r->get_param( 'product' ) );
		if ( ! isset( VendorMaps::FIELDS[ $part ] ) ) {
			return new \WP_REST_Response( [ 'message' => 'Unknown part.' ], 400 );
		}
		$label = VendorMaps::FIELDS[ $part ][0];
		$sig   = $lay ? (array) ( $lay['sig'] ?? MapTypes::layout_pages( $host )[ (int) $lay['i'] ]['sig'] ?? [] ) : null;
		$dry   = ! empty( $r->get_param( 'dry' ) );
		if ( $op === 'pagenone' ) {
			$col  = PartHistory::PRODUCT_COLS[ $part ] ?? '';
			$undo = (bool) $r->get_param( 'undo' );
			if ( $col === '' || ! $id ) {
				return new \WP_REST_Response( [ 'message' => 'That part can’t be marked for one product.' ], 400 );
			}
			if ( $dry ) {
				return rest_ensure_response( [ 'dry' => true, 'message' => sprintf( 'Checked, nothing changed: %s would be marked %s this product’s page.', $label, $undo ? 'on' : 'not on' ) ] );
			}
			$res = SiteGaps::decide_none( $host, $id, $col, $undo );
			return $res['state'] === 'error'
				? new \WP_REST_Response( [ 'message' => (string) $res['note'], 'panel' => $panel() ], 409 )
				: rest_ensure_response( [ 'message' => (string) $res['note'], 'panel' => $panel() ] );
		}
		if ( $op === 'reader' ) { // owner 2026-12-08: the row's switch back to the general reader
			$t = $lay && (int) $lay['pages'] >= 2 ? MapTypes::for_layout( VendorMaps::site_of( $url ), (int) $lay['i'] ) : null;
			$i = $t && ! is_wp_error( $t ) && ! empty( $t['fields'][ $part ]['sel'] ) ? (int) $lay['i'] : null;
			if ( $i === null && empty( VendorMaps::get( VendorMaps::site_of( $url ) )['fields'][ $part ]['sel'] ) ) {
				return new \WP_REST_Response( [ 'message' => sprintf( '%s already uses the general reader.', $label ), 'panel' => $panel() ], 409 );
			}
			$whose = $i === null ? 'the site’s' : 'Layout ' . self::letter( $i ) . '’s';
			if ( $dry ) {
				return rest_ensure_response( [ 'dry' => true, 'message' => sprintf( 'Checked, nothing changed: %s pick of %s would be removed.', $whose, $label ) ] );
			}
			$res = VendorMaps::alone( static fn() => self::clear_pick( $url, $part, $i, true ) );
			if ( is_wp_error( $res ) ) {
				return new \WP_REST_Response( [ 'message' => $res->get_error_message(), 'panel' => $panel() ], 409 );
			}
			$next = $i !== null && ! empty( VendorMaps::get( VendorMaps::site_of( $url ) )['fields'][ $part ]['sel'] ) ? ' The site’s pick reads it now: switch to Reader again to remove that too.' : ' The general reader reads it now.';
			return rest_ensure_response( [ 'message' => sprintf( '%s pick of %s is removed.', ucfirst( $whose ), $label ) . $next . ' Undo puts it back.', 'panel' => $panel() ] );
		}
		$redo = $op === 'redo';
		if ( $dry ) {
			$e = PartHistory::state( $host, $part, $sig, $id )[ $redo ? 'redo' : 'undo' ];
			return $e
				? rest_ensure_response( [ 'dry' => true, 'message' => sprintf( 'Checked, nothing changed: %s would put back %s.', $redo ? 'Redo' : 'Undo', $e['said'] ) ] )
				: new \WP_REST_Response( [ 'dry' => true, 'message' => $redo ? 'Nothing to redo for this part.' : 'Nothing to undo for this part.' ], 409 );
		}
		$res = PartHistory::step( $host, $part, $sig, $id, $redo );
		return is_wp_error( $res )
			? new \WP_REST_Response( [ 'message' => $res->get_error_message(), 'panel' => $panel() ], 409 )
			: rest_ensure_response( [ 'message' => $res . ' The site’s pages are read again with it: a commit waits for that.', 'panel' => $panel() ] );
	}

	/**
	 * Protocol 14: a part's row as a form field. `ctl`: one Put back (PartHistory, the newest change this page reads the
	 * part through, or the newest one taken back), and "not here" for the scope ($none: the action, or null when the part
	 * can't be marked). Owner 2026-12-14 ("Redo/Undo kind of are the same thing"): Undo and Redo were one choice, to go
	 * back to what it was; the row shows it only when there is something to go back to.
	 */
	private static function part_controls( string $host, string $part, ?array $sig, int $id, ?array $none ): array {
		$h   = PartHistory::state( $host, $part, $sig, $id );
		$way = $h['redo'] && ( ! $h['undo'] || (float) $h['redo']['seq'] > (float) $h['undo']['seq'] ) ? 'redo' : ( $h['undo'] ? 'undo' : '' );
		$ctl = [];
		if ( $way !== '' ) {
			$said        = sprintf( $way === 'undo' ? 'Takes back %s.' : 'Brings back %s.', $h[ $way ]['said'] );
			$ctl['back'] = [ 'label' => 'Put back', 'help' => $said, 'action' => [ 'kind' => 'partstep', 'op' => $way, 'part' => $part ] ];
			$ctl['note'] = $said; // said under the button too (owner 2026-11-16: a tooltip alone went unread)
		}
		if ( $none ) {
			$ctl['none'] = $none;
		}
		return $ctl;
	}

	/**
	 * Owner 2026-11-16: a part that isn't in the layout's map had controls that could never do anything there. Its row
	 * takes you to the part under This product, where it is picked.
	 */
	private static function only_controls( string $part, string $name ): array {
		return [
			'go'   => [ 'label' => 'Pick it under This product', 'help' => 'Switches to This product and opens this part there.', 'action' => [ 'kind' => 'field', 'scope' => 'product', 'part' => $part ] ],
			'note' => sprintf( 'Not in %s’s map, so there is nothing to pick or put back here: each product’s %s is picked under This product and committed with it.', $name, VendorMaps::FIELDS[ $part ][0] ?? $part ),
		];
	}

	/* ── The site's map, step by step (protocol 11) ─────────────────────── */

	/**
	 * Protocol 11 (owner 2026-11-14, Sick Noise Instruments: following Makers' ↗ to the maker's home page, "there is
	 * little direction regarding what should come next"): the site's map steps (MapSteps), numbered, the done ones
	 * ticked and the first one not done as the section's button and a clickable row. $compact: on a product's page, that
	 * step alone. Null when nothing is left to do.
	 */
	private static function steps_section( string $host, string $url, ?array $here, bool $compact, array $steps ): ?array {
		$now = MapSteps::now( $steps );
		if ( ! $now ) {
			return null;
		}
		$rows = [];
		foreach ( $steps as $n => $s ) {
			if ( $compact && $s['key'] !== $now['key'] ) {
				continue;
			}
			$act    = $s['done'] ? null : self::step_action( $host, $url, $here, $s );
			$rows[] = [
				'label'  => $s['title'],
				'tag'    => sprintf( 'Step %d', $n + 1 ),
				'value'  => $s['why'],
				'state'  => $s['done'] ? 'ok' : '',
				'tier'   => $s['done'] ? 'auto' : 'hand', // owner 2026-12-06: what needs you, apart from what is done
				'status' => $s['done'] ? [ 'kind' => 'ok', 'word' => 'Done', 'help' => '' ] : ( $s['key'] === $now['key'] ? [ 'kind' => 'review', 'word' => 'Next', 'help' => '' ] : null ),
			] + ( $act ? [ 'action' => $act, 'hint' => $act['label'] ] : [] );
		}
		$done = count( array_filter( $steps, static fn( $s ) => $s['done'] ) );
		return [
			'id'      => 'next',
			'title'   => $compact ? 'Next for this site’s map' : 'This site’s map',
			'summary' => sprintf( '%d of %d steps done', $done, count( $steps ) ),
			'href'    => Module::workbench_url( [ 'site' => $host ] ),
			'rows'    => $rows,
			'groups'  => [ [ 'id' => 'hand', 'title' => 'Needs you' ], [ 'id' => 'auto', 'title' => 'Done', 'fold' => true ] ],
			'text'    => $compact ? sprintf( 'Step %d of %d. Show the site overview (More) for the rest.', array_search( $now, $steps, true ) + 1, count( $steps ) ) : '',
			'actions' => [],
		];
	}

	/**
	 * What a step of the full list opens when it is pressed (owner 2026-12-26): a layout's commit, or a pick already made,
	 * that layout among the site's layouts, here in the panel; any other step, where it is done (step_action()).
	 */
	private static function step_open( string $host, string $url, ?array $here, array $s ): ?array {
		if ( isset( $s['layout'] ) && ( $s['done'] || (string) ( $s['part'] ?? '' ) === '' ) ) {
			return [ 'kind' => 'drill', 'drill' => 'layout:' . (int) $s['layout'], 'label' => sprintf( 'Show Layout %s’s map here', self::letter( (int) $s['layout'] ) ) ];
		}
		return self::step_action( $host, $url, $here, $s );
	}

	/**
	 * A step as a panel action: its page opened with the mapper on its part, saving for the whole site (gopick), or the
	 * mapper here when this is that page or a page of that layout; Start; Send; Makers' tab on the site's brand.
	 */
	private static function step_action( string $host, string $url, ?array $here, array $s ): ?array {
		$part = (string) ( $s['part'] ?? '' );
		$name = strtolower( VendorMaps::FIELDS[ $part ][0] ?? $part );
		switch ( $s['where'] ) {
			case 'page':
				$there = (string) ( $s['url'] ?? '' );
				if ( $part === '' ) { // a layout's map: one of its pages, where its section commits it
					$here_i = $here && (int) $here['pages'] >= 2 ? (int) $here['i'] : -1;
					return isset( $s['layout'] ) && $here_i === (int) $s['layout'] ? null : ( $there !== '' ? [ 'kind' => 'go', 'url' => $there, 'label' => sprintf( 'Open a Layout %s page', self::letter( (int) ( $s['layout'] ?? 0 ) ) ) ] : null );
				}
				$same  = $there !== '' && self::page_key( $there ) === self::page_key( $url );
				$alike = isset( $s['layout'] ) && $here && (int) $here['i'] === (int) $s['layout'] && (int) $here['pages'] >= 2;
				if ( $same || $alike || $there === '' ) {
					return [ 'kind' => 'map', 'part' => $part, 'scope' => 'site', 'label' => sprintf( 'Pick %s on this page', $name ) ];
				}
				return [ 'kind' => 'gopick', 'url' => $there, 'part' => $part, 'scope' => 'site', 'label' => isset( $s['layout'] ) ? sprintf( 'Open a Layout %s page and pick %s', self::letter( (int) $s['layout'] ), $name ) : sprintf( 'Open that page and pick %s', $name ) ];
			case 'start':
				return [ 'kind' => 'startmap', 'op' => 'start', 'label' => 'Start this site’s map' ];
			case 'send':
				return [ 'kind' => 'send', 'label' => 'Send this site' ];
			case 'makers':
				$tab = (string) ( $s['tab'] ?? 'map' );
				return $tab === 'products' ? self::pages_action( $host ) : self::makers_action( $host, $tab, $tab === 'fill' ? 'Open its Fill in Makers' : 'Open its Map in Makers' );
		}
		return null;
	}

	/** Where the site's products get their pages: the panel's Products and pages sheet, or Makers for a copy that can't draw it. */
	private static function pages_action( string $host ): array {
		return self::$current && self::brand_terms( $host ) ? [ 'kind' => 'assign', 'label' => 'Assign products to pages' ] : self::makers_action( $host, 'products', 'Open its Pages in Makers' );
	}

	/** A tab of the site's brand in Makers. */
	private static function makers_action( string $host, string $tab, string $label ): array {
		return [ 'kind' => 'open', 'href' => Module::workbench_url( [ 'sec' => 'makers', 'brand' => (int) ( self::brand_terms( $host )[0] ?? 0 ), 'site' => $host, 'tab' => $tab ] ), 'label' => $label . ' ↗' ];
	}

	/* ── The site (protocol 4: Site mode, plan §13 S1) ──────────────────── */

	/**
	 * The maker's site as a whole: its page list split into our products' pages, pages proposed for them, the maker's
	 * products we don't sell, and our products whose page isn't in the list; its site map (where it keeps each part),
	 * with Start when it has none (protocol 8); its layouts (SiteGaps groups our products' stored pages by structure),
	 * how many, each with how its pages read and a page of it to open; and the work its products' pages hold (the gaps
	 * matrix). While the map is drafted or the pages grouped, a busy line and $poll; pages without a current reading
	 * are queued for grouping here, as the Product Workbench does. Cached per site for SITE_CACHE_S under the map's
	 * stamp and the list's date once nothing is under way: the matrix alone takes seconds on a large site.
	 */
	private static function site_section( string $host, int &$poll = 0, bool $start = false ): array {
		$list = Store::state( VendorCatalog::STATE . '_hosts' )[ $host ] ?? null;
		global $wpdb;
		$map  = VendorMaps::get( $host );
		$kept = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) n, MAX(fetched_at) at FROM ' . PageStore::table() . ' WHERE host IN (%s, %s)', $host, 'www.' . $host ), ARRAY_A ); // the host index: a page stored or linked here (Link stores it) shows at once, so a new store's first page offers Start
		$key  = 'mmpt_ext_site4_' . md5( implode( '|', [ $host, SiteGaps::stamp( $host ), $list['at'] ?? '', (int) $start, $map['drafted_at'] ?? 'none', $map['gaps']['at'] ?? '', $kept['n'] ?? 0, $kept['at'] ?? '' ] ) ); // a new map or a new grouping shows at once
		$busy = self::site_busy( $host );
		$sec  = $busy === '' ? get_transient( $key ) : false;
		if ( is_array( $sec ) ) {
			return $sec;
		}
		$m      = $map ? SiteGaps::matrix( $host, false ) : null;
		$stored = count( array_filter( VendorMaps::pages( $host ), static fn( $p ) => ( $p['status'] ?? '' ) === 'ok' ) );
		$unread = $m ? (int) $m['pending'] - (int) $m['held'] : 0; // held pages wait for Read pages again
		if ( $m && $m['pending'] ) {
			$m['layouts'] = self::kept_layouts( $host );
		}
		if ( $unread > 0 && $busy === '' ) {
			VendorMaps::queue( 'refresh', $host ); // pages read since the last grouping, or never grouped
			$busy = self::site_busy( $host );
		}
		$sec = [
			'title'   => 'Site overview · ' . $host,
			'href'    => Module::workbench_url( [ 'site' => $host ] ),
			'summary' => self::site_summary( $m, $stored ),
			'rows'    => array_merge( self::site_layouts( $host, $m, $map !== null ), [ self::site_map_row( $map, $stored, $start ) ], self::site_pages( $host, $list ) ), // owner 2026-12-06: the layouts found on the site first
			'text'    => self::site_work( $host ),
			'actions' => [],
		];
		if ( ! $map && $start && $stored ) {
			$sec['actions'][] = [ 'id' => 'startmap', 'label' => 'Start this site’s map', 'kind' => 'startmap', 'op' => 'start', 'primary' => true ];
		}
		if ( $map ) {
			$sec['actions'][] = [ 'id' => 'next', 'label' => 'Next product with work on this site →', 'kind' => 'next', 'product' => 0, 'primary' => true ];
		}
		if ( ! $list || ! (int) ( $list['count'] ?? 0 ) || ! empty( $list['blocked'] ) ) { // a list read here would replace a good one with names and pictures by a bare one
			$sec['actions'][] = [ 'id' => 'list', 'label' => 'Read its page list in this browser', 'kind' => 'readlist' ];
		}
		if ( $busy !== '' ) {
			$sec['busy'] = $unread > 0 && ! str_starts_with( $busy, 'Starting' ) ? sprintf( '%s %d of our products’ pages still to read.', $busy, $unread ) : $busy;
			$poll        = $poll ? min( $poll, self::SITE_POLL_MS ) : self::SITE_POLL_MS;
			return $sec; // not kept: the next look shows the progress
		}
		$grouped = $m && $m['layouts'] && ! $m['pending'];
		set_transient( $key, $sec, $grouped ? self::SITE_CACHE_S : MINUTE_IN_SECONDS );
		return $sec;
	}

	/**
	 * The site's layouts as its pages were last grouped, for a site with pages to read again: SiteGaps::matrix() counts
	 * only pages read with the map and reader as they are now, so 5 layouts showed as "not grouped yet" beside a header
	 * naming one of them (soundiron.com, 2026-12-29). What each part reads isn't known until then (`per` empty).
	 */
	private static function kept_layouts( string $host ): array {
		$all = MapTypes::layout_pages( $host );
		return array_map( static fn( $i, $l ) => [ 'i' => (int) $i, 'pages' => count( $l['urls'] ), 'samples' => array_slice( $l['urls'], 0, 1 ), 'per' => [] ], array_keys( $all ), $all );
	}

	/** The site in one line, under its section's title: its layouts, our products on it and its stored pages. */
	private static function site_summary( ?array $m, int $stored ): string {
		$many = $m ? count( array_filter( (array) $m['layouts'], static fn( $l ) => (int) $l['pages'] >= 2 ) ) : 0;
		$prod = $m ? (int) ( $m['products'] ?? 0 ) : 0;
		return implode(
			' · ',
			array_filter(
				[
					$m && $m['layouts'] ? sprintf( '%d %s', $many, $many === 1 ? 'layout' : 'layouts' ) : 'Layouts not grouped yet',
					$prod ? sprintf( '%d of our products', $prod ) : '',
					sprintf( '%d stored %s', $stored, $stored === 1 ? 'page' : 'pages' ),
				]
			)
		);
	}

	/**
	 * Which of the site's layouts this page is part of (MapTypes::layout_of(): its grouped stored page). $here: that
	 * layout or null; $mapped: the site has a map; $ours: a product uses or is proposed this page.
	 */
	private static function layout_here_row( ?array $here, bool $mapped, bool $ours ): array {
		if ( $here && $here['pages'] >= 2 ) {
			return [ 'label' => 'Layout', 'value' => sprintf( 'Layout %s: this page is one of its %d pages', self::letter( (int) $here['i'] ), (int) $here['pages'] ), 'state' => 'add' ];
		}
		if ( $here ) {
			return [ 'label' => 'Layout', 'value' => 'Its own: built like no other of our products’ pages on this site (one of the One-page layouts). Picks saved for the site reach it.', 'state' => '' ];
		}
		if ( ! $mapped ) {
			return [ 'label' => 'Layout', 'value' => 'Not known yet: the site’s pages are grouped into layouts once its map is started.', 'state' => '' ];
		}
		return $ours
			? [ 'label' => 'Layout', 'value' => 'Not grouped yet: its layout shows once the site’s pages are grouped again.', 'state' => '' ]
			: [ 'label' => 'Layout', 'value' => 'None: no product of ours uses this page, so it isn’t in the site’s layouts.', 'state' => '' ];
	}

	/** The site section's layout rows with this page's marked (the section is kept per site, so marked afterwards). */
	private static function mark_layout( array $sec, ?array $here ): array {
		if ( ! $here ) {
			return $sec;
		}
		$want = $here['pages'] >= 2 ? 'Layout ' . self::letter( (int) $here['i'] ) . ' · ' : 'One-page layouts';
		foreach ( $sec['rows'] as $n => $r ) {
			if ( str_starts_with( (string) $r['label'], $want ) ) {
				$sec['rows'][ $n ]['label'] .= $here['pages'] >= 2 ? ' ← this page' : ' ← this page is one';
				$sec['rows'][ $n ]['state'] = 'add';
				break;
			}
		}
		return $sec;
	}

	/** What the map runner is doing for this site, in words ('' when nothing). */
	private static function site_busy( string $host ): string {
		$s     = Store::state( VendorMaps::STATE );
		$queue = (array) ( $s['queue'] ?? [] );
		$note  = (string) ( $s['note'] ?? '' );
		$now   = VendorMaps::runner_alive() ? $note : '';
		$wait  = static function () use ( $now ) {
			if ( $now === 'waiting: server busy' || PageStore::server_busy() ) { // the runner reads no page while the load is high
				return sprintf( ' The server is busy%s: its pages are read when it’s quieter. The limit is under MannMade → Dashboard → Server load.', PageStore::busy_words() ); // site-rules-ok: the plugins' menu is called MannMade on every site
			}
			return $now !== '' ? ' Waiting for the map runner (' . $now . ').' : ' Waiting for the map runner to start.';
		};
		if ( $now === 'drafting ' . $host ) {
			return 'Starting this site’s map: reading our products’ stored pages for where it keeps each part. Its layouts follow.';
		}
		if ( isset( $queue[ 'draft:' . $host ] ) || isset( $queue['draft:*'] ) ) {
			return 'Starting this site’s map.' . $wait();
		}
		if ( $now === 'updating ' . $host ) {
			return 'Grouping our products’ stored pages into layouts.';
		}
		if ( isset( $queue[ 'refresh:' . $host ] ) ) {
			return 'Grouping our products’ stored pages into layouts.' . $wait();
		}
		if ( $now === 'committing ' . $host ) {
			return 'Committing the layouts whose pictures and description are found.';
		}
		if ( isset( $queue[ 'commit:' . $host ] ) ) {
			return 'Its layouts are committed next, by themselves: those whose pictures and description are found.' . $wait();
		}
		return '';
	}

	/** The site's map: where it keeps each part. With none, what Start does (protocol 8) or why it can't yet. */
	private static function site_map_row( ?array $map, int $stored, bool $start ): array {
		if ( $map ) {
			return [ 'label' => 'Site map', 'value' => self::map_text( $map ), 'state' => VendorMaps::status_of( $map ) === 'confirmed' ? 'ok' : '' ];
		}
		if ( ! $stored ) {
			return [ 'label' => 'Site map', 'value' => 'None yet, and none of our products’ pages on it is stored yet to start one from. Product Data reads them once their pages are found (Find pages); Store this page stores this one.', 'state' => 'missing' ];
		}
		return [ 'label' => 'Site map', 'value' => sprintf( 'None yet. %s it reads our products’ %d stored pages for where the site keeps pictures, description, requirements and manuals, and groups the pages into layouts.', $start ? 'Start it below:' : 'Starting it (Product Workbench, Makers):', $stored ), 'state' => 'missing' ];
	}

	/** A page address as the site's lists compare it: no scheme, no www, no trailing slash. */
	private static function page_key( string $url ): string {
		$p = wp_parse_url( UrlFinder::clean_url( $url ) );
		return preg_replace( '/^www\./', '', strtolower( (string) ( $p['host'] ?? '' ) ) ) . rtrim( strtolower( (string) ( $p['path'] ?? '' ) ), '/' ) . ( isset( $p['query'] ) ? '?' . $p['query'] : '' );
	}

	/** The site's page list against our products. @return array<int,array> panel rows */
	private static function site_pages( string $host, ?array $list ): array {
		global $wpdb;
		$listed = array_flip( array_map( [ __CLASS__, 'page_key' ], (array) $wpdb->get_col( $wpdb->prepare( 'SELECT url FROM ' . VendorCatalog::table() . ' WHERE host = %s LIMIT %d', $host, VendorCatalog::MAX_ITEMS ) ) ) );
		$ours   = [];
		foreach ( VendorMaps::site_products( $host ) as $p ) {
			$ours[ self::page_key( (string) $p['url'] ) ][] = (int) $p['id'];
		}
		$proposed = array_flip( array_map( [ __CLASS__, 'page_key' ], (array) $wpdb->get_col( $wpdb->prepare( 'SELECT url FROM ' . UrlFinder::table() . " WHERE host IN (%s, %s) AND status = 'candidate' LIMIT 5000", $host, 'www.' . $host ) ) ) );
		$matched  = count( array_intersect_key( $listed, $ours ) );
		$waiting  = count( array_diff_key( array_intersect_key( $listed, $proposed ), $ours ) );
		$others   = count( $listed ) - $matched - $waiting;
		$missing  = array_sum( array_map( 'count', array_diff_key( $ours, $listed ) ) );
		$sources  = [ 'shopify' => 'the shop’s own product list (Shopify)', 'woo' => 'the shop’s own product list (WooCommerce)', 'wp' => 'the site’s own page list (WordPress)', 'sitemap' => 'its sitemap', 'browser' => 'its sitemap, read in your browser' ];
		if ( ! $listed ) {
			$why = $list && ! empty( $list['blocked'] ) ? 'the site refused the server when it read the list' : 'its sitemap and shop lists gave none';
			return [ [ 'label' => 'Page list', 'value' => 'None yet: ' . $why . '. Read its page list in this browser below, or pick the product links on a category page (coming: plan §13 S4).', 'state' => 'missing' ] ];
		}
		return array_values(
			array_filter(
				[
					[ 'label' => 'Page list', 'value' => sprintf( '%s pages, from %s, read %s', number_format( count( $listed ) ), $sources[ (string) ( $list['source'] ?? '' ) ] ?? 'its sitemap', $list ? mysql2date( 'M j, Y', (string) $list['at'] ) : '?' ), 'state' => 'ok' ],
					[ 'label' => 'Our products’ pages', 'value' => sprintf( '%s of them are pages of our products', number_format( $matched ) ), 'state' => $matched ? 'ok' : '' ],
					$waiting ? [ 'label' => 'Proposed for our products', 'value' => sprintf( '%s wait as proposals in Product pages', number_format( $waiting ) ), 'state' => 'warn', 'href' => Module::workbench_url( [ 'site' => $host, 'sec' => 'pages' ] ) ] : null,
					$others > 0 ? [ 'label' => 'The maker’s products we don’t sell', 'value' => sprintf( '%s pages, listed only', number_format( $others ) ), 'state' => '' ] : null,
					$missing ? [ 'label' => 'Our products not in the list', 'value' => sprintf( '%s products’ pages aren’t in it: they may have moved or be unlisted', number_format( $missing ) ), 'state' => 'warn' ] : null,
				]
			)
		);
	}

	/**
	 * The site's layouts (SiteGaps groups our products' stored pages by structure): how many, then each, largest
	 * first. $m: SiteGaps::matrix(), null without a site map. @return array<int,array> panel rows
	 */
	private static function site_layouts( string $host, ?array $m, bool $mapped ): array {
		if ( ! $m || ! $m['layouts'] ) {
			return [ [ 'label' => 'Layouts', 'value' => $mapped ? 'Not grouped yet: they show here once our products’ stored pages on it are grouped.' : 'Not grouped yet: starting the site map groups our products’ stored pages into layouts.', 'state' => '' ] ];
		}
		$types = [];
		foreach ( MapTypes::layouts_view( $host ) as $l ) {
			$types[ (int) $l['i'] ] = $l['type'];
		}
		$rows = [];
		$ones = 0;
		$read = [ 'images' => 'pictures', 'description' => 'description', 'os' => 'requirements', 'manual' => 'manuals', 'videos' => 'videos' ];
		foreach ( $m['layouts'] as $l ) {
			if ( (int) $l['pages'] < 2 ) {
				++$ones;
				continue;
			}
			$parts = [];
			foreach ( $l['per'] ? $read : [] as $f => $name ) {
				$p        = array_map( 'intval', (array) ( $l['per'][ $f ] ?? [ 0, 0, 0 ] ) );
				$parts[] = $name . ' ' . ( $p[0] + $p[1] ) . '/' . array_sum( $p );
			}
			$t      = $types[ (int) $l['i'] ] ?? null;
			$own    = $t ? ' · its own picks (' . ( ( $t['status'] ?? '' ) === 'confirmed' ? 'confirmed' : 'draft' ) . ')' : '';
			$sample = (string) ( $l['samples'][0] ?? '' );
			$row    = [ 'label' => sprintf( 'Layout %s · %d pages', self::letter( (int) $l['i'] ), (int) $l['pages'] ), 'value' => ( $parts ? 'Reads ' . implode( ', ', $parts ) : 'What its parts read shows once its pages are read again' ) . $own . ( $sample !== '' ? ' · click to open a page of it' : '' ), 'state' => $t ? 'add' : '' ];
			$rows[] = $sample !== '' ? $row + [ 'action' => [ 'kind' => 'go', 'url' => $sample ] ] : $row;
		}
		if ( $ones ) {
			$rows[] = [ 'label' => 'One-page layouts', 'value' => $ones === 1 ? '1 page looks like no other page of the site' : sprintf( '%d pages each look like no other page of the site', $ones ), 'state' => '' ];
		}
		$pages = array_sum( array_map( static fn( $l ) => (int) $l['pages'], $m['layouts'] ) );
		$many  = count( $m['layouts'] ) - $ones;
		$head  = [
			'label' => 'Layouts',
			'value' => ( $many
				? sprintf( '%d %s of our products’ %d grouped pages%s. Click a layout to open one of its pages and map it.', $many, $many === 1 ? 'layout' : 'layouts', $pages, $ones ? sprintf( ', and %d %s built like no other', $ones, $ones === 1 ? 'page' : 'pages' ) : '' )
				: sprintf( 'No two of our products’ %d grouped pages are built alike%s: map each page itself.', $pages, (int) $m['products'] > $pages * 2 ? sprintf( ' (our %d products share them)', (int) $m['products'] ) : '' ) ),
			'state' => 'ok',
		];
		return array_merge( [ $head ], $rows );
	}

	/* ── The site's home view (owner 2026-12-14) ───────────────────────── */

	/**
	 * Owner 2026-12-14 (applied-acoustics.com's home page: "the extension has too much information"): on a maker's home,
	 * listing or unused page, the site in one section. Its layouts, our products linked to it and the brand's products not
	 * linked yet each get one row, and a row opens a view of its own ($drill: `layout:N`, `page` or `unlinked`; the panel's
	 * `back` returns here). The counts come from LayoutMaps::views(), as the map's steps and Makers' do, so they agree.
	 * $mine: the sections about this page (the products using it, their shared blocks); $onepage: the brand's products
	 * that may be its own (onepage_section()), offered only on a site with no layouts, where one page can be every
	 * product's. @return array{sections:array,back:bool}
	 */
	private static function home( string $host, string $url, string $drill, array $ids, array $mine, ?array $onepage, ?array $map, int &$poll ): array {
		$busy = self::site_busy( $host );
		$d    = self::home_data( $host, $map, $busy === '' );
		if ( $busy === '' && $d['left'] > $d['held'] ) {
			VendorMaps::queue( 'refresh', $host ); // pages read since the last grouping, or never grouped (as site_section())
			$busy = self::site_busy( $host );
		}
		$one = ! $d['layouts'];
		if ( $one && $onepage ) {
			$mine[] = $onepage;
		}
		if ( str_starts_with( $drill, 'layout:' ) ) {
			foreach ( $d['layouts'] as $l ) {
				if ( (int) $l['i'] === (int) substr( $drill, 7 ) ) {
					$poll = $busy !== '' ? self::SITE_POLL_MS : $poll;
					$sec  = self::with_chooser( self::home_layout( $l, $host, $map, $d ), $host, $d, (int) $l['i'], -1 );
					$poll = self::wait_poll( $sec, $poll );
					return [ 'sections' => [ [ 'fold' => false ] + ( $busy !== '' ? [ 'busy' => $busy ] : [] ) + $sec ], 'back' => true ];
				}
			}
		} elseif ( $drill === 'page' && $mine ) {
			return [ 'sections' => array_map( static fn( $x ) => array_merge( $x, [ 'fold' => count( $mine ) > 1 ] ), $mine ), 'back' => true ]; // one section is the view; several start closed
		}
		$here = $map ? MapTypes::layout_of( $host, $url ) : null;
		$rows = [];
		if ( self::brand_terms( $host ) ) { // owner 2026-12-25: which product has which page is managed here, whether or not one is missing
			$aside  = $d['aside'];
			$rows[] = [
				'label'  => 'Products and pages',
				'value'  => $aside ? $aside['title'] . ': ' . $aside['why'] : 'Every product of the brand has its page. See or change which one.',
				'status' => $aside && $aside['open'] ? [ 'kind' => 'review', 'word' => sprintf( '%d to decide, optional', $aside['open'] ) ] : [ 'kind' => 'ok', 'word' => $aside ? 'All decided' : 'Linked' ],
				'action' => [ 'kind' => 'assign' ],
				'hint'   => $aside && $aside['open'] ? 'Assign' : 'Manage',
			];
		}
		if ( $d['held'] > 0 && ! SiteGaps::reread_on( $host ) ) {
			$rows[] = [ 'label' => 'Pages to read again', 'value' => sprintf( 'How the site is read changed since %s were read. Read them again before you commit a layout, so its review shows what it really writes.', self::counted( $d['held'], 'page', 'pages' ) ), 'status' => [ 'kind' => 'review', 'word' => 'Waiting for you' ], 'also' => [ 'label' => sprintf( 'Read pages again (%d)', $d['held'] ), 'action' => self::reread_action( 'start', $d['held'] ) ] ];
		}
		$last = self::last_commit( $host, $d['layouts'] );
		if ( $last ) {
			$rows[] = $last;
		}
		$alone = $one && $d['top'] && $d['linked'] >= 2 && $d['top']['n'] === $d['linked']; // one page is every product's: its This page row says so
		if ( $d['ones'] && ! $alone ) {
			$rows[] = [ 'label' => 'Pages built like no other', 'value' => sprintf( '%s on %s, each built like no other page of the site. The site’s picks reach them.', self::counted( $d['ones'], 'product', 'products' ), self::counted( $d['onepages'], 'page', 'pages' ) ) ];
		}
		if ( $d['loose'] ) {
			$rows[] = [ 'label' => 'Not grouped yet', 'value' => sprintf( '%s whose page isn’t stored or read yet', self::counted( $d['loose'], 'product', 'products' ) ) ];
		}
		if ( $ids || ( $one && $onepage ) ) {
			$all    = $ids && count( $ids ) >= $d['linked'];
			$rows[] = [
				'label'  => 'This page',
				'value'  => $ids ? sprintf( 'The maker page of %s%s', $all && $d['linked'] >= 2 ? 'all ' : '', self::counted( count( $ids ), 'product', 'products' ) ) : 'No product of ours uses it yet. On a site whose home page is its only product page, link them here.',
				'status' => $ids ? [ 'kind' => 'ok', 'word' => 'Linked' ] : null,
				'action' => [ 'kind' => 'drill', 'drill' => 'page' ],
				'hint'   => 'Open',
			];
		}
		$acts = [];
		if ( ! $map ) {
			$stored = count( array_filter( VendorMaps::pages( $host ), static fn( $p ) => ( $p['status'] ?? '' ) === 'ok' ) );
			$rows[] = self::site_map_row( null, $stored, true );
			if ( $stored ) {
				$acts[] = [ 'id' => 'startmap', 'label' => 'Start this site’s map', 'kind' => 'startmap', 'op' => 'start', 'primary' => true ];
			}
		}
		$status = $map ? VendorMaps::status_of( $map ) : '';
		$sec    = [
			'title'   => 'This site',
			'href'    => Module::workbench_url( [ 'site' => $host ] ),
			'badge'   => isset( VendorMaps::STATUS_WORDS[ $status ] ) ? [ 'word' => VendorMaps::STATUS_WORDS[ $status ][0], 'kind' => VendorMaps::STATUS_WORDS[ $status ][1] ] : null,
			'summary' => implode(
				' · ',
				array_filter(
					[
						$d['layouts'] ? self::counted( count( $d['layouts'] ), 'layout', 'layouts' ) : ( $alone ? 'One page holds every product' : ( $map ? 'No layouts yet' : 'No map yet' ) ),
						$d['linked'] ? sprintf( '%d of your products linked', $d['linked'] ) : '',
						$d['aside']['title'] ?? '',
					]
				)
			),
			'rows'    => $rows,
			'actions' => $acts,
		] + ( $d['layouts'] ? [ 'picker' => self::chooser( $host, $d, -1, $here ? (int) $here['i'] : -1 ) ] : [] );
		if ( $busy !== '' ) {
			$sec['busy'] = $busy;
			$poll        = $poll ? min( $poll, self::SITE_POLL_MS ) : self::SITE_POLL_MS;
		}
		return [ 'sections' => [ $sec ], 'back' => false ];
	}

	/** The newest commit on the site: which layouts, who or what did it, what it fills, and where that is listed with Undo. Null: none yet. */
	private static function last_commit( string $host, array $layouts ): ?array {
		$all = array_filter( array_column( $layouts, 'committed', 'letter' ) );
		if ( ! $all ) {
			return null;
		}
		$at   = max( array_column( $all, 'at' ) );
		$run  = (string) ( array_column( $all, 'run', 'at' )[ $at ] ?? '' );
		$mine = array_filter( $all, static fn( $c ) => $c['at'] === $at || ( $run !== '' && $c['run'] === $run ) ); // one site commit's records can fall in two seconds
		$n    = array_sum( array_map( static fn( $c ) => max( (int) $c['scrape'], (int) $c['pictures'] ), $mine ) );
		return [
			'label'  => 'Last commit',
			'value'  => sprintf( '%s %s, %s ago%s', count( $mine ) === 1 ? 'Layout' : 'Layouts', self::listed( array_map( 'strval', array_keys( $mine ) ) ) . LayoutMaps::by( reset( $mine ) ), human_time_diff( (int) strtotime( $at . ' UTC' ) ), $n ? sprintf( '. %s sent to be filled.', self::counted( $n, 'product', 'products' ) ) : '. Nothing to fill.' ),
			'action' => [ 'kind' => 'open', 'href' => Module::workbench_url( [ 'sec' => 'makers', 'brand' => (int) ( self::brand_terms( $host )[0] ?? 0 ), 'site' => $host, 'tab' => 'fill' ] ) ],
			'hint'   => 'What was filled, and Undo ↗',
		];
	}

	/**
	 * The site in numbers for its home view, kept per site for HOME_CACHE_S under what it is built from ($keep: nothing is
	 * under way; while something is, for HOME_BUSY_S under a key of its own, so the panel's polls don't each rebuild
	 * them): its layouts as LayoutMaps::views() measures them, the products on pages built like no other and on pages
	 * not grouped, our products linked to it, the brand's with no maker page, the page most of them use, and the pages
	 * waiting to be read again. The gaps matrix behind it takes seconds on a large site.
	 */
	private static function home_data( string $host, ?array $map, bool $keep ): array {
		return self::home_kept( $host, $map, $keep ) + [ 'aside' => MapSteps::aside( self::brand_terms( $host ) ) ]; // counted each time: a person marks them from the list
	}

	/** home_data()'s numbers that come from the gaps matrix. */
	private static function home_kept( string $host, ?array $map, bool $keep ): array {
		$linked = VendorMaps::site_products( $host );
		$key    = ( $keep ? 'mmpt_ext_home6_' : 'mmpt_ext_home6b_' ) . md5( (string) wp_json_encode( [ $host, SiteGaps::stamp( $host ), $map['drafted_at'] ?? 'none', $map['gaps']['at'] ?? '', ( (array) get_option( LayoutMaps::OPTION, [] ) )[ $host ] ?? null, array_keys( $linked ) ] ) );
		$kept   = get_transient( $key );
		if ( is_array( $kept ) ) {
			return $kept;
		}
		$m     = $map ? SiteGaps::matrix( $host, false ) : null;
		$sizes = array_map( static fn( $l ) => count( (array) $l['urls'] ), MapTypes::layout_pages( $host ) );
		$ones  = 0;
		$onep  = 0;
		$loose = 0;
		$gets  = array_flip( array_merge( (array) ( $m['fill']['scrape'] ?? [] ), (array) ( $m['fill']['pictures'] ?? [] ) ) );
		$other = count( array_filter( (array) ( $m['rows'] ?? [] ), static fn( $r ) => ( $sizes[ (int) $r['layout'] ] ?? 0 ) < 2 && isset( $gets[ (int) $r['id'] ] ) ) );
		foreach ( array_count_values( array_map( static fn( $r ) => (int) $r['layout'], (array) ( $m['rows'] ?? [] ) ) ) as $i => $n ) {
			if ( ! isset( $sizes[ $i ] ) ) {
				$loose += $n;
			} elseif ( $sizes[ $i ] < 2 ) {
				$ones += $n;
				++$onep;
			}
		}
		$pages = array_count_values( array_map( static fn( $p ) => self::page_key( (string) $p['url'] ), $linked ) );
		arsort( $pages );
		$want = array_flip( [ 'i', 'letter', 'pages', 'url', 'products', 'parts', 'fills', 'status', 'committed' ] );
		$data = [
			'layouts'  => $m ? array_map( static fn( $v ) => array_intersect_key( $v, $want ), LayoutMaps::views( $host, $m ) ) : [],
			'ones'     => $ones,
			'onepages' => $onep,
			'loose'    => $loose,
			'other'    => $other, // products on those pages a site commit fills too
			'linked'   => count( $linked ),
			'top'      => $pages ? [ 'key' => (string) array_key_first( $pages ), 'n' => (int) reset( $pages ) ] : null,
			'held'     => (int) ( $m['held'] ?? 0 ),
			'left'     => (int) ( $m['pending'] ?? 0 ),
			'of'       => max( (int) ( $m['pending'] ?? 0 ), (int) ( $m['ready']['read'] ?? 0 ) ), // as LayoutMaps::view()'s recheck
		];
		set_transient( $key, $data, $keep && ! $data['left'] ? self::HOME_CACHE_S : self::HOME_BUSY_S ); // pages still to read: the numbers follow them, and the commit opens when they're done
		return $data;
	}

	/** A layout's chip on the home view: what is left on it, or how far its map got. */
	private static function home_status( array $l, int $fix ): array {
		if ( $fix ) {
			return [ 'kind' => 'missing', 'word' => sprintf( '%d to fix', $fix ) ];
		}
		return [
			'committed' => [ 'kind' => 'ok', 'word' => 'Committed' ],
			'changed'   => [ 'kind' => 'review', 'word' => 'Changed since its commit' ],
		][ $l['status'] ] ?? [ 'kind' => 'review', 'word' => 'Not committed' ];
	}

	/**
	 * A layout's own view: each part, what reads it and what it does on the layout's products, the parts that need a
	 * person first, each opening a page of the layout with the mapper on it; then its commit, and a page of it to open.
	 */
	private static function home_layout( array $l, string $host, ?array $map, array $d ): array {
		$name = 'Layout ' . $l['letter'];
		$can  = $map && (int) $l['products'] && $l['status'] !== 'committed' && ! self::to_fix( $l ) && self::site_commit( $map, $d );
		$none = static fn( string $part, array $more = [] ) => [ 'kind' => 'layoutnone', 'layout' => (int) $l['i'], 'key' => self::layout_sig( $host, (int) $l['i'] ), 'part' => $part ] + $more;
		$rows = [];
		foreach ( (array) $l['parts'] as $part => $p ) {
			$fix = in_array( $p['tier'], [ 'hand', 'blocked' ], true );
			$row = [ 'label' => (string) $p['label'], 'value' => self::part_counts( (array) $p['counts'], (int) $l['products'] ), 'status' => [ 'kind' => (string) $p['kind'], 'word' => (string) $p['word'] ], 'fix' => $fix ];
			if ( $fix && $l['url'] !== '' ) {
				$row += [ 'action' => [ 'kind' => 'gopick', 'url' => (string) $l['url'], 'part' => (string) $part, 'scope' => '' ], 'hint' => 'Pick it on one of its pages' ];
			}
			if ( $p['source'] === 'none' ) { // as on one of its own pages (layout_rows())
				$row['also'] = [ 'label' => 'It is on this layout', 'action' => $none( (string) $part, [ 'undo' => 1 ] ) ];
			} elseif ( $p['source'] === 'generic' && ! empty( $p['counts']['gap'] ) ) {
				$row['also'] = [ 'label' => 'Not on this layout', 'action' => $none( (string) $part ) ];
			}
			$lead = self::ELSEWHERE_LEADS[ $part ] ?? '';
			$near = $lead !== '' && $l['url'] !== '' && ( ! empty( $p['counts']['gap'] ) || $p['source'] === 'none' ) ? PictureSources::near( (string) $l['url'], (string) $part ) : []; // as on one of its own pages (layout_rows())
			if ( $near ) {
				$row += [ 'look' => $near, 'look_lead' => $lead ];
			}
			$rows[] = $row;
		}
		usort( $rows, static fn( $a, $b ) => $b['fix'] <=> $a['fix'] ); // what needs a person first
		$rows = array_map( static fn( $r ) => array_diff_key( $r, [ 'fix' => 1 ] ), $rows );
		if ( (int) $l['fills'] ) {
			$rows[] = [ 'label' => 'Ready to fill', 'value' => sprintf( '%s get what their pages give when %s’s map is committed', self::counted( (int) $l['fills'], 'product', 'products' ), $name ) ];
		}
		$c   = (array) ( $l['committed'] ?? [] );
		$was = $c ? sprintf( ' · committed%s %s ago', LayoutMaps::by( $c ), human_time_diff( (int) strtotime( (string) ( $c['at'] ?? '' ) . ' UTC' ) ) ) : ''; // the badge says not committed
		return [
			'title'   => $name,
			'badge'   => self::home_status( $l, 0 ),
			'summary' => self::layout_holds( $l ) . $was,
			'rows'    => $rows,
			'actions' => array_merge(
				$can ? [ [ 'id' => 'layoutcommit', 'kind' => 'layoutcommit', 'layout' => (int) $l['i'], 'key' => self::layout_sig( $host, (int) $l['i'] ), 'label' => sprintf( 'Commit only %s', $name ), 'confirm' => sprintf( 'Commit to %s’s %d products? Click again', $name, (int) $l['products'] ) ] ] : [],
				$l['url'] !== '' ? [ [ 'id' => 'layoutpage', 'label' => sprintf( 'Open a %s page', $name ), 'help' => 'Its parts are picked on one of its pages.', 'kind' => 'go', 'url' => (string) $l['url'], 'primary' => ! $can ] ] : []
			),
		];
	}

	/** What a layout is told by when its number may have moved: its structure, as a short key. */
	private static function layout_sig( string $host, int $i ): string {
		$sig = (array) ( MapTypes::layout_pages( $host )[ $i ]['sig'] ?? [] );
		return $sig ? substr( md5( (string) wp_json_encode( $sig ) ), 0, 12 ) : '';
	}

	/**
	 * A layout part's $products by what their pages give them, in words (LayoutMaps' counts). The rest aren't known: their
	 * page isn't read with the map as it is now (SiteGaps' C), or can't be read.
	 */
	private static function part_counts( array $n, int $products ): string {
		$out  = [];
		$seen = (int) ( $n['none'] ?? 0 );
		foreach ( [ 'has' => '%d have it', 'adds' => '%d to fill', 'unread' => '%d show it, nothing reads it', 'gap' => '%d not on their page' ] as $k => $words ) {
			$seen += (int) ( $n[ $k ] ?? 0 );
			if ( (int) ( $n[ $k ] ?? 0 ) ) {
				$out[] = sprintf( $words, (int) $n[ $k ] );
			}
		}
		if ( $seen < $products ) {
			$out[] = $out ? sprintf( '%d not read yet', $products - $seen ) : 'Not known until its pages are read again';
		}
		return $out ? implode( ' · ', $out ) : 'Not on its pages';
	}

	/** "1 product", "12 products". */
	private static function counted( int $n, string $one, string $many ): string {
		return number_format( $n ) . ' ' . ( $n === 1 ? $one : $many );
	}

	/* ── The page's layout (protocol 5, plan §13 S2b) ─────────────────── */

	/**
	 * The layout this page is built like (2+ pages): each of its own picks, how many of its pages it reads, whether the
	 * reader uses it there, a Review of what committing it does to the layout's products (the panel's review sheet), Undo
	 * of the last layout commit, and Confirm. Null on a page of no layout, or of a one-page one.
	 */
	private static function layout_section( string $host, string $url ): ?array {
		$lay = MapTypes::layout_of( $host, $url );
		if ( ! $lay || $lay['pages'] < 2 ) {
			return null;
		}
		$name = 'Layout ' . self::letter( $lay['i'] );
		$sec  = [ 'title' => sprintf( '%s · %d pages built like this one', $name, $lay['pages'] ), 'href' => Module::workbench_url( [ 'site' => $host ] ), 'rows' => [], 'text' => '', 'actions' => [] ];
		$t    = MapTypes::for_layout( $host, $lay['i'] );
		$own  = $t && ! is_wp_error( $t ) ? array_filter( (array) $t['fields'], static fn( $f, $k ) => ! empty( $f['sel'] ) && isset( PartFill::PLAN_FIELD[ $k ] ), ARRAY_FILTER_USE_BOTH ) : [];
		if ( ! $own ) {
			$sec['text'] = sprintf( 'It has no picks of its own. Pick a part on this page and save it for %s: it reads all its pages, and this section then says what it writes to their products.', $name );
			return $sec;
		}
		$n     = count( PartFill::layout_products( $host, $t ) );
		$base  = [ 'kind' => 'layout', 'layout' => $lay['i'] ];
		$notes = [];
		foreach ( $own as $k => $f ) {
			$label = VendorMaps::FIELDS[ $k ][0] ?? $k;
			$live  = $t['status'] === 'confirmed' || ! empty( $f['live'] );
			$value = sprintf( 'This layout’s pick reads it on %d of its %d stored pages. ', (int) ( $f['found'] ?? 0 ), (int) ( $f['of'] ?? 0 ) ) . ( $live ? 'In use on its pages.' : 'Not in use yet: its products have what the site’s map reads.' );
			$plan  = get_transient( self::layout_key( $host, $t, (string) $k ) );
			$known = is_array( $plan ) && $plan['next'] === null;
			$sec['rows'][]    = [ 'label' => $label, 'value' => $value . ( $known ? ' ' . self::layout_summary( $plan['rows'] ) : '' ) ];
			$sec['actions'][] = $base + [ 'id' => 'layout-plan-' . $k, 'op' => 'plan', 'part' => $k, 'part_label' => $label, 'name' => $name, 'products' => $n, 'label' => sprintf( 'Review %s on its %d products', strtolower( $label ), $n ) ];
		}
		$last = get_transient( self::layout_run_key( $host, (string) $t['type_key'] ) );
		$sec['undo'] = is_array( $last ) ? [ self::layout_undo( $last, $base ) ] : [];
		if ( $t['status'] !== 'confirmed' ) {
			$sec['actions'][] = self::layout_confirm( $base, self::letter( $lay['i'] ) );
			$notes[]          = 'A commit puts a pick in use on this layout’s pages only, and only adds: a pick that reads less than the site’s map is refused.';
		}
		$sec['text'] = implode( ' ', $notes );
		return $sec;
	}

	/** Where a layout part's plan is kept: per pick and the site's stored pages. */
	private static function layout_key( string $host, array $t, string $part ): string {
		$f = (array) ( $t['fields'][ $part ] ?? [] );
		return 'mmpt_ext_lp2_' . md5( implode( '|', [ VendorMaps::host( $host ), $t['type_key'], $part, $f['sel'] ?? '', $f['mode'] ?? '', $f['src'] ?? '', VendorMaps::pages_sig( $host ) ] ) );
	}

	/** The runs of the last layout commit (one part, or one batch of parts; the old one-run record too). */
	private static function layout_runs( array $last ): array {
		return isset( $last['runs'] ) ? (array) $last['runs'] : [ [ 'run' => $last['run'] ?? '', 'part' => $last['part'] ?? '', 'products' => $last['products'] ?? 0 ] ];
	}

	/** Undo for the last layout commit, as an undo line. */
	private static function layout_undo( array $last, array $base ): array {
		$runs  = self::layout_runs( $last );
		$parts = implode( ', ', array_map( static fn( $x ) => strtolower( VendorMaps::FIELDS[ $x['part'] ][0] ?? $x['part'] ), $runs ) );
		return [ 'text' => sprintf( 'Last commit to the layout: %s, %d products.', $parts, max( array_map( static fn( $x ) => (int) $x['products'], $runs ) ) ), 'action' => $base + [ 'id' => 'layout-undo', 'op' => 'undo', 'label' => 'Undo' ] ];
	}

	/** Confirm for a layout, as a More action. */
	private static function layout_confirm( array $base, string $letter ): array {
		return $base + [ 'id' => 'layout-confirm', 'op' => 'confirm', 'label' => sprintf( 'Use Layout %s’s picks from now on', $letter ), 'help' => 'Reads of its pages then use all its picks. It writes nothing to products by itself.' ];
	}

	/** Where the last layout write is kept, for its Undo. */
	private static function layout_run_key( string $host, string $type ): string {
		return 'mmpt_ext_lr_' . md5( VendorMaps::host( $host ) . '|' . $type );
	}

	/** An outcome's [ tone, name, meaning, what to do ]; a decision with no words of its own changes nothing. */
	private static function outcome( string $action ): array {
		return self::OUTCOMES[ $action ] ?? [ 'same', 'Stay as they are', 'Nothing here changes them.' ];
	}

	private static function is_write( string $action ): bool {
		return self::outcome( $action )[0] === 'change';
	}

	/** A plan's decisions counted in words: "49 will change (49 rewritten). 12 won't, worth a look (10 pick finds nothing …). 10 stay as they are." */
	private static function layout_summary( array $rows ): string {
		$by = [ 'change' => [], 'look' => [], 'same' => [] ];
		foreach ( array_count_values( array_map( static fn( $r ) => (string) $r['action'], $rows ) ) as $action => $n ) {
			$o                   = self::outcome( (string) $action );
			$by[ $o[0] ][ $o[1] ] = ( $by[ $o[0] ][ $o[1] ] ?? 0 ) + $n;
		}
		$list = static fn( array $names ) => implode( ', ', array_map( static fn( $name, $n ) => $n . ' ' . lcfirst( $name ), array_keys( $names ), $names ) );
		$out  = $by['change'] ? sprintf( '%d will change (%s).', array_sum( $by['change'] ), $list( $by['change'] ) ) : 'None will change.';
		$out .= $by['look'] ? sprintf( ' %d won’t, worth a look (%s).', array_sum( $by['look'] ), $list( $by['look'] ) ) : '';
		return $out . ( $by['same'] ? sprintf( ' %d stay as they are.', array_sum( $by['same'] ) ) : '' );
	}

	/**
	 * A finished plan as the review shows it: the part's products by outcome, what would change first, then what is worth
	 * a look. `ids`: the products a commit writes to; `live`: the pick is in use already (a commit otherwise also puts it in
	 * use on the layout's pages). @return array{part:string,label:string,total:int,at:int,live:bool,ids:int[],groups:array}
	 */
	private static function review_of( string $part, array $rows, int $at, bool $live ): array {
		$label  = VendorMaps::FIELDS[ $part ][0] ?? $part;
		$groups = [];
		foreach ( $rows as $row ) {
			$action = (string) $row['action'];
			$o      = self::outcome( $action );
			$groups[ $action ] ??= [ 'key' => $action, 'tone' => $o[0], 'title' => $o[1], 'text' => sprintf( $o[2], strtolower( $label ) ), 'fix' => (string) ( $o[3] ?? '' ), 'n' => 0, 'products' => [] ];
			++$groups[ $action ]['n'];
			if ( count( $groups[ $action ]['products'] ) < self::REVIEW_MAX ) {
				$groups[ $action ]['products'][] = [ 'id' => (int) $row['id'], 'title' => html_entity_decode( (string) $row['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'url' => (string) $row['url'] ];
			}
		}
		$order = [ 'change' => 0, 'look' => 1, 'same' => 2 ];
		uasort( $groups, static fn( $a, $b ) => [ $order[ $a['tone'] ], $b['n'] ] <=> [ $order[ $b['tone'] ], $a['n'] ] );
		return [ 'part' => $part, 'label' => $label, 'total' => count( $rows ), 'at' => $at, 'live' => $live, 'ids' => array_values( array_map( static fn( $r ) => (int) $r['id'], array_filter( $rows, static fn( $r ) => self::is_write( (string) $r['action'] ) ) ) ), 'groups' => array_values( $groups ) ];
	}

	/** Layout 0 → A, as the gaps name them. */
	private static function letter( int $i ): string {
		return $i < 26 ? chr( 65 + $i ) : (string) ( $i + 1 );
	}

	/** The work the site's product pages hold, in words (the gaps matrix's cells, WORK_CELLS). */
	private static function site_work( string $host ): string {
		$m = VendorMaps::get( $host ) ? SiteGaps::matrix( $host, false ) : null;
		if ( ! $m ) {
			return '';
		}
		$n = [];
		foreach ( $m['rows'] as $row ) {
			foreach ( self::WORK_FIELDS as $f ) {
				$c = (string) ( $row['cells'][ $f ][0] ?? '' );
				if ( isset( self::WORK_CELLS[ $c ] ) ) {
					$n[ SiteGaps::LABELS[ $f ] . ' ' . self::WORK_CELLS[ $c ] ] = ( $n[ SiteGaps::LABELS[ $f ] . ' ' . self::WORK_CELLS[ $c ] ] ?? 0 ) + 1;
				}
			}
		}
		$unread = self::unread_pages( $m );
		if ( ! $n ) {
			return $unread !== '' ? $unread : sprintf( 'Its %d products’ pages hold no work right now.', (int) $m['products'] );
		}
		arsort( $n );
		return sprintf( 'Work on its %d products’ pages: ', (int) $m['products'] ) . implode( '; ', array_map( static fn( $what, $k ) => $what . ' on ' . $k, array_keys( $n ), $n ) ) . '.' . ( $unread !== '' ? ' ' . $unread : '' );
	}

	/**
	 * What the site's work can't say yet: its pages with no current reading (matrix cell C), after a map or a reader change
	 * ('' when all are read). Without it 261 soundiron.com pages waiting to be read counted as "no work" (2026-12-29).
	 * $m: SiteGaps::matrix().
	 */
	private static function unread_pages( array $m ): string {
		$held = (int) $m['held'];
		if ( $held ) {
			return sprintf( '%s to be read again, so any work there doesn’t show yet: press Read pages again on a layout here, or in Makers.', self::counted( $held, 'page waits', 'pages wait' ) );
		}
		return (int) $m['pending'] ? sprintf( '%s still being read, so any work there doesn’t show yet.', self::counted( (int) $m['pending'], 'page is', 'pages are' ) ) : '';
	}

	/** "This page"'s rows inside the site's section: its layout and stored copy (the title says whose site it is, the site its map). */
	private static function page_rows( array $rows ): array {
		$out = [];
		foreach ( $rows as $r ) {
			$label = [ 'Layout' => 'This page’s layout', 'Stored copy' => 'This page’s stored copy' ][ $r['label'] ] ?? '';
			if ( $label !== '' ) {
				$out[] = array_merge( $r, [ 'label' => $label ] );
			}
		}
		return $out;
	}

	/**
	 * The products linked to this address (owner 2026-12-06: "'Products linked to this address' data first with UI's to
	 * link products if none exist"): each with whether this is its page and, on a page several share, what it takes from
	 * it (its block, marked here); with none, the product search to link one (`find`). $list: the products to list (the
	 * one in focus left out); $ids: those whose vendor URL this is. $one: a person said they are one product sold
	 * different ways (SharedPages kind "one"): each takes the whole page, and there is no block to mark. $switch: offer the
	 * choice (kind_action()).
	 * @param array<int,array{block:string,reads:string}> $shares
	 */
	private static function linked_section( array $list, array $ids, int $focus, bool $v2, array $shares, bool $one, bool $switch, bool $find ): ?array {
		$rows = [];
		foreach ( array_slice( $list, 0, self::MAX_PRODUCTS ) as $id ) {
			// audit-ok: loop capped at MAX_PRODUCTS (20); haystack is the products linked to one URL
			$row = self::product_row( (int) $id, in_array( $id, $ids, true ), $v2 );
			$st  = $shares[ (int) $id ] ?? null;
			if ( $st && $one ) {
				$row['criteria'] = 'Takes from this page: ' . strtolower( self::SHARE_WORDS['one'] );
			} elseif ( $st ) {
				$row['criteria'] = 'Takes from this page: ' . strtolower( self::SHARE_WORDS[ $st['reads'] ] ?? '' );
				$row['also']     = [ 'label' => $st['block'] === 'marked' ? 'Change its marked block' : 'Mark its block', 'action' => [ 'kind' => 'block', 'product' => (int) $id, 'title' => $row['label'], 'marked' => $st['block'] === 'marked' ] ];
			}
			$rows[] = $row;
		}
		if ( ! $rows && ! $find ) {
			return null;
		}
		$more = count( $list ) - count( $rows );
		$sec  = [
			'id'    => 'products',
			'title' => ( $focus ? 'Other products linked to this address' : 'Products linked to this address' ) . ( $rows ? sprintf( ' (%d)', count( $list ) ) : '' ),
			'rows'  => $rows,
			'text'  => trim( ( $v2 && ! $focus && count( $ids ) > 1 ? 'Choose a product to see what this page gives it. ' : '' ) . ( $shares ? ( $one ? 'They are one product sold different ways: each takes the whole page. ' : 'Each takes its own block and the parts they share, never another’s block. ' ) : '' ) . ( $more > 0 ? sprintf( 'And %d more.', $more ) : '' ) ),
		];
		if ( $shares && $switch && $ids ) { // owner 2026-12-14 (pluginstation.app: every product is a billing option of one, and its home page is theirs): say so here
			$sec['actions'] = [ self::kind_action( $one, (int) $ids[0] ) ];
		}
		if ( ! $rows ) {
			$sec['text'] = 'No product uses this page yet. Find the one it belongs to and link it.';
			$sec['find'] = [ 'label' => 'Link this page to a product', 'placeholder' => 'Product name, SKU or #ID' ];
		}
		return $sec;
	}

	/**
	 * Owner 2026-12-14 (pluginstation.app keeps every Plugin Station edition on its home page): the site's brands'
	 * products with no maker page whose titles share words with this page's ($title, else its address), each linked here
	 * with its row's button, and all of them with one ($all: a current download, which sends `products`). Folded on a
	 * product's page; open on a home, listing or unused page and on one several products share. A home page no product
	 * uses lists them with no word shared too: a one-page site's home page is every product's page.
	 * @param int[] $ids The products using this page already.
	 */
	private static function onepage_section( string $url, array $ids, int $focus, string $title, bool $all ): ?array {
		$near = $title !== '' ? $title : str_replace( [ '-', '_', '/' ], ' ', (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$list = UrlQueue::pageless( self::brand_terms( VendorMaps::host( $url ) ), $near, $ids, ! $ids && PageEvents::is_home( $url ) );
		if ( ! $list ) {
			return null;
		}
		$rows = array_map(
			static fn( $p ) => [
				'label' => $p['title'],
				'value' => '#' . $p['id'] . ' · no maker page yet',
				'state' => 'missing',
				'stock' => self::stock_of( $p['id'], array_column( $list, 'id' ) ),
				'href'  => Module::workbench_url( [ 'q' => (string) $p['id'] ] ),
				'also'  => $all ? [ [ 'label' => 'Link to this page', 'action' => [ 'kind' => 'link', 'product' => $p['id'] ] ], self::none_button( $p['id'] ) ] : [ 'label' => 'Link to this page', 'action' => [ 'kind' => 'link', 'product' => $p['id'] ] ],
			],
			$list
		);
		$sec  = [
			'id'      => 'onepage',
			'fold'    => true,
			'title'   => sprintf( 'Products with no maker page yet (%d)', count( $rows ) ),
			'summary' => 'One page may be the page of several products',
			'rows'    => $rows,
			'text'    => 'Some makers keep several products on one page: every edition of a product, or a whole site on its home page. Link each product this page is about; each then takes its own block of the page and the parts they share.',
		];
		if ( $all && count( $rows ) >= 2 ) {
			$sec['actions'] = [ [ 'id' => 'linkall', 'label' => sprintf( 'Link all %d to this page', count( $rows ) ), 'help' => 'Makes this page the vendor page of every product listed here.', 'kind' => 'link', 'products' => array_column( $list, 'id' ) ] ];
		}
		if ( $all ) {
			$sec['actions'] = array_merge( $sec['actions'] ?? [], self::none_sold_out( array_column( $list, 'id' ) ) );
		}
		return $sec;
	}

	/**
	 * One product as a panel row: its title, brand and whether this page is its verified page or a proposal. Protocol 2:
	 * a verified one shows its before/after when clicked (focus).
	 */
	private static function product_row( int $id, bool $verified, bool $v2 = false ): array {
		$brands = wp_get_post_terms( $id, 'product_brand', [ 'fields' => 'names' ] );
		$brand  = is_array( $brands ) && $brands ? (string) $brands[0] : '';
		$match  = $verified ? self::match_of( $id ) : null;
		$row    = [
			'label' => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
			'value' => trim( ( $brand !== '' ? $brand . ' · ' : '' ) . '#' . $id . ' · ' . ( $verified ? 'this is its vendor URL' : 'proposed as its page' ) ),
			'state' => $verified ? 'ok' : 'warn',
			'status' => $match ? [ 'kind' => $match['kind'], 'word' => $match['word'], 'help' => $match['help'] ] : null,
			'stock' => self::stock_of( $id ),
			'href'  => Module::workbench_url( [ 'q' => (string) $id ] ),
		];
		if ( ! $verified && $v2 ) { // proposed for this page: decided here
			$row['proposal'] = [ 'product' => $id, 'title' => $row['label'] ];
		}
		return $v2 && $verified ? [ 'action' => [ 'kind' => 'focus', 'product' => $id ] ] + $row : $row;
	}

	/** What a block's state says in the panel. */
	const SHARE_WORDS = [
		'shared'  => 'Its block and the parts the products share',
		'card'    => 'Its block only',
		'page'    => 'The whole page: its own block isn’t told apart from the others’',
		'nothing' => 'Nothing: no block of its own was found',
		'one'     => 'The whole page: one product, sold different ways',
	];

	/**
	 * Protocol 15 (owner 2026-12-06, one Rhodes page for V8 and V8 Pro): what each product sharing the page takes from it
	 * (SharedPages::states()). A row opens the block tool on its product: a person marks the block the reader missed.
	 * @param array<int,array{block:string,reads:string}> $shares
	 */
	private static function shares_section( array $shares, bool $one, bool $switch ): array {
		$rows = [];
		foreach ( $shares as $id => $st ) {
			$title  = html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' );
			if ( $one ) {
				$rows[] = [ 'label' => $title, 'value' => self::SHARE_WORDS['one'], 'state' => 'ok' ];
				continue;
			}
			$rows[] = [
				'label'  => $title,
				'value'  => self::SHARE_WORDS[ $st['reads'] ] ?? '',
				'state'  => $st['reads'] === 'nothing' ? 'warn' : ( $st['block'] === 'none' ? '' : 'ok' ),
				'status' => $st['block'] === 'marked' ? [ 'kind' => 'same', 'word' => 'Marked by you', 'help' => 'You marked this product’s block. Click to change it or take the mark away.' ] : null,
				'action' => [ 'kind' => 'block', 'product' => (int) $id, 'title' => $title, 'marked' => $st['block'] === 'marked' ],
			];
		}
		$text = $one
			? sprintf( 'This page serves %d products, one product sold different ways: each takes the whole page.', count( $shares ) )
			: sprintf( 'This page serves %d products. Each takes its own block and the parts they share, never another’s block. Click a product to mark its block when the reader missed it.', count( $shares ) );
		return [ 'title' => 'What each product takes from this page', 'rows' => $rows, 'text' => $text, 'actions' => $switch ? [ self::kind_action( $one, (int) array_key_first( $shares ) ) ] : [] ];
	}

	/**
	 * The switch between "one product sold different ways" (SharedPages kind "one": each product takes the whole page)
	 * and blocks found by the reader (kind ''). $product: any product using the page, which the block route checks.
	 */
	private static function kind_action( bool $one, int $product ): array {
		return $one
			? [ 'id' => 'pagekind', 'label' => 'They are different products', 'help' => 'Each product takes its own block of the page again, found by the reader or marked by you.', 'kind' => 'pagekind', 'pagekind' => '', 'product' => $product ]
			: [ 'id' => 'pagekind', 'label' => 'One product, sold different ways', 'help' => 'Every product here is the same thing sold another way (an edition, an upgrade, a licence): each takes the whole page, and there is no block to mark.', 'kind' => 'pagekind', 'pagekind' => 'one', 'product' => $product ];
	}

	/**
	 * POST /ext/block {url, product, sel, html}: product $product's block on this page, marked by a person in the block tool
	 * (SharedPages::mark_block(); sel '' takes the mark away). The page as drawn is stored first, so the mark is found in it.
	 * {url, product, kind}: what the page's products are instead (kind "one": one product sold different ways, each taking
	 * the whole page; '' : the reader decides again), SharedPages::decide_kind().
	 */
	public static function block( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$ctx = self::product_page( $r );
		if ( is_wp_error( $ctx ) ) {
			return new \WP_REST_Response( [ 'message' => $ctx->get_error_message() ], 400 );
		}
		[ $url, $id ] = $ctx;
		$page = (string) array_key_first( LiveMapper::same_page( $url ) ); // the address as the products store it (SharedPages' key)
		if ( $r->has_param( 'kind' ) ) {
			$kind = (string) $r->get_param( 'kind' ) === 'one' ? 'one' : '';
			$n    = SharedPages::decide_kind( $page, $kind );
			return rest_ensure_response( [ 'message' => $kind === 'one' ? sprintf( 'Saved: the %d products are one product sold different ways, so each takes the whole page. They are being read again.', $n ) : sprintf( 'Saved: the %d products each take their own block again. They are being read again.', $n ), 'panel' => self::panel( $url, $id, self::client( $r ) ) ] );
		}
		$sel  = trim( sanitize_text_field( (string) $r->get_param( 'sel' ) ) );
		$html = (string) $r->get_param( 'html' );
		if ( $sel !== '' && $html !== '' && self::bad_html( $html ) === '' ) {
			self::store( $url, $html );
		}
		$res = SharedPages::mark_block( $id, $page, $sel );
		if ( is_wp_error( $res ) ) {
			return new \WP_REST_Response( [ 'message' => $res->get_error_message() ], 400 );
		}
		$name = html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' );
		return rest_ensure_response( [ 'message' => $sel !== '' ? sprintf( 'Marked: %s takes this block, and the other products leave it out. The page’s products are being read again.', $name ) : sprintf( 'The mark is gone: the reader finds %s’s block itself again.', $name ), 'panel' => self::panel( $url, $id, self::client( $r ) ) ] );
	}

	/** Products with an open or approved proposal of exactly this page. @return int[] */
	private static function proposed_for( string $url ): array {
		global $wpdb;
		$alt = str_ends_with( $url, '/' ) ? rtrim( $url, '/' ) : $url . '/';
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT product_id FROM ' . UrlFinder::table() . " WHERE url IN (%s, %s) AND status IN ('candidate','approved') LIMIT 100", $url, $alt ) ) );
	}

	/** Brands whose maker sites include this host: its Brand website, or a saved site role other than "not this brand". @return string[] */
	private static function brands_for( string $host ): array {
		$roles = BrandSites::roles();
		$names = [];
		foreach ( get_terms( [ 'taxonomy' => 'product_brand', 'hide_empty' => false ] ) as $t ) { // term meta primed in the same query
			$role = $roles[ $t->term_id ][ $host ] ?? '';
			if ( ( $role !== '' && $role !== 'notbrand' ) || ( $role === '' && BrandSites::website_host( (int) $t->term_id ) === $host ) ) {
				$names[] = html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' );
			}
		}
		return $names;
	}

	private static function stored_text( ?array $row ): string {
		if ( ! $row ) {
			return 'None yet';
		}
		$when = mysql2date( 'M j, Y', (string) $row['fetched_at'] );
		if ( $row['status'] !== 'ok' ) {
			return in_array( (string) $row['status'], self::REFUSED, true ) ? 'The site refused the server (' . $when . ')' : 'Not readable (' . $row['status'] . ', ' . $when . ')';
		}
		$how = [ 'capture' => 'from your browser', 'chromium' => 'drawn by the server’s browser', 'http' => 'read by the server' ][ (string) ( $row['method'] ?? '' ) ] ?? 'stored';
		return ucfirst( $how ) . ', ' . $when;
	}

	private static function stored_state( ?array $row ): string {
		return ! $row ? 'missing' : ( $row['status'] === 'ok' ? 'ok' : 'warn' );
	}

	private static function map_text( ?array $map ): string {
		if ( ! $map ) {
			return 'None yet';
		}
		$parts = [];
		foreach ( array_diff_key( (array) $map['fields'], VendorMaps::NOT_MAPPED ) as $k => $f ) {
			if ( ! empty( $f['sel'] ) ) {
				$parts[] = ucfirst( str_replace( '_', ' ', (string) $k ) );
			}
		}
		$status = [ 'confirmed' => 'Confirmed', 'draft' => 'Draft', 'broken' => 'Confirmed, a part broken', 'refused' => 'Draft (site refuses the server)', 'off' => 'Off', 'auto' => 'Reads fine without a map', 'needs' => 'Needs a map' ][ VendorMaps::status_of( $map ) ] ?? ucfirst( VendorMaps::status_of( $map ) );
		return $status . ( $parts ? ' · mapped: ' . implode( ', ', $parts ) : ( VendorMaps::status_of( $map ) === 'auto' ? '' : ' · nothing mapped' ) );
	}

	private static function short_url( string $url ): string {
		$p = wp_parse_url( $url );
		return preg_replace( '/^www\./', '', (string) ( $p['host'] ?? '' ) ) . ( $p['path'] ?? '' );
	}

	/* ── Storing a page ─────────────────────────────────────────────────── */

	/**
	 * POST /ext/snapshot {url, html, dry, product}: store the page as the browser drew it, under its own address and
	 * every product address naming it (LiveMapper::store(), the keep-better-copy rule). dry=1 runs every check and
	 * stores nothing.
	 */
	public static function snapshot( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$url = self::page_url( (string) $r->get_param( 'url' ) );
		if ( is_wp_error( $url ) ) {
			return new \WP_REST_Response( [ 'message' => $url->get_error_message() ], 400 );
		}
		$html = (string) $r->get_param( 'html' );
		$bad  = self::bad_html( $html );
		if ( $bad !== '' ) {
			return new \WP_REST_Response( [ 'message' => $bad ], 400 );
		}
		$reads = PageStore::reads( $html, $url );
		$out   = [ 'url' => $url, 'bytes' => strlen( $html ), 'text_chars' => $reads['text'], 'images' => $reads['pictures'] ];
		if ( $r->get_param( 'dry' ) ) {
			$choice = ChoiceBundles::product_for( $url, (int) $r->get_param( 'product' ) );
			$said   = $choice && ChoiceBundles::is( $choice ) ? [ 'message' => sprintf( 'Checked, nothing saved: %d choices on this page.', count( ChoiceBundles::cards( $html, $url ) ) ) ] : [];
			return rest_ensure_response( $out + [ 'dry' => true, 'would_store' => count( array_unique( array_merge( [ $url ], array_keys( LiveMapper::same_page( $url ) ) ) ) ) ] + $said );
		}
		// A choice bundle's page, or another page of its list: the cards shown are read into its list of choices.
		$choice = ChoiceBundles::product_for( $url, (int) $r->get_param( 'product' ) );
		$said   = '';
		if ( $choice && ChoiceBundles::is( $choice ) ) {
			$said = self::choice_said( ChoiceBundles::read( $choice, $url, $html ) );
			if ( ChoiceBundles::base_of( $url ) !== $url ) { // a list page isn't a page of its own to store
				return rest_ensure_response( $out + [ 'message' => $said, 'panel' => self::panel( $url, $choice, self::client( $r ) ) ] );
			}
		}
		$st = self::store( $url, $html );
		if ( is_wp_error( $st ) ) {
			return new \WP_REST_Response( [ 'message' => $st->get_error_message() ], 400 );
		}
		return rest_ensure_response( $out + [ 'stored' => count( $st['stored'] ), 'kept' => count( $st['kept'] ), 'kept_reads' => $st['reads'] ?? null, 'panel' => self::panel( $url, (int) $r->get_param( 'product' ), self::client( $r ) ) ] + ( $said !== '' ? [ 'message' => $said ] : [] ) );
	}

	/** Why this HTML isn't a page to store ('' when it is). */
	private static function bad_html( string $html ): string {
		if ( $html === '' || strlen( $html ) > LiveMapper::MAX_BYTES || stripos( $html, '<html' ) === false ) {
			return 'The page was empty or too large to store.';
		}
		return PageStore::is_wall( $html ) ? 'That is the site’s bot check, not its page. Nothing was stored.' : '';
	}

	/** Store the page as drawn (LiveMapper::store()), with its audit line. @return array|\WP_Error */
	private static function store( string $url, string $html ) {
		$st = LiveMapper::store( $url, $html );
		if ( is_wp_error( $st ) ) {
			return $st;
		}
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', 'vendor_page.ext_snapshot', [ 'object_type' => 'vendor_page', 'object_id' => mb_substr( $url, 0, 100 ), 'details' => [ 'bytes' => strlen( $html ), 'addresses' => count( $st['stored'] ), 'kept' => count( $st['kept'] ) ] ] );
		}
		Module::info( 'Vendor page stored from the Chrome extension', [ 'url' => $url, 'bytes' => strlen( $html ), 'addresses' => count( $st['stored'] ), 'kept' => count( $st['kept'] ) ] );
		return $st;
	}

	/* ── Working on a product (protocol 2) ──────────────────────────────── */

	/**
	 * POST /ext/map {url, op, field, sel, mode, html, warn, where, layout}: the live mapper on this page. op hello: the
	 * site's map (LiveMapper::hello()) and the layout this page is (MapTypes::layout_of(), from its stored copy or the
	 * page as drawn: plan §13 S2) with that layout's own picks; test / save: the page as drawn is stored, then the pick
	 * is tested or saved with Save's guards (LiveMapper::act()), for the whole site or, with layout, as that layout's own.
	 */
	public static function map( \WP_REST_Request $r ) {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$url = self::page_url( (string) $r->get_param( 'url' ) );
		if ( is_wp_error( $url ) ) {
			return new \WP_REST_Response( [ 'message' => $url->get_error_message() ], 400 );
		}
		$op = sanitize_key( (string) $r->get_param( 'op' ) );
		if ( $op === 'hello' ) {
			return self::map_hello( $url, (string) $r->get_param( 'html' ) );
		}
		if ( $op === 'effect' ) { // what the pick being made would do to the products it reaches, before anything is saved
			return self::map_effect( $r, $url );
		}
		if ( $op === 'losses' ) { // the pick being made, checked on every page it reaches before it is saved
			return self::map_losses( $r, $url );
		}
		if ( $op === 'skippics' ) {
			return self::skip_pictures( $r, VendorMaps::site_of( $url ), null );
		}
		if ( $op === 'reads' ) { // how the pages this pick reaches are stored: what the mapper judges a pick against
			return rest_ensure_response( LiveMapper::reads( $url ) );
		}
		if ( $op === 'proposal' ) { // a person's decision on Claude's proposal, made inspecting it on the page (MapProposals)
			$p    = MapProposals::get( absint( $r->get_param( 'proposal' ) ) );
			$host = VendorMaps::host( $url );
			if ( ! $p || $p['host'] !== $host ) {
				return new \WP_REST_Response( [ 'message' => 'That proposal isn’t this site’s (or it was made again): close the mapper and open it again.' ], 404 );
			}
			$approve = sanitize_key( (string) $r->get_param( 'decision' ) ) === 'approve';
			if ( $r->get_param( 'dry' ) ) {
				return rest_ensure_response( [ 'dry' => true, 'message' => sprintf( 'Checked, nothing changed: %s would be %s.', VendorMaps::FIELDS[ $p['field'] ][0] ?? $p['field'], $approve ? 'approved as ' . ( $p['layout'] < 0 ? 'the site’s' : 'Layout ' . self::letter( $p['layout'] ) . '’s' ) . ' criteria' : 'rejected' ), 'proposal' => MapProposals::out( $p ) ] );
			}
			$res = MapProposals::decide( $p['id'], $approve, get_current_user_id() );
			if ( is_wp_error( $res ) ) {
				return new \WP_REST_Response( [ 'message' => $res->get_error_message() ], 409 );
			}
			$hello = self::map_hello( $url, '' );
			return rest_ensure_response( ( $hello->get_status() === 200 ? (array) $hello->get_data() : [] ) + [ 'proposal' => MapProposals::out( $res ) ] );
		}
		if ( $op === 'undo' ) { // the site's pick for a part put back as it was before its last change (§6 item 7b)
			$field = sanitize_key( (string) $r->get_param( 'field' ) );
			if ( ! isset( VendorMaps::FIELDS[ $field ] ) ) {
				return new \WP_REST_Response( [ 'message' => 'Unknown part.' ], 400 );
			}
			$res = VendorMaps::undo_part( VendorMaps::site_of( $url ), $field, sanitize_key( (string) $r->get_param( 'seen' ) ) );
			if ( is_wp_error( $res ) ) {
				return self::map_moved( $res, $url ) ?? new \WP_REST_Response( [ 'message' => $res->get_error_message() ], 409 );
			}
			$hello = self::map_hello( $url, '' );
			return rest_ensure_response( ( $hello->get_status() === 200 ? (array) $hello->get_data() : [] ) + [ 'undone' => $field ] + ( isset( VendorMaps::RELATIONS[ $field ] ) ? [ 'said' => VendorMaps::$said ] : [] ) );
		}
		if ( $op === 'clear' ) { // a saved pick taken away, for the site or the layout the mapper is on
			return self::map_clear( $r, $url );
		}
		if ( $op === 'check' ) { // the pick under Test, checked across the site's stored pages (MapCheck; §6 item 7a). Read-only.
			$part = sanitize_key( (string) $r->get_param( 'field' ) );
			$sel  = trim( sanitize_text_field( (string) $r->get_param( 'sel' ) ) );
			if ( $sel === '' || ! isset( VendorMaps::MODES[ $part ] ) ) {
				return rest_ensure_response( [ 'lines' => [] ] );
			}
			if ( PageStore::server_busy() ) {
				return rest_ensure_response( [ 'busy' => true, 'lines' => [] ] );
			}
			$modes = VendorMaps::MODES[ $part ];
			$mode  = in_array( sanitize_key( (string) $r->get_param( 'mode' ) ), $modes, true ) ? sanitize_key( (string) $r->get_param( 'mode' ) ) : $modes[0];
			$res   = MapCheck::run( VendorMaps::site_of( $url ), $part, [ 'sel' => $sel, 'mode' => $mode ] );
			return rest_ensure_response( is_wp_error( $res ) ? [ 'lines' => [], 'message' => $res->get_error_message() ] : MapCheck::summary( $res ) );
		}
		if ( ! in_array( $op, [ 'test', 'save' ], true ) ) {
			return new \WP_REST_Response( [ 'message' => 'Unknown mapper request.' ], 400 );
		}
		$html = (string) $r->get_param( 'html' );
		if ( $html !== '' && PageStore::is_wall( $html ) ) {
			return new \WP_REST_Response( [ 'message' => 'That is the site’s bot check, not its page. Nothing was stored or saved.' ], 400 );
		}
		$q = new \WP_REST_Request( 'POST', '/' . Rest::NS . '/maps/live' );
		foreach ( [ 'field', 'sel', 'mode', 'html', 'warn', 'where', 'seen' ] as $k ) {
			$q->set_param( $k, (string) $r->get_param( $k ) );
		}
		$q->set_param( 'url', $url );
		$q->set_param( 'save', $op === 'save' ? 1 : 0 );
		if ( is_numeric( $r->get_param( 'layout' ) ) && (int) $r->get_param( 'layout' ) >= 0 ) {
			$q->set_param( 'layout', (int) $r->get_param( 'layout' ) );
		}
		$res = LiveMapper::act( $q );
		if ( $op !== 'save' ) {
			return $res;
		}
		$data = (array) $res->get_data();
		if ( ! empty( $data['moved'] ) ) {
			$res->set_data( $data + [ 'hello' => self::map_hello( $url, '' )->get_data() ] ); // what the window hasn't seen
		} elseif ( $res->get_status() === 200 ) {
			$res->set_data( $data + [ 'seen' => self::seen_picks( $url, $q->has_param( 'layout' ) ? (int) $q->get_param( 'layout' ) : null ) ] );
		}
		return $res;
	}

	/** A change refused because another window or person got there first, with the map as it is now for the mapper to show; null for any other refusal. */
	private static function map_moved( \WP_Error $e, string $url ): ?\WP_REST_Response {
		return $e->get_error_code() === 'mmpt_map_moved' ? new \WP_REST_Response( [ 'message' => $e->get_error_message(), 'moved' => true, 'hello' => self::map_hello( $url, '' )->get_data() ], 409 ) : null;
	}

	/**
	 * The saved picks a window is being shown, each as VendorMaps::pick_rev(): the site's, and layout $i's own. The window
	 * sends the one it is about to change back as `seen`, so a change it never saw is told, not replaced.
	 * @return array{site:object,layout:object} part → word; a part left out has no pick ('none')
	 */
	private static function seen_picks( string $url, ?int $i ): array {
		$host = VendorMaps::site_of( $url );
		$type = $i !== null ? MapTypes::for_layout( $host, $i ) : null;
		$revs = static fn( $from ) => (object) array_map( [ VendorMaps::class, 'pick_rev' ], array_filter( (array) ( is_array( $from ) ? $from['fields'] : [] ), 'is_array' ) );
		return [ 'site' => $revs( VendorMaps::get( $host ) ), 'layout' => $revs( $type ) ];
	}

	/** The mapper's hello: the site's map, this page's layout (its own picks) and Claude's proposals for its parts. */
	/**
	 * What a pick would do to its products, in slices the mapper asks for one after another: the panel's commit report, at
	 * the moment of picking. Read-only. A finished answer is kept per pick and stored pages, so a pick looked at again is
	 * answered at once; on a busy server it says so and stops.
	 */
	private static function map_effect( \WP_REST_Request $r, string $url ): \WP_REST_Response {
		$part = sanitize_key( (string) $r->get_param( 'field' ) );
		$sel  = trim( sanitize_text_field( (string) $r->get_param( 'sel' ) ) );
		if ( isset( VendorMaps::RELATIONS[ $part ] ) && $sel !== '' && ! is_wp_error( VendorMaps::css_to_xpath( $sel ) ) ) {
			return rest_ensure_response( self::contents_effect( VendorMaps::site_of( $url ), $sel, is_numeric( $r->get_param( 'layout' ) ) ? (int) $r->get_param( 'layout' ) : null ) );
		}
		if ( ! isset( PartFill::PLAN_FIELD[ $part ] ) || $sel === '' || is_wp_error( VendorMaps::css_to_xpath( $sel, $part === 'pictures' ) ) ) {
			return rest_ensure_response( [ 'message' => '' ] ); // a part with no plan (Audio demos), or a selector being typed
		}
		$host  = VendorMaps::site_of( $url );
		$modes = VendorMaps::MODES[ $part ];
		$mode  = in_array( sanitize_key( (string) $r->get_param( 'mode' ) ), $modes, true ) ? sanitize_key( (string) $r->get_param( 'mode' ) ) : $modes[0];
		$src   = $mode === 'page' ? $url : '';
		$i     = is_numeric( $r->get_param( 'layout' ) ) ? (int) $r->get_param( 'layout' ) : null;
		$key   = 'mmpt_ext_fx2_' . md5( implode( '|', [ $host, $i ?? 'site', $part, $sel, $mode, $src, VendorMaps::pages_sig( $host ) ] ) );
		$kept  = get_transient( $key );
		$kept  = is_array( $kept ) ? $kept : null;
		$say   = static function ( array $k ) use ( $i ): array {
			$who = $i === null ? sprintf( 'the site’s %d products', $k['total'] ) : sprintf( 'Layout %s’s %d products', self::letter( $i ), $k['total'] );
			return [ 'next' => null, 'done' => $k['total'], 'total' => $k['total'], 'message' => sprintf( 'If committed to %s: %s', $who, self::layout_summary( $k['rows'] ) ) ];
		};
		if ( $kept && $kept['next'] === null ) {
			return rest_ensure_response( $say( $kept ) );
		}
		if ( PageStore::server_busy() ) {
			return rest_ensure_response( [ 'busy' => true, 'message' => '' ] );
		}
		$offset = $kept ? (int) $kept['next'] : 0;
		$res    = PartFill::trial_plan( $host, $i, $part, [ 'sel' => $sel, 'mode' => $mode, 'src' => $src, 'source' => 'person' ], $offset, $kept ? (array) $kept['ids'] : null );
		if ( is_wp_error( $res ) ) {
			return rest_ensure_response( [ 'message' => '' ] );
		}
		$rows = array_merge( $kept ? (array) $kept['rows'] : [], array_map( static fn( $x ) => [ 'action' => (string) $x['action'] ], $res['rows'] ) );
		$now  = [ 'rows' => $rows, 'next' => $res['next'], 'total' => $res['total'], 'ids' => $res['ids'] ];
		set_transient( $key, $now, self::LAYOUT_S );
		return rest_ensure_response( $res['next'] === null ? $say( $now ) : [ 'next' => $res['next'], 'done' => count( $rows ), 'total' => $res['total'] ] );
	}

	/**
	 * What the map would leave out with the pick being made (LayoutMaps::trial()), a step per ask (`more`): the check a commit
	 * makes, at the moment of picking (owner 2026-12-28). `skipped`: nothing to check for this part. Read-only.
	 */
	private static function map_losses( \WP_REST_Request $r, string $url ): \WP_REST_Response {
		$part = sanitize_key( (string) $r->get_param( 'field' ) );
		$sel  = trim( sanitize_text_field( (string) $r->get_param( 'sel' ) ) );
		$mode = sanitize_key( (string) $r->get_param( 'mode' ) );
		if ( ! isset( LayoutMaps::PARTS[ $part ] ) || $sel === '' || is_wp_error( VendorMaps::css_to_xpath( $sel, $part === 'pictures' ) ) ) {
			return rest_ensure_response( [ 'skipped' => true ] );
		}
		if ( PageStore::server_busy() ) {
			return rest_ensure_response( [ 'busy' => true ] );
		}
		$mode = in_array( $mode, VendorMaps::MODES[ $part ], true ) ? $mode : VendorMaps::MODES[ $part ][0];
		$i    = is_numeric( $r->get_param( 'layout' ) ) && (int) $r->get_param( 'layout' ) >= 0 ? (int) $r->get_param( 'layout' ) : null;
		return rest_ensure_response( LayoutMaps::trial( VendorMaps::site_of( $url ), $i, $part, [ 'sel' => $sel, 'mode' => $mode, 'source' => 'person' ] + ( $mode === 'page' ? [ 'src' => $url ] : [] ) ) ?? [ 'skipped' => true ] );
	}

	/**
	 * What a Bundle contents pick would do, in words: the bundle pages it names products on and how many names. It writes
	 * nothing to products: the names go to the store's bundle review, if it has one. Kept per pick and stored pages.
	 * @return array{next:null,message:string}|array{busy:bool,message:string}
	 */
	private static function contents_effect( string $host, string $sel, ?int $i ): array {
		$only = $i !== null ? array_flip( MapTypes::layout_pages( $host )[ $i ]['urls'] ?? [] ) : null;
		$key  = 'mmpt_ext_cx1_' . md5( implode( '|', [ $host, $i ?? 'site', $sel, VendorMaps::pages_sig( $host ) ] ) );
		$kept = get_transient( $key );
		if ( ! is_array( $kept ) ) {
			if ( PageStore::server_busy() ) {
				return [ 'busy' => true, 'message' => '' ];
			}
			$kept = VendorMaps::contents_reach( $host, $sel, $only );
			set_transient( $key, $kept, self::LAYOUT_S );
		}
		$where = $i === null ? 'the site’s' : sprintf( 'Layout %s’s', self::letter( $i ) );
		$next  = has_filter( 'mmi_pipeline_bundle_contents_saved' ) ? 'Saved, the names go to the Bundles review as proposed members; nothing is written to products.' : 'Nothing on this store reads the names yet; nothing is written to products.';
		return [
			'next'    => null,
			'message' => $kept['found']
				? sprintf( 'Names %d products on %d of %s %d bundle pages read. %s', (int) $kept['names'], (int) $kept['found'], $where, (int) $kept['of'], $next )
				: sprintf( 'Names fewer than 2 products on each of %s %d bundle pages read: pick the list of what a bundle holds.', $where, (int) $kept['of'] ),
		];
	}

	/** A part's saved pick cleared: the layout's own (its pages go back to the site's pick) or the site's. */
	private static function map_clear( \WP_REST_Request $r, string $url ): \WP_REST_Response {
		$field = sanitize_key( (string) $r->get_param( 'field' ) );
		$i     = is_numeric( $r->get_param( 'layout' ) ) ? (int) $r->get_param( 'layout' ) : null;
		$name  = VendorMaps::FIELDS[ $field ][0] ?? $field;
		if ( ! isset( VendorMaps::FIELDS[ $field ] ) ) {
			return new \WP_REST_Response( [ 'message' => 'Unknown part.' ], 400 );
		}
		if ( $r->get_param( 'dry' ) ) {
			return rest_ensure_response( [ 'dry' => true, 'message' => sprintf( 'Checked, nothing changed: %s’s pick would be cleared.', $name ) ] );
		}
		$seen = sanitize_key( (string) $r->get_param( 'seen' ) );
		$res  = VendorMaps::alone( static fn() => ( $seen !== '' ? VendorMaps::moved( VendorMaps::site_of( $url ), $field, $i ?? -1, $seen ) : null ) ?? self::clear_pick( $url, $field, $i ) );
		if ( is_wp_error( $res ) ) {
			$moved = self::map_moved( $res, $url );
			if ( $moved ) {
				return $moved;
			}
			return new \WP_REST_Response( [ 'message' => $res->get_error_message() ], $res->get_error_code() === 'mmpt_no_layout_pick' ? 409 : 400 );
		}
		$hello = self::map_hello( $url, '' );
		return rest_ensure_response( ( $hello->get_status() === 200 ? (array) $hello->get_data() : [] ) + [ 'cleared' => $field ] + ( isset( VendorMaps::RELATIONS[ $field ] ) ? [ 'said' => VendorMaps::$said ] : [] ) );
	}

	/**
	 * A saved pick of $field taken away: layout $i's own, or (null) the site's. The mapper's Clear drops only this page's
	 * kept pick when the site keeps several ($whole false); the panel's Reader switch drops the pick whole.
	 * @return true|\WP_Error
	 */
	private static function clear_pick( string $url, string $field, ?int $i, bool $whole = false ) {
		$host = VendorMaps::site_of( $url );
		if ( $i !== null ) {
			$t = MapTypes::for_layout( $host, $i );
			if ( ! $t || is_wp_error( $t ) || empty( $t['fields'][ $field ] ) ) {
				return new \WP_Error( 'mmpt_no_layout_pick', 'This layout has no pick of its own for that part.' );
			}
			MapTypes::set_part( $host, (string) $t['type_key'], $field, null );
			PartHistory::record( $host, 'layout', (array) ( MapTypes::layout_pages( $host )[ $i ]['sig'] ?? [] ), $field, $t['fields'][ $field ], null );
		} else {
			$res = ( $whole ? null : VendorMaps::drop_kept( $host, $field, $url ) ) ?? VendorMaps::set_field( $host, $field, '', '' );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
		}
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', 'vendor_maps.field_clear', [ 'object_type' => 'vendor_site', 'object_id' => $host, 'details' => [ 'field' => $field, 'layout' => $i, 'via' => 'extension' ] ] );
		}
		return true;
	}

	/**
	 * May this site's map start as the picker opens? One of a brand's sites, with no map and so few stored pages of our products
	 * that drafting it takes a moment (owner 2026-12-24, pantheusplugin.com's one page: its rows said "Pick it" and nothing did).
	 */
	private static function starts_itself( string $host ): bool {
		$ok = VendorMaps::get( $host ) ? [] : array_filter( VendorMaps::pages( $host ), static fn( $p ) => ( $p['status'] ?? '' ) === 'ok' );
		return $ok && count( $ok ) <= self::START_PAGES && self::brand_terms( $host );
	}

	/** Greets the mapper: the site's map (started here when it is small), this page's layout, Claude's proposals and what can be undone. */
	private static function map_hello( string $url, string $html ): \WP_REST_Response {
		$site = VendorMaps::site_of( $url );
		if ( self::starts_itself( $site ) ) {
			VendorMaps::draft( $site );
			VendorMaps::queue( 'refresh', $site ); // its pages grouped into layouts, in the background
			if ( class_exists( 'MMI_Audit_Log' ) ) {
				\MMI_Audit_Log::record( 'mmi-admin', 'extension.site_map_start', [ 'object_type' => 'vendor_site', 'object_id' => $site, 'details' => [ 'via' => 'picker' ] ] );
			}
		}
		$q = new \WP_REST_Request( 'GET', '/' . Rest::NS . '/maps/live' );
		$q->set_param( 'url', $url );
		$res = LiveMapper::hello( $q );
		if ( $res->get_status() !== 200 ) {
			return $res;
		}
		if ( ! empty( $res->get_data()['away'] ) ) {
			return rest_ensure_response( $res->get_data() + [ 'layout' => null, 'proposals' => (object) [] ] ); // not one of the site's product pages
		}
		$host = VendorMaps::host( $url );
		$lay  = MapTypes::layout_of( $host, $url, $html !== '' && ! PageStore::is_wall( $html ) ? $html : '' );
		if ( $lay ) {
			foreach ( MapTypes::layouts_view( $host ) as $l ) {
				if ( $l['i'] === $lay['i'] ) {
					$lay += [ 'own' => (object) ( $l['type']['own'] ?? [] ), 'status' => (string) ( $l['type']['status'] ?? '' ) ];
				}
			}
			$lay['letter'] = self::letter( $lay['i'] );
		}
		$props = array_map( [ MapProposals::class, 'out' ], MapProposals::for_page( $host, $lay ? (int) $lay['i'] : null ) );
		return rest_ensure_response( $res->get_data() + [ 'layout' => $lay, 'proposals' => (object) $props, 'undo' => (object) VendorMaps::undoable( $host ), 'seen' => self::seen_picks( $url, $lay ? (int) $lay['i'] : null ) ] );
	}

	/**
	 * POST /ext/write {url, product, expect, html}: Write to this product. The page as drawn is stored first (it is the
	 * product's page as it is today: ProductPreview::browser_copy()), then the map editor's writer runs for this one
	 * product (ProductPreview::write_start(), refused when what it would write isn't what the panel showed: expect).
	 */
	public static function write( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$ctx = self::product_page( $r );
		if ( is_wp_error( $ctx ) ) {
			return new \WP_REST_Response( [ 'message' => $ctx->get_error_message() ], 400 );
		}
		[ $url, $id, $host ] = $ctx;
		$html = (string) $r->get_param( 'html' );
		$set  = (array) $r->get_param( 'gallery' );
		$set  = $set ? ( self::pictures_moved( $r, $id ) ?? PictureSet::asked( $set, Pictures::current( $id ) ) ) : [];
		if ( is_wp_error( $set ) ) {
			return new \WP_REST_Response( [ 'message' => $set->get_error_message(), 'panel' => self::panel( $url, $id, self::client( $r ) ) ], 409 );
		}
		if ( $r->get_param( 'dry' ) ) {
			return self::write_dry( $r, $url, $id, $host, $html, count( $set ) );
		}
		if ( $html !== '' ) {
			$bad = self::bad_html( $html );
			$st  = $bad === '' ? self::store( $url, $html ) : new \WP_Error( 'mmpt_ext_html', $bad );
			if ( is_wp_error( $st ) ) {
				return new \WP_REST_Response( [ 'message' => $st->get_error_message() ], 400 );
			}
		}
		$copy = ProductPreview::browser_copy( $host, $id );
		if ( ! $copy || $copy['state'] !== 'done' ) {
			return new \WP_REST_Response( [ 'message' => (string) ( $copy['note'] ?? 'This page isn’t the product’s verified vendor URL.' ) ], 400 );
		}
		if ( $set && ProductPreview::skip( $id ) !== '' ) {
			return new \WP_REST_Response( [ 'message' => self::SKIPS[ ProductPreview::skip( $id ) ] ?? 'Product Data leaves this product alone.' ], 409 );
		}
		$res = [ 'state' => 'done' ];
		if ( ! $set || self::only( $r ) ) { // `only` names the other parts: a set of pictures is written as it was shown, not as the page is read
			$res = ProductPreview::write_start( $host, $id, array_map( 'sanitize_key', (array) $r->get_param( 'expect' ) ), self::only( $r ) );
			if ( $res['state'] === 'error' ) {
				return new \WP_REST_Response( [ 'message' => (string) $res['note'], 'panel' => self::panel( $url, $id, self::client( $r ) ) ], (int) ( $res['code'] ?? 400 ) );
			}
		}
		if ( $set ) {
			self::set_pictures( $id, $set, $url, sanitize_key( (string) $r->get_param( 'how' ) ) );
		}
		Module::info( 'Product write started from the Chrome extension', [ 'product_id' => $id, 'host' => $host, 'pictures_set' => count( $set ) ] );
		return rest_ensure_response( [ 'state' => $res['state'], 'panel' => self::panel( $url, $id, self::client( $r ) ) ] );
	}

	/**
	 * A set replaces every picture the product has, so it is refused when they aren't the ones the window was shown (`had`, in
	 * order; a copy from before it sends none): one another window added would come off unseen.
	 */
	private static function pictures_moved( \WP_REST_Request $r, int $id ): ?\WP_Error {
		$had = $r->get_param( 'had' );
		$now = PictureSet::tokens( array_slice( Pictures::current( $id ), 0, Pictures::MAX_PICKED ) );
		return is_array( $had ) && array_map( 'strval', array_values( $had ) ) !== $now
			? new \WP_Error( 'mmpt_picture_moved', 'The product’s pictures were changed after this window read them, in another window or by the store, so nothing was written. They are shown as they are now: look again, then commit.' )
			: null;
	}

	/** Writes the pictures a person set, whole and in order: now when the store has them all, else at the picture runner's next turn. @return bool written now */
	private static function set_pictures( int $id, array $set, string $url, string $how ): bool {
		Pictures::pick( $id, $set, $url, in_array( $how, PictureSet::HOWS, true ) ? $how : 'keep' );
		$now = Pictures::write_picked( $id );
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', 'vendor_pictures.ext_set', [ 'object_type' => 'product', 'object_id' => (string) $id, 'details' => [ 'pictures' => count( $set ), 'how' => $how ] ] );
		}
		return $now;
	}

	/** The parts a person ticked to commit (protocol 7); empty: every part. @return string[] */
	private static function only( \WP_REST_Request $r ): array {
		return array_values( array_intersect( array_map( 'sanitize_key', (array) $r->get_param( 'only' ) ), self::ROW_PART ) );
	}

	/** Write to this product, checked only: what would be written, and every refusal a write would give. */
	private static function write_dry( \WP_REST_Request $r, string $url, int $id, string $host, string $html, int $set ): \WP_REST_Response { // $set: how many pictures it would leave the product with (0: pictures not set here)
		$bad = $html !== '' ? self::bad_html( $html ) : '';
		if ( $bad !== '' ) {
			return new \WP_REST_Response( [ 'message' => $bad ], 400 );
		}
		$plan   = ProductPreview::plan( $host, $id, true );
		$parts  = $plan ? array_keys( ProductPreview::writes( $plan ) ) : [];
		$only   = self::only( $r );
		if ( $only || $set ) {
			$parts = array_values( array_intersect( $parts, $only ) );
		}
		sort( $parts );
		$expect = array_map( 'sanitize_key', (array) $r->get_param( 'expect' ) );
		sort( $expect );
		$why = ! $plan ? 'This page isn’t the product’s verified vendor URL.' : ( $plan['skip'] !== '' ? ( self::SKIPS[ $plan['skip'] ] ?? 'Product Data leaves this product alone.' ) : ( ! $parts && ! $set ? 'Nothing to write.' : ( $parts !== $expect ? 'What would be written changed since the panel showed it.' : '' ) ) );
		if ( $why !== '' ) {
			return new \WP_REST_Response( [ 'message' => $why ], 409 );
		}
		if ( $set ) {
			$parts[] = 'pictures';
		}
		return rest_ensure_response( [ 'dry' => true, 'message' => 'Checked, nothing written: it would store this page and write ' . implode( ', ', $parts ) . ( $set ? sprintf( ' (its %d pictures as set here)', $set ) : '' ) . '.', 'would_write' => $parts, 'panel' => self::panel( $url, $id, self::client( $r ) ) ] );
	}

	/**
	 * POST /ext/undo {url, product, what}: put back the last write (ProductPreview::undo_write()), the picture run that
	 * added the pictures picked here (Pictures::revert()), or the videos added here (only those still there).
	 */
	public static function undo( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$ctx = self::product_page( $r, true );
		if ( is_wp_error( $ctx ) ) {
			return new \WP_REST_Response( [ 'message' => $ctx->get_error_message() ], 400 );
		}
		[ $url, $id ] = $ctx;
		$what = sanitize_key( (string) $r->get_param( 'what' ) );
		if ( $what === 'write' ) {
			$res  = ProductPreview::undo_write( $id );
			$ok   = $res['state'] !== 'error';
			$said = $ok ? 'Put back: ' . ( $res['undone'] ? implode( ', ', $res['undone'] ) : 'nothing' ) . ( $res['kept'] ? '. Kept, because they were changed since: ' . implode( ', ', $res['kept'] ) : '' ) . '.' : (string) $res['note'];
		} elseif ( $what === 'pictures' ) {
			$res  = Pictures::revert( $id );
			$ok   = $res['result'] !== 'error';
			$said = $ok ? ( $res['result'] === 'queued' ? 'The picture runner puts the pictures back next.' : 'The pictures are back as they were.' ) : (string) ( $res['message'] ?? 'The pictures couldn’t be put back.' );
			if ( $ok ) {
				delete_post_meta( $id, Pictures::PICKED_META );
				PictureSet::decide( $id, 'keep' ); // its own are wanted: the page's aren't offered as a change again
			}
		} elseif ( $what === 'videos' ) {
			$n    = self::undo_videos( $id );
			$ok   = true;
			$said = sprintf( '%d video(s) taken off.', $n );
		} elseif ( $what === 'audio' ) {
			$n    = self::undo_audio( $id );
			$ok   = true;
			$said = sprintf( '%d audio demo(s) taken off.', $n );
		} elseif ( str_starts_with( $what, 'backup-' ) ) {
			$ok   = BackupSource::undo( $id, substr( $what, 7 ) );
			$said = $ok ? 'Put back as it was.' : 'It changed since, so what changed was kept.';
		} elseif ( $what === 'disclaimer' ) {
			$rec  = get_post_meta( $id, self::DISCLAIMER_META, true );
			$same = is_array( $rec ) && (string) \MMI_Product_Content_Registry::canonical_value( $id, 'disclaimer' ) === (string) $rec['now'];
			if ( $same ) {
				\MMI_Product_Content_Registry::store( $id, 'disclaimer', (string) $rec['was'], 'product-extension' );
			}
			delete_post_meta( $id, self::DISCLAIMER_META );
			$ok   = $same;
			$said = $same ? 'The disclaimer is back as it was.' : 'The disclaimer changed since, so it was kept.';
		} elseif ( $what === 'vetoes' ) {
			$rec = get_post_meta( $id, self::VETOES_META, true );
			$n   = 0;
			foreach ( (array) ( is_array( $rec ) ? ( $rec['rules'] ?? [] ) : [] ) as $rule ) {
				$n += PictureChoices::remove( (int) $rule ) ? 1 : 0;
			}
			delete_post_meta( $id, self::VETOES_META );
			$ok   = true;
			$said = sprintf( '%d picture(s) can be added again.', $n );
		} elseif ( $what === 'link' ) {
			$ok   = self::undo_link( $id );
			$said = $ok ? 'The product has its earlier page again.' : 'There is no link to undo, or the product’s page changed since.';
		} else {
			return new \WP_REST_Response( [ 'message' => 'Nothing to undo.' ], 400 );
		}
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', 'vendor_maps.ext_undo', [ 'object_type' => 'product', 'object_id' => (string) $id, 'details' => [ 'what' => $what, 'ok' => $ok ] ] );
		}
		return new \WP_REST_Response( [ 'message' => $said, 'panel' => self::panel( $url, $id, self::client( $r ) ) ], $ok ? 200 : 400 );
	}

	/**
	 * POST /ext/pictures {url, product, pictures[], videos[], audio[], html}: pictures, videos and audio demos a person
	 * picked on the product's page go straight to the product (owner 2026-11-01). Pictures: Pictures::pick(), the
	 * runner's normal merge (added; no duplicates; vetoes apply), or with how replace they are the product's whole set, the
	 * ones it keeps among them as "att:ID" (PictureSet). op how {how}: only keeps how the product follows its page. Videos: YouTube videos the product
	 * doesn't have are added. Audio: SoundCloud tracks and sets, and the maker's files, it doesn't have, `audio_names` their words on the page (add_audio()).
	 */
	public static function pictures( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$ctx = self::product_page( $r, true );
		if ( is_wp_error( $ctx ) ) {
			return new \WP_REST_Response( [ 'message' => $ctx->get_error_message() ], 400 );
		}
		[ $url, $id ] = $ctx;
		$host = VendorMaps::host( $url );
		if ( (string) $r->get_param( 'op' ) === 'check' ) {
			return rest_ensure_response( self::pictures_check( $id, $host, (array) $r->get_param( 'pictures' ) ) + self::picture_owners( $url, (array) $r->get_param( 'pictures' ) ) + [ 'layout' => self::picture_layout( $host, $url ), 'now' => PictureSet::own( Pictures::current( $id ) ) ] );
		}
		if ( (string) $r->get_param( 'op' ) === 'how' ) {
			$r->get_param( 'dry' ) || PictureSet::decide( $id, sanitize_key( (string) $r->get_param( 'how' ) ) );
			return rest_ensure_response( [ 'how' => PictureSet::how( $id ) ] );
		}
		$away = ! in_array( $id, array_merge( [], ...array_values( LiveMapper::same_page( $url ) ) ), true ); // product_page() let it through: a shop's page, or another page of its maker's site
		if ( ! $away && ProductPreview::skip( $id ) !== '' ) {
			return new \WP_REST_Response( [ 'message' => self::SKIPS[ ProductPreview::skip( $id ) ] ?? 'Product Data leaves this product alone.' ], 409 );
		}
		if ( (string) $r->get_param( 'op' ) === 'detail' ) { // the larger copies of pictures it has (PictureDetail): nothing it shows changes
			$n = $r->get_param( 'dry' ) ? count( PictureDetail::lacking( Pictures::current( $id ) ) ) : PictureDetail::request( $id );
			if ( $n && ! $r->get_param( 'dry' ) && class_exists( 'MMI_Audit_Log' ) ) {
				\MMI_Audit_Log::record( 'mmi-admin', 'vendor_pictures.ext_detail', [ 'object_type' => 'product', 'object_id' => (string) $id, 'details' => [ 'pictures' => $n ] ] );
			}
			$drill = sanitize_text_field( (string) $r->get_param( 'drill' ) );
			return rest_ensure_response( [ 'dry' => (bool) $r->get_param( 'dry' ), 'message' => $n ? sprintf( $r->get_param( 'dry' ) ? 'Checked, nothing downloaded: %d larger copies would be asked for.' : 'Getting %d larger copies from the maker, in the background.', $n ) : 'Its pictures have all the detail the maker gives.', 'panel' => self::panel( $url, $drill !== '' ? 0 : $id, self::client( $r ) + [ 'drill' => $drill ] ) ] );
		}
		if ( (string) $r->get_param( 'op' ) === 'audio' ) { // what SoundCloud says of what the page plays or a person pasted: nothing is written
			return rest_ensure_response( AudioFind::look( (array) $r->get_param( 'audio' ), array_keys( self::audio_had( $id ) ) ) );
		}
		$whole = (string) $r->get_param( 'how' ) === 'replace';
		$pics  = self::picked_urls( (array) $r->get_param( 'pictures' ) );
		if ( $whole && $pics ) { // kept ones alone change nothing here
			$pics = self::pictures_moved( $r, $id ) ?? PictureSet::asked( (array) $r->get_param( 'pictures' ), Pictures::current( $id ) );
			if ( is_wp_error( $pics ) ) {
				return new \WP_REST_Response( [ 'message' => $pics->get_error_message(), 'moved' => $pics->get_error_code() === 'mmpt_picture_moved' ], 409 );
			}
		}
		$vids = (array) $r->get_param( 'videos' );
		$shop  = self::is_backup( $url ); // a shop's own files are its own: only what plays from SoundCloud is taken there
		$auds  = array_values( array_filter( array_map( static fn( $u ) => SoundCloud::url( (string) $u ) ?: ( $shop ? '' : AudioFile::url( (string) $u ) ), (array) $r->get_param( 'audio' ) ) ) );
		$names = array_map( 'strval', array_filter( (array) $r->get_param( 'audio_names' ), 'is_scalar' ) );
		$also = self::also_for( $url, $id, (array) $r->get_param( 'also' ) );
		if ( is_wp_error( $also ) ) {
			return new \WP_REST_Response( [ 'message' => $also->get_error_message() ], 400 );
		}
		if ( ! $pics && ! $vids && ! $auds && ! $also ) {
			return new \WP_REST_Response( [ 'message' => 'Pick at least one picture, video or audio demo first.' ], 400 );
		}
		$html = (string) $r->get_param( 'html' );
		if ( $r->get_param( 'dry' ) ) {
			$have = class_exists( '\MMI_Product_Content_Registry' ) ? array_map( [ '\MMI_Product_Content_Registry', 'youtube_id' ], (array) \MMI_Product_Content_Registry::canonical_value( $id, 'videos' ) ) : [];
			$new  = array_diff( array_filter( array_map( static fn( $u ) => class_exists( '\MMI_Product_Content_Registry' ) ? \MMI_Product_Content_Registry::youtube_id( (string) $u ) : '', $vids ) ), $have );
			$aud = count( self::new_audio( $id, $auds, $names ) );
			return rest_ensure_response( [ 'dry' => true, 'message' => sprintf( 'Checked, nothing sent: %d picture(s) would ' . ( $whole && $pics ? 'replace what the product has' : 'go to the picture runner' ) . ', %d video(s) and %d audio demo(s) would be added.', count( $pics ) + array_sum( array_map( 'count', $also ) ), count( array_unique( $new ) ), $aud ), 'panel' => self::panel( $url, $id, self::client( $r ) ) ] );
		}
		if ( ! $away && $html !== '' && self::bad_html( $html ) === '' ) { // a backup source's page is never kept: no reader may take it for the maker's
			self::store( $url, $html ); // the page as drawn, for the readers (the keep-better-copy rule decides)
		}
		$said = [];
		if ( $pics ) {
			if ( $whole ) {
				$said[] = self::set_pictures( $id, $pics, $url, 'keep' ) ? 'The product has the pictures you set.' : sprintf( 'These %d picture(s) replace what the product has at the picture runner’s next turn.', count( $pics ) );
			} else {
				$res    = Pictures::pick( $id, $pics, $url );
				$said[] = sprintf( '%d picture(s) sent to the picture runner: it adds the ones the product doesn’t have.', count( $res['urls'] ) );
			}
		}
		foreach ( $also as $other => $urls ) {
			$res    = Pictures::pick( (int) $other, $urls, $url, $whole ? 'keep' : '' );
			$said[] = sprintf( $whole ? '%d picture(s) replace those of %s.' : '%d picture(s) sent for %s.', count( $res['urls'] ), html_entity_decode( get_the_title( (int) $other ), ENT_QUOTES, 'UTF-8' ) );
		}
		if ( $vids ) {
			$added  = self::add_videos( $id, $vids );
			$said[] = $added ? sprintf( '%d video(s) added.', $added ) : 'The product has those videos already.';
		}
		if ( $auds ) {
			$added  = self::add_audio( $id, $auds, $names );
			$said[] = $added ? sprintf( '%d audio demo(s) added.', $added ) : 'The product has those audio demos already.';
		}
		if ( $away && $pics && ! self::is_backup( $url ) ) { // another page of its maker's site: where its pictures are, offered first next time (owner 2026-12-18); $also products' own page is this one (also_for()), never kept as elsewhere
			PictureSources::remember( $id, $url );
		}
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', 'vendor_pictures.ext_pick', [ 'object_type' => 'product', 'object_id' => (string) $id, 'details' => [ 'host' => $host, 'pictures' => count( $pics ), 'videos' => count( $vids ), 'audio' => count( $auds ), 'replace' => $whole, 'also' => array_map( 'count', $also ) ] ] );
		}
		Module::info( 'Pictures picked in the Chrome extension', [ 'product_id' => $id, 'host' => $host, 'pictures' => count( $pics ), 'videos' => count( $vids ), 'audio' => count( $auds ) ] );
		return rest_ensure_response( [ 'message' => implode( ' ', $said ), 'panel' => self::panel( $url, $id, self::client( $r ) ) ] );
	}

	/* ── Moving through a site (protocol 3) ─────────────────────────────── */

	/**
	 * POST /ext/veto {url, product, picture}: a picture this page offers never goes on the product (a product veto,
	 * PictureChoices; the merge, the preview and the runner all leave it out). Kept for Undo.
	 */
	public static function veto( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$ctx = self::product_page( $r, true );
		if ( is_wp_error( $ctx ) ) {
			return new \WP_REST_Response( [ 'message' => $ctx->get_error_message() ], 400 );
		}
		[ $url, $id, $host ] = $ctx;
		$pic = esc_url_raw( trim( (string) $r->get_param( 'picture' ) ), [ 'http', 'https' ] );
		if ( $pic === '' ) {
			return new \WP_REST_Response( [ 'message' => 'No picture named.' ], 400 );
		}
		if ( $r->get_param( 'dry' ) ) {
			return rest_ensure_response( [ 'dry' => true, 'message' => 'Checked, nothing changed: that picture would stay off this product.' ] );
		}
		$res = PictureChoices::add( 'veto', $id, $host, 0, $pic );
		if ( is_wp_error( $res ) ) {
			return new \WP_REST_Response( [ 'message' => $res->get_error_message() ], 400 );
		}
		$rec            = get_post_meta( $id, self::VETOES_META, true );
		$rec            = is_array( $rec ) ? $rec : [ 'rules' => [] ];
		$rec['rules'][] = (int) $res['id'];
		$rec['at']      = current_time( 'mysql', true );
		update_post_meta( $id, self::VETOES_META, $rec );
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', 'vendor_pictures.ext_veto', [ 'object_type' => 'product', 'object_id' => (string) $id, 'details' => [ 'host' => $host, 'rule' => (int) $res['id'] ] ] );
		}
		return rest_ensure_response( [ 'message' => 'That picture won’t be added to this product.', 'panel' => self::panel( $url, $id, self::client( $r ) ) ] );
	}

	/** Vetoes lifted another way (a set made by hand that names their pictures): the panel's Allow-again line stops counting them. @param int[] $rules */
	public static function forget_vetoes( int $id, array $rules ): void {
		$rec = get_post_meta( $id, self::VETOES_META, true );
		if ( ! $rules || ! is_array( $rec ) ) {
			return;
		}
		$left = array_values( array_diff( array_map( 'intval', (array) ( $rec['rules'] ?? [] ) ), $rules ) );
		$left ? update_post_meta( $id, self::VETOES_META, [ 'rules' => $left ] + $rec ) : delete_post_meta( $id, self::VETOES_META );
	}

	/** POST /ext/products {url, q}: products of the brands this site is a maker site of, to link this page to. */
	public static function products( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$url = self::page_url( (string) $r->get_param( 'url' ) );
		if ( is_wp_error( $url ) ) {
			return new \WP_REST_Response( [ 'message' => $url->get_error_message() ], 400 );
		}
		$terms = self::brand_terms( VendorMaps::host( $url ) );
		$any   = ! $terms && self::is_backup( $url ); // a backup source: any product, to work on there
		if ( ! $terms && ! $any ) {
			return new \WP_REST_Response( [ 'message' => 'No brand lists this site as its own. Set it under Brand website in this panel first, or on the brand’s Sites tab in the Product Workbench’s Makers.' ], 400 );
		}
		$q = trim( sanitize_text_field( (string) $r->get_param( 'q' ) ) );
		if ( mb_strlen( $q ) < 2 ) {
			return rest_ensure_response( [ 'rows' => [] ] );
		}
		global $wpdb;
		$num  = (int) ltrim( $q, '#' );
		$like = '%' . $wpdb->esc_like( $q ) . '%';
		$ids  = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
				 LEFT JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_brand'
				 LEFT JOIN {$wpdb->postmeta} sku ON sku.post_id = p.ID AND sku.meta_key = '_sku'
				 WHERE p.post_type = 'product' AND p.post_status IN ('publish','draft','pending','private')
				   AND " . ( $any ? '1 = 1' : 'tt.term_id IN (' . implode( ',', array_map( 'intval', $terms ) ) . ')' ) . '
				   AND ( p.ID = %d OR p.post_title LIKE %s OR sku.meta_value = %s )
				 ORDER BY p.ID = %d DESC, p.post_status = \'publish\' DESC, p.post_title
				 LIMIT %d',
				$num,
				$like,
				$q,
				$num,
				self::SEARCH_MAX
			)
		);
		$here = array_merge( [], ...array_values( LiveMapper::same_page( $url ) ) );
		$rows = [];
		foreach ( array_map( 'intval', $ids ) as $id ) {
			$cur  = (string) get_post_meta( $id, 'vendor_product_url', true );
			$ok   = UrlFinder::is_verified( get_post_meta( $id, 'vendor_product_url_verified', true ) );
			// audit-ok: loop is <= SEARCH_MAX hits; haystack is the few products using this one page
			$same = in_array( $id, $here, true );
			$row  = [
				'label' => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
				'value' => '#' . $id . ( get_post_status( $id ) !== 'publish' ? ' · ' . get_post_status( $id ) : '' ) . ' · ' . ( $same ? 'already uses this page' : ( $cur !== '' ? ( $ok ? 'its page: ' : 'unverified page: ' ) . self::short_url( $cur ) : 'no vendor URL' ) ),
				'state' => $same ? 'ok' : ( $cur !== '' && $ok ? 'warn' : 'missing' ),
			];
			$row['stock'] = self::stock_of( $id, array_map( 'intval', $ids ) );
			if ( $any ) {
				$rows[] = [ 'value' => '#' . $id . ( get_post_status( $id ) !== 'publish' ? ' · ' . get_post_status( $id ) : '' ), 'state' => '', 'action' => [ 'kind' => 'focus', 'product' => $id ] ] + $row;
				continue;
			}
			$rows[] = $same ? $row : $row + [ 'action' => [ 'kind' => 'link', 'product' => $id ] ] + ( self::fresh( self::client( $r ) ) && self::side_product( $url, $id ) ? [ 'also' => [ 'label' => 'Pick its pictures here', 'action' => self::side_pick( $id ) ] ] : [] );
		}
		return rest_ensure_response( [ 'rows' => $rows ] );
	}

	/** The most products one Link links to this page at once. */
	const LINK_MANY = 50;

	/**
	 * POST /ext/link {url, product, confirm, html, dry}: this page becomes the product's vendor URL, decided by a
	 * person (UrlQueue::set_one(), the Product pages Save). A verified page that isn't this one is replaced only with
	 * confirm (the panel's second click). The page as drawn is stored for it and the product is read from it.
	 * {products: [ids]} in place of product (owner 2026-12-14: several products may have only one page, one maker's
	 * home page for all its editions): each becomes this page's, one stored copy and one audit event for all; a product
	 * whose verified page is another is left as it is and named.
	 */
	public static function link( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$url = self::page_url( (string) $r->get_param( 'url' ) );
		if ( is_wp_error( $url ) ) {
			return new \WP_REST_Response( [ 'message' => $url->get_error_message() ], 400 );
		}
		$many  = array_slice( array_values( array_unique( array_filter( array_map( 'intval', (array) $r->get_param( 'products' ) ) ) ) ), 0, self::LINK_MANY );
		$id    = $many ? 0 : (int) $r->get_param( 'product' );
		$terms = self::brand_terms( VendorMaps::host( $url ) );
		$mine  = static fn( int $p ) => $terms && get_post_type( $p ) === 'product' && array_intersect( $terms, array_map( 'intval', (array) wp_get_post_terms( $p, 'product_brand', [ 'fields' => 'ids' ] ) ) );
		if ( $many ) {
			_prime_post_caches( $many, false, true ); // one query each for the posts, their meta and their brands, not one per product in $mine
			update_object_term_cache( $many, 'product' );
			return self::link_many( $r, $url, array_values( array_filter( $many, $mine ) ) );
		}
		if ( ! $mine( $id ) ) {
			return new \WP_REST_Response( [ 'message' => 'That product isn’t one of this site’s brands.' ], 400 );
		}
		$was = (string) get_post_meta( $id, 'vendor_product_url', true );
		$ver = (string) get_post_meta( $id, 'vendor_product_url_verified', true );
		if ( $was !== '' && UrlFinder::same_url( $was, $url ) && UrlFinder::is_verified( $ver ) ) {
			return new \WP_REST_Response( [ 'message' => 'This page is already its verified vendor URL.', 'panel' => self::panel( $url, $id, self::client( $r ) ) ], 200 );
		}
		if ( $was !== '' && UrlFinder::is_verified( $ver ) && ! $r->get_param( 'confirm' ) ) {
			return new \WP_REST_Response( [ 'confirm' => sprintf( '%s already has a verified page: %s. Replace it with this page?', html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ), self::short_url( $was ) ), 'label' => 'Replace its page with this one' ], 409 );
		}
		$html = (string) $r->get_param( 'html' );
		$bad  = $html !== '' ? self::bad_html( $html ) : '';
		if ( $bad !== '' ) {
			return new \WP_REST_Response( [ 'message' => $bad ], 400 );
		}
		if ( $r->get_param( 'dry' ) ) {
			return rest_ensure_response( [ 'dry' => true, 'message' => 'Checked, nothing changed: this page would become the vendor URL of #' . $id . ( $was !== '' ? ' in place of ' . self::short_url( $was ) : '' ) . '.' ] );
		}
		$err = self::link_one( $id, $url );
		if ( $err !== '' ) {
			return new \WP_REST_Response( [ 'message' => $err ], 400 );
		}
		if ( $html !== '' ) {
			self::store( $url, $html ); // under its own address and the product's, now that it names this page
		}
		if ( class_exists( 'MMI_Audit_Log' ) ) { // nothing is written to the product here: its rows say what the page gives, and the review commits it
			\MMI_Audit_Log::record( 'mmi-admin', 'vendor_url.set', [ 'object_type' => 'product', 'object_id' => $id, 'details' => [ 'host' => VendorMaps::host( $url ), 'was' => $was, 'via' => 'extension' ] ] );
		}
		return rest_ensure_response( [ 'message' => 'Linked: this page is the product’s vendor URL now. Nothing is written to it until you commit.', 'panel' => self::panel( $url, $id, self::client( $r ) ) ] );
	}

	/** Make $url product $id's vendor URL, with what it had kept for the panel's Undo. '' when done, else why not. */
	private static function link_one( int $id, string $url ): string {
		$was = (string) get_post_meta( $id, 'vendor_product_url', true );
		$ver = (string) get_post_meta( $id, 'vendor_product_url_verified', true );
		$err = UrlQueue::set_one( $id, $url );
		if ( $err === '' ) {
			update_post_meta( $id, self::LINK_META, [ 'url' => (string) get_post_meta( $id, 'vendor_product_url', true ), 'was' => $was, 'was_verified' => $ver, 'at' => current_time( 'mysql', true ) ] );
		}
		return $err;
	}

	/**
	 * link() for several products ($ids: the site's brands' only): each becomes this page's, but a product whose
	 * verified page is another keeps it (replacing one is a decision of its own, the single Link's second click).
	 * @param int[] $ids
	 */
	private static function link_many( \WP_REST_Request $r, string $url, array $ids ): \WP_REST_Response {
		if ( ! $ids ) {
			return new \WP_REST_Response( [ 'message' => 'None of those products is one of this site’s brands.' ], 400 );
		}
		$html = (string) $r->get_param( 'html' );
		$bad  = $html !== '' ? self::bad_html( $html ) : '';
		if ( $bad !== '' ) {
			return new \WP_REST_Response( [ 'message' => $bad ], 400 );
		}
		$todo = [];
		$kept = [];
		foreach ( $ids as $id ) {
			$was  = (string) get_post_meta( $id, 'vendor_product_url', true );
			$ver  = UrlFinder::is_verified( get_post_meta( $id, 'vendor_product_url_verified', true ) );
			$same = $was !== '' && UrlFinder::same_url( $was, $url );
			if ( $was !== '' && ! $same && $ver ) {
				$kept[] = html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' );
			} elseif ( ! ( $same && $ver ) ) { // already its verified page: nothing to do
				$todo[] = $id;
			}
		}
		$left = $kept ? sprintf( ' %s kept the verified page it has: Link each on its own to replace it.', implode( ', ', $kept ) ) : '';
		if ( $r->get_param( 'dry' ) ) {
			return rest_ensure_response( [ 'dry' => true, 'message' => sprintf( 'Checked, nothing changed: this page would become the vendor URL of %d products.', count( $todo ) ) . $left ] );
		}
		$done   = [];
		$errors = [];
		foreach ( $todo as $id ) {
			$err = self::link_one( $id, $url );
			if ( $err === '' ) {
				$done[] = $id;
			} else {
				$errors[] = $err;
			}
		}
		if ( $done && $html !== '' ) {
			self::store( $url, $html );
		}
		if ( $done && class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', 'vendor_url.set', [ 'object_type' => 'product', 'details' => [ 'host' => VendorMaps::host( $url ), 'count' => count( $done ), 'ids' => $done, 'via' => 'extension' ] ] );
		}
		$said = $done ? sprintf( 'Linked %d products: this page is their vendor URL now. Each takes its own block of it and the parts they share; nothing is written to them until you commit.', count( $done ) ) : 'Nothing linked.';
		$out  = [ 'message' => $said . $left . ( $errors ? ' ' . implode( ' ', array_unique( $errors ) ) : '' ), 'panel' => self::panel( $url, 0, self::client( $r ) ) ];
		return $done ? rest_ensure_response( $out ) : new \WP_REST_Response( $out, 400 );
	}

	/**
	 * POST /ext/site {url, op: start, product, dry} (protocol 8): start the site's map from our products' stored pages
	 * (VendorMaps::draft() in the map runner, as Product Data's Site maps does), which groups the pages into layouts.
	 * A site with a map has its pages grouped again. Answers with the panel, its site section showing the progress.
	 */
	public static function site( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$url = self::page_url( (string) $r->get_param( 'url' ) );
		if ( is_wp_error( $url ) ) {
			return new \WP_REST_Response( [ 'message' => $url->get_error_message() ], 400 );
		}
		$host = VendorMaps::host( $url );
		$map  = VendorMaps::get( $host );
		if ( ! $map && ! self::brands_for( $host ) ) {
			return new \WP_REST_Response( [ 'message' => 'No brand lists this site as its own. Set it under Brand website in this panel first, or on the brand’s Sites tab in the Product Workbench’s Makers.' ], 404 );
		}
		if ( sanitize_key( (string) $r->get_param( 'op' ) ) !== 'start' ) {
			return new \WP_REST_Response( [ 'message' => 'Unknown site action.' ], 400 );
		}
		$panel = static fn() => self::panel( $url, (int) $r->get_param( 'product' ), self::client( $r ) + [ 'site' => true ] );
		if ( ! $map && ! array_filter( VendorMaps::pages( $host ), static fn( $p ) => ( $p['status'] ?? '' ) === 'ok' ) ) {
			return new \WP_REST_Response( [ 'message' => 'None of our products’ pages on this site is stored yet, so there is nothing to start its map from.', 'panel' => $panel() ], 409 );
		}
		if ( ! empty( $r->get_param( 'dry' ) ) ) { // the browser check: nothing queued
			return rest_ensure_response( [ 'message' => $map ? 'Checked: its pages would be grouped again.' : 'Checked: its map would be started.', 'dry' => true, 'panel' => $panel() ] );
		}
		if ( ! $map ) {
			VendorMaps::queue( 'draft', $host );
		}
		VendorMaps::queue( 'refresh', $host ); // after the draft: a draft that maps nothing leaves the pages ungrouped
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', $map ? 'extension.site_regroup' : 'extension.site_map_start', [ 'object_type' => 'vendor_site', 'object_id' => $host ] );
		}
		return rest_ensure_response( [ 'message' => $map ? 'Grouping its pages again. The layouts show here when it’s done.' : 'Starting this site’s map. Its layouts show here when it’s done, usually within a few minutes.', 'panel' => $panel() ] );
	}

	/**
	 * POST /ext/next {url, product}: the site's next product, after this one, whose page has work in it (WORK_CELLS:
	 * something to write, or something the page shows that nothing reads). Its page opens in the same tab.
	 */
	public static function next( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$url = self::page_url( (string) $r->get_param( 'url' ) );
		if ( is_wp_error( $url ) ) {
			return new \WP_REST_Response( [ 'message' => $url->get_error_message() ], 400 );
		}
		$host = VendorMaps::host( $url );
		$m    = SiteGaps::matrix( $host, false );
		if ( ! $m ) {
			return new \WP_REST_Response( [ 'message' => 'This site has no products with a verified page on it yet.' ], 404 );
		}
		$after = (int) $r->get_param( 'product' ) ?: max( [ 0, ...array_merge( [], ...array_values( LiveMapper::same_page( $url ) ) ) ] );
		$work  = [];
		foreach ( $m['rows'] as $row ) {
			if ( UrlFinder::same_url( (string) $row['url'], $url ) || ( $row['status'] ?? '' ) !== 'ok' ) {
				continue;
			}
			$what = [];
			foreach ( self::WORK_FIELDS as $f ) {
				$c = (string) ( $row['cells'][ $f ][0] ?? '' );
				if ( isset( self::WORK_CELLS[ $c ] ) ) {
					$what[] = SiteGaps::LABELS[ $f ] . ' ' . self::WORK_CELLS[ $c ];
				}
			}
			if ( $what ) {
				$work[ (int) $row['id'] ] = [ 'url' => (string) $row['url'], 'product' => (int) $row['id'], 'title' => html_entity_decode( (string) $row['title'], ENT_QUOTES, 'UTF-8' ), 'what' => $what ];
			}
		}
		$unread = self::unread_pages( $m );
		if ( ! $work ) {
			return new \WP_REST_Response( [ 'message' => $unread !== '' ? $unread : 'No other product on this site has work on its page.' ], 404 );
		}
		ksort( $work );
		$later = array_filter( $work, static fn( $k ) => $k > $after, ARRAY_FILTER_USE_KEY );
		$pick  = $later ? reset( $later ) : reset( $work ); // past the last one: from the start
		return rest_ensure_response( $pick + [ 'left' => count( $work ), 'message' => sprintf( 'Next: %s (%s). %d product(s) on this site have work on their page.', $pick['title'], implode( ', ', $pick['what'] ), count( $work ) ) . ( $unread !== '' ? ' ' . $unread : '' ) ] );
	}

	/**
	 * POST /ext/send {url, op, …}: Send this site from this tab (send.js), on
	 * Capture's routes. op site: what the site still needs from the browser (Capture::site()); list {urls}: its
	 * sitemap's pages; page {page, html | gone}: one page as the browser fetched it (Capture::store()); queue {ids,
	 * mode}: its products read again (scrape) or by the server (read). Only this tab's own site.
	 */
	public static function send( \WP_REST_Request $r ) {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$url = self::page_url( (string) $r->get_param( 'url' ) );
		if ( is_wp_error( $url ) ) {
			return new \WP_REST_Response( [ 'message' => $url->get_error_message() ], 400 );
		}
		$host = BrandSites::host( $url );
		$op   = sanitize_key( (string) $r->get_param( 'op' ) );
		if ( $r->get_param( 'dry' ) && $op !== 'site' ) {
			$html = (string) $r->get_param( 'html' );
			$page = esc_url_raw( (string) $r->get_param( 'page' ), [ 'http', 'https' ] );
			if ( $op === 'page' && ( BrandSites::host( $page ) !== $host || ( ! (int) $r->get_param( 'gone' ) && self::bad_html( $html ) !== '' ) ) ) {
				return new \WP_REST_Response( [ 'message' => BrandSites::host( $page ) !== $host ? 'Only this site’s own pages are sent.' : self::bad_html( $html ) ], 400 );
			}
			return rest_ensure_response( [ 'dry' => true, 'op' => $op, 'kept' => count( (array) $r->get_param( 'urls' ) ), 'n' => count( (array) $r->get_param( 'ids' ) ) ] );
		}
		if ( $op === 'site' ) {
			$q = new \WP_REST_Request( 'GET', '/' . Rest::NS . '/capture/site' );
			$q->set_param( 'host', $host );
			return Capture::site( $q );
		}
		if ( $op === 'list' ) {
			$q = new \WP_REST_Request( 'POST', '/' . Rest::NS . '/capture/list' );
			$q->set_param( 'host', $host );
			$q->set_param( 'urls', (array) $r->get_param( 'urls' ) );
			return Capture::list_post( $q );
		}
		if ( $op === 'page' ) {
			$page = esc_url_raw( (string) $r->get_param( 'page' ), [ 'http', 'https' ] );
			if ( BrandSites::host( $page ) !== $host ) {
				return new \WP_REST_Response( [ 'message' => 'Only this site’s own pages are sent.' ], 400 );
			}
			$q = new \WP_REST_Request( 'POST', '/' . Rest::NS . '/capture' );
			$q->set_param( 'url', $page );
			$q->set_param( 'html', (string) $r->get_param( 'html' ) );
			$q->set_param( 'gone', (int) $r->get_param( 'gone' ) );
			return Capture::store( $q );
		}
		if ( $op === 'queue' ) {
			$ids = array_values( array_filter( array_map( 'intval', (array) $r->get_param( 'ids' ) ), static fn( $id ) => BrandSites::host( (string) get_post_meta( $id, 'vendor_product_url', true ) ) === $host ) );
			if ( ! $ids ) {
				return new \WP_REST_Response( [ 'message' => 'Nothing to queue.' ], 400 );
			}
			$q = new \WP_REST_Request( 'POST', '/' . Rest::NS . '/pages/queue' );
			$q->set_param( 'ids', $ids );
			$q->set_param( 'mode', (string) $r->get_param( 'mode' ) === 'read' ? 'read' : 'scrape' );
			return PageReview::queue( $q );
		}
		return new \WP_REST_Response( [ 'message' => 'Unknown send request.' ], 400 );
	}

	/**
	 * POST /ext/assign {url, op, links, products, items, fresh, dry}: the site's products and their pages (PageAssign, the
	 * panel's Products and pages sheet; owner 2026-12-25). list: both, or `pending` while the site's own list is read
	 * (fresh: read again). match {products}: the page that names each best. save {items: [{id, url}]}: each page becomes
	 * its product's, decided by a person, and is read at once; one on no maker's site is kept as its page elsewhere
	 * (BackupSource). forget {products}: those have none any more. state {products}: how those reads are getting on. undo
	 * {products}: the pages they had before. `links`: the addresses the open page links to.
	 */
	public static function assign( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$url = self::page_url( (string) $r->get_param( 'url' ) );
		if ( is_wp_error( $url ) ) {
			return new \WP_REST_Response( [ 'message' => $url->get_error_message() ], 400 );
		}
		$host  = VendorMaps::host( $url );
		$terms = self::brand_terms( $host );
		if ( ! $terms ) {
			return new \WP_REST_Response( [ 'message' => 'No brand lists this site as its own. Set it under Brand website in this panel first.' ], 404 );
		}
		$links = array_map( 'strval', array_filter( (array) $r->get_param( 'links' ), 'is_string' ) );
		$ids   = PageAssign::of_brands( (array) $r->get_param( 'products' ), $terms );
		switch ( sanitize_key( (string) $r->get_param( 'op' ) ) ) {
			case 'list':
				if ( $r->get_param( 'fresh' ) && ! $r->get_param( 'dry' ) ) {
					VendorCatalog::forget( $host );
				}
				return rest_ensure_response( PageAssign::listing( $host, $terms, $links ) );
			case 'match':
				return rest_ensure_response( [ 'matches' => (object) PageAssign::matches( $host, $terms, $links, $ids ) ] );
			case 'state':
				return rest_ensure_response( [ 'reads' => (object) PageRead::progress( $ids ), 'busy' => PageStore::server_busy() ] );
			case 'forget':
				if ( ! $r->get_param( 'dry' ) ) {
					array_map( [ BackupSource::class, 'forget' ], $ids );
				}
				return rest_ensure_response( [ 'dry' => (bool) $r->get_param( 'dry' ), 'done' => $ids ] );
			case 'undo':
				$done = $r->get_param( 'dry' ) ? $ids : array_values( array_filter( $ids, [ __CLASS__, 'undo_link' ] ) );
				return $done
					? rest_ensure_response( [ 'done' => $done, 'message' => sprintf( '%s: the page from before is back.', self::counted( count( $done ), 'product', 'products' ) ) ] )
					: new \WP_REST_Response( [ 'message' => 'There is nothing to put back: those pages changed since.' ], 409 );
			case 'save':
				return self::assign_save( $r, $host, $terms );
		}
		return new \WP_REST_Response( [ 'message' => 'Unknown request.' ], 400 );
	}

	/**
	 * assign()'s save. A maker page must be on one of the product's own brand's sites, as everywhere one is set (mapping_set());
	 * a page of no maker's site is kept as the product's page elsewhere, its maker page left as it is. @param int[] $terms
	 */
	private static function assign_save( \WP_REST_Request $r, string $host, array $terms ): \WP_REST_Response {
		$want = [];
		$was  = []; // the page each product had in the sheet; a copy from before it sends none
		foreach ( array_slice( (array) $r->get_param( 'items' ), 0, PageAssign::MAX_AT_ONCE ) as $it ) {
			if ( isset( $it['was'] ) ) {
				$was[ absint( $it['id'] ?? 0 ) ] = (string) $it['was'];
			}
			$want[ absint( $it['id'] ?? 0 ) ] = UrlFinder::clean_url( esc_url_raw( trim( (string) ( $it['url'] ?? '' ) ), [ 'http', 'https' ] ) );
		}
		$dry    = (bool) $r->get_param( 'dry' );
		$owners = [ $host => $terms ];
		$done   = [];
		$errors = [];
		$away   = []; // product => its page elsewhere
		$now    = []; // product => the page another window gave it since the sheet was read
		foreach ( PageAssign::of_brands( array_keys( $want ), $terms ) as $id ) {
			$has = PageAssign::page_of( $id );
			if ( isset( $was[ $id ] ) && $was[ $id ] !== $has ) {
				$now[ $id ]    = $has;
				$errors[ $id ] = $has === '' ? 'Its page was taken away after this sheet was read, so yours wasn’t saved. Save again to set it.' : sprintf( 'It was given another page after this sheet was read (%s), so yours wasn’t saved. Save again to put yours in its place.', self::short_url( $has ) );
				continue;
			}
			$to             = $want[ $id ];
			$on             = VendorMaps::host( $to );
			$owners[ $on ] ??= $on !== '' ? self::brand_terms( $on ) : [];
			if ( ! array_intersect( $owners[ $on ], PageAssign::brands_of( $id ) ) ) {
				$page = str_contains( $on, '.' ) ? self::page_url( $to ) : '';
				$list = is_string( $page ) && $page !== '' && PictureSources::is_search( $page );
				if ( is_string( $page ) && $page !== '' && ! $list && self::is_backup( $page ) ) {
					if ( self::backup_product( $id ) ) {
						$away[ $id ] = $page;
					} else {
						$errors[ $id ] = 'A page elsewhere can’t be kept for this product: it isn’t published, is left out of Product Data, or you can’t edit it.';
					}
					continue;
				}
				$errors[ $id ] = $list ? self::SEARCH_PAGE : ( str_contains( $on, '.' ) ? $on . ' isn’t one of its brand’s sites.' : 'That is not a web address (it must start with https://).' );
				continue;
			}
			$err = $dry ? '' : self::link_one( $id, $to );
			if ( $err !== '' ) {
				$errors[ $id ] = $err;
				continue;
			}
			$done[] = [ 'id' => $id, 'url' => $dry ? $to : (string) get_post_meta( $id, 'vendor_product_url', true ) ];
		}
		$n = count( $done );
		if ( $n && ! $dry ) {
			$ids = array_column( $done, 'id' );
			array_map( [ PageRead::class, 'begin' ], $ids ); // the Workbench's drawer follows them too
			Scraper::enqueue( $ids, 'scrape', true, 'manual' );
			Scraper::kick();
			if ( class_exists( 'MMI_Audit_Log' ) ) {
				\MMI_Audit_Log::record( 'mmi-admin', 'vendor_url.set', [ 'object_type' => 'product', 'details' => [ 'host' => $host, 'count' => $n, 'ids' => $ids, 'via' => 'extension assign' ] ] );
			}
		}
		if ( $away && ! $dry ) {
			self::keep_elsewhere( $away );
		}
		$said = $n ? sprintf( $dry ? 'Checked, nothing changed: %s would be linked.' : '%s linked. Reading the pages now.', self::counted( $n, 'product', 'products' ) ) : ( $away ? '' : 'Nothing was linked.' );
		if ( $away ) {
			$said = trim( $said . ' ' . sprintf( $dry ? 'A page on another site would be kept for %s.' : 'A page on another site is kept for %s: open it from its row to take pictures and facts.', self::counted( count( $away ), 'product', 'products' ) ) );
		}
		$kept = array_map( static fn( $id, $url ) => [ 'id' => $id, 'url' => $url ], array_keys( $away ), $away );
		return new \WP_REST_Response( [ 'dry' => $dry, 'message' => $said, 'done' => $done, 'elsewhere' => $kept, 'errors' => (object) $errors, 'now' => (object) $now ], $n || $away || ! $errors ? 200 : 400 );
	}

	/** Put back the product's page from before the panel linked it (link_record()), and read it again. */
	private static function undo_link( int $id ): bool {
		global $wpdb;
		$rec = self::link_record( $id );
		if ( ! $rec ) {
			return false;
		}
		if ( $rec['was'] === '' ) {
			Write::field( $id, 'vendor_product_url', null, 'product-vendor-links', 'force' );
			Write::field( $id, 'vendor_product_url_verified', null, 'product-vendor-links', 'force' );
		} else {
			Write::field( $id, 'vendor_product_url', (string) $rec['was'], 'product-vendor-links', 'force' );
			Write::field( $id, 'vendor_product_url_verified', (string) $rec['was_verified'] === '' ? null : (string) $rec['was_verified'], 'product-vendor-links', 'force' );
			Scraper::enqueue( [ $id ], 'scrape', true, 'manual' );
			Scraper::kick();
		}
		$wpdb->update( UrlFinder::table(), [ 'status' => 'rejected', 'note' => 'linked from the Chrome extension, then undone' ], [ 'product_id' => $id, 'url' => mb_substr( (string) $rec['url'], 0, 500 ) ] );
		delete_post_meta( $id, self::LINK_META );
		return true;
	}

	/** Brand term ids whose maker sites include this host (brands_for()'s rule). @return int[] */
	public static function brand_terms( string $host ): array {
		$roles = BrandSites::roles();
		$ids   = [];
		foreach ( get_terms( [ 'taxonomy' => 'product_brand', 'hide_empty' => false ] ) as $t ) {
			$role = $roles[ $t->term_id ][ $host ] ?? '';
			if ( ( $role !== '' && $role !== 'notbrand' ) || ( $role === '' && BrandSites::website_host( (int) $t->term_id ) === $host ) ) {
				$ids[] = (int) $t->term_id;
			}
		}
		return $ids;
	}

	/** The panel's last link of this product, while its Undo is offered and the product still has that page. @return array{url:string,was:string,was_verified:string,at:string}|null */
	private static function link_record( int $id ): ?array {
		$rec = get_post_meta( $id, self::LINK_META, true );
		if ( ! is_array( $rec ) || empty( $rec['at'] ) || strtotime( (string) $rec['at'] . ' UTC' ) < time() - self::UNDO_DAYS * DAY_IN_SECONDS ) {
			return null;
		}
		return (string) get_post_meta( $id, 'vendor_product_url', true ) === (string) $rec['url'] ? $rec : null;
	}

	/**
	 * Which of these page pictures product $id has already, by PictureMatch::merge()'s own rules (fingerprints, the
	 * person's vetoes; never Claude): have, maybe (a doubtful match), new, sharper (a better copy of one it has), vetoed.
	 * Reads only; fingerprints are downloaded together once and cached. @return array{kinds:object,counts:array}
	 */
	private static function pictures_check( int $id, string $host, array $urls ): array {
		$urls  = array_slice( array_values( array_unique( array_filter( array_map( 'strval', $urls ), static fn( $u ) => preg_match( '#^https?://#i', $u ) && ! self::own_address( $u ) ) ) ), 0, self::CHECK_MAX );
		$kinds = [];
		if ( $urls ) {
			$m = PictureMatch::merge( Pictures::current( $id ), $urls, false, $id, $host );
			foreach ( (array) $m['page'] as $p ) {
				$kinds[ (string) $p['url'] ] = ! empty( $p['doubt'] ) ? 'maybe' : (string) $p['kind'];
			}
			// A choice bundle's cards are other products, link or no link (ujam.com's tiles have none): labelled so, and left out of Pick all.
			if ( in_array( ChoiceBundles::state( $id ), [ 'yes', 'proposed' ], true ) ) {
				$page  = (string) get_post_meta( $id, 'vendor_product_url', true );
				$row   = $page !== '' ? PageStore::row( $page ) : null;
				$cards = ChoiceBundles::card_keys( $id, $page, $row && $row['status'] === 'ok' ? PageStore::read( (string) $row['html_file'] ) : '' );
				foreach ( $urls as $u ) {
					if ( isset( $cards[ ChoiceBundles::pic_key( $u ) ] ) && ( $kinds[ $u ] ?? 'new' ) !== 'have' ) {
						$kinds[ $u ] = 'other';
					}
				}
			}
		}
		return [ 'kinds' => (object) $kinds, 'counts' => [ 'now' => count( Pictures::current( $id ) ) ] ];
	}

	/** Picked picture addresses: the page's own, never ours. @return string[] */
	private static function picked_urls( array $list ): array {
		return array_values( array_filter( array_map( 'strval', $list ), static fn( $u ) => preg_match( '#^https?://#i', $u ) && ! self::own_address( $u ) ) );
	}

	/**
	 * Pictures picked for the page's other products (protocol 15, {id: [pictures]}): each must use this page as its verified
	 * vendor URL, be one Product Data works on and one the signed-in person may edit. @return array<int,string[]>|\WP_Error
	 */
	private static function also_for( string $url, int $id, array $also ) {
		$ids = array_flip( array_merge( [], ...array_values( LiveMapper::same_page( $url ) ) ) );
		$out = [];
		foreach ( array_slice( $also, 0, SharedPages::BLOCKS_MAX, true ) as $other => $urls ) {
			$other = (int) $other;
			$urls  = self::picked_urls( (array) $urls );
			if ( $other === $id || ! $urls ) {
				continue;
			}
			if ( ! isset( $ids[ $other ] ) || ! UrlFinder::is_verified( get_post_meta( $other, 'vendor_product_url_verified', true ) ) ) {
				return new \WP_Error( 'mmpt_ext_product', sprintf( 'Product #%d doesn’t use this page as its verified vendor URL.', $other ) );
			}
			if ( ProductPreview::skip( $other ) !== '' ) {
				return new \WP_Error( 'mmpt_ext_product', sprintf( 'Product Data leaves #%d alone, so nothing was sent.', $other ) );
			}
			if ( ! current_user_can( 'edit_post', $other ) ) {
				return new \WP_Error( 'mmpt_ext_product', sprintf( 'You can’t edit product #%d, so nothing was sent.', $other ) );
			}
			$out[ $other ] = $urls;
		}
		return $out;
	}

	/**
	 * On a page several products share: which of them read each picture (SharedPages::picture_owners(), keyed like the
	 * picker's addresses) and their names, for the picker's "V8 only" / "Both" labels and its "For" switches.
	 * @return array{owners?:object,products?:array}
	 */
	private static function picture_owners( string $url, array $urls ): array {
		$page = (string) array_key_first( LiveMapper::same_page( $url ) );
		$row  = $page !== '' ? PageStore::row( $page ) : null;
		$by   = $row && $row['status'] === 'ok' ? SharedPages::picture_owners( $page, PageStore::read( (string) $row['html_file'] ) ) : [];
		if ( count( $by ) < 2 ) {
			return [];
		}
		$owners = [];
		foreach ( array_slice( array_map( 'strval', $urls ), 0, self::CHECK_MAX ) as $u ) {
			$key = SharedPages::picture_key( $u );
			$who = array_keys( array_filter( $by, static fn( $keys ) => isset( $keys[ $key ] ) ) );
			if ( $who ) {
				$owners[ $u ] = $who;
			}
		}
		$names = [];
		foreach ( SharedPages::members( $page ) as $x ) {
			$names[] = [ 'id' => $x['id'], 'name' => $x['name'], 'title' => html_entity_decode( (string) get_post_field( 'post_title', $x['id'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ];
		}
		return [ 'owners' => (object) $owners, 'products' => $names ];
	}

	/** The picker's view of the page's layout (2+ pages): to save a gallery as the layout's Pictures part. */
	private static function picture_layout( string $host, string $url ): ?array {
		$lay = MapTypes::layout_of( $host, $url );
		if ( ! $lay || $lay['pages'] < 2 ) {
			return null;
		}
		$t = MapTypes::for_layout( $host, $lay['i'] );
		$f = $t && ! is_wp_error( $t ) ? (array) ( $t['fields']['pictures'] ?? [] ) : [];
		return [ 'i' => $lay['i'], 'letter' => self::letter( $lay['i'] ), 'pages' => $lay['pages'], 'sel' => (string) ( $f['sel'] ?? '' ), 'seen' => VendorMaps::pick_rev( $f ) ];
	}

	/**
	 * The request's page and product: the product must use this page as its verified vendor URL.
	 * @return array{0:string,1:int,2:string}|\WP_Error [ url, product id, host ]
	 */
	private static function product_page( \WP_REST_Request $r, bool $backup = false ) { // $backup: a backup source's page will do too
		$url = self::page_url( (string) $r->get_param( 'url' ) );
		if ( is_wp_error( $url ) ) {
			return $url;
		}
		$id  = (int) $r->get_param( 'product' );
		$ids = array_merge( [], ...array_values( LiveMapper::same_page( $url ) ) );
		if ( $backup && ( ( ! $ids && self::is_backup( $url ) && self::backup_product( $id ) ) || ( ! in_array( $id, $ids, true ) && self::side_product( $url, $id ) ) ) ) {
			return [ $url, $id, VendorMaps::host( $url ) ];
		}
		if ( ! $id || ! in_array( $id, $ids, true ) || ! in_array( strtoupper( (string) get_post_meta( $id, 'vendor_product_url_verified', true ) ), [ 'TRUE', '1' ], true ) ) {
			return new \WP_Error( 'mmpt_ext_product', 'That product doesn’t use this page as its verified vendor URL.' );
		}
		return [ $url, $id, VendorMaps::host( $url ) ];
	}

	/**
	 * POST /ext/layout {url, op, part, offset, product, dry}: the page's layout's own part $part. op plan: one slice of
	 * PartFill::layout_plan() from offset (0 starts again), kept under layout_key(); `next` until done, then the panel.
	 * op write: to the products the finished plan writes to (PartFill::layout_write(): the part in use on the layout's
	 * pages, the products read again, a Fill with Undo). op undo: that write's Undo (FillRun). op confirm: the layout
	 * confirmed (MapTypes::set_status(), its guard).
	 */
	public static function layout( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$url = self::page_url( (string) $r->get_param( 'url' ) );
		if ( is_wp_error( $url ) ) {
			return new \WP_REST_Response( [ 'message' => $url->get_error_message() ], 400 );
		}
		$host = VendorMaps::host( $url );
		$lay  = MapTypes::layout_of( $host, $url );
		$t    = $lay ? MapTypes::for_layout( $host, $lay['i'] ) : null;
		if ( ! $lay || ! $t || is_wp_error( $t ) ) {
			return new \WP_REST_Response( [ 'message' => is_wp_error( $t ) ? $t->get_error_message() : 'This page’s layout has no picks of its own.' ], 409 );
		}
		$name  = 'Layout ' . self::letter( $lay['i'] );
		$op    = sanitize_key( (string) $r->get_param( 'op' ) );
		$part  = sanitize_key( (string) $r->get_param( 'part' ) );
		$label = strtolower( VendorMaps::FIELDS[ $part ][0] ?? $part );
		$panel = static fn() => self::panel( $url, (int) $r->get_param( 'product' ), self::client( $r ) );
		$fail  = static fn( \WP_Error $e ) => new \WP_REST_Response( [ 'message' => $e->get_error_message(), 'panel' => $panel() ], (int) ( $e->get_error_data()['status'] ?? 409 ) );
		if ( $op === 'plan' ) {
			$offset = absint( $r->get_param( 'offset' ) );
			$key    = self::layout_key( $host, $t, $part );
			$kept   = get_transient( $key );
			$kept   = is_array( $kept ) ? $kept : null;
			$live   = $t['status'] === 'confirmed' || ! empty( $t['fields'][ $part ]['live'] );
			$finish = static function ( array $rows, int $total, int $at ) use ( $label, $name, $part, $panel, $r, $live ): \WP_REST_Response {
				$out = [ 'next' => null, 'done' => count( $rows ), 'total' => $total, 'writes' => count( array_filter( $rows, static fn( $x ) => self::is_write( (string) $x['action'] ) ) ), 'review' => self::review_of( $part, $rows, $at, $live ), 'message' => sprintf( '%s on %s’s %d products: %s', ucfirst( $label ), $name, $total, self::layout_summary( $rows ) ) ];
				return rest_ensure_response( self::client( $r )['protocol'] >= 9 ? $out : $out + [ 'panel' => $panel() ] );
			};
			if ( ! $offset && ! $r->get_param( 'fresh' ) && $kept && $kept['next'] === null ) { // looked at already: a cold look takes minutes
				return $finish( (array) $kept['rows'], (int) $kept['total'], (int) ( $kept['at'] ?? 0 ) );
			}
			$kept = $offset ? $kept : null;
			if ( $offset && ! $kept ) {
				return new \WP_REST_Response( [ 'message' => 'The pick or the stored pages changed while it looked: look again.', 'panel' => $panel() ], 409 );
			}
			$res = PartFill::layout_plan( $host, $lay['i'], $part, $offset, $kept ? (array) $kept['ids'] : null );
			if ( is_wp_error( $res ) ) {
				return $fail( $res );
			}
			$rows = array_merge( $kept ? (array) $kept['rows'] : [], array_map( static fn( $x ) => [ 'id' => (int) $x['id'], 'title' => (string) $x['title'], 'url' => (string) $x['url'], 'action' => (string) $x['action'] ], $res['rows'] ) );
			set_transient( $key, [ 'rows' => $rows, 'next' => $res['next'], 'total' => $res['total'], 'ids' => $res['ids'], 'at' => time() ], self::LAYOUT_S );
			return $res['next'] === null ? $finish( $rows, (int) $res['total'], time() ) : rest_ensure_response( [ 'next' => $res['next'], 'done' => count( $rows ), 'total' => $res['total'] ] );
		}
		if ( $op === 'write' ) {
			$plan = get_transient( self::layout_key( $host, $t, $part ) );
			if ( ! is_array( $plan ) || $plan['next'] !== null ) {
				return new \WP_REST_Response( [ 'message' => 'Look at what it writes first: the pick or the stored pages changed since.', 'panel' => $panel() ], 409 );
			}
			$ids = array_column( array_filter( $plan['rows'], static fn( $x ) => self::is_write( (string) $x['action'] ) ), 'id' );
			$res = PartFill::layout_write( $host, $lay['i'], $part, $ids, (bool) $r->get_param( 'dry' ) );
			if ( is_wp_error( $res ) ) {
				return $fail( $res );
			}
			if ( ! empty( $res['dry'] ) ) {
				return rest_ensure_response( [ 'dry' => true, 'message' => sprintf( 'Checked, nothing written: %s would go to %d products%s.', $label, $res['products'], $res['live'] ? ', put in use on ' . $name . '’s pages' : '' ), 'panel' => $panel() ] );
			}
			// One commit of several parts is one batch: its Undo puts back every part's write.
			$rk    = self::layout_run_key( $host, (string) $t['type_key'] );
			$batch = substr( sanitize_key( (string) $r->get_param( 'batch' ) ), 0, 24 );
			$was   = get_transient( $rk );
			$runs  = is_array( $was ) && $batch !== '' && ( $was['batch'] ?? '' ) === $batch ? (array) $was['runs'] : [];
			$runs[] = [ 'run' => $res['run'], 'part' => $part, 'products' => $res['products'] ];
			set_transient( $rk, [ 'batch' => $batch, 'runs' => $runs ], DAY_IN_SECONDS );
			delete_transient( self::layout_key( $host, $t, $part ) ); // what it writes now is what it wrote
			$how = $part === 'pictures' ? 'the picture runner adds their pictures' : 'they are read again with it';
			return rest_ensure_response( [ 'message' => sprintf( 'Writing %s to %d of %s’s products: %s%s. Undo puts back what it changed.', $label, $res['products'], $name, $how, $res['live'] ? ', and the pick is now in use on its pages' : '' ), 'panel' => $panel() ] );
		}
		if ( $op === 'undo' ) {
			$key  = self::layout_run_key( $host, (string) $t['type_key'] );
			$last = get_transient( $key );
			if ( ! is_array( $last ) ) {
				return new \WP_REST_Response( [ 'message' => 'There is no layout write to undo.', 'panel' => $panel() ], 409 );
			}
			$undone = 0;
			$kept   = 0;
			foreach ( self::layout_runs( $last ) as $run ) {
				$u       = FillRun::undo( $host, (string) $run['run'] );
				$undone += (int) $u['undone'];
				$kept   += (int) $u['kept'];
			}
			delete_transient( $key );
			return rest_ensure_response( [ 'message' => sprintf( 'Put back %d write(s).', $undone ) . ( $kept ? sprintf( ' %d kept what changed since the write.', $kept ) : '' ) . ' The picks stay in use on the layout’s pages.', 'panel' => $panel() ] );
		}
		if ( $op === 'confirm' ) {
			$res = MapTypes::set_status( $host, (string) $t['type_key'], true );
			if ( is_wp_error( $res ) ) {
				return $fail( $res );
			}
			return rest_ensure_response( [ 'message' => sprintf( '%s is confirmed: the reader reads its pages with all its picks.', $name ), 'panel' => $panel() ] );
		}
		return new \WP_REST_Response( [ 'message' => 'Unknown layout request.' ], 400 );
	}

	/**
	 * POST /ext/sitepart {url, op, part, offset, fresh, batch, dry}: a part of the site's map committed to all the site's
	 * products, for sites whose pages don't group into layouts (moforte.com: 2 pages). As /ext/layout: plan in slices (kept
	 * per pick and stored pages), write to the products the plan writes to (PartFill::write(): one batch, one Undo), undo.
	 * reread / reread_stop: the site's re-read with the map as it is now, started or stopped (SiteGaps::reread_op()).
	 */
	/** A person's answer on a choice bundle (ChoiceBundles): it is one, it isn't, or its list starts again. */
	private static function choice_op( \WP_REST_Request $r, string $url, string $op ): \WP_REST_Response {
		$id = ChoiceBundles::product_for( $url, (int) $r->get_param( 'product' ) );
		if ( ! $id ) {
			return new \WP_REST_Response( [ 'message' => 'No product that may be a choice bundle uses this page.' ], 404 );
		}
		if ( $r->get_param( 'dry' ) ) { // the browser check's copy: says what it would do
			$would = [ 'choice_clear' => 'empty its list of choices', 'choice_yes' => 'mark it as a choice bundle', 'choice_no' => 'mark it as not a choice bundle' ][ $op ];
			return rest_ensure_response( [ 'dry' => true, 'message' => 'Checked, nothing saved: this would ' . $would . '.', 'panel' => self::panel( $url, $id, self::client( $r ) ) ] );
		}
		if ( $op === 'choice_clear' ) {
			ChoiceBundles::clear( $id );
			$said = 'The list of choices is empty. Read the choices on each list page to fill it again.';
		} else {
			ChoiceBundles::set( $id, $op === 'choice_yes' );
			$said = $op === 'choice_yes' ? 'Marked as a choice bundle: no members are proposed for it. Read the choices on this page next.' : 'Marked as not a choice bundle.';
		}
		return rest_ensure_response( [ 'message' => $said, 'panel' => self::panel( $url, $id, self::client( $r ) ) ] );
	}

	public static function sitepart( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$url = self::page_url( (string) $r->get_param( 'url' ) );
		if ( is_wp_error( $url ) ) {
			return new \WP_REST_Response( [ 'message' => $url->get_error_message() ], 400 );
		}
		$host = VendorMaps::host( $url );
		$map  = VendorMaps::get( $host );
		$op   = sanitize_key( (string) $r->get_param( 'op' ) );
		$part = sanitize_key( (string) $r->get_param( 'part' ) );
		$fail = static fn( string $why, int $code = 409 ) => new \WP_REST_Response( [ 'message' => $why ], $code );
		if ( in_array( $op, [ 'choice_yes', 'choice_no', 'choice_clear' ], true ) ) {
			return self::choice_op( $r, $url, $op );
		}
		if ( ! $map ) {
			return $fail( 'This site has no map yet.', 404 );
		}
		if ( $op === 'reread' || $op === 'reread_stop' ) { // the re-read's own buttons (recheck_wait())
			$said = SiteGaps::reread_op( $host, $op === 'reread' ? 'start' : 'stop' );
			return rest_ensure_response( [ 'message' => $said, 'panel' => self::panel( $url, (int) $r->get_param( 'product' ), self::client( $r ) ) ] );
		}
		$rk = self::layout_run_key( $host, 'site' );
		if ( $op === 'undo' ) {
			$last = get_transient( $rk );
			if ( ! is_array( $last ) ) {
				return $fail( 'There is no site commit to undo.' );
			}
			$undone = 0;
			$kept   = 0;
			foreach ( self::layout_runs( $last ) as $run ) {
				$u       = FillRun::undo( $host, (string) $run['run'] );
				$undone += (int) $u['undone'];
				$kept   += (int) $u['kept'];
			}
			delete_transient( $rk );
			return rest_ensure_response( [ 'message' => sprintf( 'Put back %d write(s).', $undone ) . ( $kept ? sprintf( ' %d kept what changed since the write.', $kept ) : '' ), 'panel' => self::panel( $url, (int) $r->get_param( 'product' ), self::client( $r ) ) ] );
		}
		$f     = (array) ( $map['fields'][ $part ] ?? [] );
		$label = strtolower( VendorMaps::FIELDS[ $part ][0] ?? $part );
		$key   = 'mmpt_ext_sp_' . md5( implode( '|', [ $host, $part, $f['sel'] ?? '', $f['mode'] ?? '', $f['src'] ?? '', VendorMaps::pages_sig( $host ) ] ) );
		if ( $op === 'plan' ) {
			$offset = absint( $r->get_param( 'offset' ) );
			$kept   = get_transient( $key );
			$kept   = is_array( $kept ) ? $kept : null;
			$live   = $map['status'] === 'confirmed' || ! empty( $f['live'] );
			$finish = static fn( array $rows, int $total, int $at ) => rest_ensure_response( [ 'next' => null, 'done' => count( $rows ), 'total' => $total, 'review' => self::review_of( $part, $rows, $at, $live ) ] );
			if ( ! $offset && ! $r->get_param( 'fresh' ) && $kept && $kept['next'] === null ) {
				return $finish( (array) $kept['rows'], (int) $kept['total'], (int) ( $kept['at'] ?? 0 ) );
			}
			$kept = $offset ? $kept : null;
			if ( $offset && ! $kept ) {
				return $fail( 'The pick or the stored pages changed while it looked: look again.' );
			}
			$res = PartFill::plan( $host, $part, $offset );
			if ( is_wp_error( $res ) ) {
				return $fail( $res->get_error_message() );
			}
			$rows = array_merge( $kept ? (array) $kept['rows'] : [], array_map( static fn( $x ) => [ 'id' => (int) $x['id'], 'title' => (string) $x['title'], 'url' => (string) $x['url'], 'action' => (string) $x['action'] ], $res['rows'] ) );
			set_transient( $key, [ 'rows' => $rows, 'next' => $res['next'], 'total' => $res['total'], 'at' => time() ], self::LAYOUT_S );
			return $res['next'] === null ? $finish( $rows, (int) $res['total'], time() ) : rest_ensure_response( [ 'next' => $res['next'], 'done' => count( $rows ), 'total' => $res['total'] ] );
		}
		if ( $op === 'write' ) {
			$plan = get_transient( $key );
			if ( ! is_array( $plan ) || $plan['next'] !== null ) {
				return $fail( 'Look at what it writes first: the pick or the stored pages changed since.' );
			}
			$ids = array_column( array_filter( $plan['rows'], static fn( $x ) => self::is_write( (string) $x['action'] ) ), 'id' );
			if ( $r->get_param( 'dry' ) ) {
				return rest_ensure_response( [ 'dry' => true, 'message' => sprintf( 'Checked, nothing written: %s would go to %d products of the site.', $label, count( $ids ) ) ] );
			}
			$res = PartFill::write( $host, $part, array_map( 'intval', $ids ) );
			if ( is_wp_error( $res ) ) {
				return $fail( $res->get_error_message() );
			}
			$batch = substr( sanitize_key( (string) $r->get_param( 'batch' ) ), 0, 24 );
			$was   = get_transient( $rk );
			$runs  = is_array( $was ) && $batch !== '' && ( $was['batch'] ?? '' ) === $batch ? (array) $was['runs'] : [];
			$runs[] = [ 'run' => $res['run'], 'part' => $part, 'products' => $res['products'] ];
			set_transient( $rk, [ 'batch' => $batch, 'runs' => $runs ], DAY_IN_SECONDS );
			delete_transient( $key );
			return rest_ensure_response( [ 'message' => sprintf( 'Writing %s to %d of the site’s products. Undo puts back what it changed.', $label, $res['products'] ), 'panel' => self::panel( $url, (int) $r->get_param( 'product' ), self::client( $r ) ) ] );
		}
		return $fail( 'Unknown request.', 400 );
	}

	/**
	 * POST /ext/mapping {url, op, product, was, target, html, panel, dry}: whether products are linked to the right vendor
	 * page. set: `target` becomes its page, from a likely page, a pasted address or the page in hand (`html`); on a site its
	 * brand doesn't list, the refusal carries `addsite`, and the same call with one of its brands as `term` lists it too; nothing is
	 * written to the product (owner 2026-11-04: a commit goes through the review). undo: puts the last set back. list: the
	 * site's products under MATCH_LIST, worst first, with what the rating saw (the rest are queued for rating). right: a
	 * person says it is its page, and it leaves the list until the address changes. unsure: takes that back. none: "the
	 * maker doesn't publish it" (UrlQueue::mark_none(); owner 2026-10-31: not a cleared URL). restore: puts the address
	 * `was` back. SITE_OPS, about brand `term`: brands finds one (`q`); main makes `target` its Brand website; site lists it as
	 * one of its sites; offsite takes it off them.
	 */
	public static function mapping( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$own = self::store_product( (string) $r->get_param( 'url' ) );
		$url = $own ? (string) $r->get_param( 'url' ) : self::page_url( (string) $r->get_param( 'url' ) );
		if ( is_wp_error( $url ) ) {
			return new \WP_REST_Response( [ 'message' => $url->get_error_message() ], 400 );
		}
		$op = sanitize_key( (string) $r->get_param( 'op' ) );
		if ( $own && ( $own !== absint( $r->get_param( 'product' ) ) || $op === 'list' ) ) { // this page's product is the only one here
			return new \WP_REST_Response( [ 'message' => 'This page is about another product.' ], 400 );
		}
		if ( $op === 'list' ) {
			return rest_ensure_response( self::mapping_list( VendorMaps::host( $url ) ) );
		}
		if ( ! $own && in_array( $op, [ 'nopage', 'haspage' ], true ) ) {
			return self::mapping_none( $r, $url, $op === 'nopage' );
		}
		if ( ! $own && $op === 'putback' ) {
			return self::mapping_putback( $r, $url );
		}
		$id   = absint( $r->get_param( 'product' ) );
		$addr = (string) get_post_meta( $id, 'vendor_product_url', true );
		$out  = static fn( string $said, array $more = [] ) => rest_ensure_response( [ 'message' => $said ] + $more + ( $r->get_param( 'panel' ) ? [ 'panel' => self::panel( $url, $id, self::client( $r ) ) ] : [] ) );
		if ( ! $own && in_array( $op, self::SITE_OPS, true ) ) { // about the brand whose site this is, whatever product is open
			return self::store_brand( $r, $op, 0, $out );
		}
		if ( get_post_type( $id ) !== 'product' ) {
			return new \WP_REST_Response( [ 'message' => 'That isn’t a product.' ], 404 );
		}
		if ( $own && in_array( $op, [ 'brand', 'nosite', ...self::SITE_OPS ], true ) ) {
			return self::store_brand( $r, $op, $id, $out );
		}
		if ( $op === 'set' ) {
			return self::mapping_set( $r, $id, $addr, $out );
		}
		if ( $op === 'accept' ) { // the finder's proposal: a set like any other, with the same checks
			$row = UrlFinder::row( $id );
			if ( ! $row || $row['status'] !== 'candidate' ) {
				return new \WP_REST_Response( [ 'message' => 'That proposal has been decided already.' ], 409 );
			}
			$r->set_param( 'target', (string) $row['url'] );
			return self::mapping_set( $r, $id, $addr, $out );
		}
		if ( in_array( $op, [ 'reject', 'reset' ], true ) ) {
			if ( $r->get_param( 'dry' ) ) {
				return $out( 'Checked, nothing changed: ' . $op . '.', [ 'dry' => true ] );
			}
			global $wpdb;
			$wpdb->update( UrlFinder::table(), [ 'status' => $op === 'reject' ? 'rejected' : 'candidate' ], [ 'product_id' => $id ] );
			if ( class_exists( 'MMI_Audit_Log' ) ) {
				\MMI_Audit_Log::record( 'mmi-admin', 'vendor_url.' . $op, [ 'object_type' => 'product', 'object_id' => (string) $id, 'details' => [ 'via' => 'extension' ] ] );
			}
			return $out( $op === 'reject' ? 'Proposal rejected.' : 'The proposal is back.' );
		}
		if ( $op === 'undo' ) {
			if ( $r->get_param( 'dry' ) ) {
				return $out( 'Checked, nothing changed: undo.', [ 'dry' => true ] );
			}
			return self::undo_link( $id ) ? $out( 'Its earlier page is back.' ) : new \WP_REST_Response( [ 'message' => 'There is no link to undo, or the product’s page changed since.' ], 409 );
		}
		if ( $r->get_param( 'dry' ) && in_array( $op, [ 'right', 'unsure', 'none', 'restore' ], true ) ) {
			return $out( 'Checked, nothing changed: ' . $op . '.', [ 'dry' => true, 'was' => $addr ] );
		}
		if ( $op === 'right' ) {
			update_post_meta( $id, self::PAGE_OK, $addr );
			UrlFinder::approve_same( $id, $addr );
			$said = 'Marked as its page. It leaves the check until its address changes.';
		} elseif ( $op === 'unsure' ) {
			delete_post_meta( $id, self::PAGE_OK );
			$said = 'It is back on the check.';
		} elseif ( $op === 'none' ) {
			$done = UrlQueue::mark_none( $id );
			delete_post_meta( $id, self::PAGE_OK );
			return $out( 'Its vendor URL is removed: the maker doesn’t publish this product. What it already has stays.', [ 'was' => (string) $done['url'] ] );
		} elseif ( $op === 'restore' ) {
			$why = UrlQueue::set_one( $id, esc_url_raw( (string) $r->get_param( 'was' ) ) );
			if ( $why !== '' ) {
				return new \WP_REST_Response( [ 'message' => $why ], 409 );
			}
			$said = 'Its vendor URL is back.';
		} else {
			return new \WP_REST_Response( [ 'message' => 'Unknown request.' ], 400 );
		}
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', 'vendor_url.ext_check', [ 'object_type' => 'product', 'object_id' => (string) $id, 'details' => [ 'op' => $op ] ] );
		}
		return $out( $said );
	}

	/**
	 * Make `target` product $id's page, checked first: a site of its brand, a real page, not a shop's category. Stored from
	 * the browser when it came with `html`, else read now. The product itself isn't touched: its rows then say what the
	 * page gives, and the review commits it.
	 */
	private static function mapping_set( \WP_REST_Request $r, int $id, string $was, callable $out ): \WP_REST_Response {
		$target = UrlFinder::clean_url( esc_url_raw( trim( (string) $r->get_param( 'target' ) ), [ 'http', 'https' ] ) );
		$refuse = static fn( string $why ) => new \WP_REST_Response( [ 'message' => $why ], 400 );
		if ( $target === '' ) {
			return $refuse( 'That is not a web address (it must start with https://).' );
		}
		$host  = VendorMaps::host( $target );
		$mine  = array_map( 'intval', (array) wp_get_post_terms( $id, 'product_brand', [ 'fields' => 'ids' ] ) );
		$join  = null; // the brand a person adds the site to with this link: only once the page has passed the checks below
		if ( ! array_intersect( self::brand_terms( $host ), $mine ) ) {
			$offers = self::site_offers( $mine, $host );
			$join   = array_column( $offers, null, 'term' )[ absint( $r->get_param( 'term' ) ) ] ?? null;
			if ( ! $join ) {
				$names = implode( ' or ', array_column( $offers, 'name' ) );
				return new \WP_REST_Response(
					$offers
						? [ 'message' => $host . ' isn’t listed as one of ' . $names . '’s sites yet. If it is the maker’s own, add it as another of its sites: the brand website stays as it is.', 'addsite' => [ 'product' => $id, 'target' => $target, 'here' => UrlFinder::same_url( $target, (string) $r->get_param( 'url' ) ), 'host' => $host, 'brands' => $offers ] ]
						: [ 'message' => 'That address isn’t on one of this product’s brand’s sites, and ' . $host . ' can’t be added as one here: it is a shop, or saved as not the brand’s own. Its brand’s Sites tab in the Product Workbench’s Makers changes that.' ],
					400
				);
			}
		}
		if ( UrlFinder::same_url( $was, $target ) ) {
			return $refuse( 'That is already its page.' );
		}
		$html = (string) $r->get_param( 'html' );
		if ( $html !== '' ) {
			$bad = self::bad_html( $html );
			if ( $bad !== '' ) {
				return $refuse( $bad );
			}
			$page = [ 'status' => 'ok', 'html' => $html ];
		} else {
			$page = PageStore::get( $target );
		}
		if ( in_array( (string) $page['status'], [ 'http_404', 'http_410' ], true ) ) {
			return $refuse( 'That page doesn’t exist any more.' );
		}
		if ( (string) $page['status'] === 'ok' && VendorPage::is_listing_page( (string) $page['html'] ) ) {
			return $refuse( 'That is a category page, not a product’s own page. Open the product’s own page.' );
		}
		$short  = self::short_url( $target );
		$next   = static fn( string $page ) => [ 'product' => $id, 'title' => html_entity_decode( get_the_title( $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'url' => SharedPages::anchored( $id, $page ), 'here' => UrlFinder::same_url( $page, (string) $r->get_param( 'url' ) ) ];
		if ( $r->get_param( 'dry' ) ) {
			return $out( 'Checked, nothing changed: ' . ( $join ? $host . ' would be one of ' . $join['name'] . '’s sites, and ' : '' ) . $short . ' would become its page.', [ 'dry' => true, 'linked' => $next( $target ) ] );
		}
		$ver = (string) get_post_meta( $id, 'vendor_product_url_verified', true );
		$why = UrlQueue::set_one( $id, $target );
		if ( $why !== '' ) {
			return $refuse( $why );
		}
		if ( $join ) {
			BrandSites::save( $join['term'], null, [ $host => 'official' ] );
		}
		$now = (string) get_post_meta( $id, 'vendor_product_url', true );
		update_post_meta( $id, self::LINK_META, [ 'url' => $now, 'was' => $was, 'was_verified' => $ver, 'at' => current_time( 'mysql', true ) ] );
		update_post_meta( $id, self::PAGE_OK, $now ); // a person chose it
		if ( $html !== '' ) {
			self::store( $target, $html );
		}
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', 'vendor_url.set', [ 'object_type' => 'product', 'object_id' => $id, 'details' => [ 'host' => VendorMaps::host( $target ), 'was' => $was, 'via' => 'extension check' ] ] );
		}
		$said = (string) $page['status'] === 'ok' ? '' : ' It couldn’t be read from here: open it and use Store this page.';
		$here = $next( $now );
		return $out( ( $join ? $host . ' is one of ' . $join['name'] . '’s sites now. ' : '' ) . 'Linked to ' . $short . '. Nothing is written to the product until you commit it ' . ( $here['here'] ? 'here' : 'from that page' ) . '.' . $said, [ 'short' => $short, 'linked' => $here ] );
	}

	/**
	 * The brands an unlisted site may be added to as one more of their own (owner 2026-12-24: WaveMachine Labs gives each
	 * product a site of its own, and a pasted page there was refused with the advice to change the Brand website).
	 * @param int[] $terms the product's brands @return array<int,array{term:int,name:string}>
	 */
	private static function site_offers( array $terms, string $host ): array {
		if ( ! BrandSites::public_host( $host ) || $host === BrandSites::host( home_url() ) ) {
			return [];
		}
		$terms = array_slice( array_values( array_filter( $terms, static fn( $t ) => BrandSites::may_own( $t, $host ) ) ), 0, self::OWNERS_MAX );
		return array_map( static fn( $t ) => [ 'term' => $t, 'name' => html_entity_decode( (string) get_term_field( 'name', $t, 'product_brand' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ], $terms );
	}

	/** The finder's proposals waiting on this site, best first, each beside what the product has now. */
	private static function mapping_proposals( string $host ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT f.product_id id, f.url FROM ' . UrlFinder::table() . " f JOIN {$wpdb->posts} p ON p.ID = f.product_id AND p.post_status = 'publish' WHERE f.status = 'candidate' AND f.host IN (%s, %s) LIMIT %d", $host, 'www.' . $host, self::MATCH_ROWS ), ARRAY_A );
		$ids  = array_map( 'intval', array_column( $rows, 'id' ) );
		$skip = array_flip( Exclusions::ids() );
		$n    = UrlReview::rates( $ids, self::MATCH_WAIT_S )['n'];
		$out  = [];
		foreach ( $rows as $x ) {
			$id = (int) $x['id'];
			if ( isset( $skip[ $id ] ) ) {
				continue;
			}
			$now   = (string) get_post_meta( $id, 'vendor_product_url', true );
			$rate  = $n[ $id ] ?? null;
			$out[] = [ 'id' => $id, 'title' => html_entity_decode( get_the_title( $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'url' => (string) $x['url'], 'short' => self::short_url( (string) $x['url'] ), 'page' => self::page_title( (string) $x['url'] ), 'now' => $now !== '' ? self::short_url( $now ) : '', 'n' => $rate, 'word' => $rate === null ? 'Not checked yet' : ( $rate >= self::MATCH_FINE ? 'Looks right' : ( $rate < self::MATCH_DOUBT ? 'Doubtful' : 'Worth checking' ) ), 'kind' => $rate === null ? '' : ( $rate >= self::MATCH_FINE ? 'ok' : ( $rate < self::MATCH_DOUBT ? 'missing' : 'review' ) ) ];
		}
		usort( $out, static fn( $a, $b ) => (int) $b['n'] <=> (int) $a['n'] );
		return $out;
	}

	/** The site's products whose page may be the wrong one, worst first. */
	private static function mapping_list( string $host ): array {
		$all   = VendorMaps::site_products( $host );
		$rated = UrlReview::rates( array_map( 'intval', array_column( $all, 'id' ) ), self::MATCH_WAIT_S );
		if ( $rated['unrated'] ) {
			UrlReview::rate_later( $rated['unrated'] );
		}
		$rows = [];
		$ok   = 0;
		foreach ( $all as $p ) {
			$id = (int) $p['id'];
			if ( (string) get_post_meta( $id, self::PAGE_OK, true ) === (string) $p['url'] ) {
				++$ok;
			} elseif ( isset( $rated['n'][ $id ] ) && $rated['n'][ $id ] < self::MATCH_LIST ) {
				$rows[] = [ $rated['n'][ $id ], $p ];
			}
		}
		usort( $rows, static fn( $a, $b ) => $a[0] <=> $b[0] );
		$out = [];
		foreach ( array_slice( $rows, 0, self::MATCH_ROWS ) as [ $n, $p ] ) {
			$id    = (int) $p['id'];
			$out[] = [ 'id' => $id, 'title' => html_entity_decode( (string) $p['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'url' => (string) $p['url'], 'page' => self::page_title( (string) $p['url'] ), 'view' => (string) get_permalink( $id ), 'likely' => self::likely_pages( $id, $host ) ] + self::match_of( $id, $n );
		}
		return [ 'host' => $host, 'rows' => $out, 'proposals' => self::mapping_proposals( $host ), 'total' => count( $all ), 'listed' => count( $rows ), 'confirmed' => $ok, 'waiting' => count( $rated['unrated'] ) ];
	}

	/**
	 * POST /ext/held {url, product}: the product in hand as this store shows it, for the card on the panel's Finding the
	 * page bar (owner 2026-11-06: a final confirmation before Link this URL). A card, not the page: the store can't be
	 * framed on a maker's site (X-Frame-Options). Reads only.
	 */
	public static function held( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$url = self::page_url( (string) $r->get_param( 'url' ) );
		if ( is_wp_error( $url ) ) {
			return new \WP_REST_Response( [ 'message' => $url->get_error_message() ], 400 );
		}
		$id = absint( $r->get_param( 'product' ) );
		$p  = get_post_type( $id ) === 'product' ? wc_get_product( $id ) : null;
		if ( ! $p ) {
			return new \WP_REST_Response( [ 'message' => 'That isn’t a product.' ], 404 );
		}
		$page  = (string) get_post_meta( $id, 'vendor_product_url', true );
		$words = html_entity_decode( wp_strip_all_tags( strip_shortcodes( $p->get_short_description() ?: $p->get_description() ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$price = (string) $p->get_price();
		return rest_ensure_response(
			[
				'title'  => html_entity_decode( get_the_title( $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'image'  => (string) wp_get_attachment_image_url( $p->get_image_id(), 'medium' ),
				'facts'  => implode( ' · ', array_filter( [ (string) $p->get_sku(), $price !== '' ? html_entity_decode( wp_strip_all_tags( wc_price( (float) $price ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '' ] ) ),
				'text'   => wp_trim_words( $words, self::HELD_WORDS, '…' ),
				'linked' => $page === '' ? 'No maker page linked yet.' : ( UrlFinder::same_url( $page, $url ) ? 'Already linked to this page.' : 'Linked now: ' . self::short_url( $page ) ),
				'view'   => (string) get_permalink( $id ),
			]
		);
	}

	/**
	 * POST /ext/disclaimer {url, product, text, dry}: a person types the product's note (owner 2026-11-04: "needs to be able
	 * to set the product Disclaimer"), where the page has none to pick or the product already has another. Locked against
	 * imports, as a fill is; Undo puts back what was there. Empty text clears it.
	 */
	public static function disclaimer( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$url = self::page_url( (string) $r->get_param( 'url' ) );
		if ( is_wp_error( $url ) ) {
			return new \WP_REST_Response( [ 'message' => $url->get_error_message() ], 400 );
		}
		$id = absint( $r->get_param( 'product' ) );
		if ( get_post_type( $id ) !== 'product' || ! class_exists( '\MMI_Product_Content_Registry' ) ) {
			return new \WP_REST_Response( [ 'message' => 'That isn’t a product.' ], 404 );
		}
		$text  = mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', sanitize_textarea_field( (string) $r->get_param( 'text' ) ) ) ), 0, self::DISCLAIMER_MAX );
		$was   = (string) \MMI_Product_Content_Registry::canonical_value( $id, 'disclaimer' );
		$panel = static fn() => self::panel( $url, $id, self::client( $r ) );
		if ( $text === $was ) {
			return rest_ensure_response( [ 'message' => 'The disclaimer already says that.', 'panel' => $panel() ] );
		}
		if ( $r->has_param( 'was' ) && trim( (string) preg_replace( '/\s+/u', ' ', sanitize_textarea_field( (string) $r->get_param( 'was' ) ) ) ) !== trim( (string) preg_replace( '/\s+/u', ' ', $was ) ) ) { // was: what the window typed over
			return new \WP_REST_Response( [ 'message' => 'The disclaimer was changed after this window read it, so yours wasn’t saved. It is shown as it is now: type yours again if it should replace it. You typed: “' . $text . '”', 'panel' => $panel() ], 409 );
		}
		if ( $r->get_param( 'dry' ) ) {
			return rest_ensure_response( [ 'dry' => true, 'message' => 'Checked, nothing written: the disclaimer would be set.', 'panel' => $panel() ] );
		}
		\MMI_Product_Content_Registry::store( $id, 'disclaimer', $text, 'product-extension' );
		if ( class_exists( 'MMI_Pipeline_Field_Locks' ) ) {
			\MMI_Pipeline_Field_Locks::lock( $id, \MMI_Product_Content_Registry::canonical_key( 'disclaimer' ) );
		}
		$kept = get_post_meta( $id, self::DISCLAIMER_META, true );
		update_post_meta( $id, self::DISCLAIMER_META, [ 'was' => is_array( $kept ) ? (string) $kept['was'] : $was, 'now' => $text, 'at' => time() ] );
		wc_delete_product_transients( $id );
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', 'vendor_maps.ext_disclaimer', [ 'object_type' => 'product', 'object_id' => (string) $id, 'details' => [ 'chars' => mb_strlen( $text ) ] ] );
		}
		return rest_ensure_response( [ 'message' => $text === '' ? 'The disclaimer is cleared.' : 'The disclaimer is set.', 'panel' => $panel() ] );
	}

	/**
	 * POST /ext/example {url, product, parts[], scope, stays}: one product's parts as they are and as a commit would leave
	 * them, for the review (owner 2026-11-04: "allow the user to quickly, easily preview an example"). Read-only. scope
	 * layout: read with the layout's own picks, as PartFill's plan reads them; otherwise as the panel's rows do. stays: the
	 * plan's outcome for it writes nothing, so it stays as it is: a plan can leave out a product (its pick reads nothing
	 * there) that a general read of its page would write.
	 */
	public static function example( \WP_REST_Request $r ): \WP_REST_Response {
		$old = self::too_old( $r );
		if ( $old ) {
			return $old;
		}
		$url = self::page_url( (string) $r->get_param( 'url' ) );
		if ( is_wp_error( $url ) ) {
			return new \WP_REST_Response( [ 'message' => $url->get_error_message() ], 400 );
		}
		$host  = VendorMaps::host( $url );
		$id    = absint( $r->get_param( 'product' ) );
		$names = array_flip( self::ROW_PART );
		$parts = array_values( array_intersect( array_map( 'sanitize_key', (array) $r->get_param( 'parts' ) ), array_keys( $names ) ) );
		$plan  = $r->get_param( 'scope' ) !== 'product'
			? VendorMaps::with_editor_parts( $host, $parts, static fn() => ProductPreview::plan( $host, $id, true ) )
			: ProductPreview::plan( $host, $id, true );
		if ( ! $plan || ! $parts ) {
			return new \WP_REST_Response( [ 'message' => 'This product has no verified page on this site, so there is nothing to show.' ], 404 );
		}
		$writes = $r->get_param( 'stays' ) ? [] : ProductPreview::writes( $plan );
		return rest_ensure_response(
			[
				'product' => [ 'id' => $id, 'title' => (string) $plan['title'], 'page' => (string) $plan['url'], 'view' => (string) $plan['view'], 'page_title' => self::page_title( (string) $plan['url'] ), 'match' => self::match_of( $id ) ],
				'parts'   => array_map(
					static fn( $k ) => self::example_part( $plan, $k, $names[ $k ], (string) ( $writes[ $k ] ?? '' ) ) + ( isset( $writes[ $k ] ) ? [ 'preview' => ProductPreview::signed_url( $host, $id, isset( ProductPreview::ON_PAGE[ $k ] ) ? $k : '' ) ] : [] ), // a preview shows what a read gives: only for what a commit writes
					$parts
				),
			]
		);
	}

	/** One part of an example: its now and after. $will: write, review or '' (a commit leaves it as it is). */
	private static function example_part( array $plan, string $k, string $label, string $will ): array {
		$f    = (array) ( $plan['fields'][ $k ] ?? [] );
		$base = [ 'key' => $k, 'label' => $label, 'will' => $will ];
		if ( $k === 'description' ) {
			$now   = Descriptions::plain( (string) ( $f['current']['html'] ?? '' ) );
			$after = $will !== '' ? Descriptions::plain( (string) ( $plan['raw']['description'] ?? '' ) ) : $now;
			return $base + [ 'kind' => 'text', 'now' => self::marked( $now, $after ), 'after' => self::marked( $after, $now ), 'now_chars' => mb_strlen( $now ), 'after_chars' => mb_strlen( $after ) ];
		}
		if ( $k === 'pictures' ) {
			$gone  = [ 'vetoed' => 'Comes off', 'duplicate' => 'Duplicate, removed' ];
			$fresh = [ 'new' => 'New', 'sharper' => 'Sharper copy' ];
			$now   = array_map( static fn( $p ) => [ 'url' => (string) $p['url'], 'tag' => $will !== '' ? ( $gone[ $p['kind'] ?? '' ] ?? '' ) : '' ], (array) ( $f['current']['images'] ?? [] ) );
			$after = $will !== '' && ! empty( $f['merge']['final'] ) ? array_map( static fn( $p ) => [ 'url' => (string) $p['url'], 'tag' => $fresh[ $p['kind'] ] ?? '' ], (array) $f['merge']['final'] ) : $now;
			return $base + [ 'kind' => 'pictures', 'now' => array_slice( $now, 0, self::EXAMPLE_PICS ), 'after' => array_slice( $after, 0, self::EXAMPLE_PICS ), 'now_n' => count( $now ), 'after_n' => count( $after ) ];
		}
		if ( $k === 'requirements' ) {
			$names = [ 'mac' => 'Mac', 'windows' => 'Windows', 'linux' => 'Linux' ];
			$now   = [];
			$after = [];
			foreach ( $names as $os => $name ) {
				$has = self::flat( $f['current'][ $os ] ?? [] );
				$new = self::flat( $f['proposed'][ $os ] ?? [] );
				$now[]   = $has !== '' ? $name . ': ' . $has : '';
				$after[] = ( ( (array) ( $f['action'] ?? [] ) )[ $os ] ?? '' ) === 'fill' && $will !== '' ? $name . ': ' . $new : end( $now );
			}
			return $base + [ 'kind' => 'lines', 'now' => array_values( array_filter( $now ) ), 'after' => array_values( array_filter( $after ) ) ];
		}
		$now = array_map( [ __CLASS__, 'flat' ], (array) ( $f['current']['items'] ?? [] ) );
		return $base + [ 'kind' => 'lines', 'now' => $now, 'after' => $will !== '' ? array_map( [ __CLASS__, 'flat' ], (array) ( $f['proposed']['items'] ?? [] ) ) : $now ];
	}

	/** Text as sentences, each saying whether $other lacks it: [ [ sentence, changed ], … ]. */
	private static function marked( string $text, string $other ): array {
		$split = static fn( string $s ) => array_values( array_filter( (array) preg_split( '/(?<=[.!?])\s+/u', mb_substr( $s, 0, self::EXAMPLE_CHARS ) ), 'strlen' ) );
		$there = array_flip( $split( $other ) );
		return array_map( static fn( $t ) => [ $t, ! isset( $there[ $t ] ) ], $split( $text ) );
	}

	/** A stored value of any depth as one line of text. */
	private static function flat( $v ): string {
		$v   = (array) $v;
		$out = [];
		array_walk_recursive(
			$v,
			static function ( $x ) use ( &$out ) {
				if ( is_scalar( $x ) && trim( (string) $x ) !== '' ) {
					$out[] = trim( (string) $x );
				}
			}
		);
		return implode( ' · ', $out );
	}

	/** An address on this site. */
	private static function own_address( string $url ): bool {
		return BrandSites::host( $url ) === BrandSites::host( home_url() );
	}

	/** Add YouTube videos the product doesn't have (add-only), kept for Undo. @return int videos added */
	private static function add_videos( int $id, array $urls ): int {
		if ( ! class_exists( '\MMI_Product_Content_Registry' ) ) {
			return 0;
		}
		$have = (array) \MMI_Product_Content_Registry::canonical_value( $id, 'videos' );
		$ids  = array_filter( array_map( [ '\MMI_Product_Content_Registry', 'youtube_id' ], $have ) );
		$new  = [];
		foreach ( array_slice( $urls, 0, self::MAX_VIDEOS ) as $u ) {
			$vid = \MMI_Product_Content_Registry::youtube_id( (string) $u );
			// audit-ok: haystack is one product's videos; loop capped at MAX_VIDEOS
			if ( $vid !== '' && ! in_array( $vid, $ids, true ) ) {
				$ids[] = $vid;
				$new[] = 'https://www.youtube.com/watch?v=' . $vid;
			}
		}
		if ( ! $new ) {
			return 0;
		}
		\MMI_Product_Content_Registry::store( $id, 'videos', array_merge( $have, $new ), 'product-extension' );
		update_post_meta( $id, self::VIDEOS_META, [ 'added' => $new, 'at' => current_time( 'mysql', true ) ] );
		wc_delete_product_transients( $id );
		return count( $new );
	}

	/**
	 * The audio demos of $urls the product doesn't have, one per item: SoundCloud tracks and sets (SoundCloud::key(): a page
	 * address and a player's count once), named by SoundCloud's oEmbed, and files (AudioFile), named by the page ($names,
	 * address → words). @return array<string,array{label:string,value:string}> key → item
	 */
	private static function new_audio( int $id, array $urls, array $names = [] ): array {
		if ( ! class_exists( '\MMI_Product_Content_Registry' ) ) {
			return [];
		}
		$have = self::audio_had( $id );
		$new  = [];
		foreach ( array_slice( $urls, 0, self::MAX_AUDIO ) as $u ) {
			$k = self::audio_key( (string) $u );
			if ( $k === '' || isset( $have[ $k ] ) || isset( $new[ $k ] ) ) {
				continue;
			}
			if ( AudioFile::url( (string) $u ) !== '' ) {
				$new[ $k ] = [ 'label' => AudioFile::label( (string) $u, (string) ( $names[ $u ] ?? '' ) ), 'value' => AudioFile::url( (string) $u ) ];
				continue;
			}
			$title     = SoundCloud::title( (string) $u );
			$new[ $k ] = [ 'label' => $title !== '' ? $title : AudioNames::PLAIN, 'value' => SoundCloud::url( (string) $u ) ];
		}
		return $new;
	}

	/** The keys of the audio demos a product has. @return array<string,true> */
	private static function audio_had( int $id ): array {
		$have = [];
		foreach ( class_exists( '\MMI_Product_Content_Registry' ) ? (array) \MMI_Product_Content_Registry::canonical_value( $id, 'audio' ) : [] as $a ) {
			$k = self::audio_key( (string) ( is_array( $a ) ? ( $a['value'] ?? '' ) : $a ) );
			$have[ $k !== '' ? $k : md5( wp_json_encode( $a ) ) ] = true;
		}
		return $have;
	}

	/** One audio demo's key, a SoundCloud item's or a file's; '' for neither. */
	private static function audio_key( string $url ): string {
		$k = SoundCloud::key( $url );
		return $k !== '' ? $k : AudioFile::key( $url );
	}

	/** Add the audio demos the product doesn't have (add-only; AUDIO_META for Undo). @return int added */
	private static function add_audio( int $id, array $urls, array $names = [] ): int {
		$new = self::new_audio( $id, $urls, $names );
		if ( ! $new ) {
			return 0;
		}
		\MMI_Product_Content_Registry::store( $id, 'audio', array_merge( (array) \MMI_Product_Content_Registry::canonical_value( $id, 'audio' ), array_values( $new ) ), 'product-extension' );
		update_post_meta( $id, self::AUDIO_META, [ 'added' => array_keys( $new ), 'at' => current_time( 'mysql', true ) ] );
		wc_delete_product_transients( $id );
		return count( $new );
	}

	/** Take off the audio demos the extension added last, those still there. @return int taken off */
	private static function undo_audio( int $id ): int {
		$rec = get_post_meta( $id, self::AUDIO_META, true );
		if ( ! is_array( $rec ) || empty( $rec['added'] ) || ! class_exists( '\MMI_Product_Content_Registry' ) ) {
			return 0;
		}
		$drop = array_flip( (array) $rec['added'] );
		$have = (array) \MMI_Product_Content_Registry::canonical_value( $id, 'audio' );
		$keep = array_values( array_filter( $have, static fn( $a ) => ! isset( $drop[ self::audio_key( (string) ( is_array( $a ) ? ( $a['value'] ?? '' ) : $a ) ) ] ) ) );
		\MMI_Product_Content_Registry::store( $id, 'audio', $keep, 'product-extension' );
		delete_post_meta( $id, self::AUDIO_META );
		wc_delete_product_transients( $id );
		return count( $have ) - count( $keep );
	}

	/** Take off the videos the extension added last, those still there. @return int taken off */
	private static function undo_videos( int $id ): int {
		$rec = get_post_meta( $id, self::VIDEOS_META, true );
		if ( ! is_array( $rec ) || empty( $rec['added'] ) || ! class_exists( '\MMI_Product_Content_Registry' ) ) {
			return 0;
		}
		$drop = array_map( [ '\MMI_Product_Content_Registry', 'youtube_id' ], (array) $rec['added'] );
		$have = (array) \MMI_Product_Content_Registry::canonical_value( $id, 'videos' );
		$keep = array_values( array_filter( $have, static fn( $u ) => ! in_array( \MMI_Product_Content_Registry::youtube_id( (string) $u ), $drop, true ) ) );
		\MMI_Product_Content_Registry::store( $id, 'videos', $keep, 'product-extension' );
		delete_post_meta( $id, self::VIDEOS_META );
		wc_delete_product_transients( $id );
		return count( $have ) - count( $keep );
	}

	/** A maker's page address: http(s), not this site, not an account/cart area, without its #fragment. @return string|\WP_Error */
	private static function page_url( string $raw ) {
		$url  = esc_url_raw( trim( $raw ), [ 'http', 'https' ] );
		$host = BrandSites::host( $url );
		if ( $host === '' ) {
			return new \WP_Error( 'mmpt_ext_url', 'Not a web page address.' );
		}
		if ( $host === BrandSites::host( home_url() ) ) {
			return new \WP_Error( 'mmpt_ext_own', 'This is the store’s own site. Open a product’s page here, or a maker’s page, to use the panel.' );
		}
		if ( preg_match( self::PRIVATE_PATH, (string) wp_parse_url( $url, PHP_URL_PATH ) . '/' ) ) {
			return new \WP_Error( 'mmpt_ext_private', 'This looks like an account, cart or sign-in page. The extension never stores those, so your own details stay off the store.' );
		}
		return (string) strtok( $url, '#' );
	}

	/** The store's name, as the panel's headings show it (its site title, else its host). */
	private static function store_name(): string {
		$name = trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		return $name !== '' ? $name : self::store_host();
	}

	/** The store's host, for "Open on …" and "Preview on …". */
	private static function store_host(): string {
		return (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/* ── This module's part of the extension ─────────────────────────── */

	/**
	 * Product Data's files in the extension (MMI_Browser_Extension carries them under parts/product-data/): this plugin's
	 * browser-extension/ folder, and the live mapper's scripts from assets/js (BUNDLED, one source). From this plugin, or
	 * from $root, another copy of it (a pushed commit exported from git, for the Chrome Web Store package).
	 * @return array<string,string> path in the part => file
	 */
	public static function extension_files( string $root = '' ): array {
		$base = $root !== '' ? trailingslashit( $root ) : dirname( __DIR__, 3 ) . '/';
		$out  = \MMI_Browser_Extension::folder_files( $base . 'browser-extension/' );
		foreach ( self::BUNDLED as $f ) {
			$out[ $f ] = $base . 'includes/product-data/assets/js/' . $f;
		}
		return $out;
	}
}
