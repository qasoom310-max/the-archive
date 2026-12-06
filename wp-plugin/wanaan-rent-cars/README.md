# Wanaan Rent Cars

The rental car list and car pages of wanaan-bh.com, run entirely from the Wanaan ERP
(Rent Car Fares). Cars, pictures, prices (VAT included), extras, delivery places, SEO and
FAQ are edited only in the ERP; this plugin shows them. Replaces the Booking & Rental
Manager (rbfw) car pages on switch-over day.

## Install (test first)

1. Plugins → Add New → Upload Plugin → `wanaan-rent-cars.zip` → Activate.
   The old plugin keeps working: the new pages appear at **/rent-new/** (hidden from Google).
2. In the ERP: Rent Car Fares → Website settings → Generate a secret, set the website address
   (`https://www.wanaan-bh.com`), switch the catalogue on, note the database number.
3. WordPress: Settings → Rent cars → ERP address, database number, paste the secret
   (or put `define('WANAAN_RENT_CARS_SECRET', '…');` in wp-config.php) → Save → Test connection.
4. Open `/rent-new/` and `/ar/rent-new/`, pick a car, check a price.

### Check on /rent-new/ before switch-over (things only a real WordPress shows)

- [ ] The page sits inside the site's normal header and footer (Hello Elementor + Elementor
      theme builder), with no PHP warnings in Tools → Site Health → Info or the debug log.
- [ ] `/ar/rent-new/` comes up in Arabic, right-to-left, with the Arabic menu (Polylang), and
      Polylang does not redirect it to the English page or the Arabic home page.
- [ ] View source: exactly ONE set of `hreflang` links (ours: en, ar, x-default). The plugin
      removes Polylang's on these pages; if a second set appears, Polylang changed its hook.
- [ ] View source: ONE `<title>`, ONE `rel="canonical"`, ONE `robots` meta (`noindex` while on
      /rent-new/), no Rank Math tags or Rank Math JSON-LD on these pages.
- [ ] No canonical redirect: `/rent-new/some-car` (no trailing slash) lands on
      `/rent-new/some-car/` once, not in a loop.
- [ ] A car page with the cache plugin on: wait a day (or clear the cookies) and check a
      price again — it must still work (the page fetches a fresh token if its own expired).
- [ ] Price check with delivery, collection and an extra matches the ERP's Price check.

## Switch-over day (Step 7)

1. Every car is entered and approved in the ERP; each old car page that should survive has
   its address in the car's "Replaces old page" field.
2. Switch off (do not delete) Booking & Rental Manager.
3. Settings → Rent cars → tick "Take over /rent/ URLs" → Save. The pages move to /rent/ and
   /ar/rent/, old addresses redirect (301), the car pages join the sitemap
   (`/rent-cars-sitemap.xml`, also listed in Rank Math's index).
4. Settings → General → Timezone: Bahrain (the site was on Cairo).

Undo: untick "Take over /rent/ URLs" and switch the old plugin back on.

## How it works

- `includes/class-wrc-client.php` — signed calls to the ERP. The catalogue is cached
  (10 minutes fresh, plus a last-good copy with its ETag); the ERP pings
  `POST /wp-json/wanaan/v1/rent-cars/refresh` on every change, so edits show at once.
  If the ERP is down, the last good copy keeps the pages up.
- `includes/class-wrc-router.php` — the virtual pages and redirects.
- `includes/class-wrc-seo.php` — title, description, canonical, robots, hreflang, Open Graph,
  JSON-LD (Car + Offer in BHD incl. VAT, AutoRental, FAQPage, BreadcrumbList). Rank Math's
  head output is switched off on these pages only.
- `includes/class-wrc-rest.php` — the price check proxy (`/wp-json/wanaan/v1/rent-cars/quote`;
  the secret never reaches the browser) and the "Request booking" placeholder (Step 4 will
  send requests to the ERP; until then it says "coming soon").
  What protects the ERP is the load limits: 30 checks a minute per visitor, 200 a minute
  for the whole site, and identical questions answered from a 60-second cache. The REST
  nonce is the same for every logged-out visitor, so it only keeps other websites' pages
  from using the endpoint — it is NOT protection against scripts. The visitor is
  REMOTE_ADDR unless Settings → Rent cars names the ONE proxy header to trust (off by default).
- Deactivating deletes the stored rewrite rules, so WordPress rebuilds them without ours.

## Tests

- `php tests/run.php` — no WordPress needed; checks the signature against the ERP's own
  `PortalSignature`, the redirect guards and every field with hostile shapes.
- `php tests/render.php` — renders the list and every car page, in English and Arabic,
  from a catalogue full of wrong types, with stand-ins for the WordPress functions.
- Build the upload ZIP with `php tests/build-zip.php [out.zip]`.
