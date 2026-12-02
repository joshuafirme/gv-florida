<?php

namespace App\Http\Controllers\Gateway\Paynamics;

use App\Constants\Status;
use App\Models\BookedTicket;
use App\Models\Deposit;
use App\Http\Controllers\Gateway\PaymentController;
use App\Models\PaynamicsWebhookLog;
use App\Models\PaynamicsPaymentAttempt;
use App\Services\Paynamics;
use App\Services\PaynamicsPaymentService;
use App\Services\PaynamicsPaymentBroadcaster;
use App\Services\PendingPaymentExpirationService;
use App\Services\PaymentGatewayService;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Storage;


class ProcessController extends Controller
{
    public function __construct(
        private readonly PaymentGatewayService $paymentGateways,
        private readonly PendingPaymentExpirationService $pendingPaymentExpiration
    ) {
    }

    /*
     * Stripe Gateway
     */
    public static function process($deposit)
    {

        $alias = ucfirst($deposit->gateway->alias);

        $send['track'] = $deposit->trx;
        $send['view'] = 'user.payment.' . $alias;
        $send['method'] = 'post';
        $send['url'] = route('ipn.' . $alias);

        return json_encode($send);
    }

    public function bookedQuery($bookedTicket)
    {
        return $bookedTicket->getConflicts();
    }

