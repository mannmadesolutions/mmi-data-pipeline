/**
 * MannMade extension, Product Data part: pick pictures and videos on the maker's page for one product (owner 2026-11-01: pictures
 * picked on the page go straight to the product). Opened from the panel's "Pick pictures and videos".
 *
 * Hover a picture to outline it; click it to pick it, click again to drop it. Clicks on the page do nothing else
 * while picking, so a gallery link doesn't navigate. The biggest copy the page offers is taken (a zoom link, a
 * data-zoom attribute, the largest srcset entry). The page's YouTube videos are listed to tick. Add to the product
 * sends the picks with the page as drawn; the server queues the pictures for the picture runner and adds the videos the
 * product doesn't have. The picks replace the product's pictures, in the order picked, or are added to them, as the person
 * says (owner 2026-12-16: they "mostly should replace"); replacing, any the product has now can be kept, after the picks.
 *
 * The picker never refuses a click (owner: the person is in charge of picks); a small picture is only labelled.
 *
 * Galleries (owner 2026-11-02: "select all images within a container"): a click on a picture also finds the gallery
 * around it (the nearest box holding two or more pictures); "Pick all N" takes them all, Wider / Narrower step to the
 * next box out or in, and Shift-click picks a picture's whole gallery at once. What the product has (owner: "show which
 * images the current product already has"): on opening, the page's pictures are checked against the product's by the
 * picture merge's own rules (/ext/pictures op check, fingerprints, never Claude) and labelled on the page: Has it,
 * Maybe has it, New, Sharper copy, Vetoed.
 *
 * On a page several products share (protocol 15, owner 2026-12-06) each picture is labelled with whose part of the page holds
 * it ("V8 Pro only", "Both"), and goes at first to those products. One list names every product by its whole title and says
 * which pictures it gets: all of them, or the ones selected (owner 2026-12-16: a switch per product under each picture
 * couldn't be read, eight cut to "Absolute 7 …"): one send gives each
 * product its own pictures. Pictures in a section about people (testimonials, reviews) are labelled and left out of Pick all.
 *
 * Owner's testing (2026-11-02, soundiron's Jewel Bandolero): labels floated over a carousel's hidden slides, logos were
 * offered, Pick all took 100 px thumbnails, and nothing unpicked a gallery. So: only pictures a person can see are
 * labelled, header / footer pictures, logos and icons aren't offered, a shop's thumbnail address is turned into its
 * full-size picture (Shopify, WordPress) and a picture shown twice (slide and thumbnail) counts once, each pick shows
 * its real size, and a gallery's buttons are "Pick the N new" (never the ones the product has or that are vetoed),
 * "Also the N maybe" and "Unpick all N", on the bar and in a chip on the gallery as the pointer moves over it. A maybe
 * in the tray can be settled at once: "Same picture" vetoes it for the product, so the runner never compares it.
 *
 * A layout's pictures (plan §13 S2b): on a page of one of the site's layouts, the gallery can be saved as that
 * layout's Pictures part ("Use this gallery for layout C"), through the live mapper's route (map-select.js makes its
 * selector), so every page built like this one reads its gallery; the panel then says what that writes to the
 * layout's products, with Write.
 *
 * Pop-ups (owner 2026-12-22, ayaicinc.com: a Wix page's Images tab opens its gallery in a lightbox the page doesn't hold until
 * pressed): the page's buttons that open a pop-up of pictures or videos ("Images") are offered on the bar, and pressing one
 * there, or on the page while browsing, opens it; a gallery the pop-up draws is then taken as the gallery in hand, ready
 * for Pick all, and checked against the product's pictures like the rest.
 *
 * Audio demos (owner 2026-11-02: "include SoundCloud links/data"): the page's SoundCloud players and track or set links
 * are listed to tick, like YouTube videos; the server names them by SoundCloud's oEmbed and adds the ones the product
 * doesn't have. Opened from the panel's Videos or Audio demos row, the picker opens on that list.
 */
