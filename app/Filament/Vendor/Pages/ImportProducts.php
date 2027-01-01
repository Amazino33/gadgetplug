<?php

declare(strict_types=1);

namespace App\Filament\Vendor\Pages;

use App\Models\ImportLog;
use App\Models\ImportMappingTemplate;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Store;
use App\Services\ActiveStore;
use App\Services\Export\ProductExporter;
use App\Services\Import\ColumnMapper;
use App\Services\Import\ImportPreparer;
use App\Services\Import\ParsedRow;
use App\Services\Import\ProductImporter;
use App\Services\Import\SpreadsheetReader;
use App\Support\Import\ProductField;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use UnitEnum;

/**
 * Upload, map, check, confirm.
 *
 * The steps exist because an import is the one action that can rewrite an entire
 * catalogue at once. Every one of them is reversible up to the final confirm,
 * and nothing touches the database before it - a vendor must be able to see that
 * their file would archive two hundred products before it archives them.
 */
class ImportProducts extends Page
{
    use WithFileUploads;

    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-arrow-up-tray';

    protected static string|null|UnitEnum $navigationGroup = 'Products';

    protected static ?string $navigationLabel = 'Import Products';

    protected static ?string $title = 'Import Products';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.vendor.pages.import-products';

    public const STEP_UPLOAD = 'upload';

    public const STEP_MAP = 'map';

    public const STEP_PREVIEW = 'preview';

    public const STEP_IMPORTING = 'importing';

    public const STEP_DONE = 'done';

    /**
     * Rows written per request.
     *
     * Every product costs an insert, a slug uniqueness check, a store stock row,
     * a mirror recompute and an activity log entry. Six hundred products in one
     * request is several thousand queries, which shared hosting kills - usually
     * with set_time_limit disabled, so PHP dies mid-request and the vendor sees
     * the button do nothing at all. Small enough to always finish; large enough
     * that a big catalogue does not take all day.
     */
    private const BATCH = 50;

    public string $step = self::STEP_UPLOAD;

    public $upload = null;

    /** Where the uploaded file was parked, so it survives between steps. */
    public ?string $storedPath = null;

    public ?string $originalName = null;

    /** @var array<int, string> */
    public array $headers = [];

    /** @var array<int, string|null>  positional, aligned with */
    public array $columnMap = [];

    public ?int $templateId = null;

    public string $newTemplateName = '';

    /** @var array<string, int> */
    public array $summary = ['total' => 0, 'create' => 0, 'update' => 0, 'skip' => 0];

    /** @var array<int, array<string, mixed>> */
    public array $previewRows = [];

    /** all | changed | units | prices | unchanged | create | skip */
    public string $previewFilter = 'all';

    /**
     * What to do with a cost above its selling price (ImportPreparer::PACK_*).
     * Asked on the preview only when the file has one.
     */
    public string $packCosts = ImportPreparer::PACK_DIVIDE;

    private const PREVIEW_ROW_LIMIT = 1000;

    /** @var array<int, array<string, mixed>> */
    public array $problems = [];

    public ?int $resultLogId = null;

    /** How far through the importable rows the batches have got. */
    public int $processed = 0;

    public int $toProcess = 0;

    /**
     * The last failure, shown on the page itself.
     *
     * A toast is not enough here: failing sends the vendor back to the step
     * they were already on, so a missed notification is indistinguishable from
     * the button doing nothing at all. That is exactly how a real failure went
     * undiagnosed - three requests returning 200, a screen that never changed,
     * and no way to tell the difference from the outside.
     */
    public ?string $fatalError = null;

    /**
     * A breadcrumb of how far the last click got.
     *
     * Written at the top of each step and after each milestone, so a run that
     * ends without an exception, without a database row and without changing
     * the screen still says where it stopped. Diagnosing this from the outside
     * otherwise needs shell access to the server, which the person pressing the
     * button does not have.
     */
    public ?string $trace = null;

