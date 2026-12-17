<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A session started with a 6-digit counting code (a counter, or staff on a
 * branch QR) opens the Stock Take app and nothing else: not the panel, not
 * the till, not the shop. A code is only six digits; it must never stand in
 * for someone's password.
 *
 * Registered on the web group and on every Filament panel (panels have their
 * own middleware lists). To use the panel, sign out and sign in normally.
 */
final class ConfineCountingCodeSession
{
    public const SESSION_KEY = 'stock_take_code_session';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! $request->session()->has(self::SESSION_KEY)) {
            return $next($request);
        }

        $route = (string) $request->route()?->getName();

        if (str_starts_with($route, 'stock-take.')) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Signed in with a counting code: only Stock Take is open.'], 403);
        }

        $slug = (string) $request->session()->get(self::SESSION_KEY.'_vendor');

        return $slug !== ''
            ? redirect()->route('stock-take.index', ['vendor' => $slug])
            : abort(403, 'Signed in with a counting code: only Stock Take is open.');
    }
}
