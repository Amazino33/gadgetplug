<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Jobs\ExportPosSalesJob;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Hands over a shop sales export built in the background.
 *
 * The signed link carries the person it was made for, and only that person,
 * signed in, gets the file: a forwarded link is a forwarded copy of every sale
 * in the period, so possession of the URL alone is not enough.
 */
class PosSalesExportDownloadController extends Controller
{
    public function __invoke(Request $request, string $token): BinaryFileResponse
    {
        abort_unless((int) $request->query('user') === (int) $request->user()?->id, 403);
        abort_unless(preg_match('/\A[0-9a-f-]{36}\z/', $token) === 1, 404);

        $directory = ExportPosSalesJob::path($token);

        // Gone once the sweep has run, which is after the link has expired.
        abort_unless(is_dir($directory), 404);

        $file = collect(File::files($directory))->first() ?? abort(404);

        return response()->download($file->getPathname(), $file->getFilename());
    }
}