    public static function canAccess(): bool
    {
        $vendor = filament()->getTenant();
        $user = auth()->user();

        if ($vendor === null || $user === null) {
            return false;
        }

        // Platform staff onboard catalogues for vendors who send us a
        // spreadsheet rather than typing three hundred products in themselves.
        // Spelled out rather than left to hasVendorPermission(): with Spatie
        // teams the global super_admin role is pivot-scoped to team_id NULL,
        // so a team-scoped permission check silently excludes it and an admin
        // is locked out of the one screen onboarding runs through. Every other
        // vendor-panel screen carries this same branch for the same reason.
        if ($user->isSuperAdmin()) {
            return true;
        }

        return $user->hasVendorPermission($vendor->id, 'import_products') === true;
    }

    /**
     * Whether this run is us acting for the vendor rather than the vendor
     * acting for themselves.
     *
     * Membership is the test, not the role: a platform admin who also owns a
     * shop on the marketplace is importing their own catalogue when they are
     * in their own panel, and labelling that "GadgetPlug support" in their
     * history would be a lie about who is accountable for it.
     */
    public function actingAsAdmin(): bool
    {
        $vendor = filament()->getTenant();
        $user = auth()->user();

        if ($vendor === null || $user === null || ! $user->isSuperAdmin()) {
            return false;
        }

        return ! $vendor->isOwner($user)
            && ! $vendor->users()->where('user_id', $user->id)->exists();
    }

    /**
     * The store every new product from this import will be homed in.
     *
     * Decided entirely by which store is active in the panel when the import
     * runs — nothing in the uploaded file (brand, category, name) has any say
     * in it. A vendor importing an Oraimo catalogue while "Itel Home" happens
     * to be active gets every row homed there with no warning, which is
     * exactly what happened once already. Shown up front so a wrong store is
     * caught before the import runs, not discovered in the results after.
     */
    public function activeStore(): ?Store
    {
        $vendor = filament()->getTenant();
        $user = auth()->user();

        if ($vendor === null || $user === null) {
            return null;
        }

        return ActiveStore::get($vendor, $user);
    }

    // ── Step 1: the file ─────────────────────────────────────────────────────

