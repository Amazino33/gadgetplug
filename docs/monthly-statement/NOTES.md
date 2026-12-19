# Monthly Store Statement — carry-over notes

Running notes for the phased build (statement, automatic counts, item-out, customer names).
Each item says which phase owns it and why it was deferred.

## Phase 2 (statement draft) — done

- **Account Close uses Lagos days** (`AccountClose::period()` via `BusinessDate::boundsFor`),
  tested with a sale at 00:30 Lagos. Its two `BusinessDayGuardTest` allowlist entries are gone.
- **Period dates display as Lagos days** everywhere they are printed (settlement statement
  and close pages/PDFs, lists): `BusinessDate::periodStartDate()/periodEndDate()`. Settlement
  statements were already stored with Lagos bounds but printed in UTC, so "1–30 Nov" read
  "31 Oct – 30 Nov". Old closes were stored with UTC-day bounds; an end at 23:59:59 UTC is
  read by its UTC date so both old and new rows print the chosen days.
- **Cash repaid outside the till** is shown per person in the statement's cash summary.
- **Unfinished picker part-payments** are a red flag line (who took it and how, where known).
- **Statement and close documents check the branch** (`SettlementStatementController`,
  `StoreAccountCloseController`), not only vendor + permission.
- **Debt aging for the statement** is `CustomerDebtService::ageing()` (0–30 / 31–60 / 61–90 /
  over 90 by default). The existing `aged()` (≤7 / 8–30 / 31–60 / over 60) is untouched because
  frozen settlement statements carry its buckets.
- **Permission** `view_monthly_statement`: owners, store_admin and inventory_manager by default.
- Code: `app/Services/Statements/` (builder, one class per section, `StatementHealthChecks`
  with one public method per check). Payload is plain arrays (`MonthlyStatementBuilder::VERSION`
  = 1) so Phase 4 can freeze it whole.
- **Archived products stay in the statement** (checked after `750a52d3`, which archives a
  product with history instead of deleting it). Archiving only sets `status = 'archived'`;
  products have no soft delete, and only a product with no history is truly deleted. Nothing
  the statement reads filters on product status, so an archived product with stock or
  movements in the period keeps its stock row, its sales in revenue and cost of goods, and its
  red-flag lines. A stock write-off made while archiving is a hand adjustment
  (reason `archived_write_off`, reference "Product archived"). Tested in
  `MonthlyStatementTest` ("archived mid-month"). Do not add a status filter to statement queries.
- Tools: `php artisan statement:draft {store} [--month=YYYY-MM] [--json]` (read-only);
  local-only demo data `php artisan db:seed --class="Database\Seeders\Demo\ItelHomeNovemberDemoSeeder"`.

## Phase 3 (cash book backfill) — done

- **Handovers are filed by when the cash changed hands**: new `cash_submissions.handed_at`
  (every existing row got its `created_at`, so no live figure moved). Every period query
  on handovers now reads `handed_at`: `StoreReconciliation`, `CashDrawer::cashiersAt`,
  `StoreAccountCloseBalance`, the statement, the sales export, the unremitted-cash alert.
  `created_at` stays "when it was typed in".
- **`source`** is `live` or `backfill`. A backfill has no `expected_amount` (now nullable):
  the book is copied blind. `recorded_by` = who typed it; `submitted_by` = who the book says
  handed it over; `received_by` or `handed_to_name` = who the book says took it;
  `reviewed_by` = the owner who answered.
- **Only the owner confirms, disputes or settles a backfill** (`ResolveCashSubmissionAction`
  → `review()`), never the receiver the book names, and not superadmin. No QR code.
- **A pending backfill does not reduce what a cashier is told they hold**
  (`scopeAgainstBalance`, `EFFECTIVE_AMOUNT_SQL`); confirmed, it does. In the settlement
  and statement it sits in "recorded, waiting to be confirmed", not in the shortage.
- **Which days** (`CashBackfillRules`): before the branch's first live handover (Lagos
  day), or inside a window the owner opened (`cash_backfill_windows`, 1–30 days, can be
  closed early). Never a future day. The same book line twice is refused.
- **Permission** `record_past_handovers`: store_admin, inventory_manager, storekeeper.
  Store-scoped in the action (`StorePermission::authorize`). Handed over by: anyone who may
  submit cash at the branch or has rung a sale there; never the owner.
