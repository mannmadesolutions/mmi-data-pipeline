/**
 * MannMade extension, Product Data part: the panel on a maker's page, put there by the toolbar button (a second click hides it).
 *
 * The server describes the panel (ExtBridge::panel(), protocol 2): notices, sections of rows and actions, and for a
 * product that uses this page, its before/after with what can be done here. This script only draws it, as text, in a
 * closed shadow root, so the maker's styles can't reach it and its styles can't reach the page. Links open only on
 * the store's own site. Every call goes through the service worker, which holds the login.
 *
 * Actions: Store this page, Write to this product and picked pictures send the page as Chrome shows it now (pop-ups
 * you closed stay closed, script-drawn parts are there; page-copy.js). Pick a part on this page opens the live
 * mapper (mapper.js); Pick pictures and videos opens the picker (pictures.js). While a write or the picture runner
 * is under way, the panel asks again every few seconds (`poll`). Protocol 3: × on a new picture keeps it off the
 * product (veto); Link this page to a product… searches the site's brands' products (a verified page is replaced
 * only on a second click); Next product with work on this site opens that product's page in this tab, and the
 * panel opens on that product at the next click of the toolbar button; Send this site runs send.js here, its
 * progress and Stop in the panel. Protocol 4 (Site mode, plan §13): on a home, listing or unused page the server adds
 * the site overview (its page list, layouts and work); More shows it on a product page too; a layout's row opens a
 * page of it in this tab (go); "Read its page list in this browser" runs send.js for the list only. Protocol 5 (plan
 * §13 S2b): a section's `links` (Preview and Open on the store, under the product's name), and layout actions: a
 * layout part's plan asked in slices with its progress on the button, then its Write, Undo and Confirm. Protocol 8:
 * Start this site's map (a site with none), its progress in the site section until its layouts show. Protocol 6
 * (owner 2026-11-02: "have '.row' in the extension be clickable for the same feature(s)"): a row with an action and a
 * `hint` is clickable as a whole (and by keyboard) and opens picking for its part, the mapper or the picker, in place
 * of the Pick buttons.
 *
 * Protocol 9 (owner 2026-11-04: warnings "too complicated to be displayed in this manner", the commit bar, section buttons
 * and footer "have competing actions", the dots unclear): one footer holds everything that acts, the commit first and
 * the rest in More, each with a line saying what it does. A part says its state in words, and what can be put back is
 * listed under the parts. Committing goes through the review, a larger sheet beside the panel, shown and hidden from the
 * footer: what would happen to the products, outcome by outcome, each with its products and an example of one of them
 * (ExtBridge::example(): the product now and after, Preview on the store, its page). Nothing is written until Commit
 * in the review. Picking is the rows' alone: one-off pictures for one product open from inside the row's picking.
 *
 * Protocol 11 (owner 2026-11-14, Sick Noise Instruments: from Makers' ↗ the maker's home page gave "little direction
 * regarding what should come next"): the server puts the site's map steps first (MapSteps), the next one as a button.
 * A step on another of the site's pages opens it in this tab (gopick: the service worker carries the part over the
 * load) and the mapper opens there on the step's part, saving for the whole site (scope).
 *
 * Protocol 12 (owner 2026-11-15: "omit '.row.pick' if they don't exist in the vendor product URL template … a 'Commit
 * vendor product map' button for whatever template the user is working on with a summary"): on a page of a layout, the
 * server adds the layout's map (LayoutMaps): each part's row picks it (the mapper, saving for the layout) and, where its
 * pages lack it, says so in one click (`also`: layoutnone); Commit vendor product map (layoutcommit) asks again on the
 * button before it commits. The footer's commit keeps This product only there.
 *
 * Protocol 13 (owner 2026-11-15, on STARDRIFT: the product box and "Layout A's map" listed the same parts, the row's
 * tick's purpose was unclear, "Next for this site's map" repeated a part): on a product's page each part is listed once
 * (`parts`), as This product or its layout's map sees it (`scopes`, a switch), grouped by what happens to it (`groups`,
 * the quiet ones folded). The header is the product, with Preview and Open; `check` (is this its page) sits under it;
 * the site map's steps are one line (`progress`), their part's row tagged. One footer commit follows the switch: this
 * product's changes through their review, where a part is left out (no ticks), or the layout's map through a review of
 * what committing it writes. A row that opens the mapper says where its pick is saved.
 *
 * A part's row carries its criteria's selector (`sel`): hovered or focused, what it reads is outlined on the page and
 * brought into view if it is out of sight (owner 2026-11-04: "why don't the corresponding DOM element get highlighted?").
 * A row with no pick here (none, or it finds nothing on this page) carries the two ends of the text read (`find`):
 * what holds both is outlined, so the outline shows what was read, not only what was picked. A description carries each of
 * its blocks' ends (`ends`) and is outlined by them, so what the reader left out of it stays outside (readBoxes()).
 *
 * Open until the owner closes it (owner 2026-11-02): the panel reports open / folded to the service worker, which puts
 * it back on the next page of a site Chrome allows; "Keep it open as you browse" asks Chrome for the site.
 *
 * Nothing is stored from a bot check (the server refuses it as well), and form values never leave the page.
 */
