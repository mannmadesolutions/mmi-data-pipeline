# The MannMade extension: Chrome Web Store listing

What to paste into the Chrome Web Store developer dashboard for the MannMade extension (named MMI Product Data
until 1.3.0; the same Web Store item, `mmi-product-data`), and how to build the package. Prepared in Product Data migration phase 10e. The publisher submits it; nothing here is sent automatically.

## The package

```
wp mmpt extension package --out=<folder>
```

It writes `mannmade-extension-<version>.zip`: the copy that names no store (each person connects it to their own store),
with its files at the zip's root and without the `alarms` permission (that only drives the self-update of an unpacked
copy; the Web Store updates its own copies). Upload that zip as a new item, or as a new version of the item.

A store's own download (its Chrome extension page) stays as it is: it is made that store's and is for unpacked use.

## Store listing tab

**Name:** MannMade <!-- site-rules-ok: the extension's own name (manifest name) -->

**Summary** (132 characters at most; the manifest's description):
> Connects Chrome to your own WooCommerce store's MMI tools, for work on maker, supplier and search results pages.

**Category:** Productivity › Workflow & Planning

**Language:** English

**Description:**

> MannMade needs a WooCommerce store running at least one of these MMI plugins: MMI Data Pipeline, MMI Distributors or <!-- site-rules-ok: the extension's own name -->
> MMI SEO. It does nothing without one. Connect it to your own store, and the plugins installed there bring their tools
> to the web pages you work on. You see only the tools your store has.
>
> PRODUCT DATA, with MMI Data Pipeline (3.0.1 or later, with an active license or trial)
> For stores that sell other makers' products. Open a maker's product page, click MannMade in the toolbar, and a panel
> shows what that page gives the matching product in your store: description, pictures, videos, audio demos, system
> requirements, manuals and more, each beside what the product has now.
>
> - Commit what the page gives to the product, or send it to your store's review first. Every change can be undone.
> - Pick a part on the page (a gallery, a video, the requirements) and save it for the whole maker site, so every
>   product on that site reads it the same way.
> - Link a page to a product, and find a product's page on its maker's site.
> - Send a page that refuses your server from your own browser.
>
> XCHANGE VENDORS, with MMI Distributors
> For XChange dealers. On XChange's Connect page, the panel lists the vendors you can ask to connect. Choose the ones you
> want, and it fills in and sends each request with your store's contact details. It works in the XChange session you
> are already logged in to.
>
> GOOGLE RESULTS, with MMI SEO
> Search Google yourself, then click MannMade on the results page. It saves that page's results to your store and shows <!-- site-rules-ok: the extension's own name -->
> where your store ranks, who is above it and how hard the search is. It never searches by itself.
>
> The extension sends what it reads only to the store you connect it to. To connect, type your store's address when the
> extension asks, then click Connect on your store's Chrome extension page.

**Graphic assets:**
- Store icon (128×128 PNG, the extension's icon at 96×96 with 16 px clear around it), five 1280×800 screenshots, the
  small promo tile (440×280) and the marquee tile (1400×560): MMI Admin → Extensions → Chrome Web Store → Graphic
  assets, each with Download. They show the extension at work on a made-up maker's page (Fernhollow Audio's Driftline
  Tape Echo; neither exists) on the test store, so no real maker or vendor appears (owner, 2026-11-10 and 11-11). A
  session takes them again with `mmi-admin/scripts/web-store-art/run.sh` when the extension's screens change.

**Official URL:** the publisher's site, as Google Search Console verified it

**Homepage URL:** the publisher's Chrome extension page

**Support URL:** the publisher's contact page

**Mature content:** off

## Privacy practices tab

**Single purpose:**
> Connects the browser to the user's own WooCommerce store's MMI plugins, so the user can bring what a web page they have open shows (a maker's product page, XChange's vendor list, a Google results page) into that store.

**Permission justifications:**

| Permission | Why |
| --- | --- |
| `storage` | Keeps the connected store's address and the key that store issued, and the panel's state per tab. Nothing leaves the browser except to that store. |
| `scripting` | Puts the store's tools on the page the user is working on (Product Data's panel, part mapper and picture picker; the panels on XChange and on a Google results page), and the connection helper on the user's own store's admin page. |
| `activeTab` | The toolbar click opens the store's panel on the current page without asking for access to every site. |
| Optional host permissions (`https://*/*`, `http://*/*`) | Asked only when the user chooses: for their own store's address when connecting (any domain, so it is not fixed in advance), and "Keep it open as you browse" on a maker's site. Never granted at install. |