- **Blank form**: `GET /cash/book-form/{store}/{YYYY-MM}` (A4, one line per Lagos day,
  6 spare lines, sign-off). No system figures on it. Same permission, per branch.
- **Statement**: each cash day has system expected / cash book / recorded live / confirmed
  and `disagrees` (`expected_vs_recorded`, `recorded_vs_confirmed`); `summary.cash.book`
  (entries, pending, disputed, `fully_confirmed`) and `days_disagreeing`. The health check
  lists days whose only handovers are pending backfills as "awaiting confirmation", not missing.
- Local demo: `php artisan db:seed --class="Database\Seeders\Demo\ItelHomeCashBookDemoSeeder"`
  (after the November demo): book lines for 2–6 Nov, three confirmed.
- **Flag — frozen closes.** Account Close works out cash by date window with no carry-over
  between closes. A backfill for a month that already has a frozen close or settlement
  statement does not change it (frozen) and will not appear in a later close either. The
  live monthly statement and Store Settlement page do show it.

## Phase 4 (finalise, PDF, send) — done

- **Final balance** (`final_balance` in the payload; top of PDF page 1 and of the screen):
  - Goods at cost (`StatementGoodsBalance`): responsible for = opening (shelf + with pickers)
    + received (deliveries, transfers in, added by hand); accounted for = sold + sold with no
    cost saved + cost price changes + sent to other branches + written off + with pickers at
    the end + on the shelf at the end; missing = the difference.
  - **Sold = the cost of goods in profit** (`SalesReportService::summary()['cost']` for the same
    days and branch: till, online and picker PICK- sales, less returns, at the cost saved on
    each line). Opening and closing stock are at each product's cost price today: the cost
    batches (`stock_cost_layers`) keep only what is left of each batch now, not what was on
    hand on a past date, so they cannot value stock as at a date. "Cost price changes during
    the month" = over the same sale lines and returns, quantity × today's cost − the saved
    cost; so the box adds up and each line means one thing. Sale lines with no saved cost are
    valued at today's cost on their own line.
  - On the shelf is the stock after approved counts, so the difference equals what the
    approved counts found (`found_by_counts`); `records_gap` is any part that is not from a
    count (picking and stock records disagreeing) and is printed when non-zero.
  - Approved counts only: a settled count line (`verified` / `resolved_by_override`, dated
    by `updated_at` = when the stock was corrected) or a count correction in the ledger
    (`count_adjustment`, `audit_correction`). A count still waiting for a decision is no count.
  - Coverage: `counted` / `partial` (products holding stock that nobody counted are listed
    apart, "missing among them unknown") / `not_counted` ("Not counted yet: missing goods
    unknown", never 0; totals that need it are unknown too) / `no_stock`.
    `partial` and `not_counted` add the PROVISIONAL reason `goods_not_counted`.
  - No approved count in the period but one after it: the goods window runs to the end of
    the first count day after the period, and says so.
  - Products below zero count as negative on the shelf here (the stock section counts them
    as nothing); the amount is printed.
  - Money: expected cash (after till expenses) − confirmed = cash short; split into the
    settlement's unexplained shortage and "recorded, not confirmed yet".
    Total to explain = cash short + missing goods. Profit after missing goods = gross profit −
    (till + other expenses) − missing goods. Owed by customers is shown apart.
- **PROVISIONAL** (`StatementProvisional`, read from the payload): book lines not confirmed;
  data-health problems/warnings (info lines do not count; "stock with no movement record"
  stays a warning); count differences waiting for a decision; tills with unsynced sales;
  goods not counted. Finalising is allowed while provisional; the copy keeps the reasons.
- **Frozen copies**: `monthly_statements` (`FinalisedStatement`) holds `payload_json` exactly as
  frozen, `fingerprint` = sha256 of that text, `finalised_role` (owner | platform_admin),
  version. Finalising again adds version n+1 and stamps the older one replaced; nothing else
  on a row may change (model guard), rows are never deleted. Reference
  `MS-<store>-<YYYY-MM>-v<n>`. A period that has not ended cannot be finalised.
- **Who**: finalise, send and revoke — the vendor owner and the platform super admin
  (`StatementAccess`), from the vendor Monthly Statement page or the admin Monthly Statements
  page (`HandlesStatementCopies`). Managers with `view_monthly_statement` view and download
  only. Confirming cash-book lines stays owner-only (`ResolveCashSubmissionAction::review`);
  the owner may add an optional note when confirming (`cash_submissions.confirm_note`), which
  is shown with the line and frozen with it.
- **Sending**: `StatementSender` interface (channel, normaliseRecipient, send);
  `WhatsAppStatementSender` writes a `delivery_messages` row (`recipient_type = statement`,
  `template_key = monthly_statement_link`, body built in code — no template sync needed)
  and sends it at once through `MessagingService` (driver, pause, test redirect apply). Text:
  branch, period and link only — no figures. Any number; the page shows a confirm step with
  the number as it will be used. Email = another `StatementSender`.
- **Links**: `monthly_statement_links` (`StatementLink`) — one row per send (who, to whom,
  channel, result, message id), never deleted. `/statement/{store}/{token}` and `/pdf`:
  signed, expire with the link (14 days), the link must belong to that branch and to a
  statement of it, revocable (`revoked_at`), opens counted. A link to a replaced version still
  opens it, with "A newer version of this statement exists." on the page and the PDF. An
  expired or altered address shows a "link closed" page (403), not the login page.

## Phase 5a (automatic counts: schedules, branch tasks, QR, codes) — done

Decisions (2026-12-17): one open count per branch, schedules feed it; owner may approve own
count with a required note (5b); super admin view only (5b); reminders lowest priority with a
per-vendor ceiling, to staff active that day (5b); plain approval links (5b); approved-adjustments
line in the daily summary (5b); one-click count only where Stock Take is on (5b); old repair rows
recognised by reference text (5b). Zeelink unchanged: Stock Take ON + old Inventory Count OFF
together, in one step, only when the owner says so.

- **Count schedules** (`stock_take_schedules`, page Inventory → Count schedules, its own
  permission `manage_count_schedules` on top of `manage_stock_takes`): per branch, any number.
  Scope everything / products / aisles / categories; daily / weekly (day) / monthly (date; past
  the month's end = its last day) / every N days; days to finish; dearest first; pause, edit,
  delete (soft). Manual one-off stock takes unchanged.
- **Runs** (`StockTakeSchedules`, `php artisan stock-take:run-schedules`, hourly): once per
  schedule per Lagos day (`stock_take_schedule_runs`, unique schedule + day). Missed days are not
  skipped and not piled up: if the scheduler missed occurrences, the most recent one runs once,
  late (`is_catch_up`, note "Catch-up for …"), its window starting the day it runs. Never for an
  occurrence before the schedule was set up, last edited or turned back on (`counts_from`).
  Every scope becomes a product list. "Everything" = products on the branch's shelf map, any
  stock other than zero at the branch (below zero included), and every non-archived product
  whose home branch it is, even at zero (zero-stock counts find stock with no record);
  categories use the same set. An archived product is counted only while the branch holds
  stock of it (other than zero); at zero it is left out, even if it is on a shelf map.
- **Opening stock and the ledger** (checked 2026-12-17): no screen creates a product with
  stock. The product form has no stock field (starts at 0), Purchases creates at 0 and then
  receives, a linked listing starts at 0; the product import records opening stock as a
  ledgered `stock_adjustment` (reason `opening_stock`). Only code-level `Product::create` with
  `stock_quantity` (seeders, tests) writes a stock row with no ledger row (ProductObserver). No open count at the branch: opens one (`schedule_id` set, scope = the list, or
  the whole branch for "everything"). A count open: the schedule feeds it — products already
  counted in it or already on an open task are skipped, the end date moves out, a list scope
  widens. Tasks of the schedule's "products per task" (default 25), for the branch (`assigned_to` empty), each a Quick count (own
  area, walks the branch) limited to its list (`stock_take_task_products`, `order_by_value`).
  A scheduled count closes itself once no count is with anyone, one was handed in, and nothing
  waits for a decision.
- **Picking up**: anyone with `perform_stock_takes` at the branch sees the task on the phone
  ("for anyone at the branch"); opening it claims it (one conditional update; the next person is
  refused). Every counted line records `counted_by` as before.
- **List counts** on the phone (`pack.task.list`) and server (`isListed()`): a product not on the
  list is refused ("not on this count — skip"); counted-elsewhere products are skipped as usual;
  hand-in asks about the list.
- **Daily target** (`StockTakeTarget`): what is left at the start of today ÷ days left (today
  included), rounded up; a product is done from its first count entry. On track / behind /
  overdue (past the end with products left).
- **Visibility**: banner on every vendor-panel page for anyone with a count waiting ("You have a
  pending stock count at X: N of M done today", Start = the branch QR, or count on this device);
  badge on the Stock Take (phone) menu item; a panel notification to the branch's counters when a
  schedule makes tasks. WhatsApp reminders are 5b.
- **Branch QR** (`stores.stock_take_join_key`, `/stock-take/{shop}/branch/{id}/join`): lists only
  that branch's active counters and staff with a counting code. "New QR for a branch" retires only
  that branch's printed QR. Printable page `/stock-take/{shop}/branch/{id}/qr` (branch name large).
  The shop-wide QR keeps working until the owner presses "Retire the shop-wide QR"
  (`vendors.stock_take_shop_qr_retired_at`); then it never opens again.
- **Staff counting codes** (`stock_take_codes`, Counters → "Counting code for staff"): for staff
  with `perform_stock_takes`, given by someone who manages counters at their branch, shown once.
  Five wrong codes lock for five minutes; every wrong code is in the activity log
  (`stock_take_sign_in`). The owner's WhatsApp on a second lock-out in a day is 5b.
- **Code sessions** (`ConfineCountingCodeSession`, on the web group and every panel): a session
  started with a code (counter or staff) opens only `stock-take.*` routes; the panel redirects to
  Stock Take, other JSON is refused.

## Pulled forward from 5b (2026-12-18): record repairs, and when the counts were

- Checked on production (Itel Home, November): one count day, 14 Nov, 50 corrections, all
  "Audit Override" (old Inventory Count discrepancies a manager decided), net −36 units; the
  other ~100 of the 151 counted products matched. No repair rows.
- **Record repairs have their own type** `stock_repair` (MySQL enum migration
  2026_12_18_100000; `inventory:fix-misdirected-audit` and `products:restore-overwritten`
  write it). Older repairs stay `audit_correction` (ledger never edited) and are recognised by
  reference: "Reversal — Audit #", "Corrected — Audit #", "Restore from overwrite — count #"
  (`App\Support\StockRepairs`). Neither kind is "found by a count": the goods box shows
  "Record repairs (fixing records, not a count)" on its own line, red flags list them apart from
  the old count's corrections, the stock section files them under Other, and they are no
  evidence that a product was counted. Account Close keeps treating them as corrections (not
  goods moving), as before. Builder VERSION 3.
- **The box says when the counts were.** "On the shelf at the end (books, after the counts)";
  the count dates on screen as on the PDF; and "Missing goods are what the counts found on the
  day each product was counted. Anything missing after a product's last count is not known
  until it is counted again."

## Phase 5b (who decides counts, history, reminders, one-click count) — built 2026-12-19, not pushed

Branch `feat/stock-take-5b` (from main 2cf92985). Migrations 2026_12_19_110000 (results
`decided_own_count`, `unexplained_qty`; vendors `stock_take_owner_above`,
`stock_take_whatsapp_daily_limit` default 20; table `stock_take_reminders`) and
2026_12_19_110100 (permission `view_approved_adjustments`, on no default role). Builder VERSION 4.

- **Blind-count hint gone.** `StockTakePack::ceiling(array $units)`: 100, or ten of the biggest
  pack, rounded up to 1/2/5 × 10ⁿ. Nothing about the stock (it was about 3× the stock). The pack's
  products cache no longer turns over hourly.
- **Who decides** (`StockTakeAccess::whyCannotDecide`, used by the approver, the classic page
  and the manager app):
  - managers (`manage_stock_takes`) and the owner, at branches they reach;
  - never a count you made, except the owner, with a required note; the result is marked
    `decided_own_count` ("approved own count" in the history and the manager app);
  - "Differences above ₦X need the owner" (`vendors.stock_take_owner_above`, off when empty;
    Stock Takes → Count settings, owner only). The value compared is |gap| + damaged + expired,
    at the count’s cost; a product with no cost price is never held back. Applies to approve and
    reject (sending to a recount stays with managers on the classic page);
  - the platform admin is view only (`StockTakeAccess::viewOnly`/`canAct`): no approve, reject,
    recount or bulk approve; they still see everything, and the late-sale re-check (a books
    repair, not a decision) stays open to them.
- **Red flag**: "Counts approved by the person who counted them" (`red_flags.own_count_approvals`,
  by approval day), with the note, on screen and PDF; older frozen copies print without it.
- **Approved adjustments** (Inventory → Approved adjustments, `ApprovedAdjustmentResource`):
  every approved result; product, branch, difference, value, written off, counted by,
  recounted by, approved by (+ "approved own count"), note; filters branch, dates, own count,
  shortfall/overage. Owner, super admin, or `view_approved_adjustments` (branch-scoped).
  Shown only where Stock Take is on.
- **Daily summary line**: `{{stock_adjustments}}` in the summary template ("N stock count
  adjustment(s) approved, net shortfall/overage ₦X" + link to the history). Templates without
  the slot get it before "— GadgetPlug" at render time (no `messages:sync-templates` needed).
  A day with only approvals still sends. Summary switched off → `stock_take_adjustments` on its
  own to the owner, from 09:00 the next day, once.
- **Data health, confirmed by a count**: an approved count records the gap between the shelf and
  the movement records (`unexplained_qty`, `App\Services\Inventory\UnrecordedStock`). A count
  cannot invent the missing history (the approval moves shelf and records alike), but it confirms
  the shelf: while the gap is unchanged the product is "confirmed by an approved count", not a
  warning (so it no longer makes a statement PROVISIONAL). If the gap changes later, it is a
  warning again. Approvals before 5b recorded nothing, so their products need one new count.
- **"Count these products"** on the statement's Data health (stock with no movement record):
  for someone who may act at the branch (`canAct`); "Turn on Stock Take to count from here."
  where it is off. `StockTakeSchedules::countNow`: like a schedule coming due, without a
  schedule: feeds the branch's open count (skipping products counted or on an open task) or opens
  a one-off count (not self-closing), branch tasks of 25, dearest first, 7 days.
- **WhatsApp** (`StockTakeMessages`, `php artisan stock-take:send-reminders`, hourly at :20;
  nothing before 09:00 Lagos; P3 except the lock-out alert, P2):
  - behind today's target, from 17:00 → staff active at the branch today (store_user
    `last_active_at` today, or rang a sale there), else every staff contact there;
  - overdue → approvers (owner + branch managers);
  - results waiting → approvers, again after 3 days if still waiting, or sooner when newer
    results arrive;
  - second lock-out of a person in a Lagos day (staff codes and counters) → owner, once;
  - at most one per branch (per person / per day for the adjustments message) per type per day
    (`stock_take_reminders`, unique), and the shop's daily ceiling across all Stock Take messages
    (Count settings; 0 = none). Owner number = notification settings' owner WhatsApp, else the
    owner's phone. Links are plain (normal sign-in); no money figures except the adjustments
    total.
- **Suite run 2026-12-19 (01:20 Lagos, `pest --parallel --processes=4`, another project's suite
  running alongside):** 24 failed, 3 skipped, 4,085 passed: the same 24 baseline failures, none
  new. New tests: `tests/Feature/StockTake/ApprovalsAndRemindersTest.php` (17). Stock Take JS
  tests 98 passed.
- **Rebased onto main 3143e02d (new daily summary layout) and run again 2026-12-19 05:31 Lagos
  (`pest --parallel`):** 26 failed = the 24 baseline + `VendorDailySummaryTest` > "the migration
  moves every shop onto the new text" (fixed: the default summary text is left exactly as main's
  migration writes it; the stock counts line goes in after `{{procurement_block}}` at render time)
  + `Procurement\ProcurementReviewScreenTest` > "a corrected card shows both figures…" (passes
  alone, 9/9: a parallel-run flake, not touched by 5b). Both summary test files pass after the fix
  (39 + 18).
- `WHATSAPP_WARMUP` (owner to send the production value): not read by this code; the stock take
  messages ride the existing throttle, warm-up cap and P3 window like every other P3 message.

## For Phase 5 (Stock Take for Zeelink)

- **One-click count from Data health.** On the "products hold stock with no movement record"
  health item, add "Create a count for these products": one count of exactly those products
  clears the warning (and the statement's PROVISIONAL reason for it).
- Approved counts feed the Final balance's missing goods, so a count covering every product
  holding stock is what takes `goods_not_counted` off a statement.
- **Agreed (2026-12-16): give repair runs their own type/reason.** Data-repair commands
  (`FixMisdirectedAuditCorrectionsCommand`, `RestoreOverwrittenProductsCommand`) write
  `audit_correction` rows today, so a repair inside a month would show in that month's goods
  as found by a count. They must never show as "found by a count".

## For Phase 6 (Pickings / item-out)

- **Picker part-payments and expected cash (full fix).** A payment that does not complete a
  unit is banked against the line and is not counted in anyone's expected cash until a later
  payment completes the unit. That later payment's sale is then recorded at the full unit
  price, under whoever took the later payment and on that later method. So the first
  cashier's drawer is under-expected and the second's over-expected by the banked amount.
  - From Phase 1 (2026-12-13) every new payment row carries `payment_method` and
    `collected_by`, so the money can be traced. Rows before that are null and stay null.
  - The fix: count cash when it is received, without counting it again when the unit
    completes, and attribute each part to its own collector and method.
  - Phase 1 deliberately did not change expected cash for these.

## Flagged in Phase 1, fixed in Phase 1b

- **Change subtracted per cash leg in two other places.** On a split sale with two cash legs
  the change came off twice.
  - `SalesReportService` (payment-method breakdown, computed live): fixed; change now comes
    off the day's cash once per sale, as `CashDrawer` / `CashUpExpectation` count it.
  - `RecognizePosSaleRevenueAction` (revenue posted to financial accounts): fixed **going
    forward only**. Ledger entries posted before the fix are not edited or re-posted.
    `php artisan pos:split-change-audit [--vendor=ID] [--list]` (read-only) lists the past split
    sales whose cash revenue was understated: count, total, Lagos date range, per vendor. The
    owner decides later whether to post correcting entries.
- **Debt reversals are now linked to their sale.** New void/return write-offs store
  `source_type`/`source_id` of the sale. Older rows keep only their tag (`[void]`,
  `[return:<id>]`), and the write-off split reads either. The "already reversed?" check uses the
  link, and for older rows falls back to the tag plus the sale's reference (never the tag alone,
  which is the same for every sale).

## For a future POS (SPA) task

- **The till sends no device id with `/api/pos/sync`.** `pos_sync_rejections.device_id` is
  there for it; until then the log records user, branch, IP address and browser. The till
  already has a device id (`resources/js/pos/lib/tillState.js`, sent to `/till-state`); sending
  the same value as an `X-Device-Id` header or a `device_id` field on `/sync` is enough —
  `SyncRejectionLog` reads either.

## Pre-existing failures (fix in a separate cleanup task)

The bar for this build is "no new failures vs baseline". Baseline taken on clean `main`
(`20d1b17f`) on 2026-12-13: **24 failed, 3 skipped, 3889 passed**
(`storage/gate/statement-p1-baseline-20261213-1431.txt`). Phase 1 run: same 24, 3916 passed.
Phase 1b: same 24, 3925 passed. Phase 2 (2026-12-14): same 24, 3946 passed; rebased onto
`750a52d3` with the archived-product tests: same 24, 3962 passed.
Phase 3: same 24, 3978 passed — serial 50 min, and `pest --parallel` (4 processes) on the same
commit gave the identical 24 in 40 min. Full runs are parallel from Phase 4 on.
Phase 4 (2026-12-16, rebased onto `27754598`, assets rebuilt): `pest --parallel`, same 24,
4038 passed, 48 min (`storage/gate/statement-p4-20261216-1342.xml`).
Phase 4 cost fix (2026-12-17): a run started at 00:16 Lagos showed 8 extra failures, all
in `Cash\AccountCloseScreenTest` (6) and `Assistant\CostControlsAndGuardrailsTest` (2). They
compare a Lagos date with a UTC date and fail only between 00:00 and 01:00 Lagos (23:00–00:00
UTC); the two files pass alone at 01:15. Re-run at 01:21: same 24, 4039 passed, 33 min
(`storage/gate/statement-p4cost2-20261217-0121.xml`). **Fix those two files' clocks in the
cleanup task; until then, do not start a full run between 00:00 and 01:00 Lagos.**
Phase 5a (2026-12-17, `a6c089cc`): `pest --parallel`, same 24, 4058 passed, 32 min
(`storage/gate/statement-p5a-final-20261217-0723.xml`). An earlier run on `cefc7f88` had one
extra failure, `AccountAffiliatePointsPanelTest` "converting below the minimum…": "Permission
denied" reading a cached QR image while another parallel worker held it (Windows file lock). It
passes alone and in the final run; flaky under parallel on Windows, not a code fault.
Phase 5a as pushed (2026-12-17, rebased onto `9aa5519e`, task size / zero-stock / catch-up
added): `pest --parallel`, same 24, 4065 passed, 29 min
(`storage/gate/statement-p5a-push-20261217-0826.xml`).
Archived products counted while stock is held (2026-12-17): same 24, 4065 passed, 31 min
(`storage/gate/statement-p5a-archived-20261217-0939.xml`).
Record repairs + count dates (2026-12-18): the baseline 24 and one more,
`Storefront\PhotoRequirementTest` "feed: a product without a photo never becomes a post" —
flaky, not this change: the feed places products by a random `feed_bucket`, and run alone it
failed 1 time in 8 on code this change does not touch. 4067 passed, 28 min
(`storage/gate/statement-repairs-20261218-0614.xml`). **Fix that test's randomness in the
cleanup task.**

1. `Assistant\AssistantTest` > send with all on saves 2 messages with correct role and store_id snapshot
2. `Auth\AuthenticationTest` > users can authenticate using the login screen
3. `Auth\EmailVerificationTest` > already verified user visiting verification link is redirected without firing event again
4. `Auth\EmailVerificationTest` > email can be verified
5. `Auth\PasswordResetTest` > password can be reset with valid token
6. `Auth\RegistrationTest` > new users can register
7. `Catalogue\OnlineNameTest` > `panels` → a resold listing row in All Products shows its supplier's photo
8. `DashboardTest` > authenticated users can visit the dashboard
9. `DashboardTest` > guests are redirected to the login page
10. `Filament\QueryClosureParameterNamesTest` > every Filament query closure names its query $query
    (offender: `app/Filament/Vendor/Widgets/InventoryTableWidget.php:196` uses `$q`)
11. `Filament\Vendor\BlindCountSoloTest` > a manager can cancel a session they are not part of
12. `Filament\Vendor\BlindCountSoloTest` > cancelling a session deletes it and frees the store for another counter
13. `Filament\Vendor\ProcurementLogisticsLegsTest` > creating a procurement through the wizard also creates its logistics legs
14. `HomeDashboardProfitVisibilityTest` > staff whose role is granted view_cost_price get today's profit on the tile
15. `Http\AffiliateEngagementRewardTest` > a second page load qualifies the click and credits the reward (known flaky)
16. `Orders\CancelledRevenueReportingTest` > it keeps a past month as it was and reverses in the month of the cancellation
17. `Orders\CancelledRevenueReportingTest` > it nets to nothing when an order is paid and cancelled in the same month
18. `ProcurementWizardLogisticsTest` > the procurement wizard records transport stages as logistics legs on submit
19. `ProcurementWizardLogisticsTest` > the procurement wizard submits fine when the transport-cost step is skipped entirely
20. `Procurement\ProcurementWizardDestinationTest` > choosing a branch carries it through to the saved order
21. `Services\SalesReportServiceTest` > it reports online order counts by status, including ones not yet earning revenue
22. `Settings\SecurityTest` > password can be updated
23. `Settings\SecurityTest` > security settings page renders without two factor when feature is disabled
24. `Unit\Architecture\BusinessDayGuardTest` > no code outside BusinessDate works out the trading day on the server clock
    (offender: `app/Http/Controllers/StockTake/StockTakeManagerWorkController.php:341` uses `today()`)

All test classes are under `Tests\Feature\` except #24 (`Tests\Unit\`).
