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

## For Phase 4 (finalise, PDF, send)

- The statement view `resources/views/filament/vendor/statements/monthly-draft.blade.php` reads
  only the payload, so it can render a frozen snapshot unchanged.
- "PROVISIONAL" rules can read `meta.period_complete`, `summary.health.problems`,
  `summary.counts.*`, and `summary.cash.book.fully_confirmed` (Phase 3).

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
