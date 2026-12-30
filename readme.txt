=== Bita Idea Sync for Mowj and WooCommerce ===
Contributors: bitaidea
Tags: woocommerce, mowj, accounting, inventory, invoices
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.0.4
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sync WooCommerce with the Mowj cloud accounting app — products, stock, customers and sell invoices stay in step automatically.

== Description ==

Bita Idea Sync for Mowj and WooCommerce connects a WooCommerce store to a [Mowj](https://mowjapp.ir) cloud accounting shop and keeps both sides in step. Mowj stays the source of truth for the catalog; the plugin reads Mowj's existing API, so no change is needed on the Mowj side.

**From Mowj to WooCommerce**
* Imports categories, products with prices, and product images, with a cursor so later runs only read changes.
* Refreshes stock on its own schedule by re-reading the feed (stock changes do not move the product cursor), updating stock only — prices, names and images belong to the full product sync.
* Moves archived, deleted or off-channel products to draft instead of deleting them — synced data is never deleted.
* Never creates, signs in, or changes WordPress accounts from remote Mowj data.

**From WooCommerce to Mowj (off by default, dry-run first)**
* Creates sell invoices in Mowj for paid orders (next Mowj invoice number saved before sending and reused on retries), tagged with the WordPress sales channel.
* Handles refunds as return-sell invoices or by deleting the original invoice, per your setting.
* Creates new WooCommerce products in Mowj (create-only, with a complete payload; existing Mowj products are never updated from WordPress because Mowj updates are full replacements).
* Creates missing customers as people in Mowj when an invoice needs one.

Every write to Mowj is gated twice: the direction must be enabled **and** writes must be switched from dry-run to live in Mowj → Settings. In dry-run, payloads are logged and nothing is sent.

**Admin and tooling**
* Failed invoices screen with per-order Send to Mowj (or Preview retry in dry-run), pending status and failure details.
* A dashboard with connection status, per-direction metrics (last/next run, outcome counts), mapped catalog totals, quick actions and recent activity.
* Encrypted token storage, per-screen permission checks, and a full sync log with filters.
* WP-CLI commands: `wp mowj sync products|categories|stock`, `wp mowj invoice`, `wp mowj push product`, `wp mowj people create`.
* Works with WooCommerce High-Performance Order Storage (HPOS). Admin screens support community translations through translate.wordpress.org and use the same typeface as Mowj's own reports.

This integration is developed by Bita Idea. It is not affiliated with or endorsed by WooCommerce or Automattic. Mowj and WooCommerce names identify the services it connects.

== External services ==

This plugin connects to the Mowj cloud accounting API to read your shop's catalog and, when you enable it, to write back. The default address is https://api.mowjapp.ir, and you can point it at another Mowj address on the Connection screen. The address must be an https URL (http is accepted only for loopback addresses).

Nothing is sent until you connect: entering your mobile number and confirming the SMS code on Mowj → Connection is the explicit consent that starts the connection, and every later sync runs only while a shop is connected. There is no tracking, no analytics and no update check beyond WordPress's own, and no request is made on activation or on page load.

What is sent to Mowj:

* The mobile number you enter and the SMS verification code, to sign in.
* A device identifier (`mowj-woo-` followed by the first 12 hex characters of the MD5 hash of your site URL), sent with the sign-in request so Mowj can recognise this installation.
* The access token that comes back, on every later request (as a bearer token over https).
* The WordPress version and the plugin version, in the User-Agent header.
* Shop, product, category and image data the sync reads.
* Only when you switch the relevant direction to live: customer name, mobile number, email and billing address (to create/find the person an invoice is issued to), order items with quantities and prices (sell and return invoices), and new product data (create-only product push).

The access token is stored on your site encrypted (AES-256-GCM) and is removed when you disconnect the shop. Sync logs are stored only in your WordPress database. Mowj does not publish a terms-of-use or privacy-policy page to link here; the service is operated by Bita Idea — contact Mowj support for the current terms.

== Installation ==

1. Prepare WordPress 6.2+, PHP 8.0+ with OpenSSL/AES-256-GCM, and active WooCommerce 7.0+. Back up the database and uploads. Ensure outbound HTTPS to the Mowj API and image hosts, writable uploads and sufficient disk space.
2. Upload the ZIP through Plugins → Add New → Upload Plugin, or copy the folder to `/wp-content/plugins/mowj-woo/`, with `mowj-woo.php` directly inside it. Activate Bita Idea Sync for Mowj and WooCommerce. No Composer, Node.js, environment file or manual database migration is needed.
3. Open Mowj → Connection, enter the API address (default `https://api.mowjapp.ir`) and mobile number, confirm the SMS code, choose the correct shop and test the connection. Resolve missing permissions before importing.
4. The Mowj account needs: `view-product`, `add-product`, `update-product`, `view-people`, `add-people`, `update-people`, `view-invoice-sell`, `add-invoice-sell`, `delete-invoice-sell`, `view-units`.
5. Review Mowj → Settings. Products default to Mowj → WordPress every 15 minutes; stock refresh defaults to every 30 minutes. People and invoices are off. Writes to Mowj remain dry-run until reviewed and switched live. Dry-run does not prevent imports from changing WordPress. Images and the store-channel publication filter default on; archived/deleted/off-channel products become drafts.
6. Configure production scheduling as described below before starting a large import.
7. Choose Sync products now on Settings or the Dashboard. Check WooCommerce → Status → Scheduled Actions (search `mowj_woo`) for automatic completion, and Mowj → Logs for counts and errors. Verify sample prices, currency, stock, categories, drafts and images. Wait another configured interval and confirm a new automatic run.
8. Review dry-run payloads, customer/order mappings and refund behavior before enabling optional writes. Live invoice writes affect accounting and can affect wallet balances; product writes are create-only.

**Production scheduling**

The buttons queue work in WooCommerce Action Scheduler (group `mowj-woo`). WordPress's default cron depends on visits and working HTTP loopback requests. For reliable production execution, ask your host to run PHP directly every minute as the site's filesystem user, using the correct PHP version.

Example crontab — replace the PHP binary and WordPress directory with actual hosting paths:

`* * * * * /usr/bin/php /home/ACCOUNT/public_html/wp-cron.php`

In a hosting Cron Jobs panel, select every minute and enter just the command without the five schedule fields. Inspect command output to confirm it works. Only after the server task is confirmed running, add `define('DISABLE_WP_CRON', true);` before the stop-editing line in `wp-config.php` (edit any existing definition instead of duplicating it). Keep the server task enabled.

Direct PHP cron bypasses the HTTP request needed to trigger WordPress cron; it does not repair underlying loopback or REST API failures. See [WordPress server cron instructions](https://developer.wordpress.org/plugins/cron/hooking-wp-cron-into-the-system-task-scheduler/).

**Installation troubleshooting**

* Overdue Pending actions with only “action created”: inspect server cron output and Tools → Site Health. If manual Run succeeds, investigate the automatic queue trigger. Avoid repeatedly clicking sync buttons while the queue is blocked.
* Failed loopback / unexpected REST API result: expand the Site Health warning and ask the host to investigate its exact DNS, TLS, firewall/WAF or authentication error.
* Action Scheduler migration in progress: allow migration to finish with a working cron. If it persists, inspect WooCommerce logs and failed actions; do not delete queue tables or migration options.
* Completed actions but missing data: inspect Mowj → Logs; completion alone does not guarantee every item succeeded. Check directions, shop access, publication filter and pending image jobs.
* No schedules: confirm WooCommerce, shop connection and enabled direction, then visit Mowj → Settings.
* Salts changed or site moved with different salts: reconnect the shop because the encrypted token can no longer be read. Never include credentials or tokens in support requests.

== Frequently Asked Questions ==

= Does the plugin change anything in Mowj? =

Only when you enable it. People creation, sell invoices and product creation are off by default and run in dry-run mode (payloads logged, nothing sent) until you switch them live in Mowj → Settings. Reading is always read-only.

= What happens to products that are removed or archived in Mowj? =

They are set to draft. The plugin never deletes products or categories it imported.

= Can I run the first import from the command line? =

Yes. `wp mowj sync products --full` reads every page in one process, which is faster for a large catalog. See the other commands in the plugin's runbooks.

= What if I switch to a different shop? =

Products are matched on the Mowj product id **and** the shop id. Customer mapping reads require the connected shop; WordPress accounts are never imported. Review customer mappings and the fallback person before switching shops.

= Does it work with WooCommerce's high-performance order storage? =

Yes, the plugin declares compatibility with HPOS.

= What data leaves my site? =

Only what the External services section lists, and only after you connect with an SMS code. There is no tracking or analytics.

== Screenshots ==

1. The Mowj dashboard: connection status, per-direction metrics, quick actions and recent activity.
2. Settings with the sync status strip and per-direction controls.
3. The sync log with filters and pagination.

== Changelog ==

= 1.0.4 =
* Use Mowj's next available invoice number and save it on the order before sending.
* Reuse saved numbers on retries; recover verified invoices without a duplicate send.
* Keep uncertain sends blocked for reconciliation and bind numbers to shop/year.
* Show the saved number on failed invoices; refund mappings remain separate.

= 1.0.3 =
* Encode invoice lookup filters correctly and check draft-number conflicts before sending.
* Verify exact shop/type/order markers before adopting an issued invoice; stop ambiguous lookups.
* Handle duplicate refund races and display historical Unicode log context readably.

= 1.0.2 =
* List failed sell invoices and queue individual manual retries with dry-run previews.
* Bind invoice attempts to their shop, serialize sends, and reject stale shop/mode changes.
* Verify refund parent and shop context before remote operations.

= 1.0.1 =
* Rename the plugin and translation domain for directory submission.
* Remove inbound WordPress account creation and updates, including legacy jobs.
* Retain PHP 8.0 compatibility and use WordPress.org language packs.
* Cache repeated diagnostic reads within each request, invalidate log caches on writes, and bind the uninstall table identifier.

= 1.0.0 =
* First public release.
* OTP connect wizard with encrypted token storage and shop selection.
* One-way catalog sync from Mowj (categories, products, images) with cursor, run lock and interrupted-run recovery; stock-only refresh on its own schedule.
* People sync from Mowj to WordPress users (matched by mobile); gated person creation in Mowj with duplicate detection.
* Sell invoices for paid orders with deterministic codes and idempotency pre-checks; refunds as return invoices (including amount-only refunds) or deletions; create-only product creation in Mowj.
* Write-safety defaults: WordPress → Mowj directions off, writes in dry-run mode until reviewed.
* Dashboard with metrics and status, settings screens, filtered sync logging, and WP-CLI commands.
* English and Persian (fa_IR) admin translations; HPOS compatible.

== Upgrade Notice ==

= 1.0.0 =
* First public release on WordPress.org. Connect your Mowj cloud accounting shop from Mowj → Connection; write-backs stay in dry-run until you review them in Mowj → Settings.