    public function loadFile(): void
    {
        $this->validate([
            'upload' => ['required', 'file', 'mimes:csv,txt,xlsx', 'max:20480'],
        ], [
            'upload.mimes' => 'Only CSV and Excel (.xlsx) files can be imported. An older .xls file must be saved as .xlsx first.',
            'upload.max' => 'That file is larger than 20MB. Split it into smaller files and import them one at a time.',
        ]);

        /** @var TemporaryUploadedFile $upload */
        $upload = $this->upload;

        $this->originalName = $upload->getClientOriginalName();

        // Parked on disk rather than kept in the component: the temporary upload
        // is cleaned up between requests, and the preview and the commit are two
        // separate requests reading the same file.
        $this->storedPath = $upload->storeAs(
            'imports/'.filament()->getTenant()->id,
            now()->format('YmdHis').'-'.$upload->getClientOriginalName(),
            'local',
        );

        try {
            $this->headers = app(SpreadsheetReader::class)->headers($this->absolutePath());
        } catch (Throwable $e) {
            $this->reset(['storedPath', 'headers']);

            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        $guess = app(ColumnMapper::class)->guess($this->headers);

        $this->columnMap = collect($this->headers)
            ->map(fn (string $header) => $guess[$header] ?? null)
            ->all();

        $this->step = self::STEP_MAP;
    }

    // ── Step 2: the mapping ──────────────────────────────────────────────────

    /** @return array<string, string> */
    public function fieldOptions(): array
    {
        return collect(ProductField::importable())
            ->mapWithKeys(fn (ProductField $f) => [$f->value => $f->label()])
            ->all();
    }

    public function hintFor(?string $field): ?string
    {
        return $field === null ? null : ProductField::tryFrom($field)?->hint();
    }

    /** Fields the vendor has not mapped to anything, so the gap is visible. */
    public function unmappedFields(): Collection
    {
        $used = collect($this->columnMap)->filter()->values();

        return collect(ProductField::importable())
            ->reject(fn (ProductField $f) => $used->contains($f->value));
    }

    public function savedTemplates(): Collection
    {
        return ImportMappingTemplate::where('vendor_id', filament()->getTenant()->id)
            ->orderBy('name')
            ->get();
    }

    public function applyTemplate(): void
    {
        $template = ImportMappingTemplate::where('vendor_id', filament()->getTenant()->id)
            ->find($this->templateId);

        if ($template === null) {
            return;
        }

        $mapping = $template->mapping ?? [];

        $this->columnMap = collect($this->headers)
            ->map(fn (string $header) => $mapping[$header] ?? null)
            ->all();

        $coverage = $template->coverageOf($this->headers);

        Notification::make()
            ->title("Applied \"{$template->name}\" — it covers {$coverage}% of this file's columns.")
            ->{$coverage >= 60 ? 'success' : 'warning'}()
            ->send();
    }

    public function saveTemplate(): void
    {
        $name = trim($this->newTemplateName);

        if ($name === '') {
            Notification::make()->title('Give the template a name first.')->warning()->send();

            return;
        }

        ImportMappingTemplate::updateOrCreate(
            ['vendor_id' => filament()->getTenant()->id, 'name' => $name],
            ['user_id' => auth()->id(), 'mapping' => $this->headerMapping()],
        );

        $this->newTemplateName = '';

        Notification::make()->title("Saved as \"{$name}\". Your next import from this source will map itself.")->success()->send();
    }

    // ── Step 3: what would happen ────────────────────────────────────────────

    /** Choosing what to do with pack costs shows the preview again with it. */
    public function updatedPackCosts(): void
    {
        if (! in_array($this->packCosts, ImportPreparer::PACK_CHOICES, true)) {
            $this->packCosts = ImportPreparer::PACK_DIVIDE;
        }

        if ($this->step === self::STEP_PREVIEW) {
            $this->buildPreview();
        }
    }

    public function buildPreview(): void
    {
        $this->fatalError = null;

        $mapping = $this->headerMapping();

        if (! in_array(ProductField::Name->value, $mapping, true)) {
            Notification::make()
                ->title('Map a column to Name before continuing.')
                ->body('Every product needs a name, so nothing can be imported without it.')
                ->danger()
                ->send();

            return;
        }

        try {
            $rows = app(ImportPreparer::class)->prepare(
                $this->absolutePath(),
                $mapping,
                filament()->getTenant(),
                $this->packCosts,
            );
        } catch (Throwable $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        $this->summary = app(ImportPreparer::class)->summarise($rows);

        // Every row, not just the first few: the vendor needs to find the ones
        // that matter (a unit or a price moved) among hundreds that did not.
        $shown = $rows->take(self::PREVIEW_ROW_LIMIT);
        $ids = $shown->pluck('matchedProductId')->filter()->all();

        // What the matched products hold today, so an update row can show the
        // old figure under the new one.
        $current = Product::where('vendor_id', filament()->getTenant()->id)
            ->whereIn('id', $ids)
            ->get(['id', 'name', 'sku', 'price', 'cost_price'])
            ->keyBy('id');

        $currentUnits = ProductUnit::whereIn('product_id', $ids)
            ->where('is_base', false)
            ->get()
            ->groupBy('product_id');

        $this->previewRows = $shown->map(function (ParsedRow $row) use ($current, $currentUnits) {
            $product = $row->matchedProductId ? $current->get($row->matchedProductId) : null;
            $isUpdate = $product && $row->action() === ParsedRow::ACTION_UPDATE;
            $changes = [];

            if ($isUpdate) {
                foreach (['name', 'sku', 'price', 'cost_price'] as $field) {
                    $new = $row->value($field);

                    if ($new === null) {
                        continue; // not in the file, so left as it is
                    }

                    $old = $product->{$field};
                    $same = in_array($field, ['price', 'cost_price'], true)
                        ? round((float) $old, 2) === round((float) $new, 2)
                        : (string) $old === (string) $new;

                    if (! $same) {
                        $changes[$field] = $old;
                    }
                }
            }

            // The extra units the file describes, each marked new / changed /
            // same against what the product has now.
            $units = [];

            if ($row->action() !== ParsedRow::ACTION_SKIP) {
                [$fileUnits] = ImportPreparer::unitsFor($row->values);
                $existing = $isUpdate ? ($currentUnits->get($product->id) ?? collect()) : collect();

                foreach ($fileUnits as $u) {
                    $unit = $existing->first(fn ($e) => mb_strtolower($e->name) === mb_strtolower($u['name']));
                    $was = [];

                    if (! $unit) {
                        $state = $isUpdate ? 'new' : 'same';
                    } else {
                        if ((int) $unit->conversion_factor !== $u['contains']) {
                            $was[] = 'contains '.(int) $unit->conversion_factor;
                        }

                        if ($u['price'] !== null && round((float) $unit->price, 2) !== round($u['price'], 2)) {
                            $was[] = 'price '.number_format((float) $unit->price, 2);
                        }

                        if ($u['wholesale'] !== null && round((float) $unit->wholesale_price, 2) !== round($u['wholesale'], 2)) {
                            $was[] = 'wholesale '.number_format((float) $unit->wholesale_price, 2);
                        }

                        $state = $was === [] ? 'same' : 'changed';
                    }

                    $units[] = [
                        'name' => $u['name'],
                        'contains' => $u['contains'],
                        'price' => $u['price'],
                        'wholesale' => $u['wholesale'],
                        'state' => $state,
                        'was' => implode(', ', $was),
                    ];
                }
            }

            $unitsChanged = collect($units)->contains(fn ($u) => $u['state'] !== 'same');
            $priceChanged = isset($changes['price']) || isset($changes['cost_price']);

            return [
                'line' => $row->line,
                'name' => $row->name(),
                'sku' => (string) ($row->value('sku') ?? ''),
                'price' => $row->value('price'),
                'cost' => $row->value('cost_price'),
                'category' => (string) ($row->value('category') ?? ''),
                'unit' => (string) ($row->value('measurement_unit') ?? ''),
                'action' => $row->action(),
                'changes' => $changes,
                'units' => $units,
                'price_changed' => $priceChanged,
                'units_changed' => $unitsChanged,
                'changed' => $changes !== [] || $unitsChanged,
                'errors' => $row->errors,
                'warnings' => $row->warnings,
            ];
        })->values()->all();

        $this->previewFilter = 'all';

        // Every problem row, not just the first twenty — a vendor fixing their
        // file needs the whole list, and it is the one thing they cannot get by
        // scrolling the preview.
        $this->problems = $rows
            ->filter(fn (ParsedRow $row) => $row->errors !== [])
            ->take(200)
            ->map(fn (ParsedRow $row) => [
                'line' => $row->line,
                'name' => $row->name(),
                'errors' => $row->errors,
            ])->values()->all();

        $this->step = self::STEP_PREVIEW;
    }

    // ── Step 4: commit ───────────────────────────────────────────────────────

    /**
     * Opens the run: writes the log and the safety snapshot, then hands over to
     * processBatch(), which the page polls until it is done.
     */
    // Named runImport rather than commit — Livewire's own JS runtime uses
    // "commit" as core internal vocabulary (Livewire.hook('commit', ...),
    // $wire.$commit() for pending model updates, an internal event channel of
    // that exact name). A user method sharing that word is a collision risk
    // that will not surface as a clean, debuggable error.
    public function runImport(): void
    {
        $this->fatalError = null;
        $this->trace = 'runImport entered '.now()->format('H:i:s');

        // Everything is inside the try, not just the parse. An exception from
        // the log insert or the snapshot would otherwise escape as a bare 500
        // with nothing on screen explaining it.
        try {
            $rows = $this->preparedRows();

            $skipped = $rows->reject(fn (ParsedRow $row) => $row->isImportable());

            // Counted from the file just read, never from $summary. That
            // property is display state that has survived a Livewire round
            // trip, and if it comes back without its keys - which is what
            // happened here - then null + null === 0 is true, and the method
            // returns having done nothing, thrown nothing and written nothing.
            // The page still shows 602 because the view read the property
            // before the trip, so the screen and the guard disagreed with no
            // way to see it.
            $this->trace = "runImport parsed {$rows->count()} row(s), {$skipped->count()} unusable";

            if ($rows->count() === $skipped->count()) {
                $this->fatalError = $rows->isEmpty()
                    ? 'That file has no rows to import.'
                    : 'Nothing in this file can be imported - every row has an error. The list above says why.';

                return;
            }

            $log = ImportLog::create([
                'vendor_id' => filament()->getTenant()->id,
                'user_id' => auth()->id(),
                // Stamped at the moment of the run, not worked out later from
                // whoever user_id turns out to be. Roles and memberships both
                // change; what this run was does not.
                'performed_by_admin' => $this->actingAsAdmin(),
                'store_id' => $this->activeStore()?->id,
                'file_name' => $this->originalName ?? 'import.csv',
                'total_rows' => $rows->count(),
                'skipped_count' => $skipped->count(),
                'status' => 'running',
                // Every one, not a sample: this list is downloaded and worked
                // through line by line to fix the file.
                'errors' => $skipped->map(fn (ParsedRow $row) => [
                    'line' => $row->line,
                    'name' => $row->name(),
                    'errors' => $row->errors,
                ])->values()->all(),
                // What the preview already knew about the rows that will go in.
                'warnings' => app(ProductImporter::class)->warningPayload(
                    $rows->filter(fn (ParsedRow $row) => $row->isImportable()),
                ),
            ]);

            $this->resultLogId = $log->id;

            // Only when something existing is about to change: a first import
            // has nothing to restore to.
            if ($rows->contains(fn (ParsedRow $row) => $row->action() === ParsedRow::ACTION_UPDATE)) {
                $log->update(['snapshot_path' => app(ProductImporter::class)->snapshotFor(filament()->getTenant())]);
            }

            $this->processed = 0;
            $this->toProcess = $rows->count() - $skipped->count();
            $this->step = self::STEP_IMPORTING;
            $this->trace = "runImport ok: log #{$log->id}, {$this->toProcess} row(s) to write";
        } catch (Throwable $e) {
            $this->failed($e);
        }
    }

    /**
     * One batch per request, polled by the page until finished.
     *
     * The rows are re-prepared each time rather than held in component state:
     * six hundred ParsedRow objects would be serialised into every Livewire
     * payload, and parsing the file again costs far less than shipping them
     * back and forth. Rows already written are skipped by offset, so a batch
     * that re-reads them cannot apply them twice.
     */
    public function processBatch(): void
    {
        if ($this->step !== self::STEP_IMPORTING) {
            $this->trace = 'processBatch skipped: step is '.$this->step;

            return;
        }

        $this->trace = 'processBatch from row '.$this->processed;

        try {
            $batch = $this->preparedRows()
                ->filter(fn (ParsedRow $row) => $row->isImportable())
                ->values()
                ->slice($this->processed, self::BATCH);

            if ($batch->isEmpty()) {
                $this->finish();

                return;
            }

            $counts = app(ProductImporter::class)->applyChunk($batch, filament()->getTenant(), auth()->id());
        } catch (Throwable $e) {
            $this->failed($e);

            return;
        }

        $log = $this->result();

        // A row that could not be written is undone on its own and listed with
        // its line and reason; the rest of the batch stands.
        $log?->update([
            'created_count' => $log->created_count + $counts['created'],
            'updated_count' => $log->updated_count + $counts['updated'],
            'skipped_count' => $log->skipped_count + count($counts['failures']),
            'units_created_count' => $log->units_created_count + $counts['units_created'],
            'units_updated_count' => $log->units_updated_count + $counts['units_updated'],
            'barcodes_added_count' => $log->barcodes_added_count + $counts['barcodes_added'],
            'opening_stock_count' => $log->opening_stock_count + $counts['opening_stock'],
            'errors' => [...($log->errors ?? []), ...$counts['failures']],
            'warnings' => ProductImporter::mergeWarnings($log->warnings ?? [], $counts['warnings']),
        ]);

        $this->processed += $batch->count();

        if ($this->processed >= $this->toProcess) {
            $this->finish();
        }
    }

    public function progressPercent(): int
    {
        return $this->toProcess === 0 ? 0 : (int) round($this->processed / $this->toProcess * 100);
    }

    private function finish(): void
    {
        $log = $this->result();
        $log?->update(['status' => 'completed']);

        $this->step = self::STEP_DONE;

        Notification::make()->title($log?->summary() ?? 'Import finished.')->success()->send();
    }

    private function failed(Throwable $e): void
    {
        report($e);

        $this->result()?->update(['status' => 'failed']);
        $this->step = self::STEP_PREVIEW;

        // Class and location as well as the message: on shared hosting the
        // person hitting this has no access to the log, and "could not open
        // file" without a path or a line number is not something they can act
        // on or report back.
        $this->fatalError = sprintf(
            '%s: %s (%s line %d)',
            class_basename($e),
            $e->getMessage(),
            str_replace(base_path().DIRECTORY_SEPARATOR, '', $e->getFile()),
            $e->getLine(),
        );

        Notification::make()
            ->title('The import stopped.')
            ->body($e->getMessage())
            ->danger()
            ->persistent()
            ->send();
    }

    /** @return Collection<int, ParsedRow> */
    private function preparedRows(): Collection
    {
        return app(ImportPreparer::class)->prepare(
            $this->absolutePath(),
            $this->headerMapping(),
            filament()->getTenant(),
            $this->packCosts,
        );
    }

    public function result(): ?ImportLog
    {
        return $this->resultLogId === null ? null : ImportLog::find($this->resultLogId);
    }

    /**
     * The most recent import recorded for this store, whatever became of it.
     *
     * Shown on the check screen because it answers the question a silent
     * failure raises and nothing else can: did the run start at all? A row
     * means commit() reached the database; no row means it never got that far.
     * Without this the only way to tell those apart is shell access to the
     * server, which the person hitting the button does not have.
     */
    public function lastLog(): ?ImportLog
    {
        return ImportLog::where('vendor_id', filament()->getTenant()?->id)
            ->latest('id')
            ->first();
    }

    public function downloadSnapshot(): ?BinaryFileResponse
    {
        $log = $this->result();

        if ($log === null || ! $log->hasSnapshot()) {
            Notification::make()->title('There is no snapshot for this import.')->warning()->send();

            return null;
        }

        return response()->download($log->snapshot_path);
    }

    /**
     * Every error and warning from this run, one per line with its row number,
     * as a CSV the vendor can sort and work through against their file.
     */
    public function downloadReport(): ?StreamedResponse
    {
        $log = $this->result();

        if ($log === null) {
            return null;
        }

        $lines = collect($log->errors ?? [])
            ->flatMap(fn (array $e) => collect($e['errors'] ?? [])->map(fn ($message) => [$e['line'] ?? '', $e['name'] ?? '', 'Not imported', $message]))
            ->merge(collect($log->warnings ?? [])->map(fn (array $w) => [$w['line'] ?? '', $w['name'] ?? '', 'Warning', $w['message'] ?? '']))
            ->sortBy(fn (array $l) => (int) $l[0])
            ->values();

        $name = 'import-report-'.$log->id.'.csv';

        return response()->streamDownload(function () use ($lines, $log) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Summary', $log->summary().', '.$log->unitsSummary()]);
            fputcsv($out, ['Row', 'Product', 'Type', 'Message']);

            foreach ($lines as $line) {
                fputcsv($out, $line);
            }

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv']);
    }

    public function startOver(): void
    {
        $this->reset(['step', 'upload', 'storedPath', 'originalName', 'headers', 'columnMap', 'summary', 'previewRows', 'problems', 'resultLogId', 'templateId', 'processed', 'toProcess', 'fatalError', 'trace']);
    }

    public function downloadTemplate(string $format = 'csv'): BinaryFileResponse
    {
        return response()->download(app(ProductExporter::class)->template($format))->deleteFileAfterSend();
    }

    /**
     * The positional selects, turned back into the header => field shape the
     * preparer and the saved templates both speak.
     *
     * Positional in the form because a header like "Cost (N)" cannot be a
     * wire:model path; keyed here because a saved template has to survive the
     * columns moving in the next export.
     *
     * @return array<string, string>
     */
    private function headerMapping(): array
    {
        $mapping = [];

        foreach ($this->headers as $index => $header) {
            $field = $this->columnMap[$index] ?? null;

            if (filled($field)) {
                $mapping[$header] = (string) $field;
            }
        }

        return $mapping;
    }

    private function absolutePath(): string
    {
        return Storage::disk('local')->path((string) $this->storedPath);
    }
}
