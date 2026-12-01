<?php

namespace App\Http\Controllers\Admin;

use App\Constants\Status;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\BookedTicket;
use App\Models\CashierTransactionEvent;
use App\Models\Counter;
use App\Models\FleetType;
use App\Models\SlipSeriesNumber;
use App\Models\Trip;
use App\Models\VehicleRoute;
use App\Models\TicketPrice;
use App\Models\TicketPriceByStoppage;
use App\Models\TicketCancellation;
use App\Models\TicketRefund;
use App\Models\TicketVoid;
use App\Services\BookingNotificationService;
use App\Services\CashierTransactionRecorder;
use App\Services\FareDiscountService;
use App\Services\RebookingPolicy;
use App\Services\SeatConflictService;
use App\Services\SeatLayoutService;
use App\Services\TicketPassengerResolver;
use App\Services\TransferSeatHoldService;
use App\Services\TicketTransferService;
use App\Services\TransactionAuthorizationService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VehicleTicketController extends Controller
{
    public function booked()
    {
        $pageTitle = 'Booked Ticket';
        $tickets = $this->bookedTicketRows()->paginate(getPaginate());
        $ticketRows = true;
        return view('admin.ticket.log', compact('pageTitle', 'tickets', 'ticketRows'));
    }

    public function rebooked(Request $request)
    {
        $pageTitle = 'Rebooking Actions';
        $search = trim((string) $request->search);
        $events = CashierTransactionEvent::query()
            ->whereIn('status', [
                CashierTransactionEvent::STATUS_REBOOKED,
                CashierTransactionEvent::STATUS_SEAT_CHANGED,
            ])
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($searchQuery) use ($search) {
                    $searchQuery->where('pnr', 'like', "%{$search}%")
                        ->orWhere('reference_no', 'like', "%{$search}%")
                        ->orWhere('passenger_name', 'like', "%{$search}%")
                        ->orWhere('passenger_type', 'like', "%{$search}%")
                        ->orWhere('passenger_id', 'like', "%{$search}%")
                        ->orWhere('seat_no', 'like', "%{$search}%")
                        ->orWhere('trip_class', 'like', "%{$search}%")
                        ->orWhere('trip_route', 'like', "%{$search}%")
                        ->orWhereHas('admin', function ($adminQuery) use ($search) {
                            $adminQuery->where('name', 'like', "%{$search}%")
                                ->orWhere('username', 'like', "%{$search}%");
                        });
                });
            })
            ->with($this->rebookedTicketRelations())
            ->latest('processed_at')
            ->latest('id')
            ->paginate(getPaginate())
            ->withQueryString();
        $events->through(fn (CashierTransactionEvent $event) => $this->rebookedTicketData($event));

        return view('admin.ticket.rebooked', compact('pageTitle', 'events', 'search'));
    }

    public function rebookedDetails(CashierTransactionEvent $event)
    {
        abort_unless(in_array($event->status, [
            CashierTransactionEvent::STATUS_REBOOKED,
            CashierTransactionEvent::STATUS_SEAT_CHANGED,
        ], true), 404);
        $event->loadMissing($this->rebookedTicketRelations());

        return response()->json($this->rebookedTicketData($event));
    }

    public function refunded()
    {
        $pageTitle = 'Refunded Tickets';
        $search = trim((string) request('search'));
        $refunds = TicketRefund::query()
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($searchQuery) use ($search) {
                    $searchQuery->where('reason', 'like', "%{$search}%")
                        ->orWhereHas('slipSeriesNumber', fn ($slip) => $slip->where('id', 'like', "%{$search}%"))
                        ->orWhereHas('bookedTicket', function ($ticket) use ($search) {
                            $ticket->where('pnr_number', 'like', "%{$search}%")
                                ->orWhere('series_number', 'like', "%{$search}%")
                                ->orWhereHas('deposit.userDiscount', fn ($discount) => $discount->where('passenger_name', 'like', "%{$search}%"));
                        });
                });
            })
            ->with([
                'slipSeriesNumber',
                'bookedTicket.trip.schedule',
                'bookedTicket.trip.fleetType',
                'bookedTicket.pickup',
                'bookedTicket.drop',
                'bookedTicket.user',
                'bookedTicket.kiosk',
                'bookedTicket.deposit.userDiscount',
                'processedBy',
                'authorizedBy',
            ])
            ->latest()
            ->paginate(getPaginate())
            ->withQueryString();

        return view('admin.ticket.refunded', compact('pageTitle', 'refunds', 'search'));
    }

    public function cancelled()
    {
        $pageTitle = 'Cancelled Ticket';
        $search = trim((string) request('search'));
        $cancellations = TicketCancellation::query()
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($searchQuery) use ($search) {
                    $searchQuery->where('reason', 'like', "%{$search}%")
                        ->orWhere('remarks', 'like', "%{$search}%")
                        ->orWhere('transaction_snapshot', 'like', "%{$search}%")
                        ->orWhereHas('slipSeriesNumber', fn ($slip) => $slip->where('id', 'like', "%{$search}%"))
                        ->orWhereHas('bookedTicket', function ($ticket) use ($search) {
                            $ticket->where('pnr_number', 'like', "%{$search}%")
                                ->orWhere('series_number', 'like', "%{$search}%")
                                ->orWhereHas('deposit.userDiscount', fn ($discount) => $discount->where('passenger_name', 'like', "%{$search}%"));
                        });
                });
            })
            ->with([
                'slipSeriesNumber',
                'bookedTicket.trip.schedule',
                'bookedTicket.trip.fleetType',
                'bookedTicket.pickup',
                'bookedTicket.drop',
                'bookedTicket.user',
                'bookedTicket.kiosk',
                'bookedTicket.deposit.userDiscount',
                'processedBy',
                'authorizedBy',
            ])
            ->latest()
            ->paginate(getPaginate())
            ->withQueryString();

        return view('admin.ticket.cancelled', compact('pageTitle', 'cancellations', 'search'));
    }

    public function voided()
    {
        $pageTitle = 'Voided Tickets';
        $search = trim((string) request('search'));
        $voids = TicketVoid::query()
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($searchQuery) use ($search) {
                    $searchQuery->where('reason', 'like', "%{$search}%")
                        ->orWhere('remarks', 'like', "%{$search}%")
                        ->orWhere('transaction_snapshot', 'like', "%{$search}%")
                        ->orWhereHas('slipSeriesNumber', fn ($slip) => $slip->where('id', 'like', "%{$search}%"))
                        ->orWhereHas('bookedTicket', function ($ticket) use ($search) {
                            $ticket->where('pnr_number', 'like', "%{$search}%")
                                ->orWhere('passenger_manifest', 'like', "%{$search}%")
                                ->orWhereHas('deposit.userDiscount', fn ($discount) => $discount->where('passenger_name', 'like', "%{$search}%"));
                        });
                });
            })
            ->with([
                'slipSeriesNumber',
                'bookedTicket.trip.route',
                'bookedTicket.trip.schedule',
                'bookedTicket.trip.fleetType',
                'bookedTicket.pickup',
                'bookedTicket.drop',
                'bookedTicket.user',
                'bookedTicket.kiosk',
                'bookedTicket.deposit.userDiscount',
                'processedBy',
                'authorizedBy',
            ])
            ->latest()
            ->paginate(getPaginate())
            ->withQueryString();

        return view('admin.ticket.voided', compact('pageTitle', 'voids', 'search'));
    }

    public function refundOptions($slip)
    {
        $slip = $this->refundableSlip($slip);
        $ticket = $slip->bookedTicket;
        $deposit = $ticket->payment_record;
        $fare = $this->ticketFare($ticket, $slip);

        return response()->json([
            'slip_id' => $slip->id,
            'booking_id' => $ticket->id,
            'pnr' => $ticket->pnr_number,
            'reference' => (string) $slip->id,
            'passenger_name' => $deposit?->userDiscount?->passenger_name
                ?: $ticket->user?->fullname
                ?: 'Guest',
            'passenger_type' => getPassengerType($deposit),
            'seat' => $slip->seat,
            'fare' => $fare,
            'default_refund' => app(FareDiscountService::class)->percentageAmount($fare, 50),
            'processed_by' => auth('admin')->user()->name,
            'reasons' => $this->refundReasons(),
            'confirm_url' => route('admin.vehicle.ticket.refund.confirm', $slip->id),
        ]);
    }

    public function confirmRefund(Request $request, $slip)
    {
        $validated = $request->validate([
            'reason' => 'required|string|max:100',
            'refund_amount' => 'required|numeric|min:0.01',
            'refund_percentage' => ['nullable', 'integer', 'in:50,100'],
            'authorization_code' => 'required|string|max:100',
        ]);

        $authorizedBy = app(TransactionAuthorizationService::class)->authorize(
            $validated['authorization_code'],
            TransactionAuthorizationService::REFUND,
            $this->authorizationContextForSlip($slip, $validated['reason'])
        );

        $refund = DB::transaction(function () use ($slip, $validated, $authorizedBy) {
            $slip = SlipSeriesNumber::whereDoesntHave('refund')
                ->whereDoesntHave('cancellation')
                ->whereDoesntHave('voidRecord')
                ->whereHas('bookedTicket', fn ($ticket) => $ticket->booked())
                ->with(['bookedTicket.deposit', 'bookedTicket.slipSeriesNumbers.refund'])
                ->lockForUpdate()
                ->findOrFail($slip);
            $ticket = $slip->bookedTicket;
            $fare = $this->ticketFare($ticket, $slip);
            $refundPercentage = isset($validated['refund_percentage'])
                ? (int) $validated['refund_percentage']
                : null;
            $refundAmount = $refundPercentage === 100
                ? $fare
                : ($refundPercentage === 50
                    ? app(FareDiscountService::class)->percentageAmount($fare, 50)
                    : (float) $validated['refund_amount']);

            if ($refundAmount > $fare) {
                throw ValidationException::withMessages([
                    'refund_amount' => 'The refund amount cannot exceed the ticket fare of ' . showAmount($fare) . '.',
                ]);
            }

            $refund = TicketRefund::create([
                'booked_ticket_id' => $ticket->id,
                'slip_series_number_id' => $slip->id,
                'processed_by_admin_id' => auth('admin')->id(),
                'authorized_by_admin_id' => $authorizedBy->id,
                'original_fare' => $fare,
                'refund_amount' => $refundAmount,
                'reason' => $validated['reason'],
                'remarks' => '',
            ]);
            app(CashierTransactionRecorder::class)->recordRefund($refund);

            $remainingSeats = $ticket->slipSeriesNumbers()
                ->whereDoesntHave('refund')
                ->whereDoesntHave('cancellation')
                ->whereDoesntHave('voidRecord')
                ->pluck('seat')
                ->values()
                ->all();
            $ticket->seats = $remainingSeats;
            $ticket->ticket_count = count($remainingSeats);
            if (!$remainingSeats) {
                $ticket->status = Status::BOOKED_REFUNDED;
            }
            $ticket->save();

            return $refund;
        });

        $refund->loadMissing(['bookedTicket', 'slipSeriesNumber']);
        app(BookingNotificationService::class)->send(
            $refund->bookedTicket,
            'ticket_refunded',
            "ticket-refund:{$refund->id}",
            auth('admin')->user(),
            $refund->slipSeriesNumber
        );

        return response()->json([
            'success' => true,
            'message' => 'Refund confirmed successfully. The seat has been released and the ticket was moved to Refunded Tickets.',
            'redirect_url' => route('admin.vehicle.ticket.refunded'),
            'refund_id' => $refund->id,
        ]);
    }

    public function cancelOptions($slip)
    {
        $slip = $this->cancellableSlip($slip);
        $ticket = $slip->bookedTicket;
        $deposit = $ticket->payment_record;
        $fare = $this->ticketFare($ticket, $slip);

        return response()->json([
            'slip_id' => $slip->id,
            'booking_id' => $ticket->id,
            'pnr' => $ticket->pnr_number,
            'reference' => (string) $slip->id,
            'passenger_name' => $deposit?->userDiscount?->passenger_name
                ?: $ticket->user?->fullname
                ?: 'Guest',
            'passenger_type' => getPassengerType($deposit),
            'seat' => $slip->seat,
            'fare' => $fare,
            'processed_by' => auth('admin')->user()->name,
            'reasons' => $this->cancellationReasons(),
            'confirm_url' => route('admin.vehicle.ticket.cancel.confirm', $slip->id),
            'authorization_url' => route('admin.vehicle.ticket.cancel.authorize', $slip->id),
        ]);
    }

    public function authorizeCancellation(Request $request, $slip)
    {
        $validated = $request->validate([
            'authorization_code' => 'required|string|max:100',
            'reason' => 'nullable|string|max:1000',
        ]);

        $this->cancellableSlip($slip);
        $authorizedBy = app(TransactionAuthorizationService::class)->authorize(
            $validated['authorization_code'],
            TransactionAuthorizationService::CANCELLATION,
            $this->authorizationContextForSlip($slip, $validated['reason'] ?? null)
        );

        return response()->json([
            'authorized' => true,
            'authorized_by' => [
                'id' => $authorizedBy->id,
                'name' => $authorizedBy->name,
            ],
        ]);
    }

    public function confirmCancellation(Request $request, $slip)
    {
        $validated = $request->validate([
            'reason' => 'required|string|max:1000',
            'authorization_code' => 'required|string|max:100',
        ]);

        $authorizedBy = app(TransactionAuthorizationService::class)->authorize(
            $validated['authorization_code'],
            TransactionAuthorizationService::CANCELLATION,
            $this->authorizationContextForSlip($slip, $validated['reason'])
        );

        $cancellation = DB::transaction(function () use ($slip, $validated, $authorizedBy) {
            $slip = SlipSeriesNumber::whereDoesntHave('refund')
                ->whereDoesntHave('cancellation')
                ->whereDoesntHave('voidRecord')
                ->whereHas('bookedTicket', fn ($ticket) => $ticket->booked())
                ->with(['bookedTicket.deposit', 'bookedTicket.slipSeriesNumbers.refund', 'bookedTicket.slipSeriesNumbers.cancellation'])
                ->lockForUpdate()
                ->findOrFail($slip);
            $ticket = $slip->bookedTicket;
            $fare = $this->ticketFare($ticket, $slip);

            $cancellation = TicketCancellation::create([
                'booked_ticket_id' => $ticket->id,
                'slip_series_number_id' => $slip->id,
                'processed_by_admin_id' => auth('admin')->id(),
                'authorized_by_admin_id' => $authorizedBy->id,
                'original_fare' => $fare,
                'reason' => $validated['reason'],
                'remarks' => null,
            ]);
            app(CashierTransactionRecorder::class)->recordCancellation($cancellation);

            $remainingSeats = $ticket->slipSeriesNumbers()
                ->whereDoesntHave('refund')
                ->whereDoesntHave('cancellation')
                ->whereDoesntHave('voidRecord')
                ->pluck('seat')
                ->values()
                ->all();
            $ticket->seats = $remainingSeats;
            $ticket->ticket_count = count($remainingSeats);
            if (!$remainingSeats) {
                $ticket->status = Status::BOOKED_CANCELLED;
            }
            $ticket->save();

            return $cancellation;
        });

        $cancellation->loadMissing(['bookedTicket', 'slipSeriesNumber']);
        app(BookingNotificationService::class)->send(
            $cancellation->bookedTicket,
            'ticket_cancelled',
            "ticket-cancellation:{$cancellation->id}",
            auth('admin')->user(),
            $cancellation->slipSeriesNumber
        );

        return response()->json([
            'success' => true,
            'message' => 'Cancellation confirmed successfully. The seat has been released and the ticket was moved to Cancelled Tickets.',
            'redirect_url' => route('admin.vehicle.ticket.cancelled'),
            'acknowledgment_url' => route('admin.vehicle.ticket.cancel.acknowledgment', $cancellation->id),
            'cancellation_id' => $cancellation->id,
        ]);
    }

    public function voidOptions($slip)
    {
        $slip = $this->voidableSlip($slip);
        $ticket = $slip->bookedTicket;
        $passenger = $this->ticketPassenger($ticket, $slip);

        return response()->json([
            'slip_id' => $slip->id,
            'booking_id' => $ticket->id,
            'pnr' => $ticket->pnr_number,
            'reference' => (string) $slip->id,
            'passenger_name' => $passenger['name'],
            'passenger_type' => $passenger['type'],
            'passenger_id' => $passenger['id_number'],
            'seat' => $slip->seat,
            'fare' => $passenger['fare'],
            'processed_by' => auth('admin')->user()->name,
            'reasons' => $this->voidReasons(),
            'confirm_url' => route('admin.vehicle.ticket.void.confirm', $slip->id),
        ]);
    }

    public function confirmVoid(Request $request, $slip)
    {
        $validated = $request->validate([
            'reason' => 'required|string|max:100',
            'authorization_code' => 'required|string|max:100',
        ]);

        $authorizedBy = app(TransactionAuthorizationService::class)->authorize(
            $validated['authorization_code'],
            TransactionAuthorizationService::VOID,
            $this->authorizationContextForSlip($slip, $validated['reason'])
        );

        $ticketVoid = DB::transaction(function () use ($slip, $validated, $authorizedBy) {
            $slip = SlipSeriesNumber::whereDoesntHave('refund')
                ->whereDoesntHave('cancellation')
                ->whereDoesntHave('voidRecord')
                ->whereHas('bookedTicket', fn ($ticket) => $ticket->booked())
                ->with([
                    'bookedTicket.deposit.userDiscount',
                    'bookedTicket.user',
                    'bookedTicket.slipSeriesNumbers.refund',
                    'bookedTicket.slipSeriesNumbers.cancellation',
                    'bookedTicket.slipSeriesNumbers.voidRecord',
                ])
                ->lockForUpdate()
                ->findOrFail($slip);
            $ticket = $slip->bookedTicket;
            $passenger = $this->ticketPassenger($ticket, $slip);

            $ticketVoid = TicketVoid::create([
                'booked_ticket_id' => $ticket->id,
                'slip_series_number_id' => $slip->id,
                'processed_by_admin_id' => auth('admin')->id(),
                'authorized_by_admin_id' => $authorizedBy->id,
                'original_fare' => $passenger['fare'],
                'returned_amount' => $passenger['fare'],
                'reason' => $validated['reason'],
                'remarks' => '',
                'transaction_snapshot' => $this->voidSnapshot($ticket, $slip, $passenger, $authorizedBy),
            ]);
            app(CashierTransactionRecorder::class)->recordVoid($ticketVoid);

            $remainingSeats = $ticket->slipSeriesNumbers()
                ->whereDoesntHave('refund')
                ->whereDoesntHave('cancellation')
                ->whereDoesntHave('voidRecord')
                ->pluck('seat')
                ->values()
                ->all();
            $ticket->seats = $remainingSeats;
            $ticket->ticket_count = count($remainingSeats);
            if (!$remainingSeats) {
                $ticket->status = Status::BOOKED_VOIDED;
            }
            $ticket->save();

            return $ticketVoid;
        });

        return response()->json([
            'success' => true,
            'message' => 'Ticket voided successfully. The full fare was recorded as returned and the seat was released.',
            'redirect_url' => route('admin.vehicle.ticket.voided'),
            'void_id' => $ticketVoid->id,
        ]);
    }

    public function voidDetails($id)
    {
        $ticketVoid = TicketVoid::with([
            'slipSeriesNumber',
            'bookedTicket.trip.route',
            'bookedTicket.trip.schedule',
            'bookedTicket.trip.fleetType',
            'bookedTicket.pickup',
            'bookedTicket.drop',
            'bookedTicket.user',
            'bookedTicket.kiosk',
            'bookedTicket.deposit.userDiscount',
            'processedBy',
            'authorizedBy',
        ])->findOrFail($id);
        $ticket = $ticketVoid->bookedTicket;
        $passenger = $this->ticketPassenger($ticket, $ticketVoid->slipSeriesNumber);
        $snapshot = $ticketVoid->transaction_snapshot ?: [];

        return response()->json([
            'pnr' => $snapshot['pnr'] ?? $ticket->pnr_number,
            'reference' => (string) ($snapshot['reference'] ?? $ticketVoid->slip_series_number_id),
            'transaction' => $snapshot['transaction'] ?? ($ticket->deposit?->trx ?: '-'),
            'trip_route' => $snapshot['trip_route'] ?? ($ticket->pickup?->name . ' - ' . $ticket->drop?->name),
            'route_name' => $snapshot['route_name'] ?? ($ticket->trip?->route?->name ?: '-'),
            'bus_type' => $snapshot['bus_type'] ?? ($ticket->trip?->fleetType?->name ?: '-'),
            'date_of_journey' => $snapshot['date_of_journey'] ?? showDateTime($ticket->date_of_journey, 'M d, Y'),
            'departure_time' => $snapshot['departure_time'] ?? ($ticket->trip?->schedule?->start_from
                ? date('g:i A', strtotime($ticket->trip->schedule->start_from))
                : '-'),
            'seat' => $snapshot['seat'] ?? ($ticketVoid->slipSeriesNumber?->seat ?: '-'),
            'passenger_name' => $snapshot['passenger_name'] ?? $passenger['name'],
            'passenger_type' => $snapshot['passenger_type'] ?? $passenger['type'],
            'passenger_id' => $snapshot['passenger_id'] ?? ($passenger['id_number'] ?: '-'),
            'passenger_contact' => $snapshot['passenger_contact']
                ?? ($passenger['contact_number'] ?: '-'),
            'booking_source' => $snapshot['booking_source'] ?? ($ticket->kiosk_id ? ($ticket->kiosk?->name ?: 'Kiosk') : 'Online'),
            'payment_method' => $snapshot['payment_method'] ?? $this->paymentMethod($ticket),
            'fare' => (float) $ticketVoid->original_fare,
            'returned_amount' => (float) $ticketVoid->returned_amount,
            'ticket_count' => 1,
            'processed_by' => $snapshot['processed_by'] ?? ($ticketVoid->processedBy?->name ?: '-'),
            'authorized_by' => $snapshot['authorized_by'] ?? ($ticketVoid->authorizedBy?->name ?: '-'),
            'reason' => $ticketVoid->reason,
            'remarks' => $ticketVoid->remarks,
            'voided_at' => showDateTime($ticketVoid->created_at),
            'voided_ago' => diffForHumans($ticketVoid->created_at),
            'status' => 'Voided',
        ]);
    }

    private function refundableSlip($id)
    {
        return SlipSeriesNumber::whereDoesntHave('refund')
            ->whereDoesntHave('cancellation')
            ->whereDoesntHave('voidRecord')
            ->whereHas('bookedTicket', fn ($ticket) => $ticket->booked())
            ->with([
                'bookedTicket.user',
                'bookedTicket.deposit.userDiscount',
                'bookedTicket.slipSeriesNumbers',
            ])
            ->findOrFail($id);
    }

    private function cancellableSlip($id)
    {
        return SlipSeriesNumber::whereDoesntHave('refund')
            ->whereDoesntHave('cancellation')
            ->whereDoesntHave('voidRecord')
            ->whereHas('bookedTicket', fn ($ticket) => $ticket->booked())
            ->with([
                'bookedTicket.user',
                'bookedTicket.deposit.userDiscount',
                'bookedTicket.slipSeriesNumbers',
            ])
            ->findOrFail($id);
    }

    private function voidableSlip($id)
    {
        return SlipSeriesNumber::whereDoesntHave('refund')
            ->whereDoesntHave('cancellation')
            ->whereDoesntHave('voidRecord')
            ->whereHas('bookedTicket', fn ($ticket) => $ticket->booked())
            ->with([
                'bookedTicket.user',
                'bookedTicket.deposit.userDiscount',
                'bookedTicket.slipSeriesNumbers',
            ])
            ->findOrFail($id);
    }

    private function voidReasons(): array
    {
        return [
            'Incorrect Passenger Details',
            'Incorrect Trip / Schedule',
            'Incorrect Seat Selection',
            'Duplicate Transaction',
            'Cashier / Staff Error',
            'System / Payment Error',
        ];
    }

    private function cancellationReasons(): array
    {
        return [
            'Passenger Request',
            'Change of Travel Plans',
            'Incorrect Booking Details',
            'Duplicate Booking',
            'Medical Emergency',
            'Operational / Trip Cancellation',
        ];
    }

    private function refundReasons(): array
    {
        return [
            'Passenger Cancellation',
            'Duplicate Payment',
            'Booking Error',
            'Trip Cancelled by Operator',
            'Schedule Change by Operator',
            'Other / Special Circumstances',
        ];
    }

    private function rebookingReasons(): array
    {
        return [
            'Passenger Schedule Change',
            'Trip Schedule Change',
            'Seat Change',
            'Operational Adjustment',
            'Missed Trip',
            'Other',
        ];
    }

    private function ticketPassenger(BookedTicket $ticket, SlipSeriesNumber $slip): array
    {
        $deposit = $ticket->payment_record;
        $manifest = collect($ticket->passenger_manifest ?: ($deposit?->userDiscount?->passenger_manifest ?: []));
        $passenger = $manifest->first(fn ($item) => (string) ($item['seat'] ?? '') === (string) $slip->seat) ?: [];
        $discounted = ($passenger['passenger_type'] ?? 'regular') === 'discounted';

        return [
            'name' => ($passenger['name'] ?? null) ?: ($ticket->user?->fullname ?: 'Guest'),
            'type' => $passenger
                ? ($discounted ? ($passenger['discount_name'] ?? 'Discounted') : 'Regular')
                : getPassengerType($deposit),
            'id_number' => $passenger['id_number'] ?? null,
            'contact_number' => app(\App\Services\PassengerContactService::class)->format(
                $passenger['contact_number'] ?? $ticket->user?->mobileNumber
            ),
            'fare' => round((float) ($passenger['fare'] ?? $this->ticketFare($ticket, $slip)), 2),
        ];
    }

    private function paymentMethod(BookedTicket $ticket): string
    {
        $deposit = $ticket->payment_record;

        if (!$deposit) {
            return '-';
        }

        if ($deposit->pchannel) {
            return readPaymentChannel($deposit->pchannel);
        }

        return $deposit->gatewayCurrency()?->name ?: '-';
    }

    private function voidSnapshot(BookedTicket $ticket, SlipSeriesNumber $slip, array $passenger, Admin $authorizedBy): array
    {
        $ticket->loadMissing([
            'trip.route',
            'trip.schedule',
            'trip.fleetType',
            'pickup',
            'drop',
            'kiosk',
            'deposit',
            'paymentSourceDeposit',
        ]);
        $deposit = $ticket->payment_record;

        return [
            'booked_ticket_id' => $ticket->id,
            'slip_series_number_id' => $slip->id,
            'trip_id' => $ticket->trip_id,
            'pickup_point_id' => $ticket->pickup_point,
            'dropping_point_id' => $ticket->dropping_point,
            'user_id' => $ticket->user_id,
            'kiosk_id' => $ticket->kiosk_id,
            'deposit_id' => $deposit?->id,
            'pnr' => $ticket->pnr_number,
            'reference' => (string) $slip->id,
            'transaction' => $deposit?->trx ?: '-',
            'route_name' => $ticket->trip?->route?->name ?: '-',
            'trip_route' => $ticket->pickup?->name . ' - ' . $ticket->drop?->name,
            'bus_type' => $ticket->trip?->fleetType?->name ?: '-',
            'date_of_journey' => showDateTime($ticket->date_of_journey, 'M d, Y'),
            'date_of_journey_raw' => Carbon::parse($ticket->date_of_journey)->format('Y-m-d'),
            'departure_time' => $ticket->trip?->schedule?->start_from
                ? date('g:i A', strtotime($ticket->trip->schedule->start_from))
                : '-',
            'seat' => $slip->seat,
            'passenger_name' => $passenger['name'],
            'passenger_type' => $passenger['type'],
            'passenger_id' => $passenger['id_number'] ?: '-',
            'passenger_contact' => $passenger['contact_number'] ?: '-',
            'booking_source' => $ticket->kiosk_id ? ($ticket->kiosk?->name ?: 'Kiosk') : 'Online',
            'booking_source_reference' => $ticket->kiosk_id ? $ticket->kiosk?->uid : $ticket->user?->username,
            'payment_method' => $this->paymentMethod($ticket),
            'fare' => $passenger['fare'],
            'processed_by' => auth('admin')->user()->name,
            'authorized_by' => $authorizedBy->name,
        ];
    }

    private function ticketFare(BookedTicket $ticket, ?SlipSeriesNumber $slip = null): float
    {
        if ($slip) {
            $passenger = app(\App\Services\TicketPassengerResolver::class)
                ->forSeat($ticket, (string) $slip->seat);
            if (isset($passenger['entry']['fare'])) {
                return round((float) $passenger['entry']['fare'], 2);
            }
        }

        if ((float) $ticket->unit_price > 0) {
            return round((float) $ticket->unit_price, 2);
        }

        $ticketCount = max($ticket->slipSeriesNumbers->count(), 1);
        $total = (float) ($ticket->payment_record?->final_amount ?? 0);
        if ($total <= 0) {
            $total = (float) $ticket->sub_total;
        }
        if ($total <= 0) {
            $total = (float) $ticket->unit_price * $ticketCount;
        }

        return round($total / $ticketCount, 2);
    }

    public function pending()
    {
        $pageTitle = 'Pending Ticket';
        $tickets = BookedTicket::pending()->with(['trip', 'pickup', 'drop', 'user'])->paginate(getPaginate());
        return view('admin.ticket.log', compact('pageTitle', 'tickets'));
    }

    public function rejected()
    {
        $pageTitle = 'Rejected Ticket';
        $tickets = BookedTicket::rejected()->with(['trip', 'pickup', 'drop', 'user'])->paginate(getPaginate());
        return view('admin.ticket.log', compact('pageTitle', 'tickets'));
    }

    public function list(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:255',
            'travel_date' => 'nullable|date',
            'route_id' => 'nullable|integer|exists:vehicle_routes,id',
            'status' => 'nullable|in:booked,validated,rebooked,seat_changed,refunded,cancelled,voided,pending,expired,rejected',
        ]);

        $pageTitle = 'All Tickets';
        $search = trim((string) ($validated['search'] ?? ''));
        $travelDate = $validated['travel_date'] ?? null;
        $routeId = isset($validated['route_id']) ? (int) $validated['route_id'] : null;
        $status = $validated['status'] ?? null;

        $tickets = $this->allTicketRows($search, $travelDate, $routeId, $status)
            ->paginate(getPaginate())
            ->withQueryString();
        $tickets->through(fn (SlipSeriesNumber $slip) => $this->allTicketData($slip));

        $routes = VehicleRoute::query()
            ->with(['startFrom:id,name', 'endTo:id,name'])
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'start_from', 'end_to']);

        return view('admin.ticket.all', compact(
            'pageTitle',
            'tickets',
            'routes',
            'search',
            'travelDate',
            'routeId',
            'status'
        ));
    }

    public function search(Request $request, $scope)
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:100',
        ]);
        $search = trim((string) ($validated['search'] ?? ''));
        $pageTitle = '';

        $ticket = BookedTicket::where('pnr_number', $search);
        switch ($scope) {
            case 'pending':
                $pageTitle .= 'Pending Ticket Search';
                break;
            case 'booked':
                $pageTitle .= 'Booked Ticket Search';
                break;
            case 'rejected':
                $pageTitle .= 'Rejected Ticket Search';
                break;
            case 'list':
                $pageTitle .= 'Ticket Booking History Search';
                break;
        }
        if ($scope === 'booked') {
            $tickets = $this->bookedTicketRows($search)->paginate(getPaginate())->withQueryString();
            $ticketRows = true;
        } else {
            $tickets = $ticket->with(['trip', 'pickup', 'drop', 'user'])->paginate(getPaginate())->withQueryString();
            $ticketRows = false;
        }
        $pageTitle .= ' - ' . $search;

        return view('admin.ticket.log', compact('pageTitle', 'search', 'scope', 'tickets', 'ticketRows'));
    }

    private function bookedTicketRows(?string $search = null): Builder
    {
        $query = SlipSeriesNumber::query()
            ->select('slip_series_numbers.*')
            ->join('booked_tickets as booked_search_tickets', function ($join) {
                $join->on('booked_search_tickets.id', '=', 'slip_series_numbers.booked_ticket_id')
                    ->where('booked_search_tickets.status', Status::BOOKED_APPROVED);
            })
            ->whereDoesntHave('refund')
            ->whereDoesntHave('cancellation')
            ->whereDoesntHave('voidRecord')
            ->whereDoesntHave('transactionEvents', function ($query) {
                $query->whereIn('status', [
                    CashierTransactionEvent::STATUS_REBOOKED,
                    CashierTransactionEvent::STATUS_SEAT_CHANGED,
                ]);
            })
            ->with([
                'onlineValidation.validator:id,name,username',
                'bookedTicket.trip.schedule',
                'bookedTicket.trip.fleetType',
                'bookedTicket.pickup',
                'bookedTicket.drop',
                'bookedTicket.user',
                'bookedTicket.kiosk',
                'bookedTicket.deposit.userDiscount',
                'bookedTicket.paymentSourceDeposit.userDiscount',
                'bookedTicket.slipSeriesNumbers',
                'bookedTicket.approvedBy',
                'transactionEvents' => fn ($eventQuery) => $eventQuery
                    ->whereIn('status', TicketTransferService::TRANSACTION_STATUSES)
                    ->latest('processed_at')
                    ->latest('id'),
            ])
            ->orderByDesc('slip_series_numbers.booked_ticket_id')
            ->orderBy('slip_series_numbers.id');

        $term = trim((string) $search);
        if ($term !== '') {
            $this->applyBookedTicketSearch($query, $term);
        }

        return $query;
    }

    private function applyBookedTicketSearch(Builder $query, string $term): void
    {
        $isNumeric = ctype_digit($term);
        $exactTicketIds = BookedTicket::query()
            ->booked()
            ->where('pnr_number', $term)
            ->pluck('id');

        if ($isNumeric) {
            $seriesTicketId = BookedTicket::query()
                ->booked()
                ->where('series_number', (int) $term)
                ->value('id');

            if ($seriesTicketId) {
                $exactTicketIds->push($seriesTicketId);
            }
        }

        $exactTicketIds = $exactTicketIds->unique()->values();
        $exactReference = $isNumeric
            && SlipSeriesNumber::query()->whereKey((int) $term)->exists();

        // Exact identifiers are the common POS lookup and should never trigger a passenger scan.
        if ($exactReference || $exactTicketIds->isNotEmpty()) {
            $query->where(function (Builder $rowQuery) use ($exactReference, $exactTicketIds, $term) {
                if ($exactReference) {
                    $rowQuery->where('slip_series_numbers.id', (int) $term);

                    if ($exactTicketIds->isNotEmpty()) {
                        $rowQuery->orWhereIn('slip_series_numbers.booked_ticket_id', $exactTicketIds);
                    }

                    return;
                }

                $rowQuery->whereIn('slip_series_numbers.booked_ticket_id', $exactTicketIds);
            });

            return;
        }

        $exactPassenger = DB::table('deposits')
            ->join('user_discounts', 'user_discounts.deposit_id', '=', 'deposits.id')
            ->where('user_discounts.passenger_name', $term)
            ->whereNotNull('deposits.booked_ticket_id')
            ->exists();

        if ($exactPassenger) {
            $query->whereIn('booked_search_tickets.id', function ($passengerQuery) use ($term) {
                $passengerQuery->select('deposits.booked_ticket_id')
                    ->from('deposits')
                    ->join('user_discounts', 'user_discounts.deposit_id', '=', 'deposits.id')
                    ->where('user_discounts.passenger_name', $term);
            });

            return;
        }

        $escapedTerm = addcslashes($term, '\\%_');
        $pnrPrefix = $escapedTerm . '%';
        $passengerContains = '%' . $escapedTerm . '%';

        $query->where(function (Builder $rowQuery) use (
            $isNumeric,
            $term,
            $pnrPrefix,
            $passengerContains
        ) {
            $rowQuery->where('booked_search_tickets.pnr_number', 'like', $pnrPrefix);

            if ($isNumeric) {
                $rowQuery->orWhere('booked_search_tickets.series_number', (int) $term);
            }

            $rowQuery->orWhereIn('booked_search_tickets.id', function ($passengerQuery) use ($passengerContains) {
                $passengerQuery->select('deposits.booked_ticket_id')
                    ->from('deposits')
                    ->join('user_discounts', 'user_discounts.deposit_id', '=', 'deposits.id')
                    ->where('user_discounts.passenger_name', 'like', $passengerContains);
            });
        });
    }

    private function allTicketRows(
        string $search = '',
        ?string $travelDate = null,
        ?int $routeId = null,
        ?string $status = null
    ): Builder {
        $query = SlipSeriesNumber::query()
            ->select('slip_series_numbers.*')
            ->join('booked_tickets as all_ticket_bookings', function ($join) {
                $join->on('all_ticket_bookings.id', '=', 'slip_series_numbers.booked_ticket_id');
            })
            ->when($travelDate, function ($query) use ($travelDate) {
                $query->where('all_ticket_bookings.date_of_journey', $travelDate);
            })
            ->when($routeId, function ($query) use ($routeId) {
                $query->whereIn('all_ticket_bookings.trip_id', function ($tripQuery) use ($routeId) {
                    $tripQuery->select('id')
                        ->from('trips')
                        ->where('vehicle_route_id', $routeId);
                });
            });

        $term = trim($search);
        if ($term !== '') {
            $this->applyAllTicketSearch($query, $term);
        }

        $this->applyAllTicketStatusFilter($query, $status);

        return $query
            ->with([
                'onlineValidation.validator:id,name,username',
                'refund.processedBy:id,name,username',
                'refund.authorizedBy:id,name,username',
                'cancellation.processedBy:id,name,username',
                'cancellation.authorizedBy:id,name,username',
                'voidRecord.processedBy:id,name,username',
                'voidRecord.authorizedBy:id,name,username',
                'transactionEvents' => fn ($eventQuery) => $eventQuery
                    ->whereIn('status', [
                        CashierTransactionEvent::STATUS_REBOOKED,
                        CashierTransactionEvent::STATUS_SEAT_CHANGED,
                    ])
                    ->with('admin:id,name,username')
                    ->orderByDesc('processed_at')
                    ->orderByDesc('id'),
                'bookedTicket.trip.route',
                'bookedTicket.trip.schedule',
                'bookedTicket.trip.fleetType',
                'bookedTicket.pickup',
                'bookedTicket.drop',
                'bookedTicket.user',
                'bookedTicket.kiosk',
                'bookedTicket.deposit.userDiscount',
                'bookedTicket.paymentSourceDeposit.userDiscount',
                'bookedTicket.slipSeriesNumbers',
                'bookedTicket.approvedBy',
            ])
            ->orderByDesc('slip_series_numbers.id');
    }

    private function applyAllTicketSearch(Builder $query, string $term): void
    {
        $isNumeric = ctype_digit($term);
        $exactTicketIds = BookedTicket::query()
            ->where('pnr_number', $term)
            ->pluck('id');

        if ($isNumeric) {
            $seriesTicketId = BookedTicket::query()
                ->where('series_number', (int) $term)
                ->value('id');

            if ($seriesTicketId) {
                $exactTicketIds->push($seriesTicketId);
            }
        }

        $exactReference = $isNumeric
            && SlipSeriesNumber::query()->whereKey((int) $term)->exists();
        $exactDepositIds = DB::table('deposits')
            ->where('trx', $term)
            ->pluck('id');
        $discountDepositIds = DB::table('user_discounts')
            ->where('passenger_name', $term)
            ->pluck('deposit_id');

        if ($discountDepositIds->isEmpty()) {
            $discountDepositIds = DB::table('user_discounts')
                ->where('id_number', $term)
                ->pluck('deposit_id');
        }
        $exactDepositIds = $exactDepositIds
            ->merge($discountDepositIds)
            ->unique()
            ->values();

        if ($exactDepositIds->isNotEmpty()) {
            $exactTicketIds = $exactTicketIds
                ->merge(
                    DB::table('deposits')
                        ->whereIn('id', $exactDepositIds)
                        ->whereNotNull('booked_ticket_id')
                        ->pluck('booked_ticket_id')
                )
                ->unique()
                ->values();
        }

        if ($exactReference || $exactTicketIds->isNotEmpty() || $exactDepositIds->isNotEmpty()) {
            $query->where(function (Builder $rowQuery) use (
                $exactReference,
                $exactTicketIds,
                $exactDepositIds,
                $term
            ) {
                $hasCondition = false;

                if ($exactReference) {
                    $rowQuery->where('slip_series_numbers.id', (int) $term);
                    $hasCondition = true;
                }

                if ($exactTicketIds->isNotEmpty()) {
                    $method = $hasCondition ? 'orWhereIn' : 'whereIn';
                    $rowQuery->{$method}('slip_series_numbers.booked_ticket_id', $exactTicketIds);
                    $hasCondition = true;
                }

                if ($exactDepositIds->isNotEmpty()) {
                    $method = $hasCondition ? 'orWhereIn' : 'whereIn';
                    $rowQuery->{$method}('all_ticket_bookings.payment_source_deposit_id', $exactDepositIds);
                }
            });

            return;
        }

        $escapedTerm = addcslashes($term, '\\%_');
        $contains = '%' . $escapedTerm . '%';
        $pnrPrefix = $escapedTerm . '%';
        $matchingTicketIds = DB::table('booked_tickets as ticket_search')
            ->select('ticket_search.id')
            ->leftJoin('users as ticket_users', 'ticket_users.id', '=', 'ticket_search.user_id')
            ->leftJoin('kiosks as ticket_kiosks', 'ticket_kiosks.id', '=', 'ticket_search.kiosk_id')
            ->leftJoin('deposits as ticket_deposits', 'ticket_deposits.booked_ticket_id', '=', 'ticket_search.id')
            ->leftJoin('user_discounts as ticket_discounts', 'ticket_discounts.deposit_id', '=', 'ticket_deposits.id')
            ->leftJoin('deposits as source_deposits', 'source_deposits.id', '=', 'ticket_search.payment_source_deposit_id')
            ->leftJoin('user_discounts as source_discounts', 'source_discounts.deposit_id', '=', 'source_deposits.id')
            ->leftJoin('counters as pickup_counters', 'pickup_counters.id', '=', 'ticket_search.pickup_point')
            ->leftJoin('counters as drop_counters', 'drop_counters.id', '=', 'ticket_search.dropping_point')
            ->leftJoin('trips as ticket_trips', 'ticket_trips.id', '=', 'ticket_search.trip_id')
            ->leftJoin('fleet_types as ticket_fleets', 'ticket_fleets.id', '=', 'ticket_trips.fleet_type_id')
            ->leftJoin('vehicle_routes as ticket_routes', 'ticket_routes.id', '=', 'ticket_trips.vehicle_route_id')
            ->where(function ($ticketQuery) use ($isNumeric, $term, $contains, $pnrPrefix) {
                $ticketQuery->where('ticket_search.pnr_number', 'like', $pnrPrefix)
                    ->orWhere('ticket_search.passenger_manifest', 'like', $contains)
                    ->orWhere('ticket_users.firstname', 'like', $contains)
                    ->orWhere('ticket_users.lastname', 'like', $contains)
                    ->orWhere('ticket_users.username', 'like', $contains)
                    ->orWhere('ticket_kiosks.name', 'like', $contains)
                    ->orWhere('ticket_kiosks.uid', 'like', $contains)
                    ->orWhere('ticket_deposits.trx', 'like', $contains)
                    ->orWhere('ticket_discounts.passenger_name', 'like', $contains)
                    ->orWhere('ticket_discounts.id_number', 'like', $contains)
                    ->orWhere('source_deposits.trx', 'like', $contains)
                    ->orWhere('source_discounts.passenger_name', 'like', $contains)
                    ->orWhere('source_discounts.id_number', 'like', $contains)
                    ->orWhere('pickup_counters.name', 'like', $contains)
                    ->orWhere('drop_counters.name', 'like', $contains)
                    ->orWhere('ticket_fleets.name', 'like', $contains)
                    ->orWhere('ticket_routes.name', 'like', $contains);

                if ($isNumeric) {
                    $ticketQuery->orWhere('ticket_search.series_number', (int) $term);
                }
            })
            ->distinct();

        $query->where(function (Builder $rowQuery) use ($contains, $matchingTicketIds) {
            $rowQuery->where('slip_series_numbers.id', 'like', $contains)
                ->orWhere('slip_series_numbers.seat', 'like', $contains)
                ->orWhereIn('slip_series_numbers.booked_ticket_id', $matchingTicketIds);
        });
    }

    private function applyAllTicketStatusFilter(Builder $query, ?string $status): void
    {
        if (!$status) {
            return;
        }

        match ($status) {
            'validated' => $query
                ->whereDoesntHave('voidRecord')
                ->whereDoesntHave('refund')
                ->whereDoesntHave('cancellation')
                ->where('all_ticket_bookings.status', Status::BOOKED_APPROVED)
                ->whereHas('onlineValidation', fn ($validation) => $validation
                    ->whereNotNull('validated_at')
                    ->whereDoesntHave('slipSeriesNumber.transactionEvents', fn ($event) => $event
                        ->whereIn('status', [CashierTransactionEvent::STATUS_REBOOKED, CashierTransactionEvent::STATUS_SEAT_CHANGED])
                        ->whereColumn('processed_at', '>', 'online_ticket_validations.validated_at'))),
            'voided' => $query->whereHas('voidRecord'),
            'refunded' => $query
                ->whereDoesntHave('voidRecord')
                ->whereHas('refund'),
            'cancelled' => $query
                ->whereDoesntHave('voidRecord')
                ->whereDoesntHave('refund')
                ->whereHas('cancellation'),
            'rebooked' => $query
                ->whereDoesntHave('voidRecord')
                ->whereDoesntHave('refund')
                ->whereDoesntHave('cancellation')
                ->whereHas('transactionEvents', fn ($eventQuery) => $eventQuery->where('status', 'Rebooked')),
            'seat_changed' => $query
                ->whereDoesntHave('voidRecord')
                ->whereDoesntHave('refund')
                ->whereDoesntHave('cancellation')
                ->whereHas('transactionEvents', fn ($eventQuery) => $eventQuery->where('status', CashierTransactionEvent::STATUS_SEAT_CHANGED)),
            'booked' => $query
                ->whereDoesntHave('voidRecord')
                ->whereDoesntHave('refund')
                ->whereDoesntHave('cancellation')
                ->whereDoesntHave('onlineValidation', fn ($validation) => $validation->whereNotNull('validated_at'))
                ->whereDoesntHave('transactionEvents', fn ($eventQuery) => $eventQuery->whereIn('status', [
                    CashierTransactionEvent::STATUS_REBOOKED,
                    CashierTransactionEvent::STATUS_SEAT_CHANGED,
                ]))
                ->where('all_ticket_bookings.status', Status::BOOKED_APPROVED),
            'pending' => $this->filterAllTicketByBookingStatus($query, Status::BOOKED_PENDING),
            'expired' => $this->filterAllTicketByBookingStatus($query, Status::BOOKED_EXPIRED),
            'rejected' => $this->filterAllTicketByBookingStatus($query, Status::BOOKED_REJECTED),
        };
    }

    private function filterAllTicketByBookingStatus(Builder $query, int $status): void
    {
        $query
            ->whereDoesntHave('voidRecord')
            ->whereDoesntHave('refund')
            ->whereDoesntHave('cancellation')
            ->whereDoesntHave('transactionEvents', fn ($eventQuery) => $eventQuery->whereIn('status', [
                CashierTransactionEvent::STATUS_REBOOKED,
                CashierTransactionEvent::STATUS_SEAT_CHANGED,
            ]))
            ->where('all_ticket_bookings.status', $status);
    }

    private function allTicketData(SlipSeriesNumber $slip): array
    {
        $ticket = $slip->bookedTicket;
        $rebooking = $slip->transactionEvents->first();
        $passenger = app(\App\Services\TicketPassengerResolver::class)->forSeat($ticket, (string) $slip->seat);
        $validation = $slip->onlineValidation;
        $isValidated = $validation?->validated_at
            && (!$rebooking || $validation->validated_at->gte($rebooking->processed_at));

        $status = match (true) {
            (bool) $slip->voidRecord => 'Voided',
            (bool) $slip->refund => 'Refunded',
            (bool) $slip->cancellation => 'Cancelled',
            $isValidated && (int) $ticket->status === Status::BOOKED_APPROVED => 'Validated',
            (bool) $rebooking => $rebooking->status,
            $ticket->status === Status::BOOKED_APPROVED => 'Booked',
            $ticket->status === Status::BOOKED_PENDING => 'Pending',
            $ticket->status === Status::BOOKED_EXPIRED => 'Expired',
            $ticket->status === Status::BOOKED_REJECTED => 'Rejected',
            $ticket->status === Status::BOOKED_REFUNDED => 'Refunded',
            $ticket->status === Status::BOOKED_CANCELLED => 'Cancelled',
            $ticket->status === Status::BOOKED_VOIDED => 'Voided',
            default => 'Unknown',
        };

        $statusRecord = match ($status) {
            'Voided' => $slip->voidRecord,
            'Refunded' => $slip->refund,
            'Cancelled' => $slip->cancellation,
            'Rebooked', 'Seat Changed' => $rebooking,
            'Validated' => $validation,
            default => null,
        };
        $processedBy = match ($status) {
            'Voided', 'Refunded', 'Cancelled' => $statusRecord?->processedBy,
            'Rebooked', 'Seat Changed' => $rebooking?->admin,
            'Validated' => $validation?->validator,
            default => $ticket->approvedBy,
        };
        $authorizedBy = in_array($status, ['Voided', 'Refunded', 'Cancelled'], true)
            ? $statusRecord?->authorizedBy
            : null;
        $paymentRecord = $ticket->payment_record;

        return [
            'id' => $slip->id,
            'pnr' => $ticket->pnr_number ?: '-',
            'reference' => (string) $slip->id,
            'journey_date' => $ticket->date_of_journey
                ? Carbon::parse($ticket->date_of_journey)->format('M d, Y')
                : '-',
            'departure_time' => $ticket->trip?->schedule?->start_from
                ? Carbon::parse($ticket->trip->schedule->start_from)->format('g:i A')
                : '-',
            'trip_class' => $ticket->trip?->fleetType?->name ?: '-',
            'route' => trim(($ticket->pickup?->name ?: '') . ' - ' . ($ticket->drop?->name ?: ''), ' -') ?: '-',
            'seat' => formatSeatLabel($slip->seat),
            'fare' => $this->ticketFare($ticket, $slip),
            'original_fare' => (float) ($passenger['entry']['base_fare'] ?? $ticket->unit_price),
            'discount_amount' => (float) ($passenger['entry']['discount_amount'] ?? 0),
            'passenger_name' => $passenger['name'],
            'passenger_type' => $passenger['type'],
            'passenger_id' => $passenger['id_number'],
            'passenger_contact' => $passenger['contact_number'],
            'source' => $ticket->kiosk_id ? ($ticket->kiosk?->name ?: 'Kiosk') : ($ticket->user_id ? 'Online' : 'Counter'),
            'device_id' => $ticket->kiosk?->uid,
            'payment_method' => $this->paymentMethod($ticket),
            'transaction' => $paymentRecord?->trx,
            'processed_by' => $processedBy?->name ?: $processedBy?->username ?: '-',
            'authorized_by' => $authorizedBy?->name
                ?: $authorizedBy?->username
                ?: ($rebooking?->snapshot['authorized_by_name'] ?? $rebooking?->snapshot['authorized_by'] ?? null),
            'status' => $status,
            'reason' => $statusRecord?->reason,
            'updated_at' => ($statusRecord?->validated_at ?? $statusRecord?->processed_at ?? $statusRecord?->created_at ?? $slip->updated_at)?->format('M d, Y g:i A'),
            'actions' => $this->allTicketActions($slip, $status),
        ];
    }

    private function allTicketActions(SlipSeriesNumber $slip, string $status): array
    {
        $ticket = $slip->bookedTicket;
        $canRebook = in_array((int) $ticket->status, [Status::BOOKED_APPROVED, Status::BOOKED_PENDING], true)
            && !$slip->refund
            && !$slip->cancellation
            && !$slip->voidRecord;
        $canTransfer = (int) $ticket->status === Status::BOOKED_APPROVED
            && !$slip->refund
            && !$slip->cancellation
            && !$slip->voidRecord;
        $bookedActionUrl = fn (string $action) => route('admin.vehicle.ticket.booked', [
            'ticket_action' => $action,
            'slip_id' => $slip->id,
        ]);
        $rebookUrl = route('admin.vehicle.ticket.booked', [
            'rebook_ticket' => $ticket->id,
            'slip_id' => $slip->id,
        ]);

        $actions = match ($status) {
            'Booked', 'Validated' => [
                [
                    'label' => 'Reservation slip',
                    'icon' => 'fa-solid fa-receipt',
                    'class' => 'btn-outline--primary',
                    'url' => route('admin.trip.reservationSlip', $ticket->id),
                    'target' => '_blank',
                ],
                [
                    'label' => 'Rebook ticket',
                    'icon' => 'fa-solid fa-calendar-day',
                    'class' => 'btn-outline--primary',
                    'url' => $rebookUrl,
                ],
                [
                    'label' => 'Transfer ticket',
                    'icon' => 'las la-exchange-alt',
                    'class' => 'btn-outline--primary',
                    'url' => $bookedActionUrl('transfer'),
                ],
                [
                    'label' => 'Refund ticket',
                    'icon' => 'las la-undo-alt',
                    'class' => 'btn-outline--warning',
                    'url' => $bookedActionUrl('refund'),
                ],
                [
                    'label' => 'Cancel ticket',
                    'icon' => 'fa-solid fa-circle-xmark',
                    'class' => 'btn-outline--danger',
                    'url' => $bookedActionUrl('cancel'),
                ],
                [
                    'label' => 'Void ticket',
                    'icon' => 'las la-ban',
                    'class' => 'btn-outline--danger',
                    'url' => $bookedActionUrl('void'),
                ],
            ],
            'Pending' => $canRebook ? [[
                'label' => 'Rebook pending ticket',
                'icon' => 'fa-solid fa-calendar-day',
                'class' => 'btn-outline--primary',
                'url' => $rebookUrl,
            ]] : [],
            'Rebooked', 'Seat Changed' => array_values(array_filter([
                [
                    'label' => 'View rebooking history',
                    'icon' => 'las la-eye',
                    'class' => 'btn-outline--primary',
                    'url' => route('admin.vehicle.ticket.rebooked', ['search' => $slip->id]),
                ],
                [
                    'label' => 'Print current ticket',
                    'icon' => 'las la-print',
                    'class' => 'btn-outline--primary',
                    'url' => route('admin.trip.reservationSlip', $ticket->id),
                    'target' => '_blank',
                ],
                $canRebook ? [
                    'label' => 'Rebook this ticket again',
                    'icon' => 'las la-exchange-alt',
                    'class' => 'btn-outline--primary',
                    'url' => $rebookUrl,
                ] : null,
                $canTransfer ? [
                    'label' => 'Transfer ticket',
                    'icon' => 'las la-exchange-alt',
                    'class' => 'btn-outline--primary',
                    'url' => $bookedActionUrl('transfer'),
                ] : null,
            ])),
            'Refunded' => $slip->refund ? [[
                'label' => 'View refund record',
                'icon' => 'las la-eye',
                'class' => 'btn-outline--primary',
                'url' => route('admin.vehicle.ticket.refunded', ['search' => $slip->id]),
            ]] : [],
            'Cancelled' => $slip->cancellation ? [[
                'label' => 'View cancellation acknowledgment',
                'icon' => 'las la-eye',
                'class' => 'btn-outline--primary',
                'url' => route('admin.vehicle.ticket.cancel.acknowledgment', $slip->cancellation->id),
                'target' => '_blank',
            ]] : [],
            'Voided' => $slip->voidRecord ? [[
                'label' => 'View void transaction',
                'icon' => 'las la-eye',
                'class' => 'btn-outline--primary',
                'url' => route('admin.vehicle.ticket.voided', ['search' => $slip->id]),
            ]] : [],
            default => [],
        };

        if ($ticket->user_id) {
            $actions[] = [
                'label' => 'Notify Passenger',
                'icon' => 'las la-bell',
                'class' => 'btn-outline--primary notify-passenger-btn',
                'url' => route('admin.vehicle.ticket.notify', $ticket, false),
                'type' => 'notify',
                'pnr' => $ticket->pnr_number,
            ];
        }

        return $actions;
    }

    public function notifyPassenger(Request $request, BookedTicket $ticket)
    {
        $validated = $request->validate([
            'event_type' => 'required|string|in:' . implode(',', array_keys(BookingNotificationService::manualTemplates())),
        ]);

        abort_unless($ticket->user_id, 422, 'This booking is not linked to a passenger account.');

        $service = app(BookingNotificationService::class);
        $notification = $service->send(
            $ticket,
            $validated['event_type'],
            'manual:' . $validated['event_type'] . ':' . $ticket->id . ':' . $service->stateFingerprint($ticket),
            auth('admin')->user()
        );

        if (!$notification) {
            return response()->json([
                'message' => 'This notification was already sent for the current booking details.',
                'duplicate' => true,
            ], 409);
        }

        if ($notification->status === 'Failed') {
            return response()->json([
                'message' => 'The notification was recorded, but Pusher delivery failed. You can retry it.',
                'notification_id' => $notification->id,
            ], 503);
        }

        return response()->json([
            'message' => 'Passenger notification sent successfully.',
            'notification_id' => $notification->id,
        ]);
    }

    private function rebookedTicketRelations(): array
    {
        return [
            'admin:id,name,username',
            'bookedTicket.kiosk:id,name,uid',
            'bookedTicket.user:id,firstname,lastname,username',
            'bookedTicket.pickup:id,name',
            'bookedTicket.drop:id,name',
            'bookedTicket.trip.route:id,name',
            'bookedTicket.trip.schedule:id,start_from',
            'bookedTicket.trip.fleetType:id,name',
            'slipSeriesNumber:id,booked_ticket_id,seat',
            'slipSeriesNumber.bookedTicket',
            'slipSeriesNumber.bookedTicket.user',
            'slipSeriesNumber.bookedTicket.deposit.userDiscount',
            'slipSeriesNumber.bookedTicket.paymentSourceDeposit.userDiscount',
            'slipSeriesNumber.refund:id,slip_series_number_id',
            'slipSeriesNumber.cancellation:id,slip_series_number_id',
            'slipSeriesNumber.voidRecord:id,slip_series_number_id',
        ];
    }

    private function rebookedTicketData(CashierTransactionEvent $event): array
    {
        $ticket = $event->bookedTicket;
        $slip = $event->slipSeriesNumber;
        $currentTicket = $slip?->bookedTicket ?: $ticket;
        $currentTicketId = $currentTicket?->id;
        $canRebook = $currentTicket
            && in_array((int) $currentTicket->status, [Status::BOOKED_APPROVED, Status::BOOKED_PENDING], true)
            && (!$slip || (!$slip->refund && !$slip->cancellation && !$slip->voidRecord));
        $canTransfer = $slip
            && $currentTicket
            && (int) $currentTicket->status === Status::BOOKED_APPROVED
            && !$slip->refund
            && !$slip->cancellation
            && !$slip->voidRecord;
        $snapshot = $event->snapshot ?: [];
        $history = $snapshot['rebooking'] ?? [];
        $authorization = is_array($snapshot['authorization'] ?? null)
            ? $snapshot['authorization']
            : [];
        $formatDeparture = static fn ($value) => $value
            ? Carbon::parse($value)->format('M d, Y g:i A')
            : null;
        $source = $event->source ?: ($snapshot['source'] ?? 'Counter');

        if (strcasecmp($source, 'Kiosk') === 0) {
            $deviceName = $ticket?->kiosk?->name ?: 'Kiosk';
            $deviceId = $ticket?->kiosk?->uid;
        } elseif (strcasecmp($source, 'Online') === 0) {
            $deviceName = 'Online Booking';
            $deviceId = $ticket?->user?->username;
        } else {
            $deviceName = 'Counter';
            $deviceId = $event->admin?->username;
        }

        $baseFare = (float) ($snapshot['base_fare'] ?? $event->base_fare ?? 0);
        $discount = (float) ($snapshot['discount_amount'] ?? $event->discount_amount ?? 0);
        $fare = (float) ($snapshot['fare'] ?? max($baseFare - $discount, 0));
        $journeyDate = $event->journey_date
            ? $event->journey_date->format('M d, Y')
            : ($snapshot['journey_date'] ?? '-');
        $departureTime = $event->departure_time
            ? Carbon::parse($event->departure_time)->format('g:i A')
            : (($snapshot['departure_time'] ?? null)
                ? Carbon::parse($snapshot['departure_time'])->format('g:i A')
                : '-');
        $currentPassenger = $currentTicket && $slip
            ? app(TicketPassengerResolver::class)->forSeat($currentTicket, (string) $slip->seat)
            : null;
        $validatedPassenger = !empty($currentPassenger['entry']['online_validation_id'])
            ? $currentPassenger
            : null;

        return [
            'id' => $event->id,
            'device_name' => $deviceName,
            'device_id' => $deviceId ?: '-',
            'pnr' => $event->pnr ?: ($snapshot['pnr'] ?? '-'),
            'reference' => $event->reference_no ?: ($snapshot['reference_no'] ?? '-'),
            'journey_date' => $journeyDate,
            'departure_time' => $departureTime,
            'trip_class' => $event->trip_class ?: ($snapshot['trip_class'] ?? '-'),
            'trip_route' => $event->trip_route ?: ($snapshot['trip_route'] ?? '-'),
            'seat' => $event->seat_no
                ?: ($snapshot['seat_no'] ?? $event->slipSeriesNumber?->seat ?? '-'),
            'fare' => round((float) ($validatedPassenger['entry']['fare'] ?? $fare), 2),
            'original_fare' => (float) ($validatedPassenger['entry']['base_fare'] ?? $baseFare),
            'discount_amount' => (float) ($validatedPassenger['entry']['discount_amount'] ?? $discount),
            'ticket_count' => 1,
            'passenger_name' => $validatedPassenger['name'] ?? ($event->passenger_name ?: ($snapshot['passenger_name'] ?? 'Guest')),
            'passenger_type' => $validatedPassenger['type'] ?? ($event->passenger_type ?: ($snapshot['passenger_type'] ?? 'Regular')),
            'passenger_id' => $validatedPassenger['id_number'] ?? ($event->passenger_id ?: ($snapshot['passenger_id'] ?? null)),
            'passenger_contact' => $snapshot['passenger_contact']
                ?? $currentPassenger['contact_number']
                ?? null,
            'booking_source' => $source,
            'payment_method' => $event->payment_method ?: ($snapshot['payment_method'] ?? '-'),
            'processed_by' => $event->admin?->name ?: $event->admin?->username ?: '-',
            'authorized_by' => $authorization['authorized_by_name']
                ?? $snapshot['authorized_by_name']
                ?? $snapshot['authorized_by']
                ?? null,
            'authorized_at' => $formatDeparture(
                $authorization['authorized_at'] ?? $snapshot['authorized_at'] ?? null
            ),
            'approval_remarks' => $authorization['approval_remarks']
                ?? $snapshot['approval_remarks']
                ?? null,
            'status' => $event->status,
            'sequence' => (int) ($history['sequence'] ?? $snapshot['rebooking_sequence'] ?? 1),
            'previous_trip' => $history['previous']['trip'] ?? '-',
            'new_trip' => $history['new']['trip'] ?? ($event->trip_route ?: '-'),
            'previous_departure' => $formatDeparture($history['previous']['departure_at'] ?? null),
            'new_departure' => $formatDeparture($history['new']['departure_at'] ?? null),
            'original_departure' => $formatDeparture($history['original_departure_at'] ?? null),
            'grace_ends_at' => $formatDeparture($history['grace_ends_at'] ?? null),
            'previous_seat' => $history['previous_seat'] ?? '-',
            'new_seat' => $history['new_seat'] ?? ($event->seat_no ?: '-'),
            'after_departure' => (bool) ($history['after_departure'] ?? false),
            'reason' => $event->reason ?: '-',
            'processed_at' => $event->processed_at?->format('M d, Y g:i A') ?: '-',
            'details_url' => route('admin.vehicle.ticket.rebooked.details', $event->id),
            'rebook_url' => $canRebook
                ? route('admin.vehicle.ticket.booked', array_filter([
                    'rebook_ticket' => $currentTicketId,
                    'slip_id' => $event->slip_series_number_id,
                ]))
                : null,
            'transfer_url' => $canTransfer
                ? route('admin.vehicle.ticket.booked', [
                    'ticket_action' => 'transfer',
                    'slip_id' => $slip->id,
                ])
                : null,
            'print_url' => $currentTicketId
                ? route('admin.trip.reservationSlip', $currentTicketId)
                : null,
        ];
    }

    public function ticketPriceList()
    {
        $pageTitle = "All Ticket Price";
        $fleetTypes = FleetType::active()->get();
        $routes = VehicleRoute::active()->get();
        $query = TicketPrice::with(['fleetType', 'route.startFrom']);

        $searchTerm = request('search');

        if (!empty($searchTerm)) {
            $query->where(function ($q) use ($searchTerm) {

                // Search route start location
                $q->whereHas('route.startFrom', function ($q) use ($searchTerm) {
                    $q->where('name', 'LIKE', "%{$searchTerm}%");
                });

                // OPTIONAL: search route end location
                $q->orWhereHas('route.endTo', function ($q) use ($searchTerm) {
                    $q->where('name', 'LIKE', "%{$searchTerm}%");
                });

                // OPTIONAL: search fleet type
                $q->orWhereHas('fleetType', function ($q) use ($searchTerm) {
                    $q->where('name', 'LIKE', "%{$searchTerm}%");
                });

            });
        }

        $prices = $query
            ->orderByDesc('id')
            ->paginate(getPaginate());

        return view('admin.trip.ticket.price_list', compact('pageTitle', 'prices', 'fleetTypes', 'routes'));
    }

   public function ticketPriceForm($id = null)
{
    $pageTitle = $id ? "Update Ticket Price Configuration" : "Ticket Price Configuration";
    
    $fleetTypes = FleetType::active()->get();
    
    // Fetch routes and ensure stoppages are available for JavaScript
    $routes = VehicleRoute::active()->get();
    
    // Fetch all counters to map stoppage IDs to Names and KM Posts in the frontend
    $counters = Counter::active()->get(); 
    
    // If an ID is passed, fetch the existing ticket price and its relationships
    $ticketPrice = null;
    $existingPrices = [];
    if ($id) {
        $ticketPrice = TicketPrice::findOrFail($id);
        
        // Map existing prices into a key-value pair: ['start-end' => price] for easy JS lookup
        $prices = TicketPriceByStoppage::where('ticket_price_id', $id)->get();
        foreach ($prices as $p) {
            $key = $p->source_destination[0] . '-' . $p->source_destination[1];
            $existingPrices[$key] = $p->price;
        }
    }

    return view('admin.trip.ticket.price_form', compact(
        'pageTitle', 
        'fleetTypes', 
        'routes', 
        'counters', 
        'ticketPrice',
        'existingPrices'
    ));
}

    public function ticketPriceEdit($id)
    {
        $pageTitle = "Update Ticket Price";
        $ticketPrice = TicketPrice::with(['prices', 'route.startFrom', 'route.endTo'])->findOrFail($id);
        $stoppageArr = $ticketPrice->route->stoppages;
        $stoppages = stoppageCombination($stoppageArr, 2);
        return view('admin.trip.ticket.edit_price', compact('pageTitle', 'ticketPrice', 'stoppages'));
    }

    public function getRouteData(Request $request)
    {
        $route = VehicleRoute::active()->where('id', $request->vehicle_route_id)->first();
        $check = TicketPrice::where('vehicle_route_id', $request->vehicle_route_id)->where('fleet_type_id', $request->fleet_type_id)->first();

        if ($check) {
            return response()->json(['error' => trans('You have added prices for this fleet type on this route')]);
        }

        $stoppages = array_values($route->stoppages);
        $stoppages = stoppageCombination($stoppages, 2);
        return view('admin.trip.ticket.route_data', compact('stoppages', 'route'));
    }



    public function ticketPriceStore(Request $request)
    {
        $request->validate([
            'fleet_type' => 'required|integer|gt:0',
            'route'      => 'required|integer|gt:0',
            'main_price' => 'required|numeric|min:0',
            'price'      => 'required|array|min:1',
            'price.*'    => 'required|numeric|min:0',
        ], [
            'main_price.required' => 'Price for Source to Destination is required.',
            'price.*.required'    => 'All Stoppage Ticket Prices are required.',
            'price.*.numeric'     => 'All Stoppage Ticket Prices must be a valid number.',
        ]);

        // Duplicate Check
        $check = TicketPrice::where('fleet_type_id', $request->fleet_type)
                            ->where('vehicle_route_id', $request->route)
                            ->exists();
                            
        if ($check) {
            $notify[] = ['error', 'Ticket price for this Bus Type and Route already exists.'];
            return back()->withNotify($notify)->withInput();
        }

        // 1. Create Main Ticket Price
        $ticketPrice = new TicketPrice();
        $ticketPrice->fleet_type_id = $request->fleet_type;
        $ticketPrice->vehicle_route_id = $request->route;
        $ticketPrice->price = $request->main_price;
        $ticketPrice->save();

        // 2. Loop through dynamic table and create Stoppage Prices
        foreach ($request->price as $key => $val) {
            $idArray = explode('-', $key);
            
            $priceByStoppage = new TicketPriceByStoppage();
            $priceByStoppage->ticket_price_id = $ticketPrice->id;
            // Ensure IDs are strictly stored as strings in the JSON array to match your schema
            $priceByStoppage->source_destination = [(string)$idArray[0], (string)$idArray[1]]; 
            $priceByStoppage->price = $val;
            $priceByStoppage->save();
        }

        $notify[] = ['success', 'Ticket price configured successfully'];
        return back()->withNotify($notify);
    }

    public function ticketPriceUpdate(Request $request, $id)
    {
        $request->validate([
            'fleet_type' => 'required|integer|gt:0',
            'route'      => 'required|integer|gt:0',
            'main_price' => 'required|numeric|min:0',
            'price'      => 'required|array|min:1',
            'price.*'    => 'required|numeric|min:0',
        ], [
            'main_price.required' => 'Price for Source to Destination is required.',
            'price.*.required'    => 'All Stoppage Ticket Prices are required.',
            'price.*.numeric'     => 'All Stoppage Ticket Prices must be a valid number.',
        ]);

        $ticketPrice = TicketPrice::findOrFail($id);

        // Duplicate Check (Must exclude the current ticket price ID)
        $check = TicketPrice::where('fleet_type_id', $request->fleet_type)
                            ->where('vehicle_route_id', $request->route)
                            ->where('id', '!=', $id)
                            ->exists();
                            
        if ($check) {
            $notify[] = ['error', 'Ticket price for this Bus Type and Route already exists.'];
            return back()->withNotify($notify)->withInput();
        }

        // 1. Update Main Ticket Price
        $ticketPrice->fleet_type_id = $request->fleet_type;
        $ticketPrice->vehicle_route_id = $request->route;
        $ticketPrice->price = $request->main_price; // Now correctly takes the mirrored destination price
        $ticketPrice->save();

        // 2. Sync Stoppage Prices (Fixes the "Ghost Record" & "0 Price" bugs)
        // By wiping the old records and replacing them, we ensure perfect synchronization 
        // in case the Admin previously removed an intermediate stop from the Route.
        TicketPriceByStoppage::where('ticket_price_id', $ticketPrice->id)->delete();

        foreach ($request->price as $key => $val) {
            $idArray = explode('-', $key);
            
            $priceByStoppage = new TicketPriceByStoppage();
            $priceByStoppage->ticket_price_id = $ticketPrice->id;
            $priceByStoppage->source_destination = [(string)$idArray[0], (string)$idArray[1]];
            $priceByStoppage->price = $val; // Now safely extracts the numeric value out of the array
            $priceByStoppage->save();
        }

        $notify[] = ['success', 'Ticket price updated successfully'];
        return back()->withNotify($notify);
    }

    public function ticketPriceDelete($id)
    {

        $data = TicketPrice::findOrFail($id);
        $data->prices()->delete();
        $data->delete();

        $notify[] = ['success', 'Price Deleted Successfully'];
        return redirect()->back()->withNotify($notify);
    }

    public function updateBookingDate(Request $request, $id)
    {
        $validated = $request->validate([
            'date_of_journey' => 'required|date|after_or_equal:today',
            'seats' => 'required|string', // Comma-separated string from JS hidden input
            'authorization_code' => 'required|string|max:100',
        ]);

        $admin = app(TransactionAuthorizationService::class)->authorize(
            $validated['authorization_code'],
            TransactionAuthorizationService::REBOOKING,
            $this->authorizationContextForBooking($id, null, 'Booking schedule updated')
        );

        $data = BookedTicket::with([
            'trip.schedule',
            'trip.route',
            'trip.fleetType',
            'activeSlipSeriesNumbers',
        ])->findOrFail($id);

        $requestedSeats = explode(',', $request->seats);
        $originalDate = Carbon::parse($data->date_of_journey)->format('Y-m-d');
        $originalSeats = collect($data->seats ?: [])->map(fn ($seat) => (string) $seat)->values()->all();

        $originalSeatCount = is_array($data->seats) ? count($data->seats) : 1;

        if (count($requestedSeats) !== $originalSeatCount) {
            return redirect()->back()->withErrors(['seats' => "You must select exactly {$originalSeatCount} seat(s)."]);
        }

        $seatConflicts = app(SeatConflictService::class);
        $bookedSeatsArray = $seatConflicts->unavailableSeats(
            $data->trip,
            $request->date_of_journey,
            $data->pickup_point,
            $data->dropping_point,
            $data->id
        );

        // C. Fetch permanently disabled seats for this fleet
        $fleetType = FleetType::find($data->trip->fleet_type_id);
        $disabledSeats = array_values((array) ($fleetType->disabled_seats ?? []));

        // Combine booked and disabled seats to check against
        $unavailableSeats = array_merge(
            $bookedSeatsArray,
            $this->disabledSeatIdentifiers($data->trip, $disabledSeats),
            app(\App\Services\PrioritySeatAccessService::class)->restrictedSeatIds(
                $data->trip,
                $request->date_of_journey,
                true
            )
        );

        // D. Check for overlaps (if any requested seat is inside the unavailable array)
        $conflict = array_intersect($requestedSeats, $unavailableSeats);
        if (!empty($conflict)) {
            $conflictStr = formatSeatLabel($conflict);
            return redirect()->back()->withErrors(['seats' => "The following seats are already booked or unavailable on this date: {$conflictStr}"]);
        }
        // ----------------------------------------

        $rebookingHistory = $this->rebookingHistory(
            $data,
            $data->activeSlipSeriesNumbers,
            $data->trip,
            Carbon::parse($request->date_of_journey)->format('Y-m-d'),
            $requestedSeats
        );
        $transactionStatus = $this->rebookingTransactionStatus($rebookingHistory);

        if ($transactionStatus === null) {
            return redirect()->back()->withErrors([
                'seats' => 'Change the travel date or select a different seat before saving.',
            ]);
        }

        if ($data->payment_record) {
            app(CashierTransactionRecorder::class)->recordSold($data->payment_record);
        }

        // 4. Save the update
        $data->date_of_journey = $request->date_of_journey;
        if ($transactionStatus === CashierTransactionEvent::STATUS_REBOOKED) {
            $data->is_rebooked = 1;
        }
        $data->seats = $requestedSeats;
        $data->save();

        $slips = $data->activeSlipSeriesNumbers;

        foreach ($slips as $key => $slip) {
            if (isset($requestedSeats[$key])) {
                $slip->seat = $requestedSeats[$key];
                $slip->save();
            }
        }

        $data = $data->fresh([
            'trip.route',
            'trip.schedule',
            'trip.fleetType',
            'pickup',
            'drop',
            'user',
            'kiosk',
            'deposit.userDiscount',
            'slipSeriesNumbers',
        ]);
        $newDate = Carbon::parse($data->date_of_journey)->format('Y-m-d');
        $reasonParts = [];
        if ($originalDate !== $newDate) {
            $reasonParts[] = "Travel date changed from {$originalDate} to {$newDate}";
        }
        if ($originalSeats !== $requestedSeats) {
            $reasonParts[] = 'Seat changed from ' . formatSeatLabel($originalSeats) . ' to ' . formatSeatLabel($requestedSeats);
        }

        app(CashierTransactionRecorder::class)->recordRebooking(
            $data,
            $data->slipSeriesNumbers,
            (int) auth('admin')->id(),
            implode('; ', $reasonParts) ?: 'Booking schedule updated',
            Str::uuid()->toString(),
            $rebookingHistory,
            $admin,
            null,
            $transactionStatus
        );

        $notificationType = $transactionStatus === CashierTransactionEvent::STATUS_SEAT_CHANGED
            ? 'seat_changed'
            : 'rebooking_completed';
        app(BookingNotificationService::class)->send(
            $data,
            $notificationType,
            Str::slug($notificationType) . ':' . $data->id . ':' . ($data->updated_at?->format('YmdHisv') ?: now()->format('YmdHisv')),
            auth('admin')->user()
        );

        $notify[] = ['success', $transactionStatus === CashierTransactionEvent::STATUS_SEAT_CHANGED
            ? 'Seat changed successfully.'
            : 'Booking date and seats updated successfully.'];
        return redirect()->back()->withNotify($notify);
    }

    public function rebookingOptions(Request $request, $id)
    {
        $slipId = $request->integer('slip_id') ?: null;
        $ticket = $this->rebookingTicket($id, $slipId);
        $targetSlips = $this->rebookingSlips($ticket, $slipId);
        $eligibility = $this->assertAdminRebookingEligible($ticket, $targetSlips);
        $routeParams = $slipId ? [$ticket->id, 'slip_id' => $slipId] : [$ticket->id];

        $trips = Trip::active()
            ->where('id', '!=', $ticket->trip_id)
            ->whereNotIn('trip_status', [Status::TRIP_CANCELLED, Status::TRIP_DEPARTED, Status::TRIP_ARRIVED, Status::TRIP_BREAKDOWN])
            ->whereHas('schedule', fn ($query) => $query->where('status', Status::ENABLE))
            ->with(['route', 'schedule', 'fleetType'])
            ->withMin('schedule as earliest_start', 'start_from')
            ->orderBy('earliest_start')
            ->orderBy('id')
            ->get()
            ->filter(function ($trip) use ($ticket) {
                $fare = $this->fareForTrip($trip, $ticket);

                return app(RebookingPolicy::class)->isOperational($trip)
                    && $this->tripSupportsBooking($trip, $ticket)
                    && $fare !== null
                    && abs($fare - (float) $ticket->unit_price) < 0.01;
            })
            ->map(fn ($trip) => $this->tripOption($trip, $ticket))
            ->values();

        return response()->json([
            'booking' => $this->bookingSummary($ticket, null, null, $targetSlips),
            'trips' => $trips,
            'alternate_trip_message' => $trips->isEmpty()
                ? 'No different active trip currently matches this booking\'s route, stoppages, and fare. Change Date and Change Seat are still available.'
                : null,
            'max_date' => now()->addDays(getAllowedAdvanceBookingDays(true))->format('Y-m-d'),
            'grace_ends_at' => $eligibility['grace_ends_at']->toIso8601String(),
            'after_departure' => $eligibility['after_departure'],
            'reasons' => $this->rebookingReasons(),
            'availability_url' => route('admin.trip.ticket.rebook.availability', $routeParams),
            'confirm_url' => route('admin.trip.ticket.rebook.confirm', $routeParams),
        ]);
    }

    public function rebookingAvailability(Request $request, $id)
    {
        $validated = $request->validate([
            'type' => 'required|in:change_date,new_trip,change_seat',
            'date' => 'nullable|required_unless:type,change_seat|date|after_or_equal:today',
            'trip_id' => 'nullable|required_if:type,new_trip|integer',
        ]);

        $slipId = $request->integer('slip_id') ?: null;
        $ticket = $this->rebookingTicket($id, $slipId);
        $targetSlips = $this->rebookingSlips($ticket, $slipId);
        $this->assertAdminRebookingEligible($ticket, $targetSlips);
        [$trip, $date] = $this->resolveRebookingTarget($ticket, $validated);
        $availability = $this->seatAvailability($ticket, $trip, $date, false, $targetSlips);

        $fleetType = $trip->fleetType;
        $seatLayout = app(SeatLayoutService::class)->layout($fleetType, [
            'booked' => $availability['booked'],
            'walk_in_only' => $availability['priority_restricted'],
        ]);
        $html = view('templates.basic.partials.seat_layout', compact('fleetType', 'seatLayout'))->render();

        return response()->json([
            'html' => $html,
            'booked_seats' => $availability['booked'],
            'disabled_seats' => $availability['disabled'],
            'required_seats' => $this->rebookingSeatCount($ticket, $targetSlips),
            'selected_seats' => $this->rebookingSeats($ticket, $targetSlips),
            'before' => $this->bookingSummary($ticket, null, null, $targetSlips),
            'after' => $this->bookingSummary($ticket, $trip, $date, $targetSlips),
        ]);
    }

    public function confirmRebooking(Request $request, $id)
    {
        $validated = $request->validate([
            'type' => 'required|in:change_date,new_trip,change_seat',
            'date' => 'nullable|required_unless:type,change_seat|date|after_or_equal:today',
            'trip_id' => 'nullable|required_if:type,new_trip|integer',
            'seats' => 'required|array|min:1',
            'seats.*' => 'required|string|max:30',
            'reason' => 'nullable|string|max:1000',
            'approval_remarks' => 'nullable|string|max:1000',
            'authorization_code' => 'required|string|max:100',
        ]);
        $slipId = $request->integer('slip_id') ?: null;

        $authorizedBy = app(TransactionAuthorizationService::class)->authorize(
            $validated['authorization_code'],
            TransactionAuthorizationService::REBOOKING,
            $this->authorizationContextForBooking($id, $slipId, $validated['reason'] ?? null)
        );

        $outcome = DB::transaction(function () use ($id, $validated, $slipId, $authorizedBy) {
            $ticket = $this->rebookingTicket($id, $slipId, true);
            $targetSlips = $this->rebookingSlips($ticket, $slipId);
            $eligibility = $this->assertAdminRebookingEligible($ticket, $targetSlips);
            [$trip, $date] = $this->resolveRebookingTarget($ticket, $validated, true);

            $submittedSeats = array_values(array_unique($validated['seats']));
            $requestedSeats = app(SeatLayoutService::class)->canonicalizeSeats(
                $trip->fleetType,
                $submittedSeats
            );

            if (count($requestedSeats) !== count($submittedSeats)) {
                throw ValidationException::withMessages([
                    'seats' => 'One or more selected seats are not valid for this fleet layout. Reload the seat map and try again.',
                ]);
            }

            $requiredSeats = $this->rebookingSeatCount($ticket, $targetSlips);

            if (count($requestedSeats) !== $requiredSeats) {
                throw ValidationException::withMessages([
                    'seats' => "Select exactly {$requiredSeats} seat(s) for this ticket.",
                ]);
            }

            $originalSeats = $this->rebookingSeats($ticket, $targetSlips)->sort()->values()->all();
            $comparisonSeats = collect($requestedSeats)->sort()->values()->all();
            if ($validated['type'] === 'change_seat' && $comparisonSeats === $originalSeats) {
                throw ValidationException::withMessages([
                    'seats' => 'Select a different seat before confirming the seat change.',
                ]);
            }

            if ($validated['type'] === 'change_date'
                && $date === Carbon::parse($ticket->date_of_journey)->format('Y-m-d')) {
                throw ValidationException::withMessages([
                    'date' => 'Select a different travel date before confirming the date change.',
                ]);
            }

            $availability = $this->seatAvailability($ticket, $trip, $date, true, $targetSlips);
            $unavailable = array_merge($availability['booked'], $availability['disabled_full']);
            $conflicts = array_values(array_intersect($requestedSeats, $unavailable));
            app(RebookingPolicy::class)->assertEnoughSeats(
                $requiredSeats,
                count(array_diff($requestedSeats, $unavailable))
            );

            if ($conflicts) {
                throw ValidationException::withMessages([
                    'seats' => 'These seats are no longer available: ' . implode(', ', $conflicts),
                ]);
            }

            $targetSlipIds = $targetSlips->pluck('id')->all();
            $originalDate = Carbon::parse($ticket->date_of_journey)->format('Y-m-d');
            $originalTrip = $ticket->trip?->route?->name ?: $ticket->trip?->title ?: 'Original trip';
            $history = $this->rebookingHistory(
                $ticket,
                $targetSlips,
                $trip,
                $date,
                $requestedSeats,
                $eligibility
            );
            $transactionStatus = $this->rebookingTransactionStatus($history);

            if ($transactionStatus === null) {
                throw ValidationException::withMessages([
                    'seats' => 'Change the trip, travel date, or seat before confirming.',
                ]);
            }

            if ($ticket->payment_record) {
                app(CashierTransactionRecorder::class)->recordSold($ticket->payment_record);
            }

            $result = $this->applyRebooking($ticket, $targetSlips, $trip, $date, $requestedSeats);
            $rebookedSlips = SlipSeriesNumber::whereIn('id', $targetSlipIds)->get();
            $generatedReason = match ($validated['type']) {
                'change_seat' => 'Seat changed from ' . formatSeatLabel($originalSeats) . ' to ' . formatSeatLabel($requestedSeats),
                'change_date' => 'Travel date changed from ' . $originalDate . ' to ' . $date,
                'new_trip' => 'Trip changed from ' . $originalTrip . ' to ' . ($trip->route?->name ?: $trip->title),
            };
            $reason = trim((string) ($validated['reason'] ?? '')) ?: $generatedReason;

            app(CashierTransactionRecorder::class)->recordRebooking(
                $result,
                $rebookedSlips,
                (int) auth('admin')->id(),
                $reason,
                Str::uuid()->toString(),
                $history,
                $authorizedBy,
                $validated['approval_remarks'] ?? null,
                $transactionStatus
            );

            return [
                'ticket' => $result,
                'status' => $transactionStatus,
            ];
        });
        $result = $outcome['ticket'];
        $transactionStatus = $outcome['status'];

        $notificationType = $transactionStatus === CashierTransactionEvent::STATUS_SEAT_CHANGED
            ? 'seat_changed'
            : 'rebooking_completed';
        app(BookingNotificationService::class)->send(
            $result,
            $notificationType,
            Str::slug($notificationType) . ':' . $result->id . ':' . ($result->updated_at?->format('YmdHisv') ?: now()->format('YmdHisv')),
            auth('admin')->user()
        );

        return response()->json([
            'success' => true,
            'message' => $transactionStatus === CashierTransactionEvent::STATUS_SEAT_CHANGED
                ? 'Seat changed successfully. The trip, schedule, route, fare, PNR, and reference number are unchanged.'
                : 'Rebooking confirmed. The ticket remains paid, the PNR and reference number are unchanged, and no new voucher is required.',
            'print_url' => route('admin.trip.reservationSlip', $result->id),
        ]);
    }

    public function transferOptions($slip)
    {
        $slip = $this->transferableSlip($slip);
        $ticket = $slip->bookedTicket;
        $counters = Counter::active()->get()->keyBy(fn ($counter) => (string) $counter->id);
        $availableTrips = $this->transferTripQuery($ticket)->get();
        $prices = TicketPrice::query()
            ->whereIn('fleet_type_id', $availableTrips->pluck('fleet_type_id')->unique())
            ->whereIn('vehicle_route_id', $availableTrips->pluck('vehicle_route_id')->unique())
            ->with('prices')
            ->get()
            ->keyBy(fn (TicketPrice $price) => $price->fleet_type_id . ':' . $price->vehicle_route_id);
        $availableTrips->each(fn (Trip $trip) => $trip->setRelation(
            'ticketPrice',
            $prices->get($trip->fleet_type_id . ':' . $trip->vehicle_route_id)
        ));

        $trips = $availableTrips
            ->filter(fn (Trip $trip) => app(RebookingPolicy::class)->isOperational($trip))
            ->map(function (Trip $trip) use ($ticket, $slip, $counters) {
                $drops = $this->transferDropOptions($trip, $ticket, $slip, $counters);

                if ($drops->isEmpty()) {
                    return null;
                }

                return [
                    'id' => $trip->id,
                    'label' => Carbon::parse($trip->schedule->start_from)->format('g:i A')
                        . ' - ' . ($trip->route?->name ?: $trip->title ?: 'Trip')
                        . ((int) $trip->id === (int) $ticket->trip_id ? ' - current' : ''),
                    'route' => $trip->route?->name ?: $trip->title ?: 'Trip',
                    'schedule' => Carbon::parse($trip->schedule->start_from)->format('g:i A'),
                    'bus_type' => $trip->fleetType?->name ?: 'Bus',
                    'is_current' => (int) $trip->id === (int) $ticket->trip_id,
                    'drops' => $drops->values(),
                ];
            })
            ->filter()
            ->sortByDesc('is_current')
            ->values();
        $maxDate = now()->addDays(getAllowedAdvanceBookingDays(true))->format('Y-m-d');
        $originalDate = Carbon::parse($ticket->date_of_journey)->format('Y-m-d');
        $defaultDate = Carbon::parse($originalDate)->isBefore(today()) ? today()->format('Y-m-d') : $originalDate;
        if (Carbon::parse($defaultDate)->isAfter(Carbon::parse($maxDate))) {
            $defaultDate = today()->format('Y-m-d');
        }

        $initialAvailability = null;
        if ($trips->contains(fn (array $trip) => $trip['is_current']) && $ticket->drop) {
            $initialAvailability = $this->transferSeatMapPayload(
                $ticket,
                $slip,
                $ticket->trip,
                $originalDate,
                (int) $ticket->dropping_point,
                true
            ) + [
                'same_trip_drop_edit' => true,
                'date_display' => Carbon::parse($originalDate)->format('M j, Y'),
                'time' => Carbon::parse($ticket->trip->schedule->start_from)->format('g:i A'),
            ];
        }

        return response()->json([
            'booking' => $this->transferBookingSummary($ticket, $slip),
            'trips' => $trips,
            'initial_availability' => $initialAvailability,
            'transfer_reasons' => $this->transferReasons(),
            'default_date' => $defaultDate,
            'min_date' => today()->format('Y-m-d'),
            'max_date' => $maxDate,
            'availability_url' => route('admin.trip.ticket.transfer.availability', $slip->id),
            'hold_url' => route('admin.trip.ticket.transfer.hold', $slip->id),
            'release_url' => route('admin.trip.ticket.transfer.release', $slip->id),
            'confirm_url' => route('admin.trip.ticket.transfer.confirm', $slip->id),
        ]);
    }

    public function transferAvailability(Request $request, $slip)
    {
        $validated = $request->validate([
            'transfer_type' => 'required|in:passenger,management',
            'date' => 'required|date',
            'trip_id' => 'required|integer',
            'dropping_point' => 'required|integer',
        ]);
        $slip = $this->transferableSlip($slip);
        $ticket = $slip->bookedTicket;
        [$trip, $drop, $date, $fare] = $this->resolveTransferTarget($ticket, $slip, $validated);
        $sameTripDropEdit = (int) $trip->id === (int) $ticket->trip_id;
        $seatMap = $this->transferSeatMapPayload(
            $ticket,
            $slip,
            $trip,
            $date,
            (int) $drop->id,
            $sameTripDropEdit
        );
        $quote = app(TicketTransferService::class)->quote(
            $validated['transfer_type'],
            $this->ticketFare($ticket, $slip),
            $fare['fare']
        );

        return response()->json($seatMap + [
            'same_trip_drop_edit' => $sameTripDropEdit,
            'before' => $this->transferBookingSummary($ticket, $slip),
            'after' => [
                'date' => $date,
                'date_display' => Carbon::parse($date)->format('M j, Y'),
                'time' => Carbon::parse($trip->schedule->start_from)->format('g:i A'),
                'trip_id' => $trip->id,
                'trip' => $trip->route?->name ?: $trip->title ?: 'Trip',
                'bus_type' => $trip->fleetType?->name ?: 'Bus',
                'pickup' => $ticket->pickup?->name,
                'drop' => $drop->name,
                'base_fare' => $fare['base_fare'],
                'fare' => $fare['fare'],
            ],
            'quote' => $quote,
        ]);
    }

    public function holdTransferSeat(Request $request, $slip)
    {
        $validated = $request->validate([
            'transfer_type' => 'required|in:passenger,management',
            'date' => 'required|date',
            'trip_id' => 'required|integer',
            'dropping_point' => 'required|integer',
            'seat' => 'required|string|max:30',
        ]);

        $result = DB::transaction(function () use ($slip, $validated) {
            $slip = $this->transferableSlip($slip, true);
            $ticket = $slip->bookedTicket;
            [$trip, $drop, $date] = $this->resolveTransferTarget($ticket, $slip, $validated, true);
            $seat = $this->validatedTransferSeat($trip, $ticket, $slip, $date, [$validated['seat']]);

            return app(TransferSeatHoldService::class)->create(
                auth('admin')->user(),
                $ticket,
                $slip,
                $trip,
                $date,
                (int) $ticket->pickup_point,
                (int) $drop->id,
                $seat
            );
        }, 3);

        return response()->json([
            'success' => true,
            'hold_token' => $result['token'],
            'seat' => $result['hold']->seat_no,
            'expires_at' => $result['hold']->expires_at->toIso8601String(),
            'expires_in_seconds' => TransferSeatHoldService::HOLD_MINUTES * 60,
            'message' => 'The selected seat is held for 15 minutes.',
        ]);
    }

    public function releaseTransferSeat(Request $request, $slip)
    {
        $validated = $request->validate([
            'hold_token' => 'required|string|size:64',
        ]);
        $slip = SlipSeriesNumber::findOrFail($slip);
        $released = app(TransferSeatHoldService::class)->release(
            $validated['hold_token'],
            auth('admin')->user(),
            $slip
        );

        return response()->json([
            'success' => true,
            'released' => $released,
        ]);
    }

    public function confirmTransfer(Request $request, $slip)
    {
        $validated = $request->validate([
            'transfer_type' => 'required|in:passenger,management',
            'date' => 'required|date',
            'trip_id' => 'required|integer',
            'dropping_point' => 'required|integer',
            'seats' => 'required|array|size:1',
            'seats.*' => 'required|string|max:30',
            'management_reason' => 'nullable|string|max:100',
            'passenger_reason' => 'nullable|string|max:1000',
            'payment_method' => 'nullable|string|max:100',
            'approval_remarks' => 'nullable|string|max:1000',
            'authorization_code' => 'required|string|max:100',
            'hold_token' => 'required|string|size:64',
        ]);
        $reason = $this->transferReason($validated);

        $authorizedBy = app(TransactionAuthorizationService::class)->authorize(
            $validated['authorization_code'],
            TransactionAuthorizationService::TRANSFER,
            $this->authorizationContextForSlip($slip, $reason)
        );

        $result = DB::transaction(function () use ($slip, $validated, $reason, $authorizedBy) {
            $slip = $this->transferableSlip($slip, true);
            $ticket = $slip->bookedTicket;
            [$trip, $drop, $date, $fare] = $this->resolveTransferTarget($ticket, $slip, $validated, true);
            $submittedSeats = array_values(array_unique($validated['seats']));
            $requestedSeat = $this->validatedTransferSeat($trip, $ticket, $slip, $date, $submittedSeats);
            $requestedSeats = [$requestedSeat];
            $hold = app(TransferSeatHoldService::class)->lockForConfirmation(
                $validated['hold_token'],
                auth('admin')->user(),
                $slip,
                $trip,
                $date,
                (int) $ticket->pickup_point,
                (int) $drop->id,
                $requestedSeat
            );

            $availability = $this->seatAvailability(
                $ticket,
                $trip,
                $date,
                true,
                collect([$slip]),
                (int) $ticket->pickup_point,
                (int) $drop->id,
                $validated['hold_token']
            );
            $unavailable = array_merge($availability['booked'], $availability['disabled_full']);
            $conflicts = array_values(array_intersect($requestedSeats, $unavailable));
            if ($conflicts) {
                throw ValidationException::withMessages([
                    'seats' => 'This seat is no longer available: ' . formatSeatLabel($conflicts),
                ]);
            }

            $quote = app(TicketTransferService::class)->quote(
                $validated['transfer_type'],
                $this->ticketFare($ticket, $slip),
                $fare['fare']
            );
            if ($quote['amount_due'] > 0 && blank($validated['payment_method'] ?? null)) {
                throw ValidationException::withMessages([
                    'payment_method' => 'Select how the passenger paid the upgrade fare difference.',
                ]);
            }

            if ($ticket->payment_record) {
                app(CashierTransactionRecorder::class)->recordSold($ticket->payment_record);
            }

            $history = $this->transferHistory(
                $ticket,
                $slip,
                $trip,
                $drop,
                $date,
                $requestedSeats[0],
                $fare,
                $quote,
                $validated['transfer_type']
            );
            $transferredTicket = $this->applyTransfer(
                $ticket,
                $slip,
                $trip,
                $drop,
                $date,
                $requestedSeats[0],
                $fare,
                $quote
            );
            $transferredSlip = SlipSeriesNumber::findOrFail($slip->id);

            app(CashierTransactionRecorder::class)->recordTransfer(
                $transferredTicket,
                collect([$transferredSlip]),
                (int) auth('admin')->id(),
                $quote['status'],
                $reason,
                Str::uuid()->toString(),
                $history,
                $quote['cash_adjustment'],
                $authorizedBy,
                $validated['approval_remarks'] ?? null,
                $validated['payment_method'] ?? null
            );

            app(TransferSeatHoldService::class)->consume($hold);

            return ['ticket' => $transferredTicket, 'quote' => $quote];
        });

        $message = match ($result['quote']['status']) {
            TicketTransferService::STATUS_UPGRADED => 'Ticket transferred and the fare difference was recorded as paid.',
            TicketTransferService::STATUS_DOWNGRADED => 'Ticket transferred. The original paid fare was retained and no refund was issued.',
            TicketTransferService::STATUS_MANAGEMENT_TRANSFERRED => $result['quote']['refund_amount'] > 0
                ? 'Management transfer completed and the fare difference was recorded as refunded.'
                : 'Management transfer completed with no passenger payment required.',
            default => 'Ticket transferred with no fare adjustment.',
        };

        return response()->json([
            'success' => true,
            'message' => $message,
            'status' => $result['quote']['status'],
            'print_url' => route('admin.trip.reservationSlip', $result['ticket']->id),
        ]);
    }

    private function transferableSlip($id, bool $lockForUpdate = false): SlipSeriesNumber
    {
        $slipQuery = SlipSeriesNumber::query()
            ->whereDoesntHave('refund')
            ->whereDoesntHave('cancellation')
            ->whereDoesntHave('voidRecord');

        if ($lockForUpdate) {
            $slipQuery->lockForUpdate();
        }

        $slip = $slipQuery->findOrFail($id);
        $ticketQuery = BookedTicket::query()
            ->booked()
            ->with([
                'trip.route',
                'trip.schedule',
                'trip.fleetType',
                'pickup',
                'drop',
                'user',
                'kiosk',
                'deposit.userDiscount',
                'paymentSourceDeposit.userDiscount',
                'slipSeriesNumbers',
                'activeSlipSeriesNumbers',
            ]);

        if ($lockForUpdate) {
            $ticketQuery->lockForUpdate();
        }

        $ticket = $ticketQuery->find($slip->booked_ticket_id);
        if (!$ticket) {
            throw ValidationException::withMessages([
                'ticket' => 'Only active paid tickets may be transferred.',
            ]);
        }

        $slip->setRelation('bookedTicket', $ticket);

        return $slip;
    }

    private function transferTripQuery(BookedTicket $ticket)
    {
        return Trip::active()
            ->whereNotIn('trip_status', [Status::TRIP_CANCELLED, Status::TRIP_DEPARTED, Status::TRIP_ARRIVED, Status::TRIP_BREAKDOWN])
            ->whereHas('schedule', fn ($query) => $query->where('status', Status::ENABLE))
            ->whereHas('route', fn ($query) => $query->where('status', Status::ENABLE))
            ->with(['route', 'schedule', 'fleetType'])
            ->withMin('schedule as earliest_start', 'start_from')
            ->orderBy('earliest_start')
            ->orderBy('id');
    }

    private function transferDropOptions(Trip $trip, BookedTicket $ticket, SlipSeriesNumber $slip, $counters = null)
    {
        $dropIds = $this->transferSelectableDropIds($trip, $ticket);
        $counters ??= Counter::active()->whereIn('id', $dropIds)->get()->keyBy(fn ($counter) => (string) $counter->id);

        return collect($dropIds)->map(function ($dropId) use ($trip, $ticket, $slip, $counters) {
            $counter = $counters->get((string) $dropId);
            $fare = $counter ? $this->transferFareDetails($trip, $ticket, $slip, (int) $dropId) : null;
            $routeStop = collect($trip->route?->stopDefinitions() ?? [])->first(
                fn (array $stop) => (int) $stop['counter_id'] === (int) $dropId
            );

            if (!$counter || !$fare) {
                return null;
            }

            return [
                'id' => (int) $counter->id,
                'name' => $counter->name,
                'km_post' => $routeStop['km_post'] ?? $counter->km_post,
                'base_fare' => $fare['base_fare'],
                'fare' => $fare['fare'],
            ];
        })->filter()->values();
    }

    private function transferSelectableDropIds(Trip $trip, BookedTicket $ticket): array
    {
        $dropIds = $this->transferDropIds($trip, (int) $ticket->pickup_point);

        if ((int) $trip->id !== (int) $ticket->trip_id) {
            return $dropIds;
        }

        return array_values(array_filter(
            $dropIds,
            fn (int $dropId) => $dropId !== (int) $ticket->dropping_point
        ));
    }

    private function transferDropIds(Trip $trip, int $pickupPoint): array
    {
        $stoppages = array_map('strval', array_values($trip->route?->stoppages ?? []));
        $start = array_search((string) $trip->start_from, $stoppages, true);
        $end = array_search((string) $trip->end_to, $stoppages, true);
        $pickup = array_search((string) $pickupPoint, $stoppages, true);

        if ($start === false || $end === false || $pickup === false || $start === $end) {
            return [];
        }

        if ($start < $end) {
            if ($pickup < $start || $pickup >= $end) {
                return [];
            }

            return array_map('intval', array_slice($stoppages, $pickup + 1, $end - $pickup));
        }

        if ($pickup > $start || $pickup <= $end) {
            return [];
        }

        $ids = [];
        for ($index = $pickup - 1; $index >= $end; $index--) {
            $ids[] = (int) $stoppages[$index];
        }

        return $ids;
    }

    private function resolveTransferTarget(
        BookedTicket $ticket,
        SlipSeriesNumber $slip,
        array $data,
        bool $lockForUpdate = false
    ): array {
        $date = Carbon::parse($data['date'])->format('Y-m-d');
        $tripQuery = $this->transferTripQuery($ticket);
        if ($lockForUpdate) {
            $tripQuery->lockForUpdate();
        }
        $trip = $tripQuery->find($data['trip_id']);
        if (!$trip) {
            throw ValidationException::withMessages([
                'trip_id' => 'The selected trip is no longer available. Refresh the transfer options and try again.',
            ]);
        }
        $originalDate = Carbon::parse($ticket->date_of_journey)->format('Y-m-d');
        $sameTrip = (int) $trip->id === (int) $ticket->trip_id;

        if ($sameTrip && $date !== $originalDate) {
            throw ValidationException::withMessages([
                'date' => 'The travel date cannot be changed when editing only the dropping point.',
            ]);
        }

        if (!app(RebookingPolicy::class)->isOperational($trip)) {
            throw ValidationException::withMessages([
                'trip_id' => 'The selected trip is no longer available.',
            ]);
        }

        if (!$sameTrip) {
            if (Carbon::parse($date)->isBefore(today())) {
                throw ValidationException::withMessages([
                    'date' => 'Select today or a future travel date.',
                ]);
            }

            if (Carbon::parse($date)->isAfter(now()->addDays(getAllowedAdvanceBookingDays(true))->endOfDay())) {
                throw ValidationException::withMessages([
                    'date' => 'The travel date exceeds the allowed advance-booking period.',
                ]);
            }

            app(RebookingPolicy::class)->assertAdminTargetTrip($trip, $date);

            $dayOff = array_map('intval', $trip->day_off ?? []);
            if (in_array((int) Carbon::parse($date)->format('w'), $dayOff, true)) {
                throw ValidationException::withMessages([
                    'date' => 'The selected trip is not available on ' . Carbon::parse($date)->format('l') . '.',
                ]);
            }
        }

        $drop = $this->activeTransferDrop((int) $data['dropping_point']);
        $validDropIds = $this->transferDropIds($trip, (int) $ticket->pickup_point);
        if (!in_array((int) $drop->id, $validDropIds, true)) {
            throw ValidationException::withMessages([
                'dropping_point' => 'The selected dropping point is not available after this ticket\'s pickup point.',
            ]);
        }

        if ($sameTrip && (int) $drop->id === (int) $ticket->dropping_point) {
            throw ValidationException::withMessages([
                'dropping_point' => 'Select a different dropping point when keeping the current trip.',
            ]);
        }

        $fare = $this->transferFareDetails($trip, $ticket, $slip, (int) $drop->id);
        if (!$fare) {
            throw ValidationException::withMessages([
                'dropping_point' => 'No fare is configured for the selected trip and dropping point.',
            ]);
        }

        return [$trip, $drop, $date, $fare];
    }

    private function activeTransferDrop(int $dropId): Counter
    {
        $drop = Counter::active()->find($dropId);

        if (!$drop) {
            throw ValidationException::withMessages([
                'dropping_point' => 'The selected dropping point is no longer available. Refresh the transfer options and try again.',
            ]);
        }

        return $drop;
    }

    private function transferFareDetails(
        Trip $trip,
        BookedTicket $ticket,
        SlipSeriesNumber $slip,
        int $dropPoint
    ): ?array {
        $baseFare = $this->fareForSegment($trip, (int) $ticket->pickup_point, $dropPoint);
        if ($baseFare === null) {
            return null;
        }

        $passenger = app(TicketPassengerResolver::class)->forSeat($ticket, (string) $slip->seat);
        $percentage = (float) ($passenger['entry']['discount_percentage'] ?? 0);
        if ($percentage <= 0 && strcasecmp((string) $passenger['type'], 'Regular') !== 0) {
            $percentage = (float) ($ticket->payment_record?->userDiscount?->percentage ?? 0);
        }
        $fare = $percentage > 0
            ? app(FareDiscountService::class)->discountedFare($baseFare, $percentage)
            : $baseFare;

        return [
            'base_fare' => round($baseFare, 2),
            'discount_percentage' => round($percentage, 2),
            'discount_amount' => round(max($baseFare - $fare, 0), 2),
            'fare' => round($fare, 2),
        ];
    }

    private function transferSeatMapPayload(
        BookedTicket $ticket,
        SlipSeriesNumber $slip,
        Trip $trip,
        string $date,
        int $dropPoint,
        bool $preselectCurrentSeat = false
    ): array {
        $availability = $this->seatAvailability(
            $ticket,
            $trip,
            $date,
            false,
            collect([$slip]),
            (int) $ticket->pickup_point,
            $dropPoint
        );
        $seatLayout = app(SeatLayoutService::class)->layout($trip->fleetType, [
            'booked' => $availability['booked'],
            'walk_in_only' => $availability['priority_restricted'],
        ]);
        $fleetType = $trip->fleetType;
        $selectedSeats = $preselectCurrentSeat
            ? app(SeatLayoutService::class)->canonicalizeSeats($trip->fleetType, [(string) $slip->seat])
            : [];

        return [
            'html' => view('templates.basic.partials.seat_layout', compact('fleetType', 'seatLayout'))->render(),
            'booked_seats' => $availability['booked'],
            'disabled_seats' => $availability['disabled'],
            'required_seats' => 1,
            'selected_seats' => $selectedSeats,
        ];
    }

    private function fareForSegment(Trip $trip, int $pickupPoint, int $dropPoint): ?float
    {
        $price = $trip->relationLoaded('ticketPrice')
            ? $trip->ticketPrice
            : TicketPrice::where('fleet_type_id', $trip->fleet_type_id)
                ->where('vehicle_route_id', $trip->vehicle_route_id)
                ->with('prices')
                ->first();

        if (!$price) {
            return null;
        }

        $price->loadMissing('prices');
        $segment = [(string) $pickupPoint, (string) $dropPoint];
        foreach ($price->prices as $segmentPrice) {
            $pricedSegment = array_map('strval', $segmentPrice->source_destination ?? []);
            if ($pricedSegment === $segment || $pricedSegment === array_reverse($segment)) {
                return (float) $segmentPrice->price;
            }
        }

        return null;
    }

    private function transferBookingSummary(BookedTicket $ticket, SlipSeriesNumber $slip): array
    {
        $passenger = $this->ticketPassenger($ticket, $slip);

        return [
            'id' => $ticket->id,
            'pnr' => $ticket->pnr_number,
            'reference' => (string) $slip->id,
            'passenger_name' => $passenger['name'],
            'passenger_type' => $passenger['type'],
            'date' => Carbon::parse($ticket->date_of_journey)->format('Y-m-d'),
            'date_display' => Carbon::parse($ticket->date_of_journey)->format('M j, Y'),
            'time' => Carbon::parse($ticket->trip->schedule->start_from)->format('g:i A'),
            'trip_id' => $ticket->trip_id,
            'trip' => $ticket->trip?->route?->name ?: $ticket->trip?->title ?: 'Trip',
            'bus_type' => $ticket->trip?->fleetType?->name ?: 'Bus',
            'pickup_id' => (int) $ticket->pickup_point,
            'drop_id' => (int) $ticket->dropping_point,
            'pickup' => $ticket->pickup?->name,
            'drop' => $ticket->drop?->name,
            'seat' => $slip->seat,
            'fare' => $this->ticketFare($ticket, $slip),
        ];
    }

    private function transferReasons(): array
    {
        return [
            'Higher Fare',
            'Lower Fare',
            'Different Route',
            'Bus Class Change',
            'Operational Adjustment',
            'Passenger Request',
        ];
    }

    private function transferReason(array $data): string
    {
        $reason = trim((string) ($data['management_reason'] ?? ''));
        if (!in_array($reason, $this->transferReasons(), true)) {
            throw ValidationException::withMessages([
                'management_reason' => 'Select a valid transfer reason.',
            ]);
        }

        $details = trim((string) ($data['passenger_reason'] ?? ''));
        if ($reason === 'Passenger Request' && $details !== '') {
            return $reason . ': ' . $details;
        }

        return $reason;
    }

    private function transferHistory(
        BookedTicket $ticket,
        SlipSeriesNumber $slip,
        Trip $newTrip,
        Counter $newDrop,
        string $newDate,
        string $newSeat,
        array $fare,
        array $quote,
        string $type
    ): array {
        $previousDate = Carbon::parse($ticket->date_of_journey)->format('Y-m-d');

        return [
            'type' => $type,
            'status' => $quote['status'],
            'previous' => [
                'trip_id' => $ticket->trip_id,
                'trip' => $ticket->trip?->route?->name ?: $ticket->trip?->title ?: 'Trip',
                'trip_class' => $ticket->trip?->fleetType?->name,
                'journey_date' => $previousDate,
                'departure_at' => Carbon::parse($previousDate . ' ' . $ticket->trip->schedule->start_from)->toIso8601String(),
                'seat' => $slip->seat,
                'pickup' => $ticket->pickup?->name,
                'drop_off' => $ticket->drop?->name,
                'km_post' => $ticket->drop?->km_post,
                'fare' => $quote['original_fare'],
            ],
            'new' => [
                'trip_id' => $newTrip->id,
                'trip' => $newTrip->route?->name ?: $newTrip->title ?: 'Trip',
                'trip_class' => $newTrip->fleetType?->name,
                'journey_date' => $newDate,
                'departure_at' => Carbon::parse($newDate . ' ' . $newTrip->schedule->start_from)->toIso8601String(),
                'seat' => $newSeat,
                'pickup' => $ticket->pickup?->name,
                'drop_off' => $newDrop->name,
                'km_post' => $newDrop->km_post,
                'base_fare' => $fare['base_fare'],
                'calculated_fare' => $fare['fare'],
                'fare' => $quote['final_fare'],
            ],
            'amount_due' => $quote['amount_due'],
            'refund_amount' => $quote['refund_amount'],
            'cash_adjustment' => $quote['cash_adjustment'],
        ];
    }

    private function applyTransfer(
        BookedTicket $ticket,
        SlipSeriesNumber $slip,
        Trip $trip,
        Counter $drop,
        string $date,
        string $seat,
        array $fare,
        array $quote
    ): BookedTicket {
        $ticket->loadMissing('activeSlipSeriesNumbers');
        $isPartial = $ticket->activeSlipSeriesNumbers->count() > 1;
        $oldSeat = (string) $slip->seat;

        if ($isPartial) {
            $newTicket = $ticket->replicate();
            $this->fillTransferredTicketDetails($newTicket, $ticket, $trip, $drop, $date, $seat, $quote);
            $newTicket->passenger_manifest = null;
            $newTicket->payment_source_deposit_id = $ticket->payment_record?->id;
            $newTicket->save();

            $slip->booked_ticket_id = $newTicket->id;
            $slip->seat = $seat;
            $slip->save();

            $this->movePassengerManifest($ticket, $newTicket, [$oldSeat], [$seat]);
            $this->updateTransferredManifestFare($newTicket, $seat, $fare, $quote['final_fare']);
            $this->syncTicketSeats($ticket);
            $this->syncRebookingFlag($ticket);

            return $newTicket->fresh([
                'trip.route', 'trip.schedule', 'trip.fleetType', 'pickup', 'drop',
                'user', 'kiosk', 'activeSlipSeriesNumbers', 'slipSeriesNumbers',
                'deposit.userDiscount', 'paymentSourceDeposit.userDiscount',
            ]);
        }

        $slip->seat = $seat;
        $slip->save();
        $this->fillTransferredTicketDetails($ticket, $ticket, $trip, $drop, $date, $seat, $quote);
        $this->replacePassengerManifestSeats($ticket, [$oldSeat], [$seat]);
        $this->updateTransferredManifestFare($ticket, $seat, $fare, $quote['final_fare']);
        $ticket->save();

        return $ticket->fresh([
            'trip.route', 'trip.schedule', 'trip.fleetType', 'pickup', 'drop',
            'user', 'kiosk', 'activeSlipSeriesNumbers', 'slipSeriesNumbers',
            'deposit.userDiscount', 'paymentSourceDeposit.userDiscount',
        ]);
    }

    private function fillTransferredTicketDetails(
        BookedTicket $target,
        BookedTicket $source,
        Trip $trip,
        Counter $drop,
        string $date,
        string $seat,
        array $quote
    ): void {
        $target->trip_id = $trip->id;
        $target->source_destination = [(int) $source->pickup_point, (int) $drop->id];
        $target->dropping_point = $drop->id;
        $target->date_of_journey = $date;
        $target->seats = [$seat];
        $target->ticket_count = 1;
        $target->unit_price = $quote['final_fare'];
        $target->sub_total = $quote['final_fare'];
    }

    private function updateTransferredManifestFare(
        BookedTicket $ticket,
        string $seat,
        array $fare,
        float $finalFare
    ): void {
        $manifest = collect($ticket->passenger_manifest ?? [])->map(function ($entry) use ($seat, $fare, $finalFare) {
            $entry = is_array($entry) ? $entry : (array) $entry;
            if (strcasecmp(trim((string) ($entry['seat'] ?? '')), trim($seat)) !== 0) {
                return $entry;
            }

            $entry['base_fare'] = $fare['base_fare'];
            $entry['discount_percentage'] = $fare['discount_percentage'];
            $entry['discount_amount'] = $fare['discount_amount'];
            $entry['fare'] = round($finalFare, 2);

            return $entry;
        })->values()->all();

        if ($manifest) {
            $ticket->passenger_manifest = $manifest;
            $ticket->save();
        }
    }

    private function rebookingTicket($id, ?int $slipId = null, bool $lockForUpdate = false)
    {
        $ticketId = (int) $id;

        if ($slipId) {
            $slipQuery = SlipSeriesNumber::query()
                ->whereDoesntHave('refund')
                ->whereDoesntHave('cancellation')
                ->whereDoesntHave('voidRecord')
                ->whereKey($slipId);

            if ($lockForUpdate) {
                $slipQuery->lockForUpdate();
            }

            $ticketId = (int) $slipQuery->value('booked_ticket_id');

            if (!$ticketId) {
                throw ValidationException::withMessages([
                    'slip_id' => 'The selected reference number is no longer active for rebooking.',
                ]);
            }
        }

        $query = BookedTicket::query()
            ->whereIn('status', [Status::BOOKED_APPROVED, Status::BOOKED_PENDING])
            ->with([
                'trip.route',
                'trip.schedule',
                'trip.fleetType',
                'pickup',
                'drop',
                'slipSeriesNumbers',
                'activeSlipSeriesNumbers',
                'deposit.userDiscount',
                'paymentSourceDeposit.userDiscount',
                'user',
            ]);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($ticketId);
    }

    private function rebookingSlips(BookedTicket $ticket, ?int $slipId = null)
    {
        $slips = $ticket->activeSlipSeriesNumbers->values();

        if ((int) $ticket->status === Status::BOOKED_PENDING && $slips->isEmpty()) {
            if ($slipId) {
                throw ValidationException::withMessages([
                    'slip_id' => 'Pending bookings do not have a confirmed reference number yet.',
                ]);
            }

            return collect();
        }

        if (!$slipId) {
            return $slips;
        }

        $slip = $slips->firstWhere('id', $slipId);

        if (!$slip) {
            throw ValidationException::withMessages([
                'slip_id' => 'The selected reference number is not active for this booking.',
            ]);
        }

        return collect([$slip]);
    }

    private function assertAdminRebookingEligible(BookedTicket $ticket, $targetSlips): array
    {
        $slipIds = collect($targetSlips)->pluck('id')->filter()->values();
        $historyQuery = CashierTransactionEvent::query()
            ->where('status', 'Rebooked');

        if ($slipIds->isNotEmpty()) {
            $historyQuery->whereIn('slip_series_number_id', $slipIds);
        } else {
            $historyQuery->where('booked_ticket_id', $ticket->id)
                ->whereNull('slip_series_number_id');
        }

        $originalDeparture = $historyQuery
            ->orderBy('processed_at')
            ->orderBy('id')
            ->get(['snapshot'])
            ->map(function (CashierTransactionEvent $event) {
                $snapshot = $event->snapshot ?: [];
                $history = $snapshot['rebooking'] ?? [];
                $value = $history['original_departure_at']
                    ?? $history['previous']['departure_at']
                    ?? null;

                if (!$value) {
                    return null;
                }

                try {
                    return Carbon::parse($value);
                } catch (\Throwable $exception) {
                    return null;
                }
            })
            ->filter()
            ->sortBy(fn (Carbon $departure) => $departure->timestamp)
            ->first();

        return app(RebookingPolicy::class)->assertAdminEligible(
            $ticket,
            $originalDeparture
        );
    }

    private function resolveRebookingTarget(BookedTicket $ticket, array $data, bool $lockForUpdate = false): array
    {
        $type = $data['type'];
        $date = $type === 'change_seat'
            ? Carbon::parse($ticket->date_of_journey)->format('Y-m-d')
            : Carbon::parse($data['date'])->format('Y-m-d');
        $trip = $ticket->trip;

        if ($type === 'new_trip') {
            $tripQuery = Trip::active()
                ->whereNotIn('trip_status', [Status::TRIP_CANCELLED, Status::TRIP_DEPARTED, Status::TRIP_ARRIVED, Status::TRIP_BREAKDOWN])
                ->whereHas('schedule', fn ($query) => $query->where('status', Status::ENABLE))
                ->with(['route', 'schedule', 'fleetType']);
            if ($lockForUpdate) {
                $tripQuery->lockForUpdate();
            }
            $trip = $tripQuery->findOrFail($data['trip_id']);
            $fare = $this->fareForTrip($trip, $ticket);
            app(RebookingPolicy::class)->assertReplacementTrip($ticket, $trip, $date);

            if (!$this->tripSupportsBooking($trip, $ticket)) {
                throw ValidationException::withMessages([
                    'trip_id' => 'The selected trip does not contain the original pickup and drop-off stoppages in the correct order.',
                ]);
            }

            if ($fare === null || abs($fare - (float) $ticket->unit_price) >= 0.01) {
                throw ValidationException::withMessages([
                    'trip_id' => 'The selected trip fare must match the original booking fare.',
                ]);
            }
        }

        if ($lockForUpdate && $type !== 'new_trip') {
            $trip = Trip::with(['route', 'schedule', 'fleetType'])
                ->lockForUpdate()
                ->findOrFail($trip->id);
        }

        if (Carbon::parse($date)->isAfter(now()->addDays(getAllowedAdvanceBookingDays(true))->endOfDay())) {
            throw ValidationException::withMessages([
                'date' => 'The travel date exceeds the allowed advance-booking period.',
            ]);
        }

        app(RebookingPolicy::class)->assertAdminTargetTrip($trip, $date);

        $dayOff = array_map('intval', $trip->day_off ?? []);
        if (in_array((int) Carbon::parse($date)->format('w'), $dayOff, true)) {
            throw ValidationException::withMessages([
                'date' => 'The selected trip is not available on ' . Carbon::parse($date)->format('l') . '.',
            ]);
        }

        return [$trip, $date];
    }

    private function tripSupportsBooking(Trip $trip, BookedTicket $ticket): bool
    {
        $stoppages = array_map('strval', array_values($trip->route->stoppages ?? []));
        $start = array_search((string) $trip->start_from, $stoppages, true);
        $end = array_search((string) $trip->end_to, $stoppages, true);
        $pickup = array_search((string) $ticket->pickup_point, $stoppages, true);
        $drop = array_search((string) $ticket->dropping_point, $stoppages, true);

        if ($start === false || $end === false || $pickup === false || $drop === false) {
            return false;
        }

        if ($start < $end) {
            return $pickup >= $start && $drop <= $end && $pickup < $drop;
        }

        return $pickup <= $start && $drop >= $end && $pickup > $drop;
    }

    private function fareForTrip(Trip $trip, BookedTicket $ticket): ?float
    {
        return $this->fareForSegment(
            $trip,
            (int) $ticket->pickup_point,
            (int) $ticket->dropping_point
        );
    }

    private function rebookingSeatCount(BookedTicket $ticket, $targetSlips): int
    {
        $slips = collect($targetSlips);

        return $slips->isNotEmpty()
            ? $slips->count()
            : count((array) ($ticket->seats ?? []));
    }

    private function rebookingSeats(BookedTicket $ticket, $targetSlips)
    {
        $slips = collect($targetSlips);

        return $slips->isNotEmpty()
            ? $slips->pluck('seat')->values()
            : collect($ticket->seats ?? [])->values();
    }

    private function rebookingHistory(
        BookedTicket $ticket,
        $targetSlips,
        Trip $newTrip,
        string $newDate,
        array $newSeats,
        ?array $eligibility = null
    ): array {
        $ticket->loadMissing(['trip.route', 'trip.schedule', 'trip.fleetType', 'drop']);
        $newTrip->loadMissing(['route', 'schedule', 'fleetType']);
        $slips = collect($targetSlips)->values();
        $oldSeats = $this->rebookingSeats($ticket, $slips)->all();
        $previousSeatsByReference = [];
        $newSeatsByReference = [];

        foreach ($slips as $index => $slip) {
            $previousSeatsByReference[(string) $slip->id] = $slip->seat;
            $newSeatsByReference[(string) $slip->id] = $newSeats[$index] ?? null;
        }

        $previousDate = Carbon::parse($ticket->date_of_journey)->format('Y-m-d');
        $previousDeparture = $eligibility['departure_at']
            ?? Carbon::parse($previousDate . ' ' . $ticket->trip->schedule->start_from);
        $originalDeparture = $eligibility['original_departure_at'] ?? $previousDeparture;
        $newDeparture = Carbon::parse($newDate . ' ' . $newTrip->schedule->start_from);

        $history = [
            'original_departure_at' => $originalDeparture->toIso8601String(),
            'previous' => [
                'trip_id' => $ticket->trip_id,
                'route_id' => $ticket->trip?->vehicle_route_id,
                'trip' => $ticket->trip?->route?->name ?: $ticket->trip?->title ?: 'Trip',
                'trip_class' => $ticket->trip?->fleetType?->name,
                'journey_date' => $previousDate,
                'departure_at' => $previousDeparture->toIso8601String(),
                'pickup_point' => $ticket->pickup_point,
                'dropping_point' => $ticket->dropping_point,
                'fare' => round((float) $ticket->unit_price, 2),
                'seats' => $oldSeats,
                'seats_by_reference' => $previousSeatsByReference,
                'drop_off' => $ticket->drop?->name,
                'km_post' => $ticket->drop?->km_post,
            ],
            'new' => [
                'trip_id' => $newTrip->id,
                'route_id' => $newTrip->vehicle_route_id,
                'trip' => $newTrip->route?->name ?: $newTrip->title ?: 'Trip',
                'trip_class' => $newTrip->fleetType?->name,
                'journey_date' => Carbon::parse($newDate)->format('Y-m-d'),
                'departure_at' => $newDeparture->toIso8601String(),
                'pickup_point' => $ticket->pickup_point,
                'dropping_point' => $ticket->dropping_point,
                'fare' => round((float) $ticket->unit_price, 2),
                'seats' => array_values($newSeats),
                'seats_by_reference' => $newSeatsByReference,
                'drop_off' => $ticket->drop?->name,
                'km_post' => $ticket->drop?->km_post,
            ],
        ];

        if ($eligibility) {
            $history['after_departure'] = (bool) $eligibility['after_original_departure'];
            $history['after_current_departure'] = (bool) $eligibility['after_departure'];
            $history['grace_ends_at'] = $eligibility['grace_ends_at']->toIso8601String();
        }

        return $history;
    }

    private function rebookingTransactionStatus(array $history): ?string
    {
        $previous = $history['previous'] ?? [];
        $new = $history['new'] ?? [];
        $bookingFields = [
            'trip_id',
            'route_id',
            'trip',
            'trip_class',
            'journey_date',
            'departure_at',
            'pickup_point',
            'dropping_point',
            'drop_off',
            'km_post',
            'fare',
        ];

        foreach ($bookingFields as $field) {
            if ((string) ($previous[$field] ?? '') !== (string) ($new[$field] ?? '')) {
                return CashierTransactionEvent::STATUS_REBOOKED;
            }
        }

        $previousSeats = !empty($previous['seats_by_reference'])
            ? $previous['seats_by_reference']
            : ($previous['seats'] ?? []);
        $newSeats = !empty($new['seats_by_reference'])
            ? $new['seats_by_reference']
            : ($new['seats'] ?? []);

        return $previousSeats !== $newSeats
            ? CashierTransactionEvent::STATUS_SEAT_CHANGED
            : null;
    }

    private function applyRebooking(BookedTicket $ticket, $targetSlips, Trip $trip, string $date, array $requestedSeats): BookedTicket
    {
        $targetSlips = collect($targetSlips)->values();
        $allActiveSlips = $ticket->activeSlipSeriesNumbers->values();
        $originalTicketDate = Carbon::parse($ticket->date_of_journey)->format('Y-m-d');
        $isPartial = $targetSlips->count() < $allActiveSlips->count();
        $movesTripOrDate = (int) $trip->id !== (int) $ticket->trip_id || $date !== $originalTicketDate;
        $oldSeats = $this->rebookingSeats($ticket, $targetSlips)->all();

        if ($targetSlips->isEmpty()) {
            $ticket->trip_id = $trip->id;
            $ticket->date_of_journey = $date;
            $ticket->seats = $requestedSeats;
            $ticket->ticket_count = count($requestedSeats);
            $ticket->sub_total = count($requestedSeats) * (float) $ticket->unit_price;
            if ($movesTripOrDate) {
                $ticket->is_rebooked = 1;
            }
            $this->replacePassengerManifestSeats($ticket, $oldSeats, $requestedSeats);
            $ticket->sub_total = $ticket->fareSummary()['fare'];
            $ticket->save();

            return $ticket->fresh([
                'trip.route',
                'trip.schedule',
                'trip.fleetType',
                'pickup',
                'drop',
                'activeSlipSeriesNumbers',
                'deposit.userDiscount',
                'paymentSourceDeposit.userDiscount',
            ]);
        }

        if ($isPartial && $movesTripOrDate) {
            $paymentRecord = $ticket->payment_record;
            $newTicket = $ticket->replicate();
            $newTicket->trip_id = $trip->id;
            $newTicket->date_of_journey = $date;
            $newTicket->seats = $requestedSeats;
            $newTicket->ticket_count = count($requestedSeats);
            $newTicket->sub_total = count($requestedSeats) * (float) $ticket->unit_price;
            $newTicket->passenger_manifest = null;
            $newTicket->is_rebooked = 1;
            $newTicket->payment_source_deposit_id = $paymentRecord?->id;
            $newTicket->save();

            foreach ($targetSlips as $index => $slip) {
                $slip->booked_ticket_id = $newTicket->id;
                $slip->seat = $requestedSeats[$index];
                $slip->save();
            }

            $this->movePassengerManifest($ticket, $newTicket, $oldSeats, $requestedSeats);

            $newTicket->sub_total = $newTicket->fareSummary()['fare'];
            $newTicket->save();

            $this->syncTicketSeats($ticket);
            $this->syncRebookingFlag($ticket);

            return $newTicket->load([
                'trip.route',
                'trip.schedule',
                'trip.fleetType',
                'pickup',
                'drop',
                'activeSlipSeriesNumbers',
                'deposit.userDiscount',
                'paymentSourceDeposit.userDiscount',
            ]);
        }

        foreach ($targetSlips as $index => $slip) {
            $slip->seat = $requestedSeats[$index];
            $slip->save();
        }

        $ticket->trip_id = $trip->id;
        $ticket->date_of_journey = $date;
        if ($movesTripOrDate) {
            $ticket->is_rebooked = 1;
        }
        $this->replacePassengerManifestSeats($ticket, $oldSeats, $requestedSeats);
        $this->syncTicketSeats($ticket);

        return $ticket->fresh([
            'trip.route',
            'trip.schedule',
            'trip.fleetType',
            'pickup',
            'drop',
            'activeSlipSeriesNumbers',
            'deposit.userDiscount',
            'paymentSourceDeposit.userDiscount',
        ]);
    }

    private function syncTicketSeats(BookedTicket $ticket): void
    {
        $seats = $ticket->slipSeriesNumbers()
            ->whereDoesntHave('refund')
            ->whereDoesntHave('cancellation')
            ->whereDoesntHave('voidRecord')
            ->pluck('seat')
            ->values()
            ->all();

        $ticket->seats = $seats;
        $ticket->ticket_count = count($seats);
        $resolver = app(TicketPassengerResolver::class);
        $ticket->sub_total = collect($seats)->sum(function ($seat) use ($ticket, $resolver) {
            $passenger = $resolver->forSeat($ticket, (string) $seat);

            return (float) ($passenger['entry']['fare'] ?? $ticket->unit_price);
        });
        $ticket->save();
    }

    private function syncRebookingFlag(BookedTicket $ticket): void
    {
        $ticket->is_rebooked = $ticket->slipSeriesNumbers()
            ->whereHas('transactionEvents', fn ($query) => $query->where('status', 'Rebooked'))
            ->exists();
        $ticket->save();
    }

    private function movePassengerManifest(BookedTicket $sourceTicket, BookedTicket $targetTicket, array $oldSeats, array $newSeats): void
    {
        $manifest = collect(
            $sourceTicket->passenger_manifest
                ?: ($sourceTicket->payment_record?->userDiscount?->passenger_manifest ?: [])
        );

        if ($manifest->isEmpty()) {
            return;
        }

        [$moving, $remaining] = $this->partitionManifestBySeats($manifest, $oldSeats, $newSeats);
        $sourceTicket->passenger_manifest = $remaining ?: null;
        $sourceTicket->save();
        $targetTicket->passenger_manifest = $moving ?: null;
        $targetTicket->save();
    }

    private function replacePassengerManifestSeats(BookedTicket $ticket, array $oldSeats, array $newSeats): void
    {
        $manifest = collect(
            $ticket->passenger_manifest
                ?: ($ticket->payment_record?->userDiscount?->passenger_manifest ?: [])
        );

        if ($manifest->isEmpty()) {
            return;
        }

        [$updated, $unchanged] = $this->partitionManifestBySeats($manifest, $oldSeats, $newSeats);
        $ticket->passenger_manifest = array_values(array_merge($unchanged, $updated));
        $ticket->save();
    }

    private function partitionManifestBySeats($manifest, array $oldSeats, array $newSeats): array
    {
        $moving = [];
        $remaining = [];
        $seatLookup = array_flip($oldSeats);

        foreach ($manifest as $entry) {
            $entry = is_array($entry) ? $entry : (array) $entry;
            $seat = $entry['seat'] ?? null;

            if ($seat !== null && array_key_exists($seat, $seatLookup)) {
                $entry['seat'] = $newSeats[$seatLookup[$seat]] ?? $seat;
                $moving[] = $entry;
                continue;
            }

            $remaining[] = $entry;
        }

        return [$moving, $remaining];
    }

    private function seatAvailability(
        BookedTicket $ticket,
        Trip $trip,
        string $date,
        bool $lock = false,
        $targetSlips = null,
        ?int $pickupPoint = null,
        ?int $droppingPoint = null,
        ?string $excludeTransferHoldToken = null
    ): array
    {
        $seatConflicts = app(SeatConflictService::class);
        $booked = collect($seatConflicts->unavailableSeats(
            $trip,
            $date,
            $pickupPoint ?? (int) $ticket->pickup_point,
            $droppingPoint ?? (int) $ticket->dropping_point,
            $ticket->id,
            $lock,
            $excludeTransferHoldToken
        ));
        $targetSlipIds = collect($targetSlips ?: $ticket->activeSlipSeriesNumbers)->pluck('id')->all();
        $ticketDate = Carbon::parse($ticket->date_of_journey)->format('Y-m-d');

        if ((int) $trip->id === (int) $ticket->trip_id && $date === $ticketDate) {
            $booked = $booked->merge(
                $ticket->activeSlipSeriesNumbers
                    ->whereNotIn('id', $targetSlipIds)
                    ->pluck('seat')
            );
        }

        $booked = $seatConflicts->normalizeSeats($booked->all());
        $disabled = array_values((array) ($trip->fleetType->disabled_seats ?? []));
        $disabledFull = $this->disabledSeatIdentifiers($trip, $disabled);
        $priorityRestricted = app(\App\Services\PrioritySeatAccessService::class)
            ->restrictedSeatIds($trip, $date, true);

        if ((int) $trip->id === (int) $ticket->trip_id && $date === $ticketDate) {
            $currentTargetSeats = collect($targetSlips ?: $ticket->activeSlipSeriesNumbers)
                ->pluck('seat')
                ->map(fn ($seat) => (string) $seat)
                ->all();
            $priorityRestricted = array_values(array_diff($priorityRestricted, $currentTargetSeats));
        }
        $disabledFull = array_values(array_unique(array_merge($disabledFull, $priorityRestricted)));

        return [
            'booked' => $booked,
            'disabled' => $disabled,
            'disabled_full' => $disabledFull,
            'priority_restricted' => $priorityRestricted,
        ];
    }

    private function validatedTransferSeat(
        Trip $trip,
        BookedTicket $ticket,
        SlipSeriesNumber $slip,
        string $date,
        array $submittedSeats
    ): string {
        $requestedSeats = app(SeatLayoutService::class)->canonicalizeSeats($trip->fleetType, $submittedSeats);

        if (count($requestedSeats) !== 1 || count($requestedSeats) !== count($submittedSeats)) {
            throw ValidationException::withMessages([
                'seat' => 'Select one valid seat from the new trip seat map.',
            ]);
        }

        $seat = $requestedSeats[0];
        if (in_array($seat, app(SeatLayoutService::class)->disabledSeatIds($trip->fleetType), true)) {
            throw ValidationException::withMessages([
                'seat' => 'The selected seat is disabled for this bus.',
            ]);
        }

        $priorityRestricted = app(\App\Services\PrioritySeatAccessService::class)
            ->restrictedSeatIds($trip, $date, true);
        $currentSeat = app(SeatLayoutService::class)
            ->canonicalizeSeats($trip->fleetType, [(string) $slip->seat])[0] ?? (string) $slip->seat;
        $sameTripAndDate = (int) $trip->id === (int) $ticket->trip_id
            && Carbon::parse($ticket->date_of_journey)->isSameDay($date);

        if (in_array($seat, $priorityRestricted, true)
            && !($sameTripAndDate && $seat === $currentSeat)) {
            throw ValidationException::withMessages([
                'seat' => 'Priority Seats are currently unavailable for walk-in transactions.',
            ]);
        }

        if ((int) $trip->id === (int) $ticket->trip_id) {
            if ($seat !== $currentSeat) {
                throw ValidationException::withMessages([
                    'seat' => 'The seat cannot be changed when editing only the dropping point.',
                ]);
            }
        }

        return $seat;
    }

    private function disabledSeatIdentifiers(Trip $trip, array $disabledSeats): array
    {
        $identifiers = [];

        foreach ($trip->fleetType->deck_seats ?? [] as $deckIndex => $seatCount) {
            foreach ($disabledSeats as $seat) {
                $identifiers[] = ($deckIndex + 1) . '-' . strtoupper(trim((string) $seat));
            }
        }

        return array_values(array_unique($identifiers));
    }

    private function bookingSummary(BookedTicket $ticket, ?Trip $trip = null, ?string $date = null, $slips = null): array
    {
        $deposit = $ticket->payment_record;
        $trip ??= $ticket->trip;
        $date ??= Carbon::parse($ticket->date_of_journey)->format('Y-m-d');
        $slips = collect($slips ?? $ticket->activeSlipSeriesNumbers)->values();
        $selectedSeats = $slips->isNotEmpty()
            ? $slips->pluck('seat')->all()
            : array_values((array) ($ticket->seats ?? []));
        $passengers = collect($ticket->passenger_manifest ?? [])
            ->filter(fn ($passenger) => in_array($passenger['seat'] ?? null, $selectedSeats, true))
            ->values();
        $passengerName = $passengers->pluck('name')->filter()->implode(', ')
            ?: $deposit?->userDiscount?->passenger_name
            ?: $ticket->user?->fullname
            ?: 'Guest';
        $passengerType = $passengers->isNotEmpty()
            ? $passengers->map(function ($passenger) {
                return ($passenger['passenger_type'] ?? 'regular') === 'discounted'
                    ? ($passenger['discount_name'] ?? 'Discounted')
                    : 'Regular';
            })->unique()->implode(', ')
            : getPassengerType($deposit);

        return [
            'id' => $ticket->id,
            'pnr' => $ticket->pnr_number,
            'reference' => $slips->pluck('id')->filter()->implode(', '),
            'date' => $date,
            'date_display' => Carbon::parse($date)->format('Y-m-d'),
            'time' => Carbon::parse($trip->schedule->start_from)->format('g:i A'),
            'bus_type' => $trip->fleetType->name,
            'route' => $ticket->pickup->name . ' via ' . $ticket->drop->name,
            'seats' => collect($selectedSeats)->values(),
            'trip_id' => $trip->id,
            'fare' => (float) $ticket->unit_price,
            'passenger_name' => $passengerName,
            'passenger_type' => $passengerType,
        ];
    }

    private function tripOption(Trip $trip, BookedTicket $ticket): array
    {
        return [
            'id' => $trip->id,
            'label' => $trip->fleetType->name . ' - ' . Carbon::parse($trip->schedule->start_from)->format('g:i A'),
            'route' => $ticket->pickup->name . ' via ' . $ticket->drop->name,
            'schedule' => Carbon::parse($trip->schedule->start_from)->format('g:i A'),
            'bus_type' => $trip->fleetType->name,
            'fare' => (float) $ticket->unit_price,
        ];
    }

    public function cancellationAcknowledgment($id)
    {
        $cancellation = TicketCancellation::with([
            'slipSeriesNumber',
            'bookedTicket.trip.schedule',
            'bookedTicket.trip.fleetType',
            'bookedTicket.pickup',
            'bookedTicket.drop',
            'bookedTicket.user',
            'bookedTicket.deposit.userDiscount',
            'processedBy',
            'authorizedBy',
        ])->findOrFail($id);

        $pdf = Pdf::setOptions([
            'isRemoteEnabled' => true,
            'defaultFont' => 'DejaVu Sans',
            'isHtml5ParserEnabled' => true,
            'isPhpEnabled' => true,
        ])->loadView('admin.pdf.cancellation-acknowledgment', [
            'cancellation' => $cancellation,
            'pageTitle' => 'Cancellation Acknowledgment',
        ]);

        $pdf->setPaper([0, 0, 144, 500], 'portrait');

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="Cancellation Acknowledgment.pdf"',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    public function cancelBooking($id)
    {
        $notify[] = ['error', 'Legacy cancellation is disabled. Please cancel tickets through the authorized cancellation modal.'];
        return to_route('admin.vehicle.ticket.booked')->withNotify($notify);
    }

    public function getSeatLayout(Request $request)
    {
        $request->validate([
            'ticket_id' => 'required|integer',
            'date' => 'required|date'
        ]);

        // 1. Fetch the original ticket to get trip and schedule parameters
        $ticket = BookedTicket::with([
            'trip' => function ($q) {
                $q->with('schedule');
            }
        ])->findOrFail($request->ticket_id);

        // How many seats does the passenger need to rebook?
        $requiredSeatsCount = is_array($ticket->seats) ? count($ticket->seats) : 1;

        $trip = Trip::with(['fleetType', 'route', 'schedule', 'startFrom', 'endTo', 'assignedVehicle.vehicle', 'bookedTickets'])
            ->where('status', Status::ENABLE)
            ->where('id', $ticket->trip_id)
            ->firstOrFail();
        $bookedSeatsArray = app(SeatConflictService::class)->unavailableSeats(
            $trip,
            $request->date,
            $ticket->pickup_point,
            $ticket->dropping_point,
            $ticket->id
        );
        $fleetType = $trip->fleetType;

        $seatLayout = app(SeatLayoutService::class)->layout($fleetType, [
            'booked' => $bookedSeatsArray,
            'walk_in_only' => app(\App\Services\PrioritySeatAccessService::class)->restrictedSeatIds(
                $trip,
                $request->date,
                true
            ),
        ]);
        $html = view('templates.basic.partials.seat_layout', compact('fleetType', 'seatLayout'))->render();

        $disabled_seats = $fleetType->disabled_seats ? $fleetType->disabled_seats : [];
        $seats = [];

        foreach ($bookedSeatsArray as $seat) {
            if (str_contains($seat, '-')) {
                $seat_parts = explode('-', $seat);
                $seats[] = $seat_parts[1];
            } else {
                $seats[] = $seat; // Fallback just in case
            }
        }

        return response()->json([
            'status' => 'success',
            'html' => $html,
            'booked_seats' => array_unique($seats),
            'disabled_seats' => array_values(array_unique(array_merge(
                $disabled_seats,
                app(\App\Services\PrioritySeatAccessService::class)->restrictedSeatIds(
                    $trip,
                    $request->date,
                    true
                )
            ))),
            'required_seats' => $requiredSeatsCount
        ]);
    }

    private function authorizationContextForSlip($slipId, ?string $reason = null): array
    {
        $slip = SlipSeriesNumber::with('bookedTicket:id,pnr_number')->find($slipId);

        return [
            'booked_ticket_id' => $slip?->booked_ticket_id,
            'slip_series_number_id' => $slip?->id,
            'pnr' => $slip?->bookedTicket?->pnr_number,
            'reference_no' => $slip?->id ? (string) $slip->id : null,
            'seat_no' => $slip?->seat,
            'reason' => $reason,
        ];
    }

    private function authorizationContextForBooking(
        $bookingId,
        ?int $slipId = null,
        ?string $reason = null
    ): array {
        $slip = $slipId
            ? SlipSeriesNumber::query()
                ->whereDoesntHave('refund')
                ->whereDoesntHave('cancellation')
                ->whereDoesntHave('voidRecord')
                ->with('bookedTicket:id,pnr_number')
                ->find($slipId)
            : null;
        $ticket = $slip?->bookedTicket
            ?: BookedTicket::with('activeSlipSeriesNumbers:id,booked_ticket_id,seat')->find($bookingId);
        $slip ??= $ticket?->activeSlipSeriesNumbers->first();

        return [
            'booked_ticket_id' => $ticket?->id,
            'slip_series_number_id' => $slip?->id,
            'pnr' => $ticket?->pnr_number,
            'reference_no' => $slip?->id ? (string) $slip->id : null,
            'seat_no' => $slip?->seat,
            'reason' => $reason,
        ];
    }

    public function checkTicketPrice(Request $request)
    {
        $check = TicketPrice::where('vehicle_route_id', $request->vehicle_route_id)->where('fleet_type_id', $request->fleet_type_id)->first();

        if (!$check) {
            return response()->json(['error' => 'Ticket price not added for this fleet-route combination yet. Please add ticket price before creating a trip.']);
        }
    }
}
