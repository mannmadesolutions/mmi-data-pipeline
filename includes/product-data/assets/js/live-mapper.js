/**
 * Live mapper panel (LiveMapper on the server; owner 2026-10-11: map a vendor page the way Web
 * Scraper does, on the live page). Loaded into the vendor's page by the MannMade Chrome extension, after
 * map-select.js (the selector rules).
 *
 * The panel lives in a shadow root, so the vendor's styles can't reach it and its styles can't
 * reach the page. Outlines are drawn on a fixed layer of its own; the page's elements are never
 * changed. Choose a part, press Pick, and click elements: a click adds an element or takes a picked one out
 * (or, switched to Replace, replaces the picks; Shift-click does the other), P / C walk the last pick out to its
 * parent and back, Escape stops. A click picks what it hits, even an element that gives the part nothing (it says
 * so; owner 2026-10-31, "Am I in charge or is the UX?"). A pick that looks wrong for its part
 * (a full-width banner as a product picture, a menu as features, a cookie notice) is shown with a
 * warning and can still be saved; the warning is kept with the part (owner 2026-10-11).
 *
 * The extension carries this file and map-select.js (ExtBridge::BUNDLED) and gives its bridge
 * (window.mmptLiveMapperBridge, browser-extension/mapper.js): ask( op, payload ) answers through the extension, with
 * the login it holds; pageHtml() is the extension's copy of the page, saved() and closed() tell its panel. Tests and
 * saves send the page as the browser shows it, so the server tests the selector on what you see.
 *
 * Layouts (the extension's hello names the page's layout, plan §13 S2): picks can be tested and saved for this page's
 * layout only (MapTypes: the layout's own pick, confirmed from the extension's layout section) or for the whole site. A layout of two or
 * more pages is the default, so a pick made on one page reaches the pages built like it.
 *
 * A pick says what it would do before it is saved (owner 2026-11-04: "calculate these exposures at the time of selection"):
 * a moment after a pick settles the mapper asks the server (effect, ExtBridge::map_effect()) what committing it would do to
 * the products it reaches, the panel's commit report, slice by slice. A new pick drops the old answer. Before that it checks
 * the pick on every page it reaches (losses, ExtBridge::map_losses(); owner 2026-12-28: "when selecting elements for entire
 * layouts, the alert should happen then"): what it leaves out that the general reader finds, page by page, the check a
 * commit makes. Save waits for it, and a pick that leaves something out is saved on a second press.
 *
 * A save replaces what was saved for the part. Opened to mend one page (BRIDGE.fix), or on Keep the saved pick too, the saved
 * pick is an item of its own beside the picks (keepSaved()), so the pages it reads stay read.
 *
 * The page stays usable while picking (owner 2026-11-04: "they're on another tab. Should webpage navigation be allowed when
 * selecting elements?"). A click on a text tab opens it rather than picking its label, so what is in it can be picked;
 * Browse (or the B key) gives the page its clicks back for anything else: an accordion, Read more, a slider, another page.
 *
 * Embedded frames can be picked (owner 2026-11-04: "selection plays the video instead of selecing it"). A click in a frame
 * belongs to the frame's own page and never reaches this one, so while picking frames take no clicks (a style sheet of the
 * mapper's, not a change to the page or its stored copy) and pageTarget() finds the frame under the pointer. Browse lets them
 * play.
 *
 * What is saved stays in sight (owner 2026-11-04: "the saved settings are not displayed, making the process confusing"):
 * a part with a saved pick, the layout's own or the site's, opens with it outlined on the page and said in the panel, and
 * Save leaves it there. Hovering a pick in the panel's list, or a saved or proposed selector, outlines what it takes on
 * the page (peekOn()), and while picking the page scrolls to it when it's out of sight.
 *
 * The extension's panel rows (protocol 6) open the mapper on their part (BRIDGE.part), picking from the first moment,
 * before the server has answered, so a click never reaches the page (owner 2026-11-03: "I was expecting to be able to
 * select Description elements straight away"). Opened that way it shows that one part and Back, not the list of parts:
 * the row already chose. Pick a part on this page, which chooses nothing, keeps the list.
 *
 * Warnings point at what set them off (owner 2026-11-02: "links to their DOM locations as well as on-screen
 * alerts/styling identifying them, plus the user needs the ability to either cancel the warning … and the code should
 * be able to filter keywords out"): each lists its spots on the page, outlined in red with a label, with Show (scrolls
 * to the next one) and Dismiss. Shop and site text (cart, cookies, newsletter, sign-in) isn't warned of (owner 2026-11-16:
 * "the logic should ignore web copy like that anyway"): the reader leaves those lines out itself (VendorPage::clean_blocks()).
 *
 * Picks are judged against what the reader has (owner 2026-11-04, a maker site whose pages build in the browser): the page as delivered, or, where the
 * server says the pages of this layout are stored as a browser built them (LiveMapper::reads()), our stored copy of this
 * page. Its classes are the ones a selector may use, and something missing from it is what the warning names. A copy
 * with next to none of the page's text (an app's empty shell, stored before its scripts ran: owner 2026-11-16, minimal.audio)
 * judges nothing: it is said once, above the picks, and neither limits the classes nor marks the page's elements.
 *
 * Pictures are judged at full size (owner 2026-11-02: "selecting thumbnails will yield low resolutions, however most
 * sites have an easy to guess/determine image URL structure"): each picked picture's full-size copy (map-select.js
 * fullSize(), the server's rules) is loaded once and measured, so a 100 px thumbnail of a 1600 px picture isn't small.
 */