    public function redirect(Request $request)
    {
        $request->validate([
            'pmethod' => ['required', 'string'],
            'pchannel' => ['required', 'string'],
        ]);

        try {
            $booked_ticket_id = session()->get('booked_ticket_id');

            $ticket = BookedTicket::with('deposit')->findOrFail($booked_ticket_id);
            abort_unless($ticket->deposit, 404);
            if ($ticket->user_id) {
                abort_unless((int) $ticket->user_id === (int) auth()->id(), 403);
            }
            if ((int) $ticket->deposit->status === Status::PAYMENT_SUCCESS) {
                return to_route('user.deposit.done');
            }
            if ($ticket->deposit->requiresPaynamicsReconciliation()) {
                throw new \RuntimeException(PaynamicsPaymentService::RECONCILIATION_MESSAGE);
            }
            if ($this->pendingPaymentExpiration->isDue($ticket->deposit)) {
                $this->pendingPaymentExpiration->expireIfDue($ticket->deposit);
                throw new \RuntimeException('The payment window has expired. Please make a new booking.');
            }
            $isKioskBooking = $ticket->isKioskBooking();
            $this->paymentGateways->validateGatewayCurrency(
                $ticket->deposit->method_code,
                $ticket->deposit->method_currency,
                $isKioskBooking
            );
            $channel = $this->paymentGateways->validatePaynamicsChannel(
                $request->pmethod,
                $request->pchannel,
                $isKioskBooking
            );

            $ticket->deposit->pchannel = $channel->code;
            $ticket->deposit->pmethod = $channel->paymentMethod->code;
            $ticket->deposit->save();

            $booked_tickets = $this->bookedQuery($ticket);
            if ($booked_tickets->count() > 0) {
                $notify[] = ['error', "The selected seats are already booked. Please go back and select different seats."];
                return back()->withNotify($notify);
            }
            // $booked_tickets

            $payments = app(PaynamicsPaymentService::class);
            $stored = $this->storedCreateResponse($ticket->deposit->providerRequestId());
            if ($stored && PaynamicsPaymentService::hasUncertainResponse($stored)) {
                $payments->record($ticket->deposit, $ticket->deposit->providerRequestId(), $stored);
                throw new \RuntimeException(PaynamicsPaymentService::RECONCILIATION_MESSAGE);
            }
            $paynamics = new Paynamics(request()->user());
            $paynamics->data = $ticket;
            if ($stored && $this->transactionCanContinue($stored)) {
                $transaction = $stored;
            } else {
                $uncertain = PaynamicsPaymentAttempt::where('request_id', $ticket->deposit->providerRequestId())
                    ->whereIn('status', ['uncertain', 'creating'])->exists();
                if ($uncertain) {
                    $transaction = $this->getTransaction($ticket->deposit->providerRequestId());
                    $payments->record($ticket->deposit, $ticket->deposit->providerRequestId(), $transaction);
                    if (data_get($transaction, 'response_code') === 'GR001') {
                        $payments->confirm($ticket->deposit, $ticket->deposit->providerRequestId(), $transaction);
                        return to_route('user.deposit.done');
                    }
                    if (data_get($transaction, 'response_code') === 'GR033') {
                        return to_route('user.paynamics.response', ['request_id' => $ticket->deposit->providerRequestId()]);
                    }
                }
                $attempt = $payments->begin($ticket->deposit, $uncertain || (bool) $stored);
                $transaction = $paynamics->createTransaction($channel, $attempt->request_id);
                $payments->record($ticket->deposit, $attempt->request_id, $transaction);
            }

            if ($transaction?->response_code === 'GR011') {
                // Query a duplicate request before creating another potentially chargeable request.
                $transaction = $this->getTransaction($ticket->deposit->providerRequestId());
                $payments->record($ticket->deposit, $ticket->deposit->providerRequestId(), $transaction);
                if (!$this->transactionCanContinue($transaction)) {
                    $attempt = $payments->begin($ticket->deposit, true);
                    $transaction = $paynamics->createTransaction($channel, $attempt->request_id);
                }
                $payments->record($ticket->deposit, $ticket->deposit->providerRequestId(), $transaction);
            }

            if (!$this->transactionCanContinue($transaction)) {
                if ($ticket->deposit->requiresPaynamicsReconciliation()) {
                    throw new \RuntimeException(PaynamicsPaymentService::RECONCILIATION_MESSAGE);
                }
                $message = trim((string) data_get($transaction, 'response_message'))
                    ?: 'Paynamics could not generate the payment QR. Please try again.';
                $advice = trim((string) data_get($transaction, 'response_advise'));
                $notify[] = ['error', $advice ? $message . ' ' . $advice : $message];

                return back()->withNotify($notify);
            }

            if (strtoupper(trim((string) data_get($transaction, 'response_code'))) === 'GR001') {
                session()->put('paynamics_request_id', $transaction->request_id);
                $payments->confirm($ticket->deposit, $ticket->deposit->providerRequestId(), $transaction);

                return to_route('user.deposit.done');
            }

            DB::transaction(function () use ($ticket, $transaction, $isKioskBooking) {
                $deposit = Deposit::whereKey($ticket->deposit->id)->lockForUpdate()->firstOrFail();
                if (!in_array((int) $deposit->status, [Status::PAYMENT_INITIATE, Status::PAYMENT_PENDING], true)) {
                    return;
                }
                $deposit->status = Status::PAYMENT_PENDING;
                $deposit->pay_reference = data_get($transaction, 'pay_reference') ?: $deposit->pay_reference;
                $deposit->expiry_limit ??= $transaction->expiry_limit
                    ?? Paynamics::expiresAt($isKioskBooking, $deposit->created_at)->format('Y-m-d H:i:s');
                $deposit->save();
            });
            $ticket->deposit->refresh();
            if ((int) $ticket->deposit->status === Status::PAYMENT_SUCCESS) {
                return to_route('user.deposit.done');
            }

            if ((int) $ticket->deposit->status !== Status::PAYMENT_PENDING) {
                throw new \RuntimeException('This payment window is no longer active. Please check My Tickets.');
            }
            $this->restoreBookingSession($ticket, $ticket->deposit);
            session()->put('paynamics_response_id', $transaction->response_id ?? null);

            session()->forget('seats');

            if ($transaction && $this->isValidPaymentActionUrl((string) ($transaction->payment_action_info ?? ''))) {
                return redirect()->to($transaction->payment_action_info);
            } else if ($transaction && isset($transaction->direct_otc_info)) {
                $ticket->deposit->pay_reference = $transaction->pay_reference ?? $ticket->deposit->pay_reference;
                $ticket->deposit->save();

                Storage::put(
                    "paynamics/direct-otc/{$ticket->deposit->providerRequestId()}.json",
                    json_encode($transaction)
                );

                return to_route('user.paynamics.response', [
                    'request_id' => $ticket->deposit->providerRequestId(),
                ]);
            }
            return to_route('user.paynamics.response', [
                'request_id' => $ticket->deposit->providerRequestId(),
            ]);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);
            $notify[] = ['error', $exception instanceof \RuntimeException
                ? $exception->getMessage()
                : 'Unable to start the payment. Your booking is saved. Use Pay Now in My Tickets to retry.'];
            return back()->withNotify($notify);
        }
    }

    public function resume(Deposit $deposit)
    {
        $deposit->loadMissing('bookedTicket');
        $ticket = $deposit->bookedTicket;

        abort_unless($ticket, 404);

        $this->restoreBookingSession($ticket, $deposit);
        if ((int) $deposit->status !== Status::PAYMENT_SUCCESS && $deposit->requiresPaynamicsReconciliation()) {
            return to_route('user.ticket.history')->withNotify([['error', PaynamicsPaymentService::RECONCILIATION_MESSAGE]]);
        }
        $transaction = $this->storedCreateResponse($deposit->providerRequestId());
        $paymentAction = trim((string) data_get($transaction, 'payment_action_info'));
        $storedTransactionFailed = $transaction && !$this->transactionCanContinue($transaction);

        if (!$storedTransactionFailed && $this->isValidPaymentActionUrl($paymentAction)) {
            return redirect()->away($paymentAction);
        }

        if (
            ((int) $deposit->status === Status::PAYMENT_INITIATE || $storedTransactionFailed)
            && filled($deposit->pmethod)
            && filled($deposit->pchannel)
        ) {
            $this->restoreBookingSession($ticket, $deposit);

            $retryRequest = Request::create(route('user.paynamics.redirect'), 'POST', [
                'pmethod' => $deposit->pmethod,
                'pchannel' => $deposit->pchannel,
            ]);
            $retryRequest->setUserResolver(fn () => request()->user());

            return $this->redirect($retryRequest);
        }

        return to_route('user.paynamics.response', [
            'request_id' => $deposit->providerRequestId(),
        ]);
    }

    public function response(Request $request)
    {
        $deposit = $this->callbackDeposit($request);
        if (!$deposit) {
            return $this->callbackUnavailable('response');
        }

        $ticket = $deposit->bookedTicket;
        $this->restoreBookingSession($ticket, $deposit);

        $verifiedTransaction = null;

        try {
            $verifiedTransaction = $this->getTransaction($request->attributes->get('paynamics_request_id', $deposit->providerRequestId()));
            if ($verifiedTransaction) {
                app(PaynamicsPaymentService::class)->record(
                    $deposit, $request->attributes->get('paynamics_request_id', $deposit->providerRequestId()), $verifiedTransaction
                );
            }
            $this->syncProviderDetails($deposit, $verifiedTransaction);
        } catch (\Throwable $exception) {
            report($exception);
        }

        $transaction = $verifiedTransaction;

        if (!$transaction && $request->hasAny(['response_code', 'response_message', 'response_advise'])) {
            $transaction = (object) $request->only([
                'request_id',
                'response_code',
                'response_message',
                'response_advise',
                'pay_reference',
                'pchannel',
                'timestamp',
            ]);
            if (PaynamicsPaymentService::hasUncertainResponse($transaction)) {
                app(PaynamicsPaymentService::class)->record($deposit, $request->attributes->get('paynamics_request_id', $deposit->providerRequestId()), $transaction);
            }
        }

        $isSuccessfulResponse = ($verifiedTransaction?->response_code ?? null) === 'GR001';

        if (
            $isSuccessfulResponse
            && !isset($verifiedTransaction->direct_otc_info)
        ) {
            try {
                app(PaynamicsPaymentService::class)->confirm(
                    $deposit, $request->attributes->get('paynamics_request_id', $deposit->providerRequestId()), $verifiedTransaction
                );
            } catch (\RuntimeException $exception) {
                report($exception);
                return to_route('user.ticket.history')->withNotify([['error', $exception->getMessage()]]);
            }
        }

        $deposit->refresh();
        $ticket->refresh();
        $callbackState = (int) $deposit->status !== Status::PAYMENT_SUCCESS && $deposit->requiresPaynamicsReconciliation()
            ? 'review' : ((int) $deposit->status === Status::PAYMENT_SUCCESS
            ? 'success'
            : ((int) $deposit->status === Status::PAYMENT_PENDING ? 'pending' : 'failed'));
        $callbackDetails = $this->callbackDetails($deposit, $transaction, $callbackState);
        session()->put('paynamics_callback_details', $callbackDetails);

        if (
            (int) $deposit->status === Status::PAYMENT_SUCCESS
            || ((int) $deposit->status === Status::PAYMENT_PENDING
                && ($ticket->isKioskBooking() || Paynamics::isSandbox()))
        ) {
            return to_route('user.deposit.done');
        }

        $layout = $this->bookingLayout($ticket);
        $pageTitle = $callbackState === 'pending' ? 'Payment Pending' : 'Payment Response';

        return view('templates/basic/user/payment/response/paynamics', compact(
            'ticket',
            'deposit',
            'transaction',
            'callbackDetails',
            'callbackState',
            'pageTitle',
            'layout'
        ));
    }

    public function cancel(Request $request)
    {
        $deposit = $this->callbackDeposit($request);
        if (!$deposit) {
            return $this->callbackUnavailable('cancelled');
        }

        $ticket = $deposit->bookedTicket;
        $this->restoreBookingSession($ticket, $deposit);

        if ((int) $deposit->status === Status::PAYMENT_SUCCESS) {
            session()->put('paynamics_callback_details', $this->callbackDetails($deposit, null, 'success'));
            return to_route('user.deposit.done');
        }

        $transaction = (object) $request->only([
            'request_id',
            'response_code',
            'response_message',
            'response_advise',
            'pay_reference',
            'pchannel',
            'timestamp',
        ]);
        if ($request->hasAny(['response_code', 'response_message', 'response_advise'])
            && PaynamicsPaymentService::hasUncertainResponse($transaction)) {
            app(PaynamicsPaymentService::class)->record($deposit, $request->attributes->get('paynamics_request_id', $deposit->providerRequestId()), $transaction);
        }
        $callbackState = $deposit->requiresPaynamicsReconciliation() ? 'review' : 'cancelled';
        $callbackDetails = $this->callbackDetails($deposit, $transaction, $callbackState);
        session()->put('paynamics_callback_details', $callbackDetails);
        $layout = $this->bookingLayout($ticket);
        $pageTitle = 'Payment Cancelled';

        return view('templates/basic/user/payment/response/paynamics', compact(
            'ticket',
            'deposit',
            'transaction',
            'callbackDetails',
            'callbackState',
            'pageTitle',
            'layout'
        ));
    }

    public function getTransaction(?string $requestId)
    {
        if (!$requestId) {
            return null;
        }

        $paynamics = new Paynamics(request()->user());
        $transaction = $paynamics->queryTransaction($requestId);

        if ($transaction) {
            $transaction->request_id ??= $requestId;
            Storage::put("paynamics/{$requestId}.json", json_encode($transaction));
            return $transaction;
        }

        $directOtcPath = "paynamics/direct-otc/{$requestId}.json";

        return Storage::exists($directOtcPath)
            ? json_decode(Storage::get($directOtcPath))
            : null;
    }

    public function status(Request $request)
    {
        $transactionId = trim((string) session('Track'));
        $bookedTicketId = (int) session('booked_ticket_id');

        abort_unless($transactionId !== '' && $bookedTicketId > 0, 404);

        $deposit = Deposit::query()
            ->with(['gateway', 'bookedTicket'])
            ->where('trx', $transactionId)
            ->where('booked_ticket_id', $bookedTicketId)
            ->latest('id')
            ->firstOrFail();

        abort_unless($this->isPaynamicsDeposit($deposit), 404);

        $transaction = null;

        if ((int) $deposit->status !== Status::PAYMENT_SUCCESS) {
            try {
                $transaction = $this->getTransaction($deposit->providerRequestId());
                if ($transaction) {
                    app(PaynamicsPaymentService::class)->record($deposit, $deposit->providerRequestId(), $transaction);
                }
                $this->syncProviderDetails($deposit, $transaction);

                if (data_get($transaction, 'response_code') === 'GR001') {
                    app(PaynamicsPaymentService::class)->confirm($deposit, $deposit->providerRequestId(), $transaction);
                } else {
                    $deposit->refresh();
                    $this->pendingPaymentExpiration->expireIfDue($deposit);
                }
            } catch (\Throwable $exception) {
                report($exception);

                $deposit->refresh();
                if ($this->pendingPaymentExpiration->expireIfDue($deposit)) {
                    $deposit->refresh()->loadMissing(['gateway', 'bookedTicket']);
                    $payload = $this->paymentStatusPayload($deposit, null);
                    session()->put('paynamics_callback_details', $payload['details']);

                    return response()->json(['data' => $payload]);
                }

                return response()->json([
                    'message' => 'Payment status could not be refreshed yet. Live updates will remain active.',
                ], 503);
            }
        }

        $deposit->refresh()->loadMissing(['gateway', 'bookedTicket']);
        $payload = $this->paymentStatusPayload($deposit, $transaction);

        session()->put('paynamics_callback_details', $payload['details']);
        app(PaynamicsPaymentBroadcaster::class)->paymentUpdated($deposit->trx, $payload);

        return response()->json(['data' => $payload]);
    }

    private function callbackDeposit(Request $request): ?Deposit
    {
        $transactionIds = collect([
            $request->query('request_id'),
            $request->input('request_id'),
            $request->input('org_trxid'),
            $request->input('org_trxid2'),
            $request->input('original_transaction_id'),
        ])->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique()
            ->values();
        if ($transactionIds->isEmpty()) {
            $transactionIds = collect([session('paynamics_request_id'), session('Track')])->filter()->unique()->values();
        }

        $payReferences = collect([
            $request->input('pay_reference'),
        ])->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique()
            ->values();

        $query = Deposit::query()->with([
            'gateway',
            'userDiscount',
            'bookedTicket.user',
            'bookedTicket.trip.schedule',
            'bookedTicket.trip.fleetType',
            'bookedTicket.pickup',
            'bookedTicket.drop',
        ]);

        if ($transactionIds->isNotEmpty() || $payReferences->isNotEmpty()) {
            $deposit = app(PaynamicsPaymentService::class)->resolve($transactionIds->all(), $payReferences->first());

            if ($deposit?->bookedTicket) {
                $matched = $transactionIds->first(fn ($id) => $id === $deposit->trx || $id === $deposit->providerRequestId()
                    || $deposit->paynamicsAttempts()->where('request_id', $id)->exists());
                $request->attributes->set('paynamics_request_id', $matched ?: $deposit->providerRequestId());
                return $query->find($deposit->id);
            }
            return null;
        }

        $bookedTicketId = (int) session('booked_ticket_id');
        if (!$bookedTicketId) {
            return null;
        }

        return $query
            ->where('booked_ticket_id', $bookedTicketId)
            ->latest('id')
            ->first();
    }

    private function isPaynamicsDeposit(Deposit $deposit): bool
    {
        return filled($deposit->pchannel)
            || strtolower((string) $deposit->gateway?->alias) === PaymentGatewayService::PAYNAMICS;
    }

    private function syncProviderDetails(Deposit $deposit, mixed $transaction): void
    {
        if (!$transaction || (int) $deposit->status === Status::PAYMENT_SUCCESS) {
            return;
        }

        $payReference = trim((string) data_get($transaction, 'pay_reference'));
        $channel = trim((string) (
            data_get($transaction, 'pchannel')
            ?: data_get($transaction, 'direct_otc_info.0.pay_channel')
        ));
        $expiryLimit = data_get($transaction, 'expiry_limit');

        if ($payReference !== '') {
            $deposit->pay_reference = $payReference;
        }

        if ($channel !== '') {
            $deposit->pchannel = $channel;
        }

        if ($expiryLimit) {
            $providerExpiry = Carbon::parse($expiryLimit);
            if (!$deposit->expiry_limit || $providerExpiry->lt(Carbon::parse($deposit->expiry_limit))) {
                $deposit->expiry_limit = $providerExpiry->format('Y-m-d H:i:s');
            }
        } elseif (!$deposit->expiry_limit) {
            $isKioskBooking = $deposit->getAttribute('booked_ticket_id')
                && $deposit->bookedTicket?->isKioskBooking();
            $deposit->expiry_limit = Paynamics::expiresAt(
                (bool) $isKioskBooking,
                $deposit->created_at
            )->format('Y-m-d H:i:s');
        }

        if ($deposit->isDirty()) {
            $deposit->save();
        }
    }

    private function paymentStatusPayload(Deposit $deposit, mixed $transaction): array
    {
        $state = match ((int) $deposit->status) {
            Status::PAYMENT_SUCCESS => 'success',
            Status::PAYMENT_REJECT => 'failed',
            Status::PAYMENT_EXPIRED => 'expired',
            default => $this->providerTransactionState($transaction),
        };
        if ($state === 'success' && (int) $deposit->status !== Status::PAYMENT_SUCCESS) {
            $state = 'pending';
        }
        if ((int) $deposit->status !== Status::PAYMENT_SUCCESS && $deposit->requiresPaynamicsReconciliation()) {
            $state = 'review';
        }
        $details = $this->callbackDetails($deposit, $transaction, $state);

        return [
            'state' => $state,
            'is_paid' => $state === 'success',
            'transaction_id' => $deposit->trx,
            'payment_method' => $details['payment_channel'] ?: 'Paynamics',
            'amount' => (float) $deposit->final_amount,
            'amount_display' => showAmount($deposit->final_amount),
            'updated_at' => $deposit->updated_at?->toIso8601String(),
            'details' => $details,
        ];
    }

    private function providerTransactionState(mixed $transaction): string
    {
        $responseCode = strtoupper(trim((string) data_get($transaction, 'response_code')));

        return match ($responseCode) {
            '', 'GR033' => 'pending',
            'GR001' => 'success',
            default => 'failed',
        };
    }

    private function restoreBookingSession(BookedTicket $ticket, Deposit $deposit): void
    {
        session()->put([
            'Track' => $deposit->trx,
            'booked_ticket_id' => $ticket->id,
            'paynamics_request_id' => $deposit->providerRequestId(),
        ]);

        if ($ticket->isKioskBooking()) {
            session()->put('kiosk_id', $ticket->kiosk_id);
        } else {
            session()->forget('kiosk_id');
        }
    }

    private function storedCreateResponse(?string $requestId): mixed
    {
        if (!$requestId) {
            return null;
        }

        $attempt = PaynamicsPaymentAttempt::where('request_id', $requestId)->where('status', 'failed')->first();
        if ($attempt?->response) {
            return (object) array_merge($attempt->response, ['request_id' => $requestId]);
        }

        $path = "paynamics/responses/{$requestId}.json";

        if (!Storage::exists($path)) {
            return null;
        }

        return json_decode(Storage::get($path));
    }

    private function transactionCanContinue(mixed $transaction): bool
    {
        if (!$transaction || !filled(data_get($transaction, 'request_id'))) {
            return false;
        }

        return !PaynamicsPaymentService::hasUncertainResponse($transaction)
            && in_array(strtoupper(trim((string) data_get($transaction, 'response_code'))), ['GR001', 'GR033'], true);
    }

    private function isValidPaymentActionUrl(string $url): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    private function callbackDetails(Deposit $deposit, mixed $transaction, string $state): array
    {
        $channelCode = data_get($transaction, 'pchannel')
            ?: data_get($transaction, 'direct_otc_info.0.pay_channel')
            ?: $deposit->pchannel;
        $channelName = $channelCode ?: 'Paynamics';

        if ($channelCode) {
            try {
                $channelName = getPaynamicsPChannel($channelCode, true);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        $defaultMessage = match ($state) {
            'review' => PaynamicsPaymentService::RECONCILIATION_MESSAGE,
            'success' => 'Payment successfully confirmed.',
            'pending' => 'Your payment is pending confirmation.',
            'cancelled' => 'The Paynamics payment was cancelled. No payment was confirmed.',
            default => 'Paynamics could not confirm this payment.',
        };
        $providerMessage = trim((string) data_get($transaction, 'response_message'));

        return [
            'state' => $state,
            'request_id' => $deposit->providerRequestId(),
            'response_code' => data_get($transaction, 'response_code'),
            'message' => in_array($state, ['cancelled', 'review'], true) ? $defaultMessage : ($providerMessage ?: $defaultMessage),
            'advice' => data_get($transaction, 'response_advise'),
            'pay_reference' => data_get($transaction, 'pay_reference') ?: $deposit->pay_reference,
            'payment_channel' => $channelName,
            'payment_channel_code' => $channelCode,
            'timestamp' => data_get($transaction, 'timestamp') ?: now()->format('M d, Y h:i A'),
            'instructions' => data_get($transaction, 'direct_otc_info.0.pay_instructions'),
            'amount' => (float) $deposit->final_amount,
        ];
    }

    private function bookingLayout(BookedTicket $ticket): string
    {
        if ($ticket->isKioskBooking()) {
            return 'layouts.kiosk';
        }

        return auth()->check() ? 'layouts.master' : 'layouts.frontend';
    }

    private function callbackUnavailable(string $state)
    {
        $callbackState = $state === 'cancelled' ? 'cancelled' : 'failed';
        $callbackDetails = [
            'state' => $callbackState,
            'request_id' => request('request_id'),
            'response_code' => request('response_code'),
            'message' => 'We could not locate this payment transaction. Please return to the booking page or ask the cashier for assistance.',
            'advice' => null,
            'pay_reference' => request('pay_reference'),
            'payment_channel' => 'Paynamics',
            'payment_channel_code' => null,
            'timestamp' => now()->format('M d, Y h:i A'),
            'instructions' => null,
            'amount' => null,
        ];
        $ticket = null;
        $deposit = null;
        $transaction = null;
        $layout = 'layouts.frontend';
        $pageTitle = $callbackState === 'cancelled' ? 'Payment Cancelled' : 'Payment Response';

        return view('templates/basic/user/payment/response/paynamics', compact(
            'ticket',
            'deposit',
            'transaction',
            'callbackDetails',
            'callbackState',
            'pageTitle',
            'layout'
        ));
    }

    public function getPaymentDetails($request_id)
    {
        $path = "paynamics/{$request_id}.json";
        if (Storage::exists($path)) {
            $data = json_decode(Storage::get($path));
            if (isset($data->pchannel)) {
                $data->pchannel_name = getPaynamicsPChannel($data->pchannel, true);
            } else if (isset($data->direct_otc_info)) {
                $data->pchannel_name = getPaynamicsPChannel($data->direct_otc_info[0]->pay_channel, true);
            }
            return $data;
        }
        return abort(404, "File not found");
    }

    public function notification(Request $request)
    {
        $request->validate([
            'request_id' => 'nullable|string|max:100',
            'org_trxid' => 'nullable|string|max:100',
            'org_trxid2' => 'nullable|string|max:100',
            'original_transaction_id' => 'nullable|string|max:100',
            'pay_reference' => 'nullable|string|max:255',
            'response_code' => 'nullable|string|max:30',
        ]);
        $payload = $request->all();
        $requestId = data_get($payload, 'request_id');
        $originalTransactionId = data_get($payload, 'org_trxid')
            ?? data_get($payload, 'org_trxid2')
            ?? data_get($payload, 'original_transaction_id');
        $payReference = data_get($payload, 'pay_reference');

        $log = PaynamicsWebhookLog::create([
            'provider' => 'Paynamics',
            'event_type' => data_get($payload, 'event_type')
                ?? data_get($payload, 'payment_status')
                ?? data_get($payload, 'response_code'),
            'request_id' => $requestId,
            'original_transaction_id' => $originalTransactionId,
            'pay_reference' => $payReference,
            'status' => 'received',
            'payload' => $payload,
            'headers' => $this->safeWebhookHeaders($request),
            'ip_address' => $request->ip(),
            'received_at' => now(),
        ]);

        try {
            $payments = app(PaynamicsPaymentService::class);
            $deposit = $payments->resolve(array_filter([$requestId, $originalTransactionId]), $payReference);

            $log->deposit_id = $deposit?->id;

            $verified = null;
            $incomingCode = strtoupper(trim((string) data_get($payload, 'response_code')));
            if ($incomingCode === 'GR001' || ($deposit && ($incomingCode !== 'GR033' || PaynamicsPaymentService::hasUncertainResponse($payload)))) {
                if (!$deposit) {
                    throw new \RuntimeException('No payment transaction matches this Paynamics webhook.');
                }

                $candidateIds = array_filter([$originalTransactionId, $requestId]);
                $verifiedRequestId = collect($candidateIds)->first(fn ($id) => $id === $deposit->trx
                    || $id === $deposit->providerRequestId()
                    || $deposit->paynamicsAttempts()->where('request_id', $id)->exists());
                $verifiedRequestId ??= $deposit->providerRequestId();
                if (PaynamicsPaymentService::hasUncertainResponse($payload)) {
                    // An ambiguous notification may freeze retries, but never credits money.
                    $payments->record($deposit, $verifiedRequestId, (object) $payload);
                }
                // A browser or unsigned notification cannot mark a booking paid on its own.
                $verified = $this->getTransaction($verifiedRequestId);
                if ($incomingCode === 'GR001' && strtoupper((string) data_get($verified, 'response_code')) !== 'GR001') {
                    throw new \RuntimeException('Paynamics has not yet verified this payment as successful.');
                }
                $payments->record($deposit, $verifiedRequestId, $verified);
                if (data_get($verified, 'response_code') === 'GR001') {
                    $payments->confirm($deposit, $verifiedRequestId, $verified);
                }
            }

            if ($deposit) {
                $deposit->refresh();
                app(PaynamicsPaymentBroadcaster::class)->paymentUpdated(
                    $deposit->trx,
                    $this->paymentStatusPayload($deposit, $verified ?: (object) $payload)
                );
            }

            $responsePayload = [
                'status' => 'success',
                'payload' => $payload,
            ];

            $log->fill([
                'status' => 'processed',
                'http_status' => 200,
                'response' => $responsePayload,
                'processed_at' => now(),
            ])->save();

            $uid = preg_replace('/[^A-Za-z0-9_-]/', '_', $requestId ?: $originalTransactionId ?: $payReference ?: now()->format('Y-m-d_H-i-s'));
            try {
                Storage::put(
                    'paynamics/webhooks/'.$uid.'-'.$log->id.'.json',
                    json_encode($payload, JSON_PRETTY_PRINT)
                );
            } catch (\Throwable $storageException) {
                report($storageException);
            }

            return response()->json($responsePayload);
        } catch (\Throwable $exception) {
            report($exception);

            $responsePayload = [
                'status' => 'error',
                'message' => $exception instanceof \RuntimeException
                    ? $exception->getMessage()
                    : 'Unable to process Paynamics webhook.',
            ];
            $httpStatus = $exception instanceof \RuntimeException ? 422 : 503;

            $log->fill([
                'status' => 'failed',
                'http_status' => $httpStatus,
                'response' => $responsePayload,
                'error_message' => $exception->getMessage(),
                'processed_at' => now(),
            ])->save();

            return response()->json($responsePayload, $httpStatus);
        }
    }

    private function safeWebhookHeaders(Request $request): array
    {
        return collect($request->headers->all())
            ->except(['authorization', 'cookie', 'x-csrf-token', 'x-xsrf-token'])
            ->map(fn ($value) => is_array($value) && count($value) === 1 ? $value[0] : $value)
            ->all();
    }
}