( function () {
	'use strict';

	if ( window.__mmiExtPicker ) {
		window.__mmiExtPicker.show();
		return;
	}

	const HOST_TAG = 'mmi-product-data-picker';
	const HOLDER = { climb: 4, words: 60 }; // VendorPage::in_video()
	const OTHER_CLIMB = 10; // VendorPage::other_product()
	const OTHER_PRODUCTS = /upsell|cross-?sell|related|recommend|also-?(?:like|bought|viewed)|you-?may|product[-_]?card|similar-?products/i; // VendorPage::OTHER_PRODUCTS
	const PEOPLE = /testimonial|endorse|reviewer|review[-_]?(?:image|photo|avatar|author)|quote[-_]?(?:image|photo|author|avatar)|author[-_]?(?:image|photo|avatar|bio)|team[-_]?member|artist[-_]?(?:image|photo|quote)|customer[-_]?(?:review|story|photo)|user[-_]?(?:review|avatar)/i; // VendorPage::PEOPLE
	const RESCAN_MS = 400; // a page's new players are looked for this long after it changes
	const POPUP = { opener: '[aria-haspopup="dialog"], [aria-haspopup="true"]', words: /image|gallery|galerie|screenshot|picture|photo|video/i, max: 4, label: 40, gallery: 2, ms: 5000 }; // a button that opens a pop-up of pictures or videos; ms: how long after its press what the page draws counts as its
	const KEYS = { browse: 'b' }; // live-mapper.js KEYS.browse
	const LIMITS = { picks: 40, boxes: 60, small: 300, thumbs: 120, side: 60, natural: 200, levels: 10, check: 60, sounds: 40 };
	const YT_ID = /(?:youtube(?:-nocookie)?\.com\/(?:watch\?(?:.*&)?v=|embed\/|shorts\/|v\/)|youtu\.be\/)([A-Za-z0-9_-]{11})(?![A-Za-z0-9_-])/;
	const YT_ATTRS = '[data-video-id], [data-videoid], [data-youtube], [data-youtube-id], [data-yt-id], [data-video-url], [data-video-src]';
	const POSTER = /\/preview_images\/|(?:hq|mq|sd|maxres)default|ytimg\.com|img\.youtube\.com|vimeocdn|vumbnail/i; // VendorPage::IMAGE_SKIP
	const VIDEO_ATTR = /^data-(?:video|youtube|yt-|vimeo)/i; // VendorPage::VIDEO_ATTR
	const VIDEO_ADDR = /youtube(?:-nocookie)?\.com\/|youtu\.be\/|vimeo\.com\/|wistia\.|\.mp4(?:[?#]|$)/i;
	const SC_API = /^https?:\/\/api\.soundcloud\.com\/(tracks|playlists)\/(?:soundcloud:(?:tracks|playlists):)?(\d+)/i; // SoundCloud::API_RE
	const SC_PAGE = /^https?:\/\/(?:www\.|m\.)?soundcloud\.com\/[^/?#]+\/[^?#]+/i; // SoundCloud::PAGE_RE
	const ON_CLOUD = /(?:^|\.)soundcloud\.com$/.test( location.hostname ); // its own search, accounts and playlists
	const SC_PLAYER = /^(?:https?:)?\/\/w\.soundcloud\.com\/player\/?\?/i;
	const SC_OWN = /^\/(?:discover|search|you|pages|charts|upload|settings|messages|notifications|stream|people|tags|popular|logout|signin|getstarted|download|feed|go|pro|stations|jobs|imprint|terms-of-use|community-guidelines)(?:\/|$)|\/(?:followers|following|likes|reposts|comments|recommended|tracks|albums|popular-tracks|sets)\/?$/i; // SoundCloud's own pages, and an account's lists (SoundCloud::LISTS)
	const SC_BLAND = /^(?:\s*|(?:SoundCloud|audio|embedded|media|music)?\s*(?:player|widget|embed|content|frame)?)$/i; // a frame's title that names nothing
	const MEDIA_FILE = /\.(?:mp3|m4a|wav|ogg|oga|aac|flac|opus|mp4|m4v|webm)$/i; // AudioFile::EXT
	const NAME_UP = 5; // boxes up from a player to the heading that names it
	const NAME_MAX = 80; // AudioFile::LABEL_MAX
	const LOGO_RE = /logo|icon|sprite|badge|payment|avatar|flag|favicon/i; // live-mapper.js LOGO_RE
	const CHROME_AREAS = 'header, nav, footer, [role="banner"], [role="navigation"], [role="contentinfo"]';
	const OVERLAY_RE = /cookie|consent|usercentrics|onetrust|didomi|cookiebot|gdpr|\bcmp\b|klaviyo|needsclick|privy|justuno|optinmonster|omnisend|wisepops|newsletter/i; // live-mapper.js OVERLAY_RE
	const MESSAGES = {
		title: 'Pick pictures for %t',
		hint: 'Click pictures on the page to pick them; click again to drop one. The biggest copy the page offers is taken.',
		none: 'Nothing picked yet.',
		picked: '%n picture(s) picked',
		small: '%w px wide',
		videos: 'YouTube videos on this page',
		videosN: 'YouTube videos on this page (%n)%c',
		videosChosen: ' · %n ticked',
		noVideos: 'No YouTube videos found on this page.',
		through: 'Browse',
		throughOn: 'Back to picking',
		throughHelp: 'Your clicks reach the page: open a tab, press a button that opens a video (the video it opens is ticked), or go to another page of this site, where the picker opens again with your picks. B does the same.',
		throughNote: 'Browsing: your clicks reach the page. Go to another page of this site and the picker opens there with your picks; Back to picking (or B) picks here again.',
		carried: '%n picture(s) you picked on %p came with you: pick more here, then send them all at once.',
		opened: 'The page opened %n video(s): ticked below.',
		openers: 'This page shows more in a pop-up:',
		openerHelp: 'Opens it on the page; the pictures it shows are then offered as a gallery here.',
		opening: 'Opening %s…',
		popGallery: 'The pop-up shows %n pictures: pick them all below, or click the ones you want.',
		titleVideos: 'Pick videos and audio demos for %t',
		titleAudio: 'Pick audio demos for %t',
		hintAudio: 'Tick the ones that are this product’s. Listen first if you’re not sure.',
		audioN: 'Audio demos on this page (%n)%c',
		noAudio: 'No SoundCloud player, audio file or video with sound found on this page. Open the tab or section that plays it, or paste its SoundCloud link.',
		soundAsking: 'Asking SoundCloud…',
		soundUnknown: 'SoundCloud gives no name for it',
		soundList: 'Playlist',
		soundTrack: 'Track',
		soundFile: '%s file',
		soundHear: 'Listen ↗',
		soundHas: 'The product has it',
		paste: 'Paste a SoundCloud link, embed code or number',
		pasteGo: 'Find it',
		pasteNone: 'SoundCloud knows nothing by that. Copy the link from its Share button.',
		audioAll: 'Tick all',
		audioNone: 'Untick all',
		send: 'Add to the product',
		sendWhole: 'Replace its pictures',
		sendWholeShared: [ 'Replace the pictures of 1 product', 'Replace the pictures of %n products' ],
		howTitle: 'It has %n pictures now. Your picks',
		howShared: 'Your picks',
		howReplace: 'replace them',
		howAdd: 'are added to them',
		keepOne: 'Keep this picture, after the picked ones',
		dropOne: 'Let this picture come off',
		keeps: 'Kept',
		comesOff: 'Comes off',
		afterwards: 'Afterwards: %n picture(s), the first one picked leading. %o of its %t come off; click one above to keep it. Undo puts them back.',
		pickWhole: 'Pick all %n',
		sending: 'Sending…',
		cancel: 'Cancel',
		remove: 'Drop this picture',
		limit: 'At most %n pictures at a time.',
		overlay: 'That picture is in a sign-up or cookie pop-up: drop it if it isn’t the product’s, and close the pop-up on the page.',
		gallery: 'Its gallery: %n pictures (outlined)%k.',
		galleryKinds: ': %new% new, %have% it has, %maybe% maybe',
		pickAll: 'Pick all %n',
		pickNew: 'Pick the %n new',
		pickMaybe: 'Also the %n maybe',
		unpickAll: 'Unpick all %n',
		forLayout: 'Use this gallery for layout %l (%p pages)',
		forLayoutTitle: 'Every page built like this one reads its pictures from the same gallery; the panel then says what that writes to their products',
		layoutSaving: 'Saving the gallery for layout %l…',
		layoutSaved: 'Saved: layout %l reads its pictures from this gallery, on %f of its %o stored pages. The panel’s Layout %l section says what it writes to their products.',
		layoutTested: 'Checked, nothing saved: the gallery reads pictures on %f of layout %l’s %o stored pages.',
		noSelector: 'This gallery has nothing that names it across pages: pick it with “Pick a part on this page” instead.',
		chip: 'Gallery · %n pictures',
		hasIt: 'The product has this picture already: adding it changes nothing.',
		isVetoed: 'You vetoed this picture for the product: it won’t be added.',
		same: 'Same picture',
		sameTitle: 'It is a picture the product has: keep it off the product (a veto), so the picture runner never compares it',
		sending2: 'Adding: %new% new%maybe%%have%.',
		sendMaybe: ', %n maybe (the picture runner compares it closely)',
		sendHave: ', %n it has already (nothing to add)',
		failed: 'couldn’t load',
		wider: 'Wider',
		narrower: 'Narrower',
		checking: 'Checking which of the page’s pictures the product has…',
		checked: 'On the page: %have% the product has, %maybe% it may have, %new% new%vetoed%.',
		vetoedN: ', %n% vetoed',
		isVideo: 'That’s a video’s thumbnail, so the video is ticked below, not the picture.',
		whichVideo: 'That’s a video’s thumbnail, not a picture. Tick the video below.',
		kinds: { video: 'Video', other: 'Other product', person: 'Person or review', have: 'Has it', maybe: 'Maybe has it', new: 'New', sharper: 'Sharper copy', vetoed: 'Vetoed', duplicate: 'Has it' },
		titleShared: 'Pick pictures for %n products',
		shared: 'This page serves %n products. A picture goes at first to the ones whose part of the page it is in.',
		toAll: 'All %n pictures go to',
		toOne: 'The picture goes to',
		toSome: 'The %n selected pictures go to',
		toSel: 'The selected picture goes to',
		selectHelp: 'To send some pictures to other products, click those pictures first.',
		backToAll: 'Back to all pictures',
		selectAll: 'Select all',
		selectNone: 'Select none',
		gets: '%k of %n pictures',
		select: 'Select this picture, to choose its products',
		toN: '%k of %n products',
		toNone: 'No product',
		sendShared: [ 'Add to 1 product', 'Add to %n products' ],
		only: '%p only',
		both: 'Both',
		all: 'All %n',
		forNone: 'A picture goes to no product: tick one for it, or drop it.',
		wall: 'This is the site’s bot check, not its page, so nothing was sent.',
		reloaded: 'The extension was reloaded. Reload this page, then try again.',
	};
	const COLORS = { hover: '#1d2327', pick: 'var(--mmi-accent)' }; // a box's --c (inside the shadow root, where theme.js's tokens are)
	const THEME = ( window.__mmiExtTheme || {} ).CSS || ''; // the extension's colours (theme.js)
	const CSS = `
		:host { all: initial; }
		* { box-sizing: border-box; }
		.layer { position: fixed; inset: 0; pointer-events: none; z-index: 2147483646; }
		.box { position: fixed; left: 0; top: 0; width: var(--w); height: var(--h); transform: translate(var(--x), var(--y)); border: 3px solid var(--c); border-radius: 2px; }
		.box.hover { border-width: 2px; border-style: dashed; background: rgba(34,113,177,.08); }
		.box.gallery { border-width: 2px; border-style: dashed; }
		.tag { position: fixed; left: 0; top: 0; transform: translate(var(--x), var(--y)); padding: 1px 6px; border-radius: 3px; font: 600 11px/16px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #fff; background: #50575e; white-space: nowrap; }
		.tag.video, .tag.other, .tag.person { background: #1d2327; }
		.work { display: grid; grid-template-columns: minmax(0, 1fr) minmax(320px, 46%); gap: 16px; align-items: start; }
		@media (max-width: 800px) { .work { grid-template-columns: minmax(0, 1fr); } }
		.to { padding: 8px 12px; border: 1px solid #dcdcde; border-radius: 6px; }
		.to .h { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 12px; }
		.to .h b { flex: 1; min-width: 12em; }
		.to label { display: flex; align-items: flex-start; gap: 8px; padding: 5px 0; border-top: 1px solid #f0f0f1; cursor: pointer; }
		.to input { flex: none; margin: 3px 0 0; accent-color: var(--mmi-accent); }
		.to label span { flex: 1; min-width: 0; overflow-wrap: anywhere; }
		.to label i { flex: none; color: #50575e; font-style: normal; font-size: 12px; white-space: nowrap; }
		.lk { padding: 0; border: 0; background: none; color: var(--mmi-accent); font: inherit; text-decoration: underline; cursor: pointer; }
		.lk:focus-visible, .pick .im:focus-visible, .to input:focus-visible { outline: 2px solid var(--mmi-accent); outline-offset: 2px; }
		.pick .im { display: block; width: 100%; padding: 0; border: 0; border-radius: 3px; background: none; cursor: pointer; }
		.pick .im[aria-pressed="true"] { box-shadow: 0 0 0 3px var(--mmi-accent); }
		.pick.none img { border-color: #d63638; } .tag.have, .tag.duplicate { background: #646970; } .tag.maybe { background: #996800; } .tag.new, .tag.sharper { background: var(--mmi-accent); } .tag.vetoed { background: #d63638; }
		.ba { display: grid; gap: 8px; }
		.how { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
		.how .sw { display: inline-flex; border: 1px solid #8c8f94; border-radius: 4px; overflow: hidden; }
		.how .sw button { min-height: 28px; padding: 0 12px; border: 0; background: #fff; color: #1d2327; font: inherit; cursor: pointer; }
		.how .sw button + button { border-left: 1px solid #8c8f94; }
		.how .sw button[aria-pressed="true"] { background: var(--mmi-accent); color: #fff; }
		.pick.off img { opacity: .45; }
		.pick .k { display: block; font-size: 11px; text-align: center; color: #50575e; }
		.gal { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
		.chip { position: fixed; left: 0; top: 0; transform: translate(var(--x), var(--y)); display: flex; align-items: center; gap: 6px; padding: 4px 6px 4px 10px; pointer-events: auto; z-index: 2147483647; background: #1d2327; color: #fff; border-radius: 16px; box-shadow: 0 4px 14px rgba(0,0,0,.3); font: 600 12px/1 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; white-space: nowrap; }
		.chip button { min-height: 24px; padding: 0 10px; border: 0; border-radius: 12px; background: #fff; color: #1d2327; font: inherit; cursor: pointer; }
		.chip button.pr { background: var(--mmi-accent); color: #fff; }
		.pick .same { display: block; width: 100%; margin-top: 2px; min-height: 20px; padding: 0; border: 1px solid #996800; border-radius: 3px; background: #fff; color: #996800; font-size: 11px; cursor: pointer; }
		.box[hidden], [hidden] { display: none !important; }
		.bar { position: fixed; left: 12px; right: 12px; bottom: 12px; max-height: 46vh; display: flex; flex-direction: column; gap: 8px; padding: 12px 14px; pointer-events: auto; z-index: 2147483647; background: #fff; color: #1d2327; border: 1px solid #c3c4c7; border-radius: 8px; box-shadow: 0 8px 28px rgba(0,0,0,.22); font: 13px/1.45 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
		.top { display: flex; align-items: center; gap: 10px; }
		.top b { flex: 1; font-size: 14px; overflow-wrap: anywhere; }
		.hint { color: #50575e; font-size: 12px; }
		.scroll { overflow-y: auto; display: grid; gap: 8px; }
		.picks { display: flex; flex-wrap: wrap; gap: 6px; }
		.pick { position: relative; width: 76px; }
		.pick img { width: 76px; height: 76px; object-fit: contain; background: #fff; border: 1px solid #dcdcde; border-radius: 3px; display: block; }
		.pick .x { position: absolute; top: 2px; right: 2px; width: 20px; height: 20px; border: 0; border-radius: 50%; background: rgba(29,35,39,.8); color: #fff; font-size: 13px; line-height: 20px; cursor: pointer; padding: 0; }
		.pick .w { display: block; font-size: 11px; color: #996800; text-align: center; }
		summary { cursor: pointer; font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; color: #50575e; }
		details .vids { margin-top: 8px; }
		h3 { margin: 4px 0 0; font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; color: #50575e; }
		.vids { display: flex; flex-wrap: wrap; gap: 8px; }
		.vid { display: flex; align-items: center; gap: 6px; padding: 4px 8px 4px 4px; border: 1px solid #dcdcde; border-radius: 4px; cursor: pointer; font-size: 12px; }
		.vid img { width: 64px; height: 36px; object-fit: cover; border-radius: 2px; }
		.muted { color: #646970; font-size: 12px; }
		.snds { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(320px, 100%), 1fr)); }
		.vid.snd { align-items: flex-start; padding: 6px 8px; }
		.snd input { margin-top: 2px; }
		.snd .w { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
		.snd .nm { font-weight: 600; overflow-wrap: anywhere; }
		.paste { display: flex; gap: 8px; margin: 8px 0; max-width: 640px; }
		.paste input { flex: 1; min-width: 0; padding: 5px 8px; border: 1px solid #8c8f94; border-radius: 4px; font: inherit; }
		.n { padding: 6px 9px; border-left: 4px solid #dba617; background: #fcf9e8; font-size: 12.5px; }
		.acts { display: flex; gap: 8px; }
		button.b { min-height: 30px; padding: 0 12px; border: 1px solid var(--mmi-accent); border-radius: 4px; background: #fff; color: var(--mmi-accent); font: inherit; font-weight: 500; cursor: pointer; }
		button.b.on { background: var(--mmi-accent); color: #fff; }
		.scroll > button.b { justify-self: start; }
		button.b.pr { background: var(--mmi-accent); color: #fff; }
		button.b:disabled { opacity: .6; cursor: default; }
		button:focus-visible, input:focus-visible { outline: 2px solid var(--mmi-accent); outline-offset: 1px; }
	`;

	const pickFor = window.__mmiExtPickFor || {};
	const state = { picks: [], hover: null, videos: [], chosen: new Set(), note: '', sending: false, galleries: [], gi: 0, kinds: new Map(), tags: [], summary: '', videosOpen: false, through: false, hoverGal: null, layout: null, saving: false, audio: [], heard: new Set(), merged: new Set(), audioOpen: false, asking: 0, soundNote: '', pasted: '', owners: new Map(), products: [], sel: new Set(), now: [], how: pickFor.how === 'add' ? 'add' : 'replace', keep: new Set() }; // now: the product's pictures; keep: those that stay when the picks replace them

	/**
	 * A picture worth offering: drawn at a usable size, or large behind a thumbnail (a big file, or a shop's thumbnail
	 * address whose full-size copy is known: owner 2026-12-19, a shop's 55 px gallery strip went uncounted), not in the
	 * site's header, menus or footer or a sign-up or cookie pop-up, not a logo, icon or drawing (svg); never one of ours.
	 */
	const offered = ( img ) => {
		const r = img.getBoundingClientRect();
		const src = img.currentSrc || img.src || '';
		return ( r.width >= LIMITS.side || r.height >= LIMITS.side || img.naturalWidth >= LIMITS.natural || ( src !== '' && window.mmptMapSelect.fullSize( src ) !== src ) )
			&& ! img.closest( CHROME_AREAS ) && ! /\.svg(?:[?#]|$)/i.test( src )
			&& ! LOGO_RE.test( `${ src } ${ img.alt || '' } ${ typeof img.className === 'string' ? img.className : '' }` )
			&& ! ( typeof host !== 'undefined' && host.contains( img ) ) && ! inOverlay( img );
	};

	/**
	 * A click-to-play video's picture (owner 2026-11-06: not a product picture): its poster's address, or an element around
	 * it, alone with it, that plays one. { id }: the YouTube video, when the page says which. null: an ordinary picture.
	 */
	function videoThumb( img ) {
		const src = img.currentSrc || img.src || '';
		const named = /\/vi(?:_webp)?\/([A-Za-z0-9_-]{11})\//.exec( src );
		let id = named ? named[ 1 ] : '';
		let plays = POSTER.test( src );
		let up = img.parentElement;
		for ( let i = 0; i < HOLDER.climb && up; i++, up = up.parentElement ) {
			if ( up.querySelectorAll( 'img' ).length > 1 || up.textContent.trim().length > HOLDER.words ) {
				break;
			}
			Array.from( up.attributes ).forEach( ( a ) => {
				const addr = [ 'href', 'data-href', 'data-src', 'data-url' ].includes( a.name ) && VIDEO_ADDR.test( a.value );
				if ( addr || ( a.value && VIDEO_ATTR.test( a.name ) ) || ( a.name === 'data-media-type' && /video/i.test( a.value ) ) ) {
					plays = true;
					const m = YT_ID.exec( a.value );
					id = id || ( m ? m[ 1 ] : /^[A-Za-z0-9_-]{11}$/.test( a.value ) ? a.value : '' );
				}
			} );
		}
		return plays ? { id } : null;
	}

	/** This picture stands for another product (VendorPage::other_product()): labelled and left out of Pick all, and still a person's to click. */
	function otherProduct( img ) {
		const trimmed = ( p ) => p.replace( /\/+$/, '' );
		const last = ( p ) => p.split( '/' ).pop();
		const here = trimmed( location.pathname );
		let up = img.parentElement;
		for ( let i = 0; i < OTHER_CLIMB && up && ! /^(BODY|HTML|MAIN)$/.test( up.nodeName ); i++, up = up.parentElement ) {
			if ( OTHER_PRODUCTS.test( `${ typeof up.className === 'string' ? up.className : '' } ${ up.id }` ) ) {
				return true;
			}
			const href = up.nodeName === 'A' ? ( up.getAttribute( 'href' ) || '' ).trim() : '';
			if ( ! href || href[ 0 ] === '#' || /\.(?:jpe?g|png|webp|gif|avif)(?:[?#]|$)|^(?:mailto|tel|javascript):/i.test( href ) ) {
				continue;
			}
			let to = null;
			try {
				to = new URL( href, location.href );
			} catch ( e ) {
				continue;
			}
			const path = trimmed( to.pathname );
			if ( path && to.hostname.replace( /^www\./, '' ) === location.hostname.replace( /^www\./, '' ) && last( path ) !== last( here ) && ! `${ here }/`.startsWith( `${ path }/` ) && ! `${ path }/`.startsWith( `${ here }/` ) ) {
				return true;
			}
		}
		return false;
	}

	/** This picture is in a section about people (VendorPage::PEOPLE): a portrait or a review's logo, labelled and left out of Pick all. */
	function aboutPeople( img ) {
		let up = img.parentElement;
		for ( let i = 0; i < OTHER_CLIMB && up && ! /^(BODY|HTML|MAIN)$/.test( up.nodeName ); i++, up = up.parentElement ) {
			if ( PEOPLE.test( `${ typeof up.className === 'string' ? up.className : '' } ${ up.id }` ) ) {
				return true;
			}
		}
		return false;
	}

	/* ── A page several products share (protocol 15) ───────────────────── */

	/** Several products read this page: each pick says which of them it goes to. */
	const shared = () => state.products.length >= 2;
	const nameOf = ( id ) => ( state.products.find( ( x ) => x.id === id ) || {} ).name || `#${ id }`;

	/** Who reads this picture, as its tag says it: "V8 Pro only", "Both", "All 3" ('' when no one's part holds it). */
	function ownersSaid( src ) {
		const ids = state.owners.get( src );
		if ( ! shared() || ! ids || ! ids.length ) {
			return '';
		}
		if ( ids.length === state.products.length ) {
			return ids.length === 2 ? MESSAGES.both : MESSAGES.all.replace( '%n', ids.length );
		}
		return MESSAGES.only.replace( '%p', ids.map( nameOf ).join( ' + ' ) );
	}

	/** Where a pick goes until a person says otherwise: the products whose part of the page holds it, else the product in hand. */
	function defaultFor( src ) {
		const ids = state.owners.get( src );
		return new Set( shared() && ids && ids.length ? ids : [ pickFor.product || 0 ] );
	}

	/** A new pick of this picture, measured at full size. */
	function pickOf( img, src, key ) {
		const p = { img, src, key, w: 0, for: defaultFor( src ), touched: false };
		state.picks.push( p );
		measure( p );
		return p;
	}

	/** The pictures in a box, one per picture (a slide and its thumbnail are one): [{ img, src, key }]. */
	function picturesIn( box ) {
		const out = new Map();
		Array.from( box.querySelectorAll( 'img' ) ).filter( ( img ) => offered( img ) && ! videoThumb( img ) && ! otherProduct( img ) && ! aboutPeople( img ) ).forEach( ( img ) => {
			const src = bestSrc( img );
			const key = keyOf( src );
			if ( src && ( ! out.has( key ) || ( ! shown( out.get( key ).img ) && shown( img ) ) ) ) {
				out.set( key, { img, src, key } );
			}
		} );
		return [ ...out.values() ];
	}

	const galleryMemo = new WeakMap(); // img → its galleries, worked out once
	/** The boxes around a picture that hold more pictures, nearest first: its gallery, then wider ones. */
	function galleriesOf( img ) {
		if ( galleryMemo.has( img ) ) {
			return galleryMemo.get( img );
		}
		const out = [];
		let n = 1;
		for ( let e = img.parentElement, i = 0; e && e !== document.body && e !== document.documentElement && i < LIMITS.levels; e = e.parentElement, i++ ) {
			const items = picturesIn( e );
			if ( items.length > n ) {
				out.push( { el: e, items } );
				n = items.length;
			}
		}
		galleryMemo.set( img, out );
		return out;
	}

	let seen = new WeakMap(); // img → shown(), cleared by frame() a few times a second
	let seenAt = 0;
	/**
	 * Shown to a person: in the window, visible, and not clipped away by a box that hides its overflow (a carousel's
	 * other slides sit beside it, hidden). Measured a few times a second, not on every frame.
	 */
	function shown( img ) {
		if ( seen.has( img ) ) {
			return seen.get( img );
		}
		const r = img.getBoundingClientRect();
		let ok = r.width > 2 && r.height > 2 && r.bottom > 0 && r.top < window.innerHeight && r.right > 0 && r.left < window.innerWidth
			&& ( ! img.checkVisibility || img.checkVisibility( { checkOpacity: true, checkVisibilityCSS: true } ) );
		for ( let e = img.parentElement; ok && e && e !== document.body; e = e.parentElement ) {
			const cs = window.getComputedStyle( e );
			if ( cs.overflowX !== 'visible' || cs.overflowY !== 'visible' ) {
				const c = e.getBoundingClientRect();
				ok = r.right > c.left + 1 && r.left < c.right - 1 && r.bottom > c.top + 1 && r.top < c.bottom - 1;
			}
		}
		seen.set( img, ok );
		return ok;
	}

	/** What the check said of a picture: new (also unchecked), have, maybe, sharper, vetoed, other (a choice bundle's card). */
	const kindOf = ( src ) => {
		const k = state.kinds.get( src ) || 'new';
		return k === 'duplicate' ? 'have' : k;
	};
	const picked = ( key ) => state.picks.some( ( p ) => p.key === key );

	/** A gallery's pictures by what the product has of them. */
	function sortOut( items ) {
		const by = { new: [], have: [], maybe: [], vetoed: [], other: [] }; // other: never in "Pick the N new"; still a person's to click
		items.forEach( ( it ) => {
			const k = kindOf( it.src );
			( by[ k === 'sharper' ? 'new' : k ] || by.new ).push( it );
		} );
		return by;
	}

	/** Unpick these pictures. */
	function unpickAll( items ) {
		const keys = new Set( items.map( ( it ) => it.key ) );
		state.picks = state.picks.filter( ( p ) => ! keys.has( p.key ) );
	}

	/**
	 * A pick's real size: its full-size copy loaded once (the thumbnail on the page says nothing of it). A guessed full-size
	 * address that doesn't load gives way to the biggest copy the page itself names, so a pick is never lost to a guess.
	 */
	function measure( p ) {
		const im = new Image();
		im.referrerPolicy = 'no-referrer';
		im.onload = () => {
			p.w = im.naturalWidth;
			p.h = im.naturalHeight;
			render();
		};
		im.onerror = () => {
			const offer = SEL.bestOffered( p.img );
			if ( offer && offer !== p.src ) {
				p.src = offer;
				im.src = offer;
				return;
			}
			p.failed = true;
			render();
		};
		im.src = p.src;
	}

	/** A fixed box over the page that names itself as a sign-up or cookie pop-up holds this picture. */
	function inOverlay( img ) {
		for ( let e = img.parentElement; e && e !== document.body; e = e.parentElement ) {
			if ( OVERLAY_RE.test( `${ e.id || '' } ${ typeof e.className === 'string' ? e.className : '' }` ) && window.getComputedStyle( e ).position === 'fixed' ) {
				return true;
			}
		}
		return false;
	}

	/** Pick these pictures (the ones not picked yet), up to the limit. */
	function pickAll( items ) {
		for ( const it of items ) {
			if ( state.picks.length >= LIMITS.picks ) {
				state.note = MESSAGES.limit.replace( '%n', LIMITS.picks );
				break;
			}
			if ( ! picked( it.key ) ) {
				pickOf( it.img, it.src, it.key );
			}
		}
	}

	/* ── Which copy of a picture to take ───────────────────────────────── */

	// A picture's full-size address and copy: map-select.js, one set of rules with the mapper and the server (Enrichment::full_size()).
	const SEL = window.mmptMapSelect;
	const { bestSrc, keyOf } = SEL;

	/**
	 * The picture under the pointer, even when a gallery lays a link or a see-through backdrop over it: a picture anywhere
	 * in the stack first, else a box holding just one.
	 */
	function pictureAt( x, y ) {
		const stack = document.elementsFromPoint( x, y ).filter( ( e ) => e !== host && ! host.contains( e ) ).slice( 0, 12 );
		const img = stack.find( ( e ) => e.nodeName === 'IMG' );
		if ( img ) {
			return img;
		}
		for ( const e of stack ) {
			const inner = e.querySelectorAll ? e.querySelectorAll( 'img' ) : [];
			if ( inner.length === 1 ) {
				return inner[ 0 ];
			}
		}
		return null;
	}

	/** An embed's address: src, or the lazy-loading copy a page keeps until it scrolls into view (soundiron). */
	const embedSrc = ( e ) => e.getAttribute( 'src' ) || e.getAttribute( 'data-src' ) || e.getAttribute( 'data-lazy-src' ) || '';

	/** The page's YouTube videos: embeds, links and the ids players keep in data attributes. */
	function videosOnPage() {
		const ids = new Set();
		document.querySelectorAll( 'iframe[src], iframe[data-src], iframe[data-lazy-src], a[href]' ).forEach( ( e ) => {
			const m = YT_ID.exec( e.nodeName === 'A' ? e.getAttribute( 'href' ) || '' : embedSrc( e ) );
			if ( m ) {
				ids.add( m[ 1 ] );
			}
		} );
		document.querySelectorAll( YT_ATTRS ).forEach( ( e ) => {
			Array.from( e.attributes ).forEach( ( a ) => {
				const m = YT_ID.exec( a.value );
				if ( /^data-(video-?(id|url|src)|youtube(-id)?|yt-id)$/i.test( a.name ) && ( m || /^[A-Za-z0-9_-]{11}$/.test( a.value ) ) ) {
					ids.add( m ? m[ 1 ] : a.value );
				}
			} );
		} );
		return Array.from( ids );
	}

	/** What the page calls a player: the heading of the box that holds it alone, else its file's name. */
	function playerName( e, url ) {
		for ( let box = e.parentElement, i = 0; box && box !== document.body && i < NAME_UP && box.querySelectorAll( 'audio, video' ).length === 1; box = box.parentElement, i++ ) {
			const head = box.querySelector( 'h1, h2, h3, h4, h5, h6, figcaption' );
			const words = head ? head.textContent.replace( /\s+/g, ' ' ).trim() : '';
			if ( words && words.length <= NAME_MAX ) {
				return words;
			}
		}
		const file = decodeURIComponent( new URL( url ).pathname.split( '/' ).pop() ).replace( MEDIA_FILE, '' ).replace( /[-_\s]+/g, ' ' ).trim();
		return ( file.charAt( 0 ).toUpperCase() + file.slice( 1 ) ).slice( 0, NAME_MAX );
	}

	/** The page's own audio: audio players and files, and videos that play with sound (a muted one is the page's film). address → name */
	function filesOnPage( out ) {
		const take = ( e, src ) => {
			try {
				const u = new URL( src, location.href );
				u.hash = '';
				if ( u.protocol === 'https:' && MEDIA_FILE.test( u.pathname ) && ! out.has( u.href ) ) {
					out.set( u.href, playerName( e, u.href ) );
				}
			} catch ( err ) {}
		};
		document.querySelectorAll( 'audio, video:not([muted])' ).forEach( ( e ) => {
			const src = e.getAttribute( 'src' ) || ( [ ...e.querySelectorAll( 'source[src]' ) ].find( ( s ) => MEDIA_FILE.test( new URL( s.src ).pathname ) ) || {} ).src || e.currentSrc;
			src && ! e.closest( CHROME_AREAS ) && take( e, src );
		} );
		document.querySelectorAll( 'a[href]' ).forEach( ( a ) => /\.(?:mp3|m4a|wav|ogg|oga|aac|flac|opus)$/i.test( a.pathname || '' ) && ! a.closest( CHROME_AREAS ) && take( a, a.href ) );
	}

	/** A SoundCloud address in one form, as the server keeps it (SoundCloud::url()): a player's number with its private link's code, or a track's or set's page; '' for anything else. */
	function soundUrl( raw ) {
		try {
			let u = new URL( raw, location.href );
			let secret = u.searchParams.get( 'secret_token' );
			if ( SC_PLAYER.test( u.href ) ) {
				u = new URL( u.searchParams.get( 'url' ) || '' );
				secret = u.searchParams.get( 'secret_token' ) || secret;
			}
			const m = SC_API.exec( u.href.replace( /%3A/gi, ':' ) );
			if ( m ) {
				return `https://api.soundcloud.com/${ m[ 1 ].toLowerCase() }/${ m[ 2 ] }${ secret ? `?secret_token=${ encodeURIComponent( secret ) }` : '' }`;
			}
			const page = `${ u.origin }${ u.pathname.replace( /\/$/, '' ) }`;
			return SC_PAGE.test( page ) && ! SC_OWN.test( u.pathname ) ? page.replace( /^http:/, 'https:' ) : '';
		} catch ( err ) {
			return '';
		}
	}

	/**
	 * The page's audio demos, one each: SoundCloud's players however the page holds them (a number or a page address; waiting to
	 * be scrolled to; in another service's frame; in the page's code until a tab is opened), links to a track or set, on
	 * soundcloud.com the track or set the page is, and the page's own files. deep: read the page's code too (once, on opening).
	 */
	function audioOnPage( deep ) {
		const out = new Map(); // address → what it is
		const take = ( raw, name ) => {
			const u = soundUrl( raw );
			u && ( out.has( u ) || out.set( u, name || '' ) );
		};
		const there = ON_CLOUD;
		there && take( location.href, document.title.replace( /^(?:Stream|Listen to)\s+|\s+\|.*$/g, '' ) );
		document.querySelectorAll( 'iframe, [data-src*="soundcloud"], [data-url*="soundcloud"]' ).forEach( ( e ) => {
			[ 'src', ...Array.from( e.attributes, ( x ) => x.name ).filter( ( x ) => x.startsWith( 'data-' ) ) ].forEach( ( attr ) => {
				const v = e.getAttribute( attr ) || '';
				if ( /soundcloud/i.test( v ) ) {
					const inner = SC_PLAYER.test( v ) ? v : new URLSearchParams( v.split( '?' )[ 1 ] || '' ).get( 'src' ); // Embedly's frame names the player in its src
					take( inner && SC_PLAYER.test( inner ) ? inner : v, SC_BLAND.test( e.getAttribute( 'title' ) || '' ) ? '' : e.getAttribute( 'title' ) );
				}
			} );
		} );
		if ( deep && ! there ) {
			const code = document.documentElement.innerHTML.replace( /\\\//g, '/' ).replace( /\\u0026|&amp;/g, '&' );
			( code.match( /https?:\/\/w\.soundcloud\.com\/player\/?\?[^"'\s<>\\]+/gi ) || [] ).forEach( ( x ) => take( x, '' ) );
		}
		document.querySelectorAll( 'a[href*="soundcloud.com/"]' + ( there ? ', a[href^="/"]' : '' ) ).forEach( ( a ) => {
			if ( ! a.closest( CHROME_AREAS ) && ( ! there || a.textContent.trim() ) ) {
				take( a.href, there ? a.textContent.replace( /\s+/g, ' ' ).trim().slice( 0, NAME_MAX ) : '' );
			}
		} );
		const sounds = [ ...out ].slice( 0, LIMITS.sounds ).map( ( [ url, name ] ) => ( { url, name: name || new URL( url ).pathname.slice( 1 ), cloud: true, asked: false } ) );
		const files = new Map();
		filesOnPage( files );
		return [ ...sounds, ...[ ...files ].map( ( [ url, name ] ) => ( { url, name } ) ) ];
	}

	/**
	 * Asks the store what SoundCloud calls each demo and whether the product has it, a few at a time, and redraws as answers
	 * come. A player's number and its page address are one demo: the first stays. pasted: text a person pasted, whose
	 * demo joins the list ticked.
	 */
	async function nameSounds( pasted ) {
		let asks = pasted ? [ pasted ] : state.audio.filter( ( a ) => a.cloud && ! a.asked ).map( ( a ) => a.url );
		if ( ! asks.length || ! pickFor.product ) {
			return;
		}
		state.asking++;
		state.audio.forEach( ( a ) => asks.includes( a.url ) && ( a.asked = true ) );
		render();
		let got = 0;
		while ( asks.length ) {
			const res = await chrome.runtime.sendMessage( { type: 'pictures', op: 'audio', url: location.href, product: pickFor.product, audio: asks } ).catch( () => null );
			if ( ! res || ! res.ok || ! Array.isArray( res.data.sounds ) ) {
				state.soundNote = ( res && res.data && res.data.message ) || MESSAGES.reloaded;
				break;
			}
			const alone = res.data.sounds.filter( ( x ) => x.known ).length === 1; // a number can be a playlist's and a track's: the person says which
			res.data.sounds.forEach( ( x ) => {
				const same = state.audio.find( ( a ) => a.key && a.key === x.key );
				let row = state.audio.find( ( a ) => a.url === x.url );
				if ( ! x.known && ( pasted || ON_CLOUD ) ) { // a number is looked up as a playlist and as a track, and SoundCloud's pages link more than demos: only what exists is offered
					state.audio = state.audio.filter( ( a ) => a !== row );
					state.heard.delete( x.url );
					state.merged.add( x.url );
					return;
				}
				got++;
				if ( same && same !== row ) {
					state.audio = state.audio.filter( ( a ) => a !== row );
					state.merged.add( x.url );
					state.heard.delete( x.url );
					row = same;
				} else if ( ! row ) {
					row = { url: x.url, name: '', cloud: true, asked: true };
					state.audio.unshift( row );
				}
				Object.assign( row, { key: x.key, name: x.title || row.name, by: x.by, list: x.list, known: x.known, has: x.has } );
				pasted && ! x.has && alone && state.heard.add( row.url );
				x.has && state.heard.delete( row.url );
			} );
			asks = ( res.data.left || [] ).filter( ( x ) => res.data.sounds.length && typeof x === 'string' );
			render();
		}
		state.asking--;
		if ( pasted ) {
			state.soundNote = got ? '' : state.soundNote || MESSAGES.pasteNone;
			state.pasted = got ? '' : pasted;
		} else if ( pickFor.part === 'audio' && ! state.heard.size && state.audio.length === 1 && state.audio[ 0 ].known && ! state.audio[ 0 ].has ) {
			state.heard.add( state.audio[ 0 ].url ); // the page has one, and the person came for it
		}
		render();
	}

	/** What a demo is, under its name: whose playlist or track, or which file, and a link to hear it first. */
	function soundLine( a ) {
		const line = el( 'span', 'muted' );
		const what = a.cloud
			? ( a.asked && a.known === undefined ? MESSAGES.soundAsking : a.known === false ? MESSAGES.soundUnknown : [ a.list ? MESSAGES.soundList : MESSAGES.soundTrack, a.by ].filter( Boolean ).join( ' · ' ) )
			: MESSAGES.soundFile.replace( '%s', ( MEDIA_FILE.exec( new URL( a.url ).pathname ) || [ '' ] )[ 0 ].slice( 1 ).toUpperCase() );
		line.append( document.createTextNode( `${ what } · ` ) );
		const hear = el( 'a', 'lk', MESSAGES.soundHear );
		hear.href = a.cloud ? `https://w.soundcloud.com/player/?url=${ encodeURIComponent( a.url ) }` : a.url;
		hear.target = '_blank';
		hear.rel = 'noopener noreferrer';
		line.append( hear );
		if ( a.has ) {
			line.append( document.createTextNode( ' · ' ), el( 'b', '', MESSAGES.soundHas ) );
		}
		return line;
	}

	/** The box a SoundCloud link, embed code or player number is pasted in. */
	function pasteBox() {
		const form = el( 'form', 'paste' );
		const box = el( 'input' );
		box.type = 'text';
		box.id = 'sound-paste';
		box.placeholder = MESSAGES.paste;
		box.setAttribute( 'aria-label', MESSAGES.paste );
		box.value = state.pasted;
		box.addEventListener( 'input', () => {
			state.pasted = box.value;
		} );
		const go = el( 'button', 'b', MESSAGES.pasteGo );
		go.type = 'submit';
		go.disabled = state.asking > 0;
		form.addEventListener( 'submit', ( e ) => {
			e.preventDefault();
			const said = box.value.trim();
			if ( said && ! state.asking ) {
				state.soundNote = '';
				nameSounds( said );
			}
		} );
		form.append( box, go );
		return form;
	}

	/* ── Drawing ───────────────────────────────────────────────────────── */

	const host = document.createElement( HOST_TAG );
	host.setAttribute( 'style', 'all: initial;' );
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
	const layer = el( 'div', 'layer' );
	const chip = el( 'div', 'chip' );
	chip.hidden = true;
	const bar = el( 'div', 'bar' );
	bar.setAttribute( 'role', 'dialog' );
	bar.setAttribute( 'aria-label', MESSAGES.title.replace( '%t', pickFor.title || '' ) );
	root.append( el( 'style', '', THEME + CSS ), layer, chip, bar );
	document.documentElement.appendChild( host );

	const pool = [];
	const tags = [];
	/**
	 * Each animation frame: outlines the picks, the hovered picture and the galleries, labels checked pictures with what
	 * the store said, and keeps the gallery chip in place, until the picker is closed.
	 */
	function frame() {
		if ( ! host.isConnected ) {
			return;
		}
		if ( performance.now() - seenAt > 300 ) { // shown() measured again: the page scrolls, carousels move
			seen = new WeakMap();
			seenAt = performance.now();
		}
		const list = state.picks.filter( ( p ) => p.img && shown( p.img ) ).map( ( p ) => [ p.img, 'box', COLORS.pick ] );
		if ( state.hover && ! state.picks.some( ( p ) => p.img === state.hover ) ) {
			list.push( [ state.hover, 'box hover', COLORS.hover ] );
		}
		const gal = state.galleries[ state.gi ];
		if ( gal ) {
			list.push( [ gal.el, 'box gallery', COLORS.pick ] );
		}
		if ( state.hoverGal && state.hoverGal !== gal ) {
			list.push( [ state.hoverGal.el, 'box gallery', COLORS.hover ] );
		}
		placeChip();
		while ( tags.length < Math.min( state.tags.length, LIMITS.check ) ) {
			const t = el( 'div', 'tag' );
			tags.push( t );
			layer.append( t );
		}
		tags.forEach( ( t, i ) => {
			const item = state.tags[ i ];
			const r = item && item[ 0 ].isConnected && shown( item[ 0 ] ) ? item[ 0 ].getBoundingClientRect() : null;
			if ( ! r ) {
				t.hidden = true;
				return;
			}
			t.hidden = false;
			t.className = `tag ${ item[ 1 ] }`;
			t.textContent = ( MESSAGES.kinds[ item[ 1 ] ] || item[ 1 ] ) + ( item[ 3 ] ? ` · ${ item[ 3 ] }` : '' );
			t.style.setProperty( '--x', `${ r.left + 3 }px` );
			t.style.setProperty( '--y', `${ r.top + 3 }px` );
		} );
		while ( pool.length < Math.min( list.length, LIMITS.boxes ) ) {
			const b = el( 'div', 'box' );
			pool.push( b );
			layer.append( b );
		}
		pool.forEach( ( b, i ) => {
			const item = list[ i ];
			const r = item && item[ 0 ].isConnected ? item[ 0 ].getBoundingClientRect() : null;
			if ( ! r || ( ! r.width && ! r.height ) ) {
				b.hidden = true;
				return;
			}
			b.hidden = false;
			b.className = item[ 1 ];
			b.style.setProperty( '--x', `${ r.left }px` );
			b.style.setProperty( '--y', `${ r.top }px` );
			b.style.setProperty( '--w', `${ r.width }px` );
			b.style.setProperty( '--h', `${ r.height }px` );
			b.style.setProperty( '--c', item[ 2 ] );
		} );
		window.requestAnimationFrame( frame );
	}

	/** The picks take the place of what the product has: every one of them, less what is kept. */
	const whole = () => state.how === 'replace' && ( state.now.length > 0 || shared() );

	/** What the picks do to the product's pictures, and, replacing them, those it has: each kept or coming off. */
	function beforeAndAfter() {
		const box = el( 'div', 'ba' );
		const line = el( 'div', 'how' );
		const sw = el( 'span', 'sw' );
		sw.setAttribute( 'role', 'group' );
		[ [ 'replace', MESSAGES.howReplace ], [ 'add', MESSAGES.howAdd ] ].forEach( ( [ how, text ] ) => {
			const b = el( 'button', '', text );
			b.type = 'button';
			b.id = `how-${ how }`;
			b.setAttribute( 'aria-pressed', String( state.how === how ) );
			b.addEventListener( 'click', () => {
				state.how = how;
				render( b.id );
				renderChip();
			} );
			sw.append( b );
		} );
		line.append( el( 'span', '', shared() ? MESSAGES.howShared : MESSAGES.howTitle.replace( '%n', state.now.length ) ), sw );
		box.append( line );
		if ( shared() || state.how !== 'replace' ) {
			return box;
		}
		const row = el( 'div', 'picks' );
		state.now.forEach( ( x, i ) => {
			const kept = state.keep.has( x.t );
			const d = el( 'div', kept ? 'pick' : 'pick off' );
			const b = el( 'button', 'im' );
			b.type = 'button';
			b.id = `now-${ i }`;
			b.title = kept ? MESSAGES.dropOne : MESSAGES.keepOne;
			b.setAttribute( 'aria-label', b.title );
			b.setAttribute( 'aria-pressed', String( kept ) );
			const img = el( 'img' );
			img.alt = '';
			img.referrerPolicy = 'no-referrer';
			img.src = x.i;
			b.append( img );
			b.addEventListener( 'click', () => {
				state.keep[ kept ? 'delete' : 'add' ]( x.t );
				render( b.id );
			} );
			d.append( b, el( 'span', 'k', kept ? MESSAGES.keeps : MESSAGES.comesOff ) );
			row.append( d );
		} );
		box.append( row );
		if ( state.picks.length ) {
			box.append( el( 'div', 'muted', MESSAGES.afterwards.replace( '%n', state.picks.length + state.keep.size ).replace( '%o', state.now.length - state.keep.size ).replace( '%t', state.now.length ) ) );
		}
		return box;
	}

	/**
	 * On a page several products share: every product by its whole title, with how many of the pictures it gets. A tick is
	 * about the selected pictures, or about all of them while none is selected.
	 */
	function goesTo() {
		const on = state.picks.filter( ( p ) => state.sel.has( p.src ) );
		const about = on.length ? on : state.picks;
		const box = el( 'div', 'to' );
		const head = el( 'div', 'h' );
		const link = ( id, text, run ) => {
			const b = el( 'button', 'lk', text );
			b.type = 'button';
			b.id = id;
			b.addEventListener( 'click', () => {
				run();
				render( id );
			} );
			return b;
		};
		const give = ( p, id, yes ) => {
			p.for[ yes ? 'add' : 'delete' ]( id );
			p.touched = true;
		};
		const every = ( yes ) => about.forEach( ( p ) => state.products.forEach( ( x ) => give( p, x.id, yes ) ) );
		const said = on.length ? ( on.length === 1 ? MESSAGES.toSel : MESSAGES.toSome ) : ( about.length === 1 ? MESSAGES.toOne : MESSAGES.toAll );
		head.append( el( 'b', '', said.replace( '%n', about.length ) ), link( 'to-all', MESSAGES.selectAll, () => every( true ) ), link( 'to-none', MESSAGES.selectNone, () => every( false ) ) );
		if ( on.length ) {
			head.append( link( 'to-back', MESSAGES.backToAll, () => state.sel.clear() ) );
		}
		box.append( head );
		if ( ! on.length && about.length > 1 ) {
			box.append( el( 'div', 'hint', MESSAGES.selectHelp ) );
		}
		state.products.forEach( ( x ) => {
			const has = about.filter( ( p ) => p.for.has( x.id ) ).length;
			const l = el( 'label' );
			const c = el( 'input' );
			c.type = 'checkbox';
			c.id = `to-${ x.id }`;
			c.checked = has === about.length;
			c.indeterminate = has > 0 && has < about.length;
			c.addEventListener( 'change', () => {
				about.forEach( ( p ) => give( p, x.id, c.checked ) );
				render( c.id );
			} );
			l.append( c, el( 'span', '', `${ x.title } · #${ x.id }` ), el( 'i', '', MESSAGES.gets.replace( '%k', state.picks.filter( ( p ) => p.for.has( x.id ) ).length ).replace( '%n', state.picks.length ) ) );
			box.append( l );
		} );
		return box;
	}

	/**
	 * Redraws the bar: the hints and notes, the gallery row, the picks, the videos and sounds, and Save. It stays scrolled
	 * where it was, with the focus on the control named by its id.
	 */
	function render( focus ) {
		const typed = bar.getRootNode().activeElement;
		focus = focus || ( typed && typed.id === 'sound-paste' ? typed.id : '' ); // answers come while a person types
		const at = ( bar.querySelector( '.scroll' ) || {} ).scrollTop || 0;
		const forAudio = pickFor.part === 'audio'; // opened for the demos: what is about pictures and videos shows only once the page or a pick has some
		const top = el( 'div', 'top' );
		top.append( el( 'b', '', shared() && pickFor.part !== 'videos' && ! forAudio ? MESSAGES.titleShared.replace( '%n', state.products.length ) : ( { videos: MESSAGES.titleVideos, audio: MESSAGES.titleAudio }[ pickFor.part ] || MESSAGES.title ).replace( '%t', pickFor.title || 'this product' ) ) );
		const scroll = el( 'div', 'scroll' );
		scroll.append( el( 'div', 'hint', forAudio ? MESSAGES.hintAudio : MESSAGES.hint ) );
		if ( forAudio ) {
			scroll.append( pasteBox() );
		}
		if ( state.soundNote ) {
			scroll.append( el( 'div', 'n', state.soundNote ) );
		}
		if ( shared() && ! forAudio ) {
			scroll.append( el( 'div', 'hint', MESSAGES.shared.replace( '%n', state.products.length ) ) );
		}
		if ( state.note ) {
			scroll.append( el( 'div', 'n', state.note ) );
		}
		if ( state.summary && ! forAudio ) {
			scroll.append( el( 'div', 'muted', state.summary ) );
		}
		const openers = popupOpeners();
		if ( openers.length ) {
			const row = el( 'div', 'gal' );
			row.append( el( 'span', '', MESSAGES.openers ), ...openers.map( ( o ) => {
				const b = el( 'button', 'b', o.text );
				b.type = 'button';
				b.title = MESSAGES.openerHelp;
				b.addEventListener( 'click', () => openPopup( o ) );
				return b;
			} ) );
			scroll.append( row );
		}
		const gal = state.galleries[ state.gi ];
		if ( gal ) {
			const row = el( 'div', 'gal' );
			const btn = ( text, run, off ) => {
				const b = el( 'button', 'b', text );
				b.type = 'button';
				b.disabled = !! off;
				b.addEventListener( 'click', run );
				return b;
			};
			const by = sortOut( gal.items );
			const checkedAny = gal.items.some( ( it ) => state.kinds.has( it.src ) );
			row.append( el( 'span', '', MESSAGES.gallery.replace( '%n', gal.items.length ).replace( '%k', checkedAny ? MESSAGES.galleryKinds.replace( '%new%', by.new.length ).replace( '%have%', by.have.length ).replace( '%maybe%', by.maybe.length ) : '' ) ),
				...galleryButtons( gal, btn ),
				btn( MESSAGES.wider, () => {
					state.gi++;
					render();
				}, state.gi >= state.galleries.length - 1 ),
				btn( MESSAGES.narrower, () => {
					state.gi--;
					render();
				}, state.gi <= 0 ) );
			if ( state.layout && window.mmptMapSelect ) {
				const b = btn( MESSAGES.forLayout.replace( '%l', state.layout.letter ).replace( '%p', state.layout.pages ), () => forLayout( gal ), state.saving );
				b.title = MESSAGES.forLayoutTitle;
				row.append( b );
			}
			scroll.append( row );
		}
		if ( state.picks.length || ! forAudio ) {
			scroll.append( el( 'div', 'muted', state.picks.length ? MESSAGES.picked.replace( '%n', state.picks.length ) : MESSAGES.none ) );
		}
		if ( state.picks.length ) {
			const picks = el( 'div', 'picks' );
			state.picks.forEach( ( p, i ) => {
				const d = el( 'div', 'pick' );
				const img = el( 'img' );
				img.alt = '';
				img.referrerPolicy = 'no-referrer';
				img.src = p.src;
				img.title = p.src;
				let pic = img;
				if ( shared() ) { // selected, the list beside is about it
					pic = el( 'button', 'im' );
					pic.type = 'button';
					pic.id = `pick-${ i }`;
					pic.title = MESSAGES.select;
					pic.setAttribute( 'aria-label', MESSAGES.select );
					pic.setAttribute( 'aria-pressed', String( state.sel.has( p.src ) ) );
					pic.addEventListener( 'click', () => {
						state.sel[ state.sel.has( p.src ) ? 'delete' : 'add' ]( p.src );
						render( pic.id );
					} );
					pic.append( img );
				}
				const x = el( 'button', 'x', '×' );
				x.type = 'button';
				x.title = MESSAGES.remove;
				x.setAttribute( 'aria-label', MESSAGES.remove );
				x.addEventListener( 'click', () => {
					state.picks.splice( i, 1 );
					render();
				} );
				d.append( pic, x );
				if ( state.kinds.has( p.src ) ) {
					d.append( el( 'span', 'k', MESSAGES.kinds[ state.kinds.get( p.src ) ] || '' ) );
				}
				if ( shared() ) {
					d.classList.toggle( 'none', ! p.for.size );
					d.append( el( 'span', p.for.size ? 'k' : 'w', p.for.size ? MESSAGES.toN.replace( '%k', p.for.size ).replace( '%n', state.products.length ) : MESSAGES.toNone ) );
				}
				if ( p.failed ) {
					d.append( el( 'span', 'w', MESSAGES.failed ) );
				} else if ( p.w && p.w < LIMITS.small ) {
					d.append( el( 'span', 'w', MESSAGES.small.replace( '%w', p.w ) ) );
				}
				if ( kindOf( p.src ) === 'maybe' ) {
					const same = el( 'button', 'same', MESSAGES.same );
					same.type = 'button';
					same.title = MESSAGES.sameTitle;
					same.addEventListener( 'click', () => sameAs( p ) );
					d.append( same );
				}
				picks.append( d );
			} );
			if ( shared() ) {
				const work = el( 'div', 'work' );
				work.append( picks, goesTo() );
				scroll.append( work );
			} else {
				scroll.append( picks );
			}
		}
		if ( state.picks.length ? state.now.length || shared() : state.now.length && pickFor.part === 'pictures' ) {
			scroll.append( beforeAndAfter() );
		}
		if ( state.videos.length ) {
			// Folded until opened (owner's screenshot: 16 videos took a third of the window over the pictures)
			const fold = el( 'details' );
			fold.open = state.videosOpen;
			fold.addEventListener( 'toggle', () => {
				state.videosOpen = fold.open;
			} );
			fold.append( el( 'summary', '', MESSAGES.videosN.replace( '%n', state.videos.length ).replace( '%c', state.chosen.size ? MESSAGES.videosChosen.replace( '%n', state.chosen.size ) : '' ) ) );
			const vids = el( 'div', 'vids' );
			state.videos.forEach( ( id ) => {
				const label = el( 'label', 'vid' );
				const box = el( 'input' );
				box.type = 'checkbox';
				box.checked = state.chosen.has( id );
				box.addEventListener( 'change', () => {
					if ( box.checked ) {
						state.chosen.add( id );
					} else {
						state.chosen.delete( id );
					}
					fold.querySelector( 'summary' ).textContent = MESSAGES.videosN.replace( '%n', state.videos.length ).replace( '%c', state.chosen.size ? MESSAGES.videosChosen.replace( '%n', state.chosen.size ) : '' );
				} );
				const th = el( 'img' );
				th.alt = '';
				th.referrerPolicy = 'no-referrer';
				th.src = `https://i.ytimg.com/vi/${ id }/default.jpg`;
				label.append( box, th, document.createTextNode( id ) );
				vids.append( label );
			} );
			fold.append( vids );
			scroll.append( fold );
		} else if ( ! forAudio ) {
			scroll.append( el( 'div', 'muted', MESSAGES.noVideos ) );
		}
		if ( state.audio.length ) {
			const fold = el( 'details' );
			fold.open = state.audioOpen;
			fold.addEventListener( 'toggle', () => {
				state.audioOpen = fold.open;
			} );
			const sum = () => MESSAGES.audioN.replace( '%n', state.audio.length ).replace( '%c', state.heard.size ? MESSAGES.videosChosen.replace( '%n', state.heard.size ) : '' );
			fold.append( el( 'summary', '', sum() ) );
			const list = el( 'div', 'vids snds' );
			state.audio.forEach( ( a ) => {
				const label = el( 'label', 'vid snd' );
				label.title = a.url;
				const box = el( 'input' );
				box.type = 'checkbox';
				box.checked = state.heard.has( a.url );
				box.disabled = !! a.has;
				box.addEventListener( 'change', () => {
					if ( box.checked ) {
						state.heard.add( a.url );
					} else {
						state.heard.delete( a.url );
					}
					fold.querySelector( 'summary' ).textContent = sum();
				} );
				const words = el( 'span', 'w' );
				words.append( el( 'span', 'nm', a.name ), soundLine( a ) );
				label.append( box, words );
				list.append( label );
			} );
			const free = state.audio.filter( ( a ) => ! a.has );
			if ( free.length > 2 && ! ON_CLOUD ) { // SoundCloud's own pages hold other products' demos too
				const all = state.heard.size === free.length;
				const b = el( 'button', 'lk', all ? MESSAGES.audioNone : MESSAGES.audioAll );
				b.type = 'button';
				b.addEventListener( 'click', () => {
					state.heard = new Set( all ? [] : free.map( ( a ) => a.url ) );
					render();
				} );
				fold.append( b );
			}
			fold.append( list );
			if ( ! forAudio ) {
				fold.append( pasteBox() );
			}
			scroll.append( fold );
		} else if ( forAudio ) {
			scroll.append( el( 'div', 'muted', MESSAGES.noAudio ) );
		}
		if ( state.picks.length && state.kinds.size && ! whole() ) {
			const n = ( k ) => state.picks.filter( ( p ) => kindOf( p.src ) === k ).length;
			scroll.append( el( 'div', 'muted', MESSAGES.sending2.replace( '%new%', n( 'new' ) + n( 'sharper' ) ).replace( '%maybe%', n( 'maybe' ) ? MESSAGES.sendMaybe.replace( '%n', n( 'maybe' ) ) : '' ).replace( '%have%', n( 'have' ) ? MESSAGES.sendHave.replace( '%n', n( 'have' ) ) : '' ) ) );
		}
		const acts = el( 'div', 'acts' );
		const to = shared() ? state.products.filter( ( x ) => state.picks.some( ( p ) => p.for.has( x.id ) ) ).length : 0;
		const send = el( 'button', 'b pr', state.sending ? MESSAGES.sending : to ? ( whole() ? MESSAGES.sendWholeShared : MESSAGES.sendShared )[ to === 1 ? 0 : 1 ].replace( '%n', to ) : whole() && state.picks.length ? MESSAGES.sendWhole : MESSAGES.send );
		send.type = 'button';
		send.disabled = state.sending;
		send.addEventListener( 'click', submit );
		// Owner 2026-12-09 (airmusictech.com's Tape Echo: its video loads only when "Watch the overview" is pressed): the
		// page's own buttons can be pressed while picking, and the players they open are listed and ticked. Owner 2026-12-18
		// (Dorico's pictures are on its Features page): it is Browse, and the picks go with it to the site's next page.
		const through = el( 'button', state.through ? 'b on' : 'b', state.through ? MESSAGES.throughOn : MESSAGES.through );
		through.type = 'button';
		through.title = MESSAGES.throughHelp;
		through.setAttribute( 'aria-pressed', String( state.through ) );
		through.addEventListener( 'click', () => browse( ! state.through ) );
		const cancel = el( 'button', 'b', MESSAGES.cancel );
		cancel.type = 'button';
		cancel.addEventListener( 'click', () => close( true ) );
		acts.append( send, through, cancel );
		bar.replaceChildren( top, scroll, acts );
		scroll.scrollTop = at;
		const back = focus && typeof focus === 'string' ? bar.querySelector( `#${ focus }` ) : null;
		if ( back ) {
			back.focus( { preventScroll: true } );
		}
	}

	/**
	 * A gallery's buttons: Pick the N new (never the ones the product has or that are vetoed; "Pick all N" before the
	 * check has answered), Also the N maybe, Unpick all N. $btn makes one: ( text, run, off ).
	 */
	function galleryButtons( gal, btn ) {
		const by = sortOut( gal.items );
		const checkedAny = gal.items.some( ( it ) => state.kinds.has( it.src ) );
		const fresh = ( whole() ? [ ...gal.items ].filter( ( it ) => [ 'new', 'have', 'sharper' ].includes( kindOf( it.src ) ) ) : by.new ).filter( ( it ) => ! picked( it.key ) ); // replacing, one the product has is picked too, or it comes off
		const maybe = by.maybe.filter( ( it ) => ! picked( it.key ) );
		const mine = gal.items.filter( ( it ) => picked( it.key ) );
		const out = [];
		const done = () => {
			render();
			renderChip();
		};
		if ( fresh.length ) {
			out.push( btn( ( whole() ? MESSAGES.pickWhole : checkedAny ? MESSAGES.pickNew : MESSAGES.pickAll ).replace( '%n', fresh.length ), () => {
				pickAll( fresh );
				done();
			} ) );
		}
		if ( maybe.length ) {
			out.push( btn( MESSAGES.pickMaybe.replace( '%n', maybe.length ), () => {
				pickAll( maybe );
				done();
			} ) );
		}
		if ( mine.length ) {
			out.push( btn( MESSAGES.unpickAll.replace( '%n', mine.length ), () => {
				unpickAll( mine );
				done();
			} ) );
		}
		return out;
	}

	/** The chip on the gallery under the pointer: what it holds and its buttons. */
	function renderChip() {
		const g = state.hoverGal;
		if ( ! g ) {
			chip.hidden = true;
			return;
		}
		const btn = ( text, run ) => {
			const b = el( 'button', '', text );
			b.type = 'button';
			b.addEventListener( 'click', run );
			return b;
		};
		const buttons = galleryButtons( g, btn );
		if ( buttons[ 0 ] ) {
			buttons[ 0 ].className = 'pr';
		}
		chip.replaceChildren( el( 'span', '', MESSAGES.chip.replace( '%n', g.items.length ) ), ...buttons );
		chip.hidden = false;
	}

	/** The chip sits in the gallery's top right corner, inside the window, clear of the bar. */
	function placeChip() {
		const g = state.hoverGal;
		if ( ! g || chip.hidden || ! g.el.isConnected ) {
			return;
		}
		const r = g.el.getBoundingClientRect();
		const w = chip.offsetWidth;
		const top = Math.max( 4, Math.min( r.top + 4, bar.getBoundingClientRect().top - chip.offsetHeight - 8 ) );
		chip.style.setProperty( '--x', `${ Math.max( 4, Math.min( r.right - w - 4, window.innerWidth - w - 8 ) ) }px` );
		chip.style.setProperty( '--y', `${ top }px` );
	}

	/** A maybe that is the product's own picture: vetoed for the product, so the runner never compares it. */
	async function sameAs( p ) {
		const res = await chrome.runtime.sendMessage( { type: 'veto', url: location.href, product: pickFor.product || 0, picture: p.src } ).catch( () => null );
		if ( res && res.ok ) {
			state.kinds.set( p.src, 'vetoed' );
			state.picks = state.picks.filter( ( x ) => x !== p );
			state.tags = state.tags.map( ( t ) => ( t[ 2 ] === p.key ? [ t[ 0 ], 'vetoed', t[ 2 ] ] : t ) );
		} else {
			state.note = ( res && res.data && res.data.message ) || MESSAGES.reloaded;
		}
		render();
	}

	/** The gallery as the page's layout's Pictures part: the live mapper's Save, for the layout's pages only. */
	async function forLayout( gal ) {
		const l = state.layout;
		const sel = window.mmptMapSelect.combine( document, [ gal.el ] );
		if ( ! sel || sel === gal.el.nodeName.toLowerCase() ) {
			state.note = MESSAGES.noSelector;
			render();
			return;
		}
		const html = window.__mmiExtPageHtml();
		if ( window.__mmiExtIsWall( html ) ) {
			state.note = MESSAGES.wall;
			render();
			return;
		}
		state.saving = true;
		state.note = MESSAGES.layoutSaving.replace( '%l', l.letter );
		render();
		const res = await chrome.runtime.sendMessage( { type: 'map', op: 'save', url: location.href, field: 'pictures', sel, mode: '', html, where: `Gallery picked on the live page ${ location.pathname }`, layout: l.i, seen: l.seen || '' } ).catch( () => null );
		state.saving = false;
		const d = ( res && res.data ) || {};
		const seen = ( d.moved ? ( d.hello || {} ).seen : d.seen ) || null;
		if ( seen ) { // what is saved now, whoever saved it: said, so pressing it again is a decision
			l.seen = ( seen.layout || {} ).pictures || 'none';
		}
		const f = d.field || d; // a Save answers with the layout's part; the browser check's copy only tests
		const say = ( m ) => m.replace( /%l/g, l.letter ).replace( '%f', f.found ?? '?' ).replace( '%o', f.of ?? '?' );
		state.note = res && res.ok ? say( d.field ? MESSAGES.layoutSaved : MESSAGES.layoutTested ) : d.message || MESSAGES.reloaded;
		render();
		if ( res && res.ok && d.field && window.__mmiExtPanel ) {
			window.__mmiExtPanel.refresh();
		}
	}

	/* ── Picking ───────────────────────────────────────────────────────── */

	const fromBar = ( e ) => e.composedPath().includes( host );

	/**
	 * Swallows the page's pointer and click events while picking (not while the person is clicking through the page). A real
	 * click picks or unpicks the picture under it, Shift-click the gallery's new ones; a video's thumbnail goes to the videos.
	 */
	function onPointer( e ) {
		if ( fromBar( e ) || state.sending || state.through ) {
			return; // clicking the page: its buttons work, nothing is picked
		}
		e.preventDefault();
		e.stopImmediatePropagation();
		if ( e.type !== 'click' || ! e.isTrusted ) {
			return; // a page's own replayed clicks (tap libraries) are blocked, never taken as picks
		}
		const img = pictureAt( e.clientX, e.clientY );
		if ( ! img ) {
			return;
		}
		const film = videoThumb( img );
		if ( film && ( film.id || state.videos.length ) ) { // it goes to the video, not the pictures: with none on the page it stays a person's pick
			if ( film.id && ! state.videos.includes( film.id ) ) {
				state.videos.push( film.id );
			}
			if ( film.id ) {
				state.chosen.add( film.id );
			}
			state.videosOpen = true;
			state.note = film.id ? MESSAGES.isVideo : MESSAGES.whichVideo;
			render();
			return;
		}
		state.galleries = galleriesOf( img );
		state.gi = 0;
		const src = bestSrc( img );
		const key = keyOf( src );
		const i = state.picks.findIndex( ( p ) => p.key === key );
		if ( e.shiftKey && state.galleries.length ) {
			const by = sortOut( state.galleries[ 0 ].items );
			pickAll( whole() ? [ ...by.new, ...by.have ] : by.new ); // Shift-click: the gallery's new pictures, or (replacing) its pictures
		} else if ( i >= 0 ) {
			state.picks.splice( i, 1 );
		} else if ( state.picks.length >= LIMITS.picks ) {
			state.note = MESSAGES.limit.replace( '%n', LIMITS.picks );
		} else if ( src ) {
			pickOf( img, src, key ); // picked whatever it is: the person is in charge of picks; the notes say what it will do
			const k = kindOf( src );
			state.note = inOverlay( img ) ? MESSAGES.overlay : ( k === 'have' && ! whole() ? MESSAGES.hasIt : ( k === 'vetoed' ? MESSAGES.isVetoed : '' ) );
		}
		render();
		renderChip();
	}

	/** Tracks the picture under the pointer and its gallery, for the hover outline and the gallery chip. */
	function onMove( e ) {
		if ( fromBar( e ) || state.through ) {
			state.hover = null; // the chip and the bar: the gallery stays as it was, so its chip can be clicked
			return;
		}
		state.hover = pictureAt( e.clientX, e.clientY );
		if ( state.hover ) {
			const g = galleriesOf( state.hover )[ 0 ] || null;
			if ( g !== state.hoverGal ) {
				state.hoverGal = g;
				renderChip();
			}
		}
	}

	/**
	 * Browse on (the page gets its clicks) or off. On, the product and the picks not sent yet are kept for this tab, so the
	 * site's next page opens the picker again with them (sw-part.js carryPics); off, nothing is kept.
	 */
	function browse( on ) {
		state.through = on;
		state.note = on ? MESSAGES.throughNote : '';
		carry( on );
		render();
	}

	/** Keeps the product and the picks for the next page of this site, or forgets them (off). */
	function carry( on ) {
		chrome.runtime.sendMessage( {
			type: 'carrypics',
			off: ! on,
			url: location.href,
			product: pickFor.product || 0,
			title: pickFor.title || '',
			how: state.how,
			picks: state.picks.map( ( p ) => ( { src: p.src, w: p.w, h: p.h } ) ),
		} ).catch( () => null ); // the extension reloaded: the picks stay on this page
	}

	/** A key typed into the page's own form or editor is the page's. */
	const typing = ( e ) => !! e.target && ( /^(?:INPUT|TEXTAREA|SELECT)$/.test( e.target.tagName ) || e.target.isContentEditable );

	/** Escape on the page closes the picker and opens the panel again; B browses, or picks again. */
	function onKey( e ) {
		if ( fromBar( e ) || typing( e ) ) {
			return;
		}
		if ( e.key === 'Escape' ) {
			e.preventDefault();
			close( true );
		} else if ( ( e.key === KEYS.browse || e.key === KEYS.browse.toUpperCase() ) && ! e.metaKey && ! e.ctrlKey && ! e.altKey && ! state.sending ) {
			e.preventDefault();
			e.stopImmediatePropagation();
			browse( ! state.through );
		}
	}

	const LISTEN = [ [ 'pointerdown', onPointer ], [ 'mousedown', onPointer ], [ 'pointerup', onPointer ], [ 'mouseup', onPointer ], [ 'click', onPointer ], [ 'mousemove', onMove ], [ 'keydown', onKey ] ];

	let rescan = 0; // the pending rescan's timer
	const atOpen = new WeakSet( Array.from( document.images ) ); // pictures the page held when the picker opened, and those offered since
	let openedAt = 0; // when a pop-up opener was pressed on the bar
	const opening = () => Date.now() - openedAt < POPUP.ms;

	/** A fixed box over the page (a lightbox, a dialog) holds this picture. */
	function inPopup( img ) {
		for ( let e = img.parentElement; e && e !== document.body; e = e.parentElement ) {
			if ( e.getAttribute( 'role' ) === 'dialog' || e.getAttribute( 'aria-modal' ) === 'true' || window.getComputedStyle( e ).position === 'fixed' ) {
				return true;
			}
		}
		return false;
	}

	/** The page's buttons that open a pop-up of pictures or videos, as a person sees them: their words and the element. */
	function popupOpeners() {
		return Array.from( document.querySelectorAll( POPUP.opener ) )
			.filter( ( b ) => ! b.closest( CHROME_AREAS ) && ! host.contains( b ) && POPUP.words.test( `${ b.textContent } ${ b.getAttribute( 'aria-label' ) || '' }` ) && b.getClientRects().length )
			.slice( 0, POPUP.max )
			.map( ( b ) => ( { b, text: ( b.textContent || b.getAttribute( 'aria-label' ) || '' ).trim().slice( 0, POPUP.label ) } ) );
	}

	/** Presses a pop-up opener for the person: its click reaches the page, and what it draws is offered (rescanPage()). */
	function openPopup( o ) {
		openedAt = Date.now();
		state.note = MESSAGES.opening.replace( '%s', o.text );
		const was = state.through;
		state.through = true; // onPointer lets this one click through to the page
		o.b.click();
		state.through = was;
		render();
	}

	/**
	 * Pictures a pop-up drew since the picker opened: their gallery is the one in hand, ready for Pick all, and the product's
	 * pictures are checked against them. Browsing (or just pressed on the bar), the picker goes back to picking.
	 */
	function rescanPictures() {
		if ( ! state.through && ! opening() ) {
			return; // picking, the page gets no clicks, so no pop-up opened: nothing to walk
		}
		const fresh = Array.from( document.images ).filter( ( img ) => ! atOpen.has( img ) && offered( img ) && shown( img ) && inPopup( img ) );
		if ( ! fresh.length ) {
			return;
		}
		fresh.forEach( ( img ) => {
			atOpen.add( img );
			galleryMemo.delete( img ); // worked out before the pop-up finished drawing
		} );
		const gals = galleriesOf( fresh[ 0 ] );
		const gi = gals.findIndex( ( g ) => g.items.length >= POPUP.gallery );
		if ( gi < 0 ) {
			return;
		}
		state.galleries = gals;
		state.gi = gi;
		if ( state.through ) {
			state.through = false;
			carry( false );
		}
		state.note = MESSAGES.popGallery.replace( '%n', gals[ gi ].items.length );
		render();
		check(); // which of them the product has
	}

	/** What the page drew since the picker opened: a pop-up's pictures, and its players. */
	function rescanPage() {
		rescan = 0;
		rescanPictures();
		rescanVideos();
		rescanSounds();
	}

	/** Demos the page drew since the picker opened: a tab with a player, or soundcloud.com's results and the page it went on to. */
	function rescanSounds() {
		const added = audioOnPage().filter( ( a ) => ! state.audio.some( ( x ) => x.url === a.url ) && ! state.merged.has( a.url ) );
		if ( added.length && state.audio.length < LIMITS.sounds ) {
			state.audio.push( ...added );
			render();
			nameSounds();
		}
	}

	/** Players the page drew since the picker opened (a pop-up's): listed, and ticked when the person was clicking the page. */
	function rescanVideos() {
		const added = videosOnPage().filter( ( id ) => ! state.videos.includes( id ) );
		if ( ! added.length ) {
			return;
		}
		state.videos.push( ...added );
		if ( state.through || opening() ) {
			added.forEach( ( id ) => state.chosen.add( id ) );
			state.through = false;
			carry( false );
			state.note = MESSAGES.opened.replace( '%n', added.length );
		}
		state.videosOpen = true;
		render();
	}
	const watch = new MutationObserver( () => {
		rescan = rescan || window.setTimeout( rescanPage, RESCAN_MS );
	} );

	/** Stops watching and listening and takes the picker away; back opens the panel again. */
	function close( back ) {
		if ( state.through ) {
			carry( false ); // the picks stay here: nothing goes on to the next page
		}
		watch.disconnect();
		window.clearTimeout( rescan );
		LISTEN.forEach( ( [ type, fn ] ) => window.removeEventListener( type, fn, true ) );
		host.remove();
		delete window.__mmiExtPicker;
		if ( back && window.__mmiExtPanel ) {
			window.__mmiExtPanel.unfold();
		}
	}

	/**
	 * Sends the picks, chosen videos and sounds with the page as drawn. On a shared page every pick must say which products
	 * it goes to; picks for other products go as also. On success the picker closes and the panel shows the answer.
	 */
	async function submit() {
		if ( ! state.picks.length && ! state.chosen.size && ! state.heard.size ) {
			state.note = MESSAGES.none;
			render();
			return;
		}
		const html = window.__mmiExtPageHtml();
		if ( window.__mmiExtIsWall( html ) ) {
			state.note = MESSAGES.wall;
			render();
			return;
		}
		const focus = pickFor.product || 0;
		const also = {};
		if ( shared() ) {
			if ( state.picks.some( ( p ) => ! p.for.size ) ) {
				state.note = MESSAGES.forNone;
				render();
				return;
			}
			state.picks.forEach( ( p ) => p.for.forEach( ( id ) => {
				if ( id !== focus ) {
					( also[ id ] = also[ id ] || [] ).push( p.src );
				}
			} ) );
		}
		state.sending = true;
		render();
		const res = await chrome.runtime.sendMessage( {
			type: 'pictures',
			url: location.href,
			product: focus,
			pictures: [ ...state.picks.filter( ( p ) => ! shared() || p.for.has( focus ) ).map( ( p ) => p.src ), ...( whole() && state.picks.length && ! shared() ? state.keep : [] ) ],
			also,
			how: whole() ? 'replace' : 'add',
			had: state.had, // the pictures this picker was shown: a set made from them isn't written over others
			videos: Array.from( state.chosen ).map( ( id ) => `https://www.youtube.com/watch?v=${ id }` ),
			audio: Array.from( state.heard ),
			audio_names: Object.fromEntries( state.audio.filter( ( a ) => state.heard.has( a.url ) ).map( ( a ) => [ a.url, a.name ] ) ),
			html,
		} ).catch( () => ( { ok: false, data: { message: MESSAGES.reloaded } } ) );
		state.sending = false;
		if ( res && res.ok ) {
			close( false );
			if ( window.__mmiExtPanel ) {
				window.__mmiExtPanel.answer( res );
			}
			return;
		}
		state.note = ( res && res.data && res.data.message ) || MESSAGES.reloaded;
		render();
		if ( res && res.data && res.data.moved ) {
			check(); // the pictures it has now; the picks stay
		}
	}

	window.__mmiExtPicker = {
		show() {
			if ( ! host.isConnected ) {
				document.documentElement.appendChild( host );
			}
		},
	};

	/** The page's pictures against the product's (the picture merge's rules, on the server): labelled on the page. */
	async function check() {
		const found = new Map(); // img → src
		const films = [];
		Array.from( document.images ).filter( offered ).forEach( ( img ) => {
			const src = bestSrc( img );
			if ( src && videoThumb( img ) ) {
				films.push( [ img, 'video', keyOf( src ) ] );
			} else if ( src && otherProduct( img ) ) {
				films.push( [ img, 'other', keyOf( src ) ] );
			} else if ( src && aboutPeople( img ) ) {
				films.push( [ img, 'person', keyOf( src ) ] );
			} else if ( src ) {
				found.set( img, src );
			}
		} );
		const byKey = new Map();
		found.forEach( ( src ) => byKey.has( keyOf( src ) ) || byKey.set( keyOf( src ), src ) );
		found.forEach( ( src, img ) => state.picks.forEach( ( p ) => p.img || p.key !== keyOf( src ) || ( p.img = img ) ) ); // a pick carried from another page that this page shows too: framed like one picked here
		const srcs = [ ...byKey.values() ].slice( 0, LIMITS.check );
		if ( ! srcs.length || ! pickFor.product ) {
			return;
		}
		state.summary = MESSAGES.checking;
		render();
		const res = await chrome.runtime.sendMessage( { type: 'pictures', op: 'check', url: location.href, product: pickFor.product, pictures: srcs } ).catch( () => null );
		const kinds = ( res && res.ok && res.data.kinds ) || {};
		state.layout = ( res && res.ok && res.data.layout ) || null;
		state.had = res && res.ok && Array.isArray( res.data.now ) ? res.data.now.map( ( x ) => x.t ) : null;
		state.keep = new Set( [ ...state.keep ].filter( ( t ) => ( state.had || [] ).includes( t ) ) ); // looked at again after a refusal: one gone since can't be kept
		state.now = ( res && res.ok && Array.isArray( res.data.now ) ? res.data.now : [] ).filter( ( x ) => /^https?:\/\//i.test( x.i ) );
		Object.entries( kinds ).forEach( ( [ src, kind ] ) => state.kinds.set( src, kind ) );
		state.products = ( res && res.ok && Array.isArray( res.data.products ) ? res.data.products : [] ).map( ( x ) => ( { id: Number( x.id ), name: String( x.name || '' ), title: String( x.title || x.name || '' ) } ) );
		Object.entries( ( res && res.ok && res.data.owners ) || {} ).forEach( ( [ src, ids ] ) => state.owners.set( src, ( ids || [] ).map( Number ) ) );
		// Every copy of a checked picture shares its answer (a slide and its thumbnail).
		found.forEach( ( src ) => state.kinds.has( src ) || ! byKey.has( keyOf( src ) ) || ! state.kinds.has( byKey.get( keyOf( src ) ) ) || state.kinds.set( src, state.kinds.get( byKey.get( keyOf( src ) ) ) ) );
		found.forEach( ( src ) => state.owners.has( src ) || ! byKey.has( keyOf( src ) ) || ! state.owners.has( byKey.get( keyOf( src ) ) ) || state.owners.set( src, state.owners.get( byKey.get( keyOf( src ) ) ) ) );
		state.picks.forEach( ( p ) => p.touched || ( p.for = defaultFor( p.src ) ) ); // picked before the answer came
		state.tags = [ ...films, ...[ ...found ].filter( ( [ , src ] ) => state.kinds.has( src ) ).map( ( [ img, src ] ) => [ img, kindOf( src ), keyOf( src ), ownersSaid( src ) ] ) ];
		const n = ( k ) => Object.values( kinds ).filter( ( v ) => k.includes( v ) ).length;
		renderChip();
		state.summary = res && res.ok ? MESSAGES.checked.replace( '%have%', n( [ 'have', 'duplicate' ] ) ).replace( '%maybe%', n( [ 'maybe' ] ) ).replace( '%new%', n( [ 'new', 'sharper' ] ) ).replace( '%vetoed%', n( [ 'vetoed' ] ) ? MESSAGES.vetoedN.replace( '%n%', n( [ 'vetoed' ] ) ) : '' ) : '';
		render();
	}

	if ( pickFor.carried && Array.isArray( pickFor.carried.picks ) ) { // browsed here from another page of the site: its picks came along
		pickFor.carried.picks.slice( 0, LIMITS.picks ).forEach( ( c ) => {
			const p = { img: null, src: c.src, key: keyOf( c.src ), w: c.w || 0, h: c.h || 0, for: new Set( [ pickFor.product || 0 ] ), touched: false };
			state.picks.push( p );
			if ( ! p.w ) {
				measure( p );
			}
		} );
		if ( state.picks.length ) {
			state.note = MESSAGES.carried.replace( '%n', state.picks.length ).replace( '%p', new URL( pickFor.carried.from || location.href ).pathname );
		}
	}
	state.videos = videosOnPage();
	state.audio = audioOnPage( true );
	state.videosOpen = pickFor.part === 'videos';
	state.audioOpen = pickFor.part === 'audio';
	LISTEN.forEach( ( [ type, fn ] ) => window.addEventListener( type, fn, true ) );
	watch.observe( document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: [ 'src', 'data-src', 'href' ] } );
	render();
	window.requestAnimationFrame( frame );
	check();
	nameSounds();
}() );
