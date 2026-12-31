<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class BookingSessionRecovery
{
    public const MESSAGE = 'Your booking session has expired or is no longer active. Please select your trip and seats again. If you already submitted a payment, ask the cashier to check it before paying again.';

    public function restartUrl(Request $request): string
    {
        // A kiosk identifier is only a public restart location, never permission to resume a ticket.
        $kioskId = filter_var($request->session()->get('kiosk_id') ?: $request->input('kiosk_id'), FILTER_VALIDATE_INT);

        return route('ticket', $kioskId && $kioskId > 0 ? ['kiosk_id' => $kioskId] : []);
    }

    public function respond(Request $request, string $reason = 'missing_booking_session')
    {
        $url = $this->restartUrl($request);
        $request->session()->flash('notify', [['error', self::MESSAGE]]);
        Log::info('Booking session recovery', ['reason' => $reason, 'route' => $request->route()?->getName()]);

        $response = $request->expectsJson()
            ? response()->json([
                'code' => 'booking_session_expired',
                'message' => self::MESSAGE,
                'redirect_url' => $url,
            ], 419)
            : redirect()->to($url, 303);

        return $response->withHeaders(['Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache']);
    }
}
