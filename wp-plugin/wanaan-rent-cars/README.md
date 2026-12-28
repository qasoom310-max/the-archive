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
   Optional: Cloudflare Turnstile site key + secret (or `WANAAN_TURNSTILE_SECRET` in wp-config.php).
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
- [ ] Caching: `/wp-json/wanaan/` is EXCLUDED from every cache — LiteSpeed Cache (LiteSpeed Cache →
      Cache → Excludes → Do Not Cache URIs: `/wp-json/wanaan/`) and Cloudflare (a Cache Rule
      "URI path starts with /wp-json/wanaan/ → Bypass cache"). The plugin already sends `no-store`
      and adds a cache-buster to the form token request, but a cache told to "cache everything"
      can still ignore that. Check: open the request form twice in two private windows — the
      two form tokens (Network tab, `form-token`) must differ.
- [ ] Request booking (English and Arabic), with a test name and the office's own phone:
  - [ ] Shows "Request received — reference WR/…" and the deposit/VAT note; the request is
        in the ERP (Rent A Car → Orders, draft "Website request") and info@ got the email.
  - [ ] Pressing Send again after a network error does NOT make a second request (same reference).
  - [ ] Sending within 4 seconds of opening the form is refused ("wait a moment").
  - [ ] A wrong phone (e.g. a UK number) highlights the phone field; nothing reaches the ERP.
  - [ ] An owned car on busy dates answers "Not available — Free from …".
  - [ ] With Turnstile keys set: the widget shows inside the form and requests work; with a
        wrong secret every request is refused ("complete the check"). The Turnstile widget's
        hostname list in Cloudflare must include the site's host (www.wanaan-bh.com).
  - [ ] Leave the form open over 2 hours, then send: it says "form expired", fetches a new one,
        and the next send works.
  - [ ] Six requests in an hour from the same phone: the sixth says "Too many requests — WhatsApp us".
  - [ ] View the page source after a request: no name, phone or email anywhere in the HTML
        (the answer comes over a no-store REST call only).

## Switch-over day (Step 7)

1. Every car is entered and approved in the ERP; each old car page that should survive has
   its address in the car's "Replaces old page" field.
2. Switch off (do not delete) Booking & Rental Manager.
3. Settings → Rent cars → tick "Take over /rent/ URLs" → Save. The pages move to /rent/ and
   /ar/rent/, old addresses redirect (301), the car pages join the sitemap
   (`/rent-cars-sitemap.xml`, also listed in Rank Math's index).
4. Settings → General → Timezone: Bahrain (the site was on Cairo).
5. Open `/rbfw_caregory/suv/`: it must forward to `/rent/`. If it shows the home page
   instead, Settings → Permalinks → Save (clears the old plugin's address rules) and check again.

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
  the secret never reaches the browser) and "Request booking"
  (`/wp-json/wanaan/v1/rent-cars/request`), which sends the request to the ERP (step 4).
- Request booking, in order: REST nonce → 10 an hour per visitor and 20 a minute for the site →
  the form token (fetched when the form opens, never printed in a cacheable page; it holds the
  server-made `request_key` and when the form was opened) → honeypot + at least 4 seconds to
  fill → Cloudflare Turnstile when both keys are set → name, Bahrain/GCC phone, email, notes and
  the trip checked → the signed call. The same key is resent only when the ERP's answer was
  unknown (so a retry can never make two requests); a definite "no" gets a new key; success
  burns the token. The visitor only ever sees our own EN/AR messages. Nothing personal is logged.
- `includes/class-wrc-booking.php` (no WordPress) and `class-wrc-form-tokens.php` hold that logic.
  What protects the ERP is the load limits: 30 checks a minute per visitor, 200 a minute
  for the whole site, and identical questions answered from a 60-second cache. The REST
  nonce is the same for every logged-out visitor, so it only keeps other websites' pages
  from using the endpoint — it is NOT protection against scripts. The visitor is
  REMOTE_ADDR unless Settings → Rent cars names the ONE proxy header to trust (off by default).
- **Counting a booking request in Google Ads (1.1.2).** When the ERP answers "received", the
  car page's script reports it once: the event `wanaan_rent_request` (service, car, language)
  for the site's tag container, and a Google Ads conversion to the address in
  Settings → Rent cars → "Google Ads: booking request" (`AW-<account>/<label>`; an empty box
  sends nothing). The request's reference goes along as `transaction_id`, so Google drops a
  repeat of the same request. No name, phone, email or note is ever sent. A refused or failed
  request reports nothing. It relies on the site already loading Google's tag for that Ads
  account (today through the tag container); without `gtag` on the page the same command is
  left in `dataLayer`. WhatsApp and call taps are counted by the tag container, not by this plugin.
- Deactivating deletes the stored rewrite rules, so WordPress rebuilds them without ours.

## Tests

- `php tests/run.php` — no WordPress needed; checks the signature against the ERP's own
  `PortalSignature`, the redirect guards and every field with hostile shapes.
- `php tests/render.php` — renders the list and every car page, in English and Arabic,
  from a catalogue full of wrong types, with stand-ins for the WordPress functions.
- `php tests/rest.php` — the REST endpoints with WordPress stand-ins: no-store replies, rate
  limits and their lifetimes, expired tokens, where the site-wide cap starts counting; and that
  the page script reports only a received request, with nothing the customer typed.
- Build the upload ZIP with `php tests/build-zip.php [out.zip]`.
