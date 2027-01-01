<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// The server's clock on every POS response, in epoch milliseconds.
//
// A till stamps its own sales, because most of them are queued and sent later.
// A shop PC with the wrong time or timezone would stamp them wrong, and the sale
// would land on the wrong day's report. The till compares this header against
// its own clock on each reply and corrects every sale it rings by the
// difference, so the server's clock is the one that counts even offline.
class StampServerTime
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Server-Time', (string) (int) round(microtime(true) * 1000));

        return $response;
    }
}
