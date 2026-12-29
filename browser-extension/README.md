# Product Data's part of the Chrome extension

The extension is a shell plus one part per MMI plugin that brings one (`mmi-admin/docs/BROWSER_EXTENSION_PLATFORM_SCOPE.md`).
The shell, in the shared library (`includes/mmi-shared/browser-extension/`, server side `MMI_Browser_Extension`), holds
the store and its key, every call, the panel state per tab, Chrome's per-site permission, the toolbar button, connecting
and self-update. This folder is Product Data's part: the panel on a maker's page and on our own product pages, the live
mapper, the picture picker, Send this site and the reference library. Its server side is
`includes/product-data/includes/class-mmpt-extbridge.php` (`ExtBridge`, routes under `mmpt/v1/ext/`), which registers
the part `product-data` with the shell (`ExtBridge::extension_files()`).

In a download the shell's files sit at the root and this folder's under `parts/product-data/`, with the live mapper's two
scripts from `includes/product-data/assets/js` (`map-select.js`, `live-mapper.js`). The store writes `parts.js`, which
loads `sw-part.js` into the shell's service worker, and puts `bridge-part.js` on the store's admin pages after the
shell's `bridge.js`.

## Files

| File | What it does |
|---|---|
| `sw-part.js` | Product Data's part of the service worker: its messages and routes, the panel, Next and the product in hand, map steps, Send, the reference library |
| `bridge-part.js` | On the store's admin pages: Send's progress, Makers' ↗ and map steps, the Reference library section's site permissions |
| `panel.js`, `page-copy.js` | The panel on a maker's page, and the page as Chrome shows it |
| `group.js` | The panel's view of a page that sells one product several ways: the page confirmed once, the parts they share, what sets each apart, one review |
| `pictures.js` | The picture and video picker; on a page several products share, each pick says which products it goes to |
| `gallery.js` | A product's pictures before and after, as tiles, for `panel.js` and `group.js` |
| `block.js` | Marks which part of a page several products share is one product's (when the store finds the wrong part); for `group.js`, takes the words a person points at as what the customer must own |
| `mapper.js` | The live mapper's bridge |
| `assign.js` | The Products and pages sheet: a maker's products beside the site's pages, saved together. A product's field opens the site's pages under it, searched by typing and sorted by title, address or closest name; a product the maker has no page for can be looked up on other sites; those whose stored page the site no longer has (404) are listed under Page gone, and can be marked as having none together. While the site's list is read it shows the step, the pages found and a clock, warns when nothing moves, and can be stopped and carried on |
| `issues.js` | What a layout's commit waits on, in the panel's review: each part with its pages and products, what is left out, and the ways to settle it. Left-out pictures are toggles, in the list of all and on each page's row; the ones chosen already say why (`PictureHints`) |
| `site-read.js` | Reads the site from the maker's own tab: one page, or every address its sitemap lists; for `send.js` and `assign.js`'s scan |
| `send.js` | Send this site, from the maker's own tab |

`scripts/check-no-site-rules.sh` checks this folder whole: no store's name, host or rules belong here.

## Whose site it is

On any page of a site that isn't the store's, the section Brand website (`ExtBridge::whose_site()`) names the brands that
list the site and, when none does, the brands whose products' pages are there or that the site is named like. A person makes
the site a brand's website, lists it as one more of its sites, or finds any other brand by name. It starts open only when a
brand's products are here and no brand lists the site, or the brand's saved website has none of its products' pages. On one
of our product pages the Maker site row has the same controls (`websiteField()` in `panel.js`). Both save through
`BrandSites::save()`, as the Workbench's Makers does. A page pasted for a product on a site its brand doesn't list offers
both in one press: the site is added as another of the brand's own and the page linked (`addSiteNotice()`); the Brand
website stays. With a product in hand on such a site, Link this URL leads to the same offer; on a shop's it isn't there. A site known as a shop is never offered as a brand's website.

## Committing a site

A layout (a group of pages built alike) needs pictures and a description; its other parts are optional
(`LayoutMaps::REQUIRED`). From any page of a maker's site the footer's button commits every layout that is ready, and the
site's own map for its other pages, as one Fill with one Undo (`layoutmap` op `commitsite`, `LayoutMaps::commit_site()`); a
layout open in the chooser can be committed alone. Every page is checked first for what a map would take away: a layout
that would lose anything is left, with why.

What a commit waits on is listed page by page (`layoutmap` op `issues`, `LayoutMaps::issues()`; Makers has the same list): the
part whose pick causes it, which need not be the part that loses (a description pick leaves out feature lists), the products
on each page, and what is left out. Pictures that aren't the product's are marked for the site (`skippics`,
`MapCheck::mark_pictures()`), an optional part can be marked as not on the layout, which settles it, and a page opens with the
mapper keeping the saved pick (`fix`), because a save replaces it. The mapper makes the same check on the pick being made,
before it is saved (`map` op `losses`, `LayoutMaps::trial()`). Over the server's load limit the check waits.

With Commit layouts automatically on (the default), opening the panel on a maker's site, or reading its pages again, has the
map runner do the same for the layouts whose pictures and description are found for at least half of their products. It
leaves alone a product whose fill was undone. The switch is the store's: in the panel's Settings (⚙, `ext/settings`) and in
the Workbench's Makers (`/layout-commits`).

