# Monthly Store Statement — carry-over notes

Running notes for the phased build (statement, automatic counts, item-out, customer names).
Each item says which phase owns it and why it was deferred.

## For Phase 2 (statement draft)

- **Account Close builds its period in UTC days.** `AccountClose::period()` uses
  `Carbon::parse($date)->startOfDay()/endOfDay()` in the app timezone (UTC), so a sale at
  00:30 Lagos lands on the previous day there. The Settlement page is already correct
  (`ReportPeriod`). Fix in Phase 2 with a test (a sale at 00:30 Lagos lands on the right
  Lagos day). It is allowlisted in `BusinessDayGuardTest` ("until fix/lagos-day-filters").
- **Cash repaid outside the till.** `StoreReconciliation::forStore()['cash']` now carries
  `repaid_outside_till` (per person who recorded it, with `source` = `customer_debts_screen`
  or `cash_up_correction`) and `repaid_outside_till_total`. It is NOT in expected cash. The
  statement must show who is holding it.
- **Unfinished picker part-payments** (money banked against a line that has not completed a
  unit: `picking_ledger_entries` payment rows with `quantity = 0` not yet followed by a
  completing payment) must show as a flagged line in the statement.
- **Refused offline sales** live in `pos_sync_rejections`; "still missing" = `synced_at IS NULL`.
  This feeds the Data health check.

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
