<?php

namespace App\Http\Controllers\Admin;

use App\Constants\Status;
use App\Models\Deposit;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Gateway\PaymentController;
use App\Models\Admin;
use App\Models\BookedTicket;
use App\Models\Discount;
use App\Services\CashierTransactionRecorder;
use App\Services\PendingPaymentDiscountService;
use App\Services\PendingPaymentExpirationService;
use App\Services\PendingPaymentProcessingService;
use App\Services\PaymentSuccessNotifier;
use App\Services\Paynamics;
use App\Services\PaynamicsPaymentService;
use App\Services\TicketPassengerResolver;
use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use App\Exports\PaymentExport;
use Maatwebsite\Excel\Facades\Excel;

class DepositController extends Controller
{
    public function pending($userId = null)
    {
        app(PendingPaymentExpirationService::class)->expireDue();

        $pageTitle = 'Pending Deposits';
        $status = 'pending';
        $deposits = $this->depositData($status, userId: $userId);
        return view('admin.deposit.log', compact('pageTitle', 'deposits', 'status'));
    }

    public function scanPending(Request $request)
    {
        app(PendingPaymentExpirationService::class)->expireDue();

        $request->validate([
            'scan' => 'required|string|max:2048',
        ]);

        $scannedValue = trim($request->scan);
        $lookup = $scannedValue;

        // Ticket QR codes contain a search URL. Hardware scanners may also be
        // configured to send the PNR, reference number, or ticket number only.
        if (filter_var($scannedValue, FILTER_VALIDATE_URL)) {
            parse_str((string) parse_url($scannedValue, PHP_URL_QUERY), $query);
            $lookup = trim((string) ($query['search'] ?? $query['pnr'] ?? $scannedValue));
        }

        $deposit = Deposit::pending()
            ->with($this->pendingPaymentRelations())
            ->where(function ($query) use ($lookup) {
                $query->where('trx', $lookup)
                    ->orWhereHas('bookedTicket', function ($ticketQuery) use ($lookup) {
                        $ticketQuery->where('pnr_number', $lookup)
                            ->orWhere('series_number', $lookup)
                            ->orWhereHas('slipSeriesNumbers', fn ($slipQuery) => $slipQuery->where('id', $lookup));
                    });
            })
            ->latest('id')
            ->first();

        if (!$deposit) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'No pending payment was found for the scanned QR code.',
                ], 404);
            }

            $notify[] = ['error', 'No pending payment was found for the scanned QR code.'];
            return to_route('admin.deposit.pending')->withInput()->withNotify($notify);
        }

        if ($request->expectsJson()) {
            $claim = app(PendingPaymentProcessingService::class)->claim(
                $deposit,
                (int) auth('admin')->id()
            );

            if ($claim['status'] !== 'claimed') {
                if ($claim['status'] === 'expired') {
                    app(PendingPaymentExpirationService::class)->expireIfDue($deposit);
                }

                $message = match ($claim['status']) {
                    'busy' => 'This voucher is already being processed by another staff member.',
                    'expired' => 'This voucher has expired and was removed from pending payments.',
                    default => 'This voucher has already been processed.',
                };

                return response()->json(['message' => $message], $claim['status'] === 'busy' ? 409 : 410);
            }

            return response()->json(array_merge(
                $this->pendingPaymentPayload($deposit),
                $this->pendingProcessingPayload($deposit, $claim)
            ));
        }

        $notify[] = ['info', 'Pending payments must be processed through the new POS modal on the Pending Payments page.'];
        return to_route('admin.deposit.pending')->withNotify($notify);
    }

    public function pendingStatus(Request $request)
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'max:100'],
            'ids.*' => ['required', 'integer'],
        ]);

        app(PendingPaymentExpirationService::class)->expireDue();

        return response()->json([
            'active_ids' => Deposit::pending()
                ->whereIntegerInRaw('id', array_values(array_unique($validated['ids'])))
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values(),
        ]);
    }

    public function renewProcessing(Request $request)
    {
        $validated = $request->validate([
            'deposit_id' => ['required', 'integer'],
            'processing_token' => ['required', 'string', 'size:64'],
        ]);
        $deposit = Deposit::findOrFail($validated['deposit_id']);
        $renewed = app(PendingPaymentProcessingService::class)->renew(
            $deposit,
            (int) auth('admin')->id(),
            $validated['processing_token']
        );

        if (!$renewed) {
            return response()->json([
                'message' => 'This payment processing session is no longer active.',
            ], 409);
        }

        return response()->json(['success' => true]);
    }

    public function confirmPendingPayment(
        Request $request,
        PendingPaymentProcessingService $processing
    ) {
        $validated = $request->validate([
            'deposit_id' => ['required', 'integer'],
            'processing_token' => ['required', 'string', 'size:64'],
            'confirmation_attempt_id' => ['nullable', 'string', 'max:100'],
        ]);
        $admin = auth('admin')->user();
        $attemptId = $request->header('X-Payment-Attempt-ID')
            ?: ($validated['confirmation_attempt_id'] ?? null)
            ?: (string) Str::uuid();
        $startedAt = microtime(true);
        $deposit = Deposit::with('bookedTicket')->findOrFail($validated['deposit_id']);
        $logContext = [
            'attempt_id' => $attemptId,
            'deposit_id' => (int) $deposit->id,
            'admin_id' => (int) $admin->id,
        ];

        Log::info('Pending payment confirmation started', $logContext);

        if ((int) $deposit->status === Status::PAYMENT_SUCCESS) {
            if ((int) $deposit->processed_by_admin_id !== (int) $admin->id) {
                Log::warning('Pending payment was already completed by another cashier', $logContext);

                return response()->json([
                    'code' => 'payment_already_processed',
                    'message' => 'This payment was already processed by another staff member.',
                ], 409);
            }

            Log::info('Pending payment confirmation returned its completed result', $logContext + [
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ]);

            return response()->json($this->confirmedPaymentPayload($deposit, $attemptId));
        }

        if ((int) $deposit->status !== Status::PAYMENT_PENDING
            || !$processing->renew($deposit, (int) $admin->id, $validated['processing_token'])) {
            Log::warning('Pending payment confirmation rejected an inactive processing claim', $logContext + [
                'status' => (int) $deposit->status,
                'processing_admin_id' => $deposit->processing_admin_id,
                'lease_expires_at' => $deposit->processing_lease_expires_at?->toIso8601String(),
            ]);

            return response()->json([
                'code' => 'processing_session_inactive',
                'message' => 'This payment processing session is no longer active.',
            ], 409);
        }

        if (!$deposit->bookedTicket) {
            Log::error('Pending payment confirmation has no associated ticket', $logContext);

            return response()->json([
                'code' => 'ticket_not_found',
                'message' => 'The ticket for this payment could not be found.',
                'reference' => $attemptId,
            ], 409);
        }

        try {
            $deposit->processed_by_name = $admin->name;
            $deposit->processed_by_admin_id = $admin->id;
            $deposit->save();

            $ticket = $deposit->bookedTicket;
            $ticket->approved_by = $admin->id;
            $ticket->save();

            // Complete the sale before preparing the PDF or contacting notification providers.
            $paymentCompleted = PaymentController::userDataUpdate($deposit, true, false);
            $deposit->refresh()->load('bookedTicket');
        } catch (\Throwable $exception) {
            report($exception);
            Log::error('Pending payment confirmation failed', $logContext + [
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            return response()->json([
                'code' => 'payment_confirmation_failed',
                'message' => 'Unable to complete this payment. Please try again.',
                'reference' => $attemptId,
            ], 500);
        }

        if ((int) $deposit->status !== Status::PAYMENT_SUCCESS) {
            Log::warning('Pending payment confirmation did not change the payment status', $logContext + [
                'status' => (int) $deposit->status,
            ]);

            return response()->json([
                'code' => 'payment_completion_failed',
                'message' => 'Unable to complete this payment. Please try again.',
                'reference' => $attemptId,
            ], 409);
        }

        if ($paymentCompleted) {
            $this->sendPaymentNotificationAfterResponse($deposit->id, $ticket->id);
        }

        Log::info('Pending payment confirmation completed', $logContext + [
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        return response()->json($this->confirmedPaymentPayload($deposit, $attemptId));
    }

    public function releaseProcessing(Request $request)
    {
        $validated = $request->validate([
            'deposit_id' => ['required', 'integer'],
            'processing_token' => ['required', 'string', 'size:64'],
        ]);
        $deposit = Deposit::find($validated['deposit_id']);

        if ($deposit) {
            app(PendingPaymentProcessingService::class)->release(
                $deposit,
                (int) auth('admin')->id(),
                $validated['processing_token']
            );
        }

        return response()->json(['success' => true]);
    }

    public function adjustPendingDiscount(
        Request $request,
        Deposit $deposit,
        PendingPaymentDiscountService $discounts,
        PendingPaymentProcessingService $processing
    ) {
        $validated = $request->validate([
            'seat' => ['required', 'string', 'max:30'],
            'action' => ['required', Rule::in(['apply', 'remove'])],
            'discount_id' => [Rule::requiredIf($request->input('action') === 'apply'), 'nullable', 'integer'],
            'id_number' => [Rule::requiredIf($request->input('action') === 'apply'), 'nullable', 'string', 'max:100'],
            'processing_token' => ['required', 'string', 'size:64'],
        ]);

        if (!$processing->renew($deposit, (int) auth('admin')->id(), $validated['processing_token'])) {
            return response()->json([
                'message' => 'This payment processing session is no longer active.',
            ], 409);
        }

        $deposit = $discounts->adjust(
            $deposit->id,
            trim($validated['seat']),
            $validated['action'],
            isset($validated['discount_id']) ? (int) $validated['discount_id'] : null,
            $validated['id_number'] ?? null,
            auth('admin')->user()
        );

        $deposit->load($this->pendingPaymentRelations());

        return response()->json([
            'message' => $validated['action'] === 'apply'
                ? 'Discount applied to the selected ticket.'
                : 'Discount removed from the selected ticket.',
            'payment' => array_merge(
                $this->pendingPaymentPayload($deposit),
                $this->pendingProcessingPayload($deposit)
            ),
        ]);
    }

    public function approved($userId = null)
    {
        $pageTitle = 'Approved Deposits';
        $status = 'approved';
        $deposits = $this->depositData($status, userId: $userId);
        return view('admin.deposit.log', compact('pageTitle', 'deposits', 'status'));
    }

    public function successful($userId = null)
    {
        $pageTitle = 'Successful Deposits';
        $status = 'successful';
        $deposits = $this->depositData($status, userId: $userId);
        return view('admin.deposit.log', compact('pageTitle', 'deposits', 'status'));
    }

    public function rejected($userId = null)
    {
        $pageTitle = 'Rejected Deposits';
        $status = 'rejected';
        $deposits = $this->depositData($status, userId: $userId);
        return view('admin.deposit.log', compact('pageTitle', 'deposits', 'status'));
    }

    public function initiated($userId = null)
    {
        $pageTitle = 'Initiated Deposits';
        $status = 'initiated';
        $deposits = $this->depositData($status, userId: $userId);
        return view('admin.deposit.log', compact('pageTitle', 'deposits', 'status'));
    }

    public function reconcilePayment(Request $request, Deposit $deposit)
    {
        $admin = $request->user('admin');
        abort_unless($admin && collect(['admin.deposit.list', 'admin.deposit.initiated', 'admin.deposit.rejected', 'admin.deposit.expired'])
            ->contains(fn ($permission) => $admin->isPermitted($permission)), 403);
        abort_unless(filled($deposit->pchannel) || strtolower((string) $deposit->gateway?->alias) === 'paynamics', 422, 'This is not a Paynamics payment.');
        $request->validate(['request_id' => ['nullable', 'string', 'max:100']]);
        $requestId = $request->input('request_id') ?: $deposit->providerRequestId();
        abort_unless(in_array($requestId, [$deposit->trx, $deposit->providerRequestId()], true)
            || $deposit->paynamicsAttempts()->where('request_id', $requestId)->exists(), 422, 'This request ID is not linked to this booking.');
        if ((int) $deposit->status === Status::PAYMENT_SUCCESS) {
            return back()->withNotify([['info', 'This payment has already been confirmed. No new payment was created.']]);
        }

        $payments = app(PaynamicsPaymentService::class);
        $attempt = $payments->remember($deposit, $requestId);
        $attempt->forceFill(['reconciled_by_admin_id' => $admin->id, 'reconciled_at' => now()])->save();
        try {
            $transaction = (new Paynamics(null))->queryTransaction($requestId);
            $payments->record($deposit, $requestId, $transaction);
            $payments->confirm($deposit, $requestId, $transaction);
            $deposit->refresh();
            Log::info('Manual Paynamics reconciliation', [
                'deposit_id' => $deposit->id, 'request_id' => $requestId, 'admin_id' => $admin->id,
                'response_code' => data_get($transaction, 'response_code'), 'payment_status' => $deposit->status,
            ]);
            if ((int) $deposit->status === Status::PAYMENT_SUCCESS) {
                $notify = [['success', $deposit->booking_review_reason
                    ? 'Payment verified. '.$deposit->booking_review_reason
                    : 'Paynamics confirmed payment. The original PNR and booking have been updated.']];
            } else {
                $code = data_get($transaction, 'response_code') ?: 'No response code';
                $message = trim((string) data_get($transaction, 'response_message')) ?: 'Payment has not been confirmed.';
                $notify = [['warning', "Paynamics: {$code} - {$message} Verify settlement with Paynamics or the acquiring bank before collecting another payment."]];
            }
        } catch (\Throwable $exception) {
            report($exception);
            $notify = [['error', 'Reconciliation could not confirm this payment. No new payment was created. Please verify the Request ID with Paynamics or the acquiring bank.']];
        }

        return back()->withNotify($notify);
    }

    public function expired($userId = null)
    {
        $pageTitle = 'Expired Deposits';
        $status = 'expired';
        $deposits = $this->depositData($status, userId: $userId);
        return view('admin.deposit.log', compact('pageTitle', 'deposits', 'status'));
    }

    public function deposit(Request $request, $userId = null)
    {
        $pageTitle = 'Deposit History';
        $paymentFilters = $this->validatedPaymentFilters($request);
        $paymentFilterOptions = $this->paymentFilterOptions();
        $depositData = $this->depositData(
            scope: null,
            summary: true,
            userId: $userId,
            paymentFilters: $paymentFilters
        );
        $deposits = $depositData['data'];
        $summary = $depositData['summary'];
        $successful = $summary['successful'];
        $pending = $summary['pending'];
        $rejected = $summary['rejected'];
        $initiated = $summary['initiated'];
        return view('admin.deposit.log', compact(
            'pageTitle',
            'deposits',
            'successful',
            'pending',
            'rejected',
            'initiated',
            'paymentFilters',
            'paymentFilterOptions'
        ));
    }

    protected function depositData($scope = null, $summary = false, $userId = null, array $paymentFilters = [])
    {
        $request = request();
        $relations = [
            'user',
            'gateway',
            'paynamicsAttempts',
            'userDiscount',
            'processedBy',
            'bookedTicket.kiosk',
            'bookedTicket.pickup',
            'bookedTicket.drop',
            'bookedTicket.trip.schedule',
            'bookedTicket.trip.fleetType',
            'bookedTicket.slipSeriesNumbers',
        ];

        if ($scope) {
            $deposits = Deposit::$scope()->with($relations);
            if ($scope == 'approved' || $scope == 'rejected') {
                $deposits = $deposits->where('processed_by_admin_id', auth('admin')->id());
            }
        } else {
            $deposits = Deposit::with($relations);
        }

        if ($userId) {
            $deposits->where('user_id', $userId);
        }

        if ($request->method_code && $request->method_code != 'all') {
            $deposits->where('method_code', request('method_code'));
        }

        $deposits->paymentSearch($request->search, $scope !== 'pending');

        if (!$scope && $paymentFilters) {
            $deposits->paymentFilters($paymentFilters);
        }

        if (request()->filled('date')) {
            [$from, $to] = explode(' - ', $request->date);

            $deposits->whereBetween(
                DB::raw('DATE(created_at)'),
                [
                    Carbon::parse(trim($from))->toDateString(),
                    Carbon::parse(trim($to))->toDateString(),
                ]
            );
        }


        if ($request->method_code && $request->method_code != 'all') {
            // if ($request->method_code != Status::GOOGLE_PAY) {
            //     $method = Gateway::where('alias', $request->method_code)->firstOrFail();
            //     $deposits = $deposits->where('method_code', $method->code);
            // } else {
            //     $deposits = $deposits->where('method_code', Status::GOOGLE_PAY);
            // }
        }

        if (!$summary) {
            return $deposits->orderBy('id', 'desc')->paginate(getPaginate());
        } else {
            $successful = clone $deposits;
            $pending = clone $deposits;
            $rejected = clone $deposits;
            $initiated = clone $deposits;

            $successfulSummary = $successful->where('status', Status::PAYMENT_SUCCESS)->sum('amount');
            $pendingSummary = $pending->where('status', Status::PAYMENT_PENDING)->sum('amount');
            $rejectedSummary = $rejected->where('status', Status::PAYMENT_REJECT)->sum('amount');
            $initiatedSummary = $initiated->where('status', Status::PAYMENT_INITIATE)->sum('amount');

            return [
                'data' => $deposits->orderBy('id', 'desc')->paginate(getPaginate()),
                'summary' => [
                    'successful' => $successfulSummary,
                    'pending' => $pendingSummary,
                    'rejected' => $rejectedSummary,
                    'initiated' => $initiatedSummary,
                ]
            ];
        }
    }

    private function pendingPaymentRelations(): array
    {
        return [
            'user',
            'userDiscount',
            'bookedTicket.pickup',
            'bookedTicket.drop',
            'bookedTicket.trip.schedule',
            'bookedTicket.trip.fleetType',
            'bookedTicket.slipSeriesNumbers',
            'bookedTicket.activeSlipSeriesNumbers',
        ];
    }

    private function pendingPaymentPayload(Deposit $deposit): array
    {
        $deposit->loadMissing($this->pendingPaymentRelations());
        $ticket = $deposit->bookedTicket;
        $manifest = collect($ticket->passenger_manifest ?: ($deposit->userDiscount?->passenger_manifest ?: []))
            ->keyBy(fn ($passenger) => trim((string) ($passenger['seat'] ?? '')));
        $seats = collect($ticket->seats ?: $manifest->keys())
            ->map(fn ($seat) => trim((string) $seat))
            ->filter()
            ->unique()
            ->values();
        $fallbackTicketFare = (float) ($ticket->unit_price ?: ((float) $deposit->amount / max($seats->count(), 1)));
        $fallbackPassengerName = $deposit->userDiscount?->passenger_name
            ?: $deposit->user?->fullname
            ?: 'Guest';
        $fallbackPassengerType = getPassengerType($deposit);
        $tickets = $seats->map(function ($seat) use (
            $manifest,
            $fallbackPassengerName,
            $fallbackPassengerType,
            $fallbackTicketFare
        ) {
            $passenger = (array) $manifest->get((string) $seat, []);
            $isDiscounted = ($passenger['passenger_type'] ?? 'regular') === 'discounted';

            return [
                'number' => null,
                'seat' => $seat,
                'fare' => (float) ($passenger['fare'] ?? $fallbackTicketFare),
                'base_fare' => (float) ($passenger['base_fare'] ?? $fallbackTicketFare),
                'discount_amount' => (float) ($passenger['discount_amount'] ?? 0),
                'discount_id' => $passenger['discount_id'] ?? null,
                'discount_name' => $passenger['discount_name'] ?? null,
                'discount_percentage' => (float) ($passenger['discount_percentage'] ?? 0),
                'id_number' => $passenger['id_number'] ?? null,
                'contact_number' => app(\App\Services\PassengerContactService::class)->format(
                    $passenger['contact_number'] ?? null
                ),
                'is_discounted' => $isDiscounted,
                'passenger_name' => ($passenger['name'] ?? null) ?: $fallbackPassengerName,
                'passenger_type' => $passenger
                    ? ($isDiscounted ? ($passenger['discount_name'] ?? 'Discounted') : 'Regular')
                    : $fallbackPassengerType,
            ];
        })->values();

        return [
            'deposit_id' => $deposit->id,
            'ticket_id' => $ticket->id,
            'pnr' => $ticket->pnr_number,
            'trip' => $ticket->pickup->name . ' via ' . $ticket->drop->name,
            'route' => $ticket->pickup->name . ' via ' . $ticket->drop->name,
            'bus_type' => $ticket->trip->fleetType->name,
            'departure_time' => Carbon::parse($ticket->trip->schedule->start_from)->format('g:i A'),
            'travel_date' => Carbon::parse($ticket->date_of_journey)->format('D, M d, Y'),
            'amount' => (float) $deposit->final_amount,
            'payment_fee' => (float) $deposit->charge,
            'payment_fee_computation' => $deposit->paymentFeeComputation(),
            'discount_amount' => (float) $tickets->sum('discount_amount'),
            'can_adjust_discounts' => $ticket->isKioskBooking(),
            'passenger_name' => $fallbackPassengerName,
            'passenger_type' => $fallbackPassengerType,
            'processed_by' => auth('admin')->user()->name,
            'processing_token' => $deposit->processing_token,
            'processing_lease_expires_at' => $deposit->processing_lease_expires_at?->toIso8601String(),
            'heartbeat_url' => route('admin.deposit.pending.processing.heartbeat'),
            'release_url' => route('admin.deposit.pending.processing.release'),
            'confirmation_url' => route('admin.deposit.pending.confirm'),
            'tickets' => $tickets,
            'discounts' => Discount::query()
                ->where('status', Status::ENABLE)
                ->orderBy('name')
                ->get(['id', 'name', 'percentage'])
                ->map(fn (Discount $discount) => [
                    'id' => $discount->id,
                    'name' => $discount->name,
                    'percentage' => (float) $discount->percentage,
                ])
                ->values(),
            'discount_adjust_url' => route('admin.deposit.pending.discount', $deposit),
            'reject_url' => route('admin.deposit.reject'),
            'validate_url' => url("api/ticket/validate-deposit/{$deposit->id}"),
            'print_url' => url("api/ticket/download/reservation-slip/{$ticket->id}"),
            'reservation_slip_url' => route('admin.trip.reservationSlip', $ticket->id),
        ];
    }

    private function pendingProcessingPayload(Deposit $deposit, ?array $claim = null): array
    {
        return [
            'processing_token' => $claim['token'] ?? $deposit->processing_token,
            'processing_lease_expires_at' => $claim['lease_expires_at']
                ?? $deposit->processing_lease_expires_at?->toIso8601String(),
            'heartbeat_url' => route('admin.deposit.pending.processing.heartbeat'),
            'release_url' => route('admin.deposit.pending.processing.release'),
        ];
    }

    private function confirmedPaymentPayload(Deposit $deposit, ?string $attemptId = null): array
    {
        $ticket = $deposit->bookedTicket;

        return [
            'success' => true,
            'confirmation_attempt_id' => $attemptId,
            'print_url' => url("api/ticket/download/reservation-slip/{$ticket->id}"),
            'reservation_slip_url' => route('admin.trip.reservationSlip', $ticket->id),
        ];
    }

    private function sendPaymentNotificationAfterResponse(int $depositId, int $ticketId): void
    {
        app()->terminating(function () use ($depositId, $ticketId) {
            try {
                $deposit = Deposit::find($depositId);
                $ticket = BookedTicket::find($ticketId);

                if ($deposit && $ticket && (int) $deposit->status === Status::PAYMENT_SUCCESS) {
                    app(PaymentSuccessNotifier::class)->send($deposit, $ticket, true);
                }
            } catch (\Throwable $exception) {
                report($exception);
            }
        });
    }

    private function validatedPaymentFilters(Request $request): array
    {
        $dateToRules = ['nullable', 'date', 'before_or_equal:today'];
        if ($request->filled('date_from')) {
            $dateToRules[] = 'after_or_equal:date_from';
        }

        $validated = $request->validate([
            'search' => 'nullable|string|max:255',
            'date_from' => 'nullable|date|before_or_equal:today',
            'date_to' => $dateToRules,
            'source' => ['nullable', Rule::in(['kiosk', 'online', 'counter'])],
            'payment_method' => ['nullable', 'string', 'max:150'],
            'payment_status' => ['nullable', Rule::in([
                Status::PAYMENT_INITIATE,
                Status::PAYMENT_SUCCESS,
                Status::PAYMENT_PENDING,
                Status::PAYMENT_REJECT,
                Status::PAYMENT_EXPIRED,
            ])],
            'processed_by' => ['nullable', 'string', 'max:100'],
        ]);

        return collect($validated)->only([
            'date_from',
            'date_to',
            'source',
            'payment_method',
            'payment_status',
            'processed_by',
        ])->map(fn ($value) => is_string($value) ? trim($value) : $value)->all();
    }

    private function paymentFilterOptions(): array
    {
        $paymentMethods = Deposit::query()
            ->select('method_code', 'pchannel')
            ->with('gateway:id,code,name')
            ->distinct()
            ->get()
            ->map(function (Deposit $deposit) {
                $channel = trim((string) $deposit->pchannel);
                $label = $channel !== ''
                    ? getPaynamicsPChannel($channel, true)
                    : ($deposit->gateway?->name ?: ($deposit->methodName() ?: 'Method ' . $deposit->method_code));

                return [
                    'value' => $channel !== '' ? 'channel:' . $channel : 'method:' . $deposit->method_code,
                    'label' => $label,
                ];
            })
            ->filter(fn (array $option) => filled($option['label']))
            ->unique('value')
            ->sortBy(fn (array $option) => strtolower($option['label']))
            ->values();

        $processorIds = Deposit::query()
            ->whereNotNull('processed_by_admin_id')
            ->distinct()
            ->pluck('processed_by_admin_id');
        $processors = Admin::query()
            ->whereIn('id', $processorIds)
            ->orderBy('name')
            ->get(['id', 'name', 'username'])
            ->map(fn (Admin $admin) => [
                'value' => 'admin:' . $admin->id,
                'label' => $admin->name ?: $admin->username,
            ]);

        if (Deposit::query()->whereNull('processed_by_admin_id')->exists()) {
            $processors->push(['value' => 'system', 'label' => 'System / Payment Gateway']);
        }

        return [
            'sources' => [
                ['value' => 'kiosk', 'label' => 'Kiosk'],
                ['value' => 'online', 'label' => 'Online'],
                ['value' => 'counter', 'label' => 'Counter'],
            ],
            'payment_methods' => $paymentMethods,
            'payment_statuses' => [
                ['value' => Status::PAYMENT_INITIATE, 'label' => 'Initiated'],
                ['value' => Status::PAYMENT_PENDING, 'label' => 'Pending'],
                ['value' => Status::PAYMENT_SUCCESS, 'label' => 'Successful'],
                ['value' => Status::PAYMENT_REJECT, 'label' => 'Rejected'],
                ['value' => Status::PAYMENT_EXPIRED, 'label' => 'Expired'],
            ],
            'processed_by' => $processors,
        ];
    }

    public function overrideStatus(Request $request)
    {
        $validated = $request->validate([
            'deposit_id' => ['required', 'integer', 'exists:deposits,id'],
            'status' => ['required', Rule::in([
                Status::PAYMENT_INITIATE,
                Status::PAYMENT_PENDING,
                Status::PAYMENT_SUCCESS,
                Status::PAYMENT_REJECT,
                Status::PAYMENT_EXPIRED,
            ])],
        ]);

        $successfulDeposit = DB::transaction(function () use ($validated) {
            $deposit = Deposit::whereKey($validated['deposit_id'])->lockForUpdate()->firstOrFail();
            $wasSuccessful = (int) $deposit->status === Status::PAYMENT_SUCCESS;
            $deposit->status = (int) $validated['status'];
            $deposit->processed_by_admin_id = auth('admin')->id();
            $deposit->processed_by_name = auth('admin')->user()->name;
            $deposit->save();

            if (!$wasSuccessful && (int) $validated['status'] === Status::PAYMENT_SUCCESS && $deposit->booked_ticket_id) {
                $bookedTicket = BookedTicket::whereKey($deposit->booked_ticket_id)->lockForUpdate()->first();

                if ($bookedTicket) {
                    $bookedTicket->status = Status::BOOKED_APPROVED;
                    $bookedTicket->save();
                    $bookedTicket->ensureSlipSeriesNumbers();

                    return $deposit;
                }
            }

            return null;
        });

        if ($successfulDeposit) {
            try {
                app(CashierTransactionRecorder::class)->recordSold($successfulDeposit);
            } catch (\Throwable $exception) {
                report($exception);
            }

            $successfulDeposit->loadMissing(['user', 'bookedTicket']);
            $bookedTicket = $successfulDeposit->bookedTicket;

            if (
                $bookedTicket
                && !$bookedTicket->isKioskBooking()
                && filled($successfulDeposit->user?->email)
            ) {
                try {
                    app(PaymentSuccessNotifier::class)->send(
                        $successfulDeposit,
                        $bookedTicket,
                        false,
                        ['email']
                    );
                } catch (\Throwable $exception) {
                    report($exception);
                }
            }
        }

        $notify[] = ['success', 'Payment status overridden successfully'];
        return back()->withNotify($notify);
    }

    public function details($id)
    {
        $deposit = Deposit::where('id', $id)->with([
            'user',
            'gateway',
            'userDiscount',
            'bookedTicket.pickup',
            'bookedTicket.drop',
            'bookedTicket.trip.schedule',
            'bookedTicket.trip.fleetType',
            'bookedTicket.slipSeriesNumbers',
        ])->firstOrFail();

        $deposit->load('paynamicsAttempts');

        $ticket = $deposit->bookedTicket;
        $ticket->setRelation('deposit', $deposit);
        $ticket->setRelation('user', $deposit->user);

        $manifest = collect($ticket->passenger_manifest ?: ($deposit->userDiscount?->passenger_manifest ?: []));
        $seats = collect($ticket->seats ?: $manifest->pluck('seat')->all())
            ->map(fn ($seat) => trim((string) $seat))
            ->filter()
            ->unique()
            ->values();
        $passengerResolver = app(TicketPassengerResolver::class);
        $passengers = $seats->isNotEmpty()
            ? $seats->map(fn ($seat) => $passengerResolver->forSeat($ticket, $seat))
            : collect([$passengerResolver->forSeat($ticket, '')]);
        $passengerNames = $passengers
            ->pluck('name')
            ->map(fn ($name) => trim((string) $name))
            ->filter()
            ->unique()
            ->values();
        $passengerContacts = $passengers
            ->pluck('contact_number')
            ->filter()
            ->unique()
            ->values();

        if ($deposit->status == Status::PAYMENT_PENDING && blank($deposit->pchannel)) {
            $notify[] = ['info', 'Pending payments must be processed through the new POS modal on the Pending Payments page.'];
            return to_route('admin.deposit.pending')->withNotify($notify);
        }

        if (!$deposit->user) {
            $pageTitle = "Requested payment from {$deposit->bookedTicket->kiosk->name}";
        } else {
            $pageTitle = $deposit->user->username . ' requested ' . showAmount($deposit->amount);
        }
        $details = ($deposit->detail != null) ? json_encode($deposit->detail) : null;
        return view('admin.deposit.detail', compact(
            'pageTitle',
            'deposit',
            'details',
            'passengerNames',
            'passengerContacts',
            'seats'
        ));
    }


    public function approve($id)
    {
        $notify[] = ['error', 'Legacy POS approval is disabled. Please process pending payments through the new POS modal.'];
        return to_route('admin.deposit.pending')->withNotify($notify);
    }

    public function reject(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
            'message' => 'required|string|max:255'
        ]);
        $deposit = Deposit::where('id', $request->id)->where('status', Status::PAYMENT_PENDING)->firstOrFail();
        $deposit->processed_by_name = auth('admin')->user()->name;
        $deposit->processed_by_admin_id = auth('admin')->user()->id;
        $deposit->admin_feedback = $request->message;
        $deposit->status = Status::PAYMENT_REJECT;
        $deposit->save();

        $bookedTicket = BookedTicket::find($deposit->booked_ticket_id);
        $bookedTicket->status = 0;
        $bookedTicket->save();


        notify($deposit->user, 'PAYMENT_REJECT', [
            'method_name' => $deposit->gatewayCurrency()->name,
            'method_currency' => $deposit->method_currency,
            'method_amount' => showAmount($deposit->final_amount, currencyFormat: false),
            'amount' => showAmount($deposit->amount, currencyFormat: false),
            'charge' => showAmount($deposit->charge, currencyFormat: false),
            'rate' => showAmount($deposit->rate, currencyFormat: false),
            'trx' => $deposit->trx,
            'rejection_message' => $request->message,
            'journey_date' => showDateTime($bookedTicket->date_of_journey, 'd m, Y'),
            'seats' => formatSeatLabel($bookedTicket->seats),
            'total_seats' => sizeof($bookedTicket->seats),
            'source' => $bookedTicket->pickup->name,
            'destination' => $bookedTicket->drop->name
        ]);

        $notify[] = ['success', 'Deposit request rejected successfully'];
        return to_route('admin.deposit.pending')->withNotify($notify);
    }

    public function export()
    {
        $file_name = "Deposits";

        return Excel::download(
            new PaymentExport,
            $file_name . ' - ' . date('Ymdhi') . '.xlsx'
        );
    }
}