( function () {
	'use strict';

	/** This copy can still reach the extension: a copy from before the extension reloaded itself can't. */
	const alive = () => {
		try {
			return !! chrome.runtime.id;
		} catch ( e ) {
			return false;
		}
	};
	// The build the service worker runs (it says so with every injection): a copy from another build is replaced.
	const BUILD = window.__mmiExtStart ? String( window.__mmiExtStart.build || '' ) : '';
	// The store the extension is connected to (the service worker says so with the build): { origin, base }. The live
	// mapper's bridge (mapper.js) reads it here too.
	if ( window.__mmiExtStart && window.__mmiExtStart.store ) {
		window.__mmiExtStore = window.__mmiExtStart.store;
	}
	const was = window.__mmiExtPanel;
	if ( was && was.alive() && was.build === BUILD ) {
		delete window.__mmiExtStart;
		was.toggle();
		return;
	}
	if ( was && was.dispose ) {
		was.dispose(); // the copy from before the extension updated itself
	}

	const STORE = window.__mmiExtStore || {};
	const STORE_HOST = STORE.origin ? new URL( STORE.origin ).hostname.replace( /^www\./, '' ) : 'the store';
	const HOST_TAG = 'mmi-product-data-panel';
	document.querySelectorAll( HOST_TAG ).forEach( ( e ) => e.remove() ); // an old copy's box, whatever became of its script
	const MESSAGES = {
		loading: 'Reading what the store knows about this page…',
		storing: 'Storing the page as you see it…',
		writing: 'Storing the page and starting the write…',
		undoing: 'Putting it back…',
		opening: 'Opening…',
		working: 'Working…',
		finding: 'Finding the next product…',
		loadingSite: 'Reading the site…',
		backTo: '‹ %s',
		starting: 'Starting…',
		keepOpen: 'Keep it open as you browse',
		going: ' Opening its page: click MannMade in the toolbar there to carry on.',
		goingPick: 'Opening the page: the mapper opens there on this part. If it doesn’t, click MannMade in the toolbar there.',
		vetoing: 'Keeping it off…',
		searching: 'Searching…',
		noMatch: 'No product of this site’s brands matches.',
		linking: 'Linking…',
		stop: 'Stop',
		searchLabel: 'Find a product',
		openWorkbench: 'Open in the Product Workbench',
		wall: 'This is the site’s bot check, not its page, so nothing was sent. If you get through it yourself, try again.',
		stored: 'Stored under %n address(es): %t characters of text and %i pictures the readers can use.',
		kept: 'Not stored: the copy the store has reads more (%t characters, %i pictures) than this page as shown. Close anything covering the page or open its hidden parts, then store it again.',
		checked: 'Checked, nothing stored: it would be stored under %n address(es), with %t characters of text and %i pictures.',
		writeStarted: 'Writing to this product. This panel says when it’s done.',
		connect: 'Connect this browser',
		retry: 'Try again',
		stockOn: `Stock on ${ STORE_HOST }`,
		lookElse: 'Look for it elsewhere:',
		lookShops: 'Shops',
		lookSearch: 'Search ↗',
		lookShopHelp: 'Searches the shop you choose in a new tab, with this product in hand.',
		layoutHere: 'This page’s',
		marking: 'Marking…',
		closePanel: 'Hide the panel',
		minimize: 'Fold the panel',
		open: 'Product Data',
		failed: 'Something went wrong.',
		reloaded: 'The extension was reloaded. Reload this page, then click the button again.',
		orphaned: 'The MannMade extension was updated or reloaded, so this panel stopped following the store: what it shows may be out of date. Reload this page to carry on (work on the server goes on either way).',
		reloadPage: 'Reload this page',
		lostTouch: 'Couldn’t reach the store at %t, so what this panel shows may be out of date. Trying again in %s seconds.',
		checkedAt: 'Checked %t.',
		reviewChanges: [ 'Review 1 change to this product', 'Review %n changes to this product' ],
		noChanges: 'Nothing to commit to this product',
		commitParts: [ 'Commit 1 part to this product', 'Commit %n parts to this product' ],
		allLeftOut: 'Every part is left out',
		leaveOut: 'Leave out',
		putIn: 'Put back in',
		rowLeaveOut: 'Leave it out of the commit',
		chipLeftOut: 'Left out',
		chipWill: 'Will change',
		rowPutIn: 'Put it back in the commit',
		rowLeftOut: 'Left out: committing this product won’t touch it. The review shows the same.',
		leftOutCard: 'Left out: this commit doesn’t touch it.',
		scopeLabel: 'Show the parts for',
		stepOf: 'Site map · step %n of %t',
		stepRow: 'It’s the part tagged %t below.',
		allSteps: 'All steps',
		hideSteps: 'Hide the steps',
		fieldOpen: 'Open this part: put back the last change, or say it isn’t here',
		pickReader: 'Reader',
		pickMine: 'My pick',
		pickSwitch: 'What reads this part',
		sharingSwitch: 'Show the panel for',
		pickMineHelp: 'Opens the picker: click the part on the page.',
		tierFix: 'Not right',
		tierOk: 'OK',
		galWill: 'Committing this product gives it the pictures as set here.',
		galOff: 'Comes off',
		galNew: 'New',
		hasTitle: 'What it has',
		hasOn: 'On this page',
		hasOff: 'Not on this page',
		hasFind: 'Show it on the page',
		pickPlayers: 'Pick videos for this product',
		pickPlayersHelp: 'Opens the video picker for this product only. Its Browse button lets you press a Watch or Play button first.',
		pickAudio: 'Pick audio demos for this product',
		pickAudioHelp: 'Opens the audio demo picker for this product only. Its Browse button lets you press a Listen or Play button first.',
		hasAway: 'Not on this page as shown. If a button opens it (a video’s Watch or Play), press that, then point here again.',
		waitPages: '%d of %t pages read',
		reqWords: 'The products whose title has',
		reqHelp: 'Separate several names with commas. Those products read their system requirements from this page instead of their own; add or leave out single products on their own pages, or in the Workbench.',
		reqMatch: '%n of the site’s %t products, such as: %s',
		reqMore: ' (and %m more)',
		reqNone: 'None of the site’s products has these words in its title.',
		reqSave: 'Use this page for %n products',
		reqSaving: 'Saving…',
		sheetMap: '%l’s map: what committing it does',
		mapNote: 'Afterwards, Makers → Fill → Last fills lists what it wrote, with Undo.',
		reviewProduct: 'This product',
		reviewLayout: '%l’s %n products',
		reviewSite: 'All %n on this site',
		reviewOf: 'Review what a commit does to: %s',
		more: 'More actions',
		keyToggle: 'What the labels mean',
		undoHead: 'Can be put back',
		sheetLabel: 'Review',
		sheetProduct: 'What committing does to this product',
		sheetLayout: 'What committing does to %l’s %n products',
		sheetSite: 'What committing does to the site’s %n products',
		theSite: 'the site',
		proposed: 'Proposed:',
		proposalsHead: 'Proposed pages waiting (%n)',
		proposalNow: 'Now: %t',
		proposalNoPage: 'No page yet',
		reject: 'Reject',
		sheetSub: 'Nothing has been written. This only shows what Commit would do.',
		hide: 'Hide the review',
		close: 'Close',
		settings: 'Settings',
		settingsBack: 'Back',
		cancel: 'Cancel',
		looked: [ 'Looked at 1 minute ago.', 'Looked at %n minutes ago.' ],
		lookAgain: 'Look again',
		lookingPart: 'Looking at %p: %n of %t products…',
		lookingStart: 'Looking at %p…',
		lookingSlow: 'This can take a few minutes the first time. You can hide the review and keep working: it goes on.',
		outOf: '%n of %t products change',
		toneChange: 'Will change',
		toneLook: 'Worth a look',
		toneSame: 'No change',
		exampleOne: 'See an example',
		showProducts: 'List the %n products',
		hideProducts: 'Hide the list',
		showAll: 'Show all %n',
		seeIt: 'See it',
		hideIt: 'Hide it',
		stays: `Current %l on ${ STORE_HOST }`,
		nowChars: 'Now · %n characters',
		afterChars: 'After the commit · %n characters',
		nowCount: 'Now · %n',
		afterCount: 'After the commit · %n',
		none: 'Nothing',
		changedKey: 'Highlighted text differs between the two.',
		willWrite: 'A commit writes this.',
		willReview: 'A commit sends this to Review. The product doesn’t change until it’s approved.',
		willNot: 'A commit leaves this as it is.',
		previewOn: `Preview on ${ STORE_HOST }`,
		openOn: `Open on ${ STORE_HOST }`,
		openPage: 'Open its page',
		linkedPage: 'Linked vendor URL',
		notIncluded: 'Not in this commit: %p. They have no pick of %l’s own, so they can’t go to its products. Click the part and save a pick for %l.',
		noneToCommit: 'None of these parts has a pick of %l’s own, so nothing can go to its products. Click a part and save a pick for %l.',
		commitProduct: 'Commit to this product',
		commitLayout: [ 'Commit to 1 product', 'Commit to %n products' ],
		commitNoChange: 'Nothing to commit',
		commitNote: 'Afterwards, Undo in the panel puts back what it changed.',
		commitNoteProduct: 'Commit stores this page as you see it, then writes these parts. Afterwards, Undo in the panel puts back what it changed.',
		typeIt: 'Type it instead',
		itsRight: 'It’s right',
		openOnly: 'Open',
		notIts: 'Not its page…',
		unsure: 'Undo',
		confirmed: 'You said this is its page.',
		noPublish: 'Maker doesn’t publish it',
		noPublishHelp: 'Removes its vendor URL. It keeps what it has, and nothing reads a page for it until a person sets one.',
		noPublishGo: 'Confirm: remove its vendor URL',
		rightHead: 'The right page',
		likely: 'Likely:',
		usePage: 'Use this page',
		use: 'Use',
		paste: 'Or paste its address',
		pasteFirst: 'Paste its address',
		findIt: 'Or find it on the site ↗',
		findHelp: 'A Link this URL button follows you there.',
		noPage: 'No page exists?',
		handOn: 'Finding the page for %t',
		handUse: 'Link this URL',
		handPics: 'Picking pictures for %t',
		handPick: 'Pick pictures on this page',
		handVideos: 'Picking videos for %t',
		handPickVideos: 'Pick videos on this page',
		handAudio: 'Picking audio demos for %t',
		handPickAudio: 'Pick audio demos on this page',
		handReq: 'Looking for the system requirements of %t: select them on the page, then take them in its row below.',
		handRead: 'Reading about %t. Nothing is taken from a shop’s text.',
		handDone: 'Done',
		heldWait: `Getting it from ${ STORE_HOST }…`,
		heldNoPicture: 'No picture yet',
		heldNoText: 'No description yet.',
		heldFail: `${ STORE_HOST } didn’t answer. Hover again to retry.`,
		handOff: 'Stop',
		handBackup: 'Use this page for it',
		handSearch: 'Open the page that has it: %t stays in hand there.',
		backupSelect: 'Select the lines on the page first (drag over them), then press this again.',
		backupTake: 'Add these to the product',
		backupLeave: 'Leave it',
		backupNow: 'Now',
		backupAfter: 'With these',
		// What another window is in the middle of (working()), as its own words for it.
		at: {
			map: 'picking %p for %l',
			pictures: 'choosing pictures for %t',
			block: 'marking %t on its page',
			review: 'reviewing what changes on %t',
			gallery: 'arranging the pictures of %t',
			layoutmap: 'reviewing the commit of %l',
			assign: 'setting which page each product has',
		},
		atSite: 'the whole site',
		atLayout: 'Layout %l',
		atProduct: 'this product',
		elsewhere: 'Another window is %w (%u).',
		elsewhereAsk: 'Another window is already %w (%u).',
		goThere: 'Go to that window',
		moveHere: 'Move it here',
		moveHelp: 'Closes the mapper there. What was picked and not saved yet opens here.',
		openToo: 'Open it here too',
		openTooHelp: 'Both can work. The one that commits second is told what changed first.',
		movedAway: 'The mapper was moved to another window, with what was picked here.',
		handOpened: 'Opened in a new tab. If the panel isn’t there, click MannMade in the toolbar.',
		openIt: 'Open ↗',
		changeBrand: 'Change brand',
		brandHead: 'Which brand is it?',
		brandFind: 'Type a brand’s name',
		brandNone: 'No brand has that name. Brands are added on the Product Data page.',
		siteHead: 'Its maker’s site',
		sitePaste: 'Paste the site’s address',
		noSite: 'This brand has no maker site',
		noSiteGo: 'Click again to confirm',
		addSite: 'Add %h as %b’s site',
		makeSite: 'Make %h its brand website',
		alsoSite: 'Add %h as another of its sites',
		siteUse: 'Make it its brand website',
		siteAlso: 'Add as another site',
		siteAndUse: 'Add %h to %b’s sites and use this page',
		siteMain: 'brand website',
		siteEdit: 'Change its brand website…',
		siteList: '%b’s sites',
		siteType: 'Its brand website’s address',
		siteOff: 'Remove',
		siteOffGo: 'Click again to remove',
		siteOther: 'Set it for another brand…',
		siteFind: 'Which brand’s site is this?',
		linkedUndo: 'Undo',
		linkedOpen: 'Open it to commit ↗',
		putBack: 'Put it back',
		sheetLinks: 'Are this site’s products linked to the right pages?',
		linksSub: 'Compared by title and address. It’s evidence, not a verdict: a right page with a short title rates low too.',
		linksCounts: '%l to check of %t products. %c confirmed by you.',
		linksWaiting: ' %w more are being compared: look again in a minute.',
		linksNone: 'Nothing doubtful on this site.',
		pageSays: 'Its page: “%t”',
		pageIs: 'Linked vendor page title - “%t”.',
		save: 'Save',
		saving: 'Saving…',
		goesLive: 'Committing also puts this pick in use on %l’s pages from now on, on products that don’t change today too.',
		committing: 'Committing %p…',
	};
	const CSS = `
		:host { all: initial; }
		* { box-sizing: border-box; }
		.p { position: fixed; top: 12px; right: 12px; bottom: 12px; width: min(var(--mmi-dw, 380px), calc(100vw - 24px)); display: flex; flex-direction: column; background: #fff; color: #1d2327; border: 1px solid #c3c4c7; border-radius: 8px; box-shadow: 0 8px 28px rgba(0,0,0,.18); font: 13px/1.45 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; z-index: 2147483647; overflow: hidden; }
		.p[hidden], .pill[hidden] { display: none; }
		/* Docked as the extension's setting says (dock.js): the side, and the width or height dragged at the inner edge.
		   The review, the held product's card and the folded pill go where the panel leaves room. */
		:host([data-dock="left"]) .p { right: auto; left: 12px; }
		:host([data-dock="top"]) .p, :host([data-dock="bottom"]) .p { left: 12px; width: auto; height: min(var(--mmi-dh, 320px), calc(100vh - 24px)); }
		:host([data-dock="top"]) .p { bottom: auto; }
		:host([data-dock="bottom"]) .p { top: auto; }
		:host([data-dock="left"]) .sh { right: auto; left: calc(var(--mmi-dw, 380px) + 24px); }
		:host([data-dock="top"]) .sh, :host([data-dock="bottom"]) .sh { left: 12px; right: 12px; width: auto; }
		:host([data-dock="top"]) .sh { top: min(calc(var(--mmi-dh, 320px) + 24px), calc(100vh - 160px)); }
		:host([data-dock="bottom"]) .sh { bottom: min(calc(var(--mmi-dh, 320px) + 24px), calc(100vh - 160px)); }
		:host([data-dock="left"]) .held { right: auto; left: calc(var(--mmi-dw, 380px) + 24px); }
		:host([data-dock="top"]) .held, :host([data-dock="bottom"]) .held { right: 12px; width: min(320px, calc(100vw - 24px)); max-height: calc(100vh - var(--mmi-dh, 320px) - 48px); }
		:host([data-dock="top"]) .held { top: calc(var(--mmi-dh, 320px) + 24px); }
		:host([data-dock="bottom"]) .held { bottom: calc(var(--mmi-dh, 320px) + 24px); }
		:host([data-dock="left"]) .pill { right: auto; left: 12px; }
		:host([data-dock="top"]) .pill { bottom: auto; top: 12px; }
		.peek { position: fixed; inset: 0; pointer-events: none; z-index: 2147483646; }
		.peek i { position: fixed; box-sizing: border-box; border: 3px solid var(--mmi-peek); border-radius: 2px; background: var(--mmi-peek-fill); }
		.peek i[hidden] { display: none; }
		.hd { display: flex; align-items: flex-start; gap: 8px; padding: 12px 12px 10px 14px; border-bottom: 1px solid #dcdcde; background: #f6f7f7; }
		.hd .t { flex: 1; min-width: 0; }
		.hd h1 { margin: 0; font-size: 14px; font-weight: 600; overflow-wrap: anywhere; }
		.hd h1 a { color: inherit; text-decoration: none; }
		.hd h1 a:hover { color: var(--mmi-accent); text-decoration: underline; }
		.hd .s { margin-top: 2px; color: #646970; font-size: 12px; overflow-wrap: anywhere; }
		.ib { flex: none; width: 26px; height: 26px; border: 1px solid transparent; border-radius: 4px; background: transparent; color: #50575e; font-size: 16px; line-height: 1; cursor: pointer; }
		.ib[aria-pressed="true"] { border-color: var(--mmi-accent-line); background: var(--mmi-accent-soft); color: var(--mmi-accent); }
		.set { padding: 12px 0; border-top: 1px solid #f0f0f1; }
		.set label { display: flex; align-items: center; justify-content: space-between; gap: 12px; font-weight: 600; cursor: pointer; }
		.set input { position: relative; flex: none; width: 36px; height: 20px; margin: 0; border-radius: 10px; background: #8c8f94; appearance: none; cursor: pointer; transition: background .15s; }
		.set input::after { content: ""; position: absolute; top: 2px; left: 2px; width: 16px; height: 16px; border-radius: 50%; background: #fff; transition: transform .15s; }
		.set input:checked { background: var(--mmi-accent); }
		.set input:checked::after { transform: translateX(16px); }
		.set input:focus-visible { outline: 2px solid var(--mmi-accent); outline-offset: 2px; }
		.set input:disabled { opacity: .6; cursor: default; }
		.set p { margin: 6px 0 0; color: #50575e; font-size: 12.5px; }
		.ib:hover, .ib:focus-visible { border-color: #c3c4c7; background: #fff; outline: none; }
		.bd { flex: 1; overflow-y: auto; padding: 12px 14px; }
		.n { margin: 0 0 10px; padding: 8px 10px; border-left: 4px solid var(--mmi-accent-line); background: var(--mmi-accent-soft); }
		.n.warn { border-color: #dba617; background: #fcf9e8; }
		.n.error { border-color: #d63638; background: #fcf0f1; }
		.n.ok { border-color: var(--mmi-accent); background: var(--mmi-accent-soft); }
		.n button { margin-top: 6px; }
		.n .nl { display: flex; flex-wrap: wrap; gap: 0 8px; }
		.sec { margin: 0 0 14px; }
		.sec.product { padding: 10px 12px; border: 1px solid #c3c4c7; border-radius: 6px; background: #fbfbfc; }
		h2 { margin: 0 0 6px; font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; color: #50575e; }
		.sec.product h2 { text-transform: none; letter-spacing: 0; font-size: 13.5px; color: #1d2327; }
		.sec.fd { padding-bottom: 8px; border-bottom: 1px solid #dcdcde; }
		.sec.fd > h2 { display: flex; align-items: center; gap: 8px; margin-bottom: 2px; }
		.sec.fd > h2 .chip { text-transform: none; letter-spacing: 0; }
		.sec.fd > h2 a.go { flex: none; }
		.tg { display: flex; flex: 1; align-items: baseline; gap: 6px; min-width: 0; padding: 3px 0; border: 0; background: none; color: inherit; font: inherit; letter-spacing: inherit; text-transform: inherit; text-align: left; cursor: pointer; }
		.tg:hover .tt { color: var(--mmi-accent); }
		.tg:focus-visible { outline: 2px solid var(--mmi-accent); outline-offset: 2px; border-radius: 3px; }
		.tg .ar { flex: none; width: 10px; color: #646970; font-size: 10px; }
		.sum { margin: 0 0 6px 16px; font-size: 12px; color: #646970; }
		.grp { margin: 6px 0 0; }
		.grp > .tg { font-size: 11.5px; font-weight: 600; color: var(--mmi-accent-ink); }
		.grp.g-hand > .tg { color: #6d5100; }
		.grp.g-blocked > .tg { color: #a12224; }
		.grp > .row:first-of-type { border-top: 1px solid #f0f0f1; }
		.sec .find { margin: 4px 0 6px; }
		h2 a { color: var(--mmi-accent); text-decoration: none; }
		h2 a:hover { text-decoration: underline; }
		.lks { display: flex; flex-wrap: wrap; gap: 2px 14px; margin: -2px 0 6px; font-size: 12px; }
		.lks a { color: var(--mmi-accent); text-decoration: none; }
		.lks a:hover { text-decoration: underline; }
		.hd .lks { margin: 4px 0 0; }
		.hd .s a, .hd .s .lk { color: var(--mmi-accent); font-size: inherit; text-align: left; vertical-align: top; text-decoration: none; overflow-wrap: anywhere; }
		.hd .s a:hover { text-decoration: underline; }
		.chk { margin: 0 0 12px; padding: 2px 10px; border: 1px solid #dcdcde; border-radius: 6px; }
		.pg { margin: 0 0 12px; padding: 8px 10px; border-radius: 6px; background: var(--mmi-accent-soft); font-size: 12px; }
		.pg .pt { display: flex; justify-content: space-between; gap: 8px; color: #50575e; font-weight: 600; }
		.pg .pt a { color: inherit; text-decoration: none; }
		.pg .pt a:hover { text-decoration: underline; }
		.pg .bar { height: 4px; margin: 6px 0; border-radius: 2px; background: var(--mmi-accent-track); overflow: hidden; }
		.pg .bar i { display: block; height: 100%; background: var(--mmi-accent); }
		.pg .stt { font-size: 13px; font-weight: 600; }
		.pg .v { color: #50575e; }
		.pg .sd { margin-top: 8px; padding-top: 8px; border-top: 1px solid var(--mmi-accent-track); }
		.pg ol { margin: 8px 0 0 18px; padding: 0; color: #50575e; }
		.pg li.done { text-decoration: line-through; } .pg li.now { color: #1d2327; font-weight: 600; }
		.pg li + li { margin-top: 2px; }
		.pg li .lk { font-weight: inherit; text-align: left; vertical-align: top; } .pg li.done .lk { color: inherit; text-decoration: inherit; }
		.pg li .lk:hover { text-decoration: underline; }
		.sw { display: flex; margin: 0 0 6px; border: 1px solid var(--mmi-accent); border-radius: 6px; overflow: hidden; }
		.sw button { flex: 1; min-height: 30px; padding: 0 8px; border: 0; background: #fff; color: var(--mmi-accent); font: inherit; font-weight: 600; cursor: pointer; }
		.sw button + button { border-left: 1px solid var(--mmi-accent); }
		.sw button[aria-pressed="true"] { background: var(--mmi-accent); color: #fff; }
		.shp { margin: 0 0 10px; padding: 8px 10px; border: 1px solid var(--mmi-accent-line); border-radius: 6px; background: var(--mmi-accent-soft); }
		.shp .v { margin: 0 0 6px; color: #1d2327; font-weight: 600; }
		.shp .sw { margin: 0; }
		.shp .sw button { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
		.shp select { width: 100%; min-height: 30px; padding: 0 6px; border: 1px solid var(--mmi-accent); border-radius: 6px; background: #fff; color: #1d2327; font: inherit; }
		.shp select:focus-visible { outline: 2px solid var(--mmi-accent); outline-offset: 1px; }
		.more.st { padding: 0 0 8px; }
		/* Protocol 14: the parts as a form, one order whatever their outcome; a row opens for its controls. */
		.meter { margin: 0 0 8px; color: #50575e; font-size: 12px; }
		.meter .bar, .wt .bar { height: 6px; margin: 4px 0 0; border-radius: 3px; background: var(--mmi-accent-track); overflow: hidden; }
		.meter .bar i, .wt .bar i { display: block; height: 100%; background: var(--mmi-accent); transition: width .4s ease; }
		.wt { margin: 0 0 12px; padding: 8px 10px; border: 1px solid #f0d78a; border-left: 4px solid #dba617; border-radius: 6px; background: #fcf9e8; font-size: 12px; }
		.wt .wh { display: flex; justify-content: space-between; gap: 8px; font-weight: 600; }
		.wt .wh b { font-size: 13px; }
		.wt .bar { background: #f1e3b0; } .wt .bar i { background: #b58a00; }
		.wt .v { margin-top: 4px; color: #50575e; }
		.wt .nw { margin-top: 4px; color: #1d2327; }
		.wt .pc { margin-top: 2px; color: #50575e; }
		.wt.is-stalled { border-color: #f0b8b8; border-left-color: #d63638; background: #fcf0f1; }
		.wt.is-held { border-color: #c3c4c7; border-left-color: #2271b1; background: #f6f7f7; }
		.wt.is-held .bar { background: #dcdcde; } .wt.is-held .bar i { background: #2271b1; }
		.wt .wa { display: flex; gap: 8px; margin-top: 8px; }
		.rqf { margin: 8px 0 0; display: grid; gap: 6px; }
		.rqf label { display: grid; gap: 4px; font-weight: 600; }
		.rqf input { font: inherit; padding: 4px 6px; border: 1px solid #8c8f94; border-radius: 4px; }
		.rqf .rqm { color: #1d2327; }
		.rqf .b { justify-self: start; }
		.wt.is-stalled .pc { color: #8a2424; font-weight: 600; }
		.shb .wt { font-size: 13px; }
		.frm { margin: 0 0 10px; border-top: 1px solid #f0f0f1; }
		.row.fld { margin: 0 -6px; padding: 7px 6px; border-radius: 4px; cursor: pointer; }
		.row.fld:hover, .row.fld:focus-visible { background: var(--mmi-accent-soft); outline: none; box-shadow: inset 0 0 0 1px var(--mmi-accent-line); }
		.row.fld.open { background: var(--mmi-accent-soft); box-shadow: inset 3px 0 0 var(--mmi-accent); cursor: default; }
		.row.fld .cv { flex: none; width: 12px; color: var(--mmi-accent); font-size: 11px; line-height: 18px; }
		.row.fld .lh .l { flex: 1; }
		.fc { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
		.fc button.b { min-height: 26px; padding: 0 10px; font-size: 12px; }
		.fc button.b.on { border-color: #8c8f94; color: #50575e; }
		.fc .hs { flex-basis: 100%; color: #50575e; font-size: 12px; }
		.shh .pv { display: inline-block; margin-top: 4px; color: var(--mmi-accent); font-size: 13px; text-decoration: none; }
		.shh .pv:hover { text-decoration: underline; }
		.tag { flex: none; margin-left: auto; padding: 1px 6px; border-radius: 10px; background: var(--mmi-accent); color: #fff; font-size: 11px; font-weight: 600; line-height: 16px; }
		.tag + .chip { margin-left: 0; }
		.pc > h3 .lk { font-size: 13px; font-weight: 400; }
		.pc.out > h3 { color: #646970; }
		.row { display: flex; gap: 8px; padding: 6px 0; border-bottom: 1px solid #f0f0f1; }
		.row:last-of-type { border-bottom: 0; }
		.lh { display: flex; align-items: flex-start; justify-content: space-between; gap: 8px; }
		.chip { flex: none; padding: 1px 8px; border-radius: 10px; background: #f0f0f1; color: #50575e; font-size: 11px; font-weight: 600; line-height: 16px; white-space: nowrap; }
		.chip.change { background: var(--mmi-accent-tint); color: var(--mmi-accent-ink); }
		.chip.ok { background: #e6f4ea; color: #1e6b34; }
		.chip.ok::before { content: '✓ '; }
		.chip.missing { background: #fbe3e4; color: #a12224; }
		.chip.missing::before { content: '✗ '; }
		.ps { display: inline-flex; flex: none; border: 1px solid #c3c4c7; border-radius: 10px; overflow: hidden; }
		.ps button { padding: 0 8px; border: 0; background: #fff; color: #50575e; font: inherit; font-size: 11px; line-height: 18px; cursor: pointer; }
		.ps button + button { border-left: 1px solid #c3c4c7; }
		.ps button[aria-pressed="true"] { background: var(--mmi-accent); color: #fff; cursor: default; }
		.ps button:not([aria-pressed="true"]):hover { background: var(--mmi-accent-soft); }
		.grp.g-fix > .tg { color: #a12224; }
		.chip.review, .chip.look { background: #fbf0c9; color: #6d5100; }
		.row > div { min-width: 0; flex: 1; }
		.row .l { font-weight: 600; overflow-wrap: anywhere; }
		.row a.l, .row button.l { color: var(--mmi-accent); text-decoration: none; }
		.row button.l { padding: 0; border: 0; background: none; font: inherit; font-weight: 600; text-align: left; cursor: pointer; }
		.row a.l:hover, .row button.l:hover { text-decoration: underline; }
		.row .v { color: #50575e; font-size: 12px; overflow-wrap: anywhere; }
		.row .v a { color: var(--mmi-accent); text-decoration: underline; }
		.row.pick, .row.shows { margin: 0 -6px; padding: 6px; border-radius: 4px; }
		.row.pick { cursor: pointer; }
		.row.pick:hover, .row.pick:focus-visible, .row.shows:hover { background: var(--mmi-accent-soft); outline: none; box-shadow: inset 0 0 0 1px var(--mmi-accent-line); }
		.row.pick .go { display: block; margin-top: 2px; color: var(--mmi-accent); font-size: 12px; }
		.row .b.also { margin: 4px 6px 0 0; padding: 2px 8px; font-size: 12px; }
		.lo { display: flex; flex-wrap: wrap; align-items: center; gap: 2px 12px; margin-top: 6px; color: #50575e; font-size: 12px; }
		.lo .lshop { display: inline-flex; align-items: center; gap: 6px; }
		.lo select { min-height: 24px; max-width: 160px; padding: 0 4px; border: 1px solid #8c8f94; border-radius: 4px; background: #fff; color: #1d2327; font: inherit; font-size: 12px; }
		.lo select:focus-visible { outline: 2px solid var(--mmi-accent); outline-offset: 1px; }
		/* The layouts of a site, one chosen at a time. */
		.lyt { margin: 8px 0 12px; }
		.lyt .ph { margin-bottom: 6px; color: #1d2327; font-size: 12px; font-weight: 600; }
		.lyt .pk { display: grid; grid-template-columns: repeat(auto-fill, minmax(104px, 1fr)); gap: 6px; }
		.lyt .pk button { display: grid; gap: 1px; justify-items: start; padding: 6px 8px; border: 1px solid #c3c4c7; border-radius: 6px; background: #fff; color: #1d2327; font: inherit; font-size: 12px; line-height: 1.35; text-align: left; cursor: pointer; }
		.lyt .pk button:hover { border-color: var(--mmi-accent); background: var(--mmi-accent-soft); }
		.lyt .pk button[aria-pressed="true"] { border-color: var(--mmi-accent); background: var(--mmi-accent-soft); box-shadow: inset 0 0 0 1px var(--mmi-accent); }
		.lyt .pk b { font-size: 13px; }
		.lyt .pk .hr { color: #50575e; font-size: 11px; }
		.lyt .pk .st { color: #6d5100; font-size: 11.5px; }
		.lyt .pk .st.ok { color: #1e6b34; } .lyt .pk .st.missing { color: #a12224; }
		.lyt .hp { margin-top: 6px; color: #646970; font-size: 12px; }
		.ch { margin: 0 0 4px; padding-top: 10px; border-top: 1px solid #dcdcde; }
		.ch .lh .l { font-size: 14px; font-weight: 600; }
		.ch .v { color: #50575e; font-size: 12px; overflow-wrap: anywhere; }
		button.b.bk { min-height: 24px; margin: 0 0 8px; padding: 0 8px 0 4px; border-color: transparent; font-size: 12.5px; }
		button.b.bk:hover { border-color: var(--mmi-accent-line); }
		.row .why { margin-top: 2px; color: #50575e; font-size: 12px; }
		.row.pick:hover .go, .row.pick:focus-visible .go { text-decoration: underline; }
		.th { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 4px; }
		.th img { width: 48px; height: 48px; object-fit: contain; background: #fff; border: 1px solid #dcdcde; border-radius: 3px; }
		.more { padding: 6px 0 0; color: #50575e; font-size: 12px; }
		.has { margin: 6px 0 0; padding: 0; list-style: none; display: grid; gap: 3px; }
		.has li { display: flex; align-items: center; gap: 6px; min-width: 0; font-size: 12px; }
		.has img { flex: none; width: 32px; height: 32px; object-fit: contain; background: #fff; border: 1px solid #dcdcde; border-radius: 3px; }
		.has .hi { flex: 1; min-width: 0; padding: 2px 4px; border: 0; border-radius: 3px; background: none; color: #1d2327; font: inherit; text-align: left; overflow-wrap: anywhere; cursor: pointer; }
		.has .hi:hover, .has .hi:focus-visible { background: #fff; outline: 1px solid var(--mmi-accent-line); }
		.has a { flex: none; color: var(--mmi-accent); text-decoration: none; }
		.has .on, .has .off { flex: none; font-size: 11px; }
		.has .on { color: #1e6b34; }
		.has .off { color: #8a2424; }
		.has-t { margin-top: 6px; color: #50575e; font-size: 11.5px; font-weight: 600; }
		.has-away { margin-top: 4px; color: #50575e; font-size: 12px; }
		.row .cr { margin-top: 2px; color: #646970; font-size: 11.5px; overflow-wrap: anywhere; }
		.lk { padding: 0; border: 0; background: none; color: var(--mmi-accent); font: inherit; font-size: 12px; cursor: pointer; }
		.lk:hover { text-decoration: underline; }
		.ed { margin-top: 2px; }
		.ma { margin-top: 3px; }
		.ma .mb { display: flex; gap: 14px; }
		.ma .edf { margin-top: 6px; }
		.ma .edf button.b { margin-top: 6px; }
		.ma .edf { padding: 8px 10px; border: 1px solid #dcdcde; border-radius: 6px; background: #fff; }
		.ma h4 { margin: 0 0 4px; font-size: 12px; font-weight: 600; }
		.ma .lp { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 4px 10px; padding: 3px 0; font-size: 12px; }
		.ma .lw { min-width: 0; overflow-wrap: anywhere; }
		.ma .lw a { color: var(--mmi-accent); text-decoration: none; white-space: nowrap; }
		.ma .edf .lp button.b, .ma .pa button.b { margin-top: 0; }
		.ma .wa { display: flex; flex-wrap: wrap; gap: 6px; margin: 6px 0 4px; }
		.ma .pl2 { margin: 8px 0 3px; color: #50575e; font-size: 12px; }
		.ma .pa { display: flex; gap: 6px; margin-bottom: 6px; }
		.ma .pa input { flex: 1; min-width: 0; min-height: 30px; padding: 4px 8px; border: 1px solid #8c8f94; border-radius: 4px; font: inherit; font-size: 12px; }
		.hand { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px; margin: 0 0 12px; padding: 10px 12px; border: 1px solid var(--mmi-accent); border-radius: 6px; background: var(--mmi-accent-soft); }
		.hand b { display: block; width: fit-content; font-weight: 600; cursor: help; text-decoration: underline dotted var(--mmi-accent); text-underline-offset: 3px; }
		.hand b:focus-visible { outline: 2px solid var(--mmi-accent); outline-offset: 2px; }
		.held { position: fixed; right: calc(var(--mmi-dw, 380px) + 24px); width: min(320px, calc(100vw - var(--mmi-dw, 380px) - 48px)); max-height: calc(100vh - 24px); box-sizing: border-box; overflow-y: auto; padding: 12px; background: #fff; color: #1d2327; border: 1px solid #c3c4c7; border-radius: 8px; box-shadow: 0 8px 28px rgba(0,0,0,.18); font: 13px/1.45 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; z-index: 2147483647; }
		.held img, .held .none { display: block; box-sizing: border-box; width: 100%; height: 180px; margin-bottom: 8px; object-fit: contain; background: #f6f7f7; border-radius: 4px; }
		.held .none { padding-top: 80px; color: #646970; font-size: 12px; text-align: center; }
		.held .t { font-weight: 600; overflow-wrap: anywhere; }
		.held .v { margin-top: 4px; color: #50575e; font-size: 12px; overflow-wrap: anywhere; }
		.held a { display: inline-block; margin-top: 8px; color: var(--mmi-accent); font-size: 12px; text-decoration: none; }
		.held a:hover { text-decoration: underline; }
		.hand > div { flex: 1 1 100%; min-width: 0; font-size: 12px; overflow-wrap: anywhere; }
		.ph3 { margin: 16px 0 4px; font-size: 15px; font-weight: 600; }
		.ma.mb { display: flex; gap: 14px; }
		.lr { padding: 10px 0; border-bottom: 1px solid #f0f0f1; }
		.lr .lt { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; }
		.lr b { font-size: 14px; font-weight: 600; }
		.lr .v { margin-top: 2px; color: #3c434a; font-size: 13px; overflow-wrap: anywhere; }
		.lr .xl { display: flex; flex-wrap: wrap; gap: 4px 16px; margin-top: 3px; font-size: 13px; }
		.lr .xl a { color: var(--mmi-accent); text-decoration: none; }
		.edf[hidden], .lk[hidden] { display: none; }
		.ed textarea { display: block; width: 100%; margin: 4px 0 6px; padding: 6px 8px; border: 1px solid #8c8f94; border-radius: 4px; color: #1d2327; font: inherit; resize: vertical; }
		.ed .row2 { display: flex; gap: 6px; }
		.key { margin-top: 6px; font-size: 12px; }
		.key dl { margin: 6px 0 0; }
		.key dt { margin-top: 6px; }
		.key dd { margin: 2px 0 0; color: #50575e; }
		.un { margin-top: 10px; padding-top: 8px; border-top: 1px solid #dcdcde; }
		.un h3 { margin: 0 0 4px; font-size: 12px; font-weight: 600; color: #50575e; }
		.un div { display: flex; align-items: baseline; justify-content: space-between; gap: 10px; padding: 3px 0; font-size: 12px; }
		.un .lk { flex: none; }
		.n ul { margin: 6px 0 0 18px; padding: 0; }
		.n li { margin: 0 0 4px; }
		.acts { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
		.th span { position: relative; display: inline-block; }
		.th button { position: absolute; top: -6px; right: -6px; width: 18px; height: 18px; padding: 0; border: 0; border-radius: 50%; background: #d63638; color: #fff; font-size: 12px; line-height: 18px; cursor: pointer; }
		.prog { display: flex; align-items: center; gap: 8px; padding: 8px 14px; border-bottom: 1px solid #dcdcde; background: var(--mmi-accent-soft); font-size: 12.5px; }
		.prog.ok { background: var(--mmi-accent-soft); } .prog.warn { background: #fcf9e8; } .prog.error { background: #fcf0f1; }
		.prog[hidden], .ard[hidden] { display: none; }
		.ard { margin: 10px 14px 0; }
		.ard .row2 { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
		.prog span.t { flex: 1; }
		.find { margin: 0 0 12px; padding: 10px 12px; border: 1px solid #c3c4c7; border-radius: 6px; }
		.find input { width: 100%; min-height: 30px; padding: 4px 8px; border: 1px solid #8c8f94; border-radius: 4px; font: inherit; }
		.find input:focus { outline: 2px solid var(--mmi-accent); outline-offset: 0; }
		.ft { padding: 10px 14px; border-top: 1px solid #dcdcde; background: #f6f7f7; }
		.ft:empty { display: none; }
		.ft .ct { margin-bottom: 6px; font-size: 12px; font-weight: 600; }
		.ft .row2 { display: flex; flex-wrap: wrap; gap: 8px; }
		.ft .row2 + .row2, .ft .cm + .row2 { margin-top: 8px; }
		.ft button.b[aria-pressed="true"] { background: var(--mmi-accent-hover); border-color: var(--mmi-accent-hover); color: #fff; }
		.ml { max-height: 40vh; margin: 0 0 8px; overflow-y: auto; border: 1px solid #dcdcde; border-radius: 6px; background: #fff; }
		.ml button { display: block; width: 100%; padding: 7px 10px; border: 0; border-bottom: 1px solid #f0f0f1; background: none; color: #1d2327; font: inherit; text-align: left; cursor: pointer; }
		.ml button:last-child { border-bottom: 0; }
		.ml button:hover { background: var(--mmi-accent-soft); }
		.ml b { display: block; font-weight: 600; color: var(--mmi-accent); }
		.ml span { display: block; color: #50575e; font-size: 12px; }
		.sh { position: fixed; top: 12px; right: calc(var(--mmi-dw, 380px) + 24px); bottom: 12px; width: min(780px, calc(100vw - var(--mmi-dw, 380px) - 48px)); display: flex; flex-direction: column; background: #fff; color: #1d2327; border: 1px solid #c3c4c7; border-radius: 8px; box-shadow: 0 8px 28px rgba(0,0,0,.18); font: 14px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; z-index: 2147483647; overflow: hidden; }
		.sh[hidden] { display: none; }
		.sh:focus { outline: none; }
		@media (max-width: 860px) { .sh, :host([data-dock]) .sh { left: 12px; right: 12px; width: auto; } } /* a narrow window: the review over the panel, wherever it's docked */
		.shh { display: flex; align-items: flex-start; gap: 8px; padding: 14px 16px 12px; border-bottom: 1px solid #dcdcde; background: #f6f7f7; }
		.shh .t { flex: 1; min-width: 0; }
		.shh h2 { margin: 0; font-size: 16px; font-weight: 600; letter-spacing: 0; text-transform: none; color: #1d2327; }
		.shh .s { margin-top: 2px; color: #50575e; font-size: 13px; }
		.shb { flex: 1; overflow-y: auto; padding: 14px 16px; }
		.shf { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 12px 16px; border-top: 1px solid #dcdcde; background: #f6f7f7; }
		.shf .s { flex: 1; min-width: 180px; color: #50575e; font-size: 12.5px; }
		.pc { margin: 0 0 18px; }
		.pc > h3 { display: flex; align-items: baseline; justify-content: space-between; gap: 10px; margin: 0 0 8px; font-size: 15px; font-weight: 600; }
		.pc > h3 span { color: #50575e; font-size: 13px; font-weight: 400; }
		.pc > p.gl { margin: 0 0 8px; color: #3c434a; font-size: 13px; }
		.gr { margin: 0 0 8px; padding: 10px 12px; border: 1px solid #dcdcde; border-left-width: 4px; border-radius: 6px; }
		.gr.change { border-left-color: var(--mmi-accent); } .gr.look { border-left-color: #dba617; background: #fffdf5; } .gr.same { border-left-color: #8fbf9c; }
		.gr .gh { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 10px; }
		.gr .gh b { font-size: 14px; font-weight: 600; }
		.gr p { margin: 3px 0 0; color: #3c434a; font-size: 13px; }
		.gr p.fix { color: #1d2327; }
		.gr .ga { display: flex; flex-wrap: wrap; gap: 4px 16px; margin-top: 6px; }
		.gr .lk, .pl .lk { font-size: 13px; }
		.pl { margin: 8px 0 0; padding: 0; list-style: none; border-top: 1px solid #f0f0f1; }
		.pl li { padding: 5px 0; border-bottom: 1px solid #f0f0f1; }
		.pl .pt { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; font-size: 13px; }
		.took { margin: 0 0 14px; padding: 10px 12px; border: 1px solid var(--mmi-accent-line); border-radius: 6px; background: var(--mmi-accent-soft); }
		.took h3 { margin: 0 0 8px; font-size: 14px; }
		.took .row2 { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
		.ex { margin: 8px 0 4px; padding: 10px 12px; border-radius: 6px; background: #f6f7f7; font-size: 13px; }
		.ex .say { font-weight: 600; }
		.ex .mt { margin: 4px 0; font-size: 13px; }
		.ex .xl { display: flex; flex-wrap: wrap; gap: 4px 16px; margin: 4px 0 8px; font-size: 13px; }
		.ex .xl a { color: var(--mmi-accent); text-decoration: none; }
		.ex .xl a:hover { text-decoration: underline; }
		.cols { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
		@media (max-width: 860px) { .cols { grid-template-columns: 1fr; } }
		.col { min-width: 0; padding: 8px 10px; border: 1px solid #dcdcde; border-radius: 4px; background: #fff; }
		.col h4 { margin: 0 0 4px; color: #50575e; font-size: 12px; font-weight: 600; }
		.col .tx { max-height: 260px; overflow-y: auto; overflow-wrap: anywhere; }
		.col .tx mark { background: #fff2b8; color: inherit; }
		.col .tx.cl { display: -webkit-box; max-height: none; overflow: hidden; -webkit-box-orient: vertical; -webkit-line-clamp: 3; line-clamp: 3; }
		.col ul { max-height: 260px; margin: 0; padding: 0 0 0 16px; overflow-y: auto; overflow-wrap: anywhere; }
		.col .ph { display: flex; flex-wrap: wrap; gap: 6px; max-height: 260px; overflow-y: auto; }
		.col figure { position: relative; width: 84px; margin: 0; }
		.col img { display: block; width: 84px; height: 84px; object-fit: contain; border: 1px solid #dcdcde; border-radius: 3px; background: #fff; }
		.col figcaption { margin-top: 2px; color: var(--mmi-accent-ink); font-size: 11px; font-weight: 600; line-height: 1.2; }
		.ex .ky { margin-top: 6px; color: #50575e; font-size: 12px; }
		button.b { min-height: 30px; padding: 0 12px; border: 1px solid var(--mmi-accent); border-radius: 4px; background: #fff; color: var(--mmi-accent); font: inherit; font-weight: 500; cursor: pointer; }
		button.b.pr { background: var(--mmi-accent); color: #fff; }
		button.b:hover { background: var(--mmi-accent-soft); } button.b.pr:hover { background: var(--mmi-accent-hover); }
		button.b:disabled { opacity: .6; cursor: default; }
		button:focus-visible { outline: 2px solid var(--mmi-accent); outline-offset: 1px; }
		.spin { display: inline-block; width: 12px; height: 12px; margin-right: 6px; vertical-align: -2px; border: 2px solid #c3c4c7; border-top-color: var(--mmi-accent); border-radius: 50%; animation: r .8s linear infinite; }
		@keyframes r { to { transform: rotate(360deg); } }
		.pill { position: fixed; right: 12px; bottom: 12px; z-index: 2147483647; padding: 8px 14px; border: 0; border-radius: 18px; background: #1d2327; color: #fff; font: 600 13px/1 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; box-shadow: 0 4px 14px rgba(0,0,0,.25); cursor: pointer; }
	`;

	/* ── The panel's box ───────────────────────────────────────────────── */

	const host = document.createElement( HOST_TAG );
	host.setAttribute( 'style', 'all: initial;' ); // the page's own rules for unknown elements don't move the panel
	const root = host.attachShadow( { mode: 'closed' } );
	const el = ( tag, cls, text ) => {
		const e = document.createElement( tag );
		if ( cls ) {
			e.className = cls;
		}
		if ( text !== undefined ) {
			e.textContent = text;
		}
		return e;
	};
	const DOCK = window.__mmiExtDock || null; // where the panel sits (dock.js), shared with the live mapper
	const THEME = ( window.__mmiExtTheme || {} ).CSS || ''; // the extension's colours (theme.js)
	const GALLERY = window.__mmiExtGallery || null; // a product's pictures before and after (gallery.js)
	const GROUP = window.__mmiExtGroup || null; // the view of a page that sells one product several ways (group.js)
	const ASSIGN = window.__mmiExtAssign || null; // the site's products and their pages (assign.js)
	const ISSUES = window.__mmiExtIssues || null; // what a layout's commit waits on, page by page (issues.js)
	const style = el( 'style', '', THEME + CSS + ( DOCK ? DOCK.CSS : '' ) + ( GALLERY ? GALLERY.CSS : '' ) + ( GROUP ? GROUP.CSS : '' ) + ( ASSIGN ? ASSIGN.CSS : '' ) + ( ISSUES ? ISSUES.CSS : '' ) );
	const box = el( 'div', 'p' );
	box.setAttribute( 'role', 'complementary' );
	box.setAttribute( 'aria-label', 'MannMade: Product Data' );
	const head = el( 'div', 'hd' );
	const titles = el( 'div', 't' );
	const h1 = el( 'h1', '', 'Product Data' );
	const sub = el( 'div', 's', location.hostname.replace( /^www\./, '' ) + location.pathname );
	const hlinks = el( 'div', 'lks' ); // protocol 13: Preview and Open beside the product's name
	titles.append( h1, sub, hlinks );
	const fold = el( 'button', 'ib', '–' );
	fold.title = MESSAGES.minimize;
	fold.setAttribute( 'aria-label', MESSAGES.minimize );
	const shut = el( 'button', 'ib', '×' );
	shut.title = MESSAGES.closePanel;
	shut.setAttribute( 'aria-label', MESSAGES.closePanel );
	const dockMenu = DOCK ? DOCK.menu( 'ib' ) : null;
	const gear = el( 'button', 'ib', '⚙\uFE0E' );
	gear.type = 'button';
	gear.title = MESSAGES.settings;
	gear.setAttribute( 'aria-label', MESSAGES.settings );
	gear.hidden = true; // until a panel brings the store's settings (draw())
	head.append( titles, gear, ...( dockMenu ? [ dockMenu.button ] : [] ), fold, shut );
	const body = el( 'div', 'bd' );
	body.setAttribute( 'aria-live', 'polite' );
	const foot = el( 'div', 'ft' );
	const prog = el( 'div', 'prog' );
	prog.setAttribute( 'role', 'status' );
	prog.hidden = true;
	const around = el( 'div', 'n warn ard' ); // what another window is working on here (lookAround()); the panel's own redraws leave it
	around.setAttribute( 'role', 'status' );
	around.hidden = true;
	box.append( head, prog, around, body, foot );
	const sheet = el( 'aside', 'sh' );
	sheet.setAttribute( 'aria-label', MESSAGES.sheetLabel );
	sheet.tabIndex = -1;
	sheet.hidden = true;
	const pill = el( 'button', 'pill', MESSAGES.open );
	pill.hidden = true;
	const layer = el( 'div', 'peek' );
	const PEEK = { max: 40, waitMs: 300, words: 50, pad: 6 };
	/*
	 * What a player part reads (page-copy.js VIDEO_SRC, AUDIO_PLAYER, AUDIO_FILE): a pick's selector can be broader than the
	 * player (owner 2026-12-09, airmusictech.com Layout A: Videos' "div.builder-block.builder-has-component iframe" outlined the
	 * SoundCloud player while the video's pop-up was closed), so only what plays the part is outlined.
	 */
	const PLAYS = { videos: /youtube(?:-nocookie)?\.com\/(?:embed|watch|shorts)|youtu\.be\/|vimeo\.com\/|wistia\.|\.(?:mp4|webm|m3u8)(?:[?#]|$)/i, audio: /soundcloud\.com|\.(?:mp3|m4a|wav|ogg|oga|aac|flac|opus)(?:[?#]|$)/i };
	const PLAY_ATTRS = [ 'src', 'data-src', 'data-lazy-src', 'href' ];
	const MEDIA = { sel: 'img, source, iframe, video, audio, embed, a[href], [data-src], [data-video-id], [data-videoid], [data-youtube], [data-youtube-id], [data-yt-id], [data-video-url], [data-video-src]', attrs: /^(?:src|srcset|href|poster|data-[\w-]+)$/i, climb: 4, sized: '(?:[-_](?:(?:extra|x)[-_]?)?(?:small|medium|large|thumb|thumbnail|scaled|master|original)|[-_@]\\d{2,4}x\\d{2,4}|[-_]\\d{3,4}(?:px|w)|@[23]x)*\\.[a-z0-9]{3,4}(?![a-z0-9])' }; // sized: PictureSet::SIZE_RX, then the file's extension
	let peeking = [];
	let peekFrame = 0;
	let peekWait = 0;
	if ( DOCK ) {
		box.append( DOCK.grip( host ) );
	}
	root.append( style, layer, sheet, box, pill, ...( dockMenu ? [ dockMenu.list ] : [] ) );
	document.documentElement.appendChild( host );
	const undock = DOCK ? DOCK.attach( host ) : () => {};

	// site: the site overview from the start, for a tab opened from Makers' ↗ (sw.js openOverview())
	// pick (protocol 11): a map step opened this page for one of its parts, so the mapper opens on it once the panel is drawn.
	const ASK_AGAIN = { afterMs: 1500, withinMs: 10000 }; // reading(): a look-up lost on the way is asked once more; one that ran to its time limit isn't
	const RETRY = { firstMs: 10000, maxMs: 60000 }; // lostTouch(): a failed poll's next try
	const state = { product: 0, poll: 0, timer: 0, retryMs: 0, drill: '', site: !! ( window.__mmiExtStart && window.__mmiExtStart.site ), pick: ( window.__mmiExtStart && window.__mmiExtStart.pick ) || null, carry: ( window.__mmiExtStart && window.__mmiExtStart.carry ) || null, allowed: true, href: location.href, productFor: 0, scope: 'product', field: '', steps: false, panel: null, more: false, key: false, shown: '', reviews: {}, out: {}, outFor: 0, stale: false, findQ: '', reqWords: {} };

	const SHARING_BUTTONS = 4; // a page's products side by side up to this many (sharingOf()); more are a list to choose from
	/**
	 * Owner 2026-12-17 ("default should be closed. Otherwise it's just too much information at once"): every section and
	 * group starts closed, its heading saying how much is in it, unless the server sends `fold: false` (it is the view
	 * itself). What a person opens stays open while they are on this page, and is closed again on the next.
	 */
	const REQ_TYPE_MS = 400; // the requirements page's words are counted after a pause this long (Server Load: debounce ≥ 400 ms)
	let folds = {};
	const isShut = ( id, shut ) => ( id in folds ? folds[ id ] : shut !== false );
	function setShut( id, shut ) {
		folds[ id ] = shut;
		draw( state.panel );
	}

	/** A fold's heading: a button that opens or shuts what follows. */
	function foldButton( id, title, shut ) {
		const b = el( 'button', 'tg' );
		b.type = 'button';
		b.setAttribute( 'aria-expanded', String( ! shut ) );
		b.append( el( 'span', 'ar', shut ? '▸' : '▾' ), el( 'span', 'tt', title ) );
		b.addEventListener( 'click', () => setShut( id, ! shut ) );
		return b;
	}

	/** Owner 2026-12-08: a part is right or not, so the parts come in two groups: Not right (blocked or needing a pick) and OK, folded. */
	const FORM_TIERS = [ { id: 'fix', title: MESSAGES.tierFix, of: [ 'blocked', 'hand' ] }, { id: 'auto', title: MESSAGES.tierOk, fold: true } ];

	/** Rows by tier (`groups`: the server's for a section, FORM_TIERS for the parts; `of`: the tiers a group holds), each group a fold with its count; empty ones left out. */
	function tiersOf( id, groups, rows ) {
		const holds = ( g, r ) => ( g.of || [ g.id ] ).includes( r.tier );
		const out = rows.filter( ( r ) => ! groups.some( ( g ) => holds( g, r ) ) ).map( rowOf );
		groups.forEach( ( g ) => {
			const mine = rows.filter( ( r ) => holds( g, r ) );
			if ( mine.length ) {
				const box = el( 'div', 'grp g-' + g.id );
				const shut = isShut( id + '.' + g.id, g.fold ) && ! ( state.field && mine.some( ( r ) => r.key === state.field ) ); // a part opened from elsewhere is in sight
				box.append( foldButton( id + '.' + g.id, `${ g.title || '' } (${ mine.length })`, shut ) );
				if ( ! shut ) {
					mine.forEach( ( r ) => box.append( rowOf( r ) ) );
				} else {
					box.append( el( 'div', 'sum', [ ...new Set( mine.map( ( r ) => r.label ) ) ].join( ' · ' ) ) ); // closed, it still names what is in it
				}
				out.push( box );
			}
		} );
		return out;
	}

	/** Open or closed, folded or not: the service worker keeps it for this tab, and puts the panel back on the next page. */
	const report = () => chrome.runtime.sendMessage( { type: 'panelstate', open: host.style.display !== 'none', folded: box.hidden } ).catch( () => {} );
	const show = ( on ) => {
		host.style.display = on ? '' : 'none';
		if ( ! on ) {
			stopPolling();
		}
	};
	/**
	 * A picking tool is on the page: the live mapper, the picture picker or the block marker. It takes every click outside its
	 * own box, so the panel never shows over it, not even its pill (owner 2026-12-28, safariaudio.com: the panel came back over
	 * the mapper and My pick did nothing). The tool's Back, its close or its Save brings the panel back.
	 */
	const TOOLS = '#mmpt-live-mapper, mmi-product-data-picker, mmi-product-data-block';
	const toolOpen = () => !! document.querySelector( TOOLS );
	const folded = ( on ) => {
		box.hidden = on;
		pill.hidden = ! on || toolOpen();
		peekOff();
		if ( on ) {
			hideReview();
		}
	};
	fold.addEventListener( 'click', () => {
		folded( true );
		report();
	} );
	pill.addEventListener( 'click', () => {
		folded( false );
		report();
	} );
	shut.addEventListener( 'click', () => {
		show( false );
		report();
	} );
	if ( window.__mmiExtStart ) { // put back by the service worker on a new page
		folded( !! window.__mmiExtStart.folded );
		delete window.__mmiExtStart;
	}
	/** A page that changes its address without loading (a shop's product switcher): the panel follows it. */
	const follow = window.setInterval( () => {
		if ( ! alive() ) {
			window.clearInterval( follow ); // an old copy after the extension reloaded itself
			return;
		}
		if ( location.href !== state.href ) {
			if ( new URL( location.href ).pathname !== new URL( state.href ).pathname ) {
				folds = {}; // the next page: closed again (a query the page itself adds, ?variant=, is the same page: what was opened stays)
			}
			state.href = location.href;
			state.look = false;
			state.base = '';
			state.product = 0;
			state.drill = ''; // a row opened on the page before
			state.took = null;
			chosenHtml = '';
			forgetReviews();
			if ( host.style.display !== 'none' ) {
				load( true );
			}
		}
	}, 1000 );

	/** Looked at again after changes in other windows: one request for a tab a person looks at, none for those behind it. */
	const seenAgain = () => {
		if ( document.hidden || host.style.display === 'none' || ! alive() ) {
			return;
		}
		if ( state.later ) {
			state.later = false;
			window.__mmiExtPanel.changed( 0, siteHost() );
		}
		lookAround();
	};
	document.addEventListener( 'visibilitychange', seenAgain );
	window.addEventListener( 'focus', seenAgain ); // two windows side by side: neither is ever hidden

	window.__mmiExtPanel = {
		alive,
		build: BUILD,
		/** Replaced by a newer build's copy: stops and takes its box away. */
		dispose() {
			window.clearInterval( follow );
			document.removeEventListener( 'visibilitychange', seenAgain );
			window.removeEventListener( 'focus', seenAgain );
			stopPolling();
			undock();
			if ( dockMenu ) {
				dockMenu.stop();
			}
			host.remove();
		},
		toggle() {
			if ( toolOpen() ) { // the toolbar button, or the service worker putting the panel back: the tool stays in front
				show( true );
				folded( true );
				return;
			}
			const hiddenNow = host.style.display === 'none';
			show( hiddenNow );
			if ( hiddenNow ) {
				folded( false );
				load();
			}
			report();
		},
		/**
		 * The live mapper saved a part: what it gives the product now. Until it comes, the panel from before the save
		 * offers nothing to click: a review opened from it would commit without the part just saved (customer-site
		 * 2026-12-01: Videos saved, the stale footer's review committed pictures only).
		 */
		refresh() {
			forgetReviews();
			foot.replaceChildren();
			load();
		},
		/**
		 * A commit or a stored copy in another tab changed product `id` (owner 2026-11-16: our product page follows a
		 * commit on the maker's page), or the map of maker's site `site`. A review open here is left alone and the panel follows
		 * when it's closed; for a site, a tab nobody is looking at follows when it is next looked at.
		 */
		changed( id, site ) {
			const mine = id > 0 && id === state.product;
			if ( host.style.display === 'none' || ! ( mine || ( site && site === siteHost() ) ) || toolOpen() ) {
				return; // a tool: its Back reads the panel again
			}
			if ( ! mine && document.hidden ) {
				state.later = true;
				return;
			}
			if ( state.shown ) {
				state.stale = true;
				return;
			}
			window.__mmiExtPanel.refresh();
		},
		/**
		 * What this tab is in the middle of, for the other windows (sw-part.js whoElse()): a tool open on the page, or a
		 * review; null when it only shows the panel. kind: map (a site's map, `layout` -1 for the whole site), pages (which
		 * page each product has) or product. says: in words.
		 */
		working() {
			const f = window.__mmiExtPickFor || {};
			const title = f.title || ( state.panel && state.panel.product && state.panel.title ) || MESSAGES.atProduct;
			const page = siteHost() + ( state.base ? '' : location.pathname );
			const map = ( layout, letter, say, part ) => ( { kind: 'map', host: siteHost(), layout, page, says: say.replace( '%p', () => part || '' ).replace( '%l', () => ( layout < 0 ? MESSAGES.atSite : MESSAGES.atLayout.replace( '%l', letter ) ) ) } );
			const product = ( id, say ) => ( { kind: 'product', product: id || 0, page, says: say.replace( '%t', () => title ) } );
			if ( window.mmptLiveMapper && window.mmptLiveMapper.on ) {
				const m = window.mmptLiveMapper.on();
				return { ...map( m.layout, m.letter, MESSAGES.at.map, m.part ), tool: 'map' };
			}
			if ( toolOpen() ) {
				return product( f.product || state.product, document.querySelector( 'mmi-product-data-picker' ) ? MESSAGES.at.pictures : MESSAGES.at.block );
			}
			if ( host.style.display === 'none' ) {
				return null;
			}
			if ( state.shown === 'assign' ) {
				return { kind: 'pages', host: siteHost(), page, says: MESSAGES.at.assign };
			}
			if ( state.shown === 'layoutmap' && state.reviews.layoutmap ) {
				const m = state.reviews.layoutmap.m;
				return map( m.i, String( m.name || '' ).replace( /^Layout /, '' ), MESSAGES.at.layoutmap );
			}
			return state.shown === 'product' ? product( state.product, MESSAGES.at.review ) : state.gal && state.gal.set ? product( state.product, MESSAGES.at.gallery ) : null;
		},
		/** Another window takes the mapper over: it closes here, its picks kept (sw-part.js mapDraft). false: it isn't open. */
		release() {
			if ( ! window.mmptLiveMapper ) {
				return false;
			}
			window.mmptLiveMapperBridge.closed = () => {
				show( true );
				folded( false );
				load( true ).then( () => body.prepend( notice( 'warn', MESSAGES.movedAway ) ) );
			};
			window.mmptLiveMapper.close();
			return true;
		},
		/** The mapper handed a part over for one-off picks, for this product only. */
		pick( part ) {
			const f = window.__mmiExtPickFor || {};
			act( { kind: 'pictures', part, product: f.product, title: f.title }, el( 'button' ) );
		},
		/** The mapper or the picker closed: the panel again. */
		unfold() {
			show( true );
			folded( false );
			load( true );
		},
		/** The picker sent its picks: the server's answer and the panel it drew. */
		answer( res ) {
			show( true );
			folded( false );
			answered( res );
		},
		product: () => state.product,
		/** Work running on this page (Send this site): its line above the panel, with Stop while it runs. */
		progress( text, kind, onStop ) {
			show( true );
			const t = el( 'span', 't', text );
			const parts = kind === 'info' ? [ el( 'span', 'spin' ), t ] : [ t ];
			if ( onStop ) {
				const b = el( 'button', 'b', MESSAGES.stop );
				b.addEventListener( 'click', () => {
					b.disabled = true;
					onStop();
				} );
				parts.push( b );
			}
			prog.className = 'prog ' + ( kind || '' );
			prog.replaceChildren( ...parts );
			prog.hidden = false;
		},
	};

	/* ── Committing (protocol 7; no ticks since protocol 13) ─────────────── */

	/** The page a product's parts come from: this one, or on our own product page, its linked page (panel.base). */
	const at = () => state.base || location.href;
	/** The maker's site the panel is about, as the service worker names one (bareHost()). */
	function siteHost() {
		return new URL( at() ).hostname.toLowerCase().replace( /^www\./, '' );
	}

	/* ── Other windows (owner 2026-12-29) ───────────────────────────────── */

	/** Do two windows' work meet: the same product; or the same site's pages; or the same layout of a site, a pick for the whole site meeting all of them. A layout not known (null) may be any. */
	function meets( a, b ) {
		if ( a.kind !== b.kind ) {
			return false;
		}
		if ( a.kind === 'product' ) {
			return a.product > 0 && a.product === b.product;
		}
		const any = ( x ) => x.layout === undefined || x.layout === null || x.layout < 0;
		return a.host === b.host && ( a.kind === 'pages' || any( a ) || any( b ) || a.layout === b.layout );
	}

	/** The first other window of this browser at work on any of `mine` ({ kind, host, layout, product }), or null. */
	async function elsewhere( mine ) {
		const res = await ask( { type: 'others' } );
		const list = res && res.ok && Array.isArray( res.data ) ? res.data : [];
		return list.find( ( o ) => mine.some( ( m ) => meets( m, o ) ) ) || null;
	}

	/** The layout this page is one of; null when the panel doesn't know. */
	const layoutHere = () => ( state.panel && state.panel.on && state.panel.on.layout >= 0 ? state.panel.on.layout : null );

	/** What a tool about to open works on, or null when nothing another window does meets it. */
	function targetOf( a ) {
		if ( a.kind === 'map' ) {
			return { kind: 'map', host: siteHost(), layout: a.scope === 'site' ? -1 : layoutHere() };
		}
		return a.kind === 'assign' ? { kind: 'pages', host: siteHost() } : { kind: 'product', product: a.product || state.product };
	}

	/** The line about another window at work, above the panel: `text`, the way there, and what else can be done. */
	function sayAround( other, text, more ) {
		const line = el( 'div', 'row2' );
		const go = el( 'button', 'b', MESSAGES.goThere );
		go.type = 'button';
		go.addEventListener( 'click', async () => {
			const res = await ask( { type: 'othertab', op: 'go', tab: other.tab } );
			if ( ! res || ! res.ok ) {
				lookAround(); // it finished or closed: the line goes
			}
		} );
		line.append( go, ...( more || [] ) );
		around.replaceChildren( document.createTextNode( text.replace( '%w', () => other.says ).replace( '%u', () => other.page ) ), line );
		around.hidden = false;
	}

	/** Says when another window is in the middle of something on this page's product, layout or site; gone once it isn't. */
	async function lookAround() {
		const other = await elsewhere( [ { kind: 'product', product: state.product }, { kind: 'map', host: siteHost(), layout: layoutHere() }, { kind: 'pages', host: siteHost() } ] );
		if ( other ) {
			sayAround( other, MESSAGES.elsewhere );
		} else {
			around.hidden = true;
			around.replaceChildren();
		}
	}

	/**
	 * Before tool $a opens: true when another window is at work on the same thing, which is then said with the choice to go
	 * there or carry on here. A mapper moves (its picks are kept); two of the others can be open, and the store refuses the
	 * second one's commit when the first changed what it shows.
	 */
	async function taken( a, b ) {
		const other = a.anyway ? null : await elsewhere( [ targetOf( a ) ] );
		if ( ! other ) {
			around.hidden = true;
			return false;
		}
		const moves = a.kind === 'map' && other.tool === 'map';
		const here = el( 'button', 'b', moves ? MESSAGES.moveHere : MESSAGES.openToo );
		here.type = 'button';
		here.title = moves ? MESSAGES.moveHelp : MESSAGES.openTooHelp;
		here.addEventListener( 'click', async () => {
			here.disabled = true;
			if ( moves ) {
				await ask( { type: 'othertab', op: 'release', tab: other.tab } ); // refused: it closed meanwhile, and there is nothing to move
			}
			around.hidden = true;
			act( { ...a, anyway: true }, b );
		} );
		show( true );
		folded( false );
		sayAround( other, MESSAGES.elsewhereAsk, [ here ] );
		return true;
	}

	/** Words for a count: [ one, many ]. */
	const counted = ( words, n ) => words[ n === 1 ? 0 : 1 ].replace( '%n', Number( n ).toLocaleString() );

	/** A footer button that opens (and shows it has open) one review. */
	function opener( scope, label, open, primary ) {
		const b = el( 'button', primary ? 'b pr' : 'b', label );
		b.type = 'button';
		b.dataset.scope = scope;
		b.setAttribute( 'aria-pressed', String( state.shown === scope ) );
		b.setAttribute( 'aria-label', MESSAGES.reviewOf.replace( '%s', label ) );
		b.addEventListener( 'click', open );
		return b;
	}

	/**
	 * The footer's commit: a review of this product's changes (and, from older servers' sections, of the layout's or the
	 * site's products). Owner 2026-11-15: the ticks only restated "Will change", counted parts that changed nothing and
	 * shared the row with picking, so the review is where a part is left out.
	 */
	function commitBlock( c ) {
		const box = el( 'div', 'cm' );
		const acts = el( 'div', 'row2' );
		const all = ( c.writes || [] ).length;
		const n = going( c ).length; // what its review commits: the two say one number
		const mine = opener( 'product', n ? counted( MESSAGES.reviewChanges, n ) : all ? MESSAGES.allLeftOut : MESSAGES.noChanges, () => toggleReview( 'product', c ), true );
		mine.disabled = ! all; // all left out: its review is where they are put back
		acts.append( mine );
		if ( c.layout && c.layout.products > 0 ) {
			acts.append( opener( 'layout', MESSAGES.reviewLayout.replace( '%l', c.layout.name ).replace( '%n', c.layout.products ), () => toggleReview( 'layout', c ) ) );
		}
		if ( c.site && c.site.products > 1 ) {
			acts.append( opener( 'site', MESSAGES.reviewSite.replace( '%n', c.site.products ), () => toggleReview( 'site', c ) ) );
		}
		box.append( acts );
		return box;
	}

	/** Protocol 13: one commit, for the scope the list shows: this product's changes, or the layout's map. */
	function commitFor( commit ) {
		if ( state.scope === 'layout' && commit.layout ) {
			const m = commit.layout;
			const box = el( 'div', 'cm' );
			const acts = el( 'div', 'row2' );
			const b = opener( 'layoutmap', m.label || '', () => toggleMap( m ), true );
			b.disabled = ! m.can && ! m.wait && ! m.fix; // waiting on the re-read, or on a part to fix: its review says so
			acts.append( b );
			box.append( acts );
			return box;
		}
		return commitBlock( commit.product || {} );
	}

	/* ── The review (protocol 9) ────────────────────────────────────────── */

	/** The footer's buttons show which review is open. */
	function markReview() {
		foot.querySelectorAll( '.cm button' ).forEach( ( b ) => b.setAttribute( 'aria-pressed', String( state.shown === b.dataset.scope ) ) );
	}

	function hideReview() {
		state.shown = '';
		sheet.hidden = true;
		markReview();
		if ( state.stale ) { // another tab changed the product while the review was open
			state.stale = false;
			window.__mmiExtPanel.refresh();
		}
	}

	/** What the reviews showed no longer holds: a pick was saved, the page changed, a commit went through. */
	function forgetReviews() {
		state.reviews = {};
		state.out = {};
		hideReview();
	}

	/** A review's left-out parts: this product's own set (its rows share it), or the review's. */
	function outsOf( r ) {
		return r.scope === 'product' ? leftOut() : r.out;
	}

	/** This product's parts left out of its commit, shared by its rows and its review (owner 2026-11-16: refuse a wrong change where it shows). */
	function leftOut() {
		if ( state.outFor !== state.product ) {
			state.out = {};
			state.outFor = state.product;
		}
		return state.out;
	}

	/** The parts a commit to this product writes: what changes, less what was left out. */
	const going = ( c ) => ( c.writes || [] ).filter( ( k ) => ! leftOut()[ k ] );

	/** What this product's commit holds, wherever this panel carries it. */
	const commitOf = ( panel ) => ( panel.commit || {} ).product || ( panel.sections || [] ).map( ( s ) => s.commit ).find( Boolean );

	/**
	 * This product's review follows the panel (owner 2026-12-17: the footer said 2 changes and the open review 3, after
	 * the pictures had been written): parts that came or went are looked up again, and a set of pictures changed here is
	 * drawn at once. One that isn't open is forgotten when its parts changed.
	 */
	function followReview( panel ) {
		const r = state.reviews.product;
		const c = commitOf( panel );
		if ( ! r || ! c || c.product !== r.c.product ) {
			return;
		}
		r.c = c;
		const parts = c.writes || [];
		const open = state.shown === 'product';
		if ( parts.join() !== r.parts.join() ) {
			if ( ! open || ! parts.length ) {
				delete state.reviews.product;
				if ( open ) {
					hideReview();
				}
				return;
			}
			r.parts = [ ...parts ];
			r.key = reviewKey( parts );
			lookAgain( r );
			return;
		}
		const set = JSON.stringify( c.gallery && c.gallery.set );
		if ( open && set !== r.set ) {
			r.set = set;
			drawReview();
		}
	}

	const reviewKey = ( parts ) => [ state.product, parts.join() ].join( '|' );

	/** A review's look-up, asked again. */
	function lookAgain( r ) {
		r.error = '';
		r.busy = ' ';
		if ( r.again ) {
			r.again();
		} else {
			lookFor( r, true );
		}
		redraw( r );
	}

	/** Shows or hides a review; a look under way goes on while it's hidden, and is shown again as it stands. */
	function toggleReview( scope, c ) {
		if ( state.shown === scope ) {
			hideReview();
			return;
		}
		const parts = scope === 'product' ? [ ...( c.writes || [] ) ] : Object.keys( c.parts || {} ); // this product: its changes; many products: every part, each with a pick of their own
		const key = reviewKey( parts );
		if ( ! state.reviews[ scope ] || state.reviews[ scope ].key !== key ) {
			// a product's left-out parts are its own (leftOut()), shared with its rows
			state.reviews[ scope ] = { scope, key, c, parts, out: scope === 'product' ? null : {}, plans: [], data: null, busy: ' ', error: '', open: {}, examples: {}, all: {} };
			lookFor( state.reviews[ scope ], false );
		}
		showReview( scope );
	}

	function showReview( scope ) {
		state.shown = scope;
		sheet.hidden = false;
		drawReview();
		markReview();
		sheet.focus();
	}

	/** Protocol 13: what committing the layout's map does, from the panel's own description (no look needed). */
	function toggleMap( m ) {
		if ( state.shown === 'layoutmap' ) {
			hideReview();
			return;
		}
		const r = { scope: 'layoutmap', key: '', c: {}, m, parts: [], plans: [], data: null, busy: '', error: '', open: {}, examples: {}, all: {} };
		state.reviews.layoutmap = r;
		showReview( 'layoutmap' );
		if ( ISSUES && m.issues ) {
			issues().start( r );
		}
	}

	/** A review started from the layout section: one part, no product in focus. */
	function reviewPart( a ) {
		const c = { product: state.product, writes: [], parts: { [ a.part ]: { label: a.part_label || '', layout: true } }, layout: { name: a.name || '', products: a.products || 0 } };
		state.reviews.layout = { scope: 'layout', key: '', c, parts: [ a.part ], plans: [], data: null, busy: ' ', error: '', open: {}, examples: {}, all: {} };
		lookFor( state.reviews.layout, false );
		showReview( 'layout' );
	}

	/** A page that sells one product several ways: its view, with what it needs of this panel. Made once, so what was chosen in it is kept. */
	function group() {
		state.group = state.group || GROUP.create( {
			el, root, act, ask, reading, getDetail, lookLine, stockOn: MESSAGES.stockOn, working, answered, notice, spinning, pageCopy, exampleBody, peekOn, peekOff, redraw, gallery: GALLERY ? gallery() : null,
			failed: MESSAGES.failed,
			draw: () => draw( state.panel ),
			showReview: ( r ) => {
				state.reviews.group = r;
				showReview( 'group' );
			},
		} );
		return state.group;
	}

	/** The site's products and their pages (assign.js). Made once: the review it draws holds what was chosen. */
	function assign() {
		state.assign = state.assign || ASSIGN.create( {
			el, act, ask, reading, working, notice, redraw, lookLine, hide: hideReview,
			open: ( r ) => state.reviews.assign === r && state.shown === 'assign' && host.style.display !== 'none',
			changed: () => {
				state.stale = true; // the panel is read again when the sheet closes (hideReview())
			},
		} );
		return state.assign;
	}

	/** What a layout's commit waits on and the ways to settle it (issues.js). Made once; each review holds its own answers. */
	function issues() {
		state.issues = state.issues || ISSUES.create( {
			el, act, ask, reading, working, answered, notice, spinning, redraw, counted, sameSite, link, failed: MESSAGES.failed,
			open: ( r ) => state.reviews.layoutmap === r && state.shown === 'layoutmap', product: () => state.product, drill: () => state.drill,
		} );
		return state.issues;
	}

	function lookFor( r, fresh ) {
		return wide( r ) ? lookLayout( r, fresh ) : lookProduct( r );
	}

	/** A review over many products: the layout's, or the whole site's. */
	const wide = ( r ) => r.scope === 'layout' || r.scope === 'site';
	const askType = ( r ) => ( r.scope === 'site' ? 'sitepart' : 'layout' );
	const whose = ( r ) => ( r.scope === 'site' ? MESSAGES.theSite : r.c.layout.name );

	/** This product: each part that changes, now and after, in one question. */
	async function lookProduct( r ) {
		const key = r.key;
		const res = await reading( { type: 'example', url: at(), product: r.c.product, parts: r.parts, scope: 'product' } );
		if ( r.key !== key ) {
			return; // its parts changed since: another look is under way
		}
		r.busy = '';
		if ( res && res.ok ) {
			r.data = res.data;
		} else {
			r.error = ( res && res.data && res.data.message ) || MESSAGES.failed;
		}
		redraw( r );
	}

	/** The layout's products: each part with a pick of the layout's own, asked in slices with the count showing. */
	async function lookLayout( r, fresh ) {
		const c = r.c;
		const parts = r.parts.filter( ( k ) => c.parts[ k ] && c.parts[ k ][ r.scope ] );
		r.left = r.parts.filter( ( k ) => ! parts.includes( k ) ).map( ( k ) => c.parts[ k ].label );
		r.plans = [];
		r.error = '';
		for ( const part of parts ) {
			r.busy = MESSAGES.lookingStart.replace( '%p', c.parts[ part ].label );
			redraw( r );
			for ( let offset = 0; ; ) {
				const res = await reading( { type: askType( r ), url: location.href, op: 'plan', part, offset, product: state.product, fresh: fresh ? 1 : 0 } );
				const d = ( res && res.data ) || {};
				if ( state.reviews[ r.scope ] !== r ) {
					return; // picks changed: another review took over
				}
				if ( ! res || ! res.ok ) {
					r.busy = '';
					r.error = d.message || MESSAGES.failed;
					redraw( r );
					return;
				}
				if ( typeof d.next === 'number' && d.next > offset ) {
					offset = d.next;
					r.busy = MESSAGES.lookingPart.replace( '%p', c.parts[ part ].label ).replace( '%n', d.done ).replace( '%t', d.total );
					redraw( r );
					continue;
				}
				r.plans.push( d.review );
				break;
			}
		}
		r.busy = '';
		redraw( r );
	}

	/** The site's products whose vendor page may be the wrong one. */
	async function lookLinks( r ) {
		const res = await reading( { type: 'mapping', url: location.href, op: 'list' } );
		r.busy = '';
		if ( res && res.ok ) {
			r.data = res.data;
		} else {
			r.error = ( res && res.data && res.data.message ) || MESSAGES.failed;
		}
		redraw( r );
	}

	/** A product on the check: it beside its page, why it was listed, and what can be decided. */
	function linkRow( r, x ) {
		const row = el( 'div', 'lr' );
		const top = el( 'div', 'lt' );
		top.append( el( 'b', '', x.title ), el( 'span', 'chip ' + x.kind, x.word ) );
		row.append( top, el( 'div', 'v', MESSAGES.pageSays.replace( '%t', x.page ) ), el( 'div', 'v', x.help ) );
		const links = el( 'div', 'xl' );
		if ( sameSite( x.url ) ) {
			links.append( link( 'a', '', MESSAGES.openPage + ' ↗', x.url ) );
		}
		const view = ownLink( x.view || '' );
		if ( view ) {
			links.append( link( 'a', '', MESSAGES.openOn + ' ↗', view ) );
		}
		row.append( links, matchActions( { product: x.id, title: x.title, ok: false, likely: x.likely }, false, ( how ) => {
			if ( how === 'right' ) {
				row.remove();
			}
			r.data.listed = Math.max( 0, r.data.listed - 1 );
		} ) );
		return row;
	}

	/** A page the finder proposes for a product: it beside what the product has now, decided here. */
	function proposalRow( x ) {
		const row = el( 'div', 'lr' );
		const top = el( 'div', 'lt' );
		top.append( el( 'b', '', x.title ), el( 'span', 'chip ' + x.kind, x.word ) );
		row.append( top, el( 'div', 'v', MESSAGES.proposed + ' ' + x.short + ' · “' + x.page + '”' ), el( 'div', 'v', x.now ? MESSAGES.proposalNow.replace( '%t', x.now ) : MESSAGES.proposalNoPage ) );
		const links = el( 'div', 'xl' );
		if ( sameSite( x.url ) ) {
			links.append( link( 'a', '', MESSAGES.openPage + ' ↗', x.url ) );
		}
		row.append( links, proposalActions( { product: x.id }, false ) );
		return row;
	}

	/** Use a proposal or reject it. Each answers in place, with the way back. */
	function proposalActions( p, inPanel ) {
		const box = el( 'div', 'ma mb' );
		const tell = async ( op, b ) => {
			const res = await working( b, MESSAGES.saving, () => ask( { type: 'mapping', url: location.href, op, product: p.product, panel: inPanel ? 1 : 0 } ) );
			if ( inPanel || ! res || ! res.ok ) {
				answered( res );
			}
			return res;
		};
		const act2 = ( text, op, back ) => {
			const b = el( 'button', 'lk', text );
			b.type = 'button';
			b.addEventListener( 'click', async () => {
				const res = await tell( op, b );
				if ( res && res.ok && ! inPanel ) {
					const line = el( 'div', 'v', res.data.message || '' );
					const u = el( 'button', 'lk', MESSAGES.linkedUndo );
					u.type = 'button';
					u.addEventListener( 'click', async () => {
						const again = await tell( back, u );
						if ( again && again.ok ) {
							box.replaceChildren( el( 'div', 'v', again.data.message || '' ) );
						}
					} );
					line.append( ' ', u );
					box.replaceChildren( line );
				}
			} );
			return b;
		};
		box.append( act2( MESSAGES.usePage, 'accept', 'undo' ), act2( MESSAGES.reject, 'reject', 'reset' ) );
		return box;
	}

	/** Draws the review again if it's the one on show. */
	function redraw( r ) {
		if ( state.reviews[ state.shown ] === r ) {
			drawReview();
		}
	}

	/** A review's commit count: every product any of its parts writes to, once. */
	const commitIds = ( r ) => [ ...new Set( r.plans.flatMap( ( p ) => p.ids ) ) ];

	function drawReview() {
		const r = state.reviews[ state.shown ];
		if ( ! r ) {
			return;
		}
		const keep = sheet.querySelector( '.shb' );
		const scroll = keep ? keep.scrollTop : 0;
		const inner = new Map( [ ...sheet.querySelectorAll( '[data-keep]' ) ].map( ( n ) => [ n.dataset.keep, n.scrollTop ] ) ); // a list with its own scroll stays where it was too
		const focused = sheet.contains( root.activeElement ); // Escape needs the focus in here after a redraw
		const c = r.c;
		const hd = el( 'div', 'shh' );
		const t = el( 'div', 't' );
		t.append( el( 'h2', '', r.scope === 'group' ? group().title( r ) : r.scope === 'assign' ? assign().title() : r.scope === 'layoutmap' ? MESSAGES.sheetMap.replace( '%l', r.m.name ) : r.scope === 'links' ? MESSAGES.sheetLinks : r.scope === 'site' ? MESSAGES.sheetSite.replace( '%n', c.site.products ) : r.scope === 'layout' ? MESSAGES.sheetLayout.replace( '%l', c.layout.name ).replace( '%n', c.layout.products ) : MESSAGES.sheetProduct ), el( 'div', 's', r.scope === 'layoutmap' ? r.m.said : r.scope === 'assign' ? assign().sub() : r.scope === 'links' ? MESSAGES.linksSub : MESSAGES.sheetSub ) );
		const pv = r.scope === 'product' && c.preview ? ownLink( c.preview.href || '' ) : '';
		if ( pv ) { // protocol 14: the product as committing makes it, on the store (it was a header link beside Open)
			t.append( link( 'a', 'pv', ( c.preview.label || '' ) + ' ↗', pv ) );
		}
		const x = el( 'button', 'ib', '×' );
		x.type = 'button';
		x.title = MESSAGES.hide;
		x.setAttribute( 'aria-label', MESSAGES.hide );
		x.addEventListener( 'click', hideReview );
		hd.append( t, x );
		const bd = el( 'div', 'shb' );
		if ( r.error ) {
			bd.append( notice( 'error', r.error, { label: MESSAGES.retry, run: () => lookAgain( r ) } ) );
		}
		if ( r.busy ) {
			const n = spinning( r.busy.trim() || MESSAGES.working );
			if ( wide( r ) ) {
				n.append( el( 'div', '', MESSAGES.lookingSlow ) );
			}
			bd.append( n );
		}
		if ( r.scope === 'group' ) {
			bd.append( ...group().review( r ) );
		} else if ( r.scope === 'assign' ) {
			bd.append( ...assign().body( r ) );
		} else if ( r.scope === 'layoutmap' ) {
			mapBody( r ).forEach( ( n ) => bd.append( n ) );
		} else if ( r.scope === 'links' ) {
			if ( r.data ) {
				const d = r.data;
				bd.append( el( 'p', 'gl', MESSAGES.linksCounts.replace( '%l', d.listed ).replace( '%t', d.total ).replace( '%c', d.confirmed ) + ( d.waiting ? MESSAGES.linksWaiting.replace( '%w', d.waiting ) : '' ) ) );
				if ( ! d.rows.length ) {
					bd.append( notice( 'ok', MESSAGES.linksNone ) );
				}
				d.rows.forEach( ( x ) => bd.append( linkRow( r, x ) ) );
				if ( ( d.proposals || [] ).length ) {
					const head = el( 'h3', 'ph3', MESSAGES.proposalsHead.replace( '%n', d.proposals.length ) );
					bd.append( head );
					d.proposals.forEach( ( x ) => bd.append( proposalRow( x ) ) );
				}
			}
		} else if ( wide( r ) ) {
			r.plans.forEach( ( p ) => bd.append( planCard( r, p ) ) );
			if ( ! r.busy && r.left && r.left.length ) {
				bd.append( notice( 'warn', ( r.plans.length ? MESSAGES.notIncluded.replace( '%p', r.left.join( ', ' ) ) : MESSAGES.noneToCommit ).replace( /%l/g, whose( r ) ) ) );
			}
		} else if ( r.data ) {
			r.data.parts.filter( ( p ) => r.parts.includes( p.key ) ).forEach( ( p ) => bd.append( partCard( r, p ) ) );
		}
		sheet.replaceChildren( hd, bd, reviewFoot( r ) );
		sheet.querySelectorAll( '[data-keep]' ).forEach( ( n ) => {
			n.scrollTop = inner.get( n.dataset.keep ) || 0;
		} );
		bd.scrollTop = scroll;
		if ( focused ) {
			sheet.focus();
		}
	}

	/** The Pictures part of the review as set here, not as a plain read of the page would leave it. */
	function asSet( p, { set, g } ) {
		const now = gallery().own( g );
		const seen = new Map( [ ...g.page, ...g.now ].map( ( x ) => [ x.t, x.i ] ) );
		const list = ( tokens, others, tag ) => tokens.map( ( t ) => ( { url: seen.get( t ) || t, tag: others.includes( t ) ? '' : tag } ) );
		return Object.assign( {}, p, { will: 'write', preview: '', now: list( now, set, MESSAGES.galOff ), after: list( set, now, MESSAGES.galNew ), now_n: now.length, after_n: set.length } );
	}

	/** One part of this product's review: now and after, and Leave out (owner 2026-11-15: in place of the row's tick). */
	function partCard( r, p ) {
		const card = el( 'section', 'pc' );
		const outs = outsOf( r );
		const out = !! outs[ p.key ];
		const h = el( 'h3', '', p.label );
		if ( ( r.c.writes || [] ).includes( p.key ) ) {
			const t = el( 'button', 'lk', out ? MESSAGES.putIn : MESSAGES.leaveOut );
			t.type = 'button';
			t.setAttribute( 'aria-pressed', String( out ) );
			t.addEventListener( 'click', () => {
				outs[ p.key ] = ! out;
				drawReview();
				if ( r.scope === 'product' ) {
					draw( state.panel ); // its row says so too
				}
			} );
			h.append( t );
		}
		card.append( h );
		if ( out ) {
			card.classList.add( 'out' );
			card.append( el( 'p', 'gl', MESSAGES.leftOutCard ) );
			return card;
		}
		const pane = el( 'div', 'ex' );
		pane.append( exampleBody( p.key === 'pictures' && r.c.gallery ? asSet( p, r.c.gallery ) : p, r.data.product ) );
		card.append( pane );
		return card;
	}

	/** Protocol 13: the layout's map review, part by part, with what it keeps and what blocks it (issues.js: with the ways to settle it). */
	function mapBody( r ) {
		const m = r.m;
		const out = [];
		if ( m.wait ) { // protocol 14: the re-read it waits on, as a bar
			out.push( waitOf( m.wait ) );
		}
		if ( r.issues ) {
			out.push( issues().body( r ) );
		} else if ( ! m.wait ) {
			( m.blocked || [] ).forEach( ( t ) => out.push( notice( 'warn', t ) ) );
		}
		if ( m.will && m.can ) {
			out.push( el( 'p', 'gl', m.will ) );
		}
		( m.lines || [] ).forEach( ( x ) => {
			const g = el( 'div', 'gr ' + ( x.kind || 'same' ) );
			const gh = el( 'div', 'gh' );
			gh.append( el( 'b', '', x.label ), el( 'span', 'chip ' + ( x.kind || 'same' ), x.word ) );
			g.append( gh, el( 'p', '', x.text ) );
			out.push( g );
		} );
		if ( m.keeps ) {
			out.push( el( 'p', 'gl', m.keeps ) );
		}
		return out;
	}

	/** One part's outcomes on the layout's products. */
	function planCard( r, p ) {
		const card = el( 'section', 'pc' );
		const h = el( 'h3', '', p.label );
		h.append( el( 'span', '', MESSAGES.outOf.replace( '%n', p.ids.length ).replace( '%t', p.total ) ) );
		card.append( h );
		if ( ! p.live ) {
			card.append( el( 'p', 'gl', MESSAGES.goesLive.replace( '%l', whose( r ) ) ) );
		}
		p.groups.forEach( ( g ) => card.append( groupOf( r, p, g ) ) );
		return card;
	}

	/** An outcome: how many, what it means, what to do, and its products with an example of any of them. */
	function groupOf( r, p, g ) {
		const key = p.part + ':' + g.key;
		const box = el( 'div', 'gr ' + g.tone );
		const hd = el( 'div', 'gh' );
		hd.append( el( 'span', 'chip ' + g.tone, { change: MESSAGES.toneChange, look: MESSAGES.toneLook, same: MESSAGES.toneSame }[ g.tone ] ), el( 'b', '', g.n + ' · ' + g.title ) );
		box.append( hd, el( 'p', '', g.text ) );
		if ( g.fix ) {
			box.append( el( 'p', 'fix', g.fix ) );
		}
		const links = el( 'div', 'ga' );
		const first = g.products[ 0 ];
		if ( first ) {
			const one = el( 'button', 'lk', MESSAGES.exampleOne );
			one.type = 'button';
			one.addEventListener( 'click', () => {
				r.open[ key ] = r.open[ key ] || 'one';
				r.open[ key + ':' + first.id ] = true;
				drawReview();
			} );
			links.append( one );
		}
		const listed = r.open[ key ] === 'all';
		const list = el( 'button', 'lk', listed ? MESSAGES.hideProducts : MESSAGES.showProducts.replace( '%n', g.n ) );
		list.type = 'button';
		list.setAttribute( 'aria-expanded', String( listed ) );
		list.addEventListener( 'click', () => {
			r.open[ key ] = listed ? false : 'all';
			drawReview();
		} );
		links.append( list );
		box.append( links );
		if ( r.open[ key ] ) {
			const max = listed ? ( r.all[ key ] ? g.products.length : 30 ) : 1;
			const ul = el( 'ul', 'pl' );
			g.products.slice( 0, max ).forEach( ( x ) => ul.append( productOf( r, p, key, x, g.tone ) ) );
			box.append( ul );
			if ( listed && g.products.length > max ) {
				const all = el( 'button', 'lk', MESSAGES.showAll.replace( '%n', g.products.length ) );
				all.type = 'button';
				all.addEventListener( 'click', () => {
					r.all[ key ] = true;
					drawReview();
				} );
				box.append( all );
			}
		}
		return box;
	}

	/** A product under an outcome, with its example opened in place. */
	function productOf( r, p, key, x, tone ) {
		const open = !! r.open[ key + ':' + x.id ];
		const li = el( 'li' );
		const row = el( 'div', 'pt' );
		const b = el( 'button', 'lk', open ? MESSAGES.hideIt : MESSAGES.seeIt );
		b.type = 'button';
		b.setAttribute( 'aria-expanded', String( open ) );
		b.addEventListener( 'click', () => {
			r.open[ key + ':' + x.id ] = ! open;
			drawReview();
		} );
		row.append( el( 'span', '', x.title ), b );
		li.append( row );
		if ( open ) {
			li.append( examplePane( r, p.part, x, tone ) );
		}
		return li;
	}

	/** A product's example, asked for once. An outcome that writes nothing shows the product staying as it is, whatever a general read of its page would give. */
	function examplePane( r, part, x, tone ) {
		const k = part + ':' + x.id;
		const box = el( 'div', 'ex' );
		const got = r.examples[ k ];
		if ( got && got.error ) {
			box.append( notice( 'error', got.error ) );
			if ( sameSite( x.url ) ) {
				box.append( link( 'a', '', MESSAGES.linkedPage + ' ↗', x.url ) );
			}
		} else if ( got ) {
			box.append( exampleBody( got.parts[ 0 ], got.product ) );
		} else {
			box.append( spinning( MESSAGES.working ) );
			r.examples[ k ] = null;
			reading( { type: 'example', url: location.href, product: x.id, parts: [ part ], scope: 'layout', stays: tone !== 'change' } ).then( ( res ) => {
				r.examples[ k ] = res && res.ok ? res.data : { error: ( res && res.data && res.data.message ) || MESSAGES.failed };
				redraw( r );
			} );
		}
		return box;
	}

	/** Now beside after for one part, with where to see it for real. */
	function exampleBody( p, product ) {
		const box = el( 'div' );
		box.append( el( 'div', 'say', p.will === 'write' ? MESSAGES.willWrite : p.will === 'review' ? MESSAGES.willReview : MESSAGES.willNot ) );
		if ( product.match && ! product.match.ok && product.match.kind !== 'ok' ) { // the example may be wrong for a simpler reason: the wrong page
			const m = el( 'div', 'mt' );
			m.append( el( 'span', 'chip ' + product.match.kind, product.match.word ), document.createTextNode( ' ' + MESSAGES.pageIs.replace( '%t', product.page_title || '' ) + ' ' + product.match.help ) );
			box.append( m );
		}
		const links = el( 'div', 'xl' );
		const preview = ownLink( p.preview || '' );
		if ( preview ) {
			links.append( link( 'a', '', MESSAGES.previewOn + ' ↗', preview ) );
		}
		if ( sameSite( product.page ) ) {
			links.append( link( 'a', '', MESSAGES.linkedPage + ' ↗', product.page ) );
		}
		const view = ownLink( product.view || '' );
		if ( view ) {
			links.append( link( 'a', '', MESSAGES.openOn + ' ↗', view ) );
		}
		box.append( links );
		const same = ! p.will;
		const cols = el( 'div', same ? '' : 'cols' );
		if ( same ) {
			cols.append( columnOf( MESSAGES.stays.replace( '%l', String( p.label || '' ).toLowerCase() ), p, p.now, true ) ); // the product's current value, which a commit leaves: three lines are enough to recognise it
		} else {
			const counted = ( chars, count, n ) => ( p.kind === 'text' ? chars : count ).replace( '%n', Number( n ).toLocaleString() );
			const nowN = p.kind === 'text' ? p.now_chars : p.kind === 'pictures' ? p.now_n : p.now.length;
			const afterN = p.kind === 'text' ? p.after_chars : p.kind === 'pictures' ? p.after_n : p.after.length;
			cols.append( columnOf( counted( MESSAGES.nowChars, MESSAGES.nowCount, nowN ), p, p.now ), columnOf( counted( MESSAGES.afterChars, MESSAGES.afterCount, afterN ), p, p.after ) );
		}
		box.append( cols );
		if ( ! same && p.kind === 'text' ) {
			box.append( el( 'div', 'ky', MESSAGES.changedKey ) );
		}
		return box;
	}

	function columnOf( title, p, v, short ) {
		const col = el( 'div', 'col' );
		col.append( el( 'h4', '', title ) );
		if ( ! v.length ) {
			col.append( el( 'div', 'tx', MESSAGES.none ) );
		} else if ( p.kind === 'text' ) {
			const tx = el( 'div', short ? 'tx cl' : 'tx' );
			v.forEach( ( [ words, changed ] ) => tx.append( changed && p.will ? el( 'mark', '', words ) : document.createTextNode( words ), document.createTextNode( ' ' ) ) );
			col.append( tx );
		} else if ( p.kind === 'pictures' ) {
			const ph = el( 'div', 'ph' );
			v.filter( ( x ) => /^https?:\/\//i.test( x.url ) ).forEach( ( x ) => {
				const f = el( 'figure' );
				const img = el( 'img' );
				img.alt = '';
				img.referrerPolicy = 'no-referrer';
				img.loading = 'lazy';
				img.src = x.url;
				f.append( img );
				if ( x.tag ) {
					f.append( el( 'figcaption', '', x.tag ) );
				}
				ph.append( f );
			} );
			col.append( ph );
		} else {
			const ul = el( 'ul' );
			v.forEach( ( line ) => ul.append( el( 'li', '', line ) ) );
			col.append( ul );
		}
		return col;
	}

	/** Commit, and the way out; the layout's review also says how old its look is. */
	function reviewFoot( r ) {
		if ( r.scope === 'group' ) {
			return group().reviewFoot( r, hideReview );
		}
		if ( r.scope === 'assign' ) {
			return assign().foot( r );
		}
		const ft = el( 'div', 'shf' );
		if ( r.scope === 'links' ) {
			const shut = el( 'button', 'b', MESSAGES.close );
			shut.type = 'button';
			shut.addEventListener( 'click', hideReview );
			ft.append( shut );
			return ft;
		}
		if ( r.scope === 'layoutmap' ) {
			const go = el( 'button', 'b pr', r.m.go || '' );
			go.type = 'button';
			go.disabled = ! r.m.can;
			go.addEventListener( 'click', () => commitMap( r, go ) );
			const no = el( 'button', 'b', MESSAGES.close );
			no.type = 'button';
			no.addEventListener( 'click', hideReview );
			ft.append( go, no, el( 'div', 's', r.m.can ? MESSAGES.mapNote : '' ) );
			return ft;
		}
		const ids = wide( r ) ? commitIds( r ) : [];
		const writes = r.scope === 'product' ? included( r ) : [];
		const can = ! r.busy && ( wide( r ) ? ids.length > 0 : writes.length > 0 && !! r.data ); // nothing is committed that the review couldn't show
		const label = r.busy ? MESSAGES.working : wide( r ) ? ( can ? counted( MESSAGES.commitLayout, ids.length ) : MESSAGES.commitNoChange ) : writes.length ? counted( MESSAGES.commitParts, writes.length ) : r.parts.length ? MESSAGES.allLeftOut : MESSAGES.commitNoChange; // no promise of a commit until it's known
		const go = el( 'button', 'b pr', label );
		go.type = 'button';
		go.disabled = ! can;
		go.addEventListener( 'click', () => ( wide( r ) ? commitLayout( r, go ) : commitProduct( r, go ) ) );
		const no = el( 'button', 'b', MESSAGES.close );
		no.type = 'button';
		no.addEventListener( 'click', hideReview );
		const note = el( 'div', 's', can ? ( wide( r ) ? MESSAGES.commitNote : MESSAGES.commitNoteProduct ) : '' );
		const at = r.plans.length ? Math.min( ...r.plans.map( ( p ) => p.at || 0 ) ) : 0;
		if ( wide( r ) && ! r.busy && at ) {
			const mins = Math.max( 0, Math.round( ( Date.now() / 1000 - at ) / 60 ) );
			if ( mins > 0 ) {
				note.append( ' ' + counted( MESSAGES.looked, mins ) + ' ' );
				const again = el( 'button', 'lk', MESSAGES.lookAgain );
				again.type = 'button';
				again.addEventListener( 'click', () => {
					r.busy = ' ';
					lookFor( r, true );
				} );
				note.append( again );
			}
		}
		ft.append( go, no, note );
		return ft;
	}

	/** This product's review: the parts that change and aren't left out. */
	const included = ( r ) => going( r.c );

	/** The parts the review kept, to this product: the page as drawn is stored, and only those parts are written. */
	async function commitProduct( r, b ) {
		const parts = included( r );
		const html = state.base ? '' : pageCopy(); // from our own product page: the stored copy, never this page's HTML
		if ( parts.length && ( html || state.base ) ) {
			const pics = parts.includes( 'pictures' ) ? r.c.gallery : null; // written as set here; the other parts as the page is read
			const read = pics ? parts.filter( ( k ) => k !== 'pictures' ) : parts;
			const res = await working( b, MESSAGES.writing, () => ask( { type: 'write', url: at(), product: r.c.product, expect: read, only: read, gallery: pics ? pics.set : [], had: pics ? gallery().own( pics.g ) : null, how: pics ? pics.how : '', html } ) );
			if ( pics && res && res.ok && ! ( res.data && res.data.dry ) ) {
				state.gal = null;
			}
			forgetReviews();
			answered( res, MESSAGES.writeStarted );
		}
	}

	/** Protocol 13: the layout's map, committed from its review (the review is the second look the button used to ask for). */
	async function commitMap( r, b ) {
		const res = await working( b, MESSAGES.working, () => ask( { type: 'layoutmap', url: location.href, op: 'commit', layout: r.m.i, key: r.m.key || '', product: state.product, drill: state.drill } ) );
		forgetReviews();
		answered( res );
	}

	/** Each part that writes something to the layout's products, as one batch: one Undo puts them all back. */
	async function commitLayout( r, b ) {
		const go = r.plans.filter( ( p ) => p.ids.length );
		const batch = Date.now().toString( 36 );
		const said = [];
		let res = null;
		await working( b, MESSAGES.committing.replace( '%p', go.map( ( p ) => p.label ).join( ', ' ) ), async () => {
			for ( const p of go ) {
				res = await ask( { type: askType( r ), url: location.href, op: 'write', part: p.part, batch, product: state.product } );
				if ( ! res || ! res.ok ) {
					return;
				}
				said.push( ( res.data && res.data.message ) || '' );
			}
		} );
		if ( res && res.ok ) {
			res.data.message = said.join( ' ' );
		}
		forgetReviews();
		answered( res );
	}

	/* ── Drawing the server's description ──────────────────────────────── */

	const ask = ( msg ) => {
		const gone = { ok: false, data: { message: MESSAGES.reloaded } };
		try {
			return chrome.runtime.sendMessage( msg ).catch( () => gone );
		} catch ( e ) {
			return Promise.resolve( gone ); // a copy from before the extension reloaded throws instead of rejecting
		}
	};

	/**
	 * A look-up that changes nothing: lost on the way (no answer at all, and quickly), it is asked once more before the
	 * person is told (owner 2026-12-17: a review said the store didn't answer, and its request had never reached it).
	 */
	async function reading( msg ) {
		const since = Date.now();
		const res = await ask( msg );
		if ( ! res || res.ok || res.status !== 0 || ( res.data || {} ).connect || Date.now() - since > ASK_AGAIN.withinMs ) {
			return res;
		}
		await new Promise( ( go ) => window.setTimeout( go, ASK_AGAIN.afterMs ) );
		return ask( msg );
	}

	function notice( kind, text, button ) {
		const n = el( 'div', 'n ' + ( kind || '' ), text );
		if ( button ) {
			const b = el( 'button', 'b', button.label );
			b.addEventListener( 'click', button.run );
			n.append( el( 'br' ), b );
		}
		return n;
	}

	function spinning( text ) {
		const n = el( 'div', 'n' );
		n.append( el( 'span', 'spin' ), document.createTextNode( text ) );
		return n;
	}

	function busy( text ) {
		body.replaceChildren( spinning( text ) );
	}

	/** Only the store's own pages open from the panel. */
	function ownLink( href ) {
		try {
			return STORE.origin && new URL( href ).origin === STORE.origin ? href : '';
		} catch ( e ) {
			return '';
		}
	}

	function link( tag, cls, text, href ) {
		const a = el( tag, cls, text );
		a.href = href;
		a.target = '_blank';
		a.rel = 'noopener';
		return a;
	}

	function button( a ) {
		const b = el( 'button', 'b' + ( a.primary ? ' pr' : '' ), a.label || '' );
		if ( a.help ) {
			b.title = a.help;
		}
		b.addEventListener( 'click', () => act( a, b ) );
		return b;
	}

	/** What a row's criteria read, outlined until the pointer leaves it. A site's tab step (":tab()") isn't a selector here. */
	function peekDraw() {
		while ( layer.children.length < peeking.length ) {
			layer.append( el( 'i' ) );
		}
		Array.from( layer.children ).forEach( ( b, n ) => {
			const r = peeking[ n ] && peeking[ n ].isConnected ? peeking[ n ].getBoundingClientRect() : null;
			b.hidden = ! r || ! r.width || ! r.height;
			if ( ! b.hidden ) {
				b.style.cssText = `left:${ r.left }px;top:${ r.top }px;width:${ r.width }px;height:${ r.height }px`;
			}
		} );
		peekFrame = peeking.length ? window.requestAnimationFrame( peekDraw ) : 0;
	}
	/** The smallest box on the page holding both ends of a text, spaces aside; failing that, the one holding its start. */
	function textBox( [ start, end ] ) {
		const bare = ( t ) => t.replace( /\s+/g, '' );
		const [ a, b ] = [ bare( start ), bare( end ) ];
		const boxes = Array.from( document.querySelectorAll( 'body div, body section, body article, body main, body td' ) ).map( ( e ) => [ e, bare( e.textContent ) ] ).filter( ( [ , t ] ) => t.includes( a ) );
		const both = boxes.filter( ( [ , t ] ) => t.includes( b ) );
		const best = ( both.length ? both : boxes ).sort( ( x, y ) => x[ 1 ].length - y[ 1 ].length )[ 0 ];
		return best ? [ best[ 0 ] ] : [];
	}
	/**
	 * The words the reader took, as they stand on the page: `ends` are each block's opening and closing words, in order.
	 * Blocks with nothing but spaces and signs between them share one outline; where the page has words the reader left out
	 * (a requirements list), the outline stops and the next one starts after them. Nothing drawn: none.
	 */
	function readBoxes( ends ) {
		const bare = ( t ) => t.replace( /\s+/g, '' );
		const blocks = ends.map( ( e ) => e.map( bare ) );
		const holds = Array.from( document.querySelectorAll( 'body div, body section, body article, body main, body td' ) ).map( ( e ) => [ e, bare( e.textContent ) ] )
			.filter( ( [ , t ] ) => t.includes( blocks[ 0 ][ 0 ] ) && t.includes( blocks[ blocks.length - 1 ][ 1 ] ) ).sort( ( x, y ) => x[ 1 ].length - y[ 1 ].length );
		const walk = document.createTreeWalker( holds.length ? holds[ 0 ][ 0 ] : document.body, NodeFilter.SHOW_TEXT, ( n ) => ( n.parentElement.closest( 'script, style, noscript, template' ) ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT ) );
		const nodes = []; // [ text node, where its words start in all ]
		let all = '';
		while ( walk.nextNode() ) {
			nodes.push( [ walk.currentNode, all.length ] );
			all += bare( walk.currentNode.data );
		}
		const runs = [];
		let from = 0;
		blocks.forEach( ( [ a, b ] ) => {
			const start = all.indexOf( a, from );
			const last = start < 0 ? -1 : all.indexOf( b, start );
			if ( last < 0 ) {
				return; // the reader reworded it, or the page changed: the blocks around it still show
			}
			const run = runs[ runs.length - 1 ];
			from = last + b.length;
			if ( run && ! /[\p{L}\p{N}]/u.test( all.slice( run.end, start ) ) ) {
				run.end = from;
			} else {
				runs.push( { start, end: from } );
			}
		} );
		let near = 0; // runs come in page order: each search goes on from the node before
		/** The text node holding the word character at `i`, and where in it that character is. */
		const spot = ( i ) => {
			while ( near + 1 < nodes.length && nodes[ near + 1 ][ 1 ] <= i ) {
				near++;
			}
			const [ node, at ] = nodes[ near ];
			let n = -1;
			for ( let left = i - at; left >= 0; left-- ) {
				do {
					n++;
				} while ( /\s/.test( node.data[ n ] ) );
			}
			return [ node, n ];
		};
		return runs.map( ( run ) => {
			const [ first, a ] = spot( run.start );
			const [ last, b ] = spot( run.end - 1 );
			const range = document.createRange();
			range.setStart( first, a );
			range.setEnd( last, b + 1 );
			return { // what peekOn() and peekDraw() ask of an element
				get isConnected() {
					return first.isConnected && last.isConnected;
				},
				contains: () => false,
				getBoundingClientRect() {
					const r = range.getBoundingClientRect();
					return r.width && r.height ? new DOMRect( r.x - PEEK.pad, r.y - PEEK.pad, r.width + 2 * PEEK.pad, r.height + 2 * PEEK.pad ) : r;
				},
				scrollIntoView: ( how ) => first.parentElement.scrollIntoView( how ),
			};
		} ).filter( ( x ) => x.getBoundingClientRect().height );
	}
	/** Each item's own element on the page, the smallest showing its opening words: the items can sit in separate lists. */
	function itemBoxes( items ) {
		const bare = ( t ) => t.replace( /\s+/g, '' );
		const boxes = Array.from( document.querySelectorAll( 'body li, body dd, body td, body p' ) ).filter( ( e ) => e.getClientRects().length ).map( ( e ) => [ e, bare( e.textContent ) ] );
		return items.flatMap( ( item ) => {
			const words = bare( item ).slice( 0, PEEK.words );
			const best = boxes.filter( ( [ , t ] ) => t.includes( words ) ).sort( ( x, y ) => x[ 1 ].length - y[ 1 ].length )[ 0 ];
			return best ? [ best[ 0 ] ] : [];
		} );
	}
	/**
	 * What shows each of a part's items on the page (owner 2026-12-09: "the user needs to be able to view what content makes
	 * that evaluation"): the pictures, players and links whose address holds the item's key (a video's id, an address's path).
	 * Looked up each time, so a player a button opened after the panel drew is found. One hidden (a closed pop-up) isn't.
	 */
	function mediaBoxes( keys, pics ) { // pics: pictures only, not a link or a button that names one (our own page's choices do)
		const tests = keys.filter( Boolean ).map( ( k ) => k.toLowerCase() ).map( ( k ) => {
			const re = k[ 0 ] === '/' ? new RegExp( k.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' ) + MEDIA.sized, 'i' ) : null; // a file's name: at whatever size the site shows it, and never the start of another's
			return re ? ( v ) => re.test( v ) : ( v ) => v.includes( k );
		} );
		const bare = ( v ) => {
			try {
				return decodeURIComponent( v ).toLowerCase();
			} catch ( e ) {
				return v.toLowerCase();
			}
		};
		const out = new Set();
		document.querySelectorAll( MEDIA.sel ).forEach( ( e ) => {
			const vals = Array.from( e.attributes ).filter( ( a ) => MEDIA.attrs.test( a.name ) ).map( ( a ) => bare( a.value ) );
			if ( ! vals.some( ( v ) => tests.some( ( t ) => t( v ) ) ) || ( pics && ! /^(?:IMG|SOURCE)$/.test( e.nodeName ) && ! e.querySelector( 'img' ) ) ) {
				return;
			}
			let box = e.nodeName === 'SOURCE' ? e.parentElement : e;
			for ( let up = 0; box && ! box.getClientRects().length && up < ( pics ? 0 : MEDIA.climb ); up++ ) { // a picture not drawn (a hidden card's, a slide's) isn't the box around it
				box = box.parentElement; // a <picture>'s <source>, a player's wrapper drawn by its parent
			}
			if ( box && box.getClientRects().length ) {
				out.add( box );
			}
		} );
		return [ ...out ];
	}
	/** An element plays what re says: itself or a player, source or link inside it. */
	function plays( e, re ) {
		return [ e, ...e.querySelectorAll( 'iframe, video, audio, source, embed, a[href]' ) ].some( ( x ) => PLAY_ATTRS.some( ( a ) => re.test( x.getAttribute( a ) || '' ) ) || re.test( x.currentSrc || '' ) );
	}
	function peekOn( r, now ) {
		peekOff();
		try {
			const re = PLAYS[ ( r.key || '' ).split( ':' ).pop() ];
			const read = r.ends && r.ends.length ? readBoxes( r.ends ) : [];
			const all = read.length ? read : r.sel ? Array.from( document.querySelectorAll( r.sel.replace( /:tab\([^)]*\)/g, '' ) ) ).filter( ( e ) => ! re || plays( e, re ) ) : r.keys ? mediaBoxes( r.keys, r.pics ) : r.items ? itemBoxes( r.items ) : textBox( r.find );
			peeking = all.filter( ( e ) => ! all.some( ( o ) => o !== e && o.contains( e ) ) ).slice( 0, PEEK.max );
		} catch ( e ) {
			peeking = [];
		}
		peekDraw();
		const inView = ( e ) => {
			const r = e.getBoundingClientRect();
			return r.bottom > 0 && r.top < window.innerHeight;
		};
		if ( peeking.length && ( now || ! peeking.some( inView ) ) ) {
			peekWait = window.setTimeout( () => peeking[ 0 ] && peeking[ 0 ].scrollIntoView( { block: 'center', behavior: 'instant' } ), now ? 0 : PEEK.waitMs ); // a snap, as in the mapper (owner 2026-12-16); a pointer passing over rows doesn't move the page
		}
		return peeking.length;
	}
	function peekOff() {
		window.clearTimeout( peekWait );
		window.cancelAnimationFrame( peekFrame );
		peeking = [];
		Array.from( layer.children ).forEach( ( b ) => {
			b.hidden = true;
		} );
	}

	/**
	 * An open row's items (owner 2026-12-09): what the product has for the part, each outlined on the page while pointed at
	 * and brought into view when clicked, with whether the page shows it now. Pictures and links say so item by item; text
	 * (a description, requirements) is shown by the row's own outline.
	 */
	function hasList( r, look ) {
		const list = el( 'ul', 'has' );
		let away = false;
		r.has.forEach( ( h ) => {
			const li = el( 'li' );
			const target = h.m ? { keys: [ h.m ] } : r.items && r.items.length ? { items: [ h.t ] } : look;
			if ( h.i && /^https?:\/\//i.test( h.i ) ) {
				const img = el( 'img' );
				img.alt = '';
				img.referrerPolicy = 'no-referrer';
				img.loading = 'lazy';
				img.src = h.i;
				li.append( img );
			}
			const show = el( 'button', 'hi', h.t || '' );
			show.type = 'button';
			show.title = MESSAGES.hasFind;
			li.append( show );
			const mark = el( 'span' );
			const seen = () => {
				const on = mediaBoxes( [ h.m ] ).length > 0;
				mark.className = on ? 'on' : 'off';
				mark.textContent = on ? `✓ ${ MESSAGES.hasOn }` : `✗ ${ MESSAGES.hasOff }`;
				return on;
			};
			if ( h.m ) {
				away = ! seen() || away;
				li.append( mark );
			}
			if ( h.u && /^https?:\/\//i.test( h.u ) ) {
				const a = link( 'a', '', '↗', h.u );
				a.title = h.u;
				li.append( a );
			}
			if ( target ) {
				[ 'mouseenter', 'focusin' ].forEach( ( t ) => li.addEventListener( t, ( e ) => {
					e.stopPropagation();
					if ( h.m ) {
						seen(); // a pop-up's player opened since the row drew
					}
					peekOn( target );
				} ) );
				li.addEventListener( 'mouseleave', () => look && peekOn( look ) );
				show.addEventListener( 'click', () => peekOn( target, true ) );
			}
			list.append( li );
		} );
		const player = /:(?:videos|audio)$/.test( r.key || '' ); // the pictures' own reasons differ: from another page, or uploaded
		return [ el( 'div', 'has-t', MESSAGES.hasTitle ), list, ...( away && player ? [ el( 'div', 'has-away', MESSAGES.hasAway ) ] : [] ) ];
	}

	function gallery() {
		state.tiles = state.tiles || GALLERY.create( { el, root, peekOn } );
		return state.tiles;
	}

	/** The pictures as set for this product: how it follows its page, or the set made by hand. */
	function setNow( g ) {
		return state.gal.set || gallery().preset( g, state.gal.how );
	}

	/** A Pictures row's before and after: what is set here is committed with the product's other parts (settle()). */
	function galleryOf( g, look ) {
		const keep = ( next ) => {
			Object.assign( state.gal, next );
			draw( state.panel );
			if ( state.shown === 'product' ) {
				drawReview();
			}
		};
		return gallery().view( {
			g,
			look,
			set: setNow( g ),
			how: state.gal.set ? '' : state.gal.how,
			onHow: ( how ) => {
				keep( { how, set: null } );
				ask( { type: 'pictures', op: 'how', how, url: at(), product: g.product } ); // kept for this product: its page is followed this way from now on
			},
			onSet: ( set ) => keep( { set } ),
			onNever: ( picture, b ) => act( { kind: 'veto', picture, product: g.product }, b ),
			onDetail: ( b ) => getDetail( g.product, b ),
		} );
	}

	/** The maker's larger copies of the pictures a product has (PictureDetail); $drill: the view it was asked from. */
	async function getDetail( product, b, drill ) {
		answered( await working( b, MESSAGES.working, () => ask( { type: 'pictures', op: 'detail', url: at(), product, drill: drill || '' } ) ) );
	}

	/**
	 * Before the panel is drawn: the pictures as set here join this product's changes, or leave them. What was set is kept
	 * while the product and its page have the same pictures.
	 */
	function settle( panel ) {
		const rows = [ ...( panel.parts || [] ).map( ( p ) => p.product ), ...( panel.sections || [] ).flatMap( ( s ) => s.rows || [] ) ];
		const row = GALLERY && rows.find( ( r ) => r && r.gallery );
		const c = commitOf( panel );
		if ( ! row || ! c || row.gallery.waits ) {
			return;
		}
		const g = row.gallery;
		const of = [ g.product, g.how, ...g.now.map( ( x ) => x.t ), ...g.page.map( ( x ) => x.t ) ].join( '|' );
		if ( ! state.gal || state.gal.of !== of ) {
			state.gal = { of, how: g.how, set: null };
		}
		c.read = c.read || c.writes || []; // as the server sent it
		row.was = row.was || { status: row.status };
		row.value = g.value || row.value;
		row.tier = row.tier === 'auto' ? 'seen' : row.tier; // never in the OK fold: its pictures are there to be looked at
		const set = setNow( g );
		c.gallery = gallery().same( set, gallery().own( g ) ) ? null : { set, how: state.gal.set ? 'keep' : state.gal.how, g };
		c.writes = [ ...c.read.filter( ( k ) => k !== 'pictures' ), ...( c.gallery ? [ 'pictures' ] : [] ) ];
		c.shows = c.shows || { link: c.preview };
		c.preview = c.gallery && c.writes.length === 1 ? null : c.shows.link; // it shows what the page gives, not a set made here
		row.status = c.gallery ? { kind: 'change', word: MESSAGES.chipWill, help: MESSAGES.galWill } : row.was.status;
	}

	function rowOf( r ) {
		const row = el( 'div', 'row' );
		const keys = ( r.has || [] ).map( ( h ) => h.m ).filter( Boolean );
		const gal = GALLERY && state.gal && r.gallery && ! r.gallery.waits ? gallery() : null;
		const look = gal && ! r.sel ? { keys: gal.keysOf( r.gallery ), pics: true } : r.sel || r.find || ( r.items && r.items.length ) ? r : keys.length ? { keys } : null;
		if ( look ) {
			row.classList.add( 'shows' );
			[ 'mouseenter', 'focusin' ].forEach( ( t ) => row.addEventListener( t, () => {
				peekOn( Object.assign( { key: r.key }, look ) );
				if ( ! peeking.length && PLAYS[ ( r.key || '' ).split( ':' ).pop() ] ) {
					row.title = MESSAGES.hasAway; // nothing outlined: its player isn't drawn until a button opens it
				}
			} ) );
			[ 'mouseleave', 'focusout' ].forEach( ( t ) => row.addEventListener( t, () => {
				peekOff();
				if ( row.title === MESSAGES.hasAway ) {
					row.title = ''; // the hint is for this hover only; a field row keeps its own title
				}
			} ) );
		}
		const txt = el( 'div' );
		const href = r.href ? ownLink( r.href ) : '';
		let label;
		let go = null;
		const field = !! r.ctl; // protocol 14: a form field, opened for its controls
		const open = field && state.field === r.key;
		if ( field ) {
			row.classList.add( 'fld' );
			row.classList.toggle( 'open', open );
			row.dataset.key = r.key;
			row.tabIndex = 0;
			row.setAttribute( 'role', 'button' );
			row.setAttribute( 'aria-expanded', String( open ) );
			row.title = open ? '' : MESSAGES.fieldOpen;
			const turn = ( e ) => {
				if ( e.target.closest( 'button, a, input, textarea, .gal' ) ) {
					return;
				}
				if ( e.type === 'keydown' ) {
					if ( e.key === 'Escape' && open ) {
						e.stopPropagation();
					} else if ( e.key !== 'Enter' && e.key !== ' ' ) {
						return;
					}
					e.preventDefault();
				} else if ( open ) {
					return; // a click inside an open row is for its controls
				}
				state.field = open ? '' : r.key;
				draw( state.panel );
				const again = [ ...body.querySelectorAll( '.row.fld' ) ].find( ( x ) => x.dataset.key === r.key ); // (CSS here is the panel's style sheet, not window.CSS)
				if ( again ) {
					again.focus( { preventScroll: true } );
				}
			};
			row.addEventListener( 'click', turn );
			row.addEventListener( 'keydown', turn );
			label = el( 'div', 'l', r.label || '' );
		} else if ( r.action && r.hint ) { // protocol 6: the whole row opens picking for its part
			go = el( 'span', 'go', r.hint + ' ›' );
			row.classList.add( 'pick' );
			row.tabIndex = 0;
			row.setAttribute( 'role', 'button' );
			row.title = r.hint;
			const run = ( e ) => {
				if ( e.target.closest( 'button, a, input, textarea' ) ) {
					return; // a thumbnail's ×, a link: their own click
				}
				if ( e.type === 'keydown' ) {
					if ( e.key !== 'Enter' && e.key !== ' ' ) {
						return;
					}
					e.preventDefault();
				}
				act( r.action, go );
			};
			row.addEventListener( 'click', run );
			row.addEventListener( 'keydown', run );
			label = el( 'div', 'l', r.label || '' );
		} else if ( r.action ) {
			label = el( 'button', 'l', r.label || '' );
			label.type = 'button';
			label.addEventListener( 'click', () => act( r.action, label ) );
		} else {
			label = href ? link( 'a', 'l', r.label || '', href ) : el( 'div', 'l', r.label || '' );
		}
		const line = el( 'div', 'lh' );
		if ( field ) {
			line.append( el( 'span', 'cv', open ? '▾' : '▸' ) );
		}
		line.append( label );
		if ( r.tag ) { // protocol 13: the site map's step this part is
			line.append( el( 'span', 'tag', r.tag ) );
		}
		const sw = pickSwitch( r );
		if ( sw ) {
			line.append( sw );
		}
		const leftNow = ( r.key || '' ).startsWith( 'product:' ) && state.outFor === state.product && !! state.out[ r.key.slice( 'product:'.length ) ];
		const chip = leftNow ? el( 'span', 'chip same', MESSAGES.chipLeftOut ) : r.status ? el( 'span', 'chip ' + ( r.status.kind || '' ), r.status.word || '' ) : null;
		const why = r.status && ( r.status.kind === 'missing' || r.status.kind === 'review' ) && r.status.help ? el( 'div', 'why', r.status.help ) : null;
		if ( chip ) {
			chip.title = leftNow ? MESSAGES.rowLeftOut : r.status.help || '';
			line.append( chip );
		}
		if ( r.stock ) {
			const s = el( 'span', 'chip ' + r.stock.kind, r.stock.word );
			s.title = MESSAGES.stockOn;
			line.append( s );
		}
		txt.append( line );
		if ( r.value && /^https?:\/\//.test( r.value_url || '' ) ) { // a maker's page: the value opens it in a new tab
			const v = el( 'div', 'v' );
			v.append( link( 'a', '', r.value, r.value_url ) );
			txt.append( v );
		} else if ( r.value ) {
			txt.append( el( 'div', 'v', r.value ) );
		}
		if ( why ) {
			txt.append( why );
		}
		if ( r.criteria && ! sw ) { // with the switch, the criteria are its tooltip
			txt.append( el( 'div', 'cr', r.criteria ) );
		}
		if ( gal ) {
			txt.append( galleryOf( r.gallery, look ) );
		} else if ( open && r.has && r.has.length ) {
			txt.append( ...hasList( r, look ) );
		}
		if ( open ) {
			txt.append( fieldControls( r ) );
		}
		[].concat( r.also || [] ).filter( ( x ) => x.action ).forEach( ( x ) => { // protocol 12: a second thing the row does (a part not on this layout's pages, or back), or several
			const also = el( 'button', 'b also', x.label || '' );
			also.type = 'button';
			also.title = x.help || '';
			also.addEventListener( 'click', () => act( x.action, also ) );
			txt.append( also );
		} );
		if ( r.look && r.look.length ) {
			txt.append( lookLine( r.look, r.look_lead ) );
		}
		if ( ! gal && Array.isArray( r.thumbs ) && r.thumbs.length ) {
			const th = el( 'div', 'th' );
			r.thumbs.forEach( ( src ) => {
				if ( /^https?:\/\//i.test( src ) ) {
					const wrap = el( 'span' );
					const img = el( 'img' );
					img.alt = '';
					img.referrerPolicy = 'no-referrer';
					img.loading = 'lazy';
					img.src = src;
					img.title = src;
					wrap.append( img );
					if ( r.thumb_action ) {
						const x = el( 'button', '', '×' );
						x.type = 'button';
						x.title = r.thumb_action.label || '';
						x.setAttribute( 'aria-label', r.thumb_action.label || '' );
						x.addEventListener( 'click', () => act( Object.assign( {}, r.thumb_action, { picture: src, product: state.product } ), x ) );
						wrap.append( x );
					}
					th.append( wrap );
				}
			} );
			txt.append( th );
		}
		if ( go ) {
			txt.append( go );
		}
		if ( r.away ) {
			const away = el( 'button', 'lk', r.away.label );
			away.type = 'button';
			away.addEventListener( 'click', () => act( { kind: 'hand', op: 'visit', url: r.away.url, product: 0, title: '' }, away ) );
			txt.append( away );
		}
		if ( r.edit ) {
			txt.append( typedField( r ) );
		}
		if ( r.brand ) {
			txt.append( brandPick( r.brand ) );
		}
		if ( r.site ) {
			txt.append( siteField( r.site ) );
		}
		if ( r.website ) {
			txt.append( r.website.find ? siteOwner( r.website ) : websiteField( r.website ) );
		}
		if ( r.match ) {
			txt.append( matchActions( r.match, true ) );
		}
		if ( r.proposal ) {
			txt.append( proposalActions( r.proposal, true ) );
		}
		row.append( txt );
		return row;
	}

	/**
	 * Where else a part may be (PictureSources): the maker's other pages as links, then the shops as one chooser (owner
	 * 2026-12-19: "other resellers should be available from which to choose"); each opens there with the product in hand.
	 * lead: the server's words before the links (the part's own, or a layout's part that may be on another page).
	 */
	function lookLine( list, lead ) {
		const box = el( 'div', 'lo' );
		box.append( el( 'span', '', lead || MESSAGES.lookElse ) );
		list.filter( ( x ) => ! x.shop ).forEach( ( x ) => {
			const b = el( 'button', 'lk', `${ x.label } ↗` );
			b.type = 'button';
			b.title = x.help || '';
			b.addEventListener( 'click', () => act( x.action, b ) );
			box.append( b );
		} );
		const shops = list.filter( ( x ) => x.shop );
		if ( shops.length ) {
			const wrap = el( 'span', 'lshop' );
			const pick = el( 'select' );
			pick.setAttribute( 'aria-label', MESSAGES.lookShops );
			shops.forEach( ( x, i ) => {
				const o = el( 'option', '', x.label );
				o.value = String( i );
				pick.append( o );
			} );
			const go = el( 'button', 'lk', MESSAGES.lookSearch );
			go.type = 'button';
			const said = () => {
				go.title = shops[ Number( pick.value ) ].help || MESSAGES.lookShopHelp;
			};
			said();
			pick.addEventListener( 'change', said );
			go.addEventListener( 'click', () => act( shops[ Number( pick.value ) ].action, go ) );
			wrap.append( pick, go );
			box.append( wrap );
		}
		return box;
	}

	/**
	 * Owner 2026-12-17 ("a mini UI allowing the user to select layouts of different relevances to be worked/populated with
	 * layout parameters below once selected"): the site's layouts as small buttons, the one most products use first.
	 */
	function chooserOf( p ) {
		const box = el( 'div', 'lyt' );
		const set = el( 'div', 'pk' );
		set.setAttribute( 'role', 'group' );
		set.setAttribute( 'aria-label', p.label || '' );
		( p.items || [] ).forEach( ( x ) => {
			const b = el( 'button' );
			b.type = 'button';
			b.title = x.title || '';
			b.setAttribute( 'aria-pressed', String( !! x.on ) );
			b.append( el( 'b', '', x.name ), el( 'span', '', x.count || '' ), el( 'span', 'st ' + ( x.status.kind || '' ), x.status.word || '' ) );
			if ( x.here ) {
				b.append( el( 'span', 'hr', MESSAGES.layoutHere ) );
			}
			b.addEventListener( 'click', () => x.on || act( { kind: 'drill', drill: x.drill }, b ) );
			set.append( b );
		} );
		box.append( el( 'div', 'ph', p.label || '' ), set, el( 'div', 'hp', p.help || '' ) );
		return box;
	}

	/** The layout chosen: its name, how far its map is, and whose products are on it. */
	function chosenOf( c ) {
		const box = el( 'div', 'ch' );
		const line = el( 'div', 'lh' );
		line.append( el( 'div', 'l', c.title || '' ) );
		if ( c.badge && c.badge.word ) {
			line.append( el( 'span', 'chip ' + ( c.badge.kind || '' ), c.badge.word ) );
		}
		box.append( line, el( 'div', 'v', c.text || '' ) );
		return box;
	}

	/** On one of our product pages: its brand, chosen by name. Open at once when it has none. */
	function brandPick( b ) {
		const box = el( 'div', 'ma' );
		const form = el( 'div', 'edf' );
		form.hidden = ! b.open;
		const input = el( 'input' );
		input.type = 'search';
		input.placeholder = MESSAGES.brandFind;
		input.setAttribute( 'aria-label', MESSAGES.brandFind );
		const list = el( 'div' );
		const paste = el( 'div', 'pa' );
		paste.append( input );
		form.append( el( 'h4', '', MESSAGES.brandHead ), paste, list );
		if ( ! b.open ) {
			const open = el( 'button', 'lk', MESSAGES.changeBrand );
			open.type = 'button';
			open.addEventListener( 'click', () => {
				form.hidden = ! form.hidden;
				input.focus();
			} );
			box.append( open );
		}
		const pick = async ( x, use ) => answered( await working( use, MESSAGES.saving, () => ask( { type: 'mapping', url: location.href, op: 'brand', product: b.product, term: x.term, panel: 1 } ) ) );
		brandSearch( input, list, b.product, ( x ) => [ plainButton( MESSAGES.use, ( use ) => pick( x, use ) ) ] );
		box.append( form );
		return box;
	}

	/** A plain button in a row's form. */
	function plainButton( text, run, cls ) {
		const b = el( 'button', cls || 'b', text );
		b.type = 'button';
		b.addEventListener( 'click', () => run( b ) );
		return b;
	}

	/** Lists the brands named like what is typed into `input`, each with the buttons `acts` gives it. */
	function brandSearch( input, list, product, acts ) {
		let timer = 0;
		let seq = 0;
		input.addEventListener( 'input', () => {
			window.clearTimeout( timer );
			timer = window.setTimeout( async () => {
				const q = input.value.trim();
				const mine = ++seq;
				if ( q.length < 2 ) {
					list.replaceChildren();
					return;
				}
				list.replaceChildren( spinning( MESSAGES.searching ) );
				const res = await ask( { type: 'mapping', url: location.href, op: 'brands', product, q } );
				if ( mine !== seq ) {
					return; // a newer search is on its way
				}
				const rows = ( res && res.ok && res.data.rows ) || [];
				list.replaceChildren( ...( rows.length ? rows.map( ( x ) => {
					const row = el( 'div', 'lp' );
					row.append( el( 'div', 'lw', x.name + ( x.site ? ' · ' + x.site : '' ) ), ...acts( x ) );
					return row;
				} ) : [ el( 'div', 'pl2', MESSAGES.brandNone ) ] ) );
			}, 400 );
		} );
	}

	/** Saves a choice about a brand's sites (mapping()'s SITE_OPS); the answer redraws the panel. */
	const tellSite = async ( op, b, x, target ) => answered( await working( b, MESSAGES.saving, () => ask( { type: 'mapping', url: location.href, op, product: x.product || state.product, term: x.term, target, panel: 1 } ) ) );

	/**
	 * Owner 2026-12-21: a brand's website put right where it is seen to be wrong, on the maker's page and on our product's
	 * page. The site in question (`here`) as its brand website or one more of its sites, then, opened, every site it lists.
	 */
	function websiteField( x ) {
		const box = el( 'div', 'ma' );
		if ( x.here ) {
			const acts = el( 'div', 'wa' );
			if ( x.main ) {
				acts.append( plainButton( MESSAGES.makeSite.replace( '%h', x.here ), ( b ) => tellSite( 'main', b, x, x.address ), x.first ? 'b pr' : 'b' ) );
			}
			if ( ! x.listed && x.site ) {
				acts.append( plainButton( MESSAGES.alsoSite.replace( '%h', x.here ), ( b ) => tellSite( 'site', b, x, x.here ) ) );
			}
			box.append( acts );
		}
		const form = el( 'div', 'edf' );
		form.hidden = true;
		const field = el( 'input' );
		field.type = 'url';
		field.placeholder = 'https://';
		field.value = x.site || '';
		field.setAttribute( 'aria-label', MESSAGES.siteType );
		const save = () => field.value.trim() && field.value.trim() !== x.site && tellSite( 'main', go, x, field.value.trim() );
		const go = plainButton( MESSAGES.save, save );
		field.addEventListener( 'keydown', ( e ) => {
			if ( e.key === 'Enter' ) {
				e.preventDefault();
				save();
			}
		} );
		const paste = el( 'div', 'pa' );
		paste.append( field, go );
		form.append( el( 'h4', '', MESSAGES.siteList.replace( '%b', x.name ) ) );
		( x.sites || [] ).forEach( ( s ) => {
			const row = el( 'div', 'lp' );
			row.append( el( 'div', 'lw', [ s.host, s.main ? MESSAGES.siteMain : '', s.n + ( s.n === 1 ? ' product' : ' products' ) ].filter( Boolean ).join( ' · ' ) ) );
			if ( ! s.main && s.host !== x.here ) {
				row.append( plainButton( MESSAGES.siteUse, ( b ) => tellSite( 'main', b, x, s.host ) ) );
			}
			if ( ! s.n ) { // the store keeps a site its products link to
				let armed = false;
				row.append( plainButton( MESSAGES.siteOff, ( b ) => {
					if ( ! armed ) {
						armed = true;
						b.textContent = MESSAGES.siteOffGo;
						return;
					}
					tellSite( 'offsite', b, x, s.host );
				} ) );
			}
			form.append( row );
		} );
		form.append( el( 'div', 'pl2', MESSAGES.siteType ), paste );
		box.append( plainButton( MESSAGES.siteEdit, () => {
			form.hidden = ! form.hidden;
		}, 'lk' ), form );
		return box;
	}

	/** On a maker's page: the brand this site belongs to, found by name. */
	function siteOwner( x ) {
		const box = el( 'div', 'ma' );
		const form = el( 'div', 'edf' );
		form.hidden = ! x.open;
		const input = el( 'input' );
		input.type = 'search';
		input.placeholder = MESSAGES.brandFind;
		input.setAttribute( 'aria-label', MESSAGES.siteFind );
		const list = el( 'div' );
		const paste = el( 'div', 'pa' );
		paste.append( input );
		form.append( el( 'h4', '', MESSAGES.siteFind ), paste, list );
		brandSearch( input, list, state.product, ( b ) => [
			plainButton( MESSAGES.siteUse, ( use ) => tellSite( 'main', use, b, x.address ) ),
			...( b.site ? [ plainButton( MESSAGES.siteAlso, ( use ) => tellSite( 'site', use, b, x.here ) ) ] : [] ),
		] );
		if ( ! x.open ) {
			box.append( plainButton( MESSAGES.siteOther, () => {
				form.hidden = ! form.hidden;
				input.focus();
			}, 'lk' ) );
		}
		box.append( form );
		return box;
	}

	/** On one of our product pages: the site of a brand that has none, or the word that it has none. */
	function siteField( x ) {
		const box = el( 'div', 'ma' );
		const form = el( 'div', 'edf' );
		const tell = async ( op, b, target ) => answered( await working( b, MESSAGES.saving, () => ask( { type: 'mapping', url: location.href, op, product: x.product, term: x.term, target, panel: 1 } ) ) );
		if ( x.add ) {
			const add = el( 'button', 'b', MESSAGES.addSite.replace( '%h', x.add ).replace( '%b', x.name ) );
			add.type = 'button';
			add.addEventListener( 'click', () => tell( 'site', add, x.add ) );
			box.append( add );
			return box;
		}
		const paste = el( 'div', 'pa' );
		const field = el( 'input' );
		field.type = 'url';
		field.placeholder = 'https://';
		field.setAttribute( 'aria-label', MESSAGES.sitePaste );
		const go = el( 'button', 'b', MESSAGES.use );
		go.type = 'button';
		const save = () => field.value.trim() && tell( 'site', go, field.value.trim() );
		go.addEventListener( 'click', save );
		field.addEventListener( 'keydown', ( e ) => {
			if ( e.key === 'Enter' ) {
				e.preventDefault();
				save();
			}
		} );
		paste.append( field, go );
		form.append( el( 'h4', '', MESSAGES.siteHead ), el( 'div', 'pl2', MESSAGES.sitePaste ), paste );
		if ( ! x.gone ) {
			const none = el( 'button', 'b', MESSAGES.noSite );
			none.type = 'button';
			let armed = false;
			none.addEventListener( 'click', () => {
				if ( ! armed ) {
					armed = true;
					none.textContent = MESSAGES.noSiteGo;
					return;
				}
				tell( 'nosite', none, '' );
			} );
			form.append( none );
		}
		box.append( form );
		return box;
	}

	/**
	 * What a person can decide about a product's vendor page: it's right, or it isn't: then the maker doesn't publish it
	 * (a second click, with Put it back) or the right page is set in Product Data. $inPanel: the answer redraws the panel.
	 */
	function matchActions( m, inPanel, done ) {
		const box = el( 'div', 'ma' );
		const tell = async ( op, b, extra ) => {
			const res = await working( b, MESSAGES.saving, () => ask( Object.assign( { type: 'mapping', url: location.href, op, product: m.product, panel: inPanel ? 1 : 0 }, extra ) ) );
			if ( inPanel || ! res || ! res.ok ) {
				answered( res );
			}
			return res;
		};
		const lk = ( text, run ) => {
			const b = el( 'button', 'lk', text );
			b.type = 'button';
			b.addEventListener( 'click', () => run( b ) );
			return b;
		};
		if ( m.ok ) {
			box.append( lk( MESSAGES.unsure, ( b ) => tell( 'unsure', b ) ) );
			return box;
		}
		const more = el( 'div', 'edf' );
		more.hidden = ! m.empty && ! ( m.likely || [] ).some( ( p ) => p.proposed ); // a page proposed for it shows at once
		/** The right page set: inside the sheet the row says so, with Undo. */
		const setTo = async ( target, b ) => {
			const res = await tell( 'set', b, { target } );
			if ( res && res.ok && ! inPanel ) {
				const line = el( 'div', 'v', res.data.message || '' );
				const x = res.data.linked;
				if ( x && ! x.here ) {
					line.append( ' ', lk( MESSAGES.linkedOpen, ( o ) => openLinked( x, o ) ) );
				}
				line.append( ' ', lk( MESSAGES.linkedUndo, ( u ) => tell( 'undo', u ).then( ( back ) => {
					if ( back && back.ok ) {
						box.replaceChildren( el( 'div', 'v', back.data.message || '' ) );
					}
				} ) ) );
				box.replaceChildren( line );
				if ( done ) {
					done( 'set' );
				}
			}
		};
		more.append( el( 'h4', '', MESSAGES.rightHead ) );
		( m.likely || [] ).forEach( ( p, i ) => {
			const row = el( 'div', 'lp' );
			const words = el( 'div', 'lw' );
			words.append( el( 'span', '', ( p.proposed ? MESSAGES.proposed + ' ' : i ? '' : MESSAGES.likely + ' ' ) + p.short ), ' ', m.store ? lk( MESSAGES.openIt, () => act( { kind: 'hand', op: 'start', url: p.url, product: m.product, title: m.title }, el( 'button' ) ) ) : sameSite( p.url ) ? link( 'a', '', MESSAGES.openOnly + ' ↗', p.url ) : '' );
			const use = el( 'button', 'b', MESSAGES.usePage );
			use.type = 'button';
			use.addEventListener( 'click', () => setTo( p.url, use ) );
			row.append( words, use );
			more.append( row );
		} );
		const paste = el( 'div', 'pa' );
		const field = el( 'input' );
		field.type = 'url';
		field.placeholder = 'https://';
		field.setAttribute( 'aria-label', MESSAGES.paste );
		const go = el( 'button', 'b', MESSAGES.use );
		go.type = 'button';
		const pasted = () => field.value.trim() && setTo( field.value.trim(), go );
		go.addEventListener( 'click', pasted );
		field.addEventListener( 'keydown', ( e ) => {
			if ( e.key === 'Enter' ) {
				e.preventDefault();
				pasted();
			}
		} );
		paste.append( field, go );
		more.append( el( 'div', 'pl2', m.store && ! ( m.likely || [] ).length ? MESSAGES.pasteFirst : MESSAGES.paste ), paste );
		const seek = lk( MESSAGES.findIt, () => ask( { type: 'hand', op: 'start', product: m.product, title: m.title || '' } ) );
		seek.title = MESSAGES.findHelp;
		if ( ! m.store ) { // on our own page the footer has the sites to find it on
			more.append( seek );
		}
		if ( m.marked ) {
			box.append( more );
			return box;
		}
		more.append( el( 'div', 'pl2', MESSAGES.noPage ) );
		const none = el( 'button', 'b', MESSAGES.noPublish );
		none.type = 'button';
		let armed = false;
		none.addEventListener( 'click', async () => {
			if ( ! armed ) {
				armed = true;
				none.textContent = MESSAGES.noPublishGo;
				return;
			}
			const res = await tell( 'none', none );
			if ( res && res.ok && ! inPanel ) {
				const was = res.data.was || '';
				const line = el( 'div', 'v', res.data.message || '' );
				line.append( ' ', lk( MESSAGES.putBack, ( b ) => tell( 'restore', b, { was } ).then( () => box.replaceChildren( el( 'div', 'v', '' ) ) ) ) );
				box.replaceChildren( line );
				if ( done ) {
					done( 'none' );
				}
			}
		} );
		more.append( none, el( 'div', 'v', MESSAGES.noPublishHelp ) );
		const line = el( 'div', 'mb' );
		line.append(
			lk( MESSAGES.itsRight, async ( b ) => {
				const res = await tell( 'right', b );
				if ( res && res.ok && ! inPanel && done ) {
					done( 'right' );
				}
			} ),
			lk( MESSAGES.notIts, () => {
				more.hidden = ! more.hidden;
			} )
		);
		if ( m.empty ) {
			box.append( more );
			return box;
		}
		box.append( line, more );
		return box;
	}

	/** A part typed by a person, for what the page doesn't say: under its row, opened on request. */
	function typedField( r ) {
		const box = el( 'div', 'ed' );
		const open = el( 'button', 'lk', MESSAGES.typeIt );
		open.type = 'button';
		const area = el( 'textarea' );
		area.rows = 3;
		area.maxLength = 1000;
		area.value = r.edit.value || '';
		area.setAttribute( 'aria-label', r.label || '' );
		const save = el( 'button', 'b', MESSAGES.save );
		save.type = 'button';
		const cancel = el( 'button', 'b', MESSAGES.cancel );
		cancel.type = 'button';
		const form = el( 'div', 'edf' );
		const acts = el( 'div', 'row2' );
		acts.append( save, cancel );
		form.append( area, acts );
		form.hidden = true;
		open.addEventListener( 'click', () => {
			form.hidden = false;
			open.hidden = true;
			area.focus();
		} );
		cancel.addEventListener( 'click', () => {
			form.hidden = true;
			open.hidden = false;
		} );
		save.addEventListener( 'click', async () => {
			answered( await working( save, MESSAGES.saving, () => ask( { type: 'disclaimer', url: at(), product: r.edit.product, text: area.value, was: r.edit.value || '' } ) ) );
		} );
		box.append( open, form );
		return box;
	}

	/** What the part labels mean and what to do about each, shown on request. */
	function keyOf( key ) {
		const box = el( 'div', 'key' );
		const b = el( 'button', 'lk', MESSAGES.keyToggle );
		b.type = 'button';
		b.setAttribute( 'aria-expanded', String( state.key ) );
		const dl = el( 'dl' );
		key.forEach( ( k ) => {
			const dt = el( 'dt' );
			dt.append( el( 'span', 'chip ' + k.kind, k.word ) );
			dl.append( dt, el( 'dd', '', k.help ) );
		} );
		dl.hidden = ! state.key;
		b.addEventListener( 'click', () => {
			state.key = ! state.key;
			dl.hidden = ! state.key;
			b.setAttribute( 'aria-expanded', String( state.key ) );
		} );
		box.append( b, dl );
		return box;
	}

	/** What can be put back, each in its own words. */
	function undoList( items ) {
		const box = el( 'div', 'un' );
		box.append( el( 'h3', '', MESSAGES.undoHead ) );
		items.forEach( ( u ) => {
			const line = el( 'div' );
			const b = el( 'button', 'lk', u.action.label || '' );
			b.type = 'button';
			b.addEventListener( 'click', () => act( u.action, b ) );
			line.append( el( 'span', '', u.text ), b );
			box.append( line );
		} );
		return box;
	}

	/** The one place that acts: the commit, what must stay in sight, and the rest under More with what each does. */
	function drawFoot( panel ) {
		const commit = ( panel.sections || [] ).map( ( s ) => s.commit ).find( Boolean );
		const inBar = Array.isArray( panel.parts ) && state.scope === 'layout' && !! panel.wait; // the re-read's bar, with its own buttons (waitOf())
		const all = [ ...( panel.sections || [] ).flatMap( ( s ) => s.more || [] ), ...( panel.actions || [] ).filter( ( a ) => ! ( a.wait && inBar ) ) ];
		if ( ! state.allowed ) {
			all.push( { kind: 'allow', label: MESSAGES.keepOpen } );
		}
		const main = all.filter( ( a ) => a.primary );
		const rest = all.filter( ( a ) => ! a.primary );
		if ( panel.commit ) {
			foot.append( commitFor( panel.commit ) );
		} else if ( commit ) {
			foot.append( commitBlock( commit ) );
		}
		const review = panel.group && GROUP ? group().foot( panel.group ) : null;
		const line = el( 'div', 'row2' );
		if ( review ) {
			( review.tagName === 'BUTTON' ? line : foot ).append( review ); // its button beside More; a line of words above them
		}
		main.forEach( ( a ) => line.append( button( a ) ) );
		if ( rest.length ) {
			const list = el( 'div', 'ml' );
			rest.forEach( ( a ) => {
				const b = el( 'button' );
				b.type = 'button';
				b.append( el( 'b', '', a.label || '' ) );
				if ( a.help ) {
					b.append( el( 'span', '', a.help ) );
				}
				b.addEventListener( 'click', () => act( a, b ) );
				list.append( b );
			} );
			list.hidden = ! state.more;
			const more = el( 'button', 'b', MESSAGES.more + ( state.more ? ' ▾' : ' ▴' ) );
			more.type = 'button';
			more.setAttribute( 'aria-expanded', String( state.more ) );
			more.addEventListener( 'click', () => {
				state.more = ! state.more;
				list.hidden = ! state.more;
				more.textContent = MESSAGES.more + ( state.more ? ' ▾' : ' ▴' );
				more.setAttribute( 'aria-expanded', String( state.more ) );
			} );
			foot.prepend( list );
			line.append( more );
		}
		if ( line.children.length ) {
			foot.append( line );
		}
	}

	/**
	 * Protocol 13: the product's page, said once. Is this its page, the site map's step, the scope switch, then each part
	 * once, and what can be put back. Protocol 14: the parts are a form brought into order for the product or its layout,
	 * in one order whatever their outcome (the chip says it), with how much of it is in order (`meter`) and, for the
	 * layout, the re-read its commit waits on (`wait`).
	 */
	function listOf( panel ) {
		const out = [];
		if ( ( panel.check || [] ).length ) {
			const chk = el( 'div', 'chk' );
			panel.check.forEach( ( r ) => chk.append( rowOf( r ) ) );
			out.push( chk );
		}
		if ( panel.progress ) {
			out.push( progressOf( panel.progress ) );
		}
		if ( panel.busy ) {
			out.push( spinning( panel.busy ) );
		}
		const scopes = panel.scopes || [];
		if ( scopes.length > 1 ) {
			const sw = el( 'div', 'sw' );
			sw.setAttribute( 'role', 'group' );
			sw.setAttribute( 'aria-label', MESSAGES.scopeLabel );
			scopes.forEach( ( x ) => {
				const b = el( 'button', '', x.label || '' );
				b.type = 'button';
				b.setAttribute( 'aria-pressed', String( state.scope === x.key ) );
				b.addEventListener( 'click', () => {
					if ( state.scope !== x.key ) {
						state.scope = x.key;
						hideReview(); // its commit was the other scope's
						draw( state.panel );
					}
				} );
				sw.append( b );
			} );
			out.push( sw );
			const on = scopes.find( ( x ) => x.key === state.scope );
			if ( on && on.text ) {
				out.push( el( 'div', 'more st', on.text ) );
			}
		}
		const sc = state.scope;
		if ( sc === 'layout' && panel.wait ) { // what the layout's commit waits on, and how far it is
			out.push( waitOf( panel.wait ) );
		}
		const meter = ( panel.meter || {} )[ sc ];
		if ( meter ) {
			out.push( meterOf( meter ) );
		}
		const form = el( 'div', 'frm' ); // every part, in one order, whatever its outcome (owner 2026-11-15)
		const rows = panel.parts.filter( ( p ) => p[ sc ] ).map( ( p ) => Object.assign( {}, p[ sc ], { tag: p.tag || '', key: `${ sc }:${ p.key }` } ) );
		form.append( ...( Array.isArray( panel.tiers ) ? tiersOf( 'form.' + sc, FORM_TIERS, rows ) : rows.map( rowOf ) ) ); // owner 2026-12-08: what isn't right, apart from what is
		out.push( form );
		if ( ( panel.undo || [] ).length ) {
			out.push( undoList( panel.undo ) );
		}
		return out;
	}

	/** Protocol 14: how much of the form is in order, as a line and a bar. */
	function meterOf( m ) {
		const box = el( 'div', 'meter' );
		const bar = el( 'div', 'bar' );
		const fill = el( 'i' );
		fill.style.width = `${ Math.round( 100 * ( m.ok || 0 ) / Math.max( 1, m.of || 1 ) ) }%`;
		bar.append( fill );
		bar.setAttribute( 'role', 'progressbar' );
		bar.setAttribute( 'aria-valuemin', '0' );
		bar.setAttribute( 'aria-valuemax', String( m.of || 0 ) );
		bar.setAttribute( 'aria-valuenow', String( m.ok || 0 ) );
		bar.setAttribute( 'aria-label', m.text || '' );
		box.append( el( 'div', '', m.text || '' ), bar );
		return box;
	}

	/**
	 * Protocol 14: the re-read a layout's commit waits on: why, how far, what it's doing now, how fast it goes (`pace`), and
	 * when this panel last asked. The panel asks again as it goes; `stalled` (nothing read for a while) draws it as a warning.
	 * Its `actions` (owner 2026-12-14): Read pages again while it waits for a person (`held`), Stop while it reads.
	 */
	function waitOf( w ) {
		const box = el( 'div', 'wt' );
		box.setAttribute( 'role', 'status' );
		const head = el( 'div', 'wh' );
		head.append( el( 'b', '', w.title || '' ), el( 'span', '', MESSAGES.waitPages.replace( '%d', w.done || 0 ).replace( '%t', w.of || 0 ) ) );
		const bar = el( 'div', 'bar' );
		const fill = el( 'i' );
		fill.style.width = `${ Math.round( 100 * ( w.done || 0 ) / Math.max( 1, w.of || 1 ) ) }%`;
		bar.append( fill );
		bar.setAttribute( 'role', 'progressbar' );
		bar.setAttribute( 'aria-valuemin', '0' );
		bar.setAttribute( 'aria-valuemax', String( w.of || 0 ) );
		bar.setAttribute( 'aria-valuenow', String( w.done || 0 ) );
		const at = MESSAGES.checkedAt.replace( '%t', new Date().toLocaleTimeString() ); // so a panel that stopped asking shows it
		box.append( head, bar, el( 'div', 'nw', w.now || '' ), el( 'div', 'pc', `${ w.pace || '' } ${ at }`.trim() ), el( 'div', 'v', w.why || '' ) );
		if ( ( w.actions || [] ).length ) {
			const row = el( 'div', 'wa' );
			w.actions.forEach( ( a ) => row.append( button( a ) ) );
			box.append( row );
		}
		if ( w.stalled ) {
			box.classList.add( 'is-stalled' );
		}
		if ( w.held ) {
			box.classList.add( 'is-held' );
		}
		return box;
	}

	/** Owner 2026-12-08: a part's Reader | My pick switch. Reader takes the pick away, so the general reader reads it; My pick opens the picker. */
	function pickSwitch( r ) {
		if ( ! r.pick || ! r.action || r.action.kind !== 'map' ) {
			return null;
		}
		const box = el( 'span', 'ps' );
		box.setAttribute( 'role', 'group' );
		box.setAttribute( 'aria-label', MESSAGES.pickSwitch );
		box.title = r.criteria || '';
		const ways = [
			{ word: MESSAGES.pickReader, on: ! r.pick.mine, help: r.pick.help || '', action: { kind: 'reader', part: r.action.part || '' } },
			{ word: MESSAGES.pickMine, on: !! r.pick.mine, help: r.hint ? `${ r.hint }. ${ MESSAGES.pickMineHelp }` : MESSAGES.pickMineHelp, action: r.action }, // the hint says where the pick saves
		];
		ways.forEach( ( w ) => {
			const b = el( 'button', '', w.word );
			b.type = 'button';
			b.title = w.help;
			b.setAttribute( 'aria-pressed', String( w.on ) );
			b.addEventListener( 'click', () => {
				if ( ! ( w.on && w.action.kind === 'reader' ) ) { // the reader already reads it: nothing to take away
					act( w.action, b );
				}
			} );
			box.append( b );
		} );
		return box;
	}

	/** Protocol 14: an open part's controls: pick it (the mapper or the picker), say it isn't here, Put back. */
	function fieldControls( r ) {
		const box = el( 'div', 'fc' );
		const add = ( c, cls, run ) => {
			const b = el( 'button', cls, c.label || '' );
			b.type = 'button';
			if ( c.help ) {
				b.title = c.help;
			}
			b.addEventListener( 'click', () => run( b ) );
			box.append( b );
			return b;
		};
		if ( r.action && ! pickSwitch( r ) ) { // with the switch, My pick opens the picker
			add( { label: ( r.hint || '' ).split( ' · ' )[ 0 ] || r.label }, 'b pr', ( b ) => act( r.action, b ) );
		}
		if ( r.action && r.action.kind === 'map' && /^(?:videos|audio)$/.test( r.action.part ) ) { // a player behind a button isn't in the stored pages a pick is tested on: this product's own picks
			const audio = r.action.part === 'audio';
			add( { label: audio ? MESSAGES.pickAudio : MESSAGES.pickPlayers, help: audio ? MESSAGES.pickAudioHelp : MESSAGES.pickPlayersHelp }, 'b', ( b ) => act( { kind: 'pictures', part: r.action.part, product: r.action.product, title: r.action.title }, b ) );
		}
		const ctl = r.ctl || {};
		const part = ( r.key || '' ).replace( /^product:/, '' );
		const writes = ( ( ( state.panel || {} ).commit || {} ).product || {} ).writes || [];
		let left = false;
		if ( ( r.key || '' ).startsWith( 'product:' ) && writes.includes( part ) ) { // a change this product's commit would write: refused here as in the review
			left = !! leftOut()[ part ];
			const t = add( { label: left ? MESSAGES.rowPutIn : MESSAGES.rowLeaveOut }, left ? 'b on' : 'b', () => {
				leftOut()[ part ] = ! left;
				draw( state.panel );
				if ( state.shown === 'product' ) {
					drawReview();
				}
			} );
			t.setAttribute( 'aria-pressed', String( left ) );
		}
		if ( ctl.none && ctl.none.action ) {
			add( ctl.none, ctl.none.on ? 'b on' : 'b', ( b ) => act( ctl.none.action, b ) );
		}
		if ( ctl.go && ctl.go.action ) { // a part the scope doesn't pick: where it is picked
			add( ctl.go, 'b pr', ( b ) => act( ctl.go.action, b ) );
		}
		if ( ctl.back && ctl.back.action ) { // owner 2026-12-14: Undo and Redo were one choice, to go back to what it was
			add( ctl.back, 'b', ( b ) => act( ctl.back.action, b ) );
		}
		if ( left ) {
			box.append( el( 'div', 'hs', MESSAGES.rowLeftOut ) );
		}
		if ( ctl.note ) { // what Put back would change (owner 2026-11-16: a tooltip alone went unread)
			box.append( el( 'div', 'hs', ctl.note ) );
		}
		return box;
	}

	/** Words that do something when pressed, drawn as a link. */
	function pressable( text, action, help ) {
		const b = el( 'button', 'lk', text );
		b.type = 'button';
		b.title = help || '';
		b.addEventListener( 'click', () => act( action, b ) );
		return b;
	}

	/** Owner 2026-12-26: the line under the title (ExtBridge::place()): the maker's address opens its site, the layout the site's layouts. */
	function placeOf( place ) {
		return place.flatMap( ( x, i ) => {
			let part = document.createTextNode( x.label || '' );
			if ( x.url && sameSite( x.url ) ) {
				part = el( 'a', '', x.label );
				part.href = x.url; // in this tab, where the panel follows
				part.title = x.help || '';
			} else if ( x.drill ) {
				part = pressable( x.label, { kind: 'drill', drill: x.drill }, x.help );
			}
			return [ i ? ' · ' : '', part, x.tail || '' ]; // replaceChildren() takes words as text
		} );
	}

	/** Protocol 13: the site map's steps as one line, the next one with its button (or its part's row tagged); all of them listed on request, each opening where it is done. */
	function progressOf( p ) {
		const box = el( 'div', 'pg' );
		const top = el( 'div', 'pt' );
		const head = el( 'span' );
		const href = p.href ? ownLink( p.href ) : '';
		const said = MESSAGES.stepOf.replace( '%n', p.n ).replace( '%t', p.of );
		head.append( href ? link( 'a', '', said, href ) : document.createTextNode( said ) );
		const t = el( 'button', 'lk', state.steps ? MESSAGES.hideSteps : MESSAGES.allSteps );
		t.type = 'button';
		t.setAttribute( 'aria-expanded', String( state.steps ) );
		t.addEventListener( 'click', () => {
			state.steps = ! state.steps;
			draw( state.panel );
		} );
		top.append( head, t );
		const bar = el( 'div', 'bar' );
		const fill = el( 'i' );
		fill.style.width = Math.round( 100 * ( p.done || 0 ) / Math.max( 1, p.of || 1 ) ) + '%';
		bar.append( fill );
		box.append( top, bar, el( 'div', 'stt', p.title || '' ), el( 'div', 'v', p.why || '' ) );
		if ( p.part ) {
			box.append( el( 'div', 'v', MESSAGES.stepRow.replace( '%t', 'Step ' + p.n ) ) );
		}
		if ( p.action ) {
			const acts = el( 'div', 'acts' );
			acts.append( button( Object.assign( {}, p.action, { primary: true } ) ) );
			box.append( acts );
		}
		if ( state.steps ) {
			const ol = el( 'ol' );
			( p.steps || [] ).forEach( ( x ) => {
				const li = el( 'li', x.done ? 'done' : x.now ? 'now' : '' );
				li.append( x.action ? pressable( x.title, x.action, x.action.label ) : document.createTextNode( x.title ) );
				ol.append( li );
			} );
			box.append( ol );
		}
		if ( p.aside ) { // products with no page: said beside the steps, never one of them (owner 2026-12-28)
			const side = el( 'div', 'v sd' );
			side.append( el( 'b', '', p.aside.title ), el( 'div', '', p.aside.why ), pressable( p.aside.action.label, p.aside.action ) );
			box.append( side );
		}
		return box;
	}

	/** Owner 2026-12-26: the store's settings for the extension, in the panel's place until Back. Each switch saves as it is pressed. */
	function drawSettings( set, extra ) {
		const back = el( 'button', 'b bk', MESSAGES.backTo.replace( '%s', MESSAGES.settingsBack ) );
		back.type = 'button';
		back.addEventListener( 'click', () => showSettings( false ) );
		const sec = el( 'div', 'sec' );
		sec.append( el( 'h2', '', MESSAGES.settings ) );
		( set.items || [] ).forEach( ( it ) => {
			const row = el( 'div', 'set' );
			const label = el( 'label', '', it.label || '' );
			const input = el( 'input' );
			input.type = 'checkbox';
			input.setAttribute( 'role', 'switch' );
			input.checked = !! it.on;
			input.addEventListener( 'change', async () => {
				input.disabled = true;
				answered( await ask( { type: 'settings', url: location.href, key: it.key, on: input.checked, product: state.product, drill: state.drill } ) );
			} );
			label.append( input );
			row.append( label, el( 'p', '', it.help || '' ) );
			sec.append( row );
		} );
		if ( set.note ) {
			sec.append( el( 'div', 'more', set.note ) );
		}
		const href = set.link ? ownLink( set.link.href || '' ) : '';
		if ( href ) {
			const lks = el( 'div', 'lks' );
			lks.append( link( 'a', '', set.link.label + ' ↗', href ) );
			sec.append( lks );
		}
		body.replaceChildren( ...( extra ? [ extra ] : [] ), back, sec );
		foot.replaceChildren();
	}

	/** Settings opened or left; the panel under it is as it was. */
	function showSettings( on ) {
		state.settings = on;
		hideReview();
		draw( state.panel );
		body.scrollTop = 0;
		( on ? body.querySelector( '.set input' ) : gear )?.focus();
	}
	gear.addEventListener( 'click', () => showSettings( ! state.settings ) );

	function draw( panel, extra ) {
		peekOff(); // its row is about to go, and with it the pointer's leaving
		const scroll = body.scrollTop;
		const top = panel.href ? ownLink( panel.href ) : ''; // the store's Workbench on this product or site
		h1.replaceChildren( top ? link( 'a', '', panel.title || 'Product Data', top ) : document.createTextNode( panel.title || 'Product Data' ) );
		if ( Array.isArray( panel.place ) ) {
			sub.replaceChildren( ...placeOf( panel.place ) );
		} else {
			sub.textContent = panel.subtitle || sub.textContent;
		}
		hlinks.replaceChildren( ...( panel.links || [] ).map( ( l ) => [ l.label || '', ownLink( l.href || '' ) ] ).filter( ( [ , href ] ) => href ).map( ( [ label, href ] ) => link( 'a', '', label + ' ↗', href ) ) );
		state.panel = panel;
		state.product = panel.product || state.product;
		const switched = state.productFor !== state.product;
		if ( switched ) { // another product: its own scope, groups and reviews
			state.productFor = state.product;
			folds = {};
			state.scope = 'product';
			state.field = '';
			forgetReviews();
		}
		if ( ! ( panel.scopes || [] ).some( ( x ) => x.key === state.scope ) ) {
			state.scope = 'product';
		}
		state.base = panel.base || '';
		settle( panel );
		followReview( panel );
		if ( state.shown === 'layoutmap' && state.reviews.layoutmap && ! state.reviews.layoutmap.m.key && panel.commit && panel.commit.layout ) { // protocol 14: an open layout review follows the re-read (key: a layout chosen from the site's, not this page's)
			state.reviews.layoutmap.m = panel.commit.layout;
			drawReview();
		}
		gear.hidden = ! panel.settings;
		state.settings = !! panel.settings && !! state.settings;
		gear.setAttribute( 'aria-pressed', String( state.settings ) );
		if ( state.settings ) {
			drawSettings( panel.settings, extra );
			polling( panel.poll || 0 );
			return;
		}
		state.look = state.look || !! panel.base; // the server opened it on a job: it stays open as the job goes on
		body.replaceChildren();
		foot.replaceChildren();
		if ( extra ) {
			body.append( extra );
		}
		if ( state.hand ) {
			body.append( handBar( !! panel.backup, !! panel.linkable, !! panel.searching ) );
		}
		if ( panel.back && ( state.drill || panel.back.drill ) ) {
			body.append( backBar( panel.back ) );
		}
		if ( panel.sharing ) {
			body.append( sharingOf( panel.sharing ) );
		}
		( panel.notices || [] ).forEach( ( n ) => body.append( notice( n.kind, n.text ) ) );
		if ( state.took && panel.backup && state.took.product === panel.product ) {
			body.append( tookBox( state.took ) );
		}
		if ( Array.isArray( panel.parts ) ) {
			body.append( ...listOf( panel ) );
		}
		if ( panel.group && GROUP ) {
			body.append( ...group().draw( panel.group ) );
		}
		( panel.sections || [] ).forEach( ( s ) => body.append( sectionOf( s ) ) );
		drawFoot( panel );
		body.scrollTop = extra || switched ? 0 : scroll;
		polling( panel.poll || 0 );
	}

	/**
	 * Owner 2026-12-22: a page several of our products use (ExtBridge::sharing_of()). The panel shows one of them; this
	 * says which they are and switches to another. A few are buttons side by side, more a list to choose from.
	 */
	function sharingOf( sh ) {
		const box = el( 'div', 'shp' );
		box.append( el( 'div', 'v', sh.text || '' ) );
		const items = sh.items || [];
		const go = ( it, from ) => {
			if ( ! it.current ) {
				act( { kind: 'focus', product: it.product }, from );
			}
		};
		if ( items.length <= SHARING_BUTTONS ) {
			const sw = el( 'div', 'sw' );
			sw.setAttribute( 'role', 'group' );
			sw.setAttribute( 'aria-label', MESSAGES.sharingSwitch );
			items.forEach( ( it ) => {
				const b = el( 'button', '', it.label || '' );
				b.type = 'button';
				b.title = it.title || '';
				b.setAttribute( 'aria-pressed', String( !! it.current ) );
				b.addEventListener( 'click', () => go( it, b ) );
				sw.append( b );
			} );
			box.append( sw );
			return box;
		}
		const sel = el( 'select' );
		sel.setAttribute( 'aria-label', MESSAGES.sharingSwitch );
		items.forEach( ( it ) => {
			const o = el( 'option', '', it.label || '' );
			o.value = String( it.product );
			o.title = it.title || '';
			o.selected = !! it.current;
			sel.append( o );
		} );
		sel.addEventListener( 'change', () => go( items.find( ( it ) => String( it.product ) === sel.value ) || { current: true }, sel ) );
		box.append( sel );
		return box;
	}

	/** Owner 2026-12-14: a row's view on the site's home (a layout, this page, the products not linked), and the way back. */
	function backBar( back ) {
		const b = el( 'button', 'b bk', MESSAGES.backTo.replace( '%s', back.label || '' ) );
		b.type = 'button';
		b.addEventListener( 'click', () => act( { kind: 'drill', drill: back.drill || '' }, b ) );
		return b;
	}

	/**
	 * A section. With an `id` (owner 2026-12-06) it is a fold, its `badge` and `summary` beside and under its title, its
	 * rows grouped by tier (`groups`), and `find` the product search in place.
	 */
	function sectionOf( s ) {
		const sec = el( 'div', 'sec' + ( s.commit || ( s.links && s.links.length ) ? ' product' : '' ) ); // the product's box: not every section that sends `actions: []` (owner 2026-11-15: three sections looked like the product)
		const h2 = el( 'h2' );
		const href = s.href ? ownLink( s.href ) : '';
		const shut = !! s.id && isShut( s.id, s.fold );
		if ( s.id ) {
			sec.classList.add( 'fd' );
			h2.append( foldButton( s.id, s.title || '', shut ) );
			if ( href ) {
				const go = link( 'a', 'go', '↗', href );
				go.title = MESSAGES.openWorkbench;
				go.setAttribute( 'aria-label', MESSAGES.openWorkbench );
				h2.append( go );
			}
		} else {
			h2.append( href ? link( 'a', '', s.title || '', href ) : document.createTextNode( s.title || '' ) );
		}
		if ( s.badge && s.badge.word ) {
			h2.append( el( 'span', 'chip ' + ( s.badge.kind || '' ), s.badge.word ) );
		}
		sec.append( h2 );
		if ( s.summary ) {
			sec.append( el( 'div', 'sum', s.summary ) );
		}
		if ( shut ) {
			return sec;
		}
		const links = ( s.links || [] ).map( ( l ) => [ l.label || '', ownLink( l.href || '' ) ] ).filter( ( [ , lhref ] ) => lhref );
		if ( links.length ) {
			const lks = el( 'div', 'lks' );
			links.forEach( ( [ label, lhref ] ) => lks.append( link( 'a', '', label + ' ↗', lhref ) ) );
			sec.append( lks );
		}
		if ( s.busy ) {
			sec.append( spinning( s.busy ) );
		}
		const rows = s.rows || [];
		if ( s.picker ) {
			sec.append( chooserOf( s.picker ) );
		}
		if ( s.chosen ) {
			sec.append( chosenOf( s.chosen ) );
		}
		if ( s.wait ) { // the re-read a layout's commit waits on
			sec.append( waitOf( s.wait ) );
		}
		sec.append( ...( Array.isArray( s.groups ) && s.groups.length ? tiersOf( s.id || s.title || '', s.groups, rows ) : rows.map( rowOf ) ) );
		if ( s.find ) {
			sec.append( findBox( s.find, false ) );
		}
		if ( Array.isArray( s.key ) && s.key.length ) {
			sec.append( keyOf( s.key ) );
		}
		if ( s.text ) {
			sec.append( el( 'div', 'more', s.text ) );
		}
		if ( Array.isArray( s.undo ) && s.undo.length ) {
			sec.append( undoList( s.undo ) );
		}
		if ( s.reqform ) {
			sec.append( reqForm( s.reqform ) );
		}
		if ( Array.isArray( s.actions ) && s.actions.length ) {
			const acts = el( 'div', 'acts' );
			s.actions.forEach( ( a ) => acts.append( button( a ) ) );
			sec.append( acts );
		}
		return sec;
	}

	/**
	 * Owner 2026-12-13: a page that keeps some products' system requirements (Overloud's TH-U compatibility page, for its
	 * rig libraries too). Which products: those whose title has the words typed, counted as they are typed (one request
	 * per pause); Save stores the page as shown and uses it for them.
	 */
	function reqForm( f ) {
		const num = ( n ) => Number( n || 0 ).toLocaleString();
		const box = el( 'div', 'rqf' );
		const label = el( 'label', '', MESSAGES.reqWords );
		const input = el( 'input' );
		input.type = 'text';
		input.value = state.reqWords[ location.href ] ?? ( f.words || '' );
		label.append( input );
		const seen = el( 'div', 'rqm' );
		const save = el( 'button', 'b pr' );
		save.type = 'button';
		const said = ( d ) => {
			const n = Number( d.n ) || 0;
			const names = ( d.sample || [] ).map( ( x ) => x.title ).join( ' · ' );
			seen.textContent = n ? MESSAGES.reqMatch.replace( '%n', num( n ) ).replace( '%t', num( d.of ) ).replace( '%s', names ) + ( n > ( d.sample || [] ).length ? MESSAGES.reqMore.replace( '%m', num( n - d.sample.length ) ) : '' ) : MESSAGES.reqNone;
			save.textContent = MESSAGES.reqSave.replace( '%n', num( n ) );
			save.disabled = ! n;
		};
		said( f );
		let timer = 0;
		let seq = 0;
		input.addEventListener( 'input', () => {
			state.reqWords[ location.href ] = input.value; // a poll draws the panel again: what was typed stays
			window.clearTimeout( timer );
			timer = window.setTimeout( async () => {
				const mine = ++seq;
				const res = await ask( { type: 'reqpage', url: location.href, op: 'match', words: input.value.trim() } );
				if ( mine === seq && res && res.ok ) {
					said( res.data );
				}
			}, REQ_TYPE_MS );
		} );
		save.addEventListener( 'click', async () => {
			const html = pageCopy();
			const res = await working( save, MESSAGES.reqSaving, () => ask( { type: 'reqpage', url: location.href, op: 'save', words: input.value.trim(), html: html || '' } ) );
			if ( res && res.ok ) {
				delete state.reqWords[ location.href ];
			}
			answered( res );
		} );
		box.append( label, seen, el( 'p', 'gl', MESSAGES.reqHelp ), save );
		return box;
	}

	/**
	 * What the person last selected on the page, as markup: pressing a button in the panel may clear the selection itself.
	 * Rows or cells go with the table tags around them, or the server would read them as loose text.
	 */
	let chosenHtml = '';
	document.addEventListener( 'selectionchange', () => {
		const s = state.panel && state.panel.backup ? window.getSelection() : null;
		if ( ! s || s.isCollapsed || ! s.rangeCount || host.contains( s.anchorNode ) ) {
			return;
		}
		const range = s.getRangeAt( 0 );
		const at = range.commonAncestorContainer.nodeType === Node.ELEMENT_NODE ? range.commonAncestorContainer : range.commonAncestorContainer.parentElement;
		const box = el( 'div' );
		box.append( range.cloneContents() );
		const row = at && at.closest( 'tr' );
		chosenHtml = row ? `<table><tr>${ box.innerHTML }</tr></table>` : at && at.closest( 'table' ) ? `<table>${ box.innerHTML }</table>` : box.innerHTML;
	} );

	/** The facts selected on a backup source, before and after, and the one press that writes them. */
	function tookBox( t ) {
		const { part } = t.data;
		const box = el( 'section', 'took' );
		const cols = el( 'div', 'cols' );
		const acts = el( 'div', 'row2' );
		const go = el( 'button', 'b pr', MESSAGES.backupTake );
		const no = el( 'button', 'b', MESSAGES.backupLeave );
		go.type = 'button';
		no.type = 'button';
		go.addEventListener( 'click', async () => {
			const res = await working( go, MESSAGES.working, () => ask( { type: 'backup', op: 'write', url: location.href, product: t.product, part: t.part, html: t.html } ) );
			if ( res && res.ok ) {
				state.took = null;
			}
			answered( res );
		} );
		no.addEventListener( 'click', () => {
			state.took = null;
			draw( state.panel );
		} );
		acts.append( go, no );
		cols.append( columnOf( MESSAGES.backupNow, part, part.now ), columnOf( MESSAGES.backupAfter, part, part.after ) );
		box.append( el( 'h3', '', part.label ), cols, acts );
		return box;
	}

	/**
	 * The product in hand: this page, whichever it is, can become its page; a backup source, the page to take from, kept as its
	 * page elsewhere (BackupSource::keep()); a list of search results (searching), neither: a result is opened first. Opened
	 * for a part (h.for, PictureSources::FOR), it stays in hand from page to page: pictures and videos are picked from the
	 * bar, system requirements are taken in the panel's row, and a description is only read.
	 */
	function handBar( backup, linkable, searching ) {
		const h = state.hand;
		const bar = el( 'div', 'hand' );
		const say = el( 'div' );
		const said = searching && ! h.for ? MESSAGES.handSearch : { pictures: MESSAGES.handPics, videos: MESSAGES.handVideos, audio: MESSAGES.handAudio, requirements: MESSAGES.handReq, description: MESSAGES.handRead }[ h.for ] || '';
		const pics = !! { pictures: 1, videos: 1, audio: 1 }[ h.for ]; // opened to pick from, not to link
		const name = el( 'b', '', ( said || MESSAGES.handOn ).replace( '%t', h.title ) );
		say.append( name );
		heldCard( h, bar, name );
		const use = el( 'button', 'b pr', pics ? { videos: MESSAGES.handPickVideos, audio: MESSAGES.handPickAudio }[ h.for ] || MESSAGES.handPick : backup ? MESSAGES.handBackup : MESSAGES.handUse );
		use.type = 'button';
		const stop = el( 'button', 'b', said ? MESSAGES.handDone : MESSAGES.handOff );
		stop.type = 'button';
		use.addEventListener( 'click', async () => {
			if ( pics ) { // it stays in hand: the next page may have more
				act( { kind: 'pictures', product: h.product, title: h.title, how: 'add', part: h.for === 'pictures' ? '' : h.for }, use );
				return;
			}
			if ( backup ) {
				state.hand = null;
				await ask( { type: 'hand', op: 'stop' } );
				await ask( { type: 'backup', op: 'keep', url: location.href, product: h.product } ); // refused: the panel it opens says why
				act( { kind: 'focus', product: h.product }, use );
				return;
			}
			linkIt( use );
		} );
		const linkIt = async ( b ) => {
			const html = pageCopy();
			if ( ! html ) {
				return;
			}
			const res = await working( b, MESSAGES.saving, () => ask( { type: 'mapping', url: location.href, op: 'set', product: h.product, target: location.href, html, panel: 1 } ) );
			if ( res && res.ok ) {
				state.hand = null;
				state.product = h.product;
				await ask( { type: 'hand', op: 'stop' } );
			}
			answered( res );
		};
		stop.addEventListener( 'click', async () => {
			state.hand = null;
			await ask( { type: 'hand', op: 'stop' } );
			bar.remove();
		} );
		bar.append( say, ...( said && ! pics ? [] : [ use ] ), ...( backup && linkable && ! pics && ! said ? [ plainButton( MESSAGES.handUse, linkIt ) ] : [] ), stop );
		return bar;
	}

	/** The product in hand, asked for once on each page: the bar is drawn again with every panel. */
	let held = null;
	function heldProduct( product ) {
		if ( ! held || held.product !== product ) {
			held = { product, res: ask( { type: 'held', url: location.href, product } ) };
		}
		return held.res;
	}

	/**
	 * Over the bar's name: the product as the store shows it, beside the maker's page, for a last look before Link this
	 * URL (owner 2026-11-06). It stays while the pointer is on the name or on the card, so its link can be reached.
	 */
	function heldCard( h, bar, name ) {
		const LINGER = { open: 150, close: 250 };
		const asked = heldProduct( h.product );
		let card = null;
		let timer = 0;
		const place = () => {
			if ( card ) { // beside the panel: level with the name; docked top or bottom, the CSS places it under or over the panel
				const side = ! DOCK || [ 'right', 'left' ].includes( DOCK.get().side );
				card.style.top = side ? Math.max( 12, Math.min( bar.getBoundingClientRect().top, window.innerHeight - 12 - card.offsetHeight ) ) + 'px' : '';
			}
		};
		const fill = ( res ) => {
			if ( ! card ) {
				return;
			}
			const d = ( res && res.data ) || {};
			if ( ! res || ! res.ok ) {
				card.replaceChildren( el( 'div', 'v', d.message || MESSAGES.heldFail ) );
				held = null; // the next look asks again
				place();
				return;
			}
			const none = el( 'div', 'none', MESSAGES.heldNoPicture );
			card.replaceChildren( none );
			if ( d.image ) {
				const img = el( 'img' );
				img.alt = '';
				img.referrerPolicy = 'no-referrer';
				img.addEventListener( 'load', () => none.replaceWith( img ) ); // a site's rules can refuse it: the words stay
				img.src = d.image;
			}
			card.append( el( 'div', 't', d.title || h.title ) );
			if ( d.facts ) {
				card.append( el( 'div', 'v', d.facts ) );
			}
			card.append( el( 'div', 'v', d.text || MESSAGES.heldNoText ), el( 'div', 'v', d.linked || '' ) );
			const view = ownLink( d.view || '' );
			if ( view ) {
				card.append( link( 'a', '', MESSAGES.openOn + ' ↗', view ) );
			}
			place();
		};
		const show = () => {
			clearTimeout( timer );
			timer = setTimeout( () => {
				if ( card ) {
					return;
				}
				card = el( 'aside', 'held' );
				card.append( el( 'div', 'v', MESSAGES.heldWait ) );
				card.addEventListener( 'mouseenter', () => clearTimeout( timer ) );
				card.addEventListener( 'mouseleave', hide );
				bar.append( card );
				place();
				asked.then( fill, () => fill( null ) );
			}, LINGER.open );
		};
		const close = () => {
			clearTimeout( timer );
			if ( card ) {
				card.remove();
				card = null;
			}
		};
		const hide = () => {
			clearTimeout( timer );
			timer = setTimeout( close, LINGER.close );
		};
		name.tabIndex = 0;
		name.addEventListener( 'mouseenter', show );
		name.addEventListener( 'mouseleave', hide );
		name.addEventListener( 'focus', show );
		name.addEventListener( 'blur', hide );
		name.addEventListener( 'keydown', ( e ) => {
			if ( e.key === 'Escape' ) {
				close();
			}
		} );
	}

	function failed( res ) {
		const d = ( res && res.data ) || {};
		body.replaceChildren();
		foot.replaceChildren();
		body.append(
			d.connect
				? notice( 'warn', d.message, { label: MESSAGES.connect, run: () => ask( { type: 'connect' } ) } )
				: notice( 'error', d.message || MESSAGES.failed, { label: MESSAGES.retry, run: () => load() } )
		);
	}

	/** An action's answer: its message over the panel it came with, or the error over the panel as it is. */
	/** A product's page just set: where its parts are committed, in a tab of its own with the panel on it. */
	function openLinked( x, b ) {
		return act( { kind: 'hand', op: 'visit', url: x.url, product: x.product, title: x.title }, b );
	}

	/** Products marked as having no maker page, or that taken back; the view they were marked in stays. */
	function markPages( op, products ) {
		return ask( { type: 'mapping', url: location.href, op, products: products || [], drill: state.drill, title: document.title } );
	}

	/** What was marked, and its Undo. */
	function markedNotice( text, products ) {
		return notice( 'ok', text, { label: MESSAGES.linkedUndo, run: async ( e ) => answered( await working( e.currentTarget, MESSAGES.undoing, () => markPages( 'haspage', products ) ) ) } );
	}

	/** What a link leaves to do, where it was done: nothing moved on the product yet, and it can still be taken back. */
	function linkedNotice( text, x ) {
		const n = notice( 'ok', text );
		const line = el( 'div', 'nl' );
		if ( ! x.here ) {
			const open = el( 'button', 'b pr', MESSAGES.linkedOpen );
			open.type = 'button';
			open.addEventListener( 'click', () => openLinked( x, open ) );
			line.append( open );
		}
		const undo = el( 'button', 'b', MESSAGES.linkedUndo );
		undo.type = 'button';
		undo.addEventListener( 'click', async () => answered( await working( undo, MESSAGES.saving, () => ask( { type: 'mapping', url: location.href, op: 'undo', product: x.product, panel: 1 } ) ) ) );
		line.append( undo );
		n.append( line );
		return n;
	}

	/**
	 * A page on a site the product's brand doesn't list (mapping_set()'s `addsite`): both put right in one press. The Brand
	 * website stays; the page in hand goes along as it is on screen.
	 */
	function addSiteNotice( text, x ) {
		const n = notice( 'warn', text );
		const line = el( 'div', 'nl' );
		x.brands.forEach( ( b ) => line.append( plainButton( MESSAGES.siteAndUse.replace( '%h', () => x.host ).replace( '%b', () => b.name ), async ( go ) => {
			const html = x.here ? pageCopy() : '';
			if ( html === null ) {
				return;
			}
			const res = await working( go, MESSAGES.saving, () => ask( { type: 'mapping', url: location.href, op: 'set', product: x.product, target: x.target, term: b.term, html, panel: 1 } ) );
			if ( res && res.ok ) {
				n.remove();
				if ( state.hand && state.hand.product === x.product ) {
					state.hand = null;
					state.product = x.product;
					await ask( { type: 'hand', op: 'stop' } );
				}
			}
			answered( res );
		}, 'b pr' ) ) );
		n.append( line );
		return n;
	}

	function answered( res, okText ) {
		const d = ( res && res.data ) || {};
		const text = d.message || okText || '';
		if ( state.base && d.panel && ! d.panel.base ) { // the answer is the maker's page's panel: this page's own, with what was said
			delete d.panel;
			load( true ).then( () => body.prepend( notice( res && res.ok ? 'ok' : 'error', text || MESSAGES.failed ) ) );
			return;
		}
		if ( res && res.ok ) {
			if ( d.panel ) {
				draw( d.panel, text ? ( d.linked ? linkedNotice( text, d.linked ) : ( d.nopage || [] ).length ? markedNotice( text, d.nopage ) : notice( 'ok', text ) ) : null );
			} else {
				body.prepend( notice( 'ok', text ) );
			}
			return;
		}
		if ( d.addsite ) {
			body.prepend( addSiteNotice( text, d.addsite ) );
		} else if ( d.panel ) {
			draw( d.panel, notice( 'error', text || MESSAGES.failed ) );
		} else {
			body.prepend( notice( d.connect ? 'warn' : 'error', text || MESSAGES.failed ) );
		}
	}

	async function load( quiet ) {
		if ( ! quiet ) {
			busy( MESSAGES.loading );
		}
		const href = location.href;
		const res = await ask( { type: 'page', url: href, product: state.product || ( ! state.drill && state.hand && state.hand.for ? state.hand.product : 0 ) || ( state.carry ? state.carry.product : 0 ), site: state.site ? 1 : 0, look: state.look ? 1 : 0, title: document.title, drill: state.drill } );
		if ( href !== location.href ) {
			return; // the page moved on while this was asked: follow's own load() draws the new one
		}
		if ( res && res.ok ) {
			state.retryMs = 0;
			draw( res.data );
			if ( ! quiet || ! state.timer ) { // not at every look at work under way
				lookAround();
			}
		} else if ( ! quiet ) {
			failed( res );
		} else {
			lostTouch(); // owner 2026-12-13: a poll that fails never leaves the panel showing old progress without a word
		}
		if ( state.pick && res && res.ok ) { // the map step that opened this page: its part, picking
			const p = state.pick;
			state.pick = null;
			act( { kind: 'map', part: String( p.part || '' ), scope: p.scope === 'site' || p.scope === 'layout' ? p.scope : '', fix: !! p.fix }, el( 'button' ) ); // 'layout': a layout's row browsed here, and its pick goes on
		} else if ( state.carry && res && res.ok ) { // the picture picker browsed here (pictures.js): it opens again with the picks it had
			const c = state.carry;
			state.carry = null;
			act( { kind: 'pictures', product: c.product, title: c.title, how: c.how, carried: c }, el( 'button' ) );
		}
	}

	/**
	 * A quiet ask (polling) that failed: the panel keeps what it shows, says it may be out of date, and either asks again
	 * later (the store didn't answer: each try waits twice as long, up to RETRY.maxMs) or, when the extension updated or
	 * reloaded under this copy, says to reload the page, since this copy can't reach it again.
	 */
	function lostTouch() {
		body.querySelectorAll( '.n.lost' ).forEach( ( n ) => n.remove() );
		if ( ! alive() ) {
			stopPolling();
			body.prepend( notice( 'warn lost', MESSAGES.orphaned, { label: MESSAGES.reloadPage, run: () => location.reload() } ) );
			body.scrollTop = 0;
			return;
		}
		state.retryMs = Math.min( RETRY.maxMs, state.retryMs ? state.retryMs * 2 : RETRY.firstMs );
		body.prepend( notice( 'warn lost', MESSAGES.lostTouch.replace( '%t', new Date().toLocaleTimeString() ).replace( '%s', String( Math.round( state.retryMs / 1000 ) ) ) ) );
		polling( state.retryMs );
	}

	function stopPolling() {
		window.clearTimeout( state.timer );
		state.timer = 0;
	}

	/** While the server says work is under way, ask again (only while the panel is open). */
	function polling( ms ) {
		stopPolling();
		if ( ms > 0 ) {
			state.timer = window.setTimeout( () => host.style.display !== 'none' && load( true ), Math.max( 2000, ms ) );
		}
	}

	/** The page as drawn, or null (a bot check: said in the panel, nothing sent). */
	function pageCopy() {
		const html = window.__mmiExtPageHtml();
		if ( window.__mmiExtIsWall( html ) ) {
			body.prepend( notice( 'warn', MESSAGES.wall ) );
			return null;
		}
		return html;
	}

	async function working( b, text, run ) {
		const label = b.textContent;
		b.disabled = true;
		b.replaceChildren( el( 'span', 'spin' ), document.createTextNode( text ) );
		try {
			return await run();
		} finally {
			if ( b.isConnected ) {
				b.disabled = false;
				b.textContent = label;
			}
		}
	}

	/** The site's layouts, all at once: a large site's pages are checked over several asks, the button saying how far it got. */
	async function commitSite( b ) {
		let res;
		do {
			res = await ask( { type: 'layoutmap', url: location.href, op: 'commitsite', product: state.product, drill: state.drill } );
			if ( res && res.ok && res.data.more ) {
				b.replaceChildren( el( 'span', 'spin' ), document.createTextNode( res.data.message || MESSAGES.working ) );
			}
		} while ( res && res.ok && res.data.more && host.isConnected );
		return res;
	}

	async function act( a, b ) {
		switch ( a.kind ) {
			case 'look': // Scrape its page, on our own product page: what its page gives, opened on request (owner 2026-11-17)
				state.look = true;
				await working( b, MESSAGES.working, () => load( true ) );
				break;
			case 'scrape':
				answered( await working( b, MESSAGES.working, () => ask( { type: 'scrape', url: location.href, product: a.product } ) ) );
				break;
			case 'open': {
				const href = ownLink( a.href || '' );
				if ( href ) {
					window.open( href, '_blank', 'noopener' );
				}
				break;
			}
			case 'hand': { // from one of our product pages: its page, or its maker's site with the product in hand
				const res = await ask( { type: 'hand', op: a.op, url: a.url, product: a.product, title: a.title, for: a.for || '' } );
				answered( res, MESSAGES.handOpened );
				break;
			}
			case 'reload':
				load();
				break;
			case 'backup': { // a backup source (BackupSource): the lines a person selected, shown before and after first
				if ( ! chosenHtml ) {
					body.prepend( notice( 'warn', MESSAGES.backupSelect ) );
					body.scrollTop = 0;
					break;
				}
				const html = chosenHtml;
				const res = await working( b, MESSAGES.working, () => ask( { type: 'backup', op: 'check', url: location.href, product: a.product, part: a.part, html } ) );
				if ( ! res || ! res.ok ) {
					answered( res );
					break;
				}
				state.took = { product: a.product, part: a.part, html, data: res.data };
				draw( state.panel );
				body.scrollTop = 0;
				break;
			}
			case 'focus':
				state.product = a.product || 0;
				load();
				break;
			case 'site':
				state.site = true;
				await working( b, MESSAGES.loadingSite, () => load( true ) );
				break;
			case 'drill': // owner 2026-12-14: a row of the site's home opens its own view ('' goes back)
				state.drill = String( a.drill || '' );
				if ( state.drill.startsWith( 'group:' ) || ! ( state.panel && state.panel.product ) ) {
					state.product = 0; // from one of a group's products back to the group; the site's layouts, opened from a product's page, come back to that product
				}
				await working( b, MESSAGES.loadingSite, () => load( true ) );
				body.scrollTop = 0;
				break;
			case 'go':
				if ( sameSite( a.url ) ) {
					body.prepend( notice( 'ok', MESSAGES.going.trim() ) );
					location.assign( a.url );
				}
				break;
			case 'gopick': { // protocol 11: a map step on another page of the site, the mapper opening on its part there
				if ( ! sameSite( a.url ) ) {
					break;
				}
				const res = await ask( { type: 'carry', url: a.url, part: a.part || '', scope: a.scope || '', fix: a.fix ? 1 : 0 } );
				if ( res && res.ok ) {
					body.prepend( notice( 'ok', MESSAGES.goingPick ) );
					location.assign( a.url );
				} else {
					answered( res );
				}
				break;
			}
			case 'reqpage': // a system requirements page: stop using it here, or a product added to or left off its list
				answered( await working( b, MESSAGES.working, () => ask( { type: 'reqpage', url: location.href, op: a.op || '', page: a.page || '', product: a.product || 0 } ) ) );
				break;
			case 'sitepart':
				forgetReviews();
				answered( await working( b, MESSAGES.working, () => ask( { type: 'sitepart', url: location.href, op: a.op || '', product: state.product } ) ) );
				break;
			case 'links':
				state.reviews.links = { scope: 'links', key: '', c: {}, parts: [], plans: [], data: null, busy: ' ', error: '', open: {}, examples: {}, all: {} };
				showReview( 'links' );
				state.reviews.links.again = () => lookLinks( state.reviews.links );
				state.reviews.links.again();
				break;
			case 'assign':
				if ( await taken( a, b ) ) {
					break;
				}
				state.reviews.assign = { scope: 'assign', key: '', c: {}, parts: [], plans: [], busy: ' ', error: '', a: null, ready: false };
				state.reviews.assign.again = () => assign().start( state.reviews.assign );
				showReview( 'assign' );
				state.reviews.assign.again();
				break;
			case 'allow': {
				const res = await ask( { type: 'allow', url: location.href } );
				if ( ! res || ! res.ok ) {
					answered( res );
				}
				break;
			}
			case 'readlist': {
				window.__mmiExtSendOnly = 'list';
				const res = await working( b, MESSAGES.opening, () => ask( { type: 'inject', set: 'send' } ) );
				if ( ! res || ! res.ok ) {
					answered( res );
				}
				break;
			}
			case 'snapshot':
				await store( b );
				break;
			case 'write': {
				const html = pageCopy();
				if ( html ) {
					const res = await working( b, MESSAGES.writing, () => ask( { type: 'write', url: location.href, product: a.product, expect: a.expect || [], html } ) );
					answered( res, MESSAGES.writeStarted );
				}
				break;
			}
			case 'undo': {
				const res = await working( b, MESSAGES.undoing, () => ask( { type: 'undo', url: at(), product: a.product, what: a.what } ) );
				answered( res );
				break;
			}
			case 'veto': {
				const res = await working( b, MESSAGES.vetoing, () => ask( { type: 'veto', url: at(), product: a.product, picture: a.picture } ) );
				answered( res );
				break;
			}
			case 'search':
				finder( a );
				break;
			case 'link':
				await linkPage( a, b, false );
				break;
			case 'pagekind': // owner 2026-12-14: products that are one product sold different ways take the whole page, with no block to mark
				answered( await working( b, MESSAGES.saving, () => ask( { type: 'block', url: location.href, product: a.product || state.product, kind: a.pagekind || '' } ) ) );
				break;
			case 'nopage': // owner 2026-12-17: products the maker has no page for; several at once ask again on the button
				if ( a.confirm && b.dataset.armed !== '1' ) {
					b.dataset.armed = '1';
					b.textContent = a.confirm;
					break;
				}
				answered( await working( b, MESSAGES.marking, () => markPages( 'nopage', a.products ) ) );
				break;
			case 'next': {
				const res = await working( b, MESSAGES.finding, () => ask( { type: 'next', url: location.href, product: a.product || state.product } ) );
				const d = ( res && res.data ) || {};
				if ( res && res.ok && sameSite( d.url ) ) {
					await ask( { type: 'focus', product: d.product, url: d.url, title: d.title } );
					body.prepend( notice( 'ok', ( d.message || '' ) + MESSAGES.going ) );
					location.assign( d.url );
				} else {
					answered( res );
				}
				break;
			}
			case 'send': {
				const res = await working( b, MESSAGES.opening, () => ask( { type: 'inject', set: 'send' } ) );
				if ( ! res || ! res.ok ) {
					answered( res );
				}
				break;
			}
			case 'layout':
				await layout( a, b );
				break;
			case 'review': // protocol 13: the progress line's step is committing this page's layout
				state.scope = a.scope || 'product';
				hideReview();
				draw( state.panel );
				if ( state.scope === 'layout' && state.panel.commit && state.panel.commit.layout ) {
					toggleMap( state.panel.commit.layout );
				}
				break;
			case 'issues': // what a layout chosen from the site's waits on (a.map: its commit as layout_rows() describes it)
				if ( a.map ) {
					hideReview();
					toggleMap( a.map );
				}
				break;
			case 'field': { // protocol 14: a part opened under the other scope (a layout row of a part only a product picks)
				state.scope = a.scope || 'product';
				state.field = `${ state.scope }:${ a.part || '' }`;
				hideReview();
				draw( state.panel );
				const row = [ ...body.querySelectorAll( '.row.fld' ) ].find( ( x ) => x.dataset.key === state.field );
				if ( row ) {
					row.scrollIntoView( { block: 'nearest' } );
					row.focus( { preventScroll: true } );
				}
				break;
			}
			case 'reader': // owner 2026-12-08: the row's switch to the general reader takes the pick it reads through away
				answered( await working( b, MESSAGES.working, () => ask( { type: 'layoutmap', url: location.href, op: 'reader', part: a.part || '', product: state.product } ) ) );
				break;
			case 'partstep': // protocol 14: Undo or Redo the newest change this page reads the part through
				answered( await working( b, MESSAGES.working, () => ask( { type: 'layoutmap', url: location.href, op: a.op === 'redo' ? 'redo' : 'undo', part: a.part || '', product: state.product } ) ) );
				break;
			case 'pagenone': // protocol 14: a part isn't on this product's page (or is again)
				answered( await working( b, MESSAGES.working, () => ask( { type: 'layoutmap', url: location.href, op: 'pagenone', part: a.part || '', undo: a.undo ? 1 : 0, product: state.product } ) ) );
				break;
			case 'layoutnone': // protocol 12: a part isn't on this page's layout (or is again)
				answered( await working( b, MESSAGES.working, () => ask( { type: 'layoutmap', url: location.href, op: 'none', layout: a.layout, key: a.key || '', part: a.part || '', undo: a.undo ? 1 : 0, product: state.product, drill: state.drill } ) ) );
				break;
			case 'layoutcommit': // protocol 12: the layout's map, committed on a second click (the section says what it does)
				if ( b.dataset.armed !== '1' ) {
					b.dataset.armed = '1';
					b.textContent = a.confirm || a.label || '';
					break;
				}
				forgetReviews();
				answered( await working( b, MESSAGES.working, () => ask( { type: 'layoutmap', url: location.href, op: 'commit', layout: a.layout, key: a.key || '', product: state.product, drill: state.drill } ) ) );
				break;
			case 'sitecommit': // owner 2026-12-26: every layout that is ready, on a second click
				if ( b.dataset.armed !== '1' ) {
					b.dataset.armed = '1';
					b.textContent = a.confirm || a.label || '';
					break;
				}
				forgetReviews();
				answered( await working( b, MESSAGES.working, () => commitSite( b ) ) );
				break;
			case 'startmap': // protocol 8: the site's map, then its layouts; the panel asks again until they show
				state.site = true;
				answered( await working( b, MESSAGES.starting, () => ask( { type: 'site', url: location.href, op: a.op || 'start', product: state.product } ) ) );
				break;
			case 'map':
			case 'pictures':
			case 'owns': // what the customer must own, pointed at on the page (group.js): its words go to a.take
			case 'block': {
				if ( await taken( a, b ) ) {
					break;
				}
				window.__mmiExtPickFor = { product: a.product || state.product, title: a.title || '', part: a.part || '', scope: a.scope || '', fix: !! a.fix, marked: !! a.marked, how: a.how || '', take: a.take || null, carried: a.carried || null }; // carried: picks the picker brought from the page before; scope 'site': a map step saves for the whole site; fix: the saved pick stays and is added to (issues.js); marked: a block the store keeps (block.js)
				const res = await working( b, MESSAGES.opening, () => ask( { type: 'inject', set: { map: 'mapper', pictures: 'pictures', block: 'block', owns: 'block' }[ a.kind ] } ) );
				if ( res && res.ok ) {
					stopPolling();
					forgetReviews();
					folded( true );
				} else {
					answered( res );
				}
				break;
			}
		}
	}

	/** A layout's part (plan §13 S2b). plan: its review, where it is committed; undo and confirm: one call. */
	async function layout( a, b ) {
		const base = { type: 'layout', url: location.href, op: a.op || '', part: a.part || '', product: state.product };
		if ( a.op === 'plan' ) {
			reviewPart( a );
			return;
		}
		forgetReviews();
		answered( await working( b, MESSAGES.working, () => ask( base ) ) );
	}

	/** An address on the site this tab is on (Next only moves within it). */
	function sameSite( u ) {
		try {
			const bare = ( h ) => h.toLowerCase().replace( /^www\./, '' );
			const x = new URL( u );
			return /^https?:$/.test( x.protocol ) && bare( x.hostname ) === bare( location.hostname );
		} catch ( e ) {
			return false;
		}
	}

	/* ── Linking this page to a product ────────────────────────────────── */

	/** The product search over the panel's content: the site's brands' products, each a link action. */
	function finder( a ) {
		const old = body.querySelector( '.find' );
		if ( old ) {
			old.querySelector( 'input' ).focus();
			return;
		}
		const box = findBox( a, true );
		body.prepend( box );
		body.scrollTop = 0;
		box.querySelector( 'input' ).focus();
	}

	/** The search box and its results; $head: its own heading (the footer's search, not one in a section). */
	function findBox( a, head ) {
		const box = el( 'div', 'find' );
		const input = el( 'input' );
		input.type = 'search';
		input.placeholder = a.placeholder || '';
		input.setAttribute( 'aria-label', a.label || MESSAGES.searchLabel );
		const list = el( 'div' );
		if ( head ) {
			box.append( el( 'h2', '', a.label || '' ) );
		}
		box.append( input, list );
		let timer = 0;
		let seq = 0;
		const search = () => {
			window.clearTimeout( timer );
			timer = window.setTimeout( async () => {
				const q = input.value.trim();
				const mine = ++seq;
				if ( q.length < 2 ) {
					list.replaceChildren();
					return;
				}
				list.replaceChildren( spinning( MESSAGES.searching ) );
				const res = await ask( { type: 'products', url: location.href, q } );
				if ( mine !== seq ) {
					return; // a newer search is on its way
				}
				const rows = ( res && res.ok && res.data.rows ) || [];
				list.replaceChildren( ...( rows.length ? rows.map( rowOf ) : [ notice( res && res.ok ? '' : 'error', res && res.ok ? MESSAGES.noMatch : ( res && res.data && res.data.message ) || MESSAGES.failed ) ] ) );
			}, 400 );
		};
		input.addEventListener( 'input', () => {
			if ( ! head ) {
				state.findQ = input.value; // a section's box is drawn again with the panel (a poll): what was typed stays
			}
			search();
		} );
		if ( ! head && state.findQ ) {
			input.value = state.findQ;
			search();
		}
		return box;
	}

	/**
	 * Link this page to a product, or to several (`products`: one page for several products); a verified page is
	 * replaced only after the second click the server asks for.
	 */
	async function linkPage( a, b, confirm ) {
		const html = pageCopy();
		if ( ! html ) {
			return;
		}
		const res = await working( b, MESSAGES.linking, () => ask( { type: 'link', url: location.href, product: a.product || 0, products: a.products || [], confirm: confirm ? 1 : 0, html } ) );
		const d = ( res && res.data ) || {};
		if ( res && res.status === 409 && d.confirm ) {
			const n = notice( 'warn', d.confirm, { label: d.label || MESSAGES.linking, run: ( e ) => linkPage( a, e.currentTarget, true ) } );
			const row = b.closest( '.row' );
			if ( row ) {
				row.after( n );
			} else {
				body.prepend( n );
			}
			return;
		}
		if ( res && res.ok && a.product ) {
			state.product = a.product;
		}
		answered( res );
	}

	/* ── Storing the page as drawn ─────────────────────────────────────── */

	async function store( b ) {
		const html = pageCopy();
		if ( ! html ) {
			return;
		}
		const res = await working( b, MESSAGES.storing, () => ask( { type: 'snapshot', url: location.href, html, product: state.product } ) );
		const d = ( res && res.data ) || {};
		const num = ( n ) => Number( n || 0 ).toLocaleString();
		if ( res && res.ok && d.dry ) { // the browser check's copy asks for a check only
			body.prepend( notice( 'ok', d.message || MESSAGES.checked.replace( '%n', d.would_store ).replace( '%t', num( d.text_chars ) ).replace( '%i', d.images ) ) );
		} else if ( res && res.ok ) {
			const text = d.message || ( d.stored // the server's words first: a choice bundle's page says what its choices gave
				? MESSAGES.stored.replace( '%n', d.stored ).replace( '%t', num( d.text_chars ) ).replace( '%i', d.images )
				: MESSAGES.kept.replace( '%t', num( d.kept_reads && d.kept_reads.text ) ).replace( '%i', ( d.kept_reads && d.kept_reads.pictures ) || 0 ) );
			const done = notice( d.stored || d.message ? 'ok' : 'warn', text );
			if ( d.panel ) {
				draw( d.panel, done );
			} else {
				body.prepend( done );
			}
		} else {
			answered( res );
		}
	}

	sheet.addEventListener( 'keydown', ( e ) => {
		if ( e.key === 'Escape' ) {
			hideReview();
		}
	} );

	report();
	Promise.all( [ ask( { type: 'perm', url: location.href } ), ask( { type: 'hand', op: 'get' } ) ] ).then( ( [ res, hand ] ) => {
		state.allowed = ! res || ! res.ok || !! res.data.allowed;
		state.hand = hand && hand.ok && hand.data ? hand.data : null;
	} ).finally( () => load() );
}() );
