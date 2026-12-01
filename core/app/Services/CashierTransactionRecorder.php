<?php

namespace App\Services;

use App\Constants\Status;
use App\Models\Admin;
use App\Models\BookedTicket;
use App\Models\CashierTransactionEvent;
use App\Models\Deposit;
use App\Models\OnlineTicketValidation;
use App\Models\SlipSeriesNumber;
use App\Models\TicketCancellation;
use App\Models\TicketRefund;
use App\Models\TicketVoid;
use App\Models\Trip;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class CashierTransactionRecorder
{
    private FareDiscountService $fareDiscounts;
    private RouteStopService $routeStopService;

    public function __construct(
        private readonly TicketPassengerResolver $passengerResolver,
        ?FareDiscountService $fareDiscounts = null,
        ?RouteStopService $routeStopService = null
    ) {
        $this->fareDiscounts = $fareDiscounts ?? new FareDiscountService();
        $this->routeStopService = $routeStopService ?? new RouteStopService();
    }

    public function recordSold(Deposit $deposit): void
    {
        if ((int) $deposit->status !== Status::PAYMENT_SUCCESS) {
            return;
        }

        $deposit->loadMissing($this->depositRelations());
        $ticket = $deposit->bookedTicket;
        if (!$ticket) {
            return;
        }

        $completedAt = $deposit->completed_at ?: $deposit->created_at ?: now();

        foreach ($ticket->slipSeriesNumbers as $slip) {
            $snapshot = $this->ticketSnapshot($ticket, $slip);
            $passenger = $this->passengerResolver->forSeat($ticket, (string) $slip->seat);
            if (!empty($passenger['entry']['online_validation_id'])) {
                // The validation discount has its own event; preserve the original sale.
                $snapshot['fare'] = (float) $passenger['entry']['validation_original_fare'];
                $snapshot['base_fare'] = $snapshot['fare'];
                $snapshot['discount_amount'] = 0;
            }
            $soldEvent = $this->store(
                "sold:{$deposit->id}:{$slip->id}",
                $deposit->processed_by_admin_id ? (int) $deposit->processed_by_admin_id : null,
                'Sold',
                $snapshot,
                (float) $snapshot['fare'] + (float) $snapshot['surcharge_amount'],
                null,
                $completedAt
            );
            $this->restoreOriginalSoldTravelDetails($soldEvent);
        }
    }

    public function recordRefund(TicketRefund $refund): void
    {
        $refund->loadMissing($this->actionRelations());
        $snapshot = $this->ticketSnapshot($refund->bookedTicket, $refund->slipSeriesNumber);
        $snapshot = $this->withAuthorizationAudit(
            $snapshot,
            $refund->authorizedBy,
            $refund->processedBy,
            TransactionAuthorizationService::REFUND,
            $refund->created_at
        );

        $this->store(
            "refunded:{$refund->id}",
            (int) $refund->processed_by_admin_id,
            'Refunded',
            $snapshot,
            -(float) $refund->refund_amount,
            $refund->reason,
            $refund->created_at ?: now()
        );
    }

    public function recordCancellation(TicketCancellation $cancellation): void
    {
        $cancellation->loadMissing($this->actionRelations());
        $snapshot = $this->ticketSnapshot($cancellation->bookedTicket, $cancellation->slipSeriesNumber);
        $snapshot = $this->withAuthorizationAudit(
            $snapshot,
            $cancellation->authorizedBy,
            $cancellation->processedBy,
            TransactionAuthorizationService::CANCELLATION,
            $cancellation->created_at
        );

        $this->store(
            "cancelled:{$cancellation->id}",
            (int) $cancellation->processed_by_admin_id,
            'Cancelled',
            $snapshot,
            0,
            $cancellation->reason,
            $cancellation->created_at ?: now()
        );
    }

    public function recordVoid(TicketVoid $ticketVoid): void
    {
        $ticketVoid->loadMissing($this->actionRelations());
        $snapshot = $this->ticketSnapshot($ticketVoid->bookedTicket, $ticketVoid->slipSeriesNumber);
        $audit = $ticketVoid->transaction_snapshot ?: [];

        $snapshot = array_merge($snapshot, array_filter([
            'source' => $audit['booking_source'] ?? null,
            'pnr' => $audit['pnr'] ?? null,
            'reference_no' => $audit['reference'] ?? null,
            'passenger_name' => $audit['passenger_name'] ?? null,
            'passenger_type' => $audit['passenger_type'] ?? null,
            'passenger_id' => $audit['passenger_id'] ?? null,
            'journey_date' => $audit['date_of_journey_raw'] ?? null,
            'departure_time' => $audit['departure_time'] ?? null,
            'trip_class' => $audit['bus_type'] ?? null,
            'trip_route' => $audit['route_name'] ?? null,
            'seat_no' => $audit['seat'] ?? null,
            'payment_method' => $audit['payment_method'] ?? null,
            'fare' => $audit['fare'] ?? null,
        ], fn ($value) => $value !== null && $value !== ''));
        $snapshot = $this->withAuthorizationAudit(
            $snapshot,
            $ticketVoid->authorizedBy,
            $ticketVoid->processedBy,
            TransactionAuthorizationService::VOID,
            $ticketVoid->created_at
        );

        $this->store(
            "voided:{$ticketVoid->id}",
            (int) $ticketVoid->processed_by_admin_id,
            'Voided',
            $snapshot,
            -(float) $ticketVoid->returned_amount,
            $ticketVoid->reason,
            $ticketVoid->created_at ?: now()
        );
    }

    public function recordRebooking(
        BookedTicket $ticket,
        Collection $slips,
        int $adminId,
        string $reason,
        string $batchKey,
        array $history = [],
        ?Admin $authorizedBy = null,
        ?string $approvalRemarks = null,
        string $status = CashierTransactionEvent::STATUS_REBOOKED
    ): void {
        if (!in_array($status, [CashierTransactionEvent::STATUS_REBOOKED, CashierTransactionEvent::STATUS_SEAT_CHANGED], true)) {
            throw new \InvalidArgumentException('Unsupported rebooking transaction status.');
        }

        $ticket->loadMissing($this->ticketRelations());
        $slips = $slips->values();
        $performedBy = Admin::find($adminId);
        $eventKeyPrefix = $status === CashierTransactionEvent::STATUS_SEAT_CHANGED
            ? 'seat-changed'
            : 'rebooked';

        if ($slips->isEmpty()) {
            $snapshot = $this->bookingSnapshot($ticket);
            $snapshot = $this->withRebookingHistory($snapshot, $history, null, 0, $status);
            $snapshot = $this->withAuthorizationAudit(
                $snapshot,
                $authorizedBy,
                $performedBy,
                TransactionAuthorizationService::REBOOKING,
                now(),
                $approvalRemarks
            );
            $this->store(
                "{$eventKeyPrefix}:{$batchKey}:booking",
                $adminId,
                $status,
                $snapshot,
                0,
                $reason,
                now()
            );

            return;
        }

        foreach ($slips as $index => $slip) {
            $snapshot = $this->ticketSnapshot($ticket, $slip);
            $snapshot = $this->withRebookingHistory($snapshot, $history, $slip, $index, $status);
            $snapshot = $this->withAuthorizationAudit(
                $snapshot,
                $authorizedBy,
                $performedBy,
                TransactionAuthorizationService::REBOOKING,
                now(),
                $approvalRemarks
            );
            $this->store(
                "{$eventKeyPrefix}:{$batchKey}:{$slip->id}",
                $adminId,
                $status,
                $snapshot,
                0,
                $reason,
                now()
            );
        }
    }

    public function recordTransfer(
        BookedTicket $ticket,
        Collection $slips,
        int $adminId,
        string $status,
        string $reason,
        string $batchKey,
        array $history,
        float $cashAdjustment,
        ?Admin $authorizedBy = null,
        ?string $approvalRemarks = null,
        ?string $paymentMethod = null
    ): void {
        if (!in_array($status, TicketTransferService::TRANSACTION_STATUSES, true)) {
            throw new \InvalidArgumentException('Unsupported ticket transfer status.');
        }

        $ticket->loadMissing($this->ticketRelations());
        $performedBy = Admin::find($adminId);

        foreach ($slips->values() as $slip) {
            $snapshot = $this->ticketSnapshot($ticket, $slip);
            if (filled($paymentMethod)) {
                $snapshot['payment_method'] = trim($paymentMethod);
            }
            $snapshot = $this->withTransferHistory($snapshot, $history, $slip);
            $snapshot = $this->withAuthorizationAudit(
                $snapshot,
                $authorizedBy,
                $performedBy,
                TransactionAuthorizationService::TRANSFER,
                now(),
                $approvalRemarks
            );

            $this->store(
                "transferred:{$batchKey}:{$slip->id}",
                $adminId,
                $status,
                $snapshot,
                $cashAdjustment,
                $reason,
                now()
            );
        }
    }

    public function ticketSnapshotFor(BookedTicket $ticket, SlipSeriesNumber $slip): array
    {
        return $this->ticketSnapshot($ticket, $slip);
    }

    public function recordOnlineDiscountOverride(OnlineTicketValidation $validation): void
    {
        if (!$validation->discount_id || (float) $validation->discount_amount <= 0) {
            return;
        }

        $validation->loadMissing([
            'bookedTicket',
            'slipSeriesNumber.bookedTicket',
            'discount',
            'discountAppliedBy:id,name,username',
            'discountAuthorizedBy:id,name,username',
        ]);

        $ticket = $this->synchronizeOnlineValidationTicket($validation);

        if (!$ticket || !$validation->slipSeriesNumber) {
            return;
        }

        $snapshot = $this->ticketSnapshot($ticket, $validation->slipSeriesNumber);
        $originalPassenger = [
            'name' => $snapshot['passenger_name'] ?? 'Guest',
            'type' => $snapshot['passenger_type'] ?? 'Regular',
            'id_number' => $snapshot['passenger_id'] ?? null,
        ];
        $snapshot = array_merge($snapshot, [
            'passenger_name' => $validation->passenger_name ?: ($snapshot['passenger_name'] ?? 'Guest'),
            'passenger_type' => $validation->discount?->name ?: 'Discounted',
            'passenger_id' => $validation->passenger_id,
            'discount_amount' => (float) $validation->discount_amount,
            'fare' => (float) $validation->net_fare,
            'discount_override' => [
                'status' => 'Applied',
                'discount_id' => $validation->discount_id,
                'discount_name' => $validation->discount?->name,
                'percentage' => (float) $validation->discount_percentage,
                'original_fare' => (float) $validation->original_fare,
                'discount_amount' => (float) $validation->discount_amount,
                'net_fare' => (float) $validation->net_fare,
                'previous_passenger' => $originalPassenger,
                'passenger' => [
                    'name' => $validation->passenger_name ?: ($snapshot['passenger_name'] ?? 'Guest'),
                    'type' => $validation->discount?->name ?: 'Discounted',
                    'id_number' => $validation->passenger_id,
                ],
            ],
        ]);
        $snapshot = $this->withAuthorizationAudit(
            $snapshot,
            $validation->discountAuthorizedBy,
            $validation->discountAppliedBy,
            TransactionAuthorizationService::DISCOUNT_OVERRIDE,
            $validation->discount_authorized_at,
            $validation->approval_remarks
        );

        $this->store(
            "discount-override:{$validation->id}",
            $validation->discount_applied_by_admin_id,
            'Discount Override',
            $snapshot,
            -(float) $validation->discount_amount,
            $validation->reason,
            $validation->discount_authorized_at ?: now()
        );
    }

    public function recordOnlineValidation(OnlineTicketValidation $validation): void
    {
        if (!$validation->validated_at || !$validation->validated_by_admin_id) {
            return;
        }

        $validation->loadMissing([
            'bookedTicket',
            'slipSeriesNumber.bookedTicket',
            'validator:id,name,username',
            'discount',
            'discountAuthorizedBy:id,name,username',
        ]);

        $ticket = $this->synchronizeOnlineValidationTicket($validation);

        if (!$ticket || !$validation->slipSeriesNumber) {
            return;
        }

        $snapshot = $this->ticketSnapshot($ticket, $validation->slipSeriesNumber);
        if ($validation->discount_id) {
            $snapshot['passenger_name'] = $validation->passenger_name ?: $snapshot['passenger_name'];
            $snapshot['passenger_type'] = $validation->discount?->name ?: 'Discounted';
            $snapshot['passenger_id'] = $validation->passenger_id;
            $snapshot['discount_amount'] = (float) $validation->discount_amount;
            $snapshot['fare'] = (float) $validation->net_fare;
        }
        $snapshot['online_validation'] = [
            'validated_by_admin_id' => $validation->validated_by_admin_id,
            'validated_by_name' => $validation->validator?->name ?: $validation->validator?->username,
            'validated_at' => $validation->validated_at->toIso8601String(),
            'discount_override_applied' => (bool) $validation->discount_id,
            'discount_name' => $validation->discount?->name,
            'discount_amount' => (float) $validation->discount_amount,
            'net_fare' => (float) $validation->net_fare,
        ];

        $this->store(
            "online-validation:{$validation->id}",
            $validation->validated_by_admin_id,
            'Validated',
            $snapshot,
            0,
            'Online ticket validated for boarding.',
            $validation->validated_at
        );
    }

    private function bookingSnapshot(BookedTicket $ticket): array
    {
        $placeholder = new SlipSeriesNumber();
        $placeholder->seat = collect($ticket->seats ?? [])->first();

        return $this->ticketSnapshot($ticket, $placeholder);
    }

    private function synchronizeOnlineValidationTicket(OnlineTicketValidation $validation): ?BookedTicket
    {
        $currentTicket = $validation->slipSeriesNumber?->bookedTicket;
        if (!$currentTicket) {
            return $validation->bookedTicket;
        }

        $currentDepositId = $currentTicket->payment_record?->id;
        if ((int) $validation->booked_ticket_id !== (int) $currentTicket->id
            || (int) $validation->deposit_id !== (int) $currentDepositId) {
            $validation->forceFill([
                'booked_ticket_id' => $currentTicket->id,
                'deposit_id' => $currentDepositId,
            ])->saveQuietly();
        }

        $validation->setRelation('bookedTicket', $currentTicket);

        return $currentTicket;
    }

    private function withAuthorizationAudit(
        array $snapshot,
        ?Admin $authorizedBy,
        ?Admin $performedBy,
        string $transactionType,
        $authorizedAt,
        ?string $approvalRemarks = null
    ): array {
        if (!$authorizedBy) {
            return $snapshot;
        }

        $snapshot['authorization'] = [
            'result' => 'Approved',
            'transaction_type' => $transactionType,
            'authorized_by_admin_id' => $authorizedBy->id,
            'authorized_by_name' => $authorizedBy->name,
            'authorization_code_owner_id' => $authorizedBy->id,
            'authorization_code_owner_name' => $authorizedBy->name,
            'performed_by_admin_id' => $performedBy?->id,
            'performed_by_name' => $performedBy?->name,
            'authorized_at' => Carbon::parse($authorizedAt ?: now())->toIso8601String(),
            'approval_remarks' => filled($approvalRemarks) ? trim($approvalRemarks) : null,
        ];

        return $snapshot;
    }

    private function withRebookingHistory(
        array $snapshot,
        array $history,
        ?SlipSeriesNumber $slip,
        int $index,
        string $status = CashierTransactionEvent::STATUS_REBOOKED
    ): array {
        $sequenceQuery = CashierTransactionEvent::query()->where('status', $status);
        if ($slip?->id) {
            $sequenceQuery->where('slip_series_number_id', $slip->id);
        } else {
            $sequenceQuery->where('booked_ticket_id', $snapshot['booked_ticket_id'] ?? null)
                ->whereNull('slip_series_number_id');
        }

        $sequence = $sequenceQuery->count() + 1;
        $reference = $slip?->id ? (string) $slip->id : null;
        $previousSeat = $reference
            ? ($history['previous']['seats_by_reference'][$reference] ?? null)
            : ($history['previous']['seats'][$index] ?? null);
        $newSeat = $reference
            ? ($history['new']['seats_by_reference'][$reference] ?? $slip?->seat)
            : ($history['new']['seats'][$index] ?? $snapshot['seat_no'] ?? null);

        $snapshot['rebooking'] = array_merge($history, [
            'action_status' => $status,
            'sequence' => $sequence,
            'previous_seat' => $previousSeat,
            'new_seat' => $newSeat,
        ]);
        $snapshot['rebooking_sequence'] = $sequence;

        return $snapshot;
    }

    private function withTransferHistory(
        array $snapshot,
        array $history,
        SlipSeriesNumber $slip
    ): array {
        $sequence = CashierTransactionEvent::query()
            ->where('slip_series_number_id', $slip->id)
            ->whereIn('status', TicketTransferService::TRANSACTION_STATUSES)
            ->count() + 1;

        $snapshot['transfer'] = array_merge($history, ['sequence' => $sequence]);
        $snapshot['transfer_sequence'] = $sequence;

        return $snapshot;
    }

    public function backfillForDate(Admin $admin, Carbon $date): void
    {
        $this->backfillForPeriod($admin, $date, $date);
    }

    public function backfillForPeriod(Admin $admin, Carbon $dateFrom, Carbon $dateTo): void
    {
        $start = $dateFrom->copy()->startOfDay();
        $end = $dateTo->copy()->endOfDay();

        Deposit::successful()
            ->where('processed_by_admin_id', $admin->id)
            ->whereBetween('completed_at', [$start, $end])
            ->with($this->depositRelations())
            ->get()
            ->each(fn ($deposit) => $this->safely(fn () => $this->recordSold($deposit)));

        TicketRefund::where('processed_by_admin_id', $admin->id)
            ->whereBetween('created_at', [$start, $end])
            ->with($this->actionRelations())
            ->get()
            ->each(fn ($refund) => $this->safely(fn () => $this->recordRefund($refund)));

        TicketCancellation::where('processed_by_admin_id', $admin->id)
            ->whereBetween('created_at', [$start, $end])
            ->with($this->actionRelations())
            ->get()
            ->each(fn ($cancellation) => $this->safely(fn () => $this->recordCancellation($cancellation)));

        TicketVoid::where('processed_by_admin_id', $admin->id)
            ->whereBetween('created_at', [$start, $end])
            ->with($this->actionRelations())
            ->get()
            ->each(fn ($ticketVoid) => $this->safely(fn () => $this->recordVoid($ticketVoid)));

        OnlineTicketValidation::where(function ($query) use ($admin) {
            $query->where('validated_by_admin_id', $admin->id)
                ->orWhere('discount_applied_by_admin_id', $admin->id);
        })->where(function ($query) use ($start, $end) {
            $query->whereBetween('validated_at', [$start, $end])
                ->orWhereBetween('discount_authorized_at', [$start, $end]);
        })->get()->each(function ($validation) {
            $this->safely(fn () => $this->recordOnlineDiscountOverride($validation));
            $this->safely(fn () => $this->recordOnlineValidation($validation));
        });
    }

    public function backfillAllForDate(Carbon $date): void
    {
        $this->backfillAllForPeriod($date, $date);
    }

    public function backfillAllForPeriod(Carbon $dateFrom, Carbon $dateTo): void
    {
        $start = $dateFrom->copy()->startOfDay();
        $end = $dateTo->copy()->endOfDay();

        // Reconcile missing ledger entries once, in bounded batches across all cashiers.
        Deposit::successful()
            ->whereBetween('completed_at', [$start, $end])
            ->where(function ($payments) {
                $payments->whereDoesntHave('bookedTicket.slipSeriesNumbers')
                    ->orWhereHas('bookedTicket.slipSeriesNumbers', fn ($slips) => $slips
                        ->whereDoesntHave('transactionEvents', fn ($events) => $events
                            ->whereColumn('cashier_transaction_events.deposit_id', 'deposits.id')
                            ->where('status', 'Sold')));
            })
            ->with($this->depositRelations())
            ->lazyById(100)
            ->each(fn ($deposit) => $this->safely(fn () => $this->recordSold($deposit)));

        foreach ([
            [TicketRefund::class, 'refunded:', 'recordRefund'],
            [TicketCancellation::class, 'cancelled:', 'recordCancellation'],
            [TicketVoid::class, 'voided:', 'recordVoid'],
        ] as [$model, $prefix, $method]) {
            $query = $model::query()->whereNotNull('processed_by_admin_id')
                ->whereBetween('created_at', [$start, $end]);
            $this->missingEvent($query, $prefix)
                ->with($this->actionRelations())->lazyById(100)
                ->each(fn ($action) => $this->safely(fn () => $this->{$method}($action)));
        }

        $relations = array_merge(
            $this->ticketRelations('bookedTicket.'),
            $this->ticketRelations('slipSeriesNumber.bookedTicket.'),
            ['discount', 'validator:id,name,username', 'discountAppliedBy:id,name,username', 'discountAuthorizedBy:id,name,username']
        );
        $discounts = OnlineTicketValidation::query()->whereNotNull('discount_applied_by_admin_id')
            ->whereBetween('discount_authorized_at', [$start, $end]);
        $this->missingEvent($discounts, 'discount-override:')->with($relations)->lazyById(100)
            ->each(fn ($validation) => $this->safely(fn () => $this->recordOnlineDiscountOverride($validation)));

        $validations = OnlineTicketValidation::query()->whereNotNull('validated_by_admin_id')
            ->whereBetween('validated_at', [$start, $end]);
        $this->missingEvent($validations, 'online-validation:')->with($relations)->lazyById(100)
            ->each(fn ($validation) => $this->safely(fn () => $this->recordOnlineValidation($validation)));
    }

    private function missingEvent(Builder $query, string $prefix): Builder
    {
        $id = $query->getModel()->qualifyColumn('id');
        $eventKey = $query->getConnection()->getDriverName() === 'sqlite'
            ? "? || {$id}"
            : "CONCAT(?, {$id})";

        return $query->whereNotExists(fn ($events) => $events->selectRaw('1')
            ->from('cashier_transaction_events')
            ->whereRaw("cashier_transaction_events.event_key = {$eventKey}", [$prefix]));
    }

    private function store(
        string $eventKey,
        ?int $adminId,
        string $status,
        array $snapshot,
        float $amount,
        ?string $reason,
        $processedAt
    ): CashierTransactionEvent {
        $existingEvent = CashierTransactionEvent::where('event_key', $eventKey)->first();

        if ($existingEvent && $status === 'Sold' && $existingEvent->status === 'Sold') {
            $authoritativeProcessedAt = Carbon::parse($processedAt);

            if (!$existingEvent->processed_at?->equalTo($authoritativeProcessedAt)) {
                $existingEvent->forceFill(['processed_at' => $authoritativeProcessedAt])->save();
            }

            return $existingEvent;
        }

        if ($existingEvent && $existingEvent->status === 'Sold') {
            return $existingEvent;
        }

        return CashierTransactionEvent::updateOrCreate(
            ['event_key' => $eventKey],
            [
                'admin_id' => $adminId,
                'booked_ticket_id' => $snapshot['booked_ticket_id'] ?? null,
                'slip_series_number_id' => $snapshot['slip_series_number_id'] ?? null,
                'deposit_id' => $snapshot['deposit_id'] ?? null,
                'status' => $status,
                'processed_at' => $processedAt,
                'source' => $snapshot['source'] ?? null,
                'pnr' => $snapshot['pnr'] ?? null,
                'reference_no' => $snapshot['reference_no'] ?? null,
                'passenger_name' => $snapshot['passenger_name'] ?? null,
                'passenger_type' => $snapshot['passenger_type'] ?? null,
                'passenger_id' => $snapshot['passenger_id'] ?? null,
                'journey_date' => $snapshot['journey_date'] ?? null,
                'departure_time' => $this->normalizeTime($snapshot['departure_time'] ?? null),
                'trip_class' => $snapshot['trip_class'] ?? null,
                'trip_route' => $snapshot['trip_route'] ?? null,
                'seat_no' => $snapshot['seat_no'] ?? null,
                'drop_off' => $snapshot['drop_off'] ?? null,
                'km_post' => $snapshot['km_post'] ?? null,
                'payment_method' => $snapshot['payment_method'] ?? null,
                'base_fare' => (float) ($snapshot['base_fare'] ?? $snapshot['fare'] ?? 0),
                'discount_amount' => (float) ($snapshot['discount_amount'] ?? 0),
                'surcharge_amount' => (float) ($snapshot['surcharge_amount'] ?? 0),
                'amount' => round($amount, 2),
                'reason' => $reason,
                'snapshot' => $snapshot,
            ]
        );
    }

    private function restoreOriginalSoldTravelDetails(CashierTransactionEvent $soldEvent): void
    {
        if (!$soldEvent->slip_series_number_id || !$soldEvent->processed_at) {
            return;
        }

        $rebookingEvent = CashierTransactionEvent::query()
            ->where('slip_series_number_id', $soldEvent->slip_series_number_id)
            ->where('status', 'Rebooked')
            ->where(function ($query) use ($soldEvent) {
                $query->where('processed_at', '>', $soldEvent->processed_at)
                    ->orWhere(function ($sameTime) use ($soldEvent) {
                        $sameTime->where('processed_at', $soldEvent->processed_at)
                            ->where('id', '>', $soldEvent->id);
                    });
            })
            ->orderBy('processed_at')
            ->orderBy('id')
            ->first();

        if (!$rebookingEvent) {
            return;
        }

        $rebookingSnapshot = $rebookingEvent->snapshot ?: [];
        $history = $rebookingSnapshot['rebooking'] ?? [];
        $previous = $history['previous'] ?? [];
        $reference = (string) $soldEvent->slip_series_number_id;
        $seat = $previous['seats_by_reference'][$reference]
            ?? $history['previous_seat']
            ?? collect($previous['seats'] ?? [])->first();
        $departure = !empty($previous['departure_at'])
            ? Carbon::parse($previous['departure_at'])
            : null;
        $travelDetails = array_filter([
            'journey_date' => $previous['journey_date'] ?? $departure?->format('Y-m-d'),
            'departure_time' => $departure?->format('H:i:s'),
            'trip_class' => $previous['trip_class'] ?? $this->previousTripClass($previous),
            'trip_route' => $previous['trip'] ?? null,
            'seat_no' => $seat,
        ], fn ($value) => $value !== null && $value !== '');

        if (!$travelDetails) {
            $travelDetails = $this->legacyPreviousTravelDetails($rebookingEvent);
        }

        if (!$travelDetails) {
            return;
        }

        $changes = collect($travelDetails)->filter(function ($value, $field) use ($soldEvent) {
            $current = match ($field) {
                'journey_date' => $soldEvent->journey_date?->format('Y-m-d'),
                'departure_time' => $soldEvent->departure_time
                    ? Carbon::parse($soldEvent->departure_time)->format('H:i:s')
                    : null,
                default => $soldEvent->{$field},
            };

            return (string) $current !== (string) $value;
        })->all();

        if (!$changes) {
            return;
        }

        $snapshot = $soldEvent->snapshot ?: [];
        foreach ($changes as $field => $value) {
            $snapshot[$field] = $value;
        }

        $soldEvent->forceFill($changes + ['snapshot' => $snapshot])->save();
    }

    private function previousTripClass(array $previous): ?string
    {
        if (empty($previous['trip_id'])) {
            return null;
        }

        return Trip::with('fleetType:id,name')
            ->find($previous['trip_id'])
            ?->fleetType
            ?->name;
    }

    private function legacyPreviousTravelDetails(CashierTransactionEvent $rebookingEvent): array
    {
        $reason = trim((string) $rebookingEvent->reason);
        $details = [];

        if (preg_match('/Travel date changed from (\d{4}-\d{2}-\d{2}) to /i', $reason, $match)) {
            $details['journey_date'] = $match[1];
        }

        if (preg_match('/Seat changed from (.+?) to (.+?)(?:;|$)/i', $reason, $match)) {
            $previousSeats = array_map('trim', explode(',', $match[1]));
            $newSeats = array_map('trim', explode(',', $match[2]));
            $newSeat = formatSeatLabel($rebookingEvent->seat_no);
            $index = array_search($newSeat, $newSeats, true);
            $details['seat_no'] = $previousSeats[$index === false ? 0 : $index] ?? null;
        }

        if (preg_match('/Trip changed from (.+?) to /i', $reason, $match)) {
            $details['trip_route'] = trim($match[1]);
        }

        return array_filter($details, fn ($value) => $value !== null && $value !== '');
    }

    private function ticketSnapshot(BookedTicket $ticket, SlipSeriesNumber $slip): array
    {
        $ticket->loadMissing($this->ticketRelations());
        $deposit = $ticket->payment_record;
        $passenger = $this->passengerResolver->forSeat($ticket, (string) $slip->seat);
        $manifestEntry = $passenger['entry'];
        $slipCount = max($ticket->slipSeriesNumbers->count(), 1);
        $baseFare = (float) ($manifestEntry['base_fare'] ?? $ticket->unit_price ?? 0);
        $discountAmount = (float) ($manifestEntry['discount_amount'] ?? 0);
        $surchargeAmount = (float) ($deposit?->charge ?? 0) / $slipCount;

        if (!$passenger['manifest_found'] && $deposit?->userDiscount) {
            $percentage = (float) ($deposit->userDiscount->percentage ?? 0);
            $storedDiscountAmount = (float) ($deposit->userDiscount->amount ?? 0);
            if ($storedDiscountAmount > 0) {
                $discountAmount = $storedDiscountAmount / $slipCount;
            } elseif ($percentage > 0) {
                $fare = $this->fareDiscounts->discountedFare($baseFare, $percentage);
                $discountAmount = $baseFare - $fare;
            } else {
                $discountAmount = 0;
            }
        }

        $fare = (float) ($manifestEntry['fare'] ?? ($fare ?? max($baseFare - $discountAmount, 0)));

        return [
            'booked_ticket_id' => $ticket->id,
            'slip_series_number_id' => $slip->id,
            'deposit_id' => $deposit?->id,
            'trip_id' => $ticket->trip_id,
            'vehicle_route_id' => $ticket->trip?->vehicle_route_id,
            'pickup_point' => $ticket->pickup_point,
            'dropping_point' => $ticket->dropping_point,
            'source' => $ticket->kiosk_id ? 'Kiosk' : ($ticket->user_id ? 'Online' : 'Counter'),
            'processed_by' => $deposit?->processedBy?->name
                ?: $deposit?->processedBy?->username
                ?: ($ticket->kiosk_id ? 'Kiosk' : ($ticket->user_id ? 'Online' : 'Counter')),
            'pnr' => $ticket->pnr_number,
            'reference_no' => (string) $slip->id,
            'passenger_name' => $passenger['name'],
            'passenger_type' => $passenger['type'],
            'passenger_id' => $passenger['id_number'],
            'passenger_contact' => $passenger['contact_number'],
            'journey_date' => $ticket->date_of_journey
                ? Carbon::parse($ticket->date_of_journey)->format('Y-m-d')
                : null,
            'departure_time' => $ticket->trip?->schedule?->start_from,
            'trip_class' => $ticket->trip?->fleetType?->name,
            'trip_route' => $ticket->trip?->route?->name
                ?: trim(($ticket->pickup?->name ?: '') . ' - ' . ($ticket->drop?->name ?: ''), ' -'),
            'seat_no' => $slip->seat,
            'drop_off' => $ticket->drop?->name,
            'km_post' => $this->routeStopService->kmPostForTicket($ticket),
            'payment_method' => $this->paymentMethod($deposit),
            'base_fare' => round($baseFare, 2),
            'discount_amount' => round($discountAmount, 2),
            'surcharge_amount' => round($surchargeAmount, 2),
            'fare' => round($fare, 2),
        ];
    }

    private function paymentMethod(?Deposit $deposit): string
    {
        if (!$deposit) {
            return '-';
        }

        if ($deposit->pchannel) {
            return readPaymentChannel($deposit->pchannel);
        }

        return $deposit->gatewayCurrency()?->name ?: '-';
    }

    private function normalizeTime($time): ?string
    {
        if (!$time) {
            return null;
        }

        try {
            return Carbon::parse($time)->format('H:i:s');
        } catch (\Throwable $exception) {
            return null;
        }
    }

    private function safely(callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    private function depositRelations(): array
    {
        return array_merge(['bookedTicket'], $this->ticketRelations('bookedTicket.'));
    }

    private function actionRelations(): array
    {
        return array_merge(
            ['bookedTicket', 'slipSeriesNumber', 'processedBy:id,name,username', 'authorizedBy:id,name,username'],
            $this->ticketRelations('bookedTicket.')
        );
    }

    private function ticketRelations(string $prefix = ''): array
    {
        return [
            $prefix . 'trip.route',
            $prefix . 'trip.schedule',
            $prefix . 'trip.fleetType',
            $prefix . 'pickup',
            $prefix . 'drop',
            $prefix . 'user',
            $prefix . 'deposit.userDiscount',
            $prefix . 'deposit.processedBy:id,name,username',
            $prefix . 'paymentSourceDeposit.userDiscount',
            $prefix . 'paymentSourceDeposit.processedBy:id,name,username',
            $prefix . 'slipSeriesNumbers',
        ];
    }
}