**Remote code:** No. All of the extension's scripts are in the package. It sends requests only to the store the user
connected (and, while connecting, asks the address the user typed whether it has an MMI plugin), and that store answers
with data, not code.

**Data usage** (tick these in the dashboard):
- **Website content:** the text, pictures and links of the maker page the user opens the panel on, and its HTML when
  the user commits, stores or sends a page; the vendor list on XChange's Connect page; and, when the user clicks the
  extension on a Google results page, the search, the results' addresses, titles and ratings, and the related questions.
  Sent only to the user's own store.
- **Web history:** the addresses of the pages the panel is opened on. Sent only to the user's own store.
- **Personally identifiable information:** the contact name, email and phone saved on the user's store, typed into
  XChange's own request form for the vendors the user chooses.
- **Authentication information:** the key the user's store issues when they connect. Kept in the extension's local
  storage and sent only to that store.

**Certifications** (all true):
- I do not sell or transfer user data to third parties, outside of the approved use cases.
- I do not use or transfer user data for purposes that are unrelated to my item's single purpose.
- I do not use or transfer user data to determine creditworthiness or for lending purposes.

**Privacy policy URL:** the publisher's privacy policy page, at its “MannMade browser extension” section
(`#mmi-product-data-extension`; the anchor keeps its first name so the listing's link still lands on it).

### The publisher's privacy policy section (as published)

> **MannMade browser extension (formerly MMI Product Data).** MannMade is our Chrome extension for stores that use
> our MMI Data Pipeline, MMI Distributors or MMI SEO plugins. It sends what it reads only to the WooCommerce store
> its user connects it to, and never to us. On XChange it also submits the connection requests you ask it to send,
> and nothing else.
>
> - **What it sends to that store:** when you open its panel on a web page, the page’s address and content, so
>   your store can show and save what the page holds for your products. Your store keeps what you commit or store.
> - **On XChange:** on XChange’s Connect page it reads the list of vendors you can ask to connect and sends that
>   list to your store. When you choose vendors and click Ask, it fills each vendor’s request form on XChange with
>   the name, email and phone saved on your store and submits it, and XChange passes them to each vendor you
>   chose. It works in the XChange session you are already logged in to: it never logs in to XChange, and never
>   reads or stores your XChange password.
> - **On Google:** when you click it on a Google results page, it reads the results, their ratings, the related
>   questions and which kinds of boxes the page shows (such as ads or videos), and sends them to your store with
>   your search, so your store can show where it ranks. It never searches Google by itself, and it reads nothing
>   until you click.
> - **Finding your store:** when you type your store’s address to connect, the extension asks that address whether
>   it has an MMI plugin. It sends nothing about you with that question.
> - **Your connection key:** to connect, your store issues a key that the extension keeps in your browser’s
>   extension storage and sends only to that store. Disconnecting, or removing the extension, deletes it.
> - **Nothing else:** the extension has no analytics or tracking, shows no advertising from anyone else, and we
>   receive nothing from it. Its setup page, shown until a store is connected, links to our own plugins and
>   Website Care plans. What a store does with the data is covered by that store’s own privacy policy.

## Distribution tab

- **Visibility:** Public.
- **Regions:** all.
- **Trader status:** trader (owner decision 7); the dashboard asks for the trader's contact details.

## Test instructions tab

Reviewers need a store to connect to: the publisher's test store, with a reviewer account the publisher makes there
(its username and password go in Credentials, typed by the publisher; never in this document).

**Additional instructions:**
> It needs a store running one of our plugins: use our test store. 1. After installing, the page that opens asks for a store: enter {test store}, continue, sign in with the account above, then click Connect. 2. Open {maker page} and click the MannMade toolbar button: the panel shows what that maker page gives the store's product. 3. Click a part to pick it on the page; tick parts, click This product to review. Nothing is written until Commit.