## Backup sources

On a page of no brand's maker site (a retailer's), the panel asks which product it is for, then offers its pictures (the
picker, adding by default) and the facts a person selects on the page: system requirements and specifications. They fill
what the product lacks, are shown before and after, and can be undone. The page is never stored or linked (`BackupSource`).

Its address can be kept as the product's **page elsewhere** (`BackupSource::PAGE_META`), for a product its maker has no page
for: in the Products and pages sheet, Find it on another site searches Google, SoundCloud or a shop in a new tab with the
product in hand, and Use this page for it there keeps it (`ext/backup` op `keep`); or an address on another site is pasted in
the product's field and saved (`ext/assign`). Its row then opens it to take pictures and facts from, or removes it. It never
becomes the maker page, and a page of search results (`PictureSources::is_search()`) is refused.

## Where else a product's pictures may be

Under a product's pictures the panel links to the maker's pages that sit under the product's own (its features, what is new
in it) and to the shops it knows (`PictureSources::SHOPS`, filter `mmpt_picture_shops`). Each opens in a new tab with the
product in hand, and the panel there offers Pick pictures on this page until Done. Opened any other way, a page of a maker's
site that sits under a product's page offers the same for that product. A page beside it named for one of its sections
(`/cos-v2-videos` beside `/cos-v2`, `PictureSources::SIBLING`) counts as under it, and its video pages lead the Videos row's links. Such a page is never stored or linked to a product.

On a site made for one product, where the home page is the page of every product of ours there, the site's other pages count as
under it (`PictureSources::is_whole_site()`). Its System requirements links open that page with the mapper picking the part.

## Two windows on the same thing

The extension can be open in any number of tabs and windows, and several people can work on one store. Two things keep them
from undoing each other (owner, 2026-12-29).

**The check, before work starts.** Opening the mapper, the picture picker, the block marker or Products and pages first asks
the browser's other tabs what they are in the middle of (`others`, `sw-part.js` `whoElse()`; each tab answers with `panel.js`
`working()`). When one is on the same product, the same layout of a site (a pick for the whole site meets every layout), or
the same site's product pages, the panel says so and offers **Go to that window**, and **Move it here** for a mapper (its
unsaved pick comes along) or **Open it here too** for the rest. A panel that is only looked at says when another window is at
work there. Nothing is kept about it: a closed tab simply doesn't answer. Tabs that only show the panel are never reported, since a
product's page and its maker's page are often open side by side.

**The guard, when it is saved.** This one is the store's, so it also covers another browser, computer or person. Each change that
replaces something carries what its window was shown, and is refused (409, nothing written) when that isn't what is there now:

| Change | Carries | Checked by |
|---|---|---|
| A pick saved, cleared or undone, for a site or a layout | `seen` | `VendorMaps::moved()` |
| A product's pictures set as a whole | `had` | `ExtBridge::pictures_moved()` |
| A disclaimer typed | `was` | `ExtBridge::disclaimer()` |
| A product's page set in Products and pages | `was`, per product | `ExtBridge::assign_save()` |

The panel then shows what is there now, says who changed a pick and when, and keeps what was picked: saving again is then a
decision. Adding pictures, videos or demos takes nothing away, so it isn't refused. Writes to a site's map take turns
(`VendorMaps::alone()`), each reading the map afresh, and a site's commits have a lock of their own (`LayoutMaps`).

After a change, the other tabs on that product or site read it again: at once when they are in sight, otherwise when next looked at.

## Audio demos

The picker lists the page's SoundCloud tracks and playlists, its audio files, and its video players that aren't muted (a
recording whose sound is the demo). Files are named as the page names them and kept as links to the maker's server
(`AudioFile`). A shop's page gives SoundCloud only.

SoundCloud players are found however the page holds them (`audioOnPage()`): by number or by page address, waiting to be
scrolled to, inside Embedly's frame, or in the page's code until a tab is opened. On soundcloud.com the picker lists the
results or the playlist on screen. The store then asks SoundCloud (`AudioFind`, `ext/pictures` op `audio`, nothing written)
for each one's title and whose it is, makes one row of a number and its page address, and marks what the product has. Each has
a Listen link. A link, short link, embed code or number can be pasted instead. No SoundCloud account or key is used.

The Audio demos row opens a SoundCloud search or a shop with the product in hand, and is also on a shop's page
(`BackupSource`). Demos the page readers save without a name are named once a day (`AudioNames`).

## Sections start closed

Every section and group starts closed, with what it holds in its heading, unless the server sends `fold: false` (it is the
view itself). What a person opens stays open while they are on that page and product. A site's layouts are one chooser
(`picker`), with the chosen layout's parts under it (`chosen`, `rows`).

## Reference library

The store lists reference sites (help and knowledge-base pages; `Library` on the server, the Chrome extension page's
Reference library section). When a page on one of them finishes loading in a tab, and Chrome lets the extension onto that
site, `sw-part.js` reads the page as drawn and sends it to `ext/library` (op `keep`), once per address per half hour. The
button shows ✓ for a moment when it is kept. Only pages a person opens are kept: the extension never opens, follows or
fetches a page by itself, so a site's robots rules and bot checks are left alone.
