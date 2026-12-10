# Lumaha Simple Event Tickets

A small WordPress plugin for school events: list events, sell (or give away) tickets through the
normal WooCommerce checkout, collect a few details per child, and print the register for the night.

Built for [Horfield SA](https://www.horfieldsa.co.uk) to replace EventPrime. Same style as
[Lumaha Simple Raffle Tickets](https://github.com/f3zz3h/lumaha-simple-raffle-tickets): plain
WordPress and WooCommerce, no build step, no licence server.

## What it does

- **Events** (Events → Add event): title, description, image, start and end, venue, bookings on/off,
  when tickets go on sale (now, a date, or N days before) and when sales close (default: event start),
  and a message for when bookings are closed. Times are saved exactly as typed, in the site timezone.
- **Tickets** per event: price (0 = free), capacity, hidden, an optional "only N left" note when low, and
  an optional **group**. Groups are set up above the tickets and picked from a list on each one; a group's
  tickets share its capacity (e.g. "Volunteering" capped at 40 across all volunteer slots).
  There's no per-order limit; the quantity list goes up to 50 or what's left.
- **Event lists**: Events → Settings → *Event pages* makes an "Events" and a "Past events" page in one click,
  and lists the display options (grid, list or compact; columns; what to show; by venue or year).
- **Event pages are full width**: the theme's sidebar is hidden on event pages (a setting brings it back), and the content widens to fill the space.
- **Previous / next event** links under an event follow the event date, and themes' "Previous Post" / "Next Post" labels read "Previous event" / "Next event".
- **Checkout fields** (Events → Checkout fields): a reusable list (text, number, long text, drop-down,
  tick box). Each event picks which to ask **for each ticket** (child's class, dietary needs) or **once per
  booking** (contact phone), and which are required.
- **Checkout**: tickets go in the basket as one hidden "Event ticket" product, so WooCommerce, Square,
  coupons, refunds and order emails all work as normal. Free bookings are £0 orders.
- **No overselling**: tickets in a basket are held for 15 minutes (setting), and every hold is taken
  inside a database lock for the event, so two buyers can't both get the last ticket. Cancelled, failed
  and refunded orders free their tickets; a partial refund frees just the refunded quantity.
- **Attendees** (Events → Attendees, or the link on each event): sold vs capacity per ticket and group,
  everyone's names and answers, CSV download and a printable register. Needs the `lset_view_attendees`
  capability (admins and shop managers have it; give it to others with the Members plugin).
- **Tickets with QR codes**: each person booked gets their own ticket, emailed when the order is paid
  (or free), with a link to a page to show or print them. Scanning a code with a phone camera opens the
  ticket; logged-in staff see whether it's valid (paid, refunded, already used) and tap **Check in**.
  Colour, logo and text on the tickets are in Events → Settings → *Tickets*; the email's subject and
  heading in WooCommerce → Settings → Emails → *Event tickets*.
- **Volunteer check-in with a link and PIN** (the *Volunteer check-in* box on each event): volunteers
  open the event's check-in link on their own phone and type a 6-digit PIN; no WordPress login. The page
  scans tickets with the phone's camera (a big green tick, or amber "Already used", or red for refunded,
  unpaid or another event's ticket) and has a searchable name list for when a code won't scan. They see
  names and ticket types only. The link works from 3 hours before the event until 3 hours after it ends.
- **Caching-safe**: event pages hold no counts or nonces; live availability comes from
  `/wp-json/lset/v1/availability/<event>` (sent with `no-store`).
- **Photo gallery** (optional, the *Photo gallery* box on each event): pick photos from the media library and
  drag to reorder. They appear at the bottom of the event page once the event has finished, with a
  full-screen viewer, and the event's card on the Past events list says **See photos**.
- Old EventPrime links (`/events/?event=123`) redirect to the migrated event.
- Copies installed from this repo's release zip update from its GitHub releases. The WordPress.org
  build (below) has no GitHub updater and updates from WordPress.org instead.

## Shortcodes

| Shortcode | Shows |
| --- | --- |
| `[lset_events]` | Upcoming events, soonest first: image, date, venue, price, Book button. `limit="6"` shows only the next 6. |
| `[lset_events past="1"]` | Past events only, newest first. Add `upcoming="1"` for both; `order="asc"` or `"desc"` to change the order. |
| Display options (either list) | `layout="grid"` (default), `"list"` (wide rows, picture at the side) or `"compact"` (dates and titles); `columns="2"` (grid, 1–4); `image="0"`, `excerpt="0"`, `venue="0"`, `price="0"`, `button="0"` to hide parts; `where="School Hall"` (one venue); `year="2025"`. |
| `[lset_event id="123"]` | One event's details and booking box, for an Elementor page. `details="0"` for just the booking box. |
| `[lset_gallery id="123"]` | One event's photo gallery, once the event has finished. `any="1"` shows it straight away. |

Each event also has its own page at `/events/<event-name>/` (the slug is a setting).

## How to…

**Create an event.** Events → Add event. Fill in the title, description and featured image. In *Event
details* set the dates, times and venue, and leave *Take bookings* ticked (untick it for info-only events).
Set *Tickets on sale* if they shouldn't go on sale straight away. Add tickets in *Tickets*. Pick fields in
*Checkout fields*. Publish.

**List events on the site.** Events → Settings → *Event pages*: **Create "Events" page** and **Create
"Past events" page**, then add them to the menu. Or put `[lset_events]` on any page. If a page already
has that address (say an old `/events/` page), choose **Replace it**, which moves the old page to Drafts at
`/events-old/`, or **Keep it**, which makes the new page at `/events-2/`.

**Make next year's event.** Events → All events, hover the event, **Duplicate for next year**. Choose
"same date" or "same weekday" (52 weeks later). The copy is a draft with the same tickets, groups and
fields, all dates moved, no bookings, and the year in the title updated. Check it and publish.

**Add photos after an event.** Open the event, scroll to *Photo gallery*, **Add photos**, pick or upload
them, drag them into order, and Update. Photos are ordinary media library images, so anyone with
a photo's link can open it. A password for the gallery can be added later (the `lset_gallery_can_view` filter).

**Print the register.** Events → Attendees, pick the event, **Printable register** (sorted by surname,
one table per ticket, with a tick column), or **Download CSV** for a spreadsheet.

**Check people in at the door.** Log in on the phone you'll use (admins and shop managers can check in;
give volunteers the `lset_check_in` capability with the Members plugin). Scan each ticket's QR code with
the phone's camera, open the link and tap **Check in**. A second scan of the same ticket shows "Already
checked in". If a code won't scan, type the code printed under it at `/?lset_t=` (also linked as **Door
check-in** on the Attendees screen). The Attendees list and CSV show who has checked in.

**Let volunteers check people in (no login).** Open the event and, in the *Volunteer check-in* box,
click **Make check-in link and PIN**. Send volunteers the link (or let them scan the box's QR code) and
tell them the PIN separately, say in the volunteers' group chat and in person on the night. On the night
each volunteer opens the link, types the PIN once, taps **Start camera** and points it at each ticket.
A good ticket is checked in straight away; tap **Undo** if it was a mistake. The **Name list** tab finds
anyone by name (theirs or the booker's). Several phones can check in at once; a ticket only goes in once.
If an iPhone volunteer scans with the normal Camera app instead, the ticket link opens their check-in
page and checks it in there. The same details are on the Attendees screen. **New PIN** signs every phone
out (use it if the PIN gets passed round); after 40 wrong PINs the link locks until a new PIN is made.

**Resend someone's tickets.** Open the order, pick **Email event tickets to the customer** in *Order
actions* and click the arrow. The order screen also links to the customer's tickets page.

## Moving from EventPrime

The migration is a separate, one-off plugin, **Lumaha Simple Event Tickets: EventPrime
Migrator** (`addons/lumaha-set-eventprime-migrator`, released as its own
`lumaha-set-eventprime-migrator-<version>.zip`). It isn't part of the main plugin. Install and
activate it next to the main plugin, run the command, check the result, then deactivate and
delete it. The copied events and bookings stay.

Run this with WP-CLI, on a staging copy first:

```sh
wp lset migrate-eventprime --dry-run                      # what it would do; saves nothing
wp lset migrate-eventprime --report=/tmp/lset-report.csv  # the real run
```

It copies venues, checkout fields, events, ticket categories (as ticket groups), tickets,
bookings and attendee names. It only reads EventPrime's data and never changes it or any
WooCommerce order. Each copy remembers its EventPrime id, so running it again updates what it
made last time rather than making duplicates. `--from=2026-01-01` limits it to events from
that date.

At the end it prints, for every ticket, how many EventPrime says it sold and how many the new
bookings add up to, plus any warnings (for example dates where EventPrime's own timestamp is
an hour out, or bookings with no Woo order). The dry run needs InnoDB tables, which is the
WordPress default.

These stay in the main plugin, because they matter after the migrator is gone: old orders keep
their EventPrime line details, and with EventPrime switched off those show as
"Tickets: 2 × Child". Copied bookings follow their order if it's later cancelled or refunded.
Links in the old `/events/?event=123` form redirect to the copied event.

## Development

Needs PHP 7.4+, Composer, and MySQL/MariaDB.

```sh
composer install
# Quick local site (Docker):
npx @wordpress/env start          # http://localhost:8888, admin / password
npx @wordpress/env run cli wp eval-file wp-content/plugins/lumaha-simple-event-tickets/bin/seed-demo.php
```

### Running the tests

The tests use the WordPress test suite with WooCommerce (HPOS on). Point them at a WordPress copy,
an unzipped WooCommerce and an empty database:

```sh
WP_CORE_DIR=/path/to/wordpress WC_DIR=/path/to/woocommerce \
WP_TESTS_DB_NAME=wordpress_test WP_TESTS_DB_USER=root WP_TESTS_DB_PASS=root \
vendor/bin/phpunit
```

GitHub Actions runs them on every pull request (PHP 8.3 + latest WooCommerce, PHP 7.4 + an older one).

### Coding standards and Plugin Check

`vendor/bin/phpcs` checks escaping, sanitising, nonces, SQL, translations and PHP 7.4 compatibility
(rules in `phpcs.xml.dist`; warnings fail too). GitHub Actions runs it on every pull request.

Before a WordPress.org release, also run [Plugin Check](https://wordpress.org/plugins/plugin-check/)
on the WordPress.org build: `bash .github/scripts/build-zip.sh --wporg`, copy
`dist/wporg/lumaha-simple-event-tickets` into a test site's plugins folder and run
`wp plugin check lumaha-simple-event-tickets`. It should report no errors. The warnings left are
direct queries on the plugin's own tables and table names in SQL (they come from `$wpdb->prefix`).

### Releases

Bump the version in the plugin header, `LSET_VERSION`, `LSET_Plugin::VERSION` and readme.txt's
`Stable tag` (the build fails if they differ), add a changelog entry to readme.txt, then push a tag like
`v0.3.0`. The Release workflow builds the zips and publishes them; sites installed from GitHub see the
update in Dashboard → Updates.

Each release has three zips:

- `lumaha-simple-event-tickets-<version>.zip`: the GitHub build, which updates itself from GitHub releases.
- `lumaha-simple-event-tickets-<version>-wporg.zip`: the WordPress.org build. Same folder name, but without
  the GitHub update checker, the `Update URI` header and README.md (WordPress.org plugins may only update
  from WordPress.org). This is the zip to submit for review. `build-zip.sh --wporg` fails if anything about
  the updater is left in it.
- `lumaha-set-eventprime-migrator-<version>.zip`: the one-off EventPrime migrator (not on WordPress.org).

### WordPress.org

- Slug and text domain: `lumaha-simple-event-tickets`, the same as the plugin folder, so a site can move
  from the GitHub build to the WordPress.org one by deleting and reinstalling without losing data (data is
  only removed on delete if *When the plugin is deleted* is ticked in Settings).
- readme.txt is the WordPress.org page. The upgrade notice must stay under 300 characters.
- `languages/lumaha-simple-event-tickets.pot` is the translation template (refreshed by the build when
  WP-CLI is installed). Translations themselves come from translate.wordpress.org.
- Listing images (banner, icon, screenshots) go in `.wordpress-org/`, which isn't shipped in the plugin.

## Licence

GPL-2.0-or-later, the same as WordPress: see [LICENSE](LICENSE). The QR code maker in
`includes/class-lset-qr.php` follows Project Nayuki's QR Code generator (MIT); its notice is kept at the
top of that file.

The door check-in page reads QR codes with [jsQR](https://github.com/cozmo/jsQR) 1.4.0 (Apache License
2.0) on phones that have no built-in barcode reader (iPhones). It's in `assets/vendor/jsQR.min.js`, with
its licence in `assets/vendor/jsQR-LICENSE.txt`, and only loads on that page.
