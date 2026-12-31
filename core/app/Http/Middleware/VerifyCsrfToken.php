<?php

namespace App\Http\Middleware;

use App\Services\BookingSessionRecovery;
use Closure;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken as Middleware;
use Illuminate\Session\TokenMismatchException;

class VerifyCsrfToken extends Middleware
{
    public function handle($request, Closure $next)
    {
        try {
            return parent::handle($request, $next);
        } catch (TokenMismatchException $exception) {
            if ($request->routeIs('user.deposit.release-seats', 'user.deposit.insert', 'user.deposit.manual.update')) {
                return app(BookingSessionRecovery::class)->respond($request, 'csrf_mismatch');
            }

            throw $exception;
        }
    }
}
