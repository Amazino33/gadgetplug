<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\User;
use App\Models\Vendor;
use App\Services\Export\PosSales\PosSalesExporter;
use App\Services\Export\PosSales\PosSalesExportFilters;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * A shop sales export too big to build while the person waits for the page.
 *
 * The file is kept under storage/app/private, never public, and reached only
 * through a signed link addressed to the person who asked for it. The link
 * stops working after a day, and anything older than that is swept away the
 * next time an export runs, so a year of sales does not sit on the server.
 */
class ExportPosSalesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const LINK_HOURS = 24;

    public const DIRECTORY = 'exports/pos-sales';

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(
        public readonly int $vendorId,
        public readonly int $userId,
        public readonly array $filters,
    ) {}

    public function handle(PosSalesExporter $exporter): void
    {
        $vendor  = Vendor::findOrFail($this->vendorId);
        $user    = User::findOrFail($this->userId);
        $filters = PosSalesExportFilters::fromArray($this->filters);

        self::sweep();

        $token    = (string) Str::uuid();
        $fileName = $exporter->fileName($vendor, $filters);

        $exporter->export($vendor, $filters, $user, self::path($token, $fileName));

        Notification::make()
            ->title('Your shop sales export is ready')
            ->body("{$fileName}. The download link works for ".self::LINK_HOURS.' hours.')
            ->icon('heroicon-o-arrow-down-tray')
            ->success()
            ->actions([
                Action::make('download')
                    ->label('Download')
                    ->button()
                    ->url(self::downloadUrl($token, $user), shouldOpenInNewTab: true),
            ])
            ->sendToDatabase($user);
    }

    public function failed(?Throwable $exception): void
    {
        $user = User::find($this->userId);

        if ($user === null) {
            return;
        }

        Notification::make()
            ->title('Your shop sales export could not be built')
            ->body('Try a shorter date range, or ask support to look at the queue log.')
            ->danger()
            ->sendToDatabase($user);
    }

    public static function downloadUrl(string $token, User $user): string
    {
        return URL::temporarySignedRoute(
            'pos-sales-export.download',
            now()->addHours(self::LINK_HOURS),
            ['token' => $token, 'user' => $user->id],
        );
    }

    /** Where a finished export with this token lives, folder created on demand. */
    public static function path(string $token, ?string $fileName = null): string
    {
        $directory = storage_path('app/private/'.self::DIRECTORY.'/'.$token);

        if ($fileName === null) {
            return $directory;
        }

        File::ensureDirectoryExists($directory);

        return $directory.'/'.$fileName;
    }

    /** Remove exports whose links have already expired. */
    public static function sweep(): void
    {
        $root = storage_path('app/private/'.self::DIRECTORY);

        if (! is_dir($root)) {
            return;
        }

        $cutoff = now()->subHours(self::LINK_HOURS + 1)->getTimestamp();

        foreach (File::directories($root) as $directory) {
            if (filemtime($directory) < $cutoff) {
                File::deleteDirectory($directory);
            }
        }
    }
}