( function () {
	'use strict';

	const BRIDGE = window.mmptLiveMapperBridge;
	const SEL = window.mmptMapSelect;
	if ( ! BRIDGE || ! BRIDGE.ask || ! SEL || window.mmptLiveMapper ) {
		return;
	}

	const PARTS = [ 'pictures', 'description', 'features', 'requirements', 'manual', 'videos', 'audio', 'disclaimer', 'contents' ]; // VendorMaps::FIELDS without NOT_MAPPED (version: the generic reader); contents names other products (RELATIONS)
	const COLORS = { pictures: '#2f7de1', description: '#2e7d32', features: '#00897b', requirements: '#8d6e63', version: '#5c6bc0', manual: '#c2185b', videos: '#e65100', audio: '#6a1b9a', disclaimer: '#ad5a00', contents: '#455a64', extra: '#d63638', hover: '#1d2327' };
	const LIMITS = { effectMs: 900, tabChars: 60, picks: 60, boxes: 80, editMs: 350, previewChars: 160, snapMs: 250, thumbs: 4, strip: 12, minPicture: 300, flashMs: 1800, lineChars: 200, measure: 60, lossRows: 6, busyMs: 5000 };
	const THRESHOLDS = { bannerAspect: 1.6, bannerShare: 0.6, menuShare: 0.6, menuItemChars: 40, shellShare: 0.15, shellMinChars: 400 }; // shell: a copy with under 15% of a page's text (of 400+)
	const KEYS = { wider: 'p', narrower: 'c', browse: 'b', stop: 'Escape' };
	const ADMIN_PATH = '/wp-admin/admin.php?page=mmi-data-pipeline&pipeline_tab=workbench&wb_sec=maps'; // + &wb_site=<host>: the Workbench's Site maps, this site open
	const CHROME_AREAS = 'nav, [role="navigation"], [role="banner"], [role="contentinfo"], [id*="cookie" i], [class*="cookie" i], [id*="consent" i], [class*="consent" i]';
	// A header, footer or sidebar is the site's only outside the page's content: a product's own <aside> of details
	// (sicknoiseinstruments.com's Requires / System box) or an article's <header> is the product's (owner 2026-11-15).
	// VendorMaps::CHROME_AXIS draws the same line on the server.
	const LANDMARKS = 'header, footer, aside';
	const CONTENT_AREAS = 'main, [role="main"], article, .type-product';
	const REQ_WORDS = /\b(mac|macos|os x|windows|win\s?1[01]|ram|cpu|processor|ghz|\d+\s?gb|apple silicon|intel|amd)\b/i;
	const LOGO_RE = /logo|icon|sprite|badge|payment|avatar|flag/i;
	const OVERLAY_RE = /cookie|consent|usercentrics|onetrust|didomi|cookiebot|gdpr|\bcmp\b|klaviyo|needsclick|privy|justuno|optinmonster|omnisend|wisepops|newsletter/i; // consent managers and sign-up pop-ups that cover the page

	const MESSAGES = {
		pickLimit: 'At most %n% picks for one part. Pick a block that holds several of them instead.',
		title: 'Product Data mapper',
		connecting: 'Connecting to the mapper window…',
		moved: 'It is shown here as it is now.',
		movedPick: 'It is shown here as it is now, and your pick is still here: Save again puts yours in its place.',
		noAnswer: 'The store didn’t answer. Check the extension’s connection and try again.',
		onePage: 'No product of ours has this as its own page. System requirements you pick here are read from this page for all of the site’s products.',
		noMap: 'This site has no vendor map: none of our products has a verified page on it.',
		thisPage: { 0: 'None of our products uses this page.', 1: '1 of our products uses this page.', n: '%n% of our products use this page.' },
		status: { draft: 'Draft ready', confirmed: 'Confirmed', off: 'Switched off', broken: 'Stopped matching', auto: 'Reads fine', needs: 'Needs a map', refused: 'Refuses the server' }, // VendorMaps::status_of(), as the Vendor maps pills name them
		notMapped: 'Not mapped',
		notPicked: 'Nothing picked yet',
		back: '‹ Back',
		backTitle: 'Back to the panel',
		savedBy: { person: 'Set by you', auto: 'Drafted' },
		live: 'on the live page',
		works: 'found on %found% of %of% stored pages',
		warnSaved: 'Saved with a warning: %w%',
		pick: 'Pick on this page',
		pickAgain: 'Pick again',
		showSaved: 'Show saved',
		hideSaved: 'Hide saved',
		savedForLayout: 'Saved for layout %l%',
		savedForSite: 'Saved for the whole site',
		savedNone: 'It finds nothing on this page as it is now. Test on stored pages says what it finds on the pages the reader uses.',
		hint: 'Click %part% on the page: each click adds an element, or takes a picked one back out. Tabs open as usual. P wider, C narrower, B browse; Escape stops.',
		hintReplace: 'Click %part% on the page: each click replaces what is picked. Tabs open as usual. P wider, C narrower, B browse; Escape stops.',
		browsing: 'Browsing: clicks work on the page as usual, so you can open what you need. Press Add or Replace, or B, to pick again. A link to another page of this site opens the mapper there on the same part, and your picks not saved yet come with you.',
		tabOpened: 'Opened “%name%”. Click what you want in it.',
		effectLooking: 'Looking at what this does: %n% of %t% products…',
		effectBusy: 'The server is busy, so what this does to its products can wait: the commit report still says it.',
		opensTab: 'Opens this tab',
		clicks: 'Clicks',
		modeAdd: 'Add',
		modeReplace: 'Replace',
		modeBrowse: 'Browse',
		modeTitle: 'What a click does with the picks. Shift-click does the other.',
		gaveNothing: 'Picked, but it gives %part% nothing on its own. Click it again to take it out, or press P for the box around it.',
		shadow: 'That element is inside a page component the reader can’t see. Pick the element around it.',
		overlay: 'A cookie notice or sign-up pop-up is in the way. Stop picking, close it on the page, then pick again.',
		picks: 'Picked (%n%)',
		selector: 'Selector',
		badSelector: 'The browser doesn’t understand that selector.',
		gives: 'Gives %part%: %what%',
		takesExtra: 'Also takes %n% element(s) unlike your picks (red dashes).',
		alikeN: 'Also reads %n% more like your picks, beside them (dashed, “also read”).',
		wider: 'Wider (P)',
		narrower: 'Narrower (C)',
		test: 'Test on stored pages',
		testing: 'Testing on the stored pages…',
		tested: 'Found on %found% of %of% stored pages.',
		checking: 'Checking this pick across the site’s stored pages…',
		checkHead: 'Across the site',
		checkBusy: 'The server is busy; the across-the-site check is skipped this time.',
		sample: 'On this page the reader gets: %detail%',
		save: 'Save for %part%',
		saveWarn: 'Save with warning',
		clearPick: 'Clear this pick',
		undoPick: 'Undo last change',
		undoTitle: 'Put this part’s pick for the site back as it was before its last change (%at% UTC)',
		undone: '%part%’s pick is back as it was before its last change.',
		clearSure: 'Click again to clear it',
		clearLayoutSure: 'Click again: its pages go back to the site’s pick',
		cleared: '%part%’s pick is cleared.',
		single: { pictures: 'Only this product? Pick single pictures', videos: 'Only this product? Pick single videos', audio: 'Only this product? Pick single audio demos' },
		saving: 'Saving…',
		saved: '%part% saved: found on %found% of %of% stored pages. When the site’s map looks right, confirm it with Fill in Product Data → Site maps.',
		savedContents: '%part% saved: it names products on %found% of %of% bundle pages. It writes nothing to products. %said%',
		stop: 'Stop picking',
		// The pick checked on every page it reaches, before it is saved (ExtBridge::map_losses()).
		loss: {
			checking: 'Checking this pick on every page it reaches: %n% of %t%…',
			first: 'Checking this pick on every page it reaches before it is saved…',
			ok: 'Checked on %n% pages: it leaves out nothing the general reader finds.',
			okBefore: 'Checked on %n% pages: it leaves out nothing the general reader finds. The saved pick did on %b%.',
			head: 'Checked on %n% pages. It leaves something out on some of them:',
			part: '%part%: %p% of %n% pages (%u% of your products)',
			before: ' The saved pick: %b%.',
			change: '%a% → %b% %u%',
			gone: 'not found',
			more: 'and %n% more pages',
			left: 'Left out there: %t%',
			keep: 'Keep the saved pick too',
			keepTitle: 'Adds what is saved now to this pick, so the pages it reads stay read',
			pics: 'Left out, most repeated first. Click the ones that aren’t pictures of the product. Point at one that is chosen already to see why:',
			mark: 'Not product pictures (%n%)',
			marking: 'Marking…',
			markNote: 'For the whole site.',
			busy: 'The server is busy, so the check of this pick on its other pages waits for it. It goes on by itself; you can save meanwhile, and a commit checks every page before anything is written.',
			failed: 'This pick couldn’t be checked on the other pages (%w%). A commit checks them all before anything is written.',
			look: 'Look at what it leaves out, then save again to keep it as it is.',
			saveAnyway: 'Save as it is',
			saved: 'Saved now',
			savedHere: 'The pick as saved, kept so the other pages stay as they are. Add what this page needs.',
			warn: 'Leaves out %part% on %p% of %n% pages.',
		},
		draft: {
			back: 'Your pick isn’t saved yet: it is back as you left it. Save it when it is complete.',
			backN: 'Your pick isn’t saved yet: it is back, with what you picked on %n% other page(s) of layout %l%. Pick more here, or Save when it is complete.',
			elsewhere: 'An unsaved %part% pick for layout %l% waits on that layout’s pages. Open one of them to go on with it.',
			head: 'Picked on other pages (%n%)',
			here: 'takes %n% element(s) on this page too',
			notHere: 'nothing on this page',
		},
		scopeFixed: 'Saves for layout %l%: the %n% pages built like this one. Other pages of layout %l% can add to this pick: open one, and the mapper keeps what you picked here.',
		give: {
			head: 'What each product gets',
			own: 'What its own page says',
			ownHint: 'The pick is looked for on each product’s page, and each product gets what is found there.',
			page: 'This page’s text, the same for all',
			pageHint: 'Only this page is read (%path%). Every product gets what is picked here. For a site that keeps one requirements page for all its products.',
			pageProduct: 'This is one product’s own page. Its requirements would be given to every product this pick reaches, including products they don’t fit.',
			instead: 'Read each product’s own page instead',
		},
		stockOn: 'Stock on %store%',
		rows: {
			head: 'Page by page: found on %found% of %of%',
			headMissed: 'Page by page: found on %found% of %of%, nothing on %missed%',
			nothing: 'nothing found',
			here: 'this page',
			onePage: 'All %of% pages get the text of one page: %page%',
		},
		pageAway: 'Only what you pick here is read, for all of %h%’s products. Leave out what doesn’t apply to them. If a second page has more, pick there too: both are read.',
		layoutPage: 'This page is layout %l% (%n% pages built like it).',
		layoutShort: 'layout %l%',
		scope: 'Which pages read this pick',
		scopeLayout: 'Pages built like this one (layout %l%)',
		scopeLayoutHint: '%n% of the site’s %t% product pages share this page’s build. The others keep what they have.',
		scopeLayoutHintN: '%n% product pages share this page’s build. The others keep what they have.',
		scopeSite: 'Every product page on the site',
		scopeSiteHint: 'All %t% product pages, whatever their build. A layout with a pick of its own keeps it.',
		scopeSiteHintN: 'All its product pages, whatever their build. A layout with a pick of its own keeps it.',
		siteShort: 'every page',
		layoutOwn: 'Layout %l%’s own pick · found on %found% of %of% of its pages',
		testedLayout: 'Found on %found% of %of% of layout %l%’s pages.',
		savedLayout: '%part% saved for layout %l%: found on %found% of %of% of its pages. Its products get it when you write it to them (the extension panel’s Layout %l% section) or confirm layout %l%; the rest of the site keeps the site map.',
		openMaps: 'Open on the Product Data page',
		proposedInfo: 'Proposed by Claude · found on %found% of %of%',
		proposalDone: { approved: 'Claude’s proposal approved', rejected: 'Claude’s proposal rejected' },
		inspectHead: 'Claude’s proposal for %part% (%scope%)',
		propSite: 'the whole site',
		propLayout: 'layout %l%',
		inspectFound: 'Found on %found% of %of% stored pages.',
		inspectNote: 'Claude’s note: %n%',
		inspectReads: 'What it reads on other products:',
		inspectNothing: 'nothing',
		morePictures: '+%n% more',
		inspectShow: 'Show it on this page',
		inspectHere: 'On this page it reads:',
		inspectHereNone: 'On this page it reads nothing.',
		inspectDelivered: 'Only in the page as delivered: the shop’s scripts move or hide it, and the server reads it there.',
		inspectSameFile: 'Your pick gives the same file.',
		inspectOtherFile: 'Your pick gives a different file.',
		iconLink: 'an icon link, no words',
		linkTo: '→ %where%',
		linkManual: 'Read as a manual link.',
		linkNotManual: 'Not read as a manual: no manual words in its text or address.',
		linksIn: 'Links inside: %n%',
		approve: 'Approve',
		reject: 'Reject',
		deciding: 'Saving your decision…',
		approved: '%part% approved: it is now %scope%’s criteria (found on %found% of %of% stored pages). Commit it from the extension panel to write it to products.',
		rejected: '%part%: Claude’s proposal rejected. Pick it yourself, or leave it to the general reader.',
		waiting: ' Claude proposed criteria for %n% part(s): choose one to inspect it on this page.',
		close: 'Close the mapper',
		warnHead: 'Looks wrong for %part%:',
		show: 'Show',
		showN: 'Show %i%/%n%',
		dismiss: 'Dismiss',
		dismissTitle: 'You checked it: save without this warning',
		useDelivered: 'Use the delivered copy (%what%)',
		useDeliveredTitle: 'The same content where the page has it before its scripts run: %sel%',
		wholeGallery: 'This gallery is drawn by a script, so wherever you click in it, the reader takes all its pictures from the gallery’s own data, at full size.',
		stored: {
			built: 'it isn’t in our stored copy of this page, so the reader would find nothing there.',
			builtPart: '%sel% isn’t in our stored copy of this page, so the reader gets nothing from it.',
			spot: 'not in the stored copy',
			use: 'Use the stored copy (%what%)',
			useTitle: 'The same content where our stored copy has it: %sel%',
			inspect: 'Only in our stored copy: the live page has moved or hidden it, and the server reads it there.',
		},
		shell: {
			stored: 'Our stored copy of this page has next to none of its text (%n% of the %live% characters you see%at%): the site fills its pages in with scripts, and this copy was taken before they ran. So nothing on the page is marked against it. Test or Save stores this page as you see it now. Other pages stored the same way give nothing until each is stored from your browser: Test lists them.',
			delivered: 'This page as the site sends it has next to none of its text (%n% of the %live% characters you see): its scripts fill it in afterwards. So nothing on the page is marked against it. Test or Save stores this page as you see it now; the site’s other pages need storing from your browser too (Store this page, in the panel).',
			at: ', stored %at%',
		},
		fullSizes: 'Read at full size: %n% different picture(s)%w%. A thumbnail is read as its full picture (the shop’s own full-size address), so a slide and its thumbnail count once.',
		fullWidest: ', up to %w% px wide',
		measuring: 'Measuring the pictures at full size…',
		plainText: 'Descriptions are written as plain text: links, buttons and the page’s styling aren’t kept, only paragraphs, headings and lists.',
		spot: { carried: 'picked on another page', saved: 'saved', chrome: 'header / menu / footer', banner: 'banner', logo: 'logo or icon', extra: 'not picked', alike: 'also read', built: 'built by scripts' },
		warn: {
			chrome: 'part of it sits in the site’s header, menu, footer or a cookie notice.',
			banner: 'it looks like a full-width banner (a hero or lifestyle photo), not a product picture.',
			small: '%n% of %of% are under 300 px wide even at full size (the smallest is %w% px).',
			logo: 'it looks like a logo or icon.',
			menu: 'it looks like a menu: most items are short links.',
			noReq: 'there are no Mac, Windows, RAM or CPU words in it.',
			short: 'it gives less than the reader needs (%what%).',
			extra: 'it also takes %n% element(s) unlike your picks.',
			built: 'it isn’t in the page as delivered: the page’s scripts build it after loading, and stored pages are read as delivered, so it would find nothing there.',
			builtPart: '%sel% isn’t in the page as delivered (the page’s scripts build it), so stored pages read nothing from it.',
		},
		parts: { pictures: 'Pictures', description: 'Description', features: 'Features', requirements: 'System requirements', version: 'Version', manual: 'Manual', videos: 'Videos', audio: 'Audio demos', disclaimer: 'Disclaimer', contents: 'Bundle contents' },
	};

	const CSS = `
:host { all: initial }
.layer { position: fixed; inset: 0; pointer-events: none; z-index: 2147483646 }
.box { position: fixed; left: 0; top: 0; width: var(--w); height: var(--h); transform: translate(var(--x), var(--y)); border: 3px solid var(--c); box-sizing: border-box; border-radius: 2px }
.box.extra { border-style: dashed }
.box.flag { border: 2px dashed #d63638; background: rgba(214,54,56,.07) }
.box.flash { border-width: 4px; background: rgba(214,54,56,.18); animation: mmpt-lm-flash .5s ease-in-out 3 }
.box[data-label]:not([data-label=""])::after { content: attr(data-label); position: absolute; left: -2px; top: -19px; max-width: 260px; overflow: hidden; text-overflow: ellipsis; padding: 0 6px; border-radius: 3px; background: var(--c); color: #fff; font: 600 11px/17px -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; white-space: nowrap }
@keyframes mmpt-lm-flash { 50% { background: rgba(214,54,56,.04) } }
.box.saved { border-style: dotted }
.linkbtn { display: block; margin: 8px 0 0; padding: 0; border: 0; background: none; color: var(--mmi-accent); font: inherit; font-size: 12.5px; text-align: left; cursor: pointer }
.linkbtn:hover { text-decoration: underline }
.effect { padding: 7px 9px; border-left: 4px solid var(--mmi-accent); background: var(--mmi-accent-soft); font-size: 12.5px }
.savedbox { padding: 7px 9px; border: 1px solid var(--mmi-accent-track); border-radius: 4px; background: var(--mmi-accent-soft); display: grid; gap: 3px }
/* The hovered element: a dark line between two white ones, seen on a light page and a dark one alike (owner 2026-11-16, minimal.audio) */
.box.hover { border-width: 2px; background: rgba(47,125,225,.12); box-shadow: 0 0 0 1px #fff, inset 0 0 0 1px #fff }
.tip { position: fixed; left: 0; top: 0; z-index: 2147483647; pointer-events: none; transform: translate(var(--x), var(--y)); max-width: 380px; background: #1d2327; color: #fff; font: 12px/1.4 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; padding: 6px 8px; border-radius: 4px; white-space: pre-wrap; word-break: break-word; box-shadow: 0 0 0 1px rgba(255,255,255,.55), 0 4px 14px rgba(0,0,0,.35) }
.tip[hidden], [hidden] { display: none !important }
.panel { position: fixed; top: 12px; right: 12px; width: min(var(--mmi-dw, 380px), calc(100vw - 24px)); max-height: calc(100vh - 24px); display: flex; flex-direction: column; overflow: hidden; pointer-events: auto; z-index: 2147483647; background: #fff; color: #1d2327; font: 13px/1.45 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; border: 1px solid #c3c4c7; border-radius: 6px; box-shadow: 0 10px 30px rgba(0,0,0,.3); text-align: left }
/* Docked as the extension's setting says (dock.js): the side, and the width or height dragged at the inner edge */
:host([data-dock="left"]) .panel { right: auto; left: 12px }
:host([data-dock="top"]) .panel, :host([data-dock="bottom"]) .panel { left: 12px; width: auto; height: min(var(--mmi-dh, 320px), calc(100vh - 24px)) }
:host([data-dock="bottom"]) .panel { top: auto; bottom: 12px }
.scroll { flex: 1 1 auto; min-height: 0; overflow: auto }
/* Test and Save stay in sight at the panel's foot while the pick's details scroll */
.row.acts { position: sticky; bottom: 0; z-index: 1; padding: 8px 0; background: #fff; border-top: 1px solid #dcdcde }
.head { display: flex; align-items: center; gap: 8px; padding: 9px 12px; background: #3f7a2b; color: #fff; position: sticky; top: 0; z-index: 1 }
.head b { flex: 1; font-size: 13.5px }
.head .host { font-weight: 400; opacity: .85 }
.icon { background: transparent; border: 0; color: inherit; cursor: pointer; font: 16px/1 inherit; padding: 2px 6px; border-radius: 3px }
.icon:hover { background: rgba(255,255,255,.18) }
.icon.back { font-size: 13px; white-space: nowrap; border: 1px solid rgba(255,255,255,.55) }
.body { padding: 10px 12px; display: grid; gap: 10px }
.note { padding: 6px 9px; border-left: 4px solid var(--mmi-accent); background: var(--mmi-accent-soft); font-size: 12.5px }
.note.error { border-color: #d63638; background: #fcf0f1 }
.note.success { border-color: #3f7a2b; background: #edf7ea }
.note.warning { border-color: #dba617; background: #fcf9e8 }
/* Work running in the background: the suite's .mmi-loading shape (mmi-suite-common.css can't reach a shadow root) */
.note.busy { display: flex; align-items: center; gap: 7px }
.spin { flex: none; width: 14px; height: 14px; background: #3f7a2b; -webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 640 640'%3E%3Cpath d='M286.7 96.1C291.7 113 282.1 130.9 265.2 135.9C185.9 159.5 128.1 233 128.1 320C128.1 426 214.1 512 320.1 512C426.1 512 512.1 426 512.1 320C512.1 233.1 454.3 159.6 375 135.9C358.1 130.9 348.4 113 353.5 96.1C358.6 79.2 376.4 69.5 393.3 74.6C498.9 106.1 576 204 576 320C576 461.4 461.4 576 320 576C178.6 576 64 461.4 64 320C64 204 141.1 106.1 246.9 74.6C263.8 69.6 281.7 79.2 286.7 96.1z'/%3E%3C/svg%3E") center / contain no-repeat; mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 640 640'%3E%3Cpath d='M286.7 96.1C291.7 113 282.1 130.9 265.2 135.9C185.9 159.5 128.1 233 128.1 320C128.1 426 214.1 512 320.1 512C426.1 512 512.1 426 512.1 320C512.1 233.1 454.3 159.6 375 135.9C358.1 130.9 348.4 113 353.5 96.1C358.6 79.2 376.4 69.5 393.3 74.6C498.9 106.1 576 204 576 320C576 461.4 461.4 576 320 576C178.6 576 64 461.4 64 320C64 204 141.1 106.1 246.9 74.6C263.8 69.6 281.7 79.2 286.7 96.1z'/%3E%3C/svg%3E") center / contain no-repeat; animation: spin .8s linear infinite }
@keyframes spin { to { transform: rotate(360deg) } }
.muted { color: #646970; font-size: 12px }
.checks { display: grid; gap: 4px; margin-top: 4px }
.checks .ex { display: flex; flex-wrap: wrap; gap: 2px 8px; margin-top: 2px; font-size: 11.5px }
/* The store's stock of a page's products, beside the page */
.stk { align-self: center; padding: 0 7px; border-radius: 999px; font-size: 11px; font-weight: 600; line-height: 16px; white-space: nowrap; justify-self: start }
.stk.ok { background: #e6f4ea; color: #1e6b34 }
.stk.review { background: #fbf0c9; color: #6d5100 }
.stk.missing { background: #fbe3e4; color: #a12224 }
.checks .ex > span { display: inline-flex; flex-wrap: wrap; gap: 2px 6px; min-width: 0 }
.checks .ex a { color: var(--mmi-accent); text-decoration: underline; overflow-wrap: anywhere }
.inspect { display: grid; gap: 6px; padding: 8px 10px; border: 1px solid var(--mmi-accent-track); border-radius: 4px; background: var(--mmi-accent-soft) }
.inspect code { word-break: break-all }
.inspect .samples { margin: 0; padding-left: 16px; font-size: 12px; display: grid; gap: 3px }
.part .prop { grid-column: 2; font-size: 12px; color: #6a1b9a }
.badge { display: inline-block; font-size: 11px; font-weight: 600; padding: 1px 7px; border-radius: 999px; background: rgba(255,255,255,.22) }
.parts { display: grid; gap: 4px }
.part { display: grid; grid-template-columns: 10px 1fr; gap: 2px 8px; align-items: start; padding: 6px 8px; border: 1px solid #dcdcde; border-radius: 4px; cursor: pointer; background: #fff; text-align: left; font: inherit; color: inherit }
.part:hover { background: #f6f7f7 }
.part.lone { cursor: default }
.part.on { border-color: #3f7a2b; box-shadow: inset 0 0 0 1px #3f7a2b; background: #f6faf4 }
.dot { width: 10px; height: 10px; border-radius: 50%; background: var(--c); margin-top: 4px }
.part .name { font-weight: 600 }
.part .info { grid-column: 2; font-size: 12px; color: #646970 }
.part .warned { grid-column: 2; font-size: 12px; color: #996800 }
code { font: 11.5px/1.4 ui-monospace, SFMono-Regular, Menlo, monospace; background: #f0f0f1; padding: 1px 4px; border-radius: 3px; word-break: break-all }
.work { border-top: 1px solid #dcdcde; padding-top: 10px; display: grid; gap: 8px }
.row { display: flex; flex-wrap: wrap; gap: 6px; align-items: center }
.modes { gap: 0 }
.modes .muted { margin-right: 8px }
.seg { border: 1px solid #8c8f94; background: #fff; color: #1d2327; font: inherit; font-size: 12.5px; padding: 3px 12px; cursor: pointer }
.seg:first-of-type { border-radius: 3px 0 0 3px }
.seg:last-of-type { border-radius: 0 3px 3px 0; border-left: 0 }
.seg.on { background: #3f7a2b; border-color: #3f7a2b; color: #fff }
button.btn { font: 600 12.5px/1 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; padding: 7px 10px; border-radius: 3px; border: 1px solid #3f7a2b; background: #fff; color: #3f7a2b; cursor: pointer }
button.btn:hover { background: #f0f6ec }
button.btn.primary { background: #3f7a2b; color: #fff }
button.btn.warn { background: #dba617; border-color: #b78a00; color: #1d2327 }
button.btn.quiet { border-color: #c3c4c7; color: #1d2327; font-weight: 500 }
button.btn[disabled] { opacity: .45; cursor: not-allowed }
button:focus-visible, input:focus-visible { outline: 2px solid var(--mmi-accent); outline-offset: 1px }
input.sel { width: 100%; box-sizing: border-box; font: 12px ui-monospace, SFMono-Regular, Menlo, monospace; padding: 6px 8px; border: 1px solid #8c8f94; border-radius: 3px; color: #1d2327; background: #fff }
label.check { display: flex; gap: 6px; align-items: center; font-size: 12.5px }
/* A question with its answers spelled out: which pages read a pick, and what each product gets */
fieldset.choices { display: grid; gap: 4px; margin: 0; padding: 0; border: 0; min-width: 0 }
fieldset.choices legend { padding: 0; margin-bottom: 3px; color: #1d2327; font-size: 12px; font-weight: 600 }
label.choice { display: grid; grid-template-columns: auto 1fr; gap: 1px 7px; align-items: start; padding: 6px 8px; border: 1px solid #dcdcde; border-radius: 4px; font-size: 12.5px; cursor: pointer }
label.choice:has(input:checked) { border-color: var(--mmi-accent); background: var(--mmi-accent-soft) }
label.choice input { margin: 2px 0 0 }
label.choice b { font-weight: 600 }
label.choice .muted { grid-column: 2 }
/* A note's own buttons, and the tested pick page by page */
.note .acts { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 6px }
details.pages { border: 1px solid #dcdcde; border-radius: 4px; font-size: 12px }
details.pages summary { padding: 6px 8px; font-weight: 600; cursor: pointer }
details.pages ul { display: grid; gap: 0; max-height: 220px; overflow: auto; margin: 0; padding: 0; list-style: none; border-top: 1px solid #dcdcde }
details.pages li { display: grid; gap: 1px; padding: 5px 8px 5px 10px; border-left: 4px solid #3f7a2b }
details.pages li + li { border-top: 1px solid #f0f0f1 }
details.pages li.miss { border-left-color: #d63638; background: #fcf0f1 }
details.pages a { color: var(--mmi-accent); text-decoration: underline; overflow-wrap: anywhere }
.picklist { display: grid; gap: 6px; margin: 0; padding: 0; list-style: none }
.picklist li { border: 1px solid #dcdcde; border-radius: 4px; padding: 6px 8px; display: grid; gap: 4px; font-size: 12px }
.picklist .top { display: flex; justify-content: space-between; gap: 6px }
.thumbs { display: flex; gap: 4px; flex-wrap: wrap }
.thumbs img { width: 56px; height: 56px; object-fit: contain; background: #fff; border: 1px solid #dcdcde }
.thumbs img[hidden] { display: none }
.thumbs .more { align-self: center; color: #646970; font-size: 12px }
.samples .thumbs { margin: 3px 0 2px }
.warnbox { background: #fcf9e8; border: 1px solid #dba617; border-radius: 4px; padding: 7px 9px; font-size: 12.5px }
.warnbox ul { margin: 4px 0 0; padding-left: 18px }
.warnbox li { margin: 0 0 4px }
.warnbox .wa { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 3px }
.warnbox .wa button { min-height: 22px; padding: 0 8px; border: 1px solid #996800; border-radius: 3px; background: #fff; color: #6d4c00; font: inherit; font-size: 11.5px; cursor: pointer }
.warnbox .wa button:hover { background: #fff8e1 }
.warnbox .wa button:disabled { opacity: .6; cursor: default }
.picklist li.saved code { display: block; max-height: 3.2em; overflow-y: auto }
.warnbox .lp { margin-top: 6px }
.warnbox .lp a { color: var(--mmi-accent); overflow-wrap: anywhere }
.warnbox .lpics { display: flex; flex-wrap: wrap; gap: 5px; max-height: 176px; margin: 5px 0; overflow-y: auto }
.warnbox .lpics button { position: relative; width: 56px; padding: 2px; border: 2px solid #dcdcde; border-radius: 4px; background: #fff; color: #50575e; font: inherit; font-size: 11px; line-height: 1.3; cursor: pointer }
.warnbox .lpics button[aria-pressed="true"] { border-color: #a12224; background: #fcf0f1; color: #a12224; font-weight: 600 }
.warnbox .lpics img { display: block; width: 100%; height: 44px; object-fit: contain; border-radius: 2px; background: #c3c4c7 }
.foot { border-top: 1px solid #dcdcde; padding-top: 8px; display: flex; justify-content: space-between; gap: 8px; font-size: 12.5px }
.foot a { color: var(--mmi-accent) }
@media (prefers-reduced-motion: no-preference) { .part, button.btn { transition: background-color .12s } }
`;

	/* ── Helpers ───────────────────────────────────────────────────────── */

	const fill = ( tpl, vars ) => tpl.replace( /%(\w+)%/g, ( m, k ) => ( k in vars ? String( vars[ k ] ) : m ) );
	const h = ( tag, attrs = {}, ...kids ) => {
		const el = document.createElement( tag );
		Object.entries( attrs ).forEach( ( [ k, v ] ) => {
			if ( v === undefined || v === null || v === false ) {
				return;
			}
			if ( k === 'text' ) {
				el.textContent = v;
			} else if ( k === 'class' ) {
				el.className = v;
			} else if ( k.startsWith( 'on' ) ) {
				el.addEventListener( k.slice( 2 ), v );
			} else {
				el.setAttribute( k, v === true ? '' : v );
			}
		} );
		kids.flat().forEach( ( c ) => c !== null && c !== undefined && c !== false && el.append( c ) );
		return el;
	};
	const partName = ( k ) => MESSAGES.parts[ k ] || k;
	const topOnly = ( els ) => els.filter( ( el ) => ! els.some( ( o ) => o !== el && o.contains( el ) ) );

	/* ── State ─────────────────────────────────────────────────────────── */

	const fromRow = PARTS.includes( BRIDGE.part ); // a panel row chose the part: only that part, picking at once

	const state = {
		map: null, products: 0, host: location.hostname.replace( /^www\./, '' ), part: fromRow ? BRIDGE.part : 'pictures', focus: fromRow, greeted: false, ref: 'delivered',
		picking: fromRow, mode: 'add', proposals: {}, seen: null, picks: [], stack: [], sel: '', custom: false, matched: [], extras: [], alike: [], layout: null, scope: 'site', dismissed: new Set(), dismissedFor: '', shown: {}, flash: null, shell: null, storedAt: '', testedSel: '',
		carried: [], carriedHere: [], ownSel: '', draftFor: '', // carried: [ { url, sel, pics } ] picked on this layout's other pages, not saved yet (keepDraft()); ownSel: this page's share of sel
		hover: null, tipText: '', browse: false, effect: null, loss: null, redraw: false, showSaved: false, saved: [], pageMode: false, away: '',
		note: { text: MESSAGES.connecting, type: 'info', busy: true }, test: null, busy: false, editTimer: 0,
	};

	/* ── Talking to the store (the extension's bridge) ───────────────────── */

	const ask = ( op, payload = {} ) => BRIDGE.ask( op, payload );

	/** The page as the browser shows it, for the page store: scripts and styles out, the pictures the browser chose written in. */
	function pageHtml() {
		if ( BRIDGE.pageHtml ) {
			return BRIDGE.pageHtml();
		}
		const clone = document.documentElement.cloneNode( true );
		const live = Array.from( document.images );
		const copies = Array.from( clone.querySelectorAll( 'img' ) );
		live.forEach( ( img, i ) => {
			const c = copies[ i ];
			const src = c && c.getAttribute( 'src' ) || '';
			if ( c && img.currentSrc && ( ! src || src.startsWith( 'data:' ) ) ) {
				c.setAttribute( 'src', img.currentSrc ); // lazy pictures: what the browser actually loaded
			}
		} );
		clone.querySelectorAll( '#mmpt-live-mapper, script:not([type="application/ld+json"]), style, noscript, link[rel="stylesheet"], link[rel="preload"], svg' ).forEach( ( e ) => e.remove() );
		clone.querySelectorAll( 'iframe' ).forEach( ( f ) => SEL.VIDEO_SRC.test( f.getAttribute( 'src' ) || '' ) || f.remove() );
		return `<!DOCTYPE html>${ clone.outerHTML }`;
	}

	/* ── Judging picks ─────────────────────────────────────────────────── */

	/** What the part gets from the pick: read from what the selector takes when it takes anything, else from the picks themselves. */
	function gives() {
		return SEL.givesOf( state.part, state.matched.length ? state.matched : state.picks );
	}

	/** Why the picks look wrong for the part (saved anyway if the person chooses; owner 2026-10-11). */
	/**
	 * What looks wrong with the part as picked: { key, text, spots: [ { el, label } ] }, its spots being what set it off
	 * on the page. Dismissed ones are left out (allWarnings() has them all).
	 */
	function warnings() {
		if ( state.dismissedFor !== state.sel ) { // a new pick: its warnings are its own
			state.dismissed = new Set();
			state.dismissedFor = state.sel;
		}
		return allWarnings().filter( ( x ) => ! state.dismissed.has( x.key ) );
	}

	const fullWidths = new Map(); // address → width, -1 failed, null loading
	let measured = 0;
	/**
	 * A picture's width as the reader takes it: its full-size copy (SEL.bestSrc(): a zoom link, srcset, the shop's
	 * full-size address), loaded once to measure; null while it loads. A full-size address that doesn't load: the
	 * picture as shown. Each measurement that arrives redraws the panel.
	 */
	function realWidth( img ) {
		const shown = img.currentSrc || img.src;
		const full = SEL.bestSrc( img );
		if ( ! full || full === shown ) {
			return img.naturalWidth || null;
		}
		if ( ! fullWidths.has( full ) ) {
			fullWidths.set( full, null );
			const probe = new Image();
			probe.referrerPolicy = 'no-referrer';
			probe.onload = () => {
				fullWidths.set( full, probe.naturalWidth );
				measured++;
				render();
			};
			probe.onerror = () => {
				fullWidths.set( full, -1 );
				measured++;
				render();
			};
			probe.src = full;
		}
		const w = fullWidths.get( full );
		return w === null ? null : ( w === -1 ? img.naturalWidth || null : w );
	}

	/** What the reader has of this page: our stored copy where this layout's pages hold what scripts built, else the page as delivered. '': nothing to judge by. */
	async function readerCopy() {
		const r = await ask( 'reads' );
		if ( r.ok && r.data.built ) {
			state.ref = 'stored';
			state.storedAt = r.data.at || '';
			return r.data.html || '';
		}
		const res = await window.fetch( window.location.href, { credentials: 'include' } );
		return res.ok ? res.text() : Promise.reject( res.status );
	}

	let delivered = null;
	let deliveredState = ''; // '' | loading | ok | none | failed
	/**
	 * The page as the reader has it, usually as delivered, before its scripts run (owner 2026-11-03, soundiron: the
	 * thumbnail list a slider builds matched nothing on the 63 stored pages, found only at Save). Asked once; null
	 * while it loads or when there is none. Once it arrives, selectors are built only from the classes it has.
	 */
	function deliveredDoc() {
		if ( deliveredState === '' ) {
			deliveredState = 'loading';
			readerCopy()
				.then( ( t ) => {
					if ( ! t ) {
						deliveredState = 'none'; // this layout's pages hold what scripts built, this page has no copy: Test says what they give
						return;
					}
					const doc = new window.DOMParser().parseFromString( t, 'text/html' );
					state.shell = shellOf( doc );
					if ( state.shell ) {
						deliveredState = 'shell'; // judges nothing: every class counts, nothing is marked missing
						render();
						return;
					}
					delivered = doc;
					deliveredState = 'ok';
					SEL.setKnown( delivered ); // selectors from the classes the reader has, never a script's ("slick-slide") where it hasn't them
					if ( ! state.custom && state.picks.length ) {
						recompute();
					}
					render();
				} )
				.catch( () => {
					deliveredState = 'failed';
				} );
		}
		return delivered;
	}

	/** The reader's copy is an empty shell of this page: { n, live } characters of text, or null when it has the page. */
	function shellOf( doc ) {
		doc.querySelectorAll( 'script, style, noscript, template' ).forEach( ( e ) => e.remove() );
		const n = ( doc.body ? doc.body.textContent : '' ).replace( /\s+/g, ' ' ).trim().length;
		const live = ( document.body ? document.body.innerText : '' ).replace( /\s+/g, ' ' ).trim().length;
		return live >= THRESHOLDS.shellMinChars && n < live * THRESHOLDS.shellShare ? { n, live } : null;
	}

	/** After Test or Save stored this page as shown: an empty copy is asked for again (a good one stays as it was). */
	function rereadCopy() {
		if ( deliveredState !== 'shell' ) {
			return;
		}
		delivered = null;
		deliveredState = '';
		state.shell = null;
		SEL.setKnown( null );
	}

	/** A selector's comma-separated parts (commas inside :not(…) and [attr="…"] stay). */
	function splitSel( sel ) {
		const out = [];
		let depth = 0;
		let cur = '';
		for ( const ch of String( sel ) ) {
			depth += ( ch === '(' || ch === '[' ) ? 1 : ( ch === ')' || ch === ']' ) ? -1 : 0;
			if ( ch === ',' && depth === 0 ) {
				out.push( cur.trim() );
				cur = '';
			} else {
				cur += ch;
			}
		}
		out.push( cur.trim() );
		return out.filter( Boolean );
	}

	/**
	 * Where the delivered page has what $els give (a script-built copy's source): pictures by their full-size address,
	 * else elements of the same tag and text. { sel, what } or null; offered, never applied by itself.
	 */
	function deliveredCopy( raw, k, els ) {
		let found = [];
		if ( k === 'pictures' ) {
			const keys = new Set( SEL.takenFrom( 'pictures', els ).map( ( i ) => SEL.keyOf( SEL.bestSrc( i ) ) ).filter( Boolean ) );
			found = Array.from( raw.querySelectorAll( 'img' ) ).filter( ( i ) => keys.has( SEL.keyOf( SEL.bestSrc( i ) ) ) );
		} else {
			const said = ( e ) => e.textContent.replace( /\s+/g, ' ' ).trim().slice( 0, LIMITS.lineChars );
			topOnly( els ).forEach( ( el ) => {
				const t = said( el );
				const m = t && Array.from( raw.querySelectorAll( el.nodeName.toLowerCase() ) ).find( ( r ) => said( r ) === t );
				if ( m ) {
					found.push( m );
				}
			} );
		}
		if ( ! found.length ) {
			return null;
		}
		const sel = SEL.combine( raw, found );
		const live = sel ? SEL.matchAll( document, sel ) : null;
		if ( ! live || ! live.length ) {
			return null;
		}
		const g = SEL.givesOf( k, live );
		return g.n ? { sel, what: SEL.givesLabel( k, g ) } : null;
	}

	/** allWarnings() once per pick: the outlines are drawn every frame, and finding shop text walks the picks. */
	let warnMemo = { key: null, list: [] };
	/** Every warning for the part as picked, dismissed ones included: findWarnings(), worked out again only when the pick, a picture's measured width or the reader's copy changes. */
	function allWarnings() {
		const key = [ state.part, state.sel, state.picks.length, state.matched.length, state.extras.length, measured, deliveredState ].join( '|' );
		if ( warnMemo.key !== key ) {
			warnMemo = { key, list: findWarnings() };
		}
		return warnMemo.list;
	}

	/** In the site's header, menu, footer, sidebar or cookie notice (CHROME_AREAS, LANDMARKS outside CONTENT_AREAS). */
	function inChrome( el ) {
		if ( el.closest( CHROME_AREAS ) ) {
			return true;
		}
		const mark = el.closest( LANDMARKS );
		return !! mark && ! mark.closest( CONTENT_AREAS );
	}

	/**
	 * Works out what looks wrong with the part as picked: selector parts the reader's copy doesn't have (offering one
	 * that it does), picks in the site's header, menu or footer, banner, small or logo pictures, a menu picked as
	 * features, requirements with no system words, too little to read, and elements taken beyond the picks.
	 */
	function findWarnings() {
		const k = state.part;
		const els = state.matched.length ? state.matched : state.picks;
		if ( ! els.length ) {
			return [];
		}
		const w = MESSAGES.warn;
		const out = [];
		const add = ( key, text, spots, use ) => out.push( { key, text, spots: spots || [], use } );
		const raw = state.sel && ! state.selError && ! /:tab\(/.test( state.sel ) ? deliveredDoc() : null;
		if ( raw ) {
			// Part by part: one script-built part among good ones reads nothing on the stored pages either.
			const parts = splitSel( state.sel );
			const gone = parts.filter( ( p ) => ( SEL.matchAll( raw, p ) || [ null ] ).length === 0 );
			if ( gone.length ) {
				const kept = parts.filter( ( p ) => ! gone.includes( p ) );
				const goneEls = gone.flatMap( ( p ) => SEL.matchAll( document, p ) || [] );
				let use = deliveredCopy( raw, k, goneEls.length ? goneEls : els );
				if ( use && kept.length ) {
					const sel = [ ...kept, use.sel ].join( ', ' );
					const g = SEL.givesOf( k, SEL.matchAll( document, sel ) || [] );
					use = g.n ? { sel, what: SEL.givesLabel( k, g ) } : null;
				}
				const say = state.ref === 'stored' ? MESSAGES.stored : w;
				add( 'built', kept.length ? fill( say.builtPart, { sel: gone.join( ', ' ) } ) : say.built, topOnly( goneEls ).map( ( el ) => ( { el, label: state.ref === 'stored' ? MESSAGES.stored.spot : MESSAGES.spot.built } ) ), use );
			}
		}
		const chrome = els.filter( inChrome );
		if ( chrome.length ) {
			add( 'chrome', w.chrome, chrome.map( ( el ) => ( { el, label: MESSAGES.spot.chrome } ) ) );
		}
		if ( k === 'pictures' ) {
			const imgs = SEL.takenFrom( 'pictures', topOnly( els ) );
			const banner = imgs.filter( ( i ) => {
				const r = i.getBoundingClientRect();
				return r.height > 0 && r.width / r.height >= THRESHOLDS.bannerAspect && r.width >= window.innerWidth * THRESHOLDS.bannerShare;
			} );
			if ( banner.length ) {
				add( 'banner', w.banner, banner.map( ( el ) => ( { el, label: MESSAGES.spot.banner } ) ) );
			}
			const widths = imgs.filter( ( i ) => ! i.closest( SEL.GALLERY ) ).slice( 0, LIMITS.measure ).map( ( el ) => ( { el, w: realWidth( el ) } ) ); // a gallery's thumbnails: the reader takes its full pictures
			const small = widths.filter( ( x ) => x.w !== null && x.w < LIMITS.minPicture );
			if ( small.length ) {
				add( 'small', fill( w.small, { n: small.length, of: imgs.length, w: Math.min( ...small.map( ( x ) => x.w ) ) } ), small.map( ( x ) => ( { el: x.el, label: `${ x.w } px` } ) ) );
			}
			const logos = imgs.filter( ( i ) => LOGO_RE.test( `${ i.currentSrc || i.src } ${ i.alt } ${ i.className }` ) );
			if ( logos.length ) {
				add( 'logo', w.logo, logos.map( ( el ) => ( { el, label: MESSAGES.spot.logo } ) ) );
			}
		}
		if ( k === 'features' ) {
			const lis = topOnly( els ).flatMap( ( e ) => ( e.nodeName === 'LI' ? [ e ] : Array.from( e.querySelectorAll( 'li' ) ) ) );
			const linky = lis.filter( ( li ) => li.querySelector( 'a' ) && li.textContent.trim().length < THRESHOLDS.menuItemChars ).length;
			if ( lis.length && linky / lis.length > THRESHOLDS.menuShare ) {
				add( 'menu', w.menu );
			}
		}
		const g = gives();
		if ( k === 'requirements' && ! g.link && ! REQ_WORDS.test( topOnly( els ).map( SEL.withIcons ).join( ' ' ) ) ) { // badges say it in their alt text
			add( 'noReq', w.noReq );
		}
		if ( g.n && ! g.ok ) {
			add( 'short', fill( w.short, { what: SEL.givesLabel( k, g ) } ) );
		}
		if ( state.extras.length ) {
			add( 'extra', fill( w.extra, { n: state.extras.length } ), state.extras.map( ( el ) => ( { el, label: MESSAGES.spot.extra } ) ) );
		}
		return out;
	}

	/** Show: the warning's next spot scrolled into the middle of the window and flashed. */
	function showSpot( x ) {
		const i = ( state.shown[ x.key ] || 0 ) % x.spots.length;
		const el = x.spots[ i ].el;
		state.shown[ x.key ] = i + 1;
		el.scrollIntoView( { block: 'center', behavior: 'smooth' } );
		state.flash = el;
		window.clearTimeout( state.flashTimer );
		state.flashTimer = window.setTimeout( () => {
			state.flash = null;
		}, LIMITS.flashMs );
		render();
	}

	/* ── Picking ───────────────────────────────────────────────────────── */

	/**
	 * What the picks read. A pick inside a Magento gallery reads the gallery's box (owner 2026-11-04, ilio.com: "Still getting
	 * an error when selecting images"): its script draws what was clicked, so stored pages have only the box, and the reader
	 * takes every picture from the gallery's data. The pick itself stays as clicked.
	 */
	const picksRead = () => ( state.part === 'pictures' ? [ ...new Set( state.picks.map( ( p ) => p.closest( SEL.GALLERY ) || p ) ) ] : state.picks );

	/**
	 * A frame's selector with no more steps than this page needs to tell it from the others. What holds an embed varies
	 * from page to page (ilio.com: div.justify.list around Hardwired's video, on 4 of its 68 pages; div.video-container on 58).
	 */
	function shortFor( sel, picks ) {
		if ( ! sel || /[,:]/.test( sel ) || ! picks.every( ( p ) => p.matches( FRAMES ) ) ) {
			return sel;
		}
		const steps = sel.split( ' ' );
		const n = ( SEL.matchAll( document, sel ) || [] ).length;
		for ( let i = steps.length - 1; i > 0; i-- ) {
			const shorter = steps.slice( i ).join( ' ' );
			if ( ( SEL.matchAll( document, shorter ) || [] ).length === n ) {
				return shorter;
			}
		}
		return sel;
	}

	/**
	 * Works out the selector from the picks (unless it was typed in), what it takes, and which elements beyond the picks
	 * are read as wanted (alike) or warned of (extras). A test stands only while its selector does. Then asks again what
	 * the pick would do.
	 */
	function recompute() {
		const read = picksRead();
		if ( ! state.custom ) {
			state.ownSel = read.length ? shortFor( SEL.combine( document, read ), read ) : '';
		}
		state.sel = joinSel( [ ...state.carried.map( ( c ) => c.sel ), state.ownSel ] ); // the layout's other pages' picks, then this page's
		const m = state.sel ? SEL.matchAll( document, state.sel ) : [];
		state.matched = m || [];
		state.selError = m === null;
		state.carriedHere = topOnly( [ ...new Set( state.carried.flatMap( ( c ) => SEL.matchAll( document, c.sel ) || [] ) ) ] ); // what the other pages' picks take here: the person's, never "unlike your picks"
		if ( state.picks.length || state.custom ) {
			state.showSaved = false; // the person's picks take over from the saved pick's outlines
		}
		// What the selector takes beyond the picks: elements beside a pick and of its kind (soundiron's other requirement
		// badges) are read as wanted, "also read"; the rest is a warning (owner 2026-10-31: matches like the pick drawn as
		// red warnings read as the UI overruling the person).
		const extras = state.sel && m ? SEL.extrasOf( document, state.sel, [ ...read, ...state.carriedHere ], state.part ) : [];
		// Bundle contents: the same kind of element in the list's other items or rows is the rest of the list (a product
		// link in each li of its own).
		const item = ( e ) => ( state.part === 'contents' ? e.closest( 'li, tr, dt' ) || e : e );
		const alike = ( el ) => state.picks.some( ( p ) => item( p ).parentElement === item( el ).parentElement && p.nodeName === el.nodeName && p.className === el.className );
		state.alike = extras.filter( alike );
		state.extras = extras.filter( ( el ) => ! alike( el ) );
		if ( state.sel !== state.testedSel || ! state.sel ) { // a test answers for its selector: it stands while that does
			state.test = null;
			state.check = null;
		}
		effectSoon();
		keepDraft();
	}

	/** A selector list from several, each part once (the server reads "a, b" as either). */
	const joinSel = ( sels ) => [ ...new Set( sels.flatMap( splitSel ) ) ].join( ', ' );

	/** This page's address as a draft names it: no query or fragment, so a tab or a tracking tag is the same page. */
	const pageKey = () => `${ location.origin }${ location.pathname }`;

	/** The layout (or -1, the whole site) a pick made now is saved for: a draft is kept per part and per that. */
	const draftScope = () => ( scoped().layout !== undefined ? scoped().layout : -1 );

	/**
	 * Keeps the pick not saved yet where the extension holds it for this site (owner 2026-12-18: a maker's layout pictures took
	 * more than one page, and ‹ Back lost them): the other pages' picks and this page's, each with the pictures it took,
	 * so a page of the same layout, or this one opened again, goes on with it. Nothing picked: nothing kept.
	 */
	function keepDraft() {
		if ( ! BRIDGE.draft || state.draftFor !== state.part ) {
			return; // this part's draft isn't read yet (restoreDraft()), and an empty pick would wipe it
		}
		const pages = state.carried.filter( ( c ) => ! c.saved ); // the saved pick is on the store: keepSaved() puts it back
		if ( state.ownSel && ! state.selError ) {
			const els = topOnly( SEL.matchAll( document, state.ownSel ) || [] );
			pages.push( { url: pageKey(), sel: state.ownSel, pics: state.part === 'pictures' ? picturesOf( els ).slice( 0, LIMITS.strip ).map( ( x ) => x.src ) : [] } );
		}
		BRIDGE.draft( state.part, draftScope(), pages.length ? { pages, letter: state.layout ? state.layout.letter : '' } : null );
	}

	/**
	 * Puts back the pick not saved yet for this part and scope: this page's own picks as they were, the other pages' as
	 * a list beside them. The note it gives, or '' when there was none.
	 */
	async function restoreDraft() {
		const part = state.part;
		const d = BRIDGE.draft ? await BRIDGE.draft( part, draftScope() ) : null;
		if ( part !== state.part ) {
			return ''; // another part was chosen meanwhile: its own restore runs
		}
		state.draftFor = part;
		if ( ! d || ! Array.isArray( d.pages ) || ! d.pages.length || state.picks.length ) {
			return '';
		}
		const mine = d.pages.find( ( x ) => x.url === pageKey() );
		state.carried = d.pages.filter( ( x ) => x.url !== pageKey() );
		if ( mine ) {
			state.ownSel = mine.sel;
			state.custom = true;
			state.picks = topOnly( SEL.matchAll( document, mine.sel ) || [] ).slice( 0, LIMITS.picks );
		}
		recompute();
		return state.carried.length ? fill( MESSAGES.draft.backN, { n: state.carried.length, l: d.letter || ( state.layout && state.layout.letter ) || '' } ) : MESSAGES.draft.back;
	}

	/** The pick is saved, cleared or decided: nothing waits on other pages any more. */
	function dropDraft() {
		state.carried = [];
		state.carriedHere = [];
		state.ownSel = '';
		if ( BRIDGE.draft && state.draftFor === state.part ) {
			BRIDGE.draft( state.part, draftScope(), null );
		}
	}

	/* ── What a pick would do (ExtBridge::map_effect()) ─────────────────── */

	let effectTimer = 0;
	let effectRun = 0;

	/** The pick to look at: the one being made, else the saved one on show. */
	function effectPick() {
		if ( state.sel && ! state.selError ) {
			return { sel: state.sel, mode: mode(), ...scoped() };
		}
		const f = state.showSaved ? savedField( state.part ) : null;
		const own = f && state.layout && state.layout.own && state.layout.own[ state.part ] === f;
		return f ? { sel: f.sel, mode: f.mode || '', ...( own ? { layout: state.layout.i } : {} ) } : null;
	}

	/** A pick as its check is kept: the part, what it takes and whose pages it reaches. */
	const pickKey = ( pick ) => JSON.stringify( [ state.part, pick.sel, pick.mode, pick.layout ] );

	/**
	 * Drops the answer about what the pick would do and asks again a moment later, once the server has greeted the mapper and
	 * the site has a map. The same pick again (the page's copy arrived, a save) keeps its answer, or its look under way: a
	 * Save may be waiting for it. $again: what it is judged by changed, so it is asked whatever the pick.
	 */
	function effectSoon( again ) {
		const pick = state.greeted && state.map ? effectPick() : null;
		if ( ! again && pick && state.loss && state.loss.key === pickKey( pick ) ) {
			return;
		}
		window.clearTimeout( effectTimer );
		effectRun++;
		state.effect = null;
		state.loss = null;
		if ( pick ) {
			const run = effectRun;
			effectTimer = window.setTimeout( () => lookLoss( pick, run ).then( () => run === effectRun && lookEffect( pick, run ) ), LIMITS.effectMs ); // one after the other: the store answers one ask at a time
		}
	}

	/** Draws an answer that arrived by itself; while the pointer outlines a pick from the panel's list, once it leaves: a redraw takes the row from under it. */
	function renderLater() {
		if ( state.peek && state.peek.node.isConnected ) {
			state.redraw = true;
		} else {
			render( true );
		}
	}

	/**
	 * The pick checked on every page it reaches (owner 2026-12-28: "when selecting elements for entire layouts, the alert should
	 * happen then"), a step per ask: { sel, busy, d } in state.loss, d being LayoutMaps::trial()'s answer. A newer pick ends it.
	 */
	async function lookLoss( pick, run, once ) { // once: a Save waits for it, so a busy server isn't waited for
		const mine = state.loss = { key: pickKey( pick ), sel: pick.sel, busy: true, d: null, off: new Set(), on: new Set() };
		for ( let left = 200; left > 0; left-- ) { // a step checks at least one page: this ends whatever the server says
			const r = await ask( 'losses', { field: state.part, ...pick } );
			if ( run !== effectRun || state.loss !== mine ) {
				return;
			}
			if ( r.ok && r.data.busy ) {
				mine.waiting = true;
				mine.say = MESSAGES.loss.busy;
				renderLater();
				if ( once ) {
					return;
				}
				do {
					await new Promise( ( go ) => window.setTimeout( go, LIMITS.busyMs ) );
				} while ( document.hidden && state.loss === mine );
				if ( run !== effectRun || state.loss !== mine ) {
					return;
				}
				continue;
			}
			mine.waiting = false;
			if ( ! r.ok || r.data.skipped || typeof r.data.checked !== 'number' ) {
				Object.assign( mine, { d: null, say: r.ok ? '' : fill( MESSAGES.loss.failed, { w: r.message || MESSAGES.noAnswer } ) } );
				break;
			}
			mine.d = r.data;
			if ( ! r.data.more ) {
				mine.busy = false;
				break;
			}
			renderLater();
		}
		mine.busy = false;
		renderLater();
	}

	/** The parts the checked pick leaves something out of, or none while it isn't checked. */
	const lossParts = () => ( state.loss && state.loss.sel === state.sel && state.loss.d ? Object.values( state.loss.d.parts || {} ) : [] );

	/** Whether the part's saved pick is in what is being picked now (its own item, or its selector whole). */
	function hasSaved( f ) {
		const now = new Set( splitSel( state.sel ) );
		return splitSel( f.sel ).every( ( x ) => now.has( x ) );
	}

	/** The saved pick put beside the picks as an item of its own, so saving adds to it: a save replaces what was saved. */
	function keepSaved() {
		const f = savedField( state.part );
		if ( f && f.sel && ! state.carried.some( ( c ) => c.saved ) ) {
			state.carried.unshift( { saved: true, url: pageKey(), sel: f.sel, pics: [] } );
		}
	}

	/** Pictures the pick leaves out, marked as not the product's for the whole site; then the pick is checked again. */
	async function markPictures( urls ) {
		state.busy = true;
		state.note = { text: MESSAGES.loss.marking, type: 'info', busy: true };
		render();
		const r = await ask( 'skippics', { field: state.part, pictures: urls } );
		state.busy = false;
		state.note = { text: r.ok ? r.data.message : r.message, type: r.ok ? 'success' : 'error' };
		if ( r.ok ) {
			effectSoon( true );
		}
		render();
	}

	/** What the check found: nothing left out, or each part with its pages, what is left out there and the ways to settle it. */
	function lossBox() {
		const l = state.loss;
		if ( ! l || ( state.sel && l.sel !== state.sel ) ) {
			return null;
		}
		const d = l.d;
		if ( l.waiting ) {
			return h( 'div', { class: 'note info loss', role: 'status', text: l.say } );
		}
		if ( l.busy && ! ( d && d.parts && Object.keys( d.parts ).length ) ) {
			return h( 'div', { class: 'note busy loss', role: 'status', text: d ? fill( MESSAGES.loss.checking, { n: d.checked, t: d.of } ) : MESSAGES.loss.first } );
		}
		if ( ! d ) {
			return l.say ? h( 'div', { class: 'note info loss', role: 'status', text: l.say } ) : null;
		}
		const parts = Object.values( d.parts || {} );
		if ( ! parts.length ) {
			return h( 'div', { class: 'note success loss', role: 'status', text: fill( d.before ? MESSAGES.loss.okBefore : MESSAGES.loss.ok, { n: d.checked, b: d.before } ) } );
		}
		const f = savedField( state.part );
		const box = h( 'div', { class: 'warnbox loss', role: 'note' }, h( 'b', { text: fill( MESSAGES.loss.head, { n: d.checked } ) } ) );
		for ( const p of parts ) {
			const more = p.rows.length - LIMITS.lossRows;
			box.append( h( 'div', { class: 'lp' }, h( 'div', { text: fill( MESSAGES.loss.part, { part: p.label, p: p.pages, n: d.checked, u: p.products } ) + ( p.part === state.part && typeof d.before === 'number' ? fill( MESSAGES.loss.before, { b: d.before } ) : '' ) } ),
				h( 'ul', {}, p.rows.slice( 0, LIMITS.lossRows ).map( ( x ) => h( 'li', {},
					h( 'a', { href: x.url, target: '_blank', rel: 'noopener', title: x.products.map( ( q ) => q.title ).join( ', ' ), text: x.path.replace( /^[^/]+/, '' ) || x.path } ),
					h( 'span', { text: ` ${ p.unit ? fill( MESSAGES.loss.change, { a: x.was, b: x.now, u: p.unit } ) : MESSAGES.loss.gone }` } ),
					p.part !== 'pictures' && ( x.left || [] ).length ? h( 'div', { class: 'muted', text: fill( MESSAGES.loss.left, { t: x.left.slice( 0, 3 ).join( ' · ' ) } ) } ) : null ) ) ),
				more > 0 ? h( 'div', { class: 'muted', text: fill( MESSAGES.loss.more, { n: more } ) } ) : null ) );
			if ( p.part === 'pictures' && ( p.pictures || [] ).length ) {
				const on = ( x ) => ( l.on.has( x.url ) || ( !! x.why && ! l.off.has( x.url ) ) );
				const picked = p.pictures.filter( on ).map( ( x ) => x.url );
				box.append( h( 'div', { text: MESSAGES.loss.pics } ), h( 'div', { class: 'lpics' }, p.pictures.map( ( x ) => h( 'button', { type: 'button', 'aria-pressed': String( on( x ) ), title: x.why ? `${ x.why }: ${ x.url }` : x.url, onclick: () => {
					const was = on( x );
					l[ was ? 'off' : 'on' ].add( x.url );
					l[ was ? 'on' : 'off' ].delete( x.url );
					render( true );
				} }, h( 'img', { src: x.url, alt: '', loading: 'lazy' } ), h( 'span', { text: `×${ x.pages }` } ) ) ) ),
				h( 'span', { class: 'wa' }, h( 'button', { type: 'button', class: 'use', disabled: ! picked.length || state.busy || l.busy || undefined, onclick: () => markPictures( picked ), text: fill( MESSAGES.loss.mark, { n: picked.length } ) } ), h( 'span', { class: 'muted', text: MESSAGES.loss.markNote } ) ) );
			}
		}
		if ( state.sel && f && f.sel && ! hasSaved( f ) ) {
			box.append( h( 'span', { class: 'wa' }, h( 'button', { type: 'button', class: 'use', title: MESSAGES.loss.keepTitle, onclick: () => {
				keepSaved();
				recompute();
				render();
			}, text: MESSAGES.loss.keep } ) ) );
		}
		return box;
	}

	/** Asks the server what committing the pick would do, a slice of products at a time until it's done; stops as soon as a newer pick has started its own look. */
	async function lookEffect( pick, run ) {
		for ( let offset = 0; ; ) {
			const r = await ask( 'effect', { field: state.part, offset, ...pick } );
			if ( run !== effectRun ) {
				return; // the pick changed: its own look has begun
			}
			const d = r.ok ? r.data : {};
			state.effect = d.busy ? MESSAGES.effectBusy : d.message || ( typeof d.next === 'number' ? fill( MESSAGES.effectLooking, { n: d.done, t: d.total } ) : null );
			renderLater();
			if ( typeof d.next !== 'number' || d.next <= offset ) {
				return;
			}
			offset = d.next;
		}
	}

	/** Whether el gives the part something by itself (for Requirements, a link to follow counts too). */
	function pickable( el ) {
		return SEL.givesOf( state.part, [ el ] ).n > 0 || ( state.part === 'requirements' && SEL.givesOf( 'requirements', [ el ] ).link );
	}

	/** A consent manager's overlay (or something inside its shadow root) under the pointer. */
	function inOverlay( el ) {
		const root = el.getRootNode();
		const top = root !== document && root.host ? root.host : el;
		const named = ( e ) => OVERLAY_RE.test( `${ e.id || '' } ${ typeof e.className === 'string' ? e.className : '' }` );
		if ( [ top, top.parentElement ].some( ( e ) => e && named( e ) ) ) {
			return true;
		}
		// A pop-up drawn over the page (Klaviyo's sign-up form): a fixed box above the pick that names itself as one.
		for ( let e = top.parentElement; e && ! SEL.SKIP_TAGS.includes( e.nodeName ); e = e.parentElement ) {
			if ( named( e ) && window.getComputedStyle( e ).position === 'fixed' ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Takes a click on el as a pick: adds it or takes it out again (add), else makes it the only pick. Consent pop-ups and
	 * elements inside a shadow root are refused; one that gives the part nothing is picked anyway, and the panel says so.
	 */
	function onPick( el, add ) {
		el = SEL.linkFor( state.part, el ); // Manual: the link, not the line around it
		if ( inOverlay( el ) ) {
			flash( MESSAGES.overlay, 'warning' );
			return;
		}
		if ( el.getRootNode() !== document ) {
			flash( MESSAGES.shadow, 'warning' );
			return;
		}
		// A click does what it hits (owner 2026-10-31, "Am I in charge or is the UX?"): one giving nothing is picked too, and said so.
		const nothing = ! pickable( el );
		if ( add ) {
			const i = state.picks.indexOf( el );
			if ( i >= 0 ) {
				state.picks.splice( i, 1 );
			} else if ( state.picks.length < LIMITS.picks ) {
				state.picks.push( el );
			} else {
				flash( fill( MESSAGES.pickLimit, { n: LIMITS.picks } ), 'warning' );
				return;
			}
		} else {
			state.picks = [ el ];
		}
		state.stack = [];
		state.custom = false;
		state.inspecting = 0; // the picks are the person's now; the proposal's box sets them beside it
		recompute();
		render();
		if ( nothing && state.picks.includes( el ) ) {
			flash( fill( MESSAGES.gaveNothing, { part: partName( state.part ) } ), 'warning' );
		}
	}

	/** Widens the last pick to its parent (the P key), remembering the child so narrower() can step back. */
	function wider() {
		const last = state.picks[ state.picks.length - 1 ];
		const up = last && last.parentElement;
		if ( ! up || SEL.SKIP_TAGS.includes( up.nodeName ) ) {
			return;
		}
		state.stack.push( last );
		state.picks[ state.picks.length - 1 ] = up;
		state.custom = false;
		recompute();
		render();
	}

	/** Steps the last pick back to the child wider() left (the C key). */
	function narrower() {
		const back = state.stack.pop();
		if ( ! back ) {
			return;
		}
		state.picks[ state.picks.length - 1 ] = back;
		state.custom = false;
		recompute();
		render();
	}

	const fromPanel = ( e ) => e.composedPath().includes( host );

	const FRAMES = 'iframe, embed, object';
	const frameSheet = new window.CSSStyleSheet();
	frameSheet.replaceSync( `${ FRAMES } { pointer-events: none !important; }` );
	let shielded = false;
	/** Turns on or off the mapper's style sheet that makes frames take no clicks (on while picking, so a frame can be picked). */
	function shieldFrames( on ) {
		if ( on !== shielded ) {
			const others = Array.from( document.adoptedStyleSheets ).filter( ( s ) => s !== frameSheet );
			document.adoptedStyleSheets = on ? [ ...others, frameSheet ] : others;
			shielded = on;
		}
	}

	/** The frame at a point inside $under. Only inside it: a frame taking no clicks leaves what holds it under the pointer, and something drawn over the frame isn't that. */
	function frameAt( under, x, y ) {
		return Array.from( under.querySelectorAll( FRAMES ) ).find( ( f ) => {
			const r = f.getBoundingClientRect();
			return x >= r.left && x <= r.right && y >= r.top && y <= r.bottom;
		} ) || null;
	}

	const MEDIA = 'img, picture, video, iframe, canvas, svg'; // what a textless layer can show
	const PLAYERS = 'iframe, video, audio'; // what a Videos or Audio pick is: a player in a positioned wrapper (a responsive embed) is the pick, not a background
	/**
	 * A layer laid over or under the page's content that holds no text: the element, or a textless element it sits in, is
	 * positioned. Picking Pictures, one with a picture or media in it is a picture to pick, and picking Videos or Audio one with
	 * a player in it (2026-12-22: soundiron's YouTube frame, in its embed's positioned wrapper, passed the click); picking any other part it is
	 * only a background (owner 2026-12-22, ayaicinc.com: every Features click landed on Wix's empty `bgMedia_…` layer,
	 * whose positioned wrapper is `bgLayers_…`, and the pick read nothing on any page).
	 */
	const emptyLayer = ( x ) => {
		const shows = ( state.part === 'pictures' && MEDIA ) || ( [ 'videos', 'audio' ].includes( state.part ) && PLAYERS ); // what a pick of this part is
		if ( x.textContent.trim() || ( shows && ( x.matches( shows ) || x.querySelector( shows ) ) ) ) {
			return false;
		}
		for ( let a = x; a && a !== document.body; a = a.parentElement ) {
			if ( a.textContent.trim() ) {
				return false; // reached what holds the content: not a layer of its own
			}
			if ( [ 'absolute', 'fixed' ].includes( window.getComputedStyle( a ).position ) ) {
				return true;
			}
		}
		return false;
	};

	/**
	 * The page element under the pointer. Layers that show nothing pass the pointer to what lies under them: a pop-up's
	 * see-through backdrop (the overlay box itself: Klaviyo's stays a moment after its form closes) and a site's empty
	 * decorative overlays (soundiron's background-overlay over its description). A pop-up's content stays what is under
	 * the pointer (and is refused as a pick: inOverlay()).
	 */
	const pageTarget = ( e ) => {
		let t = e.composedPath()[ 0 ];
		const backdrop = ( x ) => OVERLAY_RE.test( `${ x.id || '' } ${ typeof x.className === 'string' ? x.className : '' }` ) && ! x.textContent.trim();
		if ( t && t.nodeType === 1 && t.getRootNode() === document && ( backdrop( t ) || emptyLayer( t ) ) ) {
			t = document.elementsFromPoint( e.clientX, e.clientY ).find( ( x ) => x !== host && ! backdrop( x ) && ! emptyLayer( x ) && ! inOverlay( x ) ) || t;
		}
		return t && t.nodeType === 1 && ! SEL.SKIP_TAGS.includes( t.nodeName ) ? frameAt( t, e.clientX, e.clientY ) || t : null;
	};

	/**
	 * The control that shows another part of this page, if $el is in one: a tab, an accordion's heading, a link to a spot on
	 * this page. A few words only: a slider's thumbnail can call itself a tab too, and that is a picture to pick.
	 */
	function tabControl( el ) {
		const c = el.closest( '[role="tab"], [aria-controls], a[href^="#"]' );
		const words = c ? c.textContent.trim().length : 0;
		if ( ! words || words > LIMITS.tabChars || c.closest( SEL.GALLERY ) || c.querySelector( 'img, picture, video' ) ) {
			return null; // a label is short: Magento marks a tab's panel as a tab as well
		}
		return c.matches( '[role="tab"], [aria-controls]' ) || document.getElementById( c.getAttribute( 'href' ).slice( 1 ) ) ? c : null;
	}

	/**
	 * The page's pointer events while picking (not browsing). A click on a tab control is left to the page, so the tab
	 * opens; every other event is stopped, and a real click picks what is under it (Shift does the other of add and replace).
	 */
	function onPointer( e ) {
		if ( ! state.picking || state.browse || fromPanel( e ) ) {
			return;
		}
		const under = pageTarget( e );
		const tab = under && tabControl( under );
		if ( tab ) {
			if ( e.type === 'click' ) {
				state.note = { text: fill( MESSAGES.tabOpened, { name: tab.textContent.trim().slice( 0, LIMITS.previewChars ) } ), type: 'info' };
				render();
			}
			return; // the page's own: it opens the tab
		}
		e.preventDefault();
		e.stopImmediatePropagation();
		if ( e.type === 'click' && e.isTrusted && under ) { // a page's own replayed clicks (tap libraries) are blocked, never taken as picks
			state.note = { text: hint( state.part ), type: 'info' };
			onPick( under, ( state.mode === 'add' ) !== e.shiftKey );
		}
	}

	/** Follows the element under the pointer while picking, and fills the tip with its selector, what it gives the part and where its links go. */
	function onMove( e ) {
		if ( ! state.picking || state.browse || fromPanel( e ) ) {
			state.hover = null;
			tip.hidden = true;
			return;
		}
		const at = pageTarget( e );
		const tab = at && tabControl( at );
		if ( tab ) {
			state.hover = tab;
			tip.textContent = MESSAGES.opensTab;
			tipAt( e.clientX, e.clientY );
			return;
		}
		const t = at ? SEL.linkFor( state.part, at ) : null;
		if ( t === state.hover ) {
			tipAt( e.clientX, e.clientY );
			return;
		}
		state.hover = t;
		if ( t ) {
			const read = ( state.part === 'pictures' && t.closest( SEL.GALLERY ) ) || t; // what a click here would read (picksRead())
			const g = SEL.givesOf( state.part, [ read ] );
			state.tipText = inOverlay( t ) ? MESSAGES.overlay : [ SEL.selectorFor( read ), fill( MESSAGES.gives, { part: partName( state.part ), what: SEL.givesLabel( state.part, g ) } ), ...linkLines( t ) ].join( '\n' );
			tip.textContent = state.tipText;
		}
		tipAt( e.clientX, e.clientY );
	}

	/** Where the hovered link goes (or the links a box holds, for Manual): decoded, and whether the reader takes it. */
	function linkLines( el ) {
		const a = el.closest( 'a[href]' );
		const links = a ? [ a ] : state.part === 'manual' ? Array.from( el.querySelectorAll( 'a[href]' ) ).slice( 0, 4 ) : [];
		const out = [];
		if ( ! a && links.length ) {
			out.push( fill( MESSAGES.linksIn, { n: el.querySelectorAll( 'a[href]' ).length } ) );
		}
		links.forEach( ( l ) => {
			const i = SEL.linkInfo( l );
			if ( i ) {
				out.push( fill( MESSAGES.linkTo, { where: SEL.linkSaid( i ) } ) + ( state.part === 'manual' ? ` ${ i.manual ? MESSAGES.linkManual : MESSAGES.linkNotManual }` : '' ) );
			}
		} );
		return out;
	}

	/**
	 * The picking keys: B toggles Browse, P and C widen and narrow the last pick, Escape stops. Keys typed into a form
	 * field or held with a modifier are left alone, and while browsing only B and Escape count.
	 */
	function onKey( e ) {
		if ( ! state.picking || fromPanel( e ) || e.metaKey || e.ctrlKey || e.altKey || e.target.closest?.( 'input, textarea, select, [contenteditable]' ) ) {
			return;
		}
		const key = e.key.length === 1 ? e.key.toLowerCase() : e.key;
		if ( key === KEYS.browse ) {
			setBrowse( ! state.browse );
		} else if ( state.browse && key !== KEYS.stop ) {
			return; // browsing: the page's keys are the page's
		} else if ( key === KEYS.wider ) {
			wider();
		} else if ( key === KEYS.narrower ) {
			narrower();
		} else if ( key === KEYS.stop ) {
			stopPicking();
		} else {
			return;
		}
		e.preventDefault();
		e.stopImmediatePropagation();
	}

	const hint = ( k ) => fill( state.mode === 'add' ? MESSAGES.hint : MESSAGES.hintReplace, { part: partName( k ) } );

	/** The visible add-or-replace choice for clicks (owner 2026-10-31: default to adding, so nothing is taken away). */
	function modeSwitch() {
		const seg = ( on, text, onclick ) => h( 'button', { type: 'button', class: `seg${ on ? ' on' : '' }`, 'aria-pressed': on ? 'true' : 'false', onclick, text } );
		const opt = ( mode, text ) => seg( ! state.browse && state.mode === mode, text, () => {
			state.mode = mode;
			setBrowse( false );
		} );
		return h( 'div', { class: 'row modes', title: MESSAGES.modeTitle }, h( 'span', { class: 'muted', text: MESSAGES.clicks } ), opt( 'add', MESSAGES.modeAdd ), opt( 'replace', MESSAGES.modeReplace ), seg( state.browse, MESSAGES.modeBrowse, () => setBrowse( true ) ) );
	}

	/** Gives the page its clicks back (on) or takes them for picking again (off). */
	function setBrowse( on ) {
		state.browse = on;
		if ( BRIDGE.browse ) { // the extension: browsing, the site's next page opens the mapper on this part (owner 2026-12-18)
			BRIDGE.browse( on, state.part );
		}
		state.hover = null;
		tip.hidden = true;
		state.note = { text: on ? MESSAGES.browsing : hint( state.part ), type: 'info' };
		render();
	}

	/** Browsing ends without a page change: nothing goes on to the next page. */
	function endBrowse() {
		if ( state.browse && BRIDGE.browse ) {
			BRIDGE.browse( false, state.part );
		}
		state.browse = false;
	}

	/** Starts picking: clicks on the page become picks for the part, and the saved pick's outlines step aside. */
	function startPicking() {
		state.picking = true;
		endBrowse();
		state.showSaved = false;
		state.note = { text: ( state.away ? fill( MESSAGES.pageAway, { h: state.away } ) + ' ' : '' ) + hint( state.part ), type: 'info' };
		render();
	}

	/** Stops picking; the note goes back to what this page is, unless keepNote is true. */
	function stopPicking( keepNote ) {
		state.picking = false;
		endBrowse();
		if ( keepNote !== true && state.map ) {
			state.note = { text: thisPage(), type: 'info' };
		}
		state.hover = null;
		tip.hidden = true;
		render();
	}

	/* ── Server work (through the window) ──────────────────────────────── */

	/**
	 * Greets the server through the extension: the site's map, this page's products and layout, Claude's proposals and the
	 * parts that can be undone. Opened from the extension panel's row for a part, it goes on picking that part.
	 */
	/** The saved pick this window shows for part k, as the store's word for it (VendorMaps::pick_rev()): a change says which it means, so one made in another window isn't replaced unseen. '' from a store that gives none. */
	function seen( k, forLayout ) {
		return state.seen ? ( state.seen[ forLayout ? 'layout' : 'site' ] || {} )[ k ] || 'none' : '';
	}

	/** A change refused because the pick was changed elsewhere since: the map as it is now, with this window's own picks kept to save over it, or not. */
	function movedOn( r ) {
		const d = r.data && r.data.moved ? r.data.hello || {} : null;
		if ( ! d ) {
			return false;
		}
		state.map = d.map || state.map;
		state.undo = d.undo || {};
		state.seen = d.seen || null;
		state.proposals = d.proposals || state.proposals;
		if ( state.layout && d.layout && d.layout.i === state.layout.i ) {
			state.layout.own = d.layout.own;
		}
		state.note = { text: `${ r.message } ${ state.sel ? MESSAGES.movedPick : MESSAGES.moved }`, type: 'warning' };
		return true;
	}

	async function hello() {
		const r = await ask( 'hello' );
		state.greeted = true;
		if ( ! r.ok ) {
			state.note = { text: r.message || MESSAGES.noAnswer, type: 'error' };
		} else {
			state.map = r.data.map;
			state.products = r.data.products || 0;
			state.sitePages = r.data.pages || 0; // the site's stored product pages: what "every page" comes to
			state.away = r.data.away ? r.data.host : '';
			state.layout = r.data.layout || null;
			state.pageMode = state.pageMode || onePage();
			// A map step (BRIDGE.scope 'site') saves for the whole site: a pick for one layout leaves the site map without it.
			// A layout's row (BRIDGE.scope 'layout') saves for that layout only: the site is not the question there (owner 2026-12-18).
			state.scope = BRIDGE.scope !== 'site' && state.layout && ( BRIDGE.scope === 'layout' || state.layout.pages >= 2 ) ? 'layout' : 'site';
			state.proposals = r.data.proposals || {};
			state.seen = r.data.seen || null;
			state.undo = r.data.undo || {}; // parts whose site pick can be put back (VendorMaps::undoable())
			const waiting = Object.values( state.proposals ).filter( ( p ) => p.status === 'proposed' ).length;
			state.note = state.away ? { text: fill( MESSAGES.pageAway, { h: state.away } ), type: 'info' } : r.data.map ? { text: thisPage() + ( waiting ? fill( MESSAGES.waiting, { n: waiting } ) : '' ), type: 'info' } : { text: MESSAGES.noMap, type: 'warning' };
		}
		let back = r.ok && r.data.map ? await restoreDraft() : '';
		if ( r.ok && r.data.map && BRIDGE.fix && savedField( state.part ) ) { // opened to mend this page: what is saved stays, and picks here add to it
			keepSaved();
			recompute();
			back = back || MESSAGES.loss.savedHere;
		}
		if ( r.ok && r.data.map && state.focus ) {
			const browsing = state.browse && state.picking; // Browse pressed before this answer came stays on: picking again would drop the part carried to the next page
			if ( ! browsing ) {
				startPicking(); // opened from the extension panel's row for this part
			}
			showProposal( state.part );
			showSavedPick();
			if ( browsing ) {
				state.note = { text: MESSAGES.browsing, type: 'info' };
			}
			if ( back ) {
				state.note = { text: back, type: 'info' };
			}
			render();
			return;
		}
		if ( back ) {
			state.note = { text: back, type: 'info' };
		}
		if ( state.picking ) {
			stopPicking( true ); // no map here, or no answer: nothing to save picks to, and the note says why
			return;
		}
		render();
	}

	/* ── Inspecting Claude's proposals (MapProposals) ──────────────────── */

	/**
	 * Claude's proposal for part $k on this page, as picks: what it takes is outlined, said and warned about as any pick
	 * (owner 2026-11-03: inspect the work "like a building inspector would … before approval to continue is granted").
	 * Only into an empty pick, never over the person's own.
	 */
	function showProposal( k, force ) {
		const p = state.proposals[ k ];
		if ( ! p || ! p.sel || ( ( state.picks.length || state.carried.length ) && ! force ) || ( p.status !== 'proposed' && ! force ) ) {
			return;
		}
		window.clearTimeout( state.editTimer );
		state.carried = [];
		state.ownSel = p.sel;
		state.custom = true;
		state.picks = topOnly( SEL.matchAll( document, p.sel ) || [] ).slice( 0, LIMITS.picks );
		state.stack = [];
		state.inspecting = p.id;
		recompute();
	}

	const scopeOf = ( p ) => ( p.scope === 'site' ? MESSAGES.propSite : fill( MESSAGES.propLayout, { l: String.fromCharCode( 65 + p.layout ) } ) );

	/** Approves or rejects Claude's proposal p. Once done, the map and the layout's own picks are updated, the picks cleared and the extension's panel told. */
	async function decide( p, decision ) {
		state.busy = true;
		state.note = { text: MESSAGES.deciding, type: 'info', busy: true };
		render();
		const r = await ask( 'proposal', { proposal: p.id, decision } );
		state.busy = false;
		if ( ! r.ok ) {
			state.note = { text: r.message, type: 'error' };
		} else if ( r.data.dry ) {
			state.note = { text: r.data.message, type: 'success' };
		} else {
			state.proposals[ p.field ] = r.data.proposal || p;
			if ( r.data.map ) {
				state.map = r.data.map;
			}
			if ( r.data.layout && state.layout ) {
				state.layout.own = r.data.layout.own || state.layout.own;
			}
			const scope = scopeOf( p );
			state.note = { text: fill( decision === 'approve' ? MESSAGES.approved : MESSAGES.rejected, { part: partName( p.field ), scope, found: p.found, of: p.of } ), type: 'success' };
			state.picks = [];
			state.custom = false;
			state.inspecting = 0;
			dropDraft();
			recompute();
			if ( BRIDGE.saved ) {
				BRIDGE.saved( r.data );
			}
		}
		render();
	}

	/**
	 * What the proposal reads on this page (owner 2026-11-03: soundiron's manual proposal took the product box's icon link,
	 * out of sight, while the person looked at the Documentation link; nothing said they were the same PDF). From the
	 * live page, else the page as delivered; a manual's links decoded, and set beside the person's own pick.
	 */
	function onThisPage( p ) {
		let els = topOnly( SEL.matchAll( document, p.sel ) || [] );
		let deliveredOnly = false;
		if ( ! els.length && delivered ) {
			els = topOnly( SEL.matchAll( delivered, p.sel ) || [] );
			deliveredOnly = els.length > 0;
		} else if ( ! els.length ) {
			deliveredDoc(); // fetched once; render() comes back here when it arrives
		}
		const out = [];
		if ( p.field === 'manual' ) {
			const seen = new Map();
			SEL.takenFrom( 'manual', els ).forEach( ( a ) => {
				const i = SEL.linkInfo( a );
				if ( i && ! seen.has( i.url ) ) {
					seen.set( i.url, i );
				}
			} );
			if ( ! seen.size ) {
				return [ h( 'div', { class: 'muted', text: MESSAGES.inspectHereNone } ) ];
			}
			out.push( h( 'div', { class: 'muted', text: MESSAGES.inspectHere } ), h( 'ul', { class: 'samples' }, [ ...seen.values() ].slice( 0, 4 ).map( ( i ) => h( 'li', {}, h( 'b', { text: i.words || MESSAGES.iconLink } ), ` ${ fill( MESSAGES.linkTo, { where: SEL.linkSaid( i ) } ) }` ) ) ) );
			if ( state.inspecting !== p.id && state.part === 'manual' && state.picks.length ) {
				const mine = new Set( SEL.takenFrom( 'manual', state.picks ).map( ( a ) => ( SEL.linkInfo( a ) || {} ).url ).filter( Boolean ) );
				if ( mine.size ) {
					out.push( h( 'div', { text: [ ...mine ].some( ( u ) => seen.has( u ) ) ? MESSAGES.inspectSameFile : MESSAGES.inspectOtherFile } ) );
				}
			}
		} else {
			const g = SEL.givesOf( p.field, els );
			out.push( h( 'div', { class: 'muted', text: g.n ? `${ MESSAGES.inspectHere } ${ SEL.givesLabel( p.field, g ) }` : MESSAGES.inspectHereNone } ) );
			if ( p.field === 'pictures' ) {
				out.push( thumbStrip( picturesOf( els ) ) );
			}
		}
		if ( deliveredOnly ) {
			out.push( h( 'div', { class: 'muted', text: state.ref === 'stored' ? MESSAGES.stored.inspect : MESSAGES.inspectDelivered } ) );
		}
		return out;
	}

	/** The proposal's box: its element, its reach, Claude's note, what it reads on three products, the decision. */
	function inspectBox( p ) {
		const scope = scopeOf( p );
		const open = p.status === 'proposed';
		return h( 'div', { class: 'inspect' },
			h( 'b', { text: fill( MESSAGES.inspectHead, { part: partName( p.field ), scope } ) } ),
			open ? null : h( 'span', { class: 'muted', text: MESSAGES.proposalDone[ p.status ] || p.status } ),
			peekOn( h( 'code', { text: p.sel } ), () => topOnly( SEL.matchAll( document, p.sel ) || [] ) ),
			h( 'div', { class: 'muted', text: fill( MESSAGES.inspectFound, p ) } ),
			p.note ? h( 'div', { text: fill( MESSAGES.inspectNote, { n: p.note } ) } ) : null,
			...onThisPage( p ),
			( p.samples || [] ).length ? h( 'div', { class: 'muted', text: MESSAGES.inspectReads } ) : null,
			( p.samples || [] ).length ? h( 'ul', { class: 'samples' }, p.samples.map( ( x ) => h( 'li', {}, h( 'b', { text: x.title } ), ` · ${ x.n ? ( x.short || x.detail ) : MESSAGES.inspectNothing }`,
				p.field === 'pictures' ? thumbStrip( ( x.urls || [] ).map( ( src ) => ( { src: String( src ), el: null } ) ) ) : null ) ) ) : null, // MapProposals::readings(): the addresses that product's page gives
			h( 'div', { class: 'row' },
				h( 'button', { type: 'button', class: 'btn quiet', disabled: state.busy || undefined, onclick: () => {
					showProposal( p.field, true );
					render();
					const first = state.picks.find( ( el ) => el.getClientRects().length );
					if ( first ) {
						first.scrollIntoView( { block: 'center', behavior: 'smooth' } );
					}
				}, text: MESSAGES.inspectShow } ),
				open ? h( 'button', { type: 'button', class: 'btn primary', disabled: state.busy || undefined, onclick: () => decide( p, 'approve' ), text: MESSAGES.approve } ) : null,
				open ? h( 'button', { type: 'button', class: 'btn quiet', disabled: state.busy || undefined, onclick: () => decide( p, 'reject' ), text: MESSAGES.reject } ) : null ) );
	}

	/** Is this no product's own page (another host's, or one of the site's that no product uses and no layout matches)? Requirements picked here are then read from here. */
	function onePage() {
		return !! state.away || ( !! state.map && ! state.products && ! state.layout );
	}

	/** The note about this page: how many of our products use it, and its layout. */
	function thisPage() {
		const n = state.products;
		if ( state.part === 'requirements' && ! state.away && onePage() ) {
			return MESSAGES.onePage;
		}
		const lay = state.layout ? ` ${ fill( MESSAGES.layoutPage, { l: state.layout.letter, n: state.layout.pages } ) }` : '';
		return fill( MESSAGES.thisPage[ n ] || MESSAGES.thisPage.n, { n } ) + lay;
	}

	/** Test and Save for this page's layout only, or the whole site. */
	function scoped() {
		return state.layout && state.scope === 'layout' ? { layout: state.layout.i } : {};
	}

	/** A saved pick taken away, for the layout (its own) or the site: on a second click, since it may have taken care to make. */
	async function clearSaved( b ) {
		const k = state.part;
		const own = state.layout && state.layout.own && state.layout.own[ k ] && state.layout.own[ k ].sel;
		if ( ! b.dataset.armed ) {
			b.dataset.armed = '1';
			b.textContent = own ? MESSAGES.clearLayoutSure : MESSAGES.clearSure;
			return;
		}
		b.disabled = true;
		const r = await ask( 'clear', { field: k, seen: seen( k, !! own ), ...( own ? { layout: state.layout.i } : {} ) } );
		if ( ! r.ok ) {
			state.note = movedOn( r ) ? state.note : { text: r.message || MESSAGES.noAnswer, type: 'error' };
			render();
			return;
		}
		state.showSaved = false;
		state.saved = [];
		state.note = { text: `${ r.data.message || fill( MESSAGES.cleared, { part: partName( k ) } ) } ${ r.data.said || '' }`.trim(), type: 'success' };
		if ( ! r.data.dry ) {
			await hello();
			if ( BRIDGE.saved ) {
				BRIDGE.saved( r.data );
			}
		}
		render();
	}

	/** The site's pick for this part as it was before its last change (VendorMaps::undo_part()). */
	async function undoPart( b ) {
		const k = state.part;
		b.disabled = true;
		const r = await ask( 'undo', { field: k, seen: seen( k, false ) } );
		if ( ! r.ok ) {
			state.note = movedOn( r ) ? state.note : { text: r.message || MESSAGES.noAnswer, type: 'error' };
			render();
			return;
		}
		state.showSaved = false;
		state.saved = [];
		await hello();
		state.note = { text: `${ fill( MESSAGES.undone, { part: partName( k ) } ) } ${ r.data.said || '' }`.trim(), type: 'success' }; // after hello(), which sets its own
		if ( BRIDGE.saved ) {
			BRIDGE.saved( r.data );
		}
		render();
	}

	/** How the server reads Requirements for this pick: 'page' (one page for every product), 'follow' (the picked link), 'text' (the picked text). '' for every other part. */
	function mode() {
		const k = state.part;
		if ( k !== 'requirements' ) {
			return '';
		}
		if ( state.pageMode ) {
			return 'page';
		}
		return gives().link ? 'follow' : 'text';
	}

	/** Tests the selector on the site's stored pages, sending this page as shown (which stores it too), then checks the pick across the site. */
	async function test() {
		state.busy = true;
		state.note = { text: MESSAGES.testing, type: 'info', busy: true };
		render();
		const sel = state.sel;
		const r = await ask( 'test', { field: state.part, sel, mode: mode(), html: pageHtml(), ...scoped() } );
		state.busy = false;
		if ( r.ok ) {
			rereadCopy(); // the test stored this page as shown
			state.test = r.data;
			state.testedSel = sel;
			state.note = { text: fill( scoped().layout === undefined ? MESSAGES.tested : MESSAGES.testedLayout, { ...r.data, l: state.layout && state.layout.letter } ), type: r.data.found ? 'success' : 'warning' };
		} else {
			state.note = { text: r.message, type: 'error' };
		}
		render();
		if ( r.ok ) {
			checkSite();
		}
	}

	/** The tested pick across the site's stored pages (MapCheck: repeated pictures, other products' pictures, collection pages, outliers). */
	async function checkSite() {
		const sel = state.sel;
		state.check = { busy: true, lines: [] };
		render();
		const r = await ask( 'check', { field: state.part, sel, mode: mode() } );
		if ( state.sel !== sel || ! state.test ) {
			return; // the pick changed while the site was checked
		}
		state.check = r.ok ? ( r.data.busy ? { lines: [ { type: 'info', text: MESSAGES.checkBusy, examples: [] } ] } : r.data ) : null;
		render();
	}

	/**
	 * Saves the pick, with its warnings, for this layout or the whole site, then shows it as the saved pick. A refusal
	 * shows the pages it was read on; one about reading a single page for Requirements offers each product's own instead.
	 */
	async function save() {
		const pick = { sel: state.sel, mode: mode(), ...scoped() };
		if ( ! state.loss || state.loss.key !== pickKey( pick ) || ( state.loss.busy && ! state.loss.waiting ) ) { // saved before the check was done: it ends first
			window.clearTimeout( effectTimer );
			const run = ++effectRun;
			state.busy = true;
			state.note = { text: MESSAGES.loss.first, type: 'info', busy: true };
			render();
			await lookLoss( pick, run, true );
			state.busy = false;
			if ( run !== effectRun ) { // the pick changed meanwhile: Save is pressed for the new one
				state.note = { text: hint( state.part ), type: 'info' };
				render();
				return;
			}
			lookEffect( pick, run ); // the commit report the cut-short look would have given
			if ( lossParts().length ) {
				state.note = { text: MESSAGES.loss.look, type: 'warning' };
				render();
				return;
			}
		}
		const warn = [ ...warnings(), ...lossParts().map( ( p ) => ( { text: fill( MESSAGES.loss.warn, { part: p.label, p: p.pages, n: state.loss.d.checked } ) } ) ) ];
		state.busy = true;
		state.note = { text: MESSAGES.saving, type: 'info', busy: true };
		render();
		const forLayout = scoped().layout !== undefined;
		const r = await ask( 'save', { field: state.part, sel: state.sel, mode: mode(), html: pageHtml(), warn: warn.map( ( x ) => x.text ).join( ' ' ), where: `Picked on the live page ${ location.pathname }`, seen: seen( state.part, forLayout ), ...scoped() } );
		state.busy = false;
		if ( r.ok ) {
			state.seen = r.data.seen || state.seen;
			rereadCopy(); // the save stored this page as shown
			state.map = state.map || {};
			state.map.fields = r.data.fields;
			state.map.status = r.data.status;
			const f = r.data.field || {};
			if ( forLayout ) {
				state.layout.own = Object.assign( {}, state.layout.own, { [ state.part ]: f } );
			}
			const said = typeof r.data.said === 'string' ? r.data.said : null; // a contents list: what the store's bundle review did with it
			state.note = { text: fill( said !== null ? MESSAGES.savedContents : ( forLayout ? MESSAGES.savedLayout : MESSAGES.saved ), { part: partName( state.part ), found: f.found, of: f.of, l: state.layout && state.layout.letter, said: said || '' } ).trim(), type: warn.length ? 'warning' : 'success' };
			if ( BRIDGE.saved ) {
				BRIDGE.saved( r.data );
			}
			state.picks = [];
			state.custom = false;
			dropDraft();
			recompute();
			stopPicking( true );
			showSavedPick();
			if ( state.loss && state.loss.waiting ) {
				effectSoon( true ); // saved while the server was busy: checked once it isn't
			}
		} else if ( ! movedOn( r ) ) {
			const why = r.data || {};
			state.test = why.test || state.test; // refused for reading nothing: the pages it was read on, one by one
			state.rowsOpen = undefined;
			state.note = { text: r.message, type: 'error', acts: String( why.reason || '' ).startsWith( 'page_' ) && ! state.away ? [ { text: MESSAGES.give.instead, run: () => {
				state.pageMode = false;
				test();
			} } ] : [] };
		}
		render();
	}

	/* ── Drawing ───────────────────────────────────────────────────────── */

	// The extension's colours (theme.js, through the bridge), the mapper's own rules, and the dock controls' (dock.js).
	const STYLE = ( ( BRIDGE.theme || window.__mmiExtTheme || {} ).CSS || '' ) + CSS + ( BRIDGE.dock ? BRIDGE.dock.CSS : '' );
	// The page's own rules never reach the box: Shopify's stock theme hides every empty <div>, and to the page this one is
	// empty, so My pick opened a mapper nobody could see (owner 2026-12-29, safariaudio.com).
	const host = h( 'div', { id: 'mmpt-live-mapper' } );
	host.style.setProperty( 'all', 'initial', 'important' );
	const root = host.attachShadow( { mode: 'open' } );
	try {
		const sheet = new CSSStyleSheet();
		sheet.replaceSync( STYLE );
		root.adoptedStyleSheets = [ sheet ]; // not subject to the page's style-src policy
	} catch ( e ) {
		root.append( h( 'style', { text: STYLE } ) );
	}
	const layer = h( 'div', { class: 'layer' } );
	const tip = h( 'div', { class: 'tip', hidden: true } ); // over the outlines' labels and the panel: it says what the pointer is on
	const panel = h( 'aside', { class: 'panel', 'aria-label': MESSAGES.title } );
	const scroller = h( 'div', { class: 'scroll' } );
	const DOCK = BRIDGE.dock || null; // the extension's dock setting (dock.js); a test's stand-in bridge has none: the panel stays right
	const dockMenu = DOCK ? DOCK.menu( 'icon' ) : null;
	const undock = DOCK ? DOCK.attach( host ) : () => {};
	panel.append( ...( DOCK ? [ DOCK.grip( host ) ] : [] ), scroller );
	root.append( layer, panel, tip, ...( dockMenu ? [ dockMenu.list ] : [] ) );
	document.documentElement.append( host );

	const pool = [];
	/**
	 * The outlines to draw, as [ element, kind, colour, label ]: the saved pick, alike and extra elements, the warnings'
	 * spots, a flashed spot, the picks, the hovered element and anything hovered in the panel. At most LIMITS.boxes.
	 */
	function boxes() {
		const list = [];
		const k = state.part;
		if ( state.showSaved ) {
			state.saved.forEach( ( el ) => list.push( [ el, 'saved', COLORS[ k ], MESSAGES.spot.saved ] ) );
		}
		state.alike.forEach( ( el ) => list.push( [ el, 'extra', COLORS[ k ], MESSAGES.spot.alike ] ) );
		state.carriedHere.forEach( ( el ) => list.push( [ el, 'extra', COLORS[ k ], MESSAGES.spot.carried ] ) );
		state.extras.forEach( ( el ) => list.push( [ el, 'extra', COLORS.extra, MESSAGES.spot.extra ] ) );
		if ( state.sel || state.picks.length ) { // what each warning is about, labelled on the page
			warnings().filter( ( x ) => x.key !== 'extra' ).forEach( ( x ) => x.spots.forEach( ( sp ) => list.push( [ sp.el, 'flag', COLORS.extra, sp.label ] ) ) );
		}
		if ( state.flash ) {
			list.unshift( [ state.flash, 'flash', COLORS.extra, '' ] );
		}
		( state.custom ? state.matched : [ ...new Set( [ ...picksRead(), ...state.picks ] ) ] ).forEach( ( el ) => list.push( [ el, 'pick', COLORS[ k ] ] ) );
		if ( state.picking && state.hover ) {
			list.push( [ state.hover, 'hover', COLORS.hover ] );
		}
		if ( state.peek && state.peek.node.isConnected ) { // a pick or a selector hovered in the panel
			state.peek.els.forEach( ( el ) => list.push( [ el, 'hover', COLORS.hover ] ) );
		}
		return list.slice( 0, LIMITS.boxes );
	}

	const clippers = new WeakMap();
	/**
	 * The ancestors that clip an element (overflow other than visible), found once per element. A slider keeps its
	 * other slides in a strip beside the one shown; without this their outlines would cover the header (owner 2026-11-03).
	 */
	function clipsOf( el ) {
		if ( ! clippers.has( el ) ) {
			const list = [];
			for ( let a = el.parentElement; a && a !== document.body && a !== document.documentElement; a = a.parentElement ) {
				const cs = window.getComputedStyle( a );
				if ( cs.overflowX !== 'visible' || cs.overflowY !== 'visible' ) {
					list.push( a );
				}
			}
			clippers.set( el, list );
		}
		return clippers.get( el );
	}

	/** The part of $el that shows: its box within its clipping ancestors, or null when nothing of it shows. */
	function shownRect( el ) {
		if ( typeof el.checkVisibility === 'function' && ! el.checkVisibility( { opacityProperty: true, visibilityProperty: true } ) ) {
			return null;
		}
		const r = el.getBoundingClientRect();
		let [ l, t, rr, b ] = [ r.left, r.top, r.right, r.bottom ];
		for ( const a of clipsOf( el ) ) {
			const c = a.getBoundingClientRect();
			[ l, t, rr, b ] = [ Math.max( l, c.left ), Math.max( t, c.top ), Math.min( rr, c.right ), Math.min( b, c.bottom ) ];
		}
		return rr - l < 1 || b - t < 1 ? null : { left: l, top: t, width: rr - l, height: b - t };
	}

	/** Draws the outlines on the layer from a pool of boxes, every animation frame until the panel leaves the page. */
	function frame() {
		if ( ! host.isConnected ) {
			return;
		}
		const list = boxes();
		while ( pool.length < list.length ) {
			const b = h( 'div', { class: 'box' } );
			pool.push( b );
			layer.append( b );
		}
		pool.forEach( ( b, i ) => {
			const item = list[ i ];
			const r = item && item[ 0 ].isConnected ? shownRect( item[ 0 ] ) : null;
			if ( ! r || ( ! r.width && ! r.height ) ) {
				b.hidden = true;
				return;
			}
			b.hidden = false;
			b.className = `box ${ item[ 1 ] }`;
			b.dataset.label = item[ 3 ] || '';
			b.style.setProperty( '--x', `${ r.left }px` );
			b.style.setProperty( '--y', `${ r.top }px` );
			b.style.setProperty( '--w', `${ r.width }px` );
			b.style.setProperty( '--h', `${ r.height }px` );
			b.style.setProperty( '--c', item[ 2 ] );
		} );
		window.requestAnimationFrame( frame );
	}

	/** Places the tip beside the pointer, kept inside the window; shown only while picking over something. */
	function tipAt( x, y ) {
		tip.hidden = ! state.picking || ! state.hover;
		tip.style.setProperty( '--x', `${ Math.min( x + 14, window.innerWidth - 390 ) }px` );
		tip.style.setProperty( '--y', `${ Math.min( y + 16, window.innerHeight - 60 ) }px` );
	}

	let noteTimer = 0;
	/** Shows a note for 2.5 seconds, then puts the earlier note back unless another has taken its place. */
	function flash( text, type ) {
		const keep = state.note;
		const shown = { text, type };
		state.note = shown;
		render();
		window.clearTimeout( noteTimer );
		noteTimer = window.setTimeout( () => {
			if ( state.note === shown ) { // a test or save started since keeps its own note
				state.note = keep;
				render();
			}
		}, 2500 );
	}

	/** The pick that reads part $k here: this layout's own, else the site's. */
	function savedField( k ) {
		const own = state.layout && state.layout.own ? state.layout.own[ k ] : null;
		if ( own && own.sel ) {
			return own;
		}
		const site = state.map && state.map.fields ? state.map.fields[ k ] : null;
		return state.away && site && site.mode !== 'page' ? null : site; // on a page kept for the site, a pick for its product pages isn't saved here, and nothing here may clear it
	}

	/** The tab $el is hidden in, opened: a saved pick in a closed tab can't be seen or outlined. */
	function openTabOf( el ) {
		if ( typeof el.checkVisibility !== 'function' || el.checkVisibility() ) {
			return;
		}
		for ( let n = el; n && n !== document.body; n = n.parentElement ) {
			const id = n.id ? window.CSS.escape( n.id ) : ''; // window's: CSS here is this file's styles
			const c = id ? document.querySelector( `a[href="#${ id }"], [aria-controls="${ id }"]` ) : null;
			if ( c && tabControl( c ) ) {
				c.click();
				return;
			}
		}
	}

	/** The part's saved pick outlined on the page, brought into view when none of it is. Not over picks being made. */
	function showSavedPick() {
		const f = savedField( state.part );
		state.showSaved = !! f && ! state.picks.length && ! state.custom;
		state.saved = state.showSaved ? topOnly( SEL.matchAll( document, f.sel ) || [] ) : [];
		if ( state.saved.length ) {
			openTabOf( state.saved[ 0 ] );
		}
		effectSoon();
		if ( state.saved.length && ! state.saved.some( inView ) ) {
			state.saved[ 0 ].scrollIntoView( { block: 'center' } );
		}
	}

	/** Whether any of el's box is inside the window. */
	function inView( el ) {
		const r = el.getBoundingClientRect();
		return r.bottom > 0 && r.top < window.innerHeight && r.right > 0 && r.left < window.innerWidth;
	}

	/** Its start can be seen: a container picked whole counts as found only where it begins. */
	function topInView( el ) {
		const r = el.getBoundingClientRect();
		return r.top >= 0 && r.top < window.innerHeight && r.right > 0 && r.left < window.innerWidth;
	}

	/**
	 * Hovering a pick or a selector in the panel outlines what it takes on the page, and while picking the page scrolls
	 * to it when its top edge isn't in sight (owner 2026-11-16: "the hovered 'code' extension element should snap to the
	 * rendered DOM element"). $els: the elements, or a function finding them as the pointer arrives.
	 */
	function peekOn( node, els ) {
		let snap = 0;
		node.addEventListener( 'mouseenter', () => {
			const list = ( typeof els === 'function' ? els() : els ).filter( ( el ) => el && el.isConnected );
			state.peek = { node, els: list };
			window.clearTimeout( snap );
			if ( state.picking ) {
				snap = window.setTimeout( () => {
					const shows = list.filter( ( el ) => shownRect( el ) );
					if ( state.peek && state.peek.node === node && shows.length && ! shows.some( topInView ) ) {
						const tall = shows[ 0 ].getBoundingClientRect().height > window.innerHeight;
						shows[ 0 ].scrollIntoView( { block: tall ? 'start' : 'center' } ); // a snap, not a glide; a tall container: its start
					}
				}, LIMITS.snapMs ); // a pointer passing over the list doesn't move the page
			}
		} );
		node.addEventListener( 'mouseleave', () => {
			window.clearTimeout( snap );
			if ( state.peek && state.peek.node === node ) {
				state.peek = null;
				if ( state.redraw ) {
					state.redraw = false;
					render( true );
				}
			}
		} );
		return node;
	}

	/**
	 * The panel row for part k: its name, where its saved pick comes from and the pages it works on, Claude's proposal
	 * and any saved warning. A button that chooses the part, or a plain row when the mapper was opened on one part.
	 */
	function partRow( k ) {
		const f = savedField( k );
		const own = state.layout && state.layout.own ? state.layout.own[ k ] : null;
		const info = own && own.how === 'pick'
			? fill( MESSAGES.layoutOwn, { l: state.layout.letter, found: own.found, of: own.of } )
			: f
				? `${ f.via === 'live' ? `${ MESSAGES.savedBy.person } ${ MESSAGES.live }` : MESSAGES.savedBy[ f.source ] || MESSAGES.savedBy.auto } · ${ fill( MESSAGES.works, f ) }`
				: state.focus ? ( state.picks.length ? '' : MESSAGES.notPicked ) : MESSAGES.notMapped;
		const row = h( state.focus ? 'div' : 'button', state.focus ? { class: 'part on lone' } : { type: 'button', class: `part${ state.part === k ? ' on' : '' }`, 'aria-pressed': state.part === k ? 'true' : 'false', onclick: () => choose( k ) },
			h( 'span', { class: 'dot' } ), h( 'span', { class: 'name', text: partName( k ) } ),
			info ? h( 'span', { class: 'info', text: info } ) : null,
			state.proposals[ k ] ? h( 'span', { class: 'prop', text: state.proposals[ k ].status === 'proposed' ? fill( MESSAGES.proposedInfo, state.proposals[ k ] ) : MESSAGES.proposalDone[ state.proposals[ k ].status ] || '' } ) : null,
			f && f.warn ? h( 'span', { class: 'warned', text: fill( MESSAGES.warnSaved, { w: f.warn } ) } ) : null );
		row.style.setProperty( '--c', COLORS[ k ] );
		return row;
	}

	/** Switches to part k: the picks are cleared and Claude's open proposal, or the saved pick, is shown for it. */
	function choose( k ) {
		if ( k === state.part ) {
			return;
		}
		state.part = k;
		state.picks = [];
		state.stack = [];
		state.carried = []; // the other part's draft stays kept; this part's comes back when the mapper next opens on it
		state.carriedHere = [];
		state.ownSel = '';
		state.custom = false;
		state.showSaved = false;
		state.pageMode = onePage();
		state.inspecting = 0;
		state.draftFor = '';
		recompute();
		showProposal( k );
		showSavedPick();
		if ( state.picking ) {
			state.note = { text: hint( k ), type: 'info' };
		}
		render();
		if ( state.greeted && state.map ) {
			restoreDraft().then( ( back ) => {
				if ( back ) {
					state.note = { text: back, type: 'info' };
					render();
				}
			} );
		}
	}

	/** Shows or hides the saved pick's outlines. */
	function toggleSaved() {
		const f = savedField( state.part );
		state.showSaved = ! state.showSaved && !! f;
		state.saved = state.showSaved ? topOnly( SEL.matchAll( document, f.sel ) || [] ) : [];
		render();
	}

	/**
	 * The pictures some elements give, one per picture as the server counts them (a slide and its thumbnail are one):
	 * [{ src, el }]. src is what the page drew, unless that is a lazy loader's placeholder.
	 */
	function picturesOf( els ) {
		const seen = new Map();
		SEL.takenFrom( 'pictures', topOnly( els ) ).forEach( ( img ) => {
			const best = SEL.bestSrc( img );
			const key = SEL.keyOf( best );
			const drawn = img.currentSrc || img.getAttribute( 'src' ) || '';
			if ( key && ! seen.has( key ) ) {
				seen.set( key, { src: drawn && ! drawn.startsWith( 'data:' ) ? drawn : best, el: img } );
			}
		} );
		return [ ...seen.values() ];
	}

	/**
	 * Thumbnails of the pictures a pick takes (owner 2026-11-21: "the user needs to see a thumbnail of what image(s)
	 * are/were actually selected"). One on this page outlines its picture on hover; a picture that won't load drops out.
	 */
	function thumbStrip( pics ) {
		if ( ! pics.length ) {
			return null;
		}
		const shown = pics.slice( 0, LIMITS.strip ).map( ( p ) => {
			const file = p.src.split( /[?#]/ )[ 0 ].split( '/' ).pop() || p.src;
			let title = file;
			try {
				title = decodeURIComponent( file );
			} catch ( e ) {
				// A stray % in the vendor's file name would otherwise throw and stop render().
			}
			const img = h( 'img', { src: p.src, alt: '', title, loading: 'lazy', onerror: ( e ) => {
				e.currentTarget.hidden = true;
			} } );
			return p.el ? peekOn( img, [ p.el ] ) : img;
		} );
		return h( 'div', { class: 'thumbs' }, shown, pics.length > shown.length ? h( 'span', { class: 'more', text: fill( MESSAGES.morePictures, { n: pics.length - shown.length } ) } ) : null );
	}

	/** One pick in the panel's list: its tag, what it gives (pictures, items, links, addresses or text) and × to remove it. Hovering outlines it on the page. */
	function pickItem( el, i ) {
		const d = SEL.describe( state.part, el );
		const urls = d.videos || d.audio || []; // the addresses a video or audio pick gives
		const li = h( 'li', {},
			h( 'div', { class: 'top' }, h( 'code', { text: d.tag } ), h( 'button', { type: 'button', class: 'icon', 'aria-label': 'Remove', text: '×', onclick: () => {
				state.picks.splice( i, 1 );
				state.custom = false;
				recompute();
				render();
			} } ) ),
			d.pictures && d.pictures.length ? h( 'div', { class: 'thumbs' }, d.pictures.slice( 0, LIMITS.thumbs ).map( ( p ) => h( 'img', { src: p.src, alt: '', title: `${ p.w } × ${ p.h }` } ) ) ) : null,
			d.items && d.items.length ? h( 'span', { class: 'muted', text: d.items.join( ' · ' ).slice( 0, LIMITS.previewChars ) } ) : null,
			d.links && d.links.length ? h( 'span', { class: 'muted', text: d.links.map( ( a ) => `${ a.text || MESSAGES.iconLink } ${ fill( MESSAGES.linkTo, { where: a.info ? SEL.linkSaid( a.info ) : a.href } ) }` ).join( ' · ' ) } ) : null,
			urls.length ? h( 'span', { class: 'muted', text: urls.join( ' · ' ).slice( 0, LIMITS.previewChars ) } ) : null,
			! d.pictures && ! d.items && ! d.links && ! urls.length ? h( 'span', { class: 'muted', text: d.text.slice( 0, LIMITS.previewChars ) } ) : null );
		return peekOn( li, [ el ] );
	}

	/**
	 * A page's picks brought from another page of the layout: that page (a link), its selector, the pictures it took
	 * there and what it takes here, and × to leave it out of the pick.
	 */
	function carriedItem( c, i ) {
		const here = topOnly( SEL.matchAll( document, c.sel ) || [] );
		const pics = ( c.pics || [] ).map( ( src ) => ( { src } ) );
		const li = h( 'li', c.saved ? { class: 'saved' } : {},
			h( 'div', { class: 'top' }, c.saved ? h( 'b', { text: MESSAGES.loss.saved } ) : h( 'a', { href: c.url, target: '_blank', rel: 'noopener', title: c.url, text: c.url.replace( /^https?:\/\/[^/]+/, '' ) || c.url } ), h( 'button', { type: 'button', class: 'icon', 'aria-label': 'Remove', text: '×', onclick: () => {
				state.carried.splice( i, 1 );
				recompute();
				render();
			} } ) ),
			h( 'code', { text: c.sel } ),
			pics.length ? thumbStrip( pics ) : null,
			h( 'span', { class: 'muted', text: here.length ? fill( MESSAGES.draft.here, { n: here.length } ) : MESSAGES.draft.notHere } ) );
		return here.length ? peekOn( li, here ) : li;
	}

	/**
	 * The panel's work area for the chosen part: Pick, the saved pick, Claude's proposal and, once there are picks, the
	 * picks, the selector, what it gives, the scope and Requirements choices, warnings, test results, Test and Save.
	 */
	function workArea() {
		const k = state.part;
		const f = savedField( k );
		const box = h( 'div', { class: 'work' } );
		box.append( h( 'div', { class: 'row' },
			state.picking
				? h( 'button', { type: 'button', class: 'btn quiet', onclick: stopPicking, text: MESSAGES.stop } )
				: h( 'button', { type: 'button', class: 'btn primary', disabled: ! state.map || undefined, onclick: startPicking, text: f ? MESSAGES.pickAgain : MESSAGES.pick } ),
			f ? h( 'button', { type: 'button', class: 'btn quiet', onclick: toggleSaved, text: state.showSaved ? MESSAGES.hideSaved : MESSAGES.showSaved } ) : null,
			f && f.sel ? h( 'button', { type: 'button', class: 'btn quiet', onclick: ( e ) => clearSaved( e.currentTarget ), text: MESSAGES.clearPick } ) : null,
			state.undo && state.undo[ k ] && ! state.picking ? h( 'button', { type: 'button', class: 'btn quiet', title: fill( MESSAGES.undoTitle, { at: state.undo[ k ] } ), onclick: ( e ) => undoPart( e.currentTarget ), text: MESSAGES.undoPick } ) : null ) );
		if ( state.picking ) {
			box.append( modeSwitch() );
		}
		if ( f && ! state.carried.some( ( c ) => c.saved ) ) { // kept beside the picks (keepSaved()), it is said there
			const own = state.layout && state.layout.own && state.layout.own[ k ] === f;
			box.append( h( 'div', { class: 'savedbox' },
				h( 'b', { text: own ? fill( MESSAGES.savedForLayout, { l: state.layout.letter } ) : MESSAGES.savedForSite } ),
				peekOn( h( 'code', { text: f.sel } ), () => topOnly( SEL.matchAll( document, f.sel ) || [] ) ),
				state.showSaved ? h( 'div', { class: 'muted', text: state.saved.length ? fill( MESSAGES.gives, { part: partName( k ), what: SEL.givesLabel( k, SEL.givesOf( k, state.saved ) ) } ) : MESSAGES.savedNone } ) : null,
				k === 'pictures' ? thumbStrip( picturesOf( state.showSaved ? state.saved : topOnly( SEL.matchAll( document, f.sel ) || [] ) ) ) : null ) ); // shown, or not: what the saved pick takes here
		}
		if ( state.proposals[ k ] ) {
			box.append( inspectBox( state.proposals[ k ] ) );
		}
		const said = state.effect ? h( 'div', { class: 'effect', role: 'status', text: state.effect } ) : null;
		const loss = lossBox();
		if ( ! state.picks.length && ! state.custom && ! state.carried.length ) {
			if ( loss ) {
				box.append( loss );
			}
			if ( said ) {
				box.append( said );
			}
			return box;
		}
		if ( state.carried.length ) {
			const away = state.carried.filter( ( c ) => ! c.saved ).length;
			box.append( away ? h( 'div', { class: 'muted', text: fill( MESSAGES.draft.head, { n: away } ) } ) : '', h( 'ul', { class: 'picklist' }, state.carried.map( carriedItem ) ) );
		}
		box.append( h( 'div', { class: 'muted', text: fill( MESSAGES.picks, { n: state.picks.length } ) } ), h( 'ul', { class: 'picklist' }, state.picks.map( pickItem ) ) );
		const input = h( 'input', { class: 'sel', type: 'text', value: state.sel, 'aria-label': MESSAGES.selector, spellcheck: 'false' } );
		input.addEventListener( 'input', () => {
			window.clearTimeout( state.editTimer );
			state.editTimer = window.setTimeout( () => {
				state.ownSel = input.value.trim(); // the box is the whole pick: what other pages added is in it now
				state.carried = [];
				state.custom = true;
				recompute();
				render( true );
			}, LIMITS.editMs );
		} );
		box.append( h( 'div', { class: 'muted', text: MESSAGES.selector } ), input );
		if ( state.selError ) {
			box.append( h( 'div', { class: 'note error', text: MESSAGES.badSelector } ) );
		}
		const g = gives();
		box.append( h( 'div', { text: fill( MESSAGES.gives, { part: partName( k ), what: SEL.givesLabel( k, g ) } ) } ) );
		if ( k === 'description' ) {
			box.append( h( 'div', { class: 'muted', text: MESSAGES.plainText } ) );
		}
		if ( k === 'pictures' ) {
			const imgs = SEL.takenFrom( 'pictures', topOnly( state.matched.length ? state.matched : state.picks ) ).slice( 0, LIMITS.measure );
			const widths = imgs.map( realWidth );
			const distinct = new Set( imgs.map( ( i ) => SEL.keyOf( SEL.bestSrc( i ) ) ) ).size;
			const widest = Math.max( 0, ...widths.filter( ( x ) => x ) );
			box.append( h( 'div', { class: 'muted', text: widths.includes( null ) ? MESSAGES.measuring : fill( MESSAGES.fullSizes, { n: distinct, w: widest ? fill( MESSAGES.fullWidest, { w: widest } ) : '' } ) } ) );
			const strip = thumbStrip( picturesOf( state.matched.length ? state.matched : state.picks ) ); // everything the selector takes, not only the elements clicked
			if ( strip ) {
				box.append( strip ); // append( null ) would write "null" on the panel
			}
			if ( ! state.custom && state.picks.some( ( p ) => p.closest( SEL.GALLERY ) ) ) {
				box.append( h( 'div', { class: 'muted', text: MESSAGES.wholeGallery } ) );
			}
		}
		if ( state.alike.length ) {
			box.append( h( 'div', { class: 'muted', text: fill( MESSAGES.alikeN, { n: state.alike.length } ) } ) );
		}
		if ( state.extras.length ) {
			box.append( h( 'div', { class: 'muted', text: fill( MESSAGES.takesExtra, { n: state.extras.length } ) } ) );
		}
		if ( state.layout && BRIDGE.scope === 'layout' ) {
			box.append( h( 'div', { class: 'muted', text: fill( MESSAGES.scopeFixed, { l: state.layout.letter, n: state.layout.pages } ) } ) );
		} else if ( state.layout && state.layout.pages >= 2 ) {
			const total = state.sitePages;
			box.append( choices( MESSAGES.scope, 'mmpt-lm-scope', state.scope, [
				{ value: 'layout', title: fill( MESSAGES.scopeLayout, { l: state.layout.letter } ), hint: fill( total ? MESSAGES.scopeLayoutHint : MESSAGES.scopeLayoutHintN, { n: state.layout.pages, t: total } ) },
				{ value: 'site', title: MESSAGES.scopeSite, hint: fill( total ? MESSAGES.scopeSiteHint : MESSAGES.scopeSiteHintN, { t: total } ) },
			], ( value ) => {
				state.scope = value;
				effectSoon();
			} ) );
		}
		if ( k === 'requirements' && state.away ) {
			box.append( h( 'div', { class: 'muted', text: fill( MESSAGES.pageAway, { h: state.away } ) } ) );
		} else if ( k === 'requirements' ) {
			box.append( choices( MESSAGES.give.head, 'mmpt-lm-give', state.pageMode ? 'page' : 'own', [
				{ value: 'own', title: MESSAGES.give.own, hint: MESSAGES.give.ownHint },
				{ value: 'page', title: MESSAGES.give.page, hint: fill( MESSAGES.give.pageHint, { path: location.pathname } ) },
			], ( value ) => {
				state.pageMode = value === 'page';
				effectSoon();
			} ) );
			if ( state.pageMode && state.products ) {
				box.append( h( 'div', { class: 'note warning', role: 'note', text: MESSAGES.give.pageProduct } ) );
			}
		}
		box.append( h( 'div', { class: 'row' },
			h( 'button', { type: 'button', class: 'btn quiet', disabled: ! state.picks.length || state.busy || undefined, onclick: wider, text: MESSAGES.wider } ),
			h( 'button', { type: 'button', class: 'btn quiet', disabled: ! state.stack.length || state.busy || undefined, onclick: narrower, text: MESSAGES.narrower } ) ) );
		if ( loss ) {
			box.append( loss ); // before what looks wrong on this page: it is about every page the pick reaches
		}
		if ( state.shell ) {
			const say = state.ref === 'stored' ? MESSAGES.shell.stored : MESSAGES.shell.delivered;
			box.append( h( 'div', { class: 'note warning', role: 'note', text: fill( say, { n: state.shell.n.toLocaleString(), live: state.shell.live.toLocaleString(), at: state.storedAt ? fill( MESSAGES.shell.at, { at: state.storedAt } ) : '' } ) } ) );
		}
		const warn = warnings();
		if ( warn.length ) {
			box.append( h( 'div', { class: 'warnbox', role: 'note' }, h( 'b', { text: fill( MESSAGES.warnHead, { part: partName( k ) } ) } ), h( 'ul', {}, warn.map( ( x ) => h( 'li', {},
				h( 'span', { text: x.text } ),
				h( 'span', { class: 'wa' },
					x.spots.length ? h( 'button', { type: 'button', onclick: () => showSpot( x ), text: x.spots.length > 1 ? fill( MESSAGES.showN, { i: ( ( state.shown[ x.key ] || 0 ) % x.spots.length ) + 1, n: x.spots.length } ) : MESSAGES.show } ) : null,
					x.use ? h( 'button', { type: 'button', class: 'use', title: fill( state.ref === 'stored' ? MESSAGES.stored.useTitle : MESSAGES.useDeliveredTitle, { sel: x.use.sel } ), onclick: () => {
						window.clearTimeout( state.editTimer ); // a selector still being typed doesn't come back over it
						state.ownSel = x.use.sel;
						state.carried = [];
						state.custom = true;
						// What it takes replaces the picks, so its own slides aren't marked "unlike your picks".
						state.picks = topOnly( SEL.matchAll( document, x.use.sel ) || [] ).slice( 0, LIMITS.picks );
						state.stack = [];
						recompute();
						render();
					}, text: fill( state.ref === 'stored' ? MESSAGES.stored.use : MESSAGES.useDelivered, { what: x.use.what } ) } ) : null,
					h( 'button', { type: 'button', title: MESSAGES.dismissTitle, onclick: () => {
						state.dismissed.add( x.key );
						render();
					}, text: MESSAGES.dismiss } ) ) ) ) ) ) );
		}
		if ( state.test && state.test.sample && state.test.sample.detail ) {
			box.append( h( 'div', { class: 'muted', text: fill( MESSAGES.sample, { detail: state.test.sample.detail } ) } ) );
		}
		const byPage = pageRows();
		if ( byPage ) {
			box.append( byPage );
		}
		if ( state.test && state.check ) {
			box.append( state.check.busy
				? h( 'div', { class: 'note busy', text: MESSAGES.checking } )
				: h( 'div', { class: 'checks', 'aria-label': MESSAGES.checkHead },
					h( 'div', { class: 'muted', text: MESSAGES.checkHead } ),
					...( state.check.lines || [] ).map( ( l ) => h( 'div', { class: `note ${ l.type || 'info' }` },
						h( 'div', { text: l.text } ),
						( l.examples || [] ).length ? h( 'div', { class: 'ex' }, ...l.examples.map( ( x ) => h( 'span', {}, h( 'a', { href: x.url, target: '_blank', rel: 'noopener', title: x.url, text: x.title || x.url.replace( /^https?:\/\/[^/]+/, '' ) || x.url } ), stockOf( x ) ) ) ) : null ) ) ) );
		}
		const ready = state.map && state.sel && ! state.selError && ( state.matched.length || state.carried.length ) && ! state.busy; // picks made on another page may take nothing on this one // picks can start before the server has answered
		if ( said ) {
			box.append( said );
		}
		box.append( h( 'div', { class: 'row acts' },
			h( 'button', { type: 'button', class: 'btn', disabled: ! ready || undefined, onclick: test, text: MESSAGES.test } ),
			h( 'button', { type: 'button', class: `btn ${ warn.length || lossParts().length ? 'warn' : 'primary' }`, disabled: ! ready || undefined, onclick: save, text: ( lossParts().length ? MESSAGES.loss.saveAnyway : warn.length ? MESSAGES.saveWarn : fill( MESSAGES.save, { part: partName( k ) } ) ) + ( scoped().layout !== undefined ? ` · ${ fill( MESSAGES.layoutShort, { l: state.layout.letter } ) }` : ( state.layout && state.layout.pages >= 2 ? ` · ${ MESSAGES.siteShort }` : '' ) ) } ) ) );
		return box;
	}

	/**
	 * One question with its answers spelled out, one of them chosen: each answer says in a line what it does (owner
	 * 2026-11-16: "What does 'the whole site' refer to and how is it different than 'Layout A only'?"). Choosing an
	 * answer clears the test, which answered for the choice before.
	 */
	function choices( legend, name, chosen, options, onPick ) {
		return h( 'fieldset', { class: 'choices' },
			h( 'legend', { text: legend } ),
			options.map( ( o ) => h( 'label', { class: 'choice' },
				h( 'input', { type: 'radio', name, value: o.value, checked: chosen === o.value || undefined, onchange: () => {
					onPick( o.value );
					state.test = null;
					render();
				} } ),
				h( 'b', { text: o.title } ),
				h( 'span', { class: 'muted', text: o.hint } ) ) ) );
	}

	const samePage = ( url ) => url.replace( /^https?:\/\/(www\.)?/, '' ).replace( /[/?#]+$/, '' ) === `${ location.host.replace( /^www\./, '' ) }${ location.pathname }`.replace( /\/+$/, '' );

	/** The store's stock of a page's products (VendorMaps::with_stock()), or nothing for an address that is no product's. */
	const stockOf = ( x ) => ( x.stock ? h( 'span', { class: `stk ${ x.stock.kind }`, title: fill( MESSAGES.stockOn, { store: BRIDGE.origin.replace( /^https?:\/\/(www\.)?|\/.*$/g, '' ) } ), text: x.stock.word } ) : null );

	/**
	 * The tested pick page by page (VendorMaps::test() rows), the pages that give nothing first, each a link to open:
	 * a count alone ("found on 0 of 28") doesn't say which pages, or what they gave. A pick that gives every product
	 * one page's text names that page instead.
	 */
	function pageRows() {
		const t = state.test || {};
		const rows = t.rows || [];
		if ( ! rows.length ) {
			return null;
		}
		if ( mode() === 'page' ) {
			const page = ( t.targets || [] )[ 0 ];
			return page && t.found ? h( 'div', { class: 'muted', text: fill( MESSAGES.rows.onePage, { of: t.of, page: page.url.replace( /^https?:\/\/(www\.)?/, '' ) } ) } ) : null;
		}
		const missed = rows.filter( ( r ) => ! r.found );
		const open = state.rowsOpen === undefined ? missed.length > 0 : state.rowsOpen;
		return h( 'details', { class: 'pages', open: open || undefined, ontoggle: ( e ) => {
			state.rowsOpen = e.target.open;
		} },
		h( 'summary', { text: fill( missed.length ? MESSAGES.rows.headMissed : MESSAGES.rows.head, { found: rows.length - missed.length, of: rows.length, missed: missed.length } ) } ),
		h( 'ul', {}, [ ...missed, ...rows.filter( ( r ) => r.found ) ].map( ( r ) => h( 'li', { class: r.found ? 'hit' : 'miss' },
			h( 'a', { href: r.url, target: '_blank', rel: 'noopener', title: r.url, text: ( r.title || r.url.replace( /^https?:\/\/[^/]+/, '' ) ) + ( samePage( r.url ) ? ` (${ MESSAGES.rows.here })` : '' ) } ),
			h( 'span', { class: 'muted', text: r.found ? r.read : MESSAGES.rows.nothing } ),
			stockOf( r ) ) ) ) );
	}

	/** Redraws the panel; keepFocus puts focus and the caret back in the selector box. Frames take no clicks while picking. */
	function render( keepFocus ) {
		shieldFrames( state.picking && ! state.browse );
		const active = keepFocus ? root.activeElement : null;
		const caret = active && active.selectionStart;
		const pics = scroller.querySelector( '.lpics' );
		const picsAt = pics ? pics.scrollTop : 0; // choosing one of its pictures draws it again: it stays where it was
		const m = state.map;
		const status = m ? MESSAGES.status[ m.status ] || m.status : '';
		const working = m || ( state.focus && ! state.greeted ); // a row's part shows while the server answers
		const note = state.note.busy
			? h( 'div', { class: `note ${ state.note.type } busy`, role: 'status' }, h( 'span', { class: 'spin', 'aria-hidden': 'true' } ), h( 'span', { text: state.note.text } ) )
			: h( 'div', { class: `note ${ state.note.type }`, role: 'status' }, h( 'span', { text: state.note.text } ),
				( state.note.acts || [] ).length ? h( 'div', { class: 'acts' }, state.note.acts.map( ( a ) => h( 'button', { type: 'button', class: 'btn', disabled: state.busy || undefined, onclick: a.run, text: a.text } ) ) ) : null );
		scroller.replaceChildren(
			h( 'div', { class: 'head' },
				state.focus ? h( 'button', { type: 'button', class: 'icon back', title: MESSAGES.backTitle, 'aria-label': MESSAGES.backTitle, text: MESSAGES.back, onclick: teardown } ) : null,
				h( 'b', {}, `${ MESSAGES.title } `, h( 'span', { class: 'host', text: `· ${ state.host }` } ) ),
				status ? h( 'span', { class: 'badge', text: status } ) : null,
				dockMenu ? dockMenu.button : null,
				state.focus ? null : h( 'button', { type: 'button', class: 'icon', title: MESSAGES.close, 'aria-label': MESSAGES.close, text: '×', onclick: teardown } ) ),
			h( 'div', { class: 'body' },
				note,
				working ? h( 'div', { class: 'parts', role: 'group', 'aria-label': 'Parts' }, ( state.focus ? [ state.part ] : PARTS ).map( partRow ) ) : null,
				working ? workArea() : null,
				working && state.focus && BRIDGE.single && MESSAGES.single[ state.part ] ? h( 'button', { type: 'button', class: 'linkbtn', text: `${ MESSAGES.single[ state.part ] } ›`, onclick: () => BRIDGE.single( state.part ) } ) : null,
				h( 'div', { class: 'foot' }, h( 'span', { class: 'muted', text: m ? thisPage() : '' } ), state.focus ? null : h( 'a', { href: `${ BRIDGE.origin }${ ADMIN_PATH }${ m ? `&wb_site=${ encodeURIComponent( state.host ) }` : '' }`, target: '_blank', rel: 'noopener', text: MESSAGES.openMaps } ) ) ) );
		if ( picsAt ) {
			const now = scroller.querySelector( '.lpics' );
			if ( now ) {
				now.scrollTop = picsAt;
			}
		}
		if ( active && active.classList && active.classList.contains( 'sel' ) ) {
			const again = panel.querySelector( 'input.sel' );
			if ( again ) {
				again.focus();
				if ( typeof caret === 'number' ) {
					again.setSelectionRange( caret, caret );
				}
			}
		}
	}

	const LISTEN = [ [ 'pointerdown', onPointer ], [ 'mousedown', onPointer ], [ 'pointerup', onPointer ], [ 'mouseup', onPointer ], [ 'click', onPointer ], [ 'mousemove', onMove ], [ 'keydown', onKey ] ];
	LISTEN.forEach( ( [ type, fn ] ) => window.addEventListener( type, fn, true ) );

	/** Closes the mapper: stops listening, takes the panel off the page and tells the extension. */
	function teardown() {
		endBrowse(); // closed on this page: nothing goes on to the next
		effectRun++;
		window.clearTimeout( effectTimer );
		shieldFrames( false );
		LISTEN.forEach( ( [ type, fn ] ) => window.removeEventListener( type, fn, true ) );
		undock();
		if ( dockMenu ) {
			dockMenu.stop();
		}
		host.remove();
		delete window.mmptLiveMapper;
		if ( BRIDGE.closed ) {
			BRIDGE.closed();
		}
	}

	window.mmptLiveMapper = {
		close: teardown,
		/** What it is working on: the part's name, and the layout it saves for (-1 and '' for the whole site). */
		on: () => ( { part: partName( state.part ), layout: draftScope(), letter: draftScope() < 0 ? '' : state.layout.letter } ),
		/** Asked again while open: part is the panel row clicked (nothing: Pick a part on this page, the list). */
		show( part ) {
			if ( ! host.isConnected ) {
				document.documentElement.append( host );
			}
			panel.hidden = false;
			state.focus = PARTS.includes( part );
			if ( state.focus ) {
				choose( part );
			}
			if ( state.focus && state.map && ! state.picking ) {
				startPicking();
			}
			render();
		},
	};

	if ( state.focus ) {
		state.note = { text: hint( state.part ), type: 'info' };
	}
	render();
	window.requestAnimationFrame( frame );
	hello();
}() );
