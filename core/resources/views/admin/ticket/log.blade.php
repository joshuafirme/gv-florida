@extends('admin.layouts.app')
@php
    use Carbon\Carbon;
@endphp
@section('panel')
    <div class="row">
        <div class="col-md-12">
            <div class="card">
                <div class="card-body p-0">
                    <div class="table-responsive--sm table-responsive">
                        <table class="table table--light style--two">
                            <thead>
                                <tr>
                                    <th>@lang('User')</th>
                                    <th>@lang('PNR')</th>
                                    @if (!empty($ticketRows))
                                        <th>@lang('Reference No.')</th>
                                    @endif
                                    <th>@lang('Journey')</th>
                                    <th>@lang('Trip')</th>
                                    @if (!empty($ticketRows))
                                        <th>@lang('Seat No.')</th>
                                    @endif
                                    <th>@lang('Fare')</th>
                                    <th>@lang('Passenger')</th>
                                    <th>@lang('Booking Source')</th>
                                    <th>@lang('Payment Method')</th>
                                    <th>@lang('Processed By')</th>
                                    <th>@lang('Authorized By')</th>
                                    <th>@lang('Status')</th>
                                    <th>@lang('Action')</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($tickets as $item)
                                    @php
                                        $ticketSlip = !empty($ticketRows) ? $item : null;
                                        $item = $ticketSlip ? $ticketSlip->bookedTicket : $item;
                                        $paymentRecord = $item->payment_record;
                                        $slipCount = max($item->slipSeriesNumbers->count(), 1);
                                        $manifest = collect($item->passenger_manifest ?: ($paymentRecord?->userDiscount?->passenger_manifest ?: []));
                                        $seatPassenger = $ticketSlip
                                            ? $manifest->first(fn ($passenger) => (string) ($passenger['seat'] ?? '') === (string) $ticketSlip->seat)
                                            : null;
                                        $ticketOriginalFare = $ticketSlip
                                            ? (float) ($seatPassenger['base_fare'] ?? $item->unit_price ?? (($paymentRecord?->amount ?? $item->sub_total) / $slipCount))
                                            : (float) $item->sub_total;
                                        $discountPercentage = (float) ($seatPassenger['discount_percentage'] ?? $paymentRecord?->userDiscount?->percentage ?? 0);
                                        $ticketDiscount = $seatPassenger
                                            ? (float) ($seatPassenger['discount_amount'] ?? ($discountPercentage > 0 ? $ticketOriginalFare * ($discountPercentage / 100) : 0))
                                            : ($ticketSlip && $paymentRecord?->userDiscount
                                                ? $paymentRecord->userDiscount->amount / $slipCount
                                                : 0);
                                        $ticketFare = $ticketSlip
                                            ? (float) ($seatPassenger['fare'] ?? max($ticketOriginalFare - $ticketDiscount, 0))
                                            : (float) $item->sub_total;
                                        $passengerName = $seatPassenger
                                            ? ($seatPassenger['name'] ?: 'Guest')
                                            : ($paymentRecord?->userDiscount?->passenger_name ?: ($item->user?->fullname ?: 'Guest'));
                                        $passengerType = $seatPassenger
                                            ? (($seatPassenger['passenger_type'] ?? 'regular') === 'discounted'
                                                ? ($seatPassenger['discount_name'] ?: 'Discounted')
                                                : 'Regular')
                                            : getPassengerType($paymentRecord);
                                        $passengerIdNumber = $seatPassenger['id_number'] ?? $paymentRecord?->userDiscount?->id_number;
                                        $passengerContactNumber = app(\App\Services\PassengerContactService::class)->format(
                                            $seatPassenger['contact_number'] ?? $item->user?->mobileNumber
                                        );
                                        $latestTransfer = $ticketSlip?->transactionEvents?->first();
                                        $validation = $ticketSlip?->onlineValidation;
                                        $fareSummary = $item->fareSummary();
                                        $validationLabel = $ticketSlip
                                            ? ($validation?->validated_at ? __('Validated') : __('Booked'))
                                            : ($fareSummary['validated_count'] > 0
                                                ? ($fareSummary['validated_count'] === $fareSummary['passenger_count'] ? __('Validated') : __('Partially Validated'))
                                                : __('Booked'));
                                        if (!$ticketSlip) {
                                            $ticketOriginalFare = $fareSummary['original_fare'];
                                            $ticketDiscount = $fareSummary['discount_amount'];
                                            $ticketFare = $fareSummary['fare'];
                                        }
                                        $transferAuthorization = $latestTransfer ? data_get($latestTransfer->snapshot, 'authorization', []) : [];
                                    @endphp
                                    <tr>
                                        <td data-label="@lang('User')">
                                            @if ($item->kiosk)
                                                {{ $item->kiosk->name }}
                                                <div>{{ $item->kiosk->uid }}</div>
                                            @elseif($item->user_id)
                                                <span class="font-weight-bold">{{ __(@$item->user->fullname) }}</span>
                                                <br>
                                                <span class="small"> <a
                                                        href="{{ route('admin.users.detail', $item->user_id) }}"><span>@</span>{{ __(@$item->user->username) }}</a>
                                                </span>
                                            @endif
                                        </td>
                                        <td data-label="@lang('PNR Number')">
                                            <div><span class="text-muted">{{ __($item->pnr_number) }}</span></div>
                                            @if ($item->status == 1)
                                                <span
                                                    class="badge badge--success font-weight-normal text--samll">{{ $validationLabel }}</span>
                                            @elseif($item->status == 2)
                                                <span
                                                    class="badge badge--warning font-weight-normal text--samll">@lang('Pending')</span>
                                            @elseif($item->status == Status::BOOKED_REFUNDED)
                                                <span
                                                    class="badge badge--danger font-weight-normal text--samll">@lang('Refunded')</span>
                                            @elseif($item->status == Status::BOOKED_CANCELLED)
                                                <span
                                                    class="badge badge--danger font-weight-normal text--samll">@lang('Cancelled')</span>
                                            @else
                                                <span
                                                    class="badge badge--danger font-weight-normal text--samll">@lang('Rejected')</span>
                                            @endif
                                        </td>
                                        @if ($ticketSlip)
                                            <td data-label="@lang('Reference No.')">{{ $ticketSlip->id }}</td>
                                        @endif
                                        <td data-label="@lang('Journey')">
                                            {{ __(showDateTime($item->date_of_journey, 'M d, Y')) }}
                                            <div>{{ date('h:i A', strtotime($item->trip?->schedule?->start_from)) }}</div>
                                        </td>
                                        <td data-label="@lang('Trip')">
                                            <span class="font-weight-bold">{{ __($item->trip?->fleetType?->name) }}</span>
                                            <br>
                                            <span class="fw-bold text-dark text-end">
                                                {{ $item?->pickup?->name }}
                                                <i class="las la-long-arrow-alt-right mx-1 text-muted"></i>
                                                {{ $item?->drop?->name }}
                                            </span>
                                        </td>
                                        @if ($ticketSlip)
                                            <td data-label="@lang('Seat No.')"><strong>{{ formatSeatLabel($ticketSlip->seat) }}</strong></td>
                                        @endif
                                        <td data-label="@lang('Fare')">
                                            @if ($ticketDiscount > 0)
                                                <div class="text-muted">Fare: {{ showAmount($ticketOriginalFare) }}</div>
                                                <div class="text--warning">Discount: -{{ showAmount($ticketDiscount) }}</div>
                                            @endif
                                            <strong>{{ __(showAmount($ticketFare)) }}</strong>
                                            @if (!$ticketSlip)
                                                <div>Ticket Count: {{ $item->seats ? __(sizeof($item->seats)) : '' }}</div>
                                            @endif
                                            @if (!$ticketSlip && $item->seats && is_array($item->seats))
                                                <div>{{ formatSeatLabel($item->seats) }}</div>
                                            @endif
                                        </td>
                                        <td data-label="@lang('Passenger')">
                                            <strong>{{ $passengerName }}</strong>
                                            <div class="text-muted">{{ $passengerType }}</div>
                                            @if ($passengerIdNumber)
                                                <small class="text-muted">ID: {{ $passengerIdNumber }}</small>
                                            @endif
                                            @if ($passengerContactNumber)
                                                <small class="text-muted d-block"><i class="las la-phone"></i> {{ $passengerContactNumber }}</small>
                                            @endif
                                        </td>
                                        <td>{{ $item->kiosk_id ? $item?->kiosk?->name : 'Online' }}</td>
                                        <td>
                                            @if ($paymentRecord?->pchannel)
                                                {{ readPaymentChannel($paymentRecord->pchannel) }}
                                            @elseif($paymentRecord)
                                                {{ $paymentRecord->gatewayCurrency()?->name }}
                                            @endif
                                        </td>
                                        <td>
                                            @if ($latestTransfer)
                                                {{ data_get($latestTransfer->snapshot, 'authorization.performed_by_name') ?: 'Administrator' }}
                                            @elseif ($item?->approved_by)
                                                {{ $item->approvedBy->name }}
                                            @elseif ($item->kiosk_id)
                                                {{ $item->kiosk->name }}
                                            @elseif ($paymentRecord?->pchannel)
                                                Paynamics
                                            @endif
                                        </td>
                                        <td>{{ $latestTransfer ? ($transferAuthorization['authorized_by_name'] ?? '—') : '—' }}</td>
                                        <td>
                                            @if ($latestTransfer)
                                                <span class="badge badge--info font-weight-normal text--small">{{ $latestTransfer->status }}</span>
                                                <small class="d-block text-muted mt-1">Transfer #{{ data_get($latestTransfer->snapshot, 'transfer.sequence', 1) }}</small>
                                            @elseif ($item->status == 1)
                                                <span
                                                    class="badge badge--success font-weight-normal text--samll">@lang('Booked')</span>
                                            @elseif($item->status == 2)
                                                <span
                                                    class="badge badge--warning font-weight-normal text--samll">@lang('Pending')</span>
                                            @elseif($item->status == Status::BOOKED_REFUNDED)
                                                <span
                                                    class="badge badge--danger font-weight-normal text--samll">@lang('Refunded')</span>
                                            @else
                                                <span
                                                    class="badge badge--danger font-weight-normal text--samll">@lang('Rejected')</span>
                                            @endif
                                        </td>
                                        <td>
                                            @if ($item->status == Status::BOOKED_APPROVED)
                                                <a data-bs-toggle="tooltip" data-bs-placement="bottom"
                                                    title="Reservation slip" target="_blank"
                                                    href="{{ route('admin.trip.reservationSlip', $item->id) }}"
                                                    class="btn btn-sm btn-outline--primary ms-1">
                                                    <i class="fa-solid fa-receipt"></i>
                                                </a>
                                            @endif

                                            @if (in_array((int) $item->status, [Status::BOOKED_APPROVED, Status::BOOKED_PENDING], true))
                                                @php
                                                    $rebookOptionsUrl = $ticketSlip
                                                        ? route('admin.trip.ticket.rebook.options', [$item->id, 'slip_id' => $ticketSlip->id])
                                                        : route('admin.trip.ticket.rebook.options', $item->id);
                                                @endphp
                                                 <button data-bs-toggle="tooltip" data-bs-placement="bottom"
                                                    title="Rebook Ticket" aria-label="Rebook Ticket" target="_blank"
                                                    class="btn btn-sm btn-outline--primary ms-1 update-booking-date-btn"
                                                    data-id="{{ $ticketSlip?->id ?? $item->id }}"
                                                    data-options-url="{{ $rebookOptionsUrl }}">
                                                      <i class="fa-solid fa-calendar-day"></i>
                                                  </button>
                                            @endif

                                            @if ($item->status == Status::BOOKED_APPROVED && $ticketSlip)
                                                     <button type="button" data-bs-toggle="tooltip" data-bs-placement="bottom"
                                                         title="Transfer Ticket"
                                                         class="btn btn-sm btn-outline--primary ms-1 transfer-ticket-btn"
                                                         data-options-url="{{ route('admin.trip.ticket.transfer.options', $ticketSlip->id) }}">
                                                         <i class="las la-exchange-alt"></i>
                                                     </button>
                                                      <button type="button" data-bs-toggle="tooltip" data-bs-placement="bottom"
                                                         title="Refund Ticket"
                                                         class="btn btn-sm btn-outline--warning ms-1 refund-ticket-btn"
                                                         data-refund-url="{{ route('admin.vehicle.ticket.refund.options', $ticketSlip->id) }}">
                                                         <i class="las la-undo-alt"></i>
                                                     </button>
                                                     <button type="button" data-bs-toggle="tooltip" data-bs-placement="bottom"
                                                         title="Cancel Ticket"
                                                         class="btn btn-sm btn-outline--danger ms-1 cancel-ticket-btn"
                                                         data-cancel-url="{{ route('admin.vehicle.ticket.cancel.options', $ticketSlip->id) }}">
                                                         <i class="fa-solid fa-circle-xmark"></i>
                                                     </button>
                                                     <button type="button" data-bs-toggle="tooltip" data-bs-placement="bottom"
                                                         title="Void Ticket"
                                                         class="btn btn-sm btn-outline--danger ms-1 void-ticket-btn"
                                                         data-void-url="{{ route('admin.vehicle.ticket.void.options', $ticketSlip->id) }}">
                                                          <i class="las la-ban"></i>
                                                      </button>
                                            @endif

                                            @if ($item->user_id)
                                                <button type="button" data-bs-toggle="tooltip" data-bs-placement="bottom"
                                                    title="Notify Passenger"
                                                    class="btn btn-sm btn-outline--primary ms-1 notify-passenger-btn"
                                                    data-notify-url="{{ route('admin.vehicle.ticket.notify', $item, false) }}"
                                                    data-pnr="{{ $item->pnr_number }}">
                                                    <i class="las la-bell"></i>
                                                </button>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td class="text-muted text-center" colspan="100%">{{ __($emptyMessage) }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
                @if ($tickets->hasPages())
                    <div class="card-footer py-4">
                        {{ paginateLinks($tickets) }}
                    </div>
                @endif
            </div>
        </div>
    </div>

    <div id="rebookModal" class="modal fade" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered rebook-dialog">
            <div class="modal-content rebook-modal-content">
                <div class="modal-header rebook-header">
                    <div>
                        <h5 class="modal-title">Rebook · <span id="rebookPnr"></span> <small>Ref. <span
                                    id="rebookReference"></span></small></h5>
                        <div class="rebook-progress mt-2" aria-label="Rebooking progress">
                            <span class="active" data-progress="1"><i class="las la-check"></i></span>
                            <span data-progress="2">2</span>
                            <span data-progress="3">3</span>
                        </div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <div class="modal-body rebook-body">
                    <div class="rebook-stage" data-stage="loading">
                        <div class="text-center py-5">
                            <div class="spinner-border text-primary"></div>
                            <p class="text-muted mt-2 mb-0">Loading booking details…</p>
                        </div>
                    </div>

                    <div class="rebook-stage d-none" data-stage="type">
                        <p class="rebook-instruction">Choose the type of change.</p>
                        <div class="rebook-type-grid">
                            <button type="button" class="rebook-type-card" data-type="change_date">
                                <i class="las la-calendar"></i>
                                <strong>Change Date</strong>
                                <span>Keep the same trip, time, and fare</span>
                            </button>
                            <button type="button" class="rebook-type-card" data-type="new_trip">
                                <i class="las la-bus"></i>
                                <strong>New Trip</strong>
                                <span>Different schedule, same fare and stoppages</span>
                            </button>
                            <button type="button" class="rebook-type-card" data-type="change_seat">
                                <i class="las la-chair"></i>
                                <strong>Change Seat</strong>
                                <span>Same trip and travel date</span>
                            </button>
                        </div>
                        <div class="rebook-type-notice d-none" id="rebookTypeNotice"></div>
                    </div>

                    <div class="rebook-stage d-none" data-stage="selection">
                        <div id="rebookTripField" class="form-group d-none mb-3">
                            <label for="rebookTrip" class="rebook-label">Available trip / schedule</label>
                            <select id="rebookTrip" class="form-control"></select>
                            <small class="text-muted">Only trips with the same fare and original pickup/drop-off stoppages are listed.</small>
                        </div>
                        <div id="rebookDateField" class="form-group d-none mb-2">
                            <label for="rebookDate" class="rebook-label">New travel date</label>
                            <input type="date" id="rebookDate" class="form-control">
                        </div>
                        <p class="rebook-context" id="rebookContext"></p>

                        <div id="rebookAvailability" class="d-none">
                            <div class="rebook-seat-heading">
                                <span>Seats available on <strong id="rebookAvailabilityDate"></strong></span>
                                <span class="text-success" id="rebookSeatStatus"></span>
                            </div>
                            <div class="rebook-assignment-list" id="rebookAssignmentList"></div>
                            <div class="rebook-legend">
                                <span><i class="available"></i>Available</span>
                                <span><i class="selected"></i>Selected</span>
                                <span><i class="taken"></i>Taken</span>
                            </div>
                            <div id="rebookSeatMap" class="rebook-seat-map"></div>
                        </div>
                        <div id="rebookAvailabilityLoader" class="text-center d-none py-5">
                            <div class="spinner-border text-primary"></div>
                            <p class="text-muted mt-2">Checking availability…</p>
                        </div>
                    </div>

                    <div class="rebook-stage d-none" data-stage="review">
                        <p class="rebook-instruction">Review the changes, then confirm.</p>
                        <div class="rebook-review-card">
                            <div class="rebook-review-title">
                                <span id="reviewPassengerType">Guest · Regular</span>
                                <span>Ref. <span id="reviewReference"></span></span>
                            </div>
                            <div class="rebook-review-grid">
                                <span></span><strong>Before</strong><strong>After</strong>
                                <span>Date</span><span id="reviewBeforeDate"></span><span id="reviewAfterDate"></span>
                                <span>Time</span><span id="reviewBeforeTime"></span><span id="reviewAfterTime"></span>
                                <span>Bus</span><span id="reviewBeforeBus"></span><span id="reviewAfterBus"></span>
                                <span>Seat</span><span id="reviewBeforeSeat"></span><strong class="text--primary"
                                    id="reviewAfterSeat"></strong>
                            </div>
                        </div>
                        <div class="form-group mt-3 mb-0">
                            <label for="rebookReason" class="rebook-label">Reason (optional)</label>
                            <div id="rebookReasonChips" class="refund-reason-chips mb-2"></div>
                            <textarea id="rebookReason" class="form-control" rows="2" maxlength="1000"
                                placeholder="Select a reason above or enter a custom reason."></textarea>
                        </div>
                        <div class="form-group mt-3 mb-0">
                            <label for="rebookAuthorizationCode" class="rebook-label">Authorization Code</label>
                            <input type="password" id="rebookAuthorizationCode" class="form-control"
                                placeholder="Enter authorization code" autocomplete="new-password"
                                autocapitalize="none" autocorrect="off" spellcheck="false"
                                data-lpignore="true" data-1p-ignore>
                        </div>
                        <div class="form-group mt-3 mb-0">
                            <label for="rebookApprovalRemarks" class="rebook-label">Approval Remarks (optional)</label>
                            <textarea id="rebookApprovalRemarks" class="form-control" rows="2" maxlength="1000"
                                placeholder="Enter authorization or approval notes, if applicable."></textarea>
                        </div>
                        <div class="rebook-success-alert mt-3">
                            <i class="las la-check"></i>
                            <span>Ticket stays paid — same PNR and reference number, with no new voucher required. The updated
                                reservation slip opens after confirmation so it can be printed.</span>
                        </div>
                    </div>
                </div>

                <div class="modal-footer rebook-footer">
                    <button type="button" class="btn btn-light" id="rebookBackBtn">← Back</button>
                    <button type="button" class="btn btn--primary" id="rebookContinueBtn" disabled>Continue →</button>
                    <button type="button" class="btn btn--primary d-none" id="rebookConfirmBtn">
                        <i class="las la-redo-alt me-1"></i> Confirm Rebook
                    </button>
                </div>
            </div>
        </div>
    </div>

    <div id="transferTicketModal" class="modal fade" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered transfer-dialog">
            <div class="modal-content transfer-modal-content">
                <div class="modal-header transfer-header">
                    <div>
                        <h5 class="modal-title" id="transferModalTitle">Transfer Ticket &middot; <span id="transferPnr"></span></h5>
                        <p class="mb-0" id="transferModalMeta">Reference <strong id="transferReference"></strong> &middot; <span id="transferPassenger"></span></p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body transfer-body">
                    <div id="transferErrorAlert" class="alert alert-danger d-none" role="alert" aria-live="assertive">
                        <div class="d-flex align-items-start gap-2">
                            <i class="las la-exclamation-circle fs-5 mt-1" aria-hidden="true"></i>
                            <div>
                                <strong class="d-block">Transfer could not be completed</strong>
                                <span id="transferErrorReason"></span>
                            </div>
                        </div>
                    </div>
                    <div id="transferLoader" class="text-center py-5">
                        <div class="spinner-border text-primary"></div>
                        <p class="text-muted mt-2 mb-0">Loading available trips...</p>
                    </div>
                    <div id="transferForm" class="d-none">
                        <div class="transfer-current-card">
                            <div><span>Current trip</span><strong id="transferCurrentTrip"></strong></div>
                            <div><span>Schedule</span><strong id="transferCurrentSchedule"></strong></div>
                            <div><span>Seat / Fare</span><strong id="transferCurrentSeatFare"></strong></div>
                        </div>

                        <label class="rebook-label mt-3">Transfer Type</label>
                        <div class="transfer-type-grid">
                            <button type="button" class="transfer-type-card" data-transfer-type="passenger">
                                <i class="las la-user"></i>
                                <strong>Passenger-Requested</strong>
                                <span>Fare difference is based on the selected trip.</span>
                            </button>
                            <button type="button" class="transfer-type-card" data-transfer-type="management">
                                <i class="las la-building"></i>
                                <strong>Management-Initiated</strong>
                                <span>No additional payment is charged to the passenger.</span>
                            </button>
                        </div>

                        <div id="transferSelection" class="d-none mt-3">
                            <div class="transfer-fields">
                                <div class="form-group mb-0">
                                    <label for="transferDate" class="rebook-label">New Travel Date</label>
                                    <input type="date" id="transferDate" class="form-control">
                                </div>
                                <div class="form-group mb-0">
                                    <label for="transferTrip" class="rebook-label">New Trip / Schedule</label>
                                    <select id="transferTrip" class="form-control transfer-search-select"></select>
                                </div>
                                <div class="form-group mb-0">
                                    <label for="transferDrop" class="rebook-label">Dropping Point</label>
                                    <select id="transferDrop" class="form-control transfer-search-select"></select>
                                    <small id="transferDropHint" class="text-primary d-none mt-1">
                                        Choose a different dropping point to keep this trip, date, and seat.
                                    </small>
                                </div>
                            </div>

                            <div id="transferManagementReasonField" class="form-group mt-3 mb-0 d-none">
                                <label for="transferManagementReason" class="rebook-label">Transfer Reason</label>
                                <select id="transferManagementReason" class="form-control transfer-search-select"></select>
                            </div>
                            <div id="transferPassengerReasonField" class="form-group mt-3 mb-0 d-none">
                                <label for="transferPassengerReason" class="rebook-label">Passenger Request Details (optional)</label>
                                <textarea id="transferPassengerReason" class="form-control" rows="2" maxlength="1000"></textarea>
                            </div>

                            <div id="transferAvailabilityLoader" class="text-center d-none py-4">
                                <div class="spinner-border text-primary"></div>
                                <p class="text-muted mt-2 mb-0">Checking trip and seats...</p>
                            </div>
                            <div id="transferAvailability" class="d-none">
                                <div id="transferQuoteCard" class="transfer-quote-card mt-3 d-none">
                                    <div><span>Transfer Status</span><strong id="transferStatus"></strong></div>
                                    <div><span>Original Paid Fare</span><strong id="transferOriginalFare"></strong></div>
                                    <div><span>Selected Trip Fare</span><strong id="transferSelectedFare"></strong></div>
                                    <div><span id="transferAdjustmentLabel">Fare Adjustment</span><strong id="transferAdjustment"></strong></div>
                                </div>
                                <div id="transferPaymentMethodField" class="form-group mt-3 mb-0 d-none">
                                    <label for="transferPaymentMethod" class="rebook-label">Fare Difference Payment Method</label>
                                    <select id="transferPaymentMethod" class="form-control">
                                        <option value="">Select payment method</option>
                                        <option value="Cash">Cash</option>
                                        <option value="GCash">GCash</option>
                                        <option value="Card">Card</option>
                                        <option value="Other">Other</option>
                                    </select>
                                </div>
                                <div class="rebook-seat-heading">
                                    <span>Select one seat for <strong id="transferAvailabilityDate"></strong></span>
                                    <span class="text-success" id="transferSeatStatus">0 of 1 assigned</span>
                                </div>
                                <div class="rebook-legend">
                                    <span><i class="available"></i>Available</span>
                                    <span><i class="selected"></i>Selected</span>
                                    <span><i class="taken"></i>Taken</span>
                                </div>
                                <div id="transferSeatMap" class="rebook-seat-map"></div>
                            </div>

                        </div>
                    </div>

                    <div id="transferReview" class="d-none">
                        <div class="transfer-review-banner">
                            <i class="las la-exchange-alt"></i>
                            <div>
                                <strong id="transferReviewType"></strong>
                                <span id="transferReviewPassenger"></span>
                            </div>
                        </div>

                        <div class="transfer-review-route">
                            <div>
                                <span>From</span>
                                <div><strong id="transferReviewFromTrip"></strong><small id="transferReviewFromDetails"></small></div>
                            </div>
                            <div>
                                <span>To</span>
                                <div><strong id="transferReviewToTrip"></strong><small id="transferReviewToDetails"></small></div>
                            </div>
                        </div>

                        <div class="transfer-review-reason">
                            <span>Reason</span>
                            <strong id="transferReviewReason"></strong>
                        </div>

                        <div class="transfer-review-adjustment">
                            <div>
                                <span id="transferReviewAdjustmentLabel"></span>
                                <strong id="transferReviewAdjustment"></strong>
                            </div>
                            <div class="transfer-review-total">
                                <span id="transferReviewTotalLabel"></span>
                                <strong id="transferReviewTotal"></strong>
                            </div>
                        </div>

                        <div class="transfer-hold-notice">
                            <i class="las la-clock"></i>
                            <span>Seat <strong id="transferHeldSeat"></strong> is held while you review.</span>
                            <strong id="transferHoldCountdown">15:00</strong>
                        </div>

                        <div class="form-group mt-3 mb-0">
                            <label for="transferAuthorizationCode" class="rebook-label">
                                <i class="las la-key me-1"></i>Authorization Code
                            </label>
                            <div class="transfer-code-field">
                                <input type="password" id="transferAuthorizationCode" class="form-control"
                                    placeholder="Supervisor code - required to confirm" autocomplete="new-password"
                                    autocapitalize="none" autocorrect="off" spellcheck="false"
                                    data-lpignore="true" data-1p-ignore>
                                <button type="button" id="transferToggleCode" aria-label="Show authorization code"
                                    title="Show authorization code"><i class="las la-eye"></i></button>
                            </div>
                        </div>
                        <div class="form-group mt-3 mb-0">
                            <label for="transferApprovalRemarks" class="rebook-label">Approval Remarks (optional)</label>
                            <textarea id="transferApprovalRemarks" class="form-control" rows="2" maxlength="1000"
                                placeholder="Add authorization or operational notes"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer transfer-footer" id="transferSelectionFooter">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn--primary" id="transferReviewBtn" disabled>
                        Review Transfer <i class="las la-arrow-right ms-1"></i>
                    </button>
                </div>
                <div class="modal-footer transfer-footer d-none" id="transferReviewFooter">
                    <button type="button" class="btn btn-light" id="transferBackBtn">
                        <i class="las la-arrow-left me-1"></i> Back
                    </button>
                    <div class="transfer-review-actions">
                        <button type="button" class="btn btn-light" id="transferCancelHoldBtn">Cancel</button>
                        <button type="button" class="btn btn--primary" id="transferConfirmBtn" disabled>
                            <i class="las la-exchange-alt me-1"></i> Confirm Transfer
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div id="refundTicketModal" class="modal fade" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered refund-dialog">
            <div class="modal-content refund-modal-content">
                <div class="modal-header border-0 pb-0">
                    <div>
                        <h5 class="modal-title">Refund Ticket</h5>
                        <p class="refund-subtitle mb-0"><span id="refundPnr"></span> · Enter the amount to refund. Default is
                            50% of the fare. The seat is released after confirmation.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body refund-body">
                    <div id="refundLoading" class="text-center py-5">
                        <div class="spinner-border text-primary"></div>
                    </div>

                    <div id="refundFormStage" class="d-none">
                        <div class="refund-quick-row">
                            <span>Quick set:</span>
                            <button type="button" class="refund-chip active" data-refund-percent="50">50% (surcharge)</button>
                            <button type="button" class="refund-chip" data-refund-percent="100">Full refund</button>
                        </div>

                        <div class="refund-ticket-card mt-3">
                            <div>
                                <strong id="refundPassenger"></strong>
                                <span id="refundTicketMeta"></span>
                            </div>
                            <div class="refund-amount-input">
                                <span>₱</span>
                                <input type="number" id="refundAmount" min="0.01" step="0.01">
                                <small id="refundPercentLabel"></small>
                            </div>
                        </div>
                        <small class="text-danger" id="refundAmountError"></small>

                        <label class="refund-label mt-3" for="refundReason">Reason for Refund</label>
                        <div id="refundReasonChips" class="refund-reason-chips"></div>
                        <textarea id="refundReason" class="form-control refund-textarea mt-2" rows="3"
                            placeholder="Select a reason above or enter a custom reason..." maxlength="100"></textarea>

                        <label class="refund-label mt-3" for="refundAuthorizationCode">Authorization Code</label>
                        <input type="password" id="refundAuthorizationCode" class="form-control"
                            placeholder="Enter authorization code" autocomplete="off">

                        <div class="refund-total-card mt-3">
                            <span>Total refund from <strong id="refundFareLabel"></strong> fare</span>
                            <strong id="refundTotal"></strong>
                        </div>
                        <div class="refund-audit-note mt-2">
                            <i class="las la-info-circle"></i>
                            <span>Recorded under <strong id="refundCashier"></strong>. The original sale remains with the selling
                                cashier; this seat will be released.</span>
                        </div>
                    </div>

                    <div id="refundReviewStage" class="d-none">
                        <p class="refund-review-intro">Review the refund details before confirming.</p>
                        <div class="refund-review-card">
                            <div><span>PNR / Ticket</span><strong id="refundReviewTicket"></strong></div>
                            <div><span>Passenger / Seat</span><strong id="refundReviewPassenger"></strong></div>
                            <div><span>Reason</span><strong id="refundReviewReason"></strong></div>
                            <div><span>Original Fare</span><strong id="refundReviewFare"></strong></div>
                            <div class="refund-review-total"><span>Refund Amount</span><strong id="refundReviewAmount"></strong></div>
                        </div>
                        <div class="refund-audit-note mt-3">
                            <i class="las la-exclamation-circle"></i>
                            <span>Confirming releases the seat immediately and transfers this ticket to Refunded Tickets.</span>
                        </div>
                    </div>
                </div>
                <div class="modal-footer refund-footer border-0 pt-0">
                    <button type="button" class="btn btn-light" id="refundCancelBtn" data-bs-dismiss="modal">Keep Booking</button>
                    <button type="button" class="btn btn--primary" id="refundReviewBtn" disabled>Review Refund</button>
                    <button type="button" class="btn btn-light d-none" id="refundBackBtn">Back</button>
                    <button type="button" class="btn btn--primary d-none" id="refundConfirmBtn">
                        <i class="las la-check-circle me-1"></i> Confirm Refund
                    </button>
                </div>
            </div>
        </div>
    </div>

    <div id="cancelTicketModal" class="modal fade" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered cancel-dialog">
            <div class="modal-content cancel-modal-content">
                <div class="modal-header border-0 pb-0">
                    <div>
                        <h5 class="modal-title">Cancel Ticket</h5>
                        <p class="cancel-subtitle mb-0"><span id="cancelPnr"></span> - select the ticket to cancel. Paid
                            tickets are forfeited - no money returned. Seats are released immediately.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body cancel-body">
                    <div id="cancelLoading" class="text-center py-5">
                        <div class="spinner-border text-primary"></div>
                    </div>

                    <div id="cancelFormStage" class="d-none">
                        <div class="cancel-ticket-card">
                            <div>
                                <strong id="cancelPassenger"></strong>
                                <span id="cancelTicketMeta"></span>
                            </div>
                            <strong id="cancelFare"></strong>
                        </div>

                        <label class="cancel-label mt-3" for="cancelReason">Reason for Cancellation</label>
                        <div id="cancelReasonChips" class="cancel-reason-chips"></div>
                        <textarea id="cancelReason" class="form-control cancel-textarea mt-2" rows="3"
                            placeholder="Select a reason above or enter a custom reason..." maxlength="1000"></textarea>

                        <div class="cancel-info-note mt-3">
                            <i class="las la-info-circle"></i>
                            <span>1 paid ticket will be cancelled with no money returned. Use Void to return the full fare, or Refund for a partial amount. Seat released.</span>
                        </div>

                        <div class="cancel-auth-card mt-3">
                            <div class="d-flex align-items-start gap-2">
                                <i class="las la-shield-alt"></i>
                                <div>
                                    <strong>Authorization Required</strong>
                                    <p>An authorized personnel must enter their code to confirm this cancel.</p>
                                </div>
                            </div>
                            <label class="cancel-label" for="cancelAuthorizationCode">Authorization Code</label>
                            <div class="cancel-auth-input">
                                <input type="password" id="cancelAuthorizationCode" class="form-control"
                                    placeholder="Enter staff code" value="" autocomplete="new-password"
                                    autocapitalize="none" autocorrect="off" spellcheck="false"
                                    data-lpignore="true" data-1p-ignore>
                                <button type="button" id="toggleCancelCode" aria-label="Show authorization code">
                                    <i class="las la-eye"></i>
                                </button>
                            </div>
                            <div id="cancelAuthorizationStatus" class="cancel-auth-status" role="status" aria-live="polite"></div>
                        </div>
                    </div>

                    <div id="cancelReviewStage" class="d-none">
                        <p class="cancel-review-intro">Review the cancellation details before confirming.</p>
                        <div class="cancel-review-card">
                            <div><span>PNR / Ticket</span><strong id="cancelReviewTicket"></strong></div>
                            <div><span>Passenger / Seat</span><strong id="cancelReviewPassenger"></strong></div>
                            <div><span>Reason</span><strong id="cancelReviewReason"></strong></div>
                            <div><span>Authorized By</span><strong id="cancelReviewAuthorizedBy"></strong></div>
                            <div class="cancel-review-total"><span>Fare Forfeited</span><strong id="cancelReviewFare"></strong></div>
                        </div>
                        <div class="cancel-info-note mt-3">
                            <i class="las la-exclamation-circle"></i>
                            <span>Confirming releases the seat immediately and transfers this ticket to Cancelled Tickets.</span>
                        </div>
                    </div>
                </div>
                <div class="modal-footer cancel-footer border-0 pt-0">
                    <button type="button" class="btn btn-light" id="cancelKeepBtn" data-bs-dismiss="modal">Keep Booking</button>
                    <button type="button" class="btn btn--danger" id="cancelReviewBtn" disabled>
                        <i class="las la-times-circle me-1"></i> Review Cancel
                    </button>
                    <button type="button" class="btn btn-light d-none" id="cancelBackBtn">Back</button>
                    <button type="button" class="btn btn--danger d-none" id="cancelConfirmBtn">
                        <i class="las la-times-circle me-1"></i> Confirm Cancel
                    </button>
                </div>
            </div>
        </div>
    </div>

    <div id="voidTicketModal" class="modal fade" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered cancel-dialog">
            <div class="modal-content cancel-modal-content">
                <div class="modal-header border-0 pb-0">
                    <div>
                        <h5 class="modal-title">Void Ticket</h5>
                        <p class="cancel-subtitle mb-0"><span id="voidPnr"></span> - select the ticket to void. The full fare is returned and the seat is released immediately.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body cancel-body">
                    <div id="voidLoading" class="text-center py-5">
                        <div class="spinner-border text-primary"></div>
                    </div>

                    <div id="voidFormStage" class="d-none">
                        <div class="cancel-ticket-card">
                            <div>
                                <strong id="voidPassenger"></strong>
                                <span id="voidTicketMeta"></span>
                            </div>
                            <strong id="voidFare"></strong>
                        </div>

                        <label class="cancel-label mt-3" for="voidReason">Reason for Voiding</label>
                        <div id="voidReasonChips" class="cancel-reason-chips"></div>
                        <textarea id="voidReason" class="form-control cancel-textarea mt-2" rows="3"
                            placeholder="Select a reason above or enter a custom reason..." maxlength="100"></textarea>

                        <div class="void-info-note mt-3">
                            <i class="las la-exclamation-circle"></i>
                            <span>1 paid ticket (<strong id="voidReturnAmount"></strong>) will be voided and the full fare recorded as returned. Seat released.</span>
                        </div>

                        <div class="cancel-auth-card mt-3">
                            <div class="d-flex align-items-start gap-2">
                                <i class="las la-shield-alt"></i>
                                <div>
                                    <strong>Authorization Required</strong>
                                    <p>An authorized personnel must enter their code to confirm this void.</p>
                                </div>
                            </div>
                            <label class="cancel-label" for="voidAuthorizationCode">Authorization Code</label>
                            <div class="cancel-auth-input">
                                <input type="password" id="voidAuthorizationCode" class="form-control"
                                    placeholder="Enter staff code" autocomplete="off">
                                <button type="button" id="toggleVoidCode" aria-label="Show authorization code">
                                    <i class="las la-eye"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer cancel-footer border-0 pt-0">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Keep Booking</button>
                    <button type="button" class="btn btn--danger" id="voidConfirmBtn" disabled>
                        <i class="las la-ban me-1"></i> Void (1)
                    </button>
                </div>
            </div>
        </div>
    </div>

    <style>
        .rebook-dialog { max-width: 760px; }
        .rebook-modal-content { border: 0; border-radius: 14px; box-shadow: 0 22px 60px rgba(0, 0, 0, .28); overflow: hidden; }
        .rebook-header { align-items: flex-start; border-color: #e6e7eb; padding: 20px 24px; }
        .rebook-header .modal-title { color: #16181d; font-size: 19px; font-weight: 700; }
        .rebook-header .modal-title small { color: #686d78; font-size: 12px; font-weight: 600; }
        .rebook-progress { display: flex; gap: 8px; }
        .rebook-progress span { align-items: center; background: #d8dbe1; border-radius: 50%; color: #fff; display: inline-flex; font-size: 10px; font-weight: 700; height: 20px; justify-content: center; width: 20px; }
        .rebook-progress span.active { background: #12a451; }
        .rebook-progress span.current { background: #e3196b; }
        .rebook-body { max-height: 70vh; overflow-y: auto; padding: 22px 24px; }
        .rebook-instruction { color: #555b66; font-size: 13px; margin-bottom: 14px; }
        .rebook-type-grid { display: grid; gap: 14px; grid-template-columns: repeat(3, 1fr); }
        .rebook-type-card { background: #fff; border: 1px solid #dedfe3; border-radius: 10px; color: #30343b; min-height: 132px; padding: 18px 12px; text-align: center; transition: .18s ease; }
        .rebook-type-card i { color: #555b66; display: block; font-size: 25px; margin-bottom: 10px; }
        .rebook-type-card strong { display: block; font-size: 14px; }
        .rebook-type-card span { color: #858a94; display: block; font-size: 10px; line-height: 1.35; margin-top: 6px; }
        .rebook-type-card:hover, .rebook-type-card.selected { background: #fff5f9; border-color: #e3196b; box-shadow: 0 0 0 1px #e3196b; }
        .rebook-type-card.selected i, .rebook-type-card.selected strong { color: #e3196b; }
        .rebook-type-card:disabled { background: #f6f7f9; border-color: #e1e3e7; box-shadow: none; cursor: not-allowed; opacity: .62; }
        .rebook-type-card:disabled i, .rebook-type-card:disabled strong { color: #8a909b; }
        .rebook-type-notice { background: #fff8e8; border: 1px solid #f0d69b; border-radius: 8px; color: #795514; font-size: 11px; line-height: 1.4; margin-top: 12px; padding: 9px 11px; }
        .rebook-label { color: #555b66; font-size: 11px; font-weight: 700; letter-spacing: .03em; text-transform: uppercase; }
        .rebook-context { color: #6f7480; font-size: 12px; line-height: 1.45; }
        .rebook-seat-heading { align-items: center; display: flex; font-size: 12px; justify-content: space-between; margin: 18px 0 10px; text-transform: uppercase; }
        .rebook-assignment-list { display: flex; flex-wrap: wrap; gap: 8px; }
        .rebook-assignment { background: #fff5f9; border: 1px solid #e3196b; border-radius: 8px; color: #e3196b; font-size: 11px; font-weight: 700; padding: 8px 12px; }
        .rebook-legend { color: #747983; display: flex; flex-wrap: wrap; font-size: 10px; gap: 14px; margin: 12px 0; }
        .rebook-legend i { border: 1px solid #cfd2d8; border-radius: 3px; display: inline-block; height: 10px; margin-right: 4px; width: 10px; }
        .rebook-legend i.selected { background: #e3196b; border-color: #e3196b; }
        .rebook-legend i.taken { background: #535862; border-color: #535862; }
        .rebook-seat-map { background: #f6f6f8; border: 1px solid #dfe1e5; border-radius: 14px; margin: 0 auto; max-width: 430px; overflow: hidden; }
        .rebook-seat-map .container { padding: 18px !important; }
        .rebook-seat-map .container > h4 { display: none; }
        .rebook-seat-map .seat { cursor: pointer; }
        .rebook-seat-map .seat.booked-seat, .rebook-seat-map .seat.disabled-seat, .rebook-seat-map .seat del { background: #555a64 !important; border-color: #555a64 !important; color: #fff !important; cursor: not-allowed; opacity: .78; text-decoration: none; }
        .rebook-seat-map .seat.selected { background: #e3196b !important; border-color: #e3196b !important; color: #fff !important; }
        .rebook-seat-map .seat.comfort-room { cursor: default; }
        .rebook-review-card { background: #f6f6f8; border: 1px solid #dedfe3; border-radius: 11px; overflow: hidden; }
        .rebook-review-title { background: #ececef; color: #606570; display: flex; font-size: 11px; justify-content: space-between; padding: 9px 14px; }
        .rebook-review-grid { display: grid; font-size: 12px; gap: 9px 15px; grid-template-columns: 70px 1fr 1fr; padding: 16px; }
        .rebook-review-grid > span:first-child, .rebook-review-grid > strong { font-size: 11px; }
        .rebook-success-alert { align-items: flex-start; background: #eefbf3; border: 1px solid #a7e4bf; border-radius: 9px; color: #16753d; display: flex; font-size: 12px; gap: 10px; line-height: 1.45; padding: 12px 14px; }
        .rebook-success-alert i { background: #13a451; border-radius: 50%; color: #fff; flex: 0 0 auto; padding: 2px; }
        .rebook-footer { border-color: #e6e7eb; justify-content: space-between; padding: 14px 24px; }
        .rebook-footer .btn { border-radius: 7px; font-weight: 600; min-width: 92px; }
        .transfer-dialog { max-width: 860px; }
        .transfer-modal-content { border: 0; border-radius: 14px; box-shadow: 0 22px 60px rgba(0, 0, 0, .28); display: flex; flex-direction: column; max-height: calc(100vh - 2rem); max-height: calc(100dvh - 2rem); overflow: hidden; }
        .transfer-header { align-items: flex-start; border-color: #e6e7eb; flex: 0 0 auto; padding: 20px 24px; }
        .transfer-header .modal-title { color: #17191e; font-size: 17px; font-weight: 700; }
        .transfer-header p { color: #747984; font-size: 12px; margin-top: 4px; }
        .transfer-body { flex: 1 1 auto; max-height: none; min-height: 0; overflow-x: hidden; overflow-y: auto; overscroll-behavior: contain; padding: 22px 24px; touch-action: pan-y; -webkit-overflow-scrolling: touch; }
        .transfer-current-card { background: #f5f6f8; border: 1px solid #dfe1e5; border-radius: 8px; display: grid; gap: 14px; grid-template-columns: 1.5fr 1fr 1fr; padding: 14px 16px; }
        .transfer-current-card span, .transfer-quote-card span { color: #747984; display: block; font-size: 10px; font-weight: 700; text-transform: uppercase; }
        .transfer-current-card strong { color: #242830; display: block; font-size: 13px; margin-top: 4px; }
        .transfer-current-card > div, .transfer-quote-card > div { min-width: 0; }
        .transfer-current-card strong, .transfer-review-route strong, .transfer-review-route small { overflow-wrap: anywhere; }
        .transfer-type-grid { display: grid; gap: 12px; grid-template-columns: repeat(2, 1fr); margin-top: 7px; }
        .transfer-type-card { align-items: center; background: #fff; border: 1px solid #dcdfe4; border-radius: 8px; color: #30343b; display: grid; gap: 3px 12px; grid-template-columns: 38px 1fr; min-height: 82px; padding: 13px 15px; text-align: left; }
        .transfer-type-card i { color: #6e747e; font-size: 25px; grid-row: 1 / 3; }
        .transfer-type-card strong { font-size: 13px; }
        .transfer-type-card span { color: #7b808a; font-size: 11px; line-height: 1.35; }
        .transfer-type-card:hover, .transfer-type-card.selected { background: #fff5f9; border-color: #e3196b; box-shadow: 0 0 0 1px #e3196b; }
        .transfer-type-card.selected i, .transfer-type-card.selected strong { color: #e3196b; }
        .transfer-fields { display: grid; gap: 12px; grid-template-columns: minmax(0, .8fr) minmax(0, 1.4fr) minmax(0, 1fr); }
        .transfer-fields > .form-group { min-width: 0; }
        .transfer-quote-card { background: #f6f7f9; border: 1px solid #dfe1e5; border-radius: 8px; display: grid; gap: 10px; grid-template-columns: repeat(4, 1fr); padding: 13px 15px; }
        .transfer-quote-card strong { display: block; font-size: 13px; margin-top: 4px; }
        .transfer-quote-card > div:last-child strong { color: #e3196b; }
        .transfer-footer { border-color: #e6e7eb; flex: 0 0 auto; justify-content: space-between; padding: 14px 24px; }
        .transfer-footer .btn { border-radius: 7px; font-weight: 600; min-width: 110px; }
        .transfer-review-actions { display: flex; gap: 10px; }
        .transfer-review-banner { align-items: center; background: #f1f0ff; border: 1px solid #c9c5f5; border-radius: 8px; color: #3930b7; display: flex; gap: 10px; padding: 14px 16px; }
        .transfer-review-banner > i { font-size: 20px; }
        .transfer-review-banner strong, .transfer-review-banner span { display: block; }
        .transfer-review-banner strong { font-size: 14px; }
        .transfer-review-banner span { color: #555966; font-size: 11px; margin-top: 4px; }
        .transfer-review-route { border: 1px solid #dfe1e5; border-radius: 8px; margin-top: 16px; padding: 0 16px; }
        .transfer-review-route > div { align-items: flex-start; display: grid; gap: 20px; grid-template-columns: 52px 1fr; padding: 12px 0; }
        .transfer-review-route > div + div { border-top: 1px solid #e6e7eb; }
        .transfer-review-route span, .transfer-review-reason span, .transfer-review-adjustment span { color: #747984; font-size: 12px; }
        .transfer-review-route > div > div { text-align: right; }
        .transfer-review-route strong, .transfer-review-route small { display: block; }
        .transfer-review-route strong { color: #252830; font-size: 13px; }
        .transfer-review-route small { color: #686e78; font-size: 11px; margin-top: 3px; }
        .transfer-review-reason { align-items: center; border: 1px solid #dfe1e5; border-radius: 8px; display: flex; justify-content: space-between; margin-top: 16px; padding: 12px 16px; }
        .transfer-review-reason strong { font-size: 13px; text-align: right; }
        .transfer-review-adjustment { background: #f0fbf5; border: 1px solid #a9dfc2; border-radius: 8px; margin-top: 16px; padding: 14px 16px; }
        .transfer-review-adjustment > div { align-items: center; display: flex; justify-content: space-between; }
        .transfer-review-adjustment strong { font-size: 14px; }
        .transfer-review-total { border-top: 1px solid #cde8d9; margin-top: 12px; padding-top: 12px; }
        .transfer-review-total strong { color: #12814b; font-size: 18px; }
        .transfer-hold-notice { align-items: center; background: #fff8e8; border: 1px solid #efd18b; border-radius: 8px; color: #715317; display: flex; font-size: 12px; gap: 8px; margin-top: 16px; padding: 10px 12px; }
        .transfer-hold-notice > i { font-size: 17px; }
        .transfer-hold-notice > span { flex: 1; }
        .transfer-hold-notice > strong { font-variant-numeric: tabular-nums; }
        .transfer-code-field { position: relative; }
        .transfer-code-field .form-control { padding-right: 44px; }
        .transfer-code-field button { background: transparent; border: 0; color: #737984; height: 100%; position: absolute; right: 0; top: 0; width: 42px; }
        .transfer-code-field button:hover, .transfer-code-field button:focus { color: #d91c67; }
        #transferTicketModal .select2-container { max-width: 100%; min-width: 0; width: 100% !important; }
        #transferTicketModal .select2-container .select2-selection--single { align-items: center; background: #f5f5f7; border: 1px solid #d5d7dc; border-radius: 8px; display: flex; height: 43px; }
        #transferTicketModal .select2-container .select2-selection__rendered { color: #2d3138; display: block; font-size: 12px; line-height: 41px; max-width: 100%; overflow: hidden; padding-left: 12px; padding-right: 30px; text-overflow: ellipsis; white-space: nowrap; }
        #transferTicketModal .select2-container .select2-selection__arrow { height: 41px; right: 5px; }
        #transferTicketModal .select2-container--open .select2-selection--single { border-color: #e3196b; box-shadow: 0 0 0 2px rgba(227, 25, 107, .12); }
        .transfer-select-dropdown { border: 1px solid #d3d6dc; border-radius: 8px; box-shadow: 0 10px 24px rgba(26, 30, 38, .16); overflow: hidden; }
        .transfer-select-dropdown .select2-search { padding: 9px; }
        .transfer-select-dropdown .select2-search__field { background: #f4f4f6; border: 1px solid #d2d5da !important; border-radius: 7px; height: 36px; padding: 7px 10px; }
        .transfer-select-dropdown .select2-results__option { color: #555a64; font-size: 12px; padding: 9px 13px; }
        .transfer-select-dropdown .select2-results__option--highlighted.select2-results__option--selectable, .transfer-select-dropdown .select2-results__option--selected { background: #fff0f6; color: #d91c67; }
        .refund-dialog { max-width: 570px; }
        .refund-modal-content { border: 0; border-radius: 15px; box-shadow: 0 22px 60px rgba(0, 0, 0, .28); }
        .refund-modal-content .modal-header { padding: 24px 26px 8px; }
        .refund-modal-content .modal-title { color: #1d2025; font-size: 20px; font-weight: 700; }
        .refund-subtitle { color: #6f737c; font-size: 13px; line-height: 1.45; margin-top: 6px; }
        .refund-body { padding: 18px 26px; }
        .refund-quick-row { align-items: center; color: #6f737c; display: flex; flex-wrap: wrap; font-size: 11px; gap: 8px; }
        .refund-chip, .refund-reason-chip { background: #f1f2f4; border: 1px solid #d2d5da; border-radius: 20px; color: #565b65; font-size: 11px; padding: 6px 12px; }
        .refund-chip.active, .refund-reason-chip.active { background: #fff0f6; border-color: #ed5c98; color: #df1465; }
        .refund-ticket-card { align-items: center; background: #fff5f9; border: 1px solid #ed72a7; border-radius: 10px; display: flex; justify-content: space-between; padding: 12px 14px; }
        .refund-ticket-card > div:first-child strong { display: block; font-size: 14px; }
        .refund-ticket-card > div:first-child span { color: #727781; display: block; font-size: 11px; margin-top: 3px; }
        .refund-amount-input { align-items: center; display: grid; gap: 2px 6px; grid-template-columns: auto 105px; }
        .refund-amount-input input { background: #ececef; border: 1px solid #d2d5da; border-radius: 8px; font-size: 17px; font-weight: 700; height: 43px; padding: 8px 10px; text-align: right; width: 105px; }
        .refund-amount-input small { color: #858a93; font-size: 9px; grid-column: 2; text-align: right; }
        .refund-label { color: #5e636d; display: block; font-size: 11px; font-weight: 700; letter-spacing: .03em; text-transform: uppercase; }
        .refund-reason-chips { display: flex; flex-wrap: wrap; gap: 7px; margin-top: 7px; }
        .refund-textarea { background: #f1f2f4; border-color: #d7d9de; border-radius: 9px; resize: none; }
        .refund-total-card { align-items: center; background: #f5f5f7; border: 1px solid #dedfe3; border-radius: 10px; display: flex; justify-content: space-between; padding: 17px; }
        .refund-total-card span { color: #747984; font-size: 12px; }
        .refund-total-card > strong { color: #bd570b; font-size: 23px; }
        .refund-audit-note { align-items: flex-start; background: #fff9e9; border: 1px solid #f0d994; border-radius: 9px; color: #a45b15; display: flex; font-size: 11px; gap: 8px; line-height: 1.45; padding: 12px; }
        .refund-audit-note i { font-size: 17px; }
        .refund-review-intro { color: #686d77; font-size: 13px; }
        .refund-review-card { background: #f5f5f7; border: 1px solid #dedfe3; border-radius: 11px; overflow: hidden; }
        .refund-review-card > div { align-items: flex-start; display: flex; gap: 18px; justify-content: space-between; padding: 11px 14px; }
        .refund-review-card > div + div { border-top: 1px solid #dedfe3; }
        .refund-review-card span { color: #747984; font-size: 12px; }
        .refund-review-card strong { font-size: 13px; max-width: 65%; text-align: right; }
        .refund-review-total strong { color: #bd570b; font-size: 20px; }
        .refund-footer { justify-content: space-between; padding: 8px 26px 24px; }
        .refund-footer .btn { border-radius: 8px; font-weight: 600; min-height: 42px; padding-left: 18px; padding-right: 18px; }
        .cancel-dialog { max-width: 620px; }
        .cancel-modal-content { border: 0; border-radius: 17px; box-shadow: 0 22px 60px rgba(0, 0, 0, .3); }
        .cancel-modal-content .modal-header { padding: 28px 30px 8px; }
        .cancel-modal-content .modal-title { color: #1d2025; font-size: 21px; font-weight: 700; }
        .cancel-subtitle { color: #5f646e; font-size: 14px; line-height: 1.45; margin-top: 6px; }
        .cancel-body { padding: 18px 30px; }
        .cancel-ticket-card { align-items: center; background: #fff2f2; border: 1px solid #f2b6b6; border-radius: 9px; display: flex; justify-content: space-between; padding: 14px 16px; }
        .cancel-ticket-card strong { color: #1f2228; font-size: 14px; }
        .cancel-ticket-card span { color: #6d737e; display: block; font-size: 12px; margin-top: 4px; }
        .cancel-label { color: #565c66; display: block; font-size: 12px; font-weight: 700; letter-spacing: .03em; text-transform: uppercase; }
        .cancel-reason-chips { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
        .cancel-reason-chip { background: #f1f2f4; border: 1px solid #d2d5da; border-radius: 20px; color: #565b65; font-size: 12px; padding: 7px 13px; }
        .cancel-reason-chip.active { background: #fff0f0; border-color: #ee8585; color: #d83535; }
        .cancel-textarea { background: #f1f2f4; border-color: #d7d9de; border-radius: 9px; min-height: 74px; resize: none; }
        .cancel-info-note { align-items: flex-start; background: #f5f5f6; border: 1px solid #dcdfe4; border-radius: 9px; color: #595f69; display: flex; font-size: 12px; gap: 10px; line-height: 1.45; padding: 14px; }
        .cancel-info-note i { color: #6d737e; font-size: 18px; }
        .cancel-auth-card { background: #fafafa; border: 1px solid #dcdfe4; border-radius: 12px; padding: 18px; }
        .cancel-auth-card i { color: #e3196b; font-size: 18px; }
        .cancel-auth-card strong { color: #2c3037; display: block; font-size: 15px; margin-bottom: 4px; }
        .cancel-auth-card p { color: #747984; font-size: 12px; margin-bottom: 14px; }
        .cancel-auth-input { max-width: 390px; position: relative; }
        .cancel-auth-input input { background: #f1f2f4; border-color: #d2d5da; border-radius: 8px; height: 45px; padding-right: 42px; }
        .cancel-auth-input button { background: transparent; border: 0; color: #6f7480; position: absolute; right: 10px; top: 10px; }
        .cancel-auth-status { display: none; font-size: 12px; font-weight: 600; margin-top: 9px; }
        .cancel-auth-status.is-success { color: #17834c; display: block; }
        .cancel-auth-status.is-error { color: #c93636; display: block; }
        .cancel-auth-status i { color: inherit; font-size: 14px; margin-right: 4px; }
        .void-info-note { align-items: flex-start; background: #fff9e8; border: 1px solid #f3cf74; border-radius: 9px; color: #b65c0d; display: flex; font-size: 12px; gap: 9px; line-height: 1.45; padding: 12px 14px; }
        .void-info-note i { flex: 0 0 auto; font-size: 17px; margin-top: 1px; }
        .cancel-review-intro { color: #686d77; font-size: 13px; }
        .cancel-review-card { background: #f5f5f7; border: 1px solid #dedfe3; border-radius: 11px; overflow: hidden; }
        .cancel-review-card > div { align-items: flex-start; display: flex; gap: 18px; justify-content: space-between; padding: 12px 15px; }
        .cancel-review-card > div + div { border-top: 1px solid #dedfe3; }
        .cancel-review-card span { color: #747984; font-size: 12px; }
        .cancel-review-card strong { font-size: 13px; max-width: 65%; text-align: right; }
        .cancel-review-total strong { color: #d83535; font-size: 20px; }
        .cancel-footer { justify-content: flex-end; gap: 12px; padding: 8px 30px 28px; }
        .cancel-footer .btn { border-radius: 9px; font-weight: 600; min-height: 43px; padding-left: 22px; padding-right: 22px; }
        @media (max-width: 767.98px) { .transfer-fields, .transfer-quote-card { grid-template-columns: repeat(2, minmax(0, 1fr)); } .transfer-fields > .form-group:last-child { grid-column: 1 / -1; } }
        @media (max-width: 575.98px) { .transfer-dialog { margin: .5rem; min-height: calc(100% - 1rem); } .transfer-modal-content { max-height: calc(100vh - 1rem); max-height: calc(100dvh - 1rem); } .rebook-type-grid, .transfer-type-grid, .transfer-current-card, .transfer-fields, .transfer-quote-card { grid-template-columns: minmax(0, 1fr); } .transfer-fields > .form-group:last-child { grid-column: auto; } .rebook-body, .transfer-body { padding: 18px 16px; } .rebook-review-grid { grid-template-columns: 58px 1fr 1fr; } #transferReviewFooter { align-items: stretch; flex-direction: column-reverse; } .transfer-review-actions { display: grid; grid-template-columns: 1fr 1fr; width: 100%; } .transfer-footer .btn { min-width: 0; width: 100%; } }
    </style>

    <x-confirmation-modal />
    @include('admin.ticket.partials.notify-passenger-modal')
@endsection
@push('breadcrumb-plugins')
    <form
        action="{{ route('admin.vehicle.ticket.search', $scope ?? str_replace('admin.vehicle.ticket.', '', request()->route()->getName())) }}"
        method="GET" class="form-inline float-sm-right bg--white">
        <div class="input-group">
            <input type="text" name="search" class="form-control" placeholder="@lang('PNR, reference no., or passenger')"
                aria-label="@lang('Search PNR, reference no., or passenger name')"
                value="{{ $search ?? '' }}">
            <button class="btn btn--primary" type="submit"><i class="fa fa-search"></i></button>
        </div>
    </form>
@endpush

@push('script')
    {{-- <script>
        'use strict';

        $(document).on("click", ".update-booking-date-btn", function(e) {
            e.preventDefault();

            let id = $(this).data('id');
            let dateOfJourney = $(this).data('date-of-journey') || '';

            // Build URL properly (pass base URL from Blade)
            let actionUrl = "{{ url('admin/manage/update-booking-date') }}";
            actionUrl = `${actionUrl}/${id}`;

            $("#updateBookingDateModal").modal('show');
            $("#updateBookingDateForm").attr('action', actionUrl);
            $("#updateBookingDateForm input[name='date_of_journey']").val(dateOfJourney);
        });
    </script> --}}
    {{-- <script>
        'use strict';

        if (false) {

        let requiredSeatsCount = 0;
        let selectedSeatsArray = [];
        let originalDateOfJourney = ''; // <-- NEW: Track the original date

        function updateSeatSelectionUI() {
            $("#selected_seats_display").text(selectedSeatsArray.length > 0 ? selectedSeatsArray.join(', ') : 'None');
            $("#selected_seats_input").val(selectedSeatsArray.join(','));

            // Calculate how many seats are still missing
            let seatsStillNeeded = requiredSeatsCount - selectedSeatsArray.length;

            if (seatsStillNeeded > 0) {
                $("#seats_required_count").text(`Need ${seatsStillNeeded} more seat(s)`);
                $("#seats_required_count").removeClass('text-success').addClass('text-danger');
                $("#submitUpdateBtn").prop('disabled', true);
            } else {
                $("#seats_required_count").text(`All ${requiredSeatsCount} seat(s) selected`);
                $("#seats_required_count").removeClass('text-danger').addClass('text-success');
                $("#submitUpdateBtn").prop('disabled', false);
            }
        }

        $(document).on("click", ".update-booking-date-btn", async function(e) {
            e.preventDefault();

            let id = $(this).data('id');
            let dateOfJourney = $(this).data('date-of-journey') || '';
            let data = $(this).data('json') || '';

            // Reset state
            selectedSeatsArray = data.seats || [];
            requiredSeatsCount = selectedSeatsArray.length;
            originalDateOfJourney = dateOfJourney; // <-- Store it when modal opens

            $("#seat_map_container").html(
                '<p class="text-muted text-center mt-5">Select a new date to view available seats.</p>');
            $("#seats_required_count").text(requiredSeatsCount);
            $("#submitUpdateBtn").prop('disabled', true);

            let url = "{{ url('/admin/manage/update-booking-date') }}";
            let actionUrl = url + '/' + id;
            $("#updateBookingDateForm").attr('action', actionUrl);
            $("#updateBookingDateModal").data('ticket-id', id);

            $("#updateBookingDateModal").modal('show');
            $("#rebook_date").val(dateOfJourney).trigger('change');

            await getSeatLayout(data.date_of_journey, data.id);
            updateSeatSelectionUI();
        });

        $(document).on('change', '#rebook_date', function() {
            let selectedDate = $(this).val();
            let ticketId = $("#updateBookingDateModal").data('ticket-id');

            if (!selectedDate || !ticketId) return;

            $("#seat_map_container").addClass('d-none');
            $("#seat_map_loader").removeClass('d-none');
            $("#submitUpdateBtn").prop('disabled', true);

            getSeatLayout(selectedDate, ticketId);
        });

        async function getSeatLayout(selectedDate, ticketId) {
            return $.ajax({
                url: "{{ url('/admin/manage/get-seat-layout') }}",
                type: "GET",
                data: {
                    ticket_id: ticketId,
                    date: selectedDate
                },
                success: function(response) {
                    if (response.status === 'success') {
                        $("#seat_map_container").html(response.html);

                        let bookedSeats = response.booked_seats || [];
                        let disabledSeats = response.disabled_seats || [];

                        disabledSeats = Array.isArray(disabledSeats) ? disabledSeats : Object.values(
                            disabledSeats || {});
                        bookedSeats = Array.isArray(bookedSeats) ? bookedSeats : Object.values(
                            bookedSeats || {});

                        let conflicts = [];

                        $('.seat').each(function() {
                            let seatText = $(this).text().trim();
                            if (!seatText || $(this).hasClass('comfort-room')) return;

                            let deckNumber = $(this).closest('.seat-plan-inner').data('deck');
                            let seatId = deckNumber + '-' + seatText;

                            let isUnavailable = disabledSeats.includes(seatText) || bookedSeats
                                .includes(seatText);

                            // If there is a conflict, but it's the original date, it's just the passenger's own seat.
                            // We only log a real conflict if the dates are different.
                            if (isUnavailable && selectedSeatsArray.includes(seatId)) {
                                if (selectedDate !== originalDateOfJourney) {
                                    conflicts.push(seatText);
                                    selectedSeatsArray = selectedSeatsArray.filter(s => s !==
                                        seatId);
                                } else {
                                    // If it's the original date, safely ignore the backend saying it's booked
                                    isUnavailable = false;
                                }
                            }

                            if (disabledSeats.includes(seatText)) {
                                $(this).addClass('disabled-seat').attr('title', 'Not Available');
                            } else if (bookedSeats.includes(seatText) && isUnavailable) {
                                $(this).addClass('booked-seat').attr('title', 'Already Booked');
                            } else if (selectedSeatsArray.includes(seatId)) {
                                $(this).addClass('selected').attr('draggable', true).attr('title',
                                    'Your Seat (Drag to move)');
                            }
                        });

                        if (conflicts.length > 0 && selectedDate !== originalDateOfJourney) {
                            alert(
                                `Warning: The seat(s) [ ${conflicts.join(', ')} ] are already booked on this new date. They have been removed from your selection.\n\nPlease click an available seat on the layout to replace them.`
                            );
                        }

                        updateSeatSelectionUI();

                        $("#seat_map_loader").addClass('d-none');
                        $("#seat_map_container").removeClass('d-none');
                    }
                },
                error: function() {
                    alert('Failed to load seat map. Please check your connection.');
                    $("#seat_map_loader").addClass('d-none');
                    $("#seat_map_container").removeClass('d-none');
                }
            });
        }

        // --- Drag and Drop logic remains exactly the same as the previous step ---
        $(document).on('dragstart', '.seat.selected', function(e) {
            let seatText = $(this).text().trim();
            let deckNumber = $(this).closest('.seat-plan-inner').data('deck');
            e.originalEvent.dataTransfer.setData('sourceSeatId', deckNumber + '-' + seatText);
        });

        $(document).on('dragover', '.seat:not(.disabled-seat):not(.booked-seat):not(.comfort-room):not(.selected)',
            function(e) {
                e.preventDefault();
                $(this).addClass('drag-over');
            });

        $(document).on('dragleave', '.seat', function(e) {
            $(this).removeClass('drag-over');
        });

        $(document).on('drop', '.seat:not(.disabled-seat):not(.booked-seat):not(.comfort-room):not(.selected)', function(
            e) {
            e.preventDefault();
            $(this).removeClass('drag-over');

            let sourceSeatId = e.originalEvent.dataTransfer.getData('sourceSeatId');
            if (!sourceSeatId) return;

            let targetSeatText = $(this).text().trim();
            let targetDeckNumber = $(this).closest('.seat-plan-inner').data('deck');
            let targetSeatId = targetDeckNumber + '-' + targetSeatText;

            $('.seat.selected').each(function() {
                let txt = $(this).text().trim();
                let dck = $(this).closest('.seat-plan-inner').data('deck');
                if (dck + '-' + txt === sourceSeatId) {
                    $(this).removeClass('selected').removeAttr('draggable').removeAttr('title');
                }
            });

            $(this).addClass('selected').attr('draggable', true).attr('title', 'Your Seat (Drag to move)');

            let index = selectedSeatsArray.indexOf(sourceSeatId);
            if (index !== -1) {
                selectedSeatsArray[index] = targetSeatId;
            }

            updateSeatSelectionUI();
        });

        $(document).on('click', '.seat:not(.disabled-seat):not(.booked-seat):not(.comfort-room)', function() {
            let seatText = $(this).text().trim();
            if (!seatText) return;

            let deckNumber = $(this).closest('.seat-plan-inner').data('deck');
            let seatId = deckNumber + '-' + seatText;

            if ($(this).hasClass('selected')) {
                // Deselect the seat if they click it
                $(this).removeClass('selected').removeAttr('draggable').removeAttr('title');
                selectedSeatsArray = selectedSeatsArray.filter(s => s !== seatId);
            } else {
                // Try to select a new seat
                if (selectedSeatsArray.length >= requiredSeatsCount) {
                    alert(
                        `You already have all ${requiredSeatsCount} seat(s). Drag them to move them, or click one to deselect it first.`
                        );
                    return;
                }

                // Claim the empty seat, add the selection class, and make it draggable
                $(this).addClass('selected').attr('draggable', true).attr('title', 'Your Seat (Drag to move)');
                selectedSeatsArray.push(seatId);
            }

            // Update the countdown and hidden inputs
            updateSeatSelectionUI();
        });
        }
    </script> --}}
    <script>
        'use strict';

        const formatSeatLabel = value => (Array.isArray(value) ? value : String(value ?? '').split(','))
            .map(seat => String(seat).trim().replace(/^\d+-/, ''))
            .filter(Boolean)
            .join(', ');

        (function($) {
            const rebookModal = new bootstrap.Modal(document.getElementById('rebookModal'));
            const csrfToken = "{{ csrf_token() }}";
            let rebookData = null;
            let rebookType = null;
            let rebookStage = 'type';
            let rebookAvailability = null;
            let rebookSeats = [];

            const escapeHtml = value => $('<div>').text(value ?? '').html();

            function validationMessage(xhr) {
                const errors = xhr.responseJSON?.errors;
                if (errors) return Object.values(errors).flat()[0];
                return xhr.responseJSON?.message || 'Unable to process the rebooking request.';
            }

            function showStage(stage) {
                rebookStage = stage;
                $('.rebook-stage').addClass('d-none');
                $(`.rebook-stage[data-stage="${stage}"]`).removeClass('d-none');

                const step = stage === 'type' ? 1 : (stage === 'selection' ? 2 : 3);
                $('[data-progress]').each(function() {
                    const number = Number($(this).data('progress'));
                    $(this).toggleClass('active', number < step).toggleClass('current', number === step);
                    $(this).html(number < step ? '<i class="las la-check"></i>' : number);
                });

                $('#rebookBackBtn').text(stage === 'type' ? 'Cancel' : '← Back');
                $('#rebookContinueBtn').toggleClass('d-none', stage === 'review');
                $('#rebookConfirmBtn').toggleClass('d-none', stage !== 'review');
                $('#rebookConfirmBtn').prop('disabled', stage === 'review' && !$('#rebookAuthorizationCode').val().trim());
                $('#rebookContinueBtn').prop('disabled', stage === 'type' ? !rebookType : true);
            }

            function openRebooking(optionsUrl) {
                rebookData = null;
                rebookType = null;
                rebookAvailability = null;
                rebookSeats = [];
                $('#rebookReason, #rebookAuthorizationCode, #rebookApprovalRemarks').val('');
                $('#rebookReasonChips').empty();
                $('.rebook-type-card').removeClass('selected');
                $('.rebook-type-card[data-type="new_trip"]').prop('disabled', false);
                $('#rebookTypeNotice').addClass('d-none').text('');
                $('.rebook-stage').addClass('d-none');
                $('.rebook-stage[data-stage="loading"]').removeClass('d-none');
                $('#rebookPnr, #rebookReference').text('…');
                $('#rebookContinueBtn').prop('disabled', true).removeClass('d-none');
                $('#rebookConfirmBtn').addClass('d-none');
                rebookModal.show();

                $.getJSON(optionsUrl).done(function(data) {
                    rebookData = data;
                    $('#rebookPnr').text(data.booking.pnr);
                    $('#rebookReference').text(data.booking.reference);
                    $('#rebookDate').attr({
                        min: '{{ now()->format('Y-m-d') }}',
                        max: data.max_date
                    }).val(data.booking.date);
                    $('#rebookTrip').html(data.trips.map(trip =>
                        `<option value="${trip.id}">${escapeHtml(trip.label)} · ${escapeHtml(trip.route)}</option>`
                    ).join(''));
                    $('#rebookReasonChips').html(data.reasons.map(reason =>
                        `<button type="button" class="refund-reason-chip rebook-reason-chip" data-reason="${escapeHtml(reason)}">${escapeHtml(reason)}</button>`
                    ).join(''));
                    const hasAlternateTrips = data.trips.length > 0;
                    $('.rebook-type-card[data-type="new_trip"]').prop('disabled', !hasAlternateTrips);
                    $('#rebookTypeNotice')
                        .toggleClass('d-none', !data.alternate_trip_message)
                        .text(data.alternate_trip_message || '');
                    showStage('type');
                }).fail(function(xhr) {
                    notify('error', validationMessage(xhr));
                    rebookModal.hide();
                });
            }

            $(document).on('click', '.update-booking-date-btn', function(event) {
                event.preventDefault();
                openRebooking($(this).data('options-url'));
            });

            @php
                $autoRebookUrl = null;
                if (request('rebook_ticket')) {
                    $autoRebookUrl = route('admin.trip.ticket.rebook.options', array_filter([
                        request('rebook_ticket'),
                        'slip_id' => request('slip_id'),
                    ]));
                }
            @endphp
            const autoRebookUrl = @json($autoRebookUrl);
            if (autoRebookUrl) {
                const cleanUrl = new URL(window.location.href);
                cleanUrl.searchParams.delete('rebook_ticket');
                cleanUrl.searchParams.delete('slip_id');
                window.history.replaceState({}, '', cleanUrl.toString());
                openRebooking(autoRebookUrl);
            }

            $('.rebook-type-card').on('click', function() {
                rebookType = $(this).data('type');
                $('.rebook-type-card').removeClass('selected');
                $(this).addClass('selected');
                $('#rebookContinueBtn').prop('disabled', false);
            });

            $(document).on('click', '.rebook-reason-chip', function() {
                $('#rebookReason').val($(this).data('reason')).trigger('input').focus();
                $('.rebook-reason-chip').removeClass('active');
                $(this).addClass('active');
            });

            $('#rebookReason').on('input', function() {
                const reason = $(this).val().trim();
                $('.rebook-reason-chip').each(function() {
                    $(this).toggleClass('active', $(this).data('reason') === reason);
                });
            });

            function configureSelectionStage() {
                const isNewTrip = rebookType === 'new_trip';
                const needsDate = rebookType !== 'change_seat';
                const original = rebookData.booking;

                $('#rebookTripField').toggleClass('d-none', !isNewTrip);
                $('#rebookDateField').toggleClass('d-none', !needsDate);
                $('#rebookAvailability').addClass('d-none');
                $('#rebookContinueBtn').prop('disabled', true);
                $('#rebookDate').val(original.date);

                if (rebookType === 'change_date') {
                    $('#rebookContext').text(`Same trip (${original.bus_type} · ${original.time}). Seats are rechecked for the selected date.`);
                } else if (rebookType === 'new_trip') {
                    $('#rebookContext').text('Available trips already match the original fare and pickup/drop-off stoppages.');
                } else {
                    $('#rebookContext').text(`Same trip and travel date (${original.date_display} · ${original.time}). Choose a replacement seat.`);
                }

                if (isNewTrip && !rebookData.trips.length) {
                    notify('error', 'No alternate trips currently match the original fare and stoppages.');
                    return;
                }

                loadAvailability();
            }

            function loadAvailability() {
                const date = rebookType === 'change_seat' ? rebookData.booking.date : $('#rebookDate').val();
                const tripId = rebookType === 'new_trip' ? $('#rebookTrip').val() : rebookData.booking.trip_id;
                if (!date || (rebookType === 'new_trip' && !tripId)) return;

                $('#rebookAvailability').addClass('d-none');
                $('#rebookAvailabilityLoader').removeClass('d-none');
                $('#rebookContinueBtn').prop('disabled', true);

                $.getJSON(rebookData.availability_url, {
                    type: rebookType,
                    date,
                    trip_id: tripId
                }).done(function(data) {
                    rebookAvailability = data;
                    rebookSeats = rebookType === 'change_seat' ? [] : [...data.selected_seats];
                    $('#rebookAvailabilityDate').text(data.after.date_display);
                    $('#rebookSeatMap').html(data.html);
                    applySeatAvailability(data);
                    updateSeatAssignment();
                    $('#rebookAvailability').removeClass('d-none');
                }).fail(function(xhr) {
                    rebookAvailability = null;
                    rebookSeats = [];
                    notify('error', validationMessage(xhr));
                }).always(function() {
                    $('#rebookAvailabilityLoader').addClass('d-none');
                });
            }

            function seatId(element) {
                const canonicalSeat = $(element).attr('data-seat');
                if (canonicalSeat) return String(canonicalSeat).trim();

                const seat = $(element).attr('data-label') || $(element).clone().children().remove().end().text().trim();
                const deck = $(element).closest('.seat-plan-inner').data('deck');
                return `${deck}-${seat}`;
            }

            function applySeatAvailability(data) {
                const booked = data.booked_seats || [];
                const disabled = data.disabled_seats || [];
                const availableIds = [];

                $('#rebookSeatMap .seat').each(function() {
                    if ($(this).hasClass('comfort-room')) return;
                    const seat = String($(this).attr('data-label') || '').trim();
                    const id = seatId(this);
                    const isDisabled = disabled.includes(seat) || disabled.includes(id);
                    const unavailable = booked.includes(id) || isDisabled || $(this).find('del').length;

                    $(this).removeClass('selected booked-seat disabled-seat');
                    if (isDisabled || $(this).find('del').length) {
                        $(this).addClass('disabled-seat');
                    } else if (booked.includes(id)) {
                        $(this).addClass('booked-seat');
                    } else {
                        availableIds.push(id);
                    }
                });

                rebookSeats = rebookSeats.filter(id => availableIds.includes(id)).slice(0, data.required_seats);
                rebookSeats.forEach(id => {
                    $('#rebookSeatMap .seat').filter(function() {
                        return !$(this).hasClass('comfort-room') && seatId(this) === id;
                    }).addClass('selected');
                });
            }

            function updateSeatAssignment() {
                const required = Number(rebookAvailability?.required_seats || 0);
                const originalSeats = [...(rebookData?.booking?.seats || [])].sort().join('|');
                const selectedSeats = [...rebookSeats].sort().join('|');
                const hasRequiredSeats = rebookSeats.length === required;
                const hasChanged = rebookType === 'change_seat' ? selectedSeats !== originalSeats :
                    (rebookType === 'change_date' ? $('#rebookDate').val() !== rebookData.booking.date : true);
                $('#rebookAssignmentList').html(rebookSeats.map((seat, index) =>
                    `<span class="rebook-assignment">Ticket ${index + 1}<br>${escapeHtml(formatSeatLabel(seat))}</span>`
                ).join(''));
                const pendingText = hasRequiredSeats && !hasChanged
                    ? (rebookType === 'change_date' ? 'Choose a different date' : 'Choose a different seat')
                    : `${rebookSeats.length} of ${required} assigned`;
                $('#rebookSeatStatus').text(hasRequiredSeats && hasChanged ? '✓ All assigned' : pendingText);
                $('#rebookContinueBtn').prop('disabled', !hasRequiredSeats || !hasChanged);
            }

            $('#rebookDate, #rebookTrip').on('change', loadAvailability);

            $(document).on('click.rebook', '#rebookSeatMap .seat:not(.disabled-seat):not(.booked-seat):not(.comfort-room)', function() {
                const id = seatId(this);
                const required = Number(rebookAvailability?.required_seats || 0);

                if ($(this).hasClass('selected')) {
                    $(this).removeClass('selected');
                    rebookSeats = rebookSeats.filter(seat => seat !== id);
                } else if (rebookSeats.length < required) {
                    $(this).addClass('selected');
                    rebookSeats.push(id);
                } else {
                    notify('error', `Only ${required} seat(s) may be selected.`);
                }

                updateSeatAssignment();
            });

            function fillReview() {
                const before = rebookAvailability.before;
                const after = rebookAvailability.after;
                $('#reviewPassengerType').text(`${before.passenger_name} · ${before.passenger_type}`);
                $('#reviewReference').text(before.reference);
                $('#reviewBeforeDate').text(before.date_display);
                $('#reviewAfterDate').text(after.date_display);
                $('#reviewBeforeTime').text(before.time);
                $('#reviewAfterTime').text(after.time);
                $('#reviewBeforeBus').text(before.bus_type);
                $('#reviewAfterBus').text(after.bus_type);
                $('#reviewBeforeSeat').text(formatSeatLabel(before.seats));
                $('#reviewAfterSeat').text(formatSeatLabel(rebookSeats));
            }

            $('#rebookContinueBtn').on('click', function() {
                if (rebookStage === 'type') {
                    showStage('selection');
                    configureSelectionStage();
                    return;
                }

                if (rebookStage === 'selection' && rebookAvailability &&
                    rebookSeats.length === Number(rebookAvailability.required_seats)) {
                    fillReview();
                    showStage('review');
                }
            });

            $('#rebookBackBtn').on('click', function() {
                if (rebookStage === 'type') {
                    rebookModal.hide();
                } else if (rebookStage === 'selection') {
                    showStage('type');
                } else {
                    $('#rebookAuthorizationCode').val('');
                    showStage('selection');
                    updateSeatAssignment();
                }
            });

            $('#rebookAuthorizationCode').on('input', function() {
                $('#rebookConfirmBtn').prop('disabled', !$(this).val().trim());
            });

            $('#rebookConfirmBtn').on('click', function() {
                const button = $(this);
                const originalLabel = button.html();
                const printWindow = window.open('', '_blank');
                const payload = {
                    _token: csrfToken,
                    type: rebookType,
                    date: rebookType === 'change_seat' ? rebookData.booking.date : $('#rebookDate').val(),
                    trip_id: rebookType === 'new_trip' ? $('#rebookTrip').val() : rebookData.booking.trip_id,
                    seats: rebookSeats,
                    reason: $('#rebookReason').val(),
                    approval_remarks: $('#rebookApprovalRemarks').val(),
                    authorization_code: $('#rebookAuthorizationCode').val()
                };

                button.prop('disabled', true).html('<i class="las la-spinner la-spin"></i> Confirming…');
                $.ajax({
                    url: rebookData.confirm_url,
                    method: 'POST',
                    data: payload,
                    dataType: 'json'
                }).done(function(result) {
                    notify('success', result.message);
                    if (printWindow) {
                        printWindow.location = result.print_url;
                    } else {
                        window.open(result.print_url, '_blank');
                    }
                    rebookModal.hide();
                    setTimeout(() => window.location.reload(), 1200);
                }).fail(function(xhr) {
                    if (printWindow) printWindow.close();
                    notify('error', validationMessage(xhr));
                    button.prop('disabled', false).html(originalLabel);
                    $('#rebookAuthorizationCode').val('').attr('type', 'password');
                    showStage('selection');
                    loadAvailability();
                });
            });

            $('#rebookModal').on('hide.bs.modal hidden.bs.modal', function() {
                $('#rebookAuthorizationCode').val('').attr('type', 'password');
            });
        })(jQuery);

        (function($) {
            const modal = new bootstrap.Modal(document.getElementById('transferTicketModal'));
            const currency = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
            const csrfToken = "{{ csrf_token() }}";
            let data = null;
            let transferType = null;
            let availability = null;
            let selectedSeat = null;
            let holdToken = null;
            let holdExpiresAt = null;
            let holdTimer = null;
            let finalizingTransfer = false;
            let availabilityRequest = null;
            let availabilityLoadTimer = null;

            const escapeHtml = value => $('<div>').text(value ?? '').html();
            const errorMessage = xhr => {
                const errors = xhr.responseJSON?.errors;
                if (errors) return Object.values(errors).flat()[0];

                const responseMessage = String(xhr.responseJSON?.message || '').trim();
                if (xhr.status < 500 && responseMessage && !['Server Error', 'Internal Server Error'].includes(responseMessage)) {
                    return responseMessage;
                }

                const statusMessages = {
                    0: 'The server could not be reached. Check the connection and try again. No ticket changes were saved.',
                    401: 'Your login session is no longer valid. Sign in again before retrying the transfer.',
                    403: 'Your account is not permitted to perform this ticket transfer.',
                    404: 'The ticket, trip, or dropping point is no longer available. Refresh the page and select the transfer again.',
                    419: 'Your session expired before the transfer was completed. Refresh the page and try again.',
                    429: 'Too many requests were sent. Wait a moment, then try the transfer again.',
                    500: 'The server could not complete the transfer. No ticket changes were saved. Refresh the page and try again; if it continues, contact support.',
                    503: 'The transfer service is temporarily unavailable. No ticket changes were saved. Try again shortly.'
                };

                return statusMessages[xhr.status] ||
                    'The transfer could not be completed. No ticket changes were saved. Refresh the options and try again.';
            };

            function clearTransferError() {
                $('#transferErrorAlert').addClass('d-none');
                $('#transferErrorReason').text('');
            }

            function showTransferError(error) {
                const reason = typeof error === 'string' ? error : errorMessage(error);
                $('#transferErrorReason').text(reason);
                $('#transferErrorAlert').removeClass('d-none');
                $('.transfer-body').scrollTop(0);
                notify('error', reason);
            }

            function clearHoldState() {
                window.clearInterval(holdTimer);
                holdTimer = null;
                holdToken = null;
                holdExpiresAt = null;
                $('#transferHoldCountdown').text('15:00');
                $('#transferConfirmBtn').prop('disabled', true);
            }

            function releaseTransferHold(useBeacon = false) {
                if (!holdToken || !data?.release_url) return null;

                const token = holdToken;
                const releaseUrl = data.release_url;
                clearHoldState();

                if (useBeacon && navigator.sendBeacon) {
                    const body = new FormData();
                    body.append('_token', csrfToken);
                    body.append('hold_token', token);
                    navigator.sendBeacon(releaseUrl, body);
                    return null;
                }

                return $.ajax({
                    url: releaseUrl,
                    method: 'POST',
                    dataType: 'json',
                    data: {
                        _token: csrfToken,
                        hold_token: token
                    }
                });
            }

            function showTransferStage(stage) {
                const reviewing = stage === 'review';
                $('#transferForm').toggleClass('d-none', reviewing);
                $('#transferReview').toggleClass('d-none', !reviewing);
                $('#transferSelectionFooter').toggleClass('d-none', reviewing);
                $('#transferReviewFooter').toggleClass('d-none', !reviewing);
                $('#transferModalMeta').toggleClass('d-none', reviewing);

                if (reviewing) {
                    $('#transferModalTitle').text('Review & Confirm Transfer');
                    window.setTimeout(() => $('#transferAuthorizationCode').trigger('focus'), 150);
                } else {
                    const pnr = data?.booking?.pnr || '...';
                    $('#transferModalTitle').html(`Transfer Ticket &middot; <span id="transferPnr">${escapeHtml(pnr)}</span>`);
                }
            }

            function clearTransferSelectScrollLock(select) {
                const instance = $(select).data('select2');
                if (!instance?.id || !instance.$container) return;

                instance.$container.parents().off(`scroll.select2.${instance.id}`);
            }

            function clearAllTransferSelectScrollLocks() {
                $('#transferTrip, #transferDrop, #transferManagementReason').each(function() {
                    clearTransferSelectScrollLock(this);
                });
            }

            function initializeTransferSelects() {
                if (!$.fn.select2) return;

                $('#transferTrip, #transferDrop, #transferManagementReason').each(function() {
                    const select = $(this);
                    if (select.hasClass('select2-hidden-accessible')) {
                        clearTransferSelectScrollLock(this);
                        select.select2('destroy');
                    }
                    select.select2({
                        dropdownParent: $('#transferTicketModal'),
                        dropdownCssClass: 'transfer-select-dropdown',
                        minimumResultsForSearch: 0,
                        width: '100%'
                    });
                    select.off('.transferScrollLock').on('select2:close.transferScrollLock', function() {
                        const element = this;
                        window.setTimeout(() => clearTransferSelectScrollLock(element), 0);
                    });
                });
            }

            function resetTransfer() {
                if (availabilityRequest) {
                    availabilityRequest.abort();
                    availabilityRequest = null;
                }
                window.clearTimeout(availabilityLoadTimer);
                availabilityLoadTimer = null;
                data = null;
                transferType = null;
                availability = null;
                selectedSeat = null;
                finalizingTransfer = false;
                clearHoldState();
                $('.transfer-type-card').removeClass('selected');
                $('#transferForm, #transferSelection, #transferAvailability, #transferAvailabilityLoader, #transferReview')
                    .addClass('d-none');
                $('#transferQuoteCard, #transferDropHint').addClass('d-none');
                $('#transferManagementReasonField, #transferPassengerReasonField').addClass('d-none');
                clearTransferError();
                $('#transferLoader').removeClass('d-none');
                $('#transferAuthorizationCode, #transferApprovalRemarks, #transferPassengerReason').val('');
                $('#transferManagementReason').val('').trigger('change.select2');
                $('#transferPaymentMethod').val('');
                $('#transferReviewBtn, #transferConfirmBtn').prop('disabled', true);
                $('#transferSelectionFooter').removeClass('d-none');
                $('#transferReviewFooter').addClass('d-none');
                $('#transferModalMeta').removeClass('d-none');
            }

            function openTransfer(optionsUrl) {
                releaseTransferHold();
                resetTransfer();
                $('#transferPnr, #transferReference, #transferPassenger').text('...');
                modal.show();

                $.getJSON(optionsUrl).done(function(response) {
                    data = response;
                    const booking = data.booking;
                    $('#transferPnr').text(booking.pnr);
                    $('#transferReference').text(booking.reference);
                    $('#transferPassenger').text(`${booking.passenger_name} · ${booking.passenger_type}`);
                    $('#transferCurrentTrip').text(`${booking.trip} · ${booking.pickup} to ${booking.drop}`);
                    $('#transferCurrentSchedule').text(`${booking.date_display} · ${booking.time}`);
                    $('#transferCurrentSeatFare').text(`${formatSeatLabel(booking.seat)} · ${currency.format(booking.fare)}`);
                    $('#transferDate').attr({ min: data.min_date, max: data.max_date }).val(booking.date);
                    $('#transferTrip').html(data.trips.map(trip =>
                        `<option value="${trip.id}">${escapeHtml(trip.label)} · ${escapeHtml(trip.bus_type)}</option>`
                    ).join(''));
                    if (data.trips.some(trip => String(trip.id) === String(booking.trip_id))) {
                        $('#transferTrip').val(String(booking.trip_id));
                    }
                    $('#transferManagementReason').html('<option value="">Select reason</option>' +
                        data.transfer_reasons.map(reason => `<option value="${escapeHtml(reason)}">${escapeHtml(reason)}</option>`).join(''));
                    updateTransferDrops(isCurrentTransferTrip() ? booking.drop_id : null);
                    initializeTransferSelects();
                    syncTransferTargetMode();
                    $('#transferLoader').addClass('d-none');
                    $('#transferForm, #transferSelection').removeClass('d-none');
                    showTransferStage('selection');

                    if (isCurrentTransferTrip() && data.initial_availability) {
                        renderInitialTransferAvailability();
                    }

                    if (!data.trips.length) {
                        showTransferError('No active trip is available from this pickup point.');
                    }
                }).fail(function(xhr) {
                    $('#transferLoader').addClass('d-none');
                    showTransferError(xhr);
                });
            }

            $(document).on('click', '.transfer-ticket-btn', function(event) {
                event.preventDefault();
                openTransfer($(this).data('options-url'));
            });

            $('.transfer-type-card').on('click', function() {
                transferType = $(this).data('transfer-type');
                $('.transfer-type-card').removeClass('selected');
                $(this).addClass('selected');
                $('#transferManagementReasonField').removeClass('d-none');
                $('#transferPassengerReasonField').toggleClass('d-none', transferType !== 'passenger');
                if (transferType === 'passenger') {
                    $('#transferManagementReason').val('Passenger Request').trigger('change');
                } else if ($('#transferManagementReason').val() === 'Passenger Request') {
                    $('#transferManagementReason').val('').trigger('change');
                }
                loadTransferAvailability();
            });

            function selectedTrip() {
                return data?.trips?.find(trip => String(trip.id) === String($('#transferTrip').val()));
            }

            function isCurrentTransferTrip() {
                return data && String($('#transferTrip').val()) === String(data.booking.trip_id);
            }

            function updateTransferDrops(preferredDrop = null) {
                const trip = selectedTrip();
                const options = (trip?.drops || []).map(drop => {
                    const kmPost = drop.km_post !== null && drop.km_post !== undefined
                        ? ` - KM ${escapeHtml(drop.km_post)}`
                        : '';
                    return `<option value="${drop.id}">${escapeHtml(drop.name)}${kmPost} - ${currency.format(drop.fare)}</option>`;
                }).join('');
                $('#transferDrop').html(`<option value="">Select dropping point</option>${options}`);

                if (preferredDrop !== null && (trip?.drops || []).some(drop => String(drop.id) === String(preferredDrop))) {
                    $('#transferDrop').val(String(preferredDrop));
                } else {
                    $('#transferDrop').val('');
                }
                $('#transferDrop').trigger('change.select2');
            }

            function syncTransferTargetMode() {
                const sameTrip = isCurrentTransferTrip();
                $('#transferDate').prop('disabled', sameTrip);
                if (sameTrip) {
                    $('#transferDate').val(data.booking.date);
                } else if ($('#transferDate').val() < data.min_date || $('#transferDate').val() > data.max_date) {
                    $('#transferDate').val(data.default_date);
                }
                $('#transferDropHint').toggleClass('d-none', !sameTrip);
            }

            function renderInitialTransferAvailability() {
                const response = data.initial_availability;
                if (!response) return;

                availability = null;
                $('#transferQuoteCard, #transferPaymentMethodField').addClass('d-none');
                $('#transferSeatMap').html(response.html);
                applyTransferSeatAvailability(response);
                $('#transferAvailabilityDate').text(`${response.date_display} · ${response.time}`);
                $('#transferAvailability').removeClass('d-none');
            }

            function queueTransferAvailability(renderCurrentTrip = false) {
                window.clearTimeout(availabilityLoadTimer);
                availabilityLoadTimer = window.setTimeout(function() {
                    availabilityLoadTimer = null;
                    clearAllTransferSelectScrollLocks();
                    if (renderCurrentTrip && isCurrentTransferTrip() && data.initial_availability) {
                        renderInitialTransferAvailability();
                    }
                    loadTransferAvailability();
                }, 0);
            }

            $('#transferTrip').on('change', function() {
                updateTransferDrops(isCurrentTransferTrip() ? data.booking.drop_id : null);
                syncTransferTargetMode();
                queueTransferAvailability(true);
            });
            $('#transferDate, #transferDrop').on('change', function() {
                syncTransferTargetMode();
                queueTransferAvailability();
            });
            $('#transferManagementReason').on('change', function() {
                updateTransferSelectionState();
            });
            $('#transferPassengerReason, #transferPaymentMethod').on('input change', updateTransferSelectionState);
            $('#transferAuthorizationCode').on('input', updateTransferConfirmationState);

            function loadTransferAvailability() {
                if (availabilityRequest) {
                    availabilityRequest.abort();
                    availabilityRequest = null;
                }

                if (!data || !transferType || !$('#transferDate').val() || !$('#transferTrip').val() || !$('#transferDrop').val()) {
                    availability = null;
                    if (!data?.initial_availability || !isCurrentTransferTrip()) {
                        selectedSeat = null;
                        $('#transferAvailability').addClass('d-none');
                    }
                    updateTransferSelectionState();
                    return;
                }

                availability = null;
                selectedSeat = null;
                clearTransferError();
                $('#transferDropHint').addClass('d-none');
                $('#transferAvailability').addClass('d-none');
                $('#transferAvailabilityLoader').removeClass('d-none');
                updateTransferSelectionState();

                const request = $.getJSON(data.availability_url, {
                    transfer_type: transferType,
                    date: $('#transferDate').val(),
                    trip_id: $('#transferTrip').val(),
                    dropping_point: $('#transferDrop').val()
                }).done(function(response) {
                    availability = response;
                    $('#transferSeatMap').html(response.html);
                    applyTransferSeatAvailability(response);
                    showTransferQuote(response);
                    $('#transferAvailabilityDate').text(`${response.after.date_display} · ${response.after.time}`);
                    $('#transferAvailability').removeClass('d-none');
                }).fail(function(xhr) {
                    if (xhr.statusText !== 'abort') {
                        showTransferError(xhr);
                    }
                }).always(function() {
                    if (availabilityRequest === request) {
                        availabilityRequest = null;
                        $('#transferAvailabilityLoader').addClass('d-none');
                        updateTransferSelectionState();
                    }
                });
                availabilityRequest = request;
            }

            function transferSeatId(element) {
                const canonical = $(element).attr('data-seat');
                if (canonical) return String(canonical).trim();
                const label = $(element).attr('data-label') || $(element).clone().children().remove().end().text().trim();
                const deck = $(element).closest('.seat-plan-inner').data('deck');
                return `${deck}-${label}`;
            }

            function applyTransferSeatAvailability(response) {
                const booked = response.booked_seats || [];
                const disabled = response.disabled_seats || [];
                const preselected = response.selected_seats || [];
                const restrictToCurrentSeat = Boolean(response.same_trip_drop_edit);
                selectedSeat = null;
                $('#transferSeatMap .seat').each(function() {
                    if ($(this).hasClass('comfort-room')) return;
                    const label = String($(this).attr('data-label') || '').trim();
                    const id = transferSeatId(this);
                    const isPreselected = preselected.includes(id) || preselected.includes(label);
                    const isDisabled = disabled.includes(label) || disabled.includes(id) || $(this).find('del').length;
                    $(this).removeClass('selected booked-seat disabled-seat');
                    if (isPreselected) {
                        $(this).addClass('selected');
                        selectedSeat = id;
                    } else if (restrictToCurrentSeat || isDisabled) {
                        $(this).addClass('disabled-seat');
                    } else if (booked.includes(id)) {
                        $(this).addClass('booked-seat');
                    }
                });
                $('#transferSeatStatus').text(selectedSeat
                    ? `Assigned · ${formatSeatLabel(selectedSeat)}`
                    : '0 of 1 assigned');
            }

            function showTransferQuote(response) {
                const quote = response.quote;
                $('#transferQuoteCard').removeClass('d-none');
                $('#transferStatus').text(quote.status);
                $('#transferOriginalFare').text(currency.format(quote.original_fare));
                $('#transferSelectedFare').text(currency.format(quote.selected_fare));

                if (Number(quote.amount_due) > 0) {
                    $('#transferAdjustmentLabel').text('Amount Due');
                    $('#transferAdjustment').text(currency.format(quote.amount_due));
                } else if (Number(quote.refund_amount) > 0) {
                    $('#transferAdjustmentLabel').text('Refund Due');
                    $('#transferAdjustment').text(`-${currency.format(quote.refund_amount)}`);
                } else if (quote.status === 'Downgraded') {
                    $('#transferAdjustmentLabel').text('Fare Retained');
                    $('#transferAdjustment').text(currency.format(quote.final_fare));
                } else {
                    $('#transferAdjustmentLabel').text('Fare Adjustment');
                    $('#transferAdjustment').text(currency.format(0));
                }

                $('#transferPaymentMethodField').toggleClass('d-none', Number(quote.amount_due) <= 0);
                if (Number(quote.amount_due) <= 0) $('#transferPaymentMethod').val('');
            }

            $(document).on('click.transfer', '#transferSeatMap .seat:not(.disabled-seat):not(.booked-seat):not(.comfort-room)', function() {
                $('#transferSeatMap .seat').removeClass('selected');
                $(this).addClass('selected');
                selectedSeat = transferSeatId(this);
                $('#transferSeatStatus').text(`Assigned · ${formatSeatLabel(selectedSeat)}`);
                updateTransferSelectionState();
            });

            function transferSelectionIsValid() {
                const transferReasonValid = Boolean($('#transferManagementReason').val());
                const paymentValid = !availability || Number(availability.quote.amount_due) <= 0 || $('#transferPaymentMethod').val();
                return Boolean(availability && selectedSeat && transferReasonValid && paymentValid);
            }

            function updateTransferSelectionState() {
                $('#transferReviewBtn').prop('disabled', !transferSelectionIsValid());
            }

            function updateTransferConfirmationState() {
                $('#transferConfirmBtn').prop('disabled', !(holdToken && $('#transferAuthorizationCode').val().trim()));
            }

            function transferPayload() {
                return {
                    _token: csrfToken,
                    transfer_type: transferType,
                    date: $('#transferDate').val(),
                    trip_id: $('#transferTrip').val(),
                    dropping_point: $('#transferDrop').val(),
                    management_reason: $('#transferManagementReason').val(),
                    passenger_reason: $('#transferPassengerReason').val(),
                    payment_method: $('#transferPaymentMethod').val()
                };
            }

            function transferReasonText() {
                const reason = $('#transferManagementReason').val();
                const details = $('#transferPassengerReason').val().trim();
                return reason === 'Passenger Request' && details ? `${reason}: ${details}` : reason;
            }

            function fillTransferReview() {
                const booking = data.booking;
                const next = availability.after;
                const quote = availability.quote;
                const isManagement = transferType === 'management';
                const amountDue = Number(quote.amount_due) || 0;
                const refund = Number(quote.refund_amount) || 0;

                $('#transferReviewType').text(isManagement ? 'Management Transfer' : 'Passenger Transfer');
                $('#transferReviewPassenger').text(`${booking.passenger_name} \u00b7 PNR ${booking.pnr} \u00b7 Ref ${booking.reference}`);
                $('#transferReviewFromTrip').text(`${booking.bus_type} \u00b7 ${booking.trip}`);
                $('#transferReviewFromDetails').text(`${booking.time} \u00b7 ${booking.date_display} \u00b7 Seat ${formatSeatLabel(booking.seat)} \u00b7 ${booking.drop} \u00b7 ${currency.format(booking.fare)}`);
                $('#transferReviewToTrip').text(`${next.bus_type} \u00b7 ${next.trip}`);
                $('#transferReviewToDetails').text(`${next.time} \u00b7 ${next.date_display} \u00b7 Seat ${formatSeatLabel(selectedSeat)} \u00b7 ${next.drop} \u00b7 ${currency.format(next.fare)}`);
                $('#transferReviewReason').text(transferReasonText());
                $('#transferHeldSeat').text(formatSeatLabel(selectedSeat));

                if (amountDue > 0) {
                    $('#transferReviewAdjustmentLabel').text('Fare difference (amount due)');
                    $('#transferReviewAdjustment').text(currency.format(amountDue));
                    $('#transferReviewTotalLabel').text('To collect');
                    $('#transferReviewTotal').text(currency.format(amountDue));
                } else if (refund > 0) {
                    $('#transferReviewAdjustmentLabel').text('Fare difference (refundable)');
                    $('#transferReviewAdjustment').text(currency.format(refund));
                    $('#transferReviewTotalLabel').text('To refund');
                    $('#transferReviewTotal').text(`-${currency.format(refund)}`);
                } else {
                    $('#transferReviewAdjustmentLabel').text('Fare adjustment');
                    $('#transferReviewAdjustment').text(currency.format(0));
                    $('#transferReviewTotalLabel').text('Final fare');
                    $('#transferReviewTotal').text(currency.format(quote.final_fare));
                }
            }

            function startHoldCountdown(expiresAt) {
                window.clearInterval(holdTimer);
                holdExpiresAt = expiresAt;

                const tick = function() {
                    const remaining = Math.max(0, Math.ceil((Date.parse(holdExpiresAt) - Date.now()) / 1000));
                    const minutes = String(Math.floor(remaining / 60)).padStart(2, '0');
                    const seconds = String(remaining % 60).padStart(2, '0');
                    $('#transferHoldCountdown').text(`${minutes}:${seconds}`);

                    if (remaining <= 0) {
                        releaseTransferHold();
                        showTransferStage('selection');
                        loadTransferAvailability();
                        showTransferError('The 15-minute seat hold expired. Select the seat again to continue.');
                    }
                };

                tick();
                holdTimer = window.setInterval(tick, 1000);
            }

            $('#transferReviewBtn').on('click', function() {
                if (!transferSelectionIsValid()) return;

                const button = $(this);
                const originalLabel = button.html();
                const payload = transferPayload();
                payload.seat = selectedSeat;
                clearTransferError();
                button.prop('disabled', true).html('<i class="las la-spinner la-spin"></i> Holding seat...');

                $.ajax({
                    url: data.hold_url,
                    method: 'POST',
                    dataType: 'json',
                    data: payload
                }).done(function(response) {
                    holdToken = response.hold_token;
                    holdExpiresAt = response.expires_at;
                    $('#transferAuthorizationCode, #transferApprovalRemarks').val('');
                    fillTransferReview();
                    showTransferStage('review');
                    startHoldCountdown(response.expires_at);
                    updateTransferConfirmationState();
                }).fail(function(xhr) {
                    loadTransferAvailability();
                    showTransferError(xhr);
                }).always(function() {
                    button.html(originalLabel);
                    updateTransferSelectionState();
                });
            });

            $('#transferBackBtn').on('click', function() {
                const request = releaseTransferHold();
                showTransferStage('selection');
                if (request) {
                    request.always(loadTransferAvailability);
                } else {
                    loadTransferAvailability();
                }
            });

            $('#transferCancelHoldBtn').on('click', function() {
                const button = $(this);
                button.prop('disabled', true);
                const request = releaseTransferHold();
                if (request) {
                    request.always(function() {
                        button.prop('disabled', false);
                        modal.hide();
                    });
                } else {
                    button.prop('disabled', false);
                    modal.hide();
                }
            });

            $('#transferToggleCode').on('click', function() {
                const input = $('#transferAuthorizationCode');
                const showing = input.attr('type') === 'text';
                input.attr('type', showing ? 'password' : 'text');
                $(this).attr('aria-label', showing ? 'Show authorization code' : 'Hide authorization code')
                    .attr('title', showing ? 'Show authorization code' : 'Hide authorization code')
                    .find('i').toggleClass('la-eye', showing).toggleClass('la-eye-slash', !showing);
            });

            $('#transferConfirmBtn').on('click', function() {
                if (!holdToken || !$('#transferAuthorizationCode').val().trim()) return;

                const button = $(this);
                const originalLabel = button.html();
                const printWindow = window.open('', '_blank');
                const payload = transferPayload();
                payload.seats = [selectedSeat];
                payload.hold_token = holdToken;
                payload.authorization_code = $('#transferAuthorizationCode').val();
                payload.approval_remarks = $('#transferApprovalRemarks').val();
                clearTransferError();
                button.prop('disabled', true).html('<i class="las la-spinner la-spin"></i> Transferring...');

                $.ajax({
                    url: data.confirm_url,
                    method: 'POST',
                    dataType: 'json',
                    data: payload
                }).done(function(response) {
                    finalizingTransfer = true;
                    clearHoldState();
                    notify('success', response.message);
                    if (printWindow) {
                        printWindow.location = response.print_url;
                    } else {
                        window.open(response.print_url, '_blank');
                    }
                    modal.hide();
                    setTimeout(() => window.location.reload(), 1200);
                }).fail(function(xhr) {
                    if (printWindow) printWindow.close();
                    $('#transferAuthorizationCode').val('');
                    button.prop('disabled', false).html(originalLabel);

                    const errors = xhr.responseJSON?.errors || {};
                    if (errors.hold_token || errors.seat || errors.seats) {
                        releaseTransferHold();
                        showTransferStage('selection');
                        loadTransferAvailability();
                    } else {
                        updateTransferConfirmationState();
                    }
                    showTransferError(xhr);
                });
            });

            $('#transferTicketModal').on('hide.bs.modal', function() {
                clearAllTransferSelectScrollLocks();
                if (!finalizingTransfer) {
                    releaseTransferHold(true);
                }
            }).on('hidden.bs.modal', function() {
                clearAllTransferSelectScrollLocks();
                $('#transferAuthorizationCode').val('').attr('type', 'password');
                $('#transferToggleCode').attr('aria-label', 'Show authorization code')
                    .attr('title', 'Show authorization code')
                    .find('i').removeClass('la-eye-slash').addClass('la-eye');
            });

            window.addEventListener('beforeunload', function() {
                if (!finalizingTransfer) releaseTransferHold(true);
            });
        })(jQuery);

        (function($) {
            const refundModal = new bootstrap.Modal(document.getElementById('refundTicketModal'));
            const currency = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
            let refundData = null;

            const formatMoney = value => currency.format(Number(value) || 0);
            const escapeHtml = value => $('<div>').text(value ?? '').html();
            const roundToNearestFive = value => Math.round((Number(value) || 0) / 5) * 5;

            function refundError(xhr) {
                const errors = xhr.responseJSON?.errors;
                return errors ? Object.values(errors).flat()[0] :
                    (xhr.responseJSON?.message || 'Unable to process this refund.');
            }

            function updateRefundAmount() {
                if (!refundData) return false;
                const amount = Number($('#refundAmount').val()) || 0;
                const valid = amount > 0 && amount <= Number(refundData.fare);
                const percent = Number(refundData.fare) > 0 ? Math.round(amount / Number(refundData.fare) * 100) : 0;
                $('#refundPercentLabel').text(`${percent}% of fare`);
                $('#refundTotal').text(formatMoney(amount));
                $('#refundAmountError').text(amount > Number(refundData.fare) ?
                    `Refund cannot exceed ${formatMoney(refundData.fare)}.` : '');
                validateRefundForm();
                return valid;
            }

            function validateRefundForm() {
                if (!refundData) return false;
                const amount = Number($('#refundAmount').val()) || 0;
                const valid = $('#refundReason').val().trim() &&
                    amount > 0 && amount <= Number(refundData.fare) &&
                    $('#refundAuthorizationCode').val().trim();
                $('#refundReviewBtn').prop('disabled', !valid);
                return Boolean(valid);
            }

            $(document).on('click', '.refund-ticket-btn', function(event) {
                event.preventDefault();
                refundData = null;
                $('#refundLoading').removeClass('d-none');
                $('#refundFormStage, #refundReviewStage').addClass('d-none');
                $('#refundReviewBtn, #refundCancelBtn').removeClass('d-none');
                $('#refundBackBtn, #refundConfirmBtn').addClass('d-none');
                $('#refundReviewBtn').prop('disabled', true);
                refundModal.show();

                $.getJSON($(this).data('refund-url')).done(function(data) {
                    refundData = data;
                    $('#refundPnr').text(data.pnr);
                    $('#refundPassenger').text(data.passenger_name);
                    $('#refundTicketMeta').text(`${data.passenger_type} · Seat ${formatSeatLabel(data.seat)} · Fare ${formatMoney(data.fare)}`);
                    $('#refundFareLabel').text(formatMoney(data.fare));
                    $('#refundCashier').text(data.processed_by);
                    $('#refundReason, #refundAuthorizationCode').val('');
                    $('#refundReasonChips').html(data.reasons.map(reason =>
                        `<button type="button" class="refund-reason-chip" data-reason="${escapeHtml(reason)}">${escapeHtml(reason)}</button>`
                    ).join(''));
                    $('#refundAmount').attr('max', data.fare).val(data.default_refund);
                    $('.refund-chip').removeClass('active').filter('[data-refund-percent="50"]').addClass('active');
                    $('#refundLoading').addClass('d-none');
                    $('#refundFormStage').removeClass('d-none');
                    updateRefundAmount();
                }).fail(function(xhr) {
                    notify('error', refundError(xhr));
                    refundModal.hide();
                });
            });

            $(document).on('click', '.refund-reason-chip', function() {
                $('#refundReason').val($(this).data('reason')).trigger('input').focus();
                $('.refund-reason-chip').removeClass('active');
                $(this).addClass('active');
            });

            $('.refund-chip').on('click', function() {
                if (!refundData) return;
                $('.refund-chip').removeClass('active');
                $(this).addClass('active');
                const percentage = Number($(this).data('refund-percent'));
                const calculatedAmount = percentage === 100
                    ? Number(refundData.fare)
                    : roundToNearestFive(Number(refundData.fare) * percentage / 100);
                $('#refundAmount').val(calculatedAmount.toFixed(2));
                updateRefundAmount();
            });

            $('#refundAmount').on('input', function() {
                $('.refund-chip').removeClass('active');
                updateRefundAmount();
            });
            $('#refundReason').on('input', function() {
                const reason = $(this).val().trim();
                $('.refund-reason-chip').each(function() {
                    $(this).toggleClass('active', $(this).data('reason') === reason);
                });
                validateRefundForm();
            });
            $('#refundAuthorizationCode').on('input', validateRefundForm);

            $('#refundReviewBtn').on('click', function() {
                if (!validateRefundForm()) return;
                $('#refundReviewTicket').text(`${refundData.pnr} / ${refundData.reference}`);
                $('#refundReviewPassenger').text(`${refundData.passenger_name} / ${formatSeatLabel(refundData.seat)}`);
                $('#refundReviewReason').text($('#refundReason').val().trim());
                $('#refundReviewFare').text(formatMoney(refundData.fare));
                $('#refundReviewAmount').text(formatMoney($('#refundAmount').val()));
                $('#refundFormStage, #refundReviewBtn, #refundCancelBtn').addClass('d-none');
                $('#refundReviewStage, #refundBackBtn, #refundConfirmBtn').removeClass('d-none');
            });

            $('#refundBackBtn').on('click', function() {
                $('#refundReviewStage, #refundBackBtn, #refundConfirmBtn').addClass('d-none');
                $('#refundFormStage, #refundReviewBtn, #refundCancelBtn').removeClass('d-none');
            });

            $('#refundConfirmBtn').on('click', function() {
                if (!refundData) return;
                const button = $(this);
                const originalLabel = button.html();
                const activePercentage = $('.refund-chip.active').data('refund-percent');
                button.prop('disabled', true).html('<i class="las la-spinner la-spin"></i> Confirming...');

                $.ajax({
                    url: refundData.confirm_url,
                    method: 'POST',
                    dataType: 'json',
                    data: {
                        _token: "{{ csrf_token() }}",
                        reason: $('#refundReason').val().trim(),
                        refund_amount: $('#refundAmount').val(),
                        refund_percentage: activePercentage ?? '',
                        authorization_code: $('#refundAuthorizationCode').val()
                    }
                }).done(function(result) {
                    notify('success', result.message);
                    refundModal.hide();
                    setTimeout(() => window.location.href = result.redirect_url, 900);
                }).fail(function(xhr) {
                    notify('error', refundError(xhr));
                    button.prop('disabled', false).html(originalLabel);
                    $('#refundBackBtn').trigger('click');
                });
            });
        })(jQuery);

        (function($) {
            const cancelModal = new bootstrap.Modal(document.getElementById('cancelTicketModal'));
            const currency = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
            let cancelData = null;
            let cancelAuthorizationInFlight = false;
            let cancelAuthorizationRequest = null;

            const formatMoney = value => currency.format(Number(value) || 0);
            const escapeHtml = value => $('<div>').text(value ?? '').html();

            function cancelError(xhr) {
                const errors = xhr.responseJSON?.errors;
                return errors ? Object.values(errors).flat()[0] :
                    (xhr.responseJSON?.message || 'Unable to process this cancellation.');
            }

            function validateCancelForm() {
                const valid = cancelData && $('#cancelReason').val().trim() &&
                    $('#cancelAuthorizationCode').val().trim();
                $('#cancelReviewBtn').prop('disabled', !valid);
                return Boolean(valid);
            }

            function showCancelForm() {
                $('#cancelReviewStage, #cancelBackBtn, #cancelConfirmBtn').addClass('d-none');
                $('#cancelFormStage, #cancelKeepBtn, #cancelReviewBtn').removeClass('d-none');
            }

            function resetCancelAuthorizationStatus() {
                $('#cancelAuthorizationStatus').removeClass('is-success is-error').empty();
            }

            function clearCancelAuthorization() {
                $('#cancelAuthorizationCode').val('').attr('type', 'password');
                $('#toggleCancelCode')
                    .attr('aria-label', 'Show authorization code')
                    .find('i')
                    .attr('class', 'las la-eye');
                $('#cancelReviewAuthorizedBy').empty();
                resetCancelAuthorizationStatus();
                validateCancelForm();
            }

            $(document).on('click', '.cancel-ticket-btn', function(event) {
                event.preventDefault();
                cancelData = null;
                $('#cancelLoading').removeClass('d-none');
                $('#cancelFormStage, #cancelReviewStage').addClass('d-none');
                $('#cancelKeepBtn, #cancelReviewBtn').removeClass('d-none');
                $('#cancelBackBtn, #cancelConfirmBtn').addClass('d-none');
                $('#cancelReviewBtn').prop('disabled', true);
                clearCancelAuthorization();
                cancelModal.show();

                $.getJSON($(this).data('cancel-url')).done(function(data) {
                    cancelData = data;
                    $('#cancelPnr').text(data.pnr);
                    $('#cancelPassenger').text(data.passenger_name);
                    $('#cancelTicketMeta').text(`${data.passenger_type} - Seat ${formatSeatLabel(data.seat)} - Ref. ${data.reference}`);
                    $('#cancelFare').text(formatMoney(data.fare));
                    $('#cancelReason').val('');
                    $('#cancelReasonChips').html(data.reasons.map(reason =>
                        `<button type="button" class="cancel-reason-chip" data-reason="${escapeHtml(reason)}">${escapeHtml(reason)}</button>`
                    ).join(''));
                    $('#cancelLoading').addClass('d-none');
                    $('#cancelFormStage').removeClass('d-none');
                }).fail(function(xhr) {
                    notify('error', cancelError(xhr));
                    cancelModal.hide();
                });
            });

            $(document).on('click', '.cancel-reason-chip', function() {
                $('#cancelReason').val($(this).data('reason')).trigger('input').focus();
                $('.cancel-reason-chip').removeClass('active');
                $(this).addClass('active');
            });

            $('#cancelReason').on('input', function() {
                const reason = $(this).val().trim();
                $('.cancel-reason-chip').each(function() {
                    $(this).toggleClass('active', $(this).data('reason') === reason);
                });
                validateCancelForm();
            });

            $('#cancelAuthorizationCode').on('input', function() {
                resetCancelAuthorizationStatus();
                validateCancelForm();
            });

            $('#toggleCancelCode').on('click', function() {
                const input = $('#cancelAuthorizationCode');
                const showCode = input.attr('type') === 'password';
                input.attr('type', showCode ? 'text' : 'password');
                $(this)
                    .attr('aria-label', showCode ? 'Hide authorization code' : 'Show authorization code')
                    .find('i')
                    .attr('class', showCode ? 'las la-eye-slash' : 'las la-eye');
            });

            $('#cancelReviewBtn').on('click', function() {
                if (!validateCancelForm() || cancelAuthorizationInFlight) return;

                const button = $(this);
                const originalLabel = button.html();
                cancelAuthorizationInFlight = true;
                button.prop('disabled', true).html('<i class="las la-spinner la-spin me-1"></i> Validating...');
                resetCancelAuthorizationStatus();

                cancelAuthorizationRequest = $.ajax({
                    url: cancelData.authorization_url,
                    method: 'POST',
                    dataType: 'json',
                    data: {
                        _token: "{{ csrf_token() }}",
                        authorization_code: $('#cancelAuthorizationCode').val(),
                        reason: $('#cancelReason').val().trim()
                    }
                }).done(function(result) {
                    const authorizedName = result.authorized_by?.name || 'Authorized personnel';
                    $('#cancelAuthorizationStatus')
                        .addClass('is-success')
                        .html(`<i class="las la-check"></i> Authorized by ${escapeHtml(authorizedName)}`);
                    $('#cancelReviewTicket').text(`${cancelData.pnr} / ${cancelData.reference}`);
                    $('#cancelReviewPassenger').text(`${cancelData.passenger_name} / ${formatSeatLabel(cancelData.seat)}`);
                    $('#cancelReviewReason').text($('#cancelReason').val().trim());
                    $('#cancelReviewAuthorizedBy').text(authorizedName);
                    $('#cancelReviewFare').text(formatMoney(cancelData.fare));
                    $('#cancelFormStage, #cancelKeepBtn, #cancelReviewBtn').addClass('d-none');
                    $('#cancelReviewStage, #cancelBackBtn, #cancelConfirmBtn').removeClass('d-none');
                }).fail(function(xhr) {
                    if (xhr.statusText === 'abort') return;

                    $('#cancelAuthorizationStatus')
                        .addClass('is-error')
                        .html(`<i class="las la-times-circle"></i> ${escapeHtml(cancelError(xhr))}`);
                    $('#cancelAuthorizationCode').trigger('focus').select();
                }).always(function() {
                    cancelAuthorizationRequest = null;
                    cancelAuthorizationInFlight = false;
                    button.html(originalLabel);
                    validateCancelForm();
                });
            });

            $('#cancelBackBtn').on('click', function() {
                clearCancelAuthorization();
                showCancelForm();
            });

            $('#cancelConfirmBtn').on('click', function() {
                if (!cancelData) return;
                const button = $(this);
                const originalLabel = button.html();
                const acknowledgmentWindow = window.open('', '_blank');
                button.prop('disabled', true).html('<i class="las la-spinner la-spin"></i> Confirming...');

                $.ajax({
                    url: cancelData.confirm_url,
                    method: 'POST',
                    dataType: 'json',
                    data: {
                        _token: "{{ csrf_token() }}",
                        reason: $('#cancelReason').val().trim(),
                        authorization_code: $('#cancelAuthorizationCode').val()
                    }
                }).done(function(result) {
                    notify('success', result.message);
                    if (acknowledgmentWindow) {
                        acknowledgmentWindow.location = result.acknowledgment_url;
                    } else {
                        window.open(result.acknowledgment_url, '_blank');
                    }
                    cancelModal.hide();
                    setTimeout(() => window.location.href = result.redirect_url, 900);
                }).fail(function(xhr) {
                    if (acknowledgmentWindow) acknowledgmentWindow.close();
                    notify('error', cancelError(xhr));
                    button.prop('disabled', false).html(originalLabel);
                    clearCancelAuthorization();
                    showCancelForm();
                });
            });

            $('#cancelTicketModal').on('show.bs.modal', clearCancelAuthorization);

            $('#cancelTicketModal').on('hide.bs.modal hidden.bs.modal', function() {
                if (cancelAuthorizationRequest) {
                    cancelAuthorizationRequest.abort();
                    cancelAuthorizationRequest = null;
                }
                clearCancelAuthorization();
                cancelData = null;
                cancelAuthorizationInFlight = false;
            });
        })(jQuery);

        (function($) {
            const voidModal = new bootstrap.Modal(document.getElementById('voidTicketModal'));
            const currency = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
            let voidData = null;

            const formatMoney = value => currency.format(Number(value) || 0);
            const escapeHtml = value => $('<div>').text(value ?? '').html();

            function voidError(xhr) {
                const errors = xhr.responseJSON?.errors;
                return errors ? Object.values(errors).flat()[0] :
                    (xhr.responseJSON?.message || 'Unable to void this ticket.');
            }

            function validateVoidForm() {
                const valid = voidData && $('#voidReason').val().trim() &&
                    $('#voidAuthorizationCode').val().trim();
                $('#voidConfirmBtn').prop('disabled', !valid);
                return Boolean(valid);
            }

            $(document).on('click', '.void-ticket-btn', function(event) {
                event.preventDefault();
                voidData = null;
                $('#voidLoading').removeClass('d-none');
                $('#voidFormStage').addClass('d-none');
                $('#voidConfirmBtn').prop('disabled', true).html('<i class="las la-ban me-1"></i> Void (1)');
                $('#voidAuthorizationCode').attr('type', 'password');
                voidModal.show();

                $.getJSON($(this).data('void-url')).done(function(data) {
                    voidData = data;
                    $('#voidPnr').text(data.pnr);
                    $('#voidPassenger').text(data.passenger_name);
                    $('#voidTicketMeta').text(`${data.passenger_type} - Seat ${formatSeatLabel(data.seat)} - Ref. ${data.reference}`);
                    $('#voidFare, #voidReturnAmount').text(formatMoney(data.fare));
                    $('#voidReason, #voidAuthorizationCode').val('');
                    $('#voidReasonChips').html(data.reasons.map(reason =>
                        `<button type="button" class="cancel-reason-chip void-reason-chip" data-reason="${escapeHtml(reason)}">${escapeHtml(reason)}</button>`
                    ).join(''));
                    $('#voidLoading').addClass('d-none');
                    $('#voidFormStage').removeClass('d-none');
                }).fail(function(xhr) {
                    notify('error', voidError(xhr));
                    voidModal.hide();
                });
            });

            $(document).on('click', '.void-reason-chip', function() {
                $('#voidReason').val($(this).data('reason')).trigger('input').focus();
                $('.void-reason-chip').removeClass('active');
                $(this).addClass('active');
            });

            $('#voidReason').on('input', function() {
                const reason = $(this).val().trim();
                $('.void-reason-chip').each(function() {
                    $(this).toggleClass('active', $(this).data('reason') === reason);
                });
                validateVoidForm();
            });
            $('#voidAuthorizationCode').on('input', validateVoidForm);

            $('#toggleVoidCode').on('click', function() {
                const input = $('#voidAuthorizationCode');
                input.attr('type', input.attr('type') === 'password' ? 'text' : 'password');
            });

            $('#voidConfirmBtn').on('click', function() {
                if (!validateVoidForm()) return;
                const button = $(this);
                const originalLabel = button.html();
                button.prop('disabled', true).html('<i class="las la-spinner la-spin"></i> Voiding...');

                $.ajax({
                    url: voidData.confirm_url,
                    method: 'POST',
                    dataType: 'json',
                    data: {
                        _token: "{{ csrf_token() }}",
                        reason: $('#voidReason').val().trim(),
                        authorization_code: $('#voidAuthorizationCode').val()
                    }
                }).done(function(result) {
                    notify('success', result.message);
                    voidModal.hide();
                    setTimeout(() => window.location.href = result.redirect_url, 700);
                }).fail(function(xhr) {
                    notify('error', voidError(xhr));
                    button.prop('disabled', false).html(originalLabel);
                });
            });
        })(jQuery);

        @php
            $autoTicketAction = in_array(request('ticket_action'), ['transfer', 'refund', 'cancel', 'void'], true)
                ? request('ticket_action')
                : null;
            $autoActionSlipId = request()->integer('slip_id');
            $autoTicketActionUrl = $autoTicketAction && $autoActionSlipId
                ? match ($autoTicketAction) {
                    'transfer' => route('admin.trip.ticket.transfer.options', $autoActionSlipId),
                    'refund' => route('admin.vehicle.ticket.refund.options', $autoActionSlipId),
                    'cancel' => route('admin.vehicle.ticket.cancel.options', $autoActionSlipId),
                    'void' => route('admin.vehicle.ticket.void.options', $autoActionSlipId),
                }
                : null;
        @endphp
        (function($) {
            const action = @json($autoTicketAction);
            const actionUrl = @json($autoTicketActionUrl);

            if (!action || !actionUrl) return;

            const config = {
                transfer: { className: 'transfer-ticket-btn', attribute: 'data-options-url' },
                refund: { className: 'refund-ticket-btn', attribute: 'data-refund-url' },
                cancel: { className: 'cancel-ticket-btn', attribute: 'data-cancel-url' },
                void: { className: 'void-ticket-btn', attribute: 'data-void-url' }
            }[action];

            if (!config) return;

            const cleanUrl = new URL(window.location.href);
            cleanUrl.searchParams.delete('ticket_action');
            cleanUrl.searchParams.delete('slip_id');
            window.history.replaceState({}, '', cleanUrl.toString());

            const trigger = $('<button type="button">')
                .addClass(config.className)
                .attr(config.attribute, actionUrl)
                .appendTo(document.body);
            trigger.trigger('click').remove();
        })(jQuery);
    </script>
@endpush
