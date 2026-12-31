<?php

namespace App\Http\Controllers\Gateway;

use App\Constants\Status;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Gateway\Paynamics\ProcessController as PaynamicsProcessController;
use App\Lib\FormProcessor;
use App\Models\AdminNotification;
use App\Models\BookedTicket;
use App\Models\Deposit;
use App\Models\Discount;
use App\Models\User;
use App\Models\UserDiscount;
use App\Services\BookingSessionRecovery;
use App\Services\CashierTransactionRecorder;
use App\Services\FareDiscountService;
use App\Services\PendingPaymentExpirationService;
use App\Services\Paynamics;
use App\Services\PaynamicsPaymentBroadcaster;
use App\Services\PaymentGatewayService;
use App\Services\PaymentSuccessNotifier;
use App\Services\PassengerContactService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PaymentController extends Controller
{
    public function __construct(
        private readonly PaymentGatewayService $paymentGateways,
        private readonly PendingPaymentExpirationService $pendingPaymentExpiration,
        private readonly FareDiscountService $fareDiscounts
    ) {
    }

    public function deposit(Request $request)
    {
        $pnr = session()->get('pnr_number');
        $booked_ticket_id = session()->get('booked_ticket_id');

        if ($request->booked_ticket_id) {
            $booked_ticket_id = $request->booked_ticket_id;
        }

        $bookedTicket = BookedTicket::find($booked_ticket_id);

        if (!$bookedTicket) {
            return app(BookingSessionRecovery::class)->respond($request);
        }

        if ($bookedTicket->kiosk_id && ((int) session('booked_ticket_id') !== (int) $bookedTicket->id
            || (int) session('kiosk_id') !== (int) $bookedTicket->kiosk_id)) {
            return app(BookingSessionRecovery::class)->respond($request);
        }
        if ($bookedTicket->user_id) {
            abort_unless(auth()->check() && (int) $bookedTicket->user_id === (int) auth()->id(), 403);
        }
        if ((int) $bookedTicket->status === Status::BOOKED_EXPIRED) {
            return app(BookingSessionRecovery::class)->respond($request, 'expired_booking');
        }
        session()->put('booked_ticket_id', $bookedTicket->id);

        if ($request->filled('booked_ticket_id') && $bookedTicket->user_id) {
            $existingPayment = $bookedTicket->payment_record;
            if ($existingPayment && ((int) $existingPayment->method_code > 0
                || !in_array((int) $existingPayment->status, [Status::PAYMENT_INITIATE, Status::PAYMENT_PENDING], true))) {
                return $this->resumePayment($bookedTicket);
            }
        }

        $isKioskBooking = $bookedTicket->isKioskBooking();
        $gatewayCurrency = $this->paymentGateways->getEnabledGatewayCurrencies($isKioskBooking);

        // $bookedTicket = $bookedTicket->orderBy('id', 'desc');
        // if (!$booked_ticket_id) {
        //     $bookedTicket->where('user_id', auth()->user()->id);
        // }
        // $bookedTicket = $bookedTicket->first();
        if (auth()->user()) {
            $layout = 'layouts.master';
        } else {
            $layout = 'layouts.frontend';
        }
        $discounts = $isKioskBooking
            ? Discount::where('status', Status::ENABLE)->get()
            : collect();
        $paynamicsMethods = $this->paymentGateways->getEnabledPaynamicsMethods($isKioskBooking);
        $pageTitle = 'Payment Methods';
        return view('Template::user.payment.deposit', compact(
            'gatewayCurrency',
            'pageTitle',
            'bookedTicket',
            'layout',
            'discounts',
            'isKioskBooking',
            'paynamicsMethods'
        ));
    }

    public function resumePayment(BookedTicket $bookedTicket)
    {
        abort_unless(
            auth()->check() && (int) $bookedTicket->user_id === (int) auth()->id(),
            403
        );

        try {
            $deposit = app(\App\Services\OnlineBookingPaymentService::class)->ensureDeposit($bookedTicket);
        } catch (\RuntimeException $exception) {
            return to_route('user.ticket.history')->withNotify([['error', $exception->getMessage()]]);
        }

        if ((int) $deposit->status !== Status::PAYMENT_SUCCESS && $deposit->requiresPaynamicsReconciliation()) {
            return to_route('user.ticket.history')->withNotify([['error', \App\Services\PaynamicsPaymentService::RECONCILIATION_MESSAGE]]);
        }

        if ($this->pendingPaymentExpiration->expireIfDue($deposit)) {
            $notify[] = ['error', 'The payment window has expired. The reserved seats have been released.'];
            return to_route('user.ticket.history')->withNotify($notify);
        }

        session()->put([
            'Track' => $deposit->trx,
            'booked_ticket_id' => $bookedTicket->id,
            'pnr_number' => $bookedTicket->pnr_number,
            'paynamics_request_id' => $deposit->providerRequestId(),
        ]);

        if ((int) $deposit->status === Status::PAYMENT_SUCCESS) {
            return to_route('user.deposit.done');
        }

        if (!in_array((int) $deposit->status, [Status::PAYMENT_INITIATE, Status::PAYMENT_PENDING], true)) {
            $notify[] = ['error', 'This payment transaction can no longer be resumed.'];
            return to_route('user.ticket.history')->withNotify($notify);
        }
        if (!(int) $deposit->method_code && blank($deposit->pchannel)) {
            return to_route('user.deposit.index', ['booked_ticket_id' => $bookedTicket->id]);
        }

        $isPaynamicsPayment = filled($deposit->pchannel);

        if (!$isPaynamicsPayment) {
            $deposit->loadMissing('gateway');
            $isPaynamicsPayment = strtolower((string) $deposit->gateway?->alias)
                === PaymentGatewayService::PAYNAMICS;
        }

        if ($isPaynamicsPayment) {
            return app(PaynamicsProcessController::class)->resume($deposit);
        }

        return (int) $deposit->status === Status::PAYMENT_PENDING
            ? to_route('user.deposit.done')
            : to_route('user.deposit.confirm');
    }

    public function releaseSeats(Request $request)
    {
        $request->validate([
            'booked_ticket_id' => 'required|integer',
        ]);

        $sessionTicketId = (int) session('booked_ticket_id');
        $receipt = session('released_booking');

        if (is_array($receipt) && (int) ($receipt['ticket_id'] ?? 0) === (int) $request->booked_ticket_id
            && (!$sessionTicketId || $sessionTicketId === (int) $request->booked_ticket_id)) {
            return $this->seatReleaseResponse($request, $receipt['redirect_url']);
        }
        if (!$sessionTicketId) {
            return app(BookingSessionRecovery::class)->respond($request);
        }

        abort_unless($sessionTicketId === (int) $request->booked_ticket_id, 403);

        $redirectUrl = route('ticket', ['kiosk_id' => session('kiosk_id')]);
        $released = DB::transaction(function () use ($sessionTicketId, &$redirectUrl) {
            $ticket = BookedTicket::with(['deposit', 'trip'])
                ->whereKey($sessionTicketId)
                ->lockForUpdate()
                ->first();

            if (!$ticket) {
                return true;
            }

            if ($ticket->user_id && (int) $ticket->user_id !== (int) auth()->id()) {
                abort(403);
            }

            if ($ticket->kiosk_id && (int) $ticket->kiosk_id !== (int) session('kiosk_id')) {
                abort(403);
            }

            $placeholder = $ticket->deposit
                && !(int) $ticket->deposit->method_code
                && (int) $ticket->deposit->status === Status::PAYMENT_INITIATE
                && blank($ticket->deposit->pchannel);
            if ((int) $ticket->status !== Status::BOOKED_PENDING || ($ticket->deposit && !$placeholder)) {
                return false;
            }

            $redirectUrl = route('ticket.seats', [
                $ticket->trip_id,
                slug($ticket->trip?->title ?: 'trip'),
                'start_from' => $ticket->trip?->start_from,
                'end_to' => $ticket->trip?->end_to,
                'dropping_point' => $ticket->dropping_point,
                'kiosk_id' => $ticket->kiosk_id,
                'date_of_journey' => Carbon::parse($ticket->date_of_journey)->format('m/d/Y'),
            ]);

            if ($placeholder) {
                $ticket->deposit->status = Status::PAYMENT_EXPIRED;
                $ticket->deposit->save();
                $ticket->status = Status::BOOKED_EXPIRED;
                $ticket->save();
            } else {
                $ticket->slipSeriesNumbers()->delete();
                $ticket->delete();
            }

            return true;
        });

        if (!$released) {
            $message = 'This booking already has a payment transaction. Your seats were not released. Please check its payment status or ask the cashier before paying again.';
            if ($request->expectsJson()) {
                return response()->json(['code' => 'payment_already_started', 'message' => $message], 409);
            }

            return back()->withNotify([['error', $message]]);
        }

        session()->put('released_booking', ['ticket_id' => $sessionTicketId, 'redirect_url' => $redirectUrl]);
        session()->forget(['pnr_number', 'booked_ticket_id', 'seats', 'Track']);

        return $this->seatReleaseResponse($request, $redirectUrl);
    }

    private function seatReleaseResponse(Request $request, string $redirectUrl)
    {
        $message = 'Your previous seat selection has been released.';
        session()->flash('notify', [['success', $message]]);

        return $request->expectsJson()
            ? response()->json(['redirect_url' => $redirectUrl, 'message' => $message])
            : redirect()->to($redirectUrl, 303);
    }

    public function depositInsert(Request $request)
    {
        if (!session('booked_ticket_id')) {
            return app(BookingSessionRecovery::class)->respond($request);
        }
        $request->validate([
            'amount' => 'required|numeric|gt:0',
            'gateway' => 'required',
            'currency' => 'required',
            'passengers' => 'required|string',
            'use_shared_contact' => 'required|boolean',
            'shared_contact_number' => 'nullable|string|max:30',
            'pmethod' => 'nullable|string',
            'pchannel' => 'nullable|string',
        ]);
        $booked_ticket_id = session()->get('booked_ticket_id');
        $bookedTicket = BookedTicket::find($booked_ticket_id);
        if (!$bookedTicket) {
            return app(BookingSessionRecovery::class)->respond($request);
        }
        $isKioskBooking = $bookedTicket->isKioskBooking();
        if ($isKioskBooking) {
            abort_unless((int) $bookedTicket->kiosk_id === (int) session('kiosk_id'), 403);
        }
        if ($bookedTicket->user_id) {
            abort_unless((int) $bookedTicket->user_id === (int) auth()->id(), 403);
        }
        $existingPayment = $bookedTicket->payment_record;
        if ($existingPayment && (int) $existingPayment->status !== Status::PAYMENT_SUCCESS
            && $existingPayment->requiresPaynamicsReconciliation()) {
            return back()->withNotify([['error', \App\Services\PaynamicsPaymentService::RECONCILIATION_MESSAGE]]);
        }
        if ($existingPayment && ((int) $existingPayment->status === Status::PAYMENT_SUCCESS || filled($existingPayment->pchannel))) {
            if ($isKioskBooking) {
                session(['Track' => $existingPayment->trx]);
                return (int) $existingPayment->status === Status::PAYMENT_SUCCESS
                    ? to_route('user.deposit.done')
                    : app(PaynamicsProcessController::class)->resume($existingPayment);
            }
            return $this->resumePayment($bookedTicket);
        }
        if ($existingPayment && $this->pendingPaymentExpiration->isDue($existingPayment)) {
            $this->pendingPaymentExpiration->expireIfDue($existingPayment);
            return to_route('user.ticket.history')->withNotify([['error', 'The payment window has expired. Please make a new booking.']]);
        }
        $seats = is_array($bookedTicket->seats) ? $bookedTicket->seats : json_decode($bookedTicket->seats, true);
        $seats = array_values(array_filter($seats ?? []));

        $user = auth()->user();
        $gate = $this->paymentGateways->validateGatewayCurrency(
            $request->gateway,
            $request->currency,
            $isKioskBooking
        );
        $gatewayAlias = strtolower((string) ($gate->method?->alias ?: $gate->gateway_alias));
        $paynamicsChannel = null;

        if ($gatewayAlias === PaymentGatewayService::PAYNAMICS) {
            $request->validate([
                'pmethod' => ['required', 'string'],
                'pchannel' => ['required', 'string'],
            ]);
            $paynamicsChannel = $this->paymentGateways->validatePaynamicsChannel(
                $request->pmethod,
                $request->pchannel,
                $isKioskBooking
            );
        }

        $passengers = json_decode($request->passengers, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($passengers)) {
            $notify[] = ['error', 'Passenger details are invalid. Please review each selected seat.'];
            return back()->withNotify($notify);
        }

        $discounts = Discount::where('status', Status::ENABLE)->get()->keyBy('id');
        $manifest = [];
        $discountedPassengers = [];
        $discountAmount = 0;
        $unitPrice = getAmount($bookedTicket->unit_price);
        $useSharedContact = $request->boolean('use_shared_contact');
        $contactNumbers = app(PassengerContactService::class);
        $sharedContactNumber = $contactNumbers->normalize($request->shared_contact_number);

        if ($useSharedContact && !$contactNumbers->isValid($sharedContactNumber)) {
            $notify[] = ['error', 'Enter the shared contact number in 09XX XXX XXXX format.'];
            return back()->withInput()->withNotify($notify);
        }

        foreach ($seats as $seat) {
            $passenger = collect($passengers)->firstWhere('seat', $seat);

            if (!$passenger) {
                $notify[] = ['error', 'Please assign passenger details for seat ' . formatSeatLabel($seat) . '.'];
                return back()->withNotify($notify);
            }

            $passengerType = $passenger['passenger_type'] ?? 'regular';
            $name = trim(is_scalar($passenger['name'] ?? null) ? (string) $passenger['name'] : '');
            $idNumber = trim(is_scalar($passenger['id_number'] ?? null) ? (string) $passenger['id_number'] : '');
            $contactNumber = $useSharedContact
                ? $sharedContactNumber
                : $contactNumbers->normalize($passenger['contact_number'] ?? null);
            $discountId = isset($passenger['discount_id']) ? (int) $passenger['discount_id'] : null;
            $discount = null;
            $seatDiscount = 0;
            $seatFare = $unitPrice;

            if (!in_array($passengerType, ['regular', 'discounted'], true)) {
                $notify[] = ['error', 'Please select a valid passenger type for seat ' . formatSeatLabel($seat) . '.'];
                return back()->withNotify($notify);
            }

            if ($name === '') {
                $notify[] = ['error', 'Passenger name is required for seat ' . formatSeatLabel($seat) . '.'];
                return back()->withInput()->withNotify($notify);
            }

            if (mb_strlen($name) > 255) {
                $notify[] = ['error', 'Passenger name may not exceed 255 characters for seat ' . formatSeatLabel($seat) . '.'];
                return back()->withInput()->withNotify($notify);
            }

            if (!$contactNumbers->isValid($contactNumber)) {
                $notify[] = ['error', 'Enter a valid contact number in 09XX XXX XXXX format for seat ' . formatSeatLabel($seat) . '.'];
                return back()->withInput()->withNotify($notify);
            }

            if (!$isKioskBooking && $passengerType !== 'regular') {
                $notify[] = ['error', 'Discounted passengers are only available for kiosk bookings. Online bookings accept Regular passengers only.'];
                return back()->withNotify($notify);
            }

            if ($passengerType === 'discounted') {
                $discount = $discounts->get($discountId);

                if (!$discount) {
                    $notify[] = ['error', 'Please select a valid discount type for seat ' . formatSeatLabel($seat) . '.'];
                    return back()->withNotify($notify);
                }

                if ($name === '' || $idNumber === '') {
                    $notify[] = ['error', 'Discounted passengers must provide a name and ID number for seat ' . formatSeatLabel($seat) . '.'];
                    return back()->withNotify($notify);
                }

                $seatFare = $this->fareDiscounts->discountedFare(
                    $unitPrice,
                    (float) $discount->percentage
                );
                $seatDiscount = $unitPrice - $seatFare;
                $discountAmount += $seatDiscount;
            }

            $entry = [
                'seat' => $seat,
                'name' => $name,
                'passenger_type' => $passengerType,
                'discount_id' => $discount?->id,
                'discount_name' => $discount?->name,
                'discount_percentage' => $discount ? getAmount($discount->percentage) : 0,
                'id_number' => $passengerType === 'discounted' ? $idNumber : null,
                'contact_number' => $contactNumber,
                'base_fare' => getAmount($unitPrice),
                'discount_amount' => getAmount($seatDiscount),
                'fare' => getAmount($seatFare),
            ];

            $manifest[] = $entry;

            if ($passengerType === 'discounted') {
                $discountedPassengers[] = $entry;
            }
        }

        if (count($manifest) !== count($seats)) {
            $notify[] = ['error', 'Each selected seat must have one passenger assignment.'];
            return back()->withNotify($notify);
        }

        if (count($discountedPassengers) > 0 && !$request->boolean('discount_authorized')) {
            $notify[] = ['error', 'Discount authorization is required before proceeding to payment.'];
            return back()->withNotify($notify);
        }

        if (count($discountedPassengers) > 0 && !$request->authorization_reference) {
            $notify[] = ['error', 'Discount authorization details are incomplete.'];
            return back()->withNotify($notify);
        }

        $resumeExisting = false;
        try {
            $deposit = DB::transaction(function () use ($bookedTicket, $seats, $manifest, $discountAmount, $discountedPassengers, $gate, $user, $request, $isKioskBooking, $paynamicsChannel, &$resumeExisting) {
                // Recheck after locking: another submission or webhook may already have completed payment.
                $deposit = Deposit::where('booked_ticket_id', $bookedTicket->id)->lockForUpdate()->first();
                $ticket = BookedTicket::whereKey($bookedTicket->id)->lockForUpdate()->firstOrFail();
                $deposit ??= Deposit::where('booked_ticket_id', $ticket->id)->lockForUpdate()->first();
                if ($deposit && ((int) $deposit->status !== Status::PAYMENT_INITIATE || filled($deposit->pchannel)
                    || $deposit->paynamicsAttempts()->exists())) {
                    $resumeExisting = true;
                    return $deposit;
                }
                if ((int) $ticket->status !== Status::BOOKED_PENDING
                    || ($deposit && $this->pendingPaymentExpiration->isDue($deposit))) {
                    throw new \RuntimeException('This booking is no longer available for payment. Please check My Tickets.');
                }
                if (($ticket->seats ?: []) !== $seats || $ticket->getConflicts()->isNotEmpty()) {
                    throw new \RuntimeException('The selected seats are no longer available. Please review your booking before paying.');
                }
                $ticket->passenger_manifest = $manifest;
                $ticket->save();
                $discountedSubtotal = max($ticket->sub_total - $discountAmount, 0);
                $deposit ??= (new Deposit())->forceFill(['trx' => generateReqID(), 'created_at' => $ticket->created_at ?: now()]);
                // Unconfigured recovery placeholders are new payments, not historical charges.
                if (!$deposit->exists || !(int) $deposit->method_code || $deposit->fee_breakdown) {
                    $deposit->applyPerTicketFees((float) $gate->fixed_charge, (float) $gate->percent_charge, $discountedSubtotal, count($seats));
                }
                $charge = (float) $deposit->charge;
                $deposit->forceFill([
                    'user_id' => $user?->id,
                    'booked_ticket_id' => $ticket->id,
                    'method_code' => $gate->method_code,
                    'method_currency' => strtoupper($gate->currency),
                    'amount' => $ticket->sub_total, 'charge' => $charge, 'rate' => $gate->rate,
                    'btc_amount' => 0, 'btc_wallet' => '',
                    'status' => strtolower($gate->name) === 'cash' ? Status::PAYMENT_PENDING : Status::PAYMENT_INITIATE,
                    'expiry_limit' => $deposit->expiry_limit ?: $this->pendingPaymentExpiration->expiresAt($deposit->created_at, $isKioskBooking),
                    'success_url' => route('user.deposit.done'), 'failed_url' => urlPath('ticket'),
                    'final_amount' => ($discountedSubtotal + $charge) * $gate->rate,
                ]);
                if ($paynamicsChannel) {
                    $deposit->pchannel = $paynamicsChannel->code;
                    $deposit->pmethod = $paynamicsChannel->paymentMethod->code;
                }
                $deposit->save();

                if (count($discountedPassengers) > 0) {
                    $user_discount = UserDiscount::where('deposit_id', $deposit->id)->firstOrNew();
                    $user_discount->deposit_id = $deposit->id;
                    $user_discount->percentage = collect($discountedPassengers)->avg('discount_percentage') ?: 0;
                    $user_discount->amount = getAmount($discountAmount);
                    $user_discount->description = collect($discountedPassengers)->pluck('discount_name')->filter()->unique()->implode(', ');
                    $user_discount->id_number = collect($discountedPassengers)->pluck('id_number')->filter()->implode(', ');
                    $user_discount->passenger_name = collect($discountedPassengers)->pluck('name')->filter()->implode(', ');
                    $user_discount->passenger_manifest = $discountedPassengers;
                    $user_discount->authorization_method = $request->authorization_method;
                    $user_discount->authorized_by_admin_id = $request->authorized_by_admin_id;
                    $user_discount->authorized_by_name = $request->authorized_by_name;
                    $user_discount->authorization_reference = $deposit->trx . ' | ' . $request->authorization_reference;
                    $user_discount->authorized_at = now();
                    $user_discount->save();
                } else {
                    UserDiscount::where('deposit_id', $deposit->id)->delete();
                }

                return $deposit;
            }, 3);
        } catch (\RuntimeException $exception) {
            return back()->withInput()->withNotify([['error', $exception->getMessage()]]);
        }

        session()->put('Track', $deposit->trx);
        if ($resumeExisting) {
            if ($isKioskBooking) {
                return (int) $deposit->status === Status::PAYMENT_SUCCESS || blank($deposit->pchannel)
                    ? to_route('user.deposit.done') : app(PaynamicsProcessController::class)->resume($deposit);
            }
            return $this->resumePayment($bookedTicket->fresh());
        }

        if (strtolower($gate->name) === 'cash') {
            return to_route('user.deposit.done');
        }

        if ($paynamicsChannel) {
            $request->merge([
                'pmethod' => $paynamicsChannel->paymentMethod->code,
                'pchannel' => $paynamicsChannel->code,
            ]);

            return app(PaynamicsProcessController::class)->redirect($request);
        }

        return to_route('user.deposit.confirm');
    }

    public function done()
    {
        $track = session()->get('Track');
        if (!$track) {
            return app(BookingSessionRecovery::class)->respond(request());
        }
        $deposit = Deposit::where('trx', $track)->with([
            'gateway',
            'bookedTicket.user',
            'bookedTicket.trip.schedule',
            'bookedTicket.trip.fleetType',
            'bookedTicket.pickup',
            'bookedTicket.drop',
            'userDiscount',
        ])->firstOrFail();

        if (!in_array($deposit->status, [Status::PAYMENT_PENDING, Status::PAYMENT_SUCCESS])) {
            return to_route('user.deposit.confirm');
        }

        $ticket = $deposit->bookedTicket;
        $isPaynamicsPayment = !empty($deposit->pchannel)
            || strtolower((string) $deposit->gateway?->alias) === PaymentGatewayService::PAYNAMICS;
        $expiresAt = $deposit->expiry_limit
            ? Carbon::parse($deposit->expiry_limit)
            : ($isPaynamicsPayment
                ? Paynamics::expiresAt($ticket->isKioskBooking(), $deposit->created_at)
                : $this->pendingPaymentExpiration->expiresAt(
                    $deposit->created_at,
                    $ticket->isKioskBooking()
                ));

        if ($ticket->isKioskBooking()) {
            $layout = 'layouts.kiosk';
        } elseif (auth()->user()) {
            $layout = 'layouts.master';
        } else {
            $layout = 'layouts.frontend';
        }

        $paynamicsResponse = session('paynamics_callback_details');
        if (
            !is_array($paynamicsResponse)
            || ($paynamicsResponse['request_id'] ?? null) !== $deposit->providerRequestId()
        ) {
            $paynamicsResponse = null;
        }

        $pageTitle = (int) $deposit->status === Status::PAYMENT_SUCCESS
            ? 'Payment Confirmation'
            : 'Booking Voucher';
        $paynamicsRealtime = [
            'enabled' => (int) $deposit->status === Status::PAYMENT_PENDING
                && (!empty($deposit->pchannel)
                    || strtolower((string) $deposit->gateway?->alias) === PaymentGatewayService::PAYNAMICS),
            'endpoint' => route('user.paynamics.status'),
            'transaction_id' => $deposit->trx,
            'channel' => PaynamicsPaymentBroadcaster::channelFor($deposit->trx),
            'event' => PaynamicsPaymentBroadcaster::EVENT,
            'key' => config('services.pusher.key'),
            'cluster' => config('services.pusher.cluster', 'ap1'),
            'polling' => Paynamics::isSandbox(),
            'poll_interval_ms' => (int) config('paynamics.sandbox_poll_interval_ms', 3000),
        ];

        return view('Template::user.payment.done', compact(
            'deposit',
            'ticket',
            'paynamicsResponse',
            'paynamicsRealtime',
            'pageTitle',
            'layout',
            'expiresAt'
        ));
    }


    public function appDepositConfirm($hash)
    {
        try {
            $id = decrypt($hash);
        } catch (\Exception $ex) {
            abort(404);
        }
        $data = Deposit::where('id', $id)->where('status', Status::PAYMENT_INITIATE)->orderBy('id', 'DESC')->firstOrFail();
        $user = User::findOrFail($data->user_id);
        auth()->login($user);
        return to_route('user.deposit.confirm');
    }


    public function depositConfirm()
    {
        $track = session()->get('Track');
        if (!$track) {
            return app(BookingSessionRecovery::class)->respond(request());
        }

        $deposit = Deposit::where('trx', $track)
            ->where('status', Status::PAYMENT_INITIATE)
            ->orderBy('id', 'DESC')
            ->with(['gateway', 'bookedTicket'])
            ->firstOrFail();
        $isKioskBooking = $deposit->bookedTicket?->isKioskBooking() ?? false;
        $this->paymentGateways->validateGatewayCurrency(
            $deposit->method_code,
            $deposit->method_currency,
            $isKioskBooking
        );

        if (strtolower((string) $deposit->gateway?->alias) === PaymentGatewayService::PAYNAMICS) {
            return to_route('user.deposit.index', [
                'booked_ticket_id' => $deposit->booked_ticket_id,
                'kiosk_id' => $deposit->bookedTicket?->kiosk_id,
            ]);
        }

        if ($deposit->method_code >= 1000) {
            return to_route('user.deposit.manual.confirm');
        }


        $dirName = $deposit->gateway->alias;
        $new = __NAMESPACE__ . '\\' . ucfirst($dirName) . '\\ProcessController';

        $data = $new::process($deposit);
        $data = json_decode($data);


        if (isset($data->error)) {
            $notify[] = ['error', $data->message];
            return back()->withNotify($notify);
        }
        if (isset($data->redirect)) {
            return redirect($data->redirect_url);
        }

        // for Stripe V3
        if (@$data->session) {
            $deposit->btc_wallet = $data->session->id;
            $deposit->save();
        }


        if (auth()->user()) {
            $layout = 'layouts.master';
        } else {
            $layout = 'layouts.frontend';
        }
        if (session('kiosk_id')) {
            $layout = 'layouts.kiosk';
        }

        $ticket = BookedTicket::where('id', $deposit->booked_ticket_id)->with(['trip', 'pickup', 'drop'])->first();

        $pageTitle = 'Confirm Payment';
        return view("Template::$data->view", compact('data', 'pageTitle', 'deposit', 'ticket', 'layout'));
    }


    public static function userDataUpdate(
        $deposit,
        $isManual = null,
        bool $sendNotification = true,
        bool $allowLateProviderPayment = false,
        ?array $providerPayment = null
    ): bool
    {
        $allowed = [Status::PAYMENT_INITIATE, Status::PAYMENT_PENDING];
        if ($allowLateProviderPayment) {
            $allowed = array_merge($allowed, [Status::PAYMENT_EXPIRED, Status::PAYMENT_REJECT]);
        }
        if (!in_array((int) $deposit->status, $allowed, true)) {
            return false;
        }

        $payment = DB::transaction(function () use ($deposit, $allowed, $allowLateProviderPayment, $providerPayment) {
            $deposit = Deposit::whereKey($deposit->id)->lockForUpdate()->firstOrFail();

            if (!in_array((int) $deposit->status, $allowed, true)) {
                return null;
            }

            $bookedTicket = BookedTicket::whereKey($deposit->booked_ticket_id)->lockForUpdate()->firstOrFail();

            $reviewReason = null;
            if ($allowLateProviderPayment && ((int) $bookedTicket->status !== Status::BOOKED_PENDING
                || app(PendingPaymentExpirationService::class)->isDue($deposit))) {
                if (!in_array((int) $bookedTicket->status, [Status::BOOKED_PENDING, Status::BOOKED_EXPIRED], true)) {
                    $reviewReason = 'Payment received for a booking that is no longer pending. Please verify the booking before issuing a voucher.';
                } else {
                    $trip = \App\Models\Trip::whereKey($bookedTicket->trip_id)->lockForUpdate()->first();
                    $conflicts = $trip ? app(\App\Services\SeatConflictService::class)->unavailableSeats(
                        $trip, $bookedTicket->date_of_journey, $bookedTicket->pickup_point,
                        $bookedTicket->dropping_point, $bookedTicket->id, lockForUpdate: true
                    ) : $bookedTicket->seats;
                    if (array_intersect($bookedTicket->seats ?: [], $conflicts ?: [])) {
                        $reviewReason = 'Payment received after expiry, but the original seats are no longer available. Please contact staff for reassignment or refund.';
                    }
                }
            }

            $deposit->status = Status::PAYMENT_SUCCESS;
            if ($allowLateProviderPayment) {
                $deposit->booking_review_reason = $reviewReason;
                if ($providerPayment) {
                    $deposit->forceFill($providerPayment);
                }
            }
            $deposit->save();
            if (!$reviewReason) {
                $bookedTicket->status = Status::BOOKED_APPROVED;
                $bookedTicket->save();
                $bookedTicket->ensureSlipSeriesNumbers();
            }

            return [$deposit, $bookedTicket];
        });

        if (!$payment) {
            return false;
        }

        [$deposit, $bookedTicket] = $payment;
        try {
            app(CashierTransactionRecorder::class)->recordSold($deposit);
        } catch (\Throwable $exception) {
            report($exception);
        }
        $user = User::find($deposit->user_id);

        if (!$isManual && !$bookedTicket->kiosk_id) {
            try {
                $adminNotification = new AdminNotification();
                $adminNotification->user_id = isset($user->id) ? $user->id : null;
                $adminNotification->title = $deposit->booking_review_reason
                    ? 'Payment received - booking requires review: ' . $bookedTicket->pnr_number
                    : 'Payment successful via ' . ($deposit->gatewayCurrency()?->name ?: 'Paynamics');
                $adminNotification->click_url = urlPath('admin.vehicle.ticket.booked');
                $adminNotification->save();
            } catch (\Throwable $exception) {
                report($exception);
            }
        }


        if ($sendNotification && !$deposit->booking_review_reason) {
            try {
                app(PaymentSuccessNotifier::class)->send($deposit, $bookedTicket, (bool) $isManual);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return true;
    }

    public function manualDepositConfirm()
    {
        $track = session()->get('Track');
        if (!$track) {
            return app(BookingSessionRecovery::class)->respond(request());
        }
        $data = Deposit::with('gateway')->where('status', Status::PAYMENT_INITIATE)->where('trx', $track)->first();
        abort_if(!$data, 404);
        if ($data->method_code > 999) {
            $pageTitle = 'Confirm Payment';
            $method = $data->gatewayCurrency();
            $gateway = $method->method;
            if (auth()->user()) {
                $layout = 'layouts.master';
            } else {
                $layout = 'layouts.frontend';
            }
            if (session('kiosk_id')) {
                $layout = 'layouts.kiosk';
            }
            return view('Template::user.payment.manual', compact('data', 'pageTitle', 'method', 'gateway', 'layout'));
        }
        abort(404);
    }

    public function manualDepositUpdate(Request $request)
    {
        $track = session()->get('Track');
        if (!$track) {
            return app(BookingSessionRecovery::class)->respond($request);
        }

        $data = Deposit::with('gateway')->whereIn('status', [Status::PAYMENT_INITIATE, Status::PAYMENT_PENDING])->where('trx', $track)->first();
        abort_if(!$data, 404);
        $gatewayCurrency = $data->gatewayCurrency();
        $gateway = $gatewayCurrency->method;
        $formData = $gateway->form->form_data;

        $formProcessor = new FormProcessor();
        $validationRule = $formProcessor->valueValidation($formData);
        $request->validate($validationRule);
        $userData = $formProcessor->processFormData($request, $formData);


        $data->detail = $userData;
        $data->status = Status::PAYMENT_PENDING;
        $data->save();

        $bookedTicket = BookedTicket::find($data->booked_ticket_id);
        $bookedTicket->status = Status::BOOKED_PENDING;
        $bookedTicket->save();

        $adminNotification = new AdminNotification();
        $adminNotification->user_id = $data->user ? $data->user->id : 0;
        $adminNotification->title = 'Payment request from ';
        $adminNotification->click_url = urlPath('admin.deposit.details', $data->id);
        $adminNotification->save();

        notify($data->user, 'PAYMENT_REQUEST', [
            'method_name' => $data->gatewayCurrency()->name,
            'method_currency' => $data->method_currency,
            'method_amount' => showAmount($data->final_amount, currencyFormat: false),
            'amount' => showAmount($data->amount, currencyFormat: false),
            'charge' => showAmount($data->charge, currencyFormat: false),
            'rate' => showAmount($data->rate, currencyFormat: false),
            'trx' => $data->trx,
            'journey_date' => showDateTime($bookedTicket->date_of_journey, 'd m, Y'),
            'seats' => formatSeatLabel($bookedTicket->seats),
            'total_seats' => sizeof($bookedTicket->seats),
            'source' => $bookedTicket->pickup->name,
            'destination' => $bookedTicket->drop->name
        ]);


        $notify[] = ['success', 'You have deposit request has been taken'];

        if ($bookedTicket->kiosk_id) {
            return view('Template::user.print_ticket_kiosk', ['ticket' => $bookedTicket, 'pageTitle' => 'print']);
            //     return to_route('user.ticket.print', $bookedTicket->id)->withNotify($notify);

        }

        return to_route('user.ticket.history')->withNotify($notify);
    }
}
