# Super Store POS Backend

Laravel 12 and MySQL for the POS catalog and management pages. Accounts are created from the command line, not by public sign-up. A separate opt-in seeder provides a local demo account. Authenticated users can use the register and all four management sections in this MVP; there is not yet a separate cashier role. Orders can be saved to MySQL and viewed in Orders. Saving a draft does not change inventory. Finalizing a sale records cash tender and deducts stock in the same transaction; the app does not charge customers. Finalized sales cannot be edited.

## Setup or upgrade

For the full two-repository walkthrough, see [Project setup (Windows / XAMPP)](https://github.com/kamildstech-star/super-store-frontend#project-setup-windows--xampp). It covers MySQL, local login, demo data, the first sale and common setup errors. The backend quick start is below.

Requirements: PHP 8.2+ with PDO MySQL and Laravel's standard extensions, Composer, and MySQL 8.x.

1. Run `composer install`. For a new setup, copy `.env.example` to `.env` and fill in the MySQL settings. On Windows: `Copy-Item .env.example .env`. If you want a local MySQL container, set a development password and run `docker compose up -d --wait mysql`.
2. For a new setup only, run `php artisan key:generate`. Do not rotate an existing app key to apply this update.
3. Run `php artisan migrate`. This preserves existing data and backfills unique random four-digit internal codes. On an empty demo database you can additionally run `php artisan db:seed` for the sample catalog. Do not run demo seeds against real inventory.
4. Create an account using `php artisan pos:create-user you@example.com` and enter the display name and password when prompted.
5. Run `php artisan serve --host=127.0.0.1 --port=8000`. In the matching frontend folder run `npm ci` and `npm run dev`. Open `http://127.0.0.1:4173` and sign in.

### Optional local demo login

On a local demo database only, set `APP_ENV=local` and `POS_DEMO_PASSWORD` (at least eight characters) in your private `.env`. Run `php artisan config:clear`, `php artisan migrate`, then `php artisan db:seed --class=PosDemoUserSeeder`. Log in with `admin@demo.com` and the password you set. The seeder skips non-local environments, is not part of the default `db:seed`, and does not reset an existing account's password. Do not deploy a database containing this demo account.

A four-digit string allows `0000` through `9999`, including leading zeros. The code is unique and editable, and is generated when omitted on creation. Barcodes are separate, optional, unique strings. The original SKU remains stable. Fresh demo products receive `DEMO-0001` through `DEMO-0016` for manual lookup tests; replace those with the actual printed barcodes before scanning. Reseeding will not overwrite edited product codes or other product changes.

Products can be archived and restored via **Available in POS**. Categories, units, and suppliers can be deleted only when no product references them, including archived products. This protects existing references; reassign the product before deleting its old category, unit, or supplier. Supplier details are not exposed by the cashier catalog endpoint.

**Product prices:** `retail_price_minor` is the regular shelf price and `price_minor` is the default POS sale price. Both are integer paisa. The price migration copies existing sale prices into the new retail field without changing sales or order snapshots. Older API clients can still send just `price_minor`: the server preserves an existing retail price or initializes it from the sale price for a new item.

**Product images:** Optional JPG, PNG or WebP, up to 2 MB and 4096 × 4096 px. Upload as multipart `image` with the normal product create request; for an edit with a file, send multipart POST with `_method=PUT`. To remove the image, send `remove_image: true` with the normal edit fields. Files live under `storage/app/private/pos-product-images`; Laravel must be able to write there. Back up this folder along with MySQL. Images are served through the authenticated POS API; no `storage:link` is needed. PHP must have Fileinfo enabled, with `upload_max_filesize` at least 2 MB and `post_max_size` larger than that.

## API and deployment

- `GET /api/pos/auth/session` returns the current user (or null) and a CSRF token.
- `POST /api/pos/auth/login` and `POST /api/pos/auth/logout` require that token in `X-CSRF-TOKEN` and cookies.
- `GET /api/pos/management/{resource}` lists records. It and `GET /api/pos/orders` accept `page`, `per_page` (1–100, default 15), and `q`. They return `data` and `meta` with the current/last page, row range and total. `GET /api/pos/management/options` supplies lightweight product form lookups.
- The catalog, management and orders endpoints require an authenticated session. JSON write requests also require the CSRF token.
- `POST /api/pos/orders` saves the register order. `GET /api/pos/orders` lists orders with server-side pagination and search, and `GET /api/pos/orders/{id}` shows the saved line details and an edit revision. `PUT /api/pos/orders/{id}` updates that same order if the revision still matches. It does not change the original cashier or create a second order.
- The dev server proxies `/api/pos/*` to Laravel. For deployment use HTTPS, serve Vue and proxy POS API requests on the same origin, and set `SESSION_SECURE_COOKIE=true`. Keep the Laravel `.env` private. Treat this as a single-store MVP until separate cashier/manager roles and account recovery are in place.

Run `php artisan test` for the automated feature tests (in-memory SQLite by default). For MySQL tests, prepare a separate empty database ending in `_test`, and run the suite with `DB_CONNECTION=mysql`, `DB_DATABASE=super_store_test` and your test credentials. The test suite refuses to run migrations on a MySQL database without this suffix.


## Inventory and finalized checkout

Run `php artisan migrate` before using the matching frontend. The checkout migration preserves existing orders and stock. Older cash receipts have no recorded cash tender or change. For a fresh installation, enter real opening quantities before finalizing sales; demo seeders do not add stock balances.

- `GET /api/pos/inventory` lists active and archived products and balances, with normal paging/search, optional `status=active|archived`, and `low_stock=1`.
- `POST /api/pos/inventory/{product}/movements` takes a UUID `request_id`, movement type, quantity and reason; supplier receipts also require a supplier. Stock history is paginated at the same path with GET.
- `PUT /api/pos/inventory/{product}/threshold` sets a per-product low-stock quantity.
- `POST /api/pos/checkout` finalizes a new cart using its draft fields and `payment_method`. `POST /api/pos/orders/{id}/checkout` also requires the draft edit revision and a UUID `checkout_id`. New sales require `payment_method: cash` and integer `cash_received_minor` in paisa, at least the server-calculated order total. Older non-cash receipts remain readable; only exact replays of an already-finalized non-cash checkout are supported.
- `GET /api/pos/orders/{id}` has the saved line, payment, finalization, cashier, and tender details used by the receipt. `change_minor` is computed from recorded tender and the immutable finalized total.
- Replay the exact submission on a timeout, with the same `request_id`, `checkout_id`, or draft PUT `update_id`. Replaying a successful checkout does not deduct stock again. Reusing a key with different contents returns a conflict; check Orders before creating a new sale.
- These endpoints are for the single-store MVP. Separate manager permissions are not enabled. Only trusted staff should have accounts.

## Daily Sales Report

`GET /api/pos/reports/sales` is authenticated. Use `period=today` (default), `period=yesterday`, or `period=custom&from=YYYY-MM-DD&to=YYYY-MM-DD` (inclusive, up to 366 days), optionally with `cashier_id`, `page` and `per_page`. Dates use Pakistan time; sales are matched by finalization time and assigned to the finalizing cashier, not the draft creator.

Totals cover the full selection, not just the current detail page. Gross uses the stored line quantities and pre-discount unit prices; discounts are gross less finalized order totals. Amounts are strings in PKR minor units to preserve integer precision. The payment breakdown retains historical payment methods. Drafts are excluded. Posted refunds are assigned to the Pakistan date and the cashier who posted them, even for a sale from an earlier day or a different cashier. Net sales are finalized sales after discounts minus posted refunds. With `kind=refunds`, the detail pages show refund receipts; the summary still covers both event types. A refund-only date can have negative net sales.


## Cash refunds and drawer reconciliation

Run `php artisan migrate` for migration `2026_11_27_000008`, then use the matching frontend. The migration is additive. Do not reseed or run `migrate:fresh` on a live store. Existing sales and inventory are preserved.

- A finalized cash sale can have several partial refunds, up to its original sold quantities. Archived, missing, or incompatible stock may be refunded without a restock. Refund rounding allocates the original paid line total across returns; the original sale is unchanged. Historical card, bank transfer, and unrecorded payments are not converted to cash refunds.
- Use GET `/api/pos/orders/{id}/return-options` for remaining quantities and allowed increments, POST `/api/pos/orders/{id}/refund-preview` for the amount and its quote, and POST `/api/pos/orders/{id}/refunds` to submit the same lines with the quote, a reason, and a UUID `request_id`. Each line has its original zero-based `line`, integer `qty_milli`, and boolean `restock`. GET on that order's refunds lists the receipts; `/api/pos/refunds/{id}` reads one.
- Current terminals reserve a UUID using POST `/api/pos/cash-recovery` before recording a refund, drawer opening, manual movement or drawer close. GET on that path finds the signed-in operator's unresolved or unacknowledged action; GET `/api/pos/cash-recovery/{id}` reads that reference only for its owner. The ledger write and its recorded recovery state commit together. POST to the reference with `action: close` fences an unposted attempt under the same drawer lock, or returns the original result if it won the race. `action: acknowledge` removes a confirmed result from the active lookup but does not delete its reference. Legacy clients retain exact replay by their original write UUID. These endpoints require the cash-attempt migration.
- The drawer is a single shared register. An open cash shift is required by default from the first new checkout or cash refund. New entries must carry the active `cash_session_id`. Previously unassigned sales and refunds stay in reports and are not backfilled into a drawer. The optional `POS_REQUIRE_OPEN_CASH_SHIFT=false` only restores untracked behavior before the first shift, for a disposable legacy test installation. A parked order joins the shift where it is finalized. A shift can span dates and staff logins.
- Under `/api/pos/cash-drawer`, GET status and `/history` show current/closed balances, POST `/open` creates a shift, GET/POST `/{session}/movements` list/record manual cash in or out, and POST `/{session}/close` takes counted cash and the latest displayed `revision`. Write requests use UUID `request_id` and amounts in paisa. Cash sales contribute their final total, not tender. The close saves expected cash, counted cash and variance. A stale close requires recounting against the refreshed balance.
- For uncertain writes, retry the **exact** request with the original ID. Confirm the receipt and check whether physical cash already changed hands before paying out again. The application records cash; it does not move money.

### Daily order references

Migration `2026_11_27_000009` adds the counter. A new order receives its number on its first successful Park, draft save or direct checkout. All cashiers share the sequence for the Pakistan calendar date, starting with `#0001`. Reopening, checkout of an older draft, and retries keep the original number and business date. Existing numbered receipts from before this migration keep their old ID-based labels. API routes and foreign keys still use the permanent order ID, not the displayed number.

Orders can be searched by number across dates, or by date and number together, for example `2026-11-27 #0001`. The sales report still groups sales by finalization date. The order business date displayed alongside the reference is the date it was first saved.

## Purchase Receiving

Use a supplier invoice or a distinct delivery reference. New submissions with the same nonblank reference for the same supplier return HTTP 409 with `duplicate_supplier_invoice` and the existing `receipt_id`; case and whitespace variants match. A rejected duplicate does not change stock, payments or payable balances. An exact request-ID retry still returns its original receipt. The migration indexes existing references without removing or merging old receipts. Blank references remain optional and have no duplicate check; never post the invoice total again merely to record a separate delivery.

Run the additive `2026_11_27_000010` migration with `php artisan migrate`. Existing product supplier links, receipts, and stock movements are unchanged. Do not reseed an existing store.

- A product's existing optional `supplier_id` is its **preferred supplier**, not an exclusive relationship. Product listings include its supplier name and accept `supplier_id` as a filter. Supplier listings include a count of linked products (including archived products).
- `POST /api/pos/purchases` posts a supplier delivery. It accepts a UUID `request_id`, a `supplier_id`, optional `invoice_reference` and `note`, and 1–50 distinct product lines. Each line specifies `product_id`, the expected `unit_id`, positive `quantity_milli` (thousandths of the stock unit), and nonnegative `unit_cost_minor` (PKR paisa per stock unit). Quantities must match unit precision. Each line cost is rounded half up to the nearest paisa before totaling.
- Posting adds all stock and corresponding inventory ledger entries in one transaction. A rejected receipt changes nothing. Retry an uncertain post with the original request ID and identical values; the same clerk gets the original receipt without adding stock again. Posted receipts are immutable and capture supplier, product, unit and staff at posting time.
- `GET /api/pos/purchases` accepts `supplier_id`, `q` (receipt number, supplier name, or invoice), `page` and `per_page`. `GET /api/pos/purchases/{id}` returns saved lines and costs. `GET /api/pos/purchases/products` feeds the active product picker. Inventory history links new stock movements to the purchase receipt. The original single-product receiving API and its historical movements remain available.
- Receiving records purchase costs and stock. Only a payment explicitly recorded from the cash drawer affects its balance. Receiving does not change POS prices or calculate cost of goods sold.

## Customers

Run `php artisan migrate` to add the optional customer directory and link. Authenticated `/api/pos/management/customers` supports creation, updates, server paging, search by name/email/phone, and archiving. Name is required to create a customer; email and phone are optional. Archived customers are hidden from new selections. No customer is required for a sale.

Order writes accept an optional `customer_id`. When a customer is selected, the server saves their name on the order so historical receipts do not change when the directory is edited or archived. Drafts can keep, change, or clear the selection. Existing order names and retry references remain valid. No customer email or phone is printed.

## Store settings

Run `php artisan migrate` for the store profile and receipt branding snapshots. Authenticated `GET /api/pos/settings` returns the current profile, revision, fixed currency, and fixed timezone. `PUT /api/pos/settings` requires the revision, store name, and the optional fields `address`, `phone`, and `receipt_footer` (send null to clear). Stale edits conflict rather than overwriting another session. Repeating identical values leaves the revision unchanged.

New finalized sales and posted refunds carry the store details that were in effect when issued. Reprints use that saved snapshot. Pre-migration receipts retain the original “Super Store” presentation. PKR and Pakistan time remain fixed; settings do not alter transaction totals or business dates.

Store Settings also returns `receipt_width_mm` (58 or 80; default 80). PUT accepts this optional field; callers that omit it keep the saved width. The width applies to current printing and is separate from the immutable brand details on issued receipts.

### Inventory alerts

Authenticated `GET /api/pos/inventory/alerts` returns `alert_count` and `out_of_stock_count` for active products only, across all pages. The first count includes stock at or below its threshold and includes all out-of-stock products (even with a threshold of zero). The second count is the out-of-stock subset. The response is not cached. No migration is needed for this endpoint.

### Supplier payments

Run the additive supplier payment migration before using the matching frontend. A new purchase receipt tracks its explicit payment balance; an older receipt has unknown payment status and is excluded from supplier payable totals. Do not assume those receipts are unpaid or paid.

- `POST /api/pos/purchases` may include `payment` with `amount_minor`, `source` (external or drawer), optional `note` and `cash_session_id` for drawer payments. Stock, receipt and initial payment commit together.
- `GET/POST /api/pos/purchases/{receipt}/payments` lists or records installments. POST also requires an original UUID `request_id`. Amounts are positive integer paisa and cannot exceed the outstanding balance.
- `GET /api/pos/suppliers/{supplier}/payments` returns tracked cost/paid/balance totals, the count of untracked older receipts, and paginated payment history. Supplier lists show tracked balances.
- Drawer payments require the same active shift and enough expected cash. They create a linked cash-out entry and invalidate stale closing counts. Payments outside the drawer leave it unchanged. These endpoints record payments only and do not transfer money. If a response is uncertain, retry the exact request and check whether cash already changed hands before paying again.

## Backup and restore

Use the [backup and isolated restore runbook](docs/backup-and-restore.md) to capture the
MySQL/MariaDB database and private product images together. The read-only
`pos:recovery-manifest` command verifies a restored copy against the source without
exposing business rows in the verification output.

### Gross margin and inventory costing

- New Purchase Receiving receipts add the actual line acquisition cost to a moving weighted-average pool. Checkout snapshots allocated cost; current cost and future receipts cannot rewrite old sales.
- Existing positive stock is unvalued until its verified **total acquisition cost** is recorded in **Inventory → Verify stock cost**, with a count/evidence reference. This entry is audited; it changes neither units nor cash. A positive manual adjustment without cost (or restocking a legacy sale whose cost is unknown) makes the combined pool unvalued. Depleting it to zero resets the pool; the next priced purchase can then establish known cost.
- A resellable refund reverses a proportion of the original sale's cost on the refund posting day. A non-restocked refund reduces revenue only. Older transactions and unknown-cost lines are excluded from the known-cost margin and marked **Partial**. This is a gross margin before operating expenses and inventory write-off adjustments, not net profit or drawer cash.

Enable the optional loopback-only **Settings → Backup & Restore** button using the [local setup instructions](docs/backup-and-restore.md). The manual cold backup remains available and is preferred for large or networked stores.

### Sales report totals migration

When deploying the sales-report optimization to an existing database, stop the
POS API before running `php artisan migrate`, then restart it. The migration adds
a nullable gross-total snapshot and backfills finalized sales in batches from
their original saved line items; no current catalog prices are used. Drafts stay
unchanged. On large databases allow time for the one-time backfill. If it is
interrupted, rerun the migration. No reseed or frontend build is required.

### Checkout recovery and tracked drawer outflows

Deploy and migrate the backend before updating the register. Updated registers
reserve a checkout attempt before finalizing payment. Attempts belong to the
signed-in operator and contain only the identifier, state, and order links;
the server does not store a second copy of the checkout payload. A committed
attempt remains visible after re-login until its receipt is reviewed. An
unrecorded attempt can be closed; a delayed request cannot finalize a closed
attempt. Existing pre-update sales remain accessible from Orders.

Cash-out, tracked cash refunds, and drawer-funded supplier payments must fit the
expected cash in the active shift. When necessary, record real cash-in before a
payout. This does not rewrite old drawer totals or change outside-drawer
payments. An already-recorded payout can still be replayed safely.

## Udhar Khata

Use **Cash**, **Udhar**, or **Cash + Udhar** at checkout. A real, active
customer is required for either Udhar option. A full-credit sale has no drawer
effect; a mixed sale records only the cash portion in the active shift. The
full finalized sale still deducts inventory and appears in sales. Keep both
repos on their matching versions and run `php artisan migrate` before starting
the frontend.

Use **Udhar Khata** to search for an existing customer, view bills and due
dates, enter a verified opening balance, or collect cash against oldest
unpaid bills first. Collect only against outstanding debt, and do not record
a second drawer movement manually. On an uncertain connection, check or
retry the original entry; do not create another payment.

A return reduces the linked bill's unpaid amount before counting any cash
refund. Review the split before posting. Opening balance reversals require a
reason and no payments still applied; reverse applied collections first.
A collection reversal restores the original bill allocations, records the
corresponding cash out in the current shift, and is blocked if it would
overstate a bill after a return. Do not reverse a collection unless the cash
has been returned or the original recording requires a matching drawer
correction.

Sales and Returns CSVs keep their original columns and append actual cash and
credit portions. Reports uses the selected PKT dates for new credit and
collections but shows **current** outstanding debt. Collections are not sales.

**Hide or enable Khata:** Use **Store Settings → POS modules → Udhar Khata**
and save. It is on by default to preserve existing installations. Turning it
off hides the module and stops new credit sales and ledger writes. It neither
clears balances nor changes receipts, report history, cash totals or the
ability to return existing credit sales. Turn it on again to resume managing
balances. Run the matching backend migration before changing the switch.

### Market Select online catalog

Run `php artisan migrate` to add the storefront tables (no reseed). In POS Products, edit an active product with a whole-piece or fixed-pack unit, enable **Publish online**, and save. Existing products are hidden by default. The public `GET /api/store/catalog` route uses the POS Sale Price and exposes only published product details, a stock-available flag and an optional re-encoded thumbnail. Enable PHP GD for photos. POS access and its private catalog routes are unchanged. To test online, set `NUXT_STOREFRONT_DEMO=false` and `NUXT_POS_API_BASE=http://127.0.0.1:8000` in POS-Store.

The register uses sellable stock (physical minus reserved); stock movement history continues to record physical quantities. Internal reservation/release operations acquire the same product row locks as stock movements and never create sales or drawer transactions. No public order, reservation or checkout write route is enabled. Do not use the reservation service from an external integration until an order lifecycle can release holds on cancel/expiry and turn them into physical movements at dispatch.

### Customer account and COD rehearsal

The checkout milestone is intentionally **local/test only**, disabled by default even though the browse catalog still works. Pull both repos, then run `php artisan migrate` against a disposable database. Do not reseed your existing POS database. Add these to the Laravel test instance's `.env`, clear any config cache with `php artisan config:clear`, and restart Laravel:

```dotenv
STORE_CHECKOUT_ENABLED=true
```

Use `APP_ENV=local` or `testing`; production cannot enable these routes. In POS open **Settings → Delivery Zones & Checkout**. Add an active synthetic test area and fee, then turn on **Accept new COD orders** and save. There is no default area or fee. The previous single-city environment values no longer configure delivery. Start `php artisan schedule:work` in a separate terminal during the rehearsal. It runs `storefront:expire` every five minutes to release unconfirmed reservations that are over one hour old. That command can also be run manually. Running it before the due time leaves valid orders alone.

Customer accounts and sessions are separate from staff and Khata. COD places a pending online order and a single reservation on POS stock. It makes no walk-in sale, stock deduction or cash drawer entry. Place-order retries use the same attempt ID. Staff can fulfill orders from POS Online Orders. Password recovery is an optional local setup; email verification and public rollout are separate. Do not use real customer PII in the rehearsal or deploy this mode publicly.

### Rehearse Online Orders fulfillment

Pull the current backend and POS frontend and apply migrations to the local test database from checkout rehearsal. No reseed is needed. Place one synthetic COD order on POS-Store and sign into the counter POS. Select **Online Orders** (truck icon), search by the order reference, and open the detail. Confirm before the deadline, mark packed, then mark dispatched only when the parcel is physically handed over. Courier and tracking reference are optional text. Print the packing slip using the order's saved delivery address. Mark delivered only after delivery is confirmed.

The hold survives confirmation and packing. Dispatch converts it into a single inventory movement per line under the same transaction; retrying does not deduct twice. Pre-dispatch cancellation requires a reason and releases stock; expired pending holds are released by the existing scheduler. Delivery does not record cash, close a drawer, or create a counter sale. Failed delivery, returns and COD settlement are recorded separately below.

### Failed deliveries, physical returns and COD settlement

In **Online Orders**, mark a dispatched order **Delivery failed** with a reason. This does not change stock or cash. When the parcel comes back, use **Receive returned items** with a warehouse slip or other unique receipt reference. Record the received count and the sellable count per line. Multiple receipts are supported; damaged items need a note and are not restocked. The status becomes Returned when all units are physically accounted for. A delivered order is not eligible for this failed-delivery path, which does not issue refunds.

In a **Delivered** order, use **Record courier collection** for actual customer cash and explain any short collection. Use **Record remittance** only when the store actually receives a payout or verifies withheld fees/tax on a statement. Enter the statement or receipt reference, net cash, and amounts actually withheld. Do not re-enter prepaid booking fees as withheld deductions. Partial payouts reduce the courier balance until it is zero. The customer's collection shortfall is separate from the courier balance. Entries are append-only and identical retries under the same reference do not post twice. This is a per-order COD reconciliation record, not an automatic order refund, a payment transfer, or a POS drawer posting.

### Rehearse storefront Forgot Password locally

1. Pull the Laravel backend and POS-Store and migrate a disposable local MySQL database. For testing sign-in as well, enable local customer accounts as above. Recovery has no separate feature switch and is independent of COD/account preview. In Laravel's **local** `.env` add:
   ```dotenv
   STORE_PASSWORD_RESET_ORIGIN=http://localhost:3000
   ```
   Use the storefront's actual origin (no path). Only HTTPS origins or local/test HTTP loopback are accepted. Set the trusted origin and SMTP configuration in each environment; do not set a production server to local mode. The release guard for sign-in and COD is unchanged. A loopback link only works from the machine running the storefront.
2. Set Laravel's SMTP settings (`MAIL_HOST`, `MAIL_PORT`, `MAIL_FROM_ADDRESS` and SMTP credentials/TLS as appropriate). For a local mail catcher use its address/port and a synthetic customer; do not copy secrets into Git. Reset messages explicitly use the `smtp` mailer, not the log mailer. The worker and Laravel web server must use the same database and app key.
3. Run `php artisan config:clear`, restart Laravel, and run `php artisan queue:work database --queue=storefront-passwords --tries=1` in another terminal. On Windows keep that terminal open while testing. Continue running the existing scheduler for token cleanup and inventory hold expiry.
4. Open **Sign In → Forgot password?**, request a link for your synthetic customer, open it from your own test mailbox or mail catcher, and set a new password. The token expires after 30 minutes, works once, and revokes all previous storefront sessions for that account. It does not touch staff or Khata accounts. A fresh request replaces the earlier link after a two-minute cooldown. The public response does not confirm whether the account exists.

If no email arrives, check the dedicated worker, its failed job status, SMTP config and your test mailbox. Requests older than five minutes in the queue are skipped rather than sending stale links. No real email send or public launch is required to run the feature tests.

#### XAMPP/MariaDB: migration 000029 reports SQLSTATE 1067

Pull the latest backend and rerun `php artisan migrate`. The same pending migration now uses explicit datetime columns for reset issuance and expiry; it does not rely on legacy implicit timestamp defaults. Do not run `migrate:fresh`, roll back earlier migrations, or disable strict SQL mode. A database where the migration already succeeded does not need to rerun it.

#### Delivery settings and pause

New-order intake starts paused. Managers can create, edit or disable service areas without editing .env for each fee. Disabling the last area pauses checkout. A legacy saved address needs the customer to select an active area before their next order. Old orders keep the zone, address, fee and estimate they accepted (or their original legacy city if no zone was stored). A fee/estimate change or disabled area invalidates an uncommitted quote before stock is held. The pause is separate from STORE_CHECKOUT_ENABLED: existing accounts, My Orders, committed retry/recovery and fulfillment keep working. Reopening the switch does not enable the production preview gate.

### Online COD close and delivered-order refunds
After updating all three projects, run the new Laravel migration before restarting.
In POS → Online Orders → COD daily close, choose a Pakistan date range. Activity is
grouped by posting date, not the day a bank credited the payout. Opening and
closing courier balances include earlier unsettled collections. Customer refunds
are shown separately and do not alter courier balance or the counter drawer.

For a delivered order with collection recorded, use **Record customer refund**
only after paying the customer outside POS. Enter the amount, actual payment
reference and reason/method. Multiple partial refunds are allowed up to the
recorded collection; retries with the same reference and details are safe.
This does not transfer funds or restock items. Failed-delivery physical returns
remain a separate workflow. At Dispatch, explicitly verify the carrier tracking
code before exposing it to the customer; old unverified codes stay private.
