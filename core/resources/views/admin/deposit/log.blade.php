@extends('admin.layouts.app')
@section('panel')
    @php
        $search = request('search');
        $date = request('date');
        $status = isset($status) ? $status : 'all';
        $method_code = request('method_code') ?: 'all';
        $enhancedPaymentTable = in_array($status, ['approved', 'successful', 'rejected', 'all']);
        $paymentFilters = $paymentFilters ?? [];
        $paymentFilterOptions = $paymentFilterOptions ?? [];
        $exportParameters = array_filter(
            array_merge(['status' => $status, 'search' => $search], $paymentFilters),
            fn ($value) => $value !== null && $value !== ''
        );
        $exportUrl = url('/admin/deposit/export') . ($exportParameters ? '?' . http_build_query($exportParameters) : '');
    @endphp
    <div class="row justify-content-center">
        @if (request()->routeIs('admin.deposit.list') || request()->routeIs('admin.deposit.method'))
            <div class="col-12">
                @include('admin.deposit.widget')
            </div>
        @endif

        @if ($status == 'pending')
            <div class="col-md-12 mb-3">
                <form action="{{ route('admin.deposit.pending.scan') }}" method="GET" id="qrScanForm">
                    <div class="row">
                        <div class="col-xl-5 col-lg-7">
                            <label for="qrScanInput" class="form-label">@lang('Scan QR')</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="las la-qrcode"></i></span>
                                <input type="text" name="scan" id="qrScanInput" class="form-control"
                                    value="{{ old('scan') }}" placeholder="@lang('Scan QR, PNR, or transaction no.')" autocomplete="off" autofocus
                                    required>
                                <button class="btn btn--primary" type="submit">@lang('Open POS')</button>
                            </div>
                            <small class="text-muted">@lang('A successful scan opens the pending payment in the POS automatically.')</small>
                        </div>
                    </div>
                </form>
            </div>
        @endif

        <div class="col-md-12 mb-3">
            @if ($status === 'all')
                <form action="{{ route('admin.deposit.list') }}" method="GET" class="all-payment-filters">
                    @if ($search)
                        <input type="hidden" name="search" value="{{ $search }}">
                    @endif

                    <div class="all-payment-filters__field">
                        <label for="paymentDateFrom">@lang('Date From')</label>
                        <input id="paymentDateFrom" name="date_from" type="date" class="form-control"
                            value="{{ $paymentFilters['date_from'] ?? '' }}">
                    </div>
                    <div class="all-payment-filters__field">
                        <label for="paymentDateTo">@lang('Date To')</label>
                        <input id="paymentDateTo" name="date_to" type="date" class="form-control"
                            value="{{ $paymentFilters['date_to'] ?? '' }}"
                            min="{{ $paymentFilters['date_from'] ?? '' }}">
                    </div>
                    <div class="all-payment-filters__field">
                        <label for="paymentSource">@lang('Source')</label>
                        <select id="paymentSource" name="source" class="form-control">
                            <option value="">@lang('All Sources')</option>
                            @foreach ($paymentFilterOptions['sources'] ?? [] as $option)
                                <option value="{{ $option['value'] }}" @selected(($paymentFilters['source'] ?? '') === $option['value'])>
                                    {{ __($option['label']) }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="all-payment-filters__field">
                        <label for="paymentMethod">@lang('Payment Method')</label>
                        <select id="paymentMethod" name="payment_method" class="form-control">
                            <option value="">@lang('All Payment Methods')</option>
                            @foreach ($paymentFilterOptions['payment_methods'] ?? [] as $option)
                                <option value="{{ $option['value'] }}" @selected(($paymentFilters['payment_method'] ?? '') === $option['value'])>
                                    {{ $option['label'] }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="all-payment-filters__field">
                        <label for="paymentStatus">@lang('Payment Status')</label>
                        <select id="paymentStatus" name="payment_status" class="form-control">
                            <option value="">@lang('All Statuses')</option>
                            @foreach ($paymentFilterOptions['payment_statuses'] ?? [] as $option)
                                <option value="{{ $option['value'] }}" @selected((string) ($paymentFilters['payment_status'] ?? '') === (string) $option['value'])>
                                    {{ __($option['label']) }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="all-payment-filters__field">
                        <label for="paymentProcessedBy">@lang('Processed By')</label>
                        <select id="paymentProcessedBy" name="processed_by" class="form-control">
                            <option value="">@lang('All Processors')</option>
                            @foreach ($paymentFilterOptions['processed_by'] ?? [] as $option)
                                <option value="{{ $option['value'] }}" @selected(($paymentFilters['processed_by'] ?? '') === $option['value'])>
                                    {{ $option['label'] }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="all-payment-filters__actions">
                        <button class="btn btn--primary h-45" type="submit">
                            <i class="las la-filter"></i> @lang('Apply')
                        </button>
                        <a class="btn btn-light h-45" href="{{ route('admin.deposit.list') }}" title="@lang('Clear filters')">
                            <i class="las la-times"></i> @lang('Clear')
                        </a>
                        <a class="btn btn--success h-45" href="{{ $exportUrl }}">
                            <i class="las la-file-export"></i> @lang('Export')
                        </a>
                    </div>
                </form>
            @else
                <form action="#">
                    <div class="d-flex flex-wrap gap-4">
                        <div style="width: 250px;">
                            <label for="paymentDateRange">@lang('Date')</label>
                            <input id="paymentDateRange" name="date" type="search"
                                class="datepicker-here form-control bg--white pe-2 date-range"
                                placeholder="@lang('Start Date - End Date')" autocomplete="off"
                                value="{{ request()->date }}">
                        </div>
                        <div style="width: 250px;">
                            <label for="paymentMethodCode">@lang('Payment Method')</label>
                            @php
                                $gateways = App\Models\GatewayCurrency::get();
                            @endphp
                            <select id="paymentMethodCode" name="method_code" class="select2" required>
                                <option value="all">@lang('All')</option>
                                @foreach ($gateways as $gateway)
                                    <option value="{{ $gateway->method_code }}"
                                        {{ $gateway->method_code == $method_code ? 'selected' : '' }}>{{ $gateway->name }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="align-self-end">
                            <button class="btn btn--primary w-100 h-45"><i class="fas fa-filter"></i> @lang('Filter')</button>
                        </div>
                        <div class="align-self-end">
                            <a class="btn btn--success w-100 h-45"
                                href="{{ url("/admin/deposit/export?status=$status&date=$date&search=$search&method_code=$method_code") }}">
                                <i class="fa-solid fa-file-export"></i> @lang('Export')
                            </a>
                        </div>
                    </div>
                </form>
            @endif
        </div>
        <div class="col-md-12">
            <div class="card">
                <div class="card-body p-0">
                    <div class="table-responsive--sm table-responsive">
                        <table
                            class="table table--light style--two {{ $status == 'pending' || $enhancedPaymentTable ? 'pending-payments-table' : '' }} {{ $enhancedPaymentTable ? 'approved-payments-table ' . $status . '-payments-table' : '' }}">
                            <thead>
                                <tr>
                                    @if ($enhancedPaymentTable)
                                        <th>@lang('Gateway')</th>
                                        <th>
                                            @if ($status == 'approved')
                                                @lang('Approved')
                                            @elseif ($status == 'successful')
                                                @lang('Completed')
                                            @elseif ($status == 'rejected')
                                                @lang('Rejected')
                                            @else
                                                @lang('Date')
                                            @endif
                                        </th>
                                        <th>@lang('PNR')</th>
                                        @if ($status != 'rejected')
                                            <th>@lang('Reference No.')</th>
                                        @endif
                                        <th>@lang('Source')</th>
                                        <th>@lang('Trip')</th>
                                        <th>@lang('Seats')</th>
                                        <th>@lang('Passenger')</th>
                                        <th>@lang('Amount')</th>
                                        <th>@lang('Payment Method')</th>
                                        <th>{{ $status == 'rejected' ? __('Reason') : ($status == 'approved' ? __('Approved By') : __('Processed By')) }}
                                        </th>
                                        <th>@lang('Status')</th>
                                        <th>@lang('Action')</th>
                                    @else
                                        <th>{{ $status == 'pending' ? __('Gateway') : __('Gateway | Transaction') }}</th>
                                        <th>@lang('Initiated')</th>
                                        <th>@lang('PNR')</th>
                                        @if ($status == 'pending')
                                            <th>@lang('Source')</th>
                                        @else
                                            <th>Reference #</th>
                                            <th>@lang('User')</th>
                                        @endif
                                        <th>Trip</th>
                                        <th>Seats</th>
                                        <th>@lang('Passenger')</th>
                                        <th>
                                            @lang('Amount')
                                            @if ($status == 'pending')
                                                <i class="las la-sort-amount-down-alt"></i>
                                            @endif
                                        </th>
                                        @if ($status == 'pending')
                                            <th>@lang('Payment Method')</th>
                                        @endif
                                        <th>@lang('Status')</th>
                                        @if ($status == 'pending')
                                            <th>@lang('Expires On')</th>
                                        @endif
                                        <th>@lang('Action')</th>
                                    @endif
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($deposits as $deposit)
                                    @php
                                        $details = $deposit->detail ? json_encode($deposit->detail) : null;
                                        $ticket = $deposit->bookedTicket;
                                        $manifest = collect($ticket?->passenger_manifest ?: ($deposit->userDiscount?->passenger_manifest ?: []));
                                        $seats = collect($ticket?->seats ?: $manifest->pluck('seat')->all())
                                            ->map(fn ($seat) => trim((string) $seat))
                                            ->filter()
                                            ->unique()
                                            ->values();
                                        $seatCount = $seats->count();
                                        $passengerResolver = app(\App\Services\TicketPassengerResolver::class);
                                        if ($ticket) {
                                            $ticket->setRelation('deposit', $deposit);
                                            $ticket->setRelation('user', $deposit->user);
                                        }
                                        $ticketRows = $seats->map(function ($seat) use ($ticket, $deposit, $passengerResolver) {
                                            $passenger = $ticket
                                                ? $passengerResolver->forSeat($ticket, $seat)
                                                : [
                                                    'name' => $deposit->user?->fullname ?: __('Guest'),
                                                    'type' => getPassengerType($deposit),
                                                    'id_number' => $deposit->userDiscount?->id_number,
                                                    'contact_number' => app(\App\Services\PassengerContactService::class)
                                                        ->format($deposit->user?->mobileNumber),
                                                ];

                                            return [
                                                'seat' => $seat,
                                                'name' => $passenger['name'] ?: __('Guest'),
                                                'type' => $passenger['type'] ?: __('Regular'),
                                                'id_number' => $passenger['id_number'] ?? null,
                                                'contact_number' => $passenger['contact_number'] ?? null,
                                            ];
                                        });
                                        $depositListKey = 'deposit-' . $deposit->id;
                                        $discountAmount = (float) ($deposit->userDiscount?->amount ?? 0);
                                        $fareSummary = $ticket?->fareSummary();
                                        $gatewayName =
                                            $deposit->method_code >= 5000
                                                ? __('Google Pay')
                                                : ($deposit->gateway?->name == 'Paynamics' && filled($deposit->pchannel)
                                                    ? getPaynamicsPChannel($deposit->pchannel, true)
                                                    : __($deposit->gateway?->name ?: 'Not selected'));
                                        $bookingSource = $ticket?->kiosk_id
                                            ? __('Kiosk')
                                            : ($deposit->user_id
                                                ? __('Online')
                                                : __('Counter'));
                                        $expiresAt = $deposit->expiry_limit
                                            ? rescue(fn () => \Carbon\Carbon::parse($deposit->expiry_limit), null, false)
                                            : null;
                                        $expiresAt ??= app(\App\Services\PendingPaymentExpirationService::class)
                                            ->expiresAt($deposit->created_at, $ticket?->isKioskBooking() ?? true);
                                        $eventDate = $status == 'all' ? $deposit->created_at : $deposit->updated_at;
                                        $processedByName =
                                            $deposit->processedBy?->name ?:
                                            ($deposit->processed_by_name ?:
                                            ($deposit->status == Status::PAYMENT_SUCCESS
                                                ? ($gatewayName ?:
                                                __('System'))
                                                : __('System')));
                                        $paymentStatusLabel = match ((int) $deposit->status) {
                                            Status::PAYMENT_SUCCESS => __('Successful'),
                                            Status::PAYMENT_PENDING => __('Pending'),
                                            Status::PAYMENT_REJECT => __('Rejected'),
                                            Status::PAYMENT_EXPIRED => __('Expired'),
                                            default => __('Initiated'),
                                        };
                                        $paymentStatusClass = match ((int) $deposit->status) {
                                            Status::PAYMENT_SUCCESS => 'is-successful',
                                            Status::PAYMENT_PENDING => 'is-pending',
                                            Status::PAYMENT_REJECT => 'is-rejected',
                                            Status::PAYMENT_EXPIRED => 'is-expired',
                                            default => 'is-initiated',
                                        };
                                    @endphp
                                    @if ($enhancedPaymentTable)
                                        <tr @if ($status == 'pending') data-pending-deposit-id="{{ $deposit->id }}" @endif>
                                            <td>
                                                <span class="pending-cell-title">{{ $gatewayName ?: __('Payment') }}</span>
                                                <span class="pending-cell-meta">{{ $deposit->trx }}</span>
                                            </td>
                                            <td><span
                                                    class="pending-cell-title">{{ showDateTime($eventDate, 'M j, Y, g:i A') }}</span>
                                            </td>
                                            <td>
                                                <span class="pending-pnr">{{ $ticket?->pnr_number }}</span>
                                                <span class="pending-seat-count"
                                                    title="{{ trans_choice(':count ticket|:count tickets', $seatCount, ['count' => $seatCount]) }}">
                                                    <i class="las la-users"></i>{{ $seatCount }}
                                                </span>
                                            </td>
                                            @if ($status != 'rejected')
                                                <td>
                                                    <div class="approved-references">
                                                        @if ($deposit->status == Status::PAYMENT_SUCCESS)
                                                            @forelse ($ticket?->slipSeriesNumbers ?: [] as $slip)
                                                                <span>{{ $slip->id }}</span>
                                                            @empty
                                                                <span>&mdash;</span>
                                                            @endforelse
                                                        @else
                                                            <span>&mdash;</span>
                                                        @endif
                                                    </div>
                                                </td>
                                            @endif
                                            <td><span class="pending-cell-title">{{ $bookingSource }}</span></td>
                                            <td>
                                                <span
                                                    class="pending-cell-title">{{ $ticket?->trip?->fleetType?->name ?: __('Trip') }}</span>
                                                <span class="pending-cell-meta pending-route">
                                                    {{ $ticket?->pickup?->name }}
                                                    <i class="las la-long-arrow-alt-right"></i>
                                                    {{ $ticket?->drop?->name }}
                                                </span>
                                                <span class="pending-cell-meta">
                                                    {{ showDateTime($ticket?->date_of_journey, 'M j, Y') }}
                                                    &middot;
                                                    {{ $ticket?->trip?->schedule?->start_from ? date('g:i A', strtotime($ticket->trip->schedule->start_from)) : '-' }}
                                                </span>
                                            </td>
                                            <td>
                                                @include('admin.deposit.partials.ticket-list', ['column' => 'seat'])
                                            </td>
                                            <td>
                                                @include('admin.deposit.partials.ticket-list', ['column' => 'passenger'])
                                            </td>
                                            <td class="pending-amount-cell">
                                                <span class="pending-fare-line">@lang('Base Fare'):
                                                    {{ showAmount($deposit->amount) }}</span>
                                                <span class="pending-discount-line">@lang('Discount'):
                                                    -{{ showAmount($discountAmount) }}</span>
                                                <strong class="pending-final-fare">@lang('Final Fare'):
                                                    {{ showAmount($deposit->final_amount) }}</strong>
                                                @if ($deposit->fee_breakdown)
                                                    <span class="pending-cell-meta">@lang('Payment Fee'): {{ showAmount($deposit->charge) }}</span>
                                                    @include('partials.payment-fee-computation')
                                                @endif
                                                <span
                                                    class="pending-cell-meta">{{ trans_choice(':count ticket|:count tickets', $seatCount, ['count' => $seatCount]) }}</span>
                                            </td>
                                            <td><span class="pending-cell-title">{{ $gatewayName ?: __('Payment') }}</span>
                                            </td>
                                            <td>
                                                @if ($status == 'rejected')
                                                    <span class="rejection-reason">
                                                        @if ($deposit->admin_feedback)
                                                            {{ $deposit->admin_feedback }}
                                                        @else
                                                            &mdash;
                                                        @endif
                                                    </span>
                                                @else
                                                    <span class="pending-cell-title">{{ $processedByName }}</span>
                                                @endif
                                            </td>
                                            <td><span
                                                    class="payment-report-status {{ $paymentStatusClass }}">{{ $paymentStatusLabel }}</span>
                                            </td>
                                            <td>
                                                <div class="pending-actions approved-actions">
                                                    @include('admin.deposit.partials.reconciliation')
                                                    <a href="{{ route('admin.deposit.details', $deposit->id) }}"
                                                        class="pending-action-btn pending-voucher-btn"
                                                        title="@lang('View payment')">
                                                        <i class="las la-eye"></i>
                                                    </a>
                                                    @if ($status === 'all')
                                                        <button type="button"
                                                            class="pending-action-btn payment-status-override-btn"
                                                            data-deposit-id="{{ $deposit->id }}"
                                                            data-payment-request="{{ $deposit->trx }}"
                                                            data-payment-status="{{ $deposit->status }}"
                                                            title="@lang('Change payment status')"
                                                            aria-label="@lang('Change payment status')">
                                                            <i class="las la-exchange-alt"></i>
                                                        </button>
                                                    @endif
                                                </div>
                                            </td>
                                        </tr>
                                    @else
                                        <tr @if ($status == 'pending') data-pending-deposit-id="{{ $deposit->id }}" @endif>
                                            <td>
                                                @if ($status == 'pending')
                                                    <span class="pending-cell-title">
                                                        <a
                                                            href="{{ appendQuery('method', $deposit->method_code < 5000 ? @$deposit->gateway->alias : $deposit->method_code) }}">
                                                            {{ $gatewayName ?: __('Payment') }}
                                                        </a>
                                                    </span>
                                                    <span class="pending-cell-meta">{{ $deposit->trx }}</span>
                                                @else
                                                    <span class="fw-bold">
                                                        <a
                                                            href="{{ appendQuery('method', $deposit->method_code < 5000 ? @$deposit->gateway->alias : $deposit->method_code) }}">
                                                            {{ $gatewayName ?: __('Payment') }}
                                                        </a>
                                                    </span>
                                                    <br><small>{{ $deposit->trx }}</small>
                                                @endif
                                            </td>
                                            <td>
                                                @if ($status == 'pending')
                                                    <span
                                                        class="pending-cell-title">{{ showDateTime($deposit->created_at, 'M j, g:i A') }}</span>
                                                @else
                                                    {{ showDateTime($deposit->created_at) }}<br>{{ diffForHumans($deposit->created_at) }}
                                                @endif
                                            </td>
                                            <td>
                                                @if ($status == 'pending')
                                                    <span class="pending-pnr">{{ $ticket?->pnr_number }}</span>
                                                    <span class="pending-seat-count"
                                                        title="{{ trans_choice(':count ticket|:count tickets', $seatCount, ['count' => $seatCount]) }}">
                                                        <i class="las la-users"></i>{{ $seatCount }}
                                                    </span>
                                                @else
                                                    {{ $ticket?->pnr_number }}
                                                @endif
                                            </td>
                                            @if ($status == 'pending')
                                                <td><span class="pending-cell-title">{{ $bookingSource }}</span></td>
                                            @else
                                                <td>{{ implodeSeriesNo($deposit) }}</td>
                                                <td>
                                                    @if ($deposit->user)
                                                        <span class="fw-bold">{{ $deposit->user->fullname }}</span>
                                                        <br>
                                                        <span class="small">
                                                            <a
                                                                href="{{ appendQuery('search', @$deposit->user->username) }}"><span>@</span>{{ $deposit->user->username }}</a>
                                                        </span>
                                                    @else
                                                        {{ $ticket?->kiosk?->name }}
                                                        <div>{{ $ticket?->kiosk?->uid }}</div>
                                                    @endif
                                                </td>
                                            @endif
                                            <td>
                                                @if ($status == 'pending')
                                                    <span
                                                        class="pending-cell-title">{{ $ticket?->trip?->fleetType?->name ?: __('Trip') }}</span>
                                                    <span class="pending-cell-meta pending-route">
                                                        {{ $ticket?->pickup?->name }}
                                                        <i class="las la-long-arrow-alt-right"></i>
                                                        {{ $ticket?->drop?->name }}
                                                    </span>
                                                    <span class="pending-cell-meta">
                                                        {{ showDateTime($ticket?->date_of_journey, 'M j, Y') }}
                                                        &middot;
                                                        {{ $ticket?->trip?->schedule?->start_from ? date('g:i A', strtotime($ticket->trip->schedule->start_from)) : '-' }}
                                                    </span>
                                                @else
                                                    <span class="fw-bold text-dark text-end">
                                                        {{ $ticket?->pickup?->name }}
                                                        <i class="las la-long-arrow-alt-right mx-1 text-muted"></i>
                                                        {{ $ticket?->drop?->name }}
                                                    </span>
                                                @endif
                                            </td>
                                            <td>
                                                @include('admin.deposit.partials.ticket-list', ['column' => 'seat'])
                                            </td>
                                            <td>
                                                @include('admin.deposit.partials.ticket-list', ['column' => 'passenger'])
                                            </td>
                                            <td class="{{ $status == 'pending' ? 'pending-amount-cell' : '' }}">
                                                @if ($deposit->fee_breakdown)
                                                    <span class="pending-cell-meta">@lang('Payment Fee'): {{ showAmount($deposit->charge) }}</span>
                                                    @include('partials.payment-fee-computation')
                                                @endif
                                                @if ($status == 'pending')
                                                    <span class="pending-fare-line">@lang('Base Fare'):
                                                        {{ showAmount($deposit->amount) }}</span>
                                                    <span class="pending-discount-line">@lang('Discount'):
                                                        -{{ showAmount($discountAmount) }}</span>
                                                    <strong class="pending-final-fare">@lang('Final Fare'):
                                                        {{ showAmount($deposit->final_amount) }}</strong>
                                                    <span
                                                        class="pending-cell-meta">{{ trans_choice(':count ticket|:count tickets', $seatCount, ['count' => $seatCount]) }}</span>
                                                @else
                                                    @if (($fareSummary['validated_count'] ?? 0) > 0)
                                                        <div>Original Fare: {{ showAmount($fareSummary['original_fare']) }}</div>
                                                        <div>Discount: -{{ showAmount($fareSummary['discount_amount']) }}</div>
                                                        <strong>Final Fare: {{ showAmount($fareSummary['fare']) }}</strong>
                                                        <div>Original Payment: {{ showAmount($deposit->final_amount) }}</div>
                                                    @else
                                                        Fare: {{ showAmount($deposit->amount) }}
                                                        <div>Discount: {{ $deposit?->userDiscount?->amount ?: '-' }}</div>
                                                        <div>Final Amount: {{ showAmount($deposit->final_amount) }}</div>
                                                    @endif
                                                @endif
                                            </td>
                                            @if ($status == 'pending')
                                                <td><span
                                                        class="pending-cell-title">{{ $gatewayName ?: __('Payment') }}</span>
                                                </td>
                                            @endif
                                            <td>
                                                @if ($status == 'pending')
                                                    <span class="pending-status">@lang('Pending')</span>
                                                @else
                                                    @php echo $deposit->statusBadge @endphp
                                                @endif
                                            </td>
                                            @if ($status == 'pending')
                                                <td>
                                                    <span
                                                        class="pending-cell-title">{{ showDateTime($expiresAt, 'M j, g:i A') }}</span>
                                                </td>
                                            @endif
                                            @if ($status == 'approved')
                                                <td>
                                                    {{ $deposit->processedBy ? $deposit->processedBy->name : '-' }}
                                                </td>
                                            @endif
                                            <td>
                                                @if ($status == 'pending')
                                                    <div class="pending-actions">
                                                        <a href="{{ route('admin.trip.reservationSlip', $ticket->id) }}"
                                                            target="_blank" rel="noopener"
                                                            class="pending-action-btn pending-voucher-btn">
                                                            <i class="las la-eye"></i> @lang('Voucher')
                                                        </a>
                                                        <button type="button"
                                                            class="pending-action-btn pending-process-btn open-pos-btn"
                                                            data-scan="{{ $deposit->trx }}">
                                                            <i class="las la-money-bill-wave"></i> @lang('Process')
                                                        </button>
                                                    </div>
                                                @else
                                                    @include('admin.deposit.partials.reconciliation')
                                                    <a href="{{ route('admin.deposit.details', $deposit->id) }}"
                                                        class="btn btn-sm btn-outline--primary ms-1">
                                                        <i class="la la-desktop"></i> @lang('Details')
                                                    </a>
                                                @endif
                                            </td>
                                        </tr>
                                    @endif
                                @empty
                                    <tr>
                                        <td class="text-muted text-center" colspan="100%">{{ __($emptyMessage) }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table><!-- table end -->
                    </div>
                </div>
                @if ($deposits->hasPages())
                    <div class="card-footer py-4">
                        @php echo paginateLinks($deposits) @endphp
                    </div>
                @endif
            </div><!-- card end -->
        </div>
    </div>

    @if ($status == 'pending')
        <div class="modal fade payment-flow-modal" id="processPaymentModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">Process Payment — <span data-pos="pnr"></span></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="payment-summary-grid mb-3">
                            <div>
                                <span class="payment-label">Trip</span>
                                <strong data-pos="trip"></strong>
                            </div>
                            <div>
                                <span class="payment-label">Departure</span>
                                <strong data-pos="departure_time"></strong>
                            </div>
                        </div>

                        <div class="payment-ticket-box mb-3">
                            <div class="payment-section-title">Ticket</div>
                            <div id="processTicketRows"></div>
                        </div>

                        <div class="payment-amount-box">
                            <div class="payment-detail-row d-none" data-payment-fee-row>
                                <span>Payment fee<small class="d-block text-wrap" data-payment-fee-computation></small></span>
                                <strong data-payment-fee-amount></strong>
                            </div>
                            <div class="payment-discount-summary d-none" id="posDiscountSummary">
                                <span>Discount applied</span>
                                <strong id="posDiscountAmount"></strong>
                            </div>
                            <div class="payment-total-row">
                                <span>Amount due</span>
                                <strong class="payment-total" data-pos-currency="amount"></strong>
                            </div>
                            <label for="posCashReceived" class="payment-label mt-3 mb-1">Cash received</label>
                            <input type="number" min="0" step="0.01" inputmode="decimal"
                                id="posCashReceived" class="form-control payment-cash-input" placeholder="0.00">
                            <small class="text-danger d-block mt-1" id="posCashError"></small>
                            <div class="payment-change-row mt-3">
                                <span>Change</span>
                                <strong class="payment-change" id="posChange">₱0.00</strong>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer payment-modal-footer">
                        <button type="button" class="btn btn-link text-danger px-0" id="posRejectBtn">Reject</button>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-light payment-secondary-btn"
                                data-bs-dismiss="modal">Cancel</button>
                            <button type="button" class="btn btn--primary payment-primary-btn" id="posProceedBtn"
                                disabled>Proceed <i class="las la-arrow-right ms-1"></i></button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="modal fade payment-flow-modal" id="confirmPaymentModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">Confirm Payment — <span data-confirm="pnr"></span></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="payment-review-alert">
                            <i class="las la-exclamation-circle"></i>
                            <span>Please review the details below before settling. This will mark the booking paid and print
                                the reservation slip.</span>
                        </div>

                        <div class="payment-review-box payment-review-grid mt-3">
                            <div><span class="payment-label">Trip / Route</span><strong data-confirm="route"></strong>
                            </div>
                            <div><span class="payment-label">Bus Type</span><strong data-confirm="bus_type"></strong>
                            </div>
                            <div><span class="payment-label">Departure Time</span><strong
                                    data-confirm="departure_time"></strong></div>
                            <div><span class="payment-label">Travel Date</span><strong
                                    data-confirm="travel_date"></strong></div>
                            <div><span class="payment-label">PNR</span><strong data-confirm="pnr"></strong></div>
                            <div><span class="payment-label">Seat(s)</span><strong data-confirm="seats"></strong></div>
                        </div>

                        <div class="payment-ticket-box mt-3">
                            <div class="payment-section-title">Ticket</div>
                            <div id="confirmTicketRows"></div>
                        </div>

                        <div class="payment-review-box mt-3">
                            <div class="payment-detail-row d-none" data-payment-fee-row>
                                <span>Payment fee<small class="d-block text-wrap" data-payment-fee-computation></small></span>
                                <strong data-payment-fee-amount></strong>
                            </div>
                            <div class="payment-detail-row"><span>Processed by</span><strong
                                    data-confirm="processed_by"></strong></div>
                            <div class="payment-detail-row"><span>Amount to be paid</span><strong
                                    data-confirm-currency="amount"></strong></div>
                            <div class="payment-detail-row"><span>Amount received</span><strong
                                    id="confirmCashReceived"></strong></div>
                            <div class="payment-detail-row payment-change-total"><span>Change to give</span><strong
                                    id="confirmChange"></strong></div>
                        </div>
                    </div>
                    <div class="modal-footer payment-modal-footer">
                        <button type="button" class="btn btn-light payment-secondary-btn" id="posBackBtn">
                            <i class="las la-arrow-left me-1"></i> Back
                        </button>
                        <button type="button" class="btn btn--primary payment-primary-btn" id="posConfirmPrintBtn">
                            <i class="las la-print me-1"></i> Confirm & Print
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="modal fade" id="posRejectModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">Reject Payment</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <form method="POST" id="posRejectForm">
                        @csrf
                        <input type="hidden" name="id" id="posRejectDepositId">
                        <div class="modal-body">
                            <label class="form-label" for="posRejectMessage">Reason for rejection</label>
                            <textarea class="form-control" name="message" id="posRejectMessage" rows="4" maxlength="255" required></textarea>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn--danger">Reject Payment</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif

    @if ($status === 'all')
        <div class="modal fade" id="paymentStatusOverrideModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">@lang('Change Payment Status')</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="@lang('Close')"></button>
                    </div>
                    <form method="POST" action="{{ route('admin.deposit.status.override') }}" id="paymentStatusOverrideForm">
                        @csrf
                        <input type="hidden" name="deposit_id" id="paymentStatusOverrideDepositId">
                        <div class="modal-body">
                            <div class="mb-3">
                                <label class="form-label">@lang('Payment Request ID')</label>
                                <div class="fw-bold" id="paymentStatusOverrideRequestId">-</div>
                            </div>
                            <label class="form-label" for="paymentStatusOverrideSelect">@lang('Payment Status')</label>
                            <select class="form-control" name="status" id="paymentStatusOverrideSelect" required>
                                <option value="{{ Status::PAYMENT_INITIATE }}">@lang('Initiated')</option>
                                <option value="{{ Status::PAYMENT_PENDING }}">@lang('Pending')</option>
                                <option value="{{ Status::PAYMENT_SUCCESS }}">@lang('Successful')</option>
                                <option value="{{ Status::PAYMENT_REJECT }}">@lang('Rejected')</option>
                                <option value="{{ Status::PAYMENT_EXPIRED }}">@lang('Expired')</option>
                            </select>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-light" data-bs-dismiss="modal">@lang('Cancel')</button>
                            <button type="submit" class="btn btn--primary">@lang('Save')</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif
@endsection

@push('breadcrumb-plugins')
    <form class="payment-search-form" method="GET">
        @foreach (['date', 'method_code', 'date_from', 'date_to', 'source', 'payment_method', 'payment_status', 'processed_by'] as $filterName)
            @if (request()->has($filterName) && request($filterName) !== '')
                <input type="hidden" name="{{ $filterName }}" value="{{ request($filterName) }}">
            @endif
        @endforeach
        <label class="payment-search-control" for="paymentSearchInput">
            <i class="las la-search" aria-hidden="true"></i>
            <input id="paymentSearchInput" type="search" name="search" value="{{ request('search') }}"
                placeholder="{{ $status == 'pending' ? __('Search request ID, PNR, or passenger') : __('Search request ID, PNR, passenger, or ref. no.') }}"
                aria-label="{{ $status == 'pending' ? __('Search by payment request ID, PNR, or passenger name') : __('Search by payment request ID, PNR, passenger name, or reference number') }}">
        </label>
    </form>
@endpush
@push('style-lib')
    <link rel="stylesheet" type="text/css" href="{{ asset('assets/global/css/daterangepicker.css') }}">
@endpush
@push('style')
    <style>
        .payment-search-form {
            max-width: 360px;
            width: min(360px, 100%);
        }

        .payment-search-control {
            display: block;
            margin: 0;
            position: relative;
            width: 100%;
        }

        .payment-search-control>i {
            color: #8a909b;
            font-size: 17px;
            left: 13px;
            pointer-events: none;
            position: absolute;
            top: 50%;
            transform: translateY(-50%);
            z-index: 1;
        }

        .payment-search-control>input {
            background: #f7f8fa;
            border: 1px solid #d6d9df;
            border-radius: 7px;
            color: #323843;
            font-size: 13px;
            height: 42px;
            outline: 0;
            padding: 0 14px 0 39px;
            width: 100%;
        }

        .payment-search-control>input:focus {
            background: #fff;
            border-color: #df257b;
            box-shadow: 0 0 0 3px rgba(223, 37, 123, .1);
        }

        .payment-search-control>input::placeholder {
            color: #858b96;
            opacity: 1;
        }

        .all-payment-filters {
            align-items: end;
            background: #fff;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            display: grid;
            gap: 12px;
            grid-template-columns: repeat(6, minmax(145px, 1fr)) auto;
            padding: 14px;
        }

        .all-payment-filters__field {
            min-width: 0;
        }

        .all-payment-filters__field label {
            color: #4b5563;
            display: block;
            font-size: 12px;
            font-weight: 700;
            margin-bottom: 5px;
        }

        .all-payment-filters__field .form-control {
            background: #fff;
            border-color: #d6d9df;
            border-radius: 7px;
            color: #323843;
            font-size: 13px;
            height: 42px;
            min-width: 0;
            width: 100%;
        }

        .all-payment-filters__field .form-control:focus {
            border-color: #df257b;
            box-shadow: 0 0 0 3px rgba(223, 37, 123, .1);
        }

        .all-payment-filters__actions {
            display: flex;
            gap: 8px;
            white-space: nowrap;
        }

        .all-payment-filters__actions .btn {
            align-items: center;
            display: inline-flex;
            gap: 5px;
            justify-content: center;
        }

        @media (max-width: 1599.98px) {
            .all-payment-filters {
                grid-template-columns: repeat(3, minmax(180px, 1fr));
            }

            .all-payment-filters__actions {
                grid-column: 1 / -1;
            }
        }

        @media (max-width: 767.98px) {
            .all-payment-filters {
                grid-template-columns: 1fr;
            }

            .all-payment-filters__actions {
                flex-wrap: wrap;
                grid-column: auto;
            }
        }

        .pending-payments-table {
            margin-bottom: 0;
            min-width: 1520px;
        }

        .pending-payments-table>thead>tr>th {
            font-size: 11px;
            font-weight: 800;
            padding: 13px 12px;
            text-transform: uppercase;
            vertical-align: middle;
            white-space: nowrap;
        }

        .pending-payments-table>thead>tr>th:first-child {
            border-radius: 8px 0 0 0;
        }

        .pending-payments-table>thead>tr>th:last-child {
            border-radius: 0 8px 0 0;
            text-align: right;
        }

        .pending-payments-table>tbody>tr>td {
            background: #fff;
            border-color: #e8eaee;
            color: #3f4652;
            font-size: 12px;
            line-height: 1.4;
            padding: 14px 12px;
            vertical-align: top;
        }

        .pending-payments-table>tbody>tr:hover>td {
            background: #fffafd;
        }

        .pending-payments-table th:nth-child(8),
        .pending-payments-table .pending-amount-cell {
            text-align: right;
        }

        .pending-payments-table .pending-cell-title,
        .pending-payments-table .pending-cell-meta,
        .pending-payments-table .pending-fare-line,
        .pending-payments-table .pending-discount-line,
        .pending-payments-table .pending-final-fare {
            display: block;
        }

        .pending-payments-table .pending-cell-title,
        .pending-payments-table .pending-cell-title a {
            color: #333943;
            font-weight: 700;
        }

        .pending-payments-table .pending-cell-meta,
        .pending-payments-table .pending-fare-line {
            color: #7b8290;
            font-size: 11px;
        }

        .pending-payments-table .pending-route {
            color: #555d69;
            margin-top: 2px;
        }

        .pending-payments-table .pending-pnr {
            color: #df257b;
            font-weight: 800;
            white-space: nowrap;
        }

        .pending-payments-table .pending-seat-count {
            align-items: center;
            background: #eaf8ff;
            border: 1px solid #9edcf6;
            border-radius: 999px;
            color: #197da8;
            display: inline-flex;
            font-size: 10px;
            font-weight: 800;
            gap: 3px;
            margin-left: 5px;
            min-height: 23px;
            padding: 0 7px;
        }

        .pending-payments-table .pending-seats {
            color: #414854;
            font-weight: 700;
            white-space: nowrap;
        }

        .pending-payments-table .pending-passengers {
            min-width: 205px;
        }

        .pending-payments-table .pending-passengers span {
            color: #747b88;
            display: block;
            font-size: 11px;
        }

        .pending-payments-table .pending-passengers strong {
            color: #303640;
        }

        .deposit-ticket-list {
            min-width: 84px;
        }

        .deposit-ticket-list--passengers {
            min-width: 190px;
        }

        .deposit-ticket-list__row {
            display: flex;
            flex-direction: column;
            height: 42px;
            justify-content: center;
            min-width: 0;
            padding: 3px 0;
        }

        .deposit-ticket-list__row + .deposit-ticket-list__row {
            border-top: 1px solid #eef0f3;
        }

        .deposit-ticket-list__row strong,
        .deposit-ticket-list__row span {
            display: block;
            max-width: 100%;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .deposit-ticket-list--seats .deposit-ticket-list__row strong {
            color: #353c47;
            font-size: 12px;
            font-weight: 800;
        }

        .deposit-ticket-list--passengers .deposit-ticket-list__row strong {
            color: #303640;
            font-size: 11px;
        }

        .deposit-ticket-list--passengers .deposit-ticket-list__row span {
            color: #747b88;
            font-size: 10px;
            margin-top: 2px;
        }

        .deposit-ticket-list__toggle {
            align-items: center;
            background: transparent;
            border: 0;
            color: #df257b;
            display: inline-flex;
            font-size: 11px;
            font-weight: 700;
            gap: 5px;
            margin-top: 5px;
            padding: 3px 0;
        }

        .deposit-ticket-list__toggle:hover,
        .deposit-ticket-list__toggle:focus {
            color: #b91560;
        }

        .deposit-ticket-list__toggle i {
            transition: transform .2s ease;
        }

        .deposit-ticket-list__toggle.is-expanded i {
            transform: rotate(180deg);
        }

        .deposit-ticket-list__count {
            color: #747b88;
            font-weight: 600;
        }

        .pending-payments-table .pending-discount-line {
            color: #f47b20;
            font-size: 11px;
        }

        .pending-payments-table .pending-final-fare {
            color: #20242a;
            font-size: 13px;
            font-weight: 900;
        }

        .pending-payments-table .pending-status {
            background: #fff4df;
            border: 1px solid #f8bd59;
            border-radius: 999px;
            color: #b8660b;
            display: inline-flex;
            font-size: 10px;
            font-weight: 700;
            padding: 3px 11px;
        }

        .pending-payments-table .pending-actions {
            display: flex;
            gap: 7px;
            justify-content: flex-end;
            min-width: 160px;
        }

        .pending-payments-table .pending-action-btn {
            align-items: center;
            border-radius: 7px;
            display: inline-flex;
            font-size: 11px;
            font-weight: 700;
            gap: 5px;
            justify-content: center;
            min-height: 32px;
            padding: 0 11px;
            white-space: nowrap;
        }

        .pending-payments-table .pending-voucher-btn {
            background: #fff;
            border: 1px solid #cfd3da;
            color: #505864;
            text-decoration: none;
        }

        .pending-payments-table .pending-process-btn {
            background: #df257b;
            border: 1px solid #df257b;
            color: #fff;
        }

        .pending-payments-table .pending-action-btn:hover {
            color: inherit;
            filter: brightness(.96);
        }

        .approved-payments-table {
            min-width: 1580px;
        }

        .approved-payments-table th:nth-child(8) {
            text-align: left;
        }

        .approved-payments-table th:nth-child(9),
        .approved-payments-table .pending-amount-cell {
            text-align: right;
        }

        .approved-payments-table .approved-references span {
            color: #3f4652;
            display: block;
            font-family: monospace;
            font-size: 11px;
        }

        .approved-payments-table .payment-report-status {
            border-radius: 999px;
            display: inline-flex;
            font-size: 10px;
            font-weight: 700;
            padding: 3px 10px;
        }

        .approved-payments-table .payment-report-status.is-successful {
            background: #eafaf0;
            border: 1px solid #8ed7aa;
            color: #178443;
        }

        .approved-payments-table .payment-report-status.is-rejected {
            background: #fff2e8;
            border: 1px solid #f1b078;
            color: #bc5b14;
        }

        .approved-payments-table .payment-report-status.is-pending {
            background: #fff4df;
            border: 1px solid #f8bd59;
            color: #b8660b;
        }

        .approved-payments-table .payment-report-status.is-expired,
        .approved-payments-table .payment-report-status.is-initiated {
            background: #f1f2f4;
            border: 1px solid #c9cdd4;
            color: #626975;
        }

        .rejected-payments-table th:nth-child(8) {
            text-align: right;
        }

        .rejected-payments-table th:nth-child(9) {
            text-align: left;
        }

        .approved-payments-table .rejection-reason {
            color: #4d5561;
            display: block;
            max-width: 180px;
        }

        .approved-payments-table .approved-actions {
            min-width: 34px;
        }

        .approved-payments-table .approved-actions .pending-action-btn {
            min-width: 32px;
            padding: 0 8px;
        }

        .payment-flow-modal .modal-dialog {
            max-width: 680px;
        }

        .payment-flow-modal .modal-content {
            border: 0;
            border-radius: 12px;
            box-shadow: 0 20px 55px rgba(0, 0, 0, .25);
            overflow: hidden;
        }

        .payment-flow-modal .modal-header,
        .payment-flow-modal .modal-footer {
            padding: 20px 24px;
            border-color: #e5e7eb;
        }

        .payment-flow-modal .modal-title {
            color: #111827;
            font-size: 17px;
            font-weight: 700;
        }

        .payment-flow-modal .modal-body {
            padding: 22px 24px;
            color: #20242b;
            max-height: calc(100vh - 180px);
            overflow-y: auto;
        }

        .payment-summary-grid,
        .payment-review-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px 42px;
        }

        .payment-label {
            display: block;
            color: #6b7280;
            font-size: 11px;
            font-weight: 500;
            letter-spacing: .03em;
            text-transform: uppercase;
        }

        .payment-summary-grid strong,
        .payment-review-grid strong {
            display: block;
            font-size: 14px;
            margin-top: 3px;
        }

        .payment-ticket-box,
        .payment-amount-box,
        .payment-review-box {
            background: #f5f5f7;
            border: 1px solid #dedfe3;
            border-radius: 12px;
            overflow: hidden;
        }

        .payment-section-title {
            background: #ececef;
            color: #626772;
            font-size: 11px;
            letter-spacing: .04em;
            padding: 8px 18px;
            text-transform: uppercase;
        }

        .payment-ticket-row,
        .payment-detail-row {
            align-items: center;
            display: flex;
            justify-content: space-between;
            gap: 20px;
            padding: 12px 18px;
        }

        .payment-ticket-item+.payment-ticket-item,
        .payment-detail-row+.payment-detail-row {
            border-top: 1px solid #dedfe3;
        }

        .payment-ticket-row {
            min-height: 60px;
        }

        .payment-ticket-main {
            min-width: 0;
        }

        .payment-ticket-actions {
            align-items: flex-end;
            display: flex;
            flex: 0 0 auto;
            flex-direction: column;
            gap: 5px;
        }

        .payment-discount-action {
            align-items: center;
            background: transparent;
            border: 0;
            color: #d91c67;
            display: inline-flex;
            font-size: 11px;
            font-weight: 600;
            gap: 4px;
            padding: 0;
        }

        .payment-discount-action:hover,
        .payment-discount-action:focus {
            color: #a90e4b;
        }

        .payment-ticket-price {
            align-items: flex-end;
            display: flex;
            flex-direction: column;
        }

        .payment-ticket-base-fare {
            color: #8b9099;
            font-size: 10px;
            line-height: 1.1;
            text-decoration: line-through;
        }

        .payment-discount-editor {
            border-top: 1px solid #e0e1e5;
            display: none;
            padding: 0 18px 14px;
        }

        .payment-discount-fields {
            display: grid;
            gap: 8px;
            grid-template-columns: minmax(150px, .8fr) minmax(170px, 1.2fr) auto;
        }

        .payment-discount-fields .form-control {
            background: #fff;
            border-color: #cfd2d8;
            border-radius: 7px;
            font-size: 13px;
            height: 40px;
        }

        .payment-discount-apply {
            border-radius: 7px;
            min-width: 74px;
        }

        .payment-ticket-name {
            font-size: 14px;
            font-weight: 600;
        }

        .payment-ticket-meta {
            color: #737783;
            font-size: 12px;
            margin-left: 7px;
        }

        .payment-ticket-contact {
            color: #697384;
            font-size: 11px;
            margin-top: 5px;
        }

        .payment-ticket-fare,
        .payment-detail-row strong {
            color: #101318;
            font-size: 15px;
            white-space: nowrap;
        }

        .payment-amount-box {
            padding: 18px;
        }

        .payment-total-row,
        .payment-change-row {
            align-items: center;
            display: flex;
            justify-content: space-between;
        }

        .payment-discount-summary {
            align-items: center;
            border-bottom: 1px solid #dedfe3;
            color: #9a5d20;
            display: flex;
            font-size: 12px;
            justify-content: space-between;
            margin: -4px 0 14px;
            padding: 0 0 10px;
        }

        .payment-discount-summary strong {
            color: #c86616;
        }

        .payment-total {
            color: #df1465;
            font-size: 25px;
        }

        .payment-cash-input {
            background: #ececef;
            border-color: #d2d4d9;
            border-radius: 8px;
            font-size: 18px;
            font-weight: 700;
            height: 52px;
        }

        .payment-change,
        .payment-change-total strong {
            color: #07852d !important;
            font-size: 21px !important;
        }

        .payment-review-alert {
            align-items: flex-start;
            background: #fff6fa;
            border: 1px solid #f29abd;
            border-radius: 10px;
            color: #34363b;
            display: flex;
            font-size: 13px;
            gap: 10px;
            line-height: 1.45;
            padding: 13px 16px;
        }

        .payment-review-alert i {
            color: #e30d64;
            font-size: 19px;
        }

        .payment-review-box.payment-review-grid {
            padding: 16px 18px;
        }

        .payment-detail-row span {
            font-size: 13px;
        }

        .payment-change-total {
            font-size: 16px;
            font-weight: 700;
        }

        .payment-modal-footer {
            justify-content: space-between;
        }

        .payment-primary-btn,
        .payment-secondary-btn {
            border-radius: 8px;
            font-weight: 600;
            min-height: 42px;
            padding-left: 18px;
            padding-right: 18px;
        }

        @media (max-width: 575.98px) {

            .payment-summary-grid,
            .payment-review-grid {
                grid-template-columns: 1fr;
                gap: 12px;
            }

            .payment-flow-modal .modal-header,
            .payment-flow-modal .modal-footer,
            .payment-flow-modal .modal-body {
                padding-left: 16px;
                padding-right: 16px;
            }

            .payment-ticket-row {
                align-items: flex-start;
                gap: 10px;
                padding-left: 14px;
                padding-right: 14px;
            }

            .payment-ticket-name,
            .payment-ticket-meta {
                display: block;
                margin-left: 0;
            }

            .payment-discount-editor {
                padding-left: 14px;
                padding-right: 14px;
            }

            .payment-discount-fields {
                grid-template-columns: 1fr;
            }
        }
    </style>
@endpush

@push('script')
    <script src="{{ asset('assets/global/js/moment.min.js') }}"></script>
    <script src="{{ asset('assets/global/js/daterangepicker.min.js') }}"></script>
    @if ($status == 'pending')
        <script src="{{ asset('assets/admin/js/vendor/qz-tray.min.js') }}"></script>
        <script src="{{ asset('assets/admin/js/qz-printer.js') }}"></script>
    @endif
    <script>
        (function($) {
            "use strict"

            $(document).on('click', '.deposit-ticket-list__toggle', function() {
                const group = String($(this).data('deposit-list-toggle'));
                const expanding = $(this).attr('aria-expanded') !== 'true';

                $('.deposit-ticket-list').filter(function() {
                    return String($(this).data('deposit-list-content')) === group;
                }).find('.deposit-ticket-list__row.is-extra').toggleClass('d-none', !expanding);

                $('.deposit-ticket-list__toggle').filter(function() {
                    return String($(this).data('deposit-list-toggle')) === group;
                }).each(function() {
                    $(this)
                        .attr('aria-expanded', expanding ? 'true' : 'false')
                        .toggleClass('is-expanded', expanding)
                        .find('[data-deposit-list-label]')
                        .text(expanding ? @json(__('View less')) : @json(__('View more')));
                });
            });

            @if ($status === 'all')
                const paymentStatusOverrideModal = new bootstrap.Modal(
                    document.getElementById('paymentStatusOverrideModal')
                );

                $(document).on('click', '.payment-status-override-btn', function() {
                    $('#paymentStatusOverrideDepositId').val($(this).data('deposit-id'));
                    $('#paymentStatusOverrideRequestId').text($(this).data('payment-request') || '-');
                    $('#paymentStatusOverrideSelect').val(String($(this).data('payment-status')));
                    paymentStatusOverrideModal.show();
                });
            @endif

            @if ($status == 'pending')
                const currencyFormatter = new Intl.NumberFormat('en-PH', {
                    style: 'currency',
                    currency: 'PHP'
                });
                const processPaymentElement = document.getElementById('processPaymentModal');
                const confirmPaymentElement = document.getElementById('confirmPaymentModal');
                const rejectPaymentElement = document.getElementById('posRejectModal');
                const processPaymentModal = new bootstrap.Modal(processPaymentElement);
                const confirmPaymentModal = new bootstrap.Modal(confirmPaymentElement);
                const rejectPaymentModal = new bootstrap.Modal(rejectPaymentElement);
                let activePayment = null;
                let processingHeartbeatTimer = null;
                let processingHeartbeatFailures = 0;
                let paymentFinalizationInProgress = false;
                let paymentModalTransitionInProgress = false;
                let lastPaymentLookup = null;
                let paymentAttemptId = null;
                const appBaseUrl = @json(url('/'));
                const processingAdminId = {{ auth('admin')->id() }};
                const csrfToken = @json(csrf_token());
                const pendingStatusUrl = @json(route('admin.deposit.pending.status'));
                const printerTimeouts = {
                    connection: 8000,
                    discovery: 5000,
                    job: 15000
                };
                const requestTimeouts = {
                    lease: 10000,
                    confirmation: 20000,
                    reservationSlip: 30000
                };
                const confirmPrintButtonDefaultLabel = $('#posConfirmPrintBtn').html();
                const params = new URLSearchParams(window.location.search);

                if (params.get('newly_approved')) {
                    const ticketUrl = localStorage.getItem('to_print_ticket');
                    if (ticketUrl) {
                        setTimeout(() => {
                            window.open(ticketUrl, '_blank');
                            localStorage.removeItem('to_print_ticket');
                        }, 1000);
                    }
                    params.delete('newly_approved');
                    const cleanUrl = `${window.location.pathname}${params.toString() ? `?${params.toString()}` : ''}`;
                    window.history.replaceState({}, document.title, cleanUrl);
                }

                const formatCurrency = value => currencyFormatter.format(Number(value) || 0);
                const escapeHtml = value => $('<div>').text(value ?? '').html();
                const formatSeatLabel = value => (Array.isArray(value) ? value : String(value ?? '').split(','))
                    .map(seat => String(seat).trim().replace(/^\d+-/, ''))
                    .filter(Boolean)
                    .join(', ');
                const absoluteUrl = value => {
                    if (!value) return value;
                    if (/^https?:\/\//i.test(value)) return value;
                    return `${appBaseUrl.replace(/\/$/, '')}/${String(value).replace(/^\/+/, '')}`;
                };

                function withTimeout(promise, timeout, message) {
                    let timer;
                    const timeoutPromise = new Promise((resolve, reject) => {
                        timer = window.setTimeout(() => reject(new Error(message)), timeout);
                    });

                    return Promise.race([promise, timeoutPromise])
                        .finally(() => window.clearTimeout(timer));
                }

                function jsonRequest(options, timeout, timeoutMessage) {
                    return new Promise((resolve, reject) => {
                        $.ajax({
                            ...options,
                            dataType: 'json',
                            timeout
                        }).done(resolve).fail(function(xhr, textStatus, errorThrown) {
                            const timedOut = textStatus === 'timeout';
                            const error = new Error(
                                timedOut
                                    ? timeoutMessage
                                    : (xhr.responseJSON?.message || errorThrown || 'The request failed.')
                            );
                            error.responseJSON = xhr.responseJSON;
                            error.status = xhr.status;
                            error.timedOut = timedOut;
                            reject(error);
                        });
                    });
                }

                const wait = milliseconds => new Promise(resolve => window.setTimeout(resolve, milliseconds));
                const createPaymentAttemptId = () => window.crypto?.randomUUID?.() ||
                    `payment-${Date.now()}-${Math.random().toString(16).slice(2)}`;

                function releasePaymentModalFocus(modalElement) {
                    const focusedElement = document.activeElement;

                    if (focusedElement && modalElement.contains(focusedElement) &&
                        typeof focusedElement.blur === 'function') {
                        focusedElement.blur();
                    }
                }

                function switchPaymentModal(sourceElement, sourceModal, destinationElement, destinationModal,
                    focusSelector) {
                    if (paymentModalTransitionInProgress) return;

                    paymentModalTransitionInProgress = true;
                    const transitionTimer = window.setTimeout(function() {
                        destinationModal.show();
                        paymentModalTransitionInProgress = false;
                    }, 1200);

                    destinationElement.addEventListener('shown.bs.modal', function() {
                        window.clearTimeout(transitionTimer);
                        paymentModalTransitionInProgress = false;

                        if (focusSelector) {
                            $(focusSelector).trigger('focus');
                        }
                    }, { once: true });

                    sourceElement.addEventListener('hidden.bs.modal', function() {
                        destinationModal.show();
                    }, { once: true });

                    releasePaymentModalFocus(sourceElement);
                    sourceModal.hide();
                }

                function discountOptionsHtml(payment) {
                    return (payment.discounts || []).map(discount =>
                        `<option value="${escapeHtml(discount.id)}">${escapeHtml(discount.name)} - ${escapeHtml(discount.percentage)}%</option>`
                    ).join('');
                }

                function stopProcessingHeartbeat() {
                    window.clearInterval(processingHeartbeatTimer);
                    processingHeartbeatTimer = null;
                }

                function renewProcessingLease(payment = activePayment) {
                    if (!payment?.processing_token) {
                        return Promise.reject(new Error('No active payment processing session.'));
                    }

                    return jsonRequest({
                        url: payment.heartbeat_url,
                        method: 'POST',
                        data: {
                            _token: csrfToken,
                            deposit_id: payment.deposit_id,
                            processing_token: payment.processing_token
                        }
                    }, requestTimeouts.lease, 'The processing session check timed out.');
                }

                function startProcessingHeartbeat() {
                    stopProcessingHeartbeat();
                    processingHeartbeatFailures = 0;
                    processingHeartbeatTimer = window.setInterval(function() {
                        renewProcessingLease().then(function() {
                            processingHeartbeatFailures = 0;
                        }).catch(function(error) {
                            if (paymentFinalizationInProgress) return;

                            const sessionEnded = [404, 409, 410, 419, 422].includes(error.status);

                            if (!sessionEnded) {
                                processingHeartbeatFailures += 1;

                                if (processingHeartbeatFailures === 1) {
                                    notify('warning',
                                        'The connection was interrupted. Payment processing will keep retrying.');
                                }

                                return;
                            }

                            stopProcessingHeartbeat();
                            notify('error', error.responseJSON?.message ||
                                'This payment processing session has ended. Please open the payment again.');
                            activePayment = null;
                            processPaymentModal.hide();
                            confirmPaymentModal.hide();
                            rejectPaymentModal.hide();
                        });
                    }, 30000);
                }

                function releaseActivePayment(useBeacon = false) {
                    if (!activePayment?.processing_token) return;

                    const payment = activePayment;
                    activePayment = null;
                    stopProcessingHeartbeat();
                    processingHeartbeatFailures = 0;

                    if (useBeacon && navigator.sendBeacon) {
                        const data = new FormData();
                        data.append('_token', csrfToken);
                        data.append('deposit_id', payment.deposit_id);
                        data.append('processing_token', payment.processing_token);
                        navigator.sendBeacon(payment.release_url, data);
                        return;
                    }

                    $.ajax({
                        url: payment.release_url,
                        method: 'POST',
                        data: {
                            _token: csrfToken,
                            deposit_id: payment.deposit_id,
                            processing_token: payment.processing_token
                        }
                    });
                }

                function pollPendingPayments() {
                    const rows = $('tr[data-pending-deposit-id]');
                    const ids = rows.map(function() {
                        return Number(this.dataset.pendingDepositId);
                    }).get();

                    if (!ids.length) return;

                    $.getJSON(pendingStatusUrl, { ids }).done(function(result) {
                        const activeIds = new Set((result.active_ids || []).map(Number));

                        rows.each(function() {
                            const row = $(this);
                            if (!activeIds.has(Number(this.dataset.pendingDepositId))) {
                                row.fadeOut(180, function() {
                                    row.remove();
                                });
                            }
                        });
                    });
                }

                window.setInterval(pollPendingPayments, 3000);

                function ticketRowsHtml(payment, editable = false) {
                    return payment.tickets.map(ticket => `
                        <div class="payment-ticket-item" data-ticket-seat="${escapeHtml(ticket.seat)}">
                            <div class="payment-ticket-row">
                                <div class="payment-ticket-main">
                                    <span class="payment-ticket-name">${escapeHtml(ticket.passenger_name || payment.passenger_name)}</span>
                                    <span class="payment-ticket-meta">${escapeHtml(ticket.passenger_type || payment.passenger_type)} &middot; Seat ${escapeHtml(formatSeatLabel(ticket.seat))}</span>
                                </div>
                                <div class="payment-ticket-actions">
                                    ${editable && payment.can_adjust_discounts ? (ticket.is_discounted ? `
                                        <button type="button" class="payment-discount-action pos-remove-discount" data-seat="${escapeHtml(ticket.seat)}">
                                            <i class="las la-times"></i> Remove discount
                                        </button>
                                    ` : `
                                        <button type="button" class="payment-discount-action pos-show-discount" data-seat="${escapeHtml(ticket.seat)}" ${(payment.discounts || []).length ? '' : 'disabled'}>
                                            <i class="las la-plus-circle"></i> Apply discount
                                        </button>
                                    `) : ''}
                                    <span class="payment-ticket-price">
                                        ${ticket.is_discounted ? `<small class="payment-ticket-base-fare">${formatCurrency(ticket.base_fare)}</small>` : ''}
                                        <strong class="payment-ticket-fare">${formatCurrency(ticket.fare)}</strong>
                                    </span>
                                </div>
                            </div>
                            ${editable && payment.can_adjust_discounts && !ticket.is_discounted ? `
                                <div class="payment-discount-editor">
                                    <div class="payment-discount-fields">
                                        <select class="form-control pos-discount-select" aria-label="Discount type">
                                            <option value="">Select discount</option>
                                            ${discountOptionsHtml(payment)}
                                        </select>
                                        <input type="text" class="form-control pos-discount-id" maxlength="100" placeholder="Passenger ID number" aria-label="Passenger ID number">
                                        <button type="button" class="btn btn--primary payment-discount-apply pos-apply-discount" data-seat="${escapeHtml(ticket.seat)}">Apply</button>
                                    </div>
                                </div>
                            ` : ''}
                            ${ticket.contact_number ? `<div class="payment-ticket-contact"><i class="las la-phone"></i> ${escapeHtml(ticket.contact_number)}</div>` : ''}
                        </div>
                    `).join('');
                }

                function fillProcessModal(payment, resetTender = true) {
                    const currentTender = $('#posCashReceived').val();
                    $('[data-pos="pnr"]').text(payment.pnr);
                    $('[data-pos="trip"]').text(payment.trip);
                    $('[data-pos="departure_time"]').text(payment.departure_time);
                    $('[data-pos-currency="amount"]').text(formatCurrency(payment.amount));
                    $('[data-payment-fee-row]').toggleClass('d-none', !payment.payment_fee_computation);
                    $('[data-payment-fee-computation]').text(payment.payment_fee_computation || '');
                    $('[data-payment-fee-amount]').text(formatCurrency(payment.payment_fee || 0));
                    $('#processTicketRows').html(ticketRowsHtml(payment, true));
                    $('#posDiscountSummary').toggleClass('d-none', Number(payment.discount_amount || 0) <= 0);
                    $('#posDiscountAmount').text(`-${formatCurrency(payment.discount_amount)}`);
                    $('#posCashReceived').val(resetTender ? '' : currentTender);

                    if (resetTender) {
                        $('#posCashError').text('');
                        $('#posChange').text(formatCurrency(0));
                        $('#posProceedBtn').prop('disabled', true);
                    } else {
                        updateTenderedAmount();
                    }
                }

                function updateTenderedAmount() {
                    const cash = Number($('#posCashReceived').val()) || 0;
                    const change = cash - Number(activePayment?.amount || 0);
                    const valid = cash >= Number(activePayment?.amount || 0);

                    $('#posChange').text(formatCurrency(Math.max(change, 0)));
                    $('#posCashError').text(cash > 0 && !valid ? 'Cash received is less than the amount due.' : '');
                    $('#posProceedBtn').prop('disabled', !valid);

                    return valid;
                }

                function fillConfirmModal() {
                    const cash = Number($('#posCashReceived').val()) || 0;
                    const change = cash - Number(activePayment.amount);
                    const seats = formatSeatLabel(activePayment.tickets.map(ticket => ticket.seat));

                    Object.entries({
                        pnr: activePayment.pnr,
                        route: activePayment.route,
                        bus_type: activePayment.bus_type,
                        departure_time: activePayment.departure_time,
                        travel_date: activePayment.travel_date,
                        seats,
                        processed_by: activePayment.processed_by
                    }).forEach(([key, value]) => $(`[data-confirm="${key}"]`).text(value));

                    $('[data-confirm-currency="amount"]').text(formatCurrency(activePayment.amount));
                    $('#confirmCashReceived').text(formatCurrency(cash));
                    $('#confirmChange').text(formatCurrency(change));
                    $('#confirmTicketRows').html(ticketRowsHtml(activePayment));
                }

                function discountErrorMessage(xhr) {
                    const errors = xhr.responseJSON?.errors;
                    if (errors) {
                        const first = Object.values(errors).flat()[0];
                        if (first) return first;
                    }

                    return xhr.responseJSON?.message || 'Unable to update this ticket discount.';
                }

                function adjustTicketDiscount(ticketItem, payload) {
                    if (!activePayment) return;

                    const controls = ticketItem.find('button, select, input');
                    controls.prop('disabled', true);

                    $.ajax({
                        url: activePayment.discount_adjust_url,
                        method: 'POST',
                        data: {
                            ...payload,
                            processing_token: activePayment.processing_token
                        },
                        dataType: 'json',
                        headers: {
                            Accept: 'application/json',
                            'X-CSRF-TOKEN': @json(csrf_token())
                        }
                    }).done(function(response) {
                        activePayment = response.payment;
                        fillProcessModal(activePayment, false);
                        notify('success', response.message);
                    }).fail(function(xhr) {
                        controls.prop('disabled', false);
                        notify('error', discountErrorMessage(xhr));
                    });
                }

                $(document).on('click', '.pos-show-discount', function() {
                    const item = $(this).closest('.payment-ticket-item');
                    item.find('.payment-discount-editor').stop(true, true).slideToggle(150, function() {
                        if ($(this).is(':visible')) {
                            $(this).find('.pos-discount-select').trigger('focus');
                        }
                    });
                });

                $(document).on('click', '.pos-apply-discount', function() {
                    const item = $(this).closest('.payment-ticket-item');
                    const discountId = item.find('.pos-discount-select').val();
                    const idNumber = item.find('.pos-discount-id').val().trim();

                    if (!discountId || !idNumber) {
                        notify('error', 'Select a discount and enter the passenger ID number.');
                        return;
                    }

                    adjustTicketDiscount(item, {
                        seat: $(this).data('seat'),
                        action: 'apply',
                        discount_id: discountId,
                        id_number: idNumber
                    });
                });

                $(document).on('click', '.pos-remove-discount', function() {
                    const item = $(this).closest('.payment-ticket-item');
                    adjustTicketDiscount(item, {
                        seat: $(this).data('seat'),
                        action: 'remove'
                    });
                });

                function openPendingPayment(scanValue, trigger, afterOpen = null) {
                    const button = $(trigger);
                    const originalLabel = button.length ? button.html() : '';

                    if (!String(scanValue || '').trim()) {
                        notify('error', 'Enter or scan a PNR or transaction number.');
                        return;
                    }

                    if (button.length) {
                        button.prop('disabled', true).html('<i class="las la-spinner la-spin"></i> Loading');
                    }

                    lastPaymentLookup = String(scanValue).trim();

                    $.ajax({
                        url: @json(route('admin.deposit.pending.scan')),
                        method: 'GET',
                        data: {
                            scan: scanValue
                        },
                        dataType: 'json',
                        timeout: 15000,
                        headers: {
                            Accept: 'application/json'
                        }
                    }).done(function(payment) {
                        activePayment = payment;
                        paymentFinalizationInProgress = false;
                        paymentAttemptId = null;
                        $('#posConfirmPrintBtn')
                            .prop('disabled', false)
                            .html(confirmPrintButtonDefaultLabel);
                        startProcessingHeartbeat();
                        fillProcessModal(payment);

                        if (typeof afterOpen === 'function') {
                            afterOpen(payment);
                        }

                        processPaymentModal.show();
                    }).fail(function(xhr) {
                        notify('error', xhr.responseJSON?.message || 'Unable to find this pending payment.');
                    }).always(function() {
                        if (button.length) {
                            button.prop('disabled', false).html(originalLabel);
                        }
                    });
                }

                $('#qrScanForm').on('submit', function(event) {
                    event.preventDefault();
                    const form = this;
                    const scanInput = $('#qrScanInput');
                    const submitButton = $(form).find('[type="submit"]');

                    openPendingPayment(scanInput.val(), submitButton, function() {
                        $('#qrScanInput').val('');
                    });
                });

                $('.open-pos-btn').on('click', function() {
                    openPendingPayment($(this).data('scan'), this);
                });

                $('#qrScanForm').on('change', '#qrScanInput', function() {
                    if (this.value.trim()) {
                        this.form.requestSubmit();
                    }
                });

                $('#processPaymentModal').on('shown.bs.modal', function() {
                    $('#posCashReceived').trigger('focus');
                });

                $('#processPaymentModal, #confirmPaymentModal, #posRejectModal').on('hide.bs.modal', function() {
                    releasePaymentModalFocus(this);
                });

                $('#processPaymentModal, #confirmPaymentModal, #posRejectModal').on('hidden.bs.modal', function() {
                    window.setTimeout(function() {
                        if (paymentModalTransitionInProgress || paymentFinalizationInProgress) return;

                        const flowStillOpen = $('#processPaymentModal, #confirmPaymentModal, #posRejectModal')
                            .is('.show');

                        if (!flowStillOpen && !paymentFinalizationInProgress) {
                            releaseActivePayment();
                        }
                    }, 350);
                });

                $('#posCashReceived').on('input', updateTenderedAmount).on('keydown', function(event) {
                    if (event.key === 'Enter' && updateTenderedAmount()) {
                        event.preventDefault();
                        $('#posProceedBtn').trigger('click');
                    }
                });

                $('#posProceedBtn').on('click', function() {
                    if (!activePayment || !updateTenderedAmount()) return;

                    fillConfirmModal();
                    switchPaymentModal(
                        processPaymentElement,
                        processPaymentModal,
                        confirmPaymentElement,
                        confirmPaymentModal,
                        '#posConfirmPrintBtn'
                    );
                });

                $('#posBackBtn').on('click', function() {
                    switchPaymentModal(
                        confirmPaymentElement,
                        confirmPaymentModal,
                        processPaymentElement,
                        processPaymentModal,
                        '#posCashReceived'
                    );
                });

                $('#posRejectBtn').on('click', function() {
                    if (!activePayment) return;

                    $('#posRejectForm').attr('action', activePayment.reject_url);
                    $('#posRejectDepositId').val(activePayment.deposit_id);
                    $('#posRejectMessage').val('');
                    switchPaymentModal(
                        processPaymentElement,
                        processPaymentModal,
                        rejectPaymentElement,
                        rejectPaymentModal,
                        '#posRejectMessage'
                    );
                });

                $('#posRejectForm').on('submit', function() {
                    paymentFinalizationInProgress = true;
                });

                async function printReservation(fileUrl) {
                    if (typeof qz === 'undefined' || typeof connectQZ !== 'function' || typeof getPrinter !==
                        'function') {
                        throw new Error('QZ Tray is not available. Please start QZ Tray and try again.');
                    }

                    await withTimeout(
                        Promise.resolve().then(() => connectQZ()),
                        printerTimeouts.connection,
                        'Printer connection timed out. Please check QZ Tray.'
                    );
                    const printer = await withTimeout(
                        Promise.resolve().then(() => getPrinter()),
                        printerTimeouts.discovery,
                        'Printer discovery timed out. Please check the default printer.'
                    );

                    if (!printer) {
                        throw new Error('No default printer was detected.');
                    }

                    const config = qz.configs.create(printer, {
                        scaleContent: true,
                        colorType: 'color'
                    });

                    return withTimeout(
                        qz.print(config, [{
                            type: 'pdf',
                            format: 'file',
                            data: fileUrl,
                            options: {
                                autoRotate: true
                            }
                        }]),
                        printerTimeouts.job,
                        'The printer did not acknowledge the print job in time.'
                    );
                }

                function completeConfirmedPayment(payment, button, originalLabel) {
                    activePayment = null;
                    paymentFinalizationInProgress = false;
                    paymentAttemptId = null;
                    processingHeartbeatFailures = 0;
                    stopProcessingHeartbeat();
                    button.prop('disabled', false).html(originalLabel);

                    try {
                        confirmPaymentModal.hide();
                    } catch (modalError) {
                        console.error('Payment was confirmed, but the modal could not be closed.', modalError);
                    }

                    $(`tr[data-pending-deposit-id="${Number(payment.deposit_id)}"]`)
                        .fadeOut(180, function() {
                            $(this).remove();
                        });
                }

                function openPrintFallback(openUrl) {
                    localStorage.setItem('to_print_ticket', openUrl);
                    const previewWindow = window.open(openUrl, '_blank');

                    if (previewWindow) {
                        previewWindow.opener = null;
                        localStorage.removeItem('to_print_ticket');
                    }

                    return Boolean(previewWindow);
                }

                function requestPaymentConfirmation(payment) {
                    return jsonRequest({
                        url: payment.confirmation_url,
                        method: 'POST',
                        data: {
                            _token: csrfToken,
                            deposit_id: payment.deposit_id,
                            processing_token: payment.processing_token,
                            confirmation_attempt_id: paymentAttemptId
                        },
                        headers: {
                            Accept: 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Payment-Attempt-ID': paymentAttemptId
                        }
                    }, requestTimeouts.confirmation, 'Payment confirmation timed out.');
                }

                async function finalizePendingPayment(payment) {
                    try {
                        return await requestPaymentConfirmation(payment);
                    } catch (error) {
                        if (!error.timedOut) throw error;

                        notify('warning', 'The confirmation response is delayed. Checking the payment again...');
                        await wait(1000);

                        // The endpoint is idempotent for the cashier who completed the payment.
                        return requestPaymentConfirmation(payment);
                    }
                }

                async function recoverPaymentClaim(payment = null) {
                    const lookup = payment?.pnr || lastPaymentLookup ||
                        $('[data-confirm="pnr"]').first().text().trim();

                    if (!lookup) {
                        throw new Error('The payment session was lost. Please open the payment again.');
                    }

                    const recoveredPayment = await jsonRequest({
                        url: @json(route('admin.deposit.pending.scan')),
                        method: 'GET',
                        data: { scan: lookup },
                        headers: { Accept: 'application/json' }
                    }, 15000, 'Unable to restore the payment session in time.');

                    activePayment = recoveredPayment;
                    lastPaymentLookup = lookup;
                    startProcessingHeartbeat();

                    return recoveredPayment;
                }

                async function confirmAndPrintPayment() {
                    const button = $('#posConfirmPrintBtn');

                    // Prevent duplicate requests.
                    if (paymentFinalizationInProgress) return;

                    const originalLabel = button.html();

                    button.prop('disabled', true).html(
                        '<i class="las la-spinner la-spin"></i> Processing...'
                    );
                    paymentFinalizationInProgress = true;
                    paymentAttemptId = createPaymentAttemptId();
                    let confirmedPayment = activePayment;

                    try {
                        if (!confirmedPayment) {
                            notify('warning', 'Restoring the payment processing session...');
                            confirmedPayment = await recoverPaymentClaim();
                        }

                        stopProcessingHeartbeat();

                        let confirmation;

                        try {
                            confirmation = await finalizePendingPayment(confirmedPayment);
                        } catch (error) {
                            if (error.responseJSON?.code !== 'processing_session_inactive') throw error;

                            notify('warning', 'The processing session changed. Restoring it now...');
                            confirmedPayment = await recoverPaymentClaim(confirmedPayment);
                            stopProcessingHeartbeat();
                            confirmation = await finalizePendingPayment(confirmedPayment);
                        }

                        completeConfirmedPayment(confirmedPayment, button, originalLabel);
                        notify('success', 'Payment confirmed. Sending the reservation slip to the printer.');

                        try {
                            const result = await jsonRequest({
                                url: confirmation.print_url || confirmedPayment.print_url,
                                method: 'GET',
                                data: {
                                    admin_request: true,
                                    admin_id: processingAdminId
                                }
                            }, requestTimeouts.reservationSlip, 'Reservation slip generation timed out.');

                            if (!result.success || !result.file_url) {
                                throw new Error(result.message || 'Unable to create the reservation slip.');
                            }

                            const printUrl = absoluteUrl(result.file_url);
                            const openUrl = absoluteUrl(
                                result.reservation_slip_url || confirmation.reservation_slip_url || result.file_url
                            );

                            await printReservation(printUrl);
                            localStorage.removeItem('to_print_ticket');
                            notify('success', 'Reservation slip printed successfully.');
                        } catch (printError) {
                            const openUrl = absoluteUrl(
                                confirmation.reservation_slip_url || confirmedPayment.reservation_slip_url
                            );
                            const previewOpened = openPrintFallback(openUrl);
                            notify(
                                'warning',
                                previewOpened
                                    ? `Payment was confirmed, but automatic printing failed: ${printError.message} The reservation slip was opened for manual printing.`
                                    : `Payment was confirmed, but automatic printing failed: ${printError.message} Open the reservation slip from Approved Deposits.`
                            );
                        }
                    } catch (error) {
                        paymentFinalizationInProgress = false;
                        const reference = error.responseJSON?.reference || paymentAttemptId;
                        const message =
                            error.responseJSON?.message ||
                            error.message ||
                            'Unable to confirm this payment.';

                        notify('error', reference ? `${message} Reference: ${reference}` : message);
                        button.prop('disabled', false).html(originalLabel);
                        paymentAttemptId = null;

                        if (activePayment?.deposit_id === confirmedPayment?.deposit_id) {
                            startProcessingHeartbeat();
                        }
                    }
                }

                // Button click
                $(document).off('click.posConfirmPayment', '#posConfirmPrintBtn')
                    .on('click.posConfirmPayment', '#posConfirmPrintBtn', function(event) {
                        event.preventDefault();
                        confirmAndPrintPayment();
                    });

                // Enter hotkey
                $(document).on('keydown.posConfirmPayment', function(event) {
                    if (event.key !== 'Enter') return;

                    const modalElement = $('#confirmPaymentModal');

                    // Only trigger while the confirmation modal is open.
                    if (!modalElement.hasClass('show')) return;

                    // Avoid triggering while typing inside a textarea.
                    if ($(event.target).is('textarea')) return;

                    event.preventDefault();
                    confirmAndPrintPayment();
                });

                window.addEventListener('beforeunload', function() {
                    if (!paymentFinalizationInProgress) {
                        releaseActivePayment(true);
                    }
                });
            @endif

            const datePicker = $('.date-range').daterangepicker({
                autoUpdateInput: false,
                locale: {
                    cancelLabel: 'Clear'
                },
                showDropdowns: true,
                ranges: {
                    'Today': [moment(), moment()],
                    'Yesterday': [moment().subtract(1, 'days'), moment().subtract(1, 'days')],
                    'Last 7 Days': [moment().subtract(6, 'days'), moment()],
                    'Last 15 Days': [moment().subtract(14, 'days'), moment()],
                    'Last 30 Days': [moment().subtract(30, 'days'), moment()],
                    'This Month': [moment().startOf('month'), moment().endOf('month')],
                    'Last Month': [moment().subtract(1, 'month').startOf('month'), moment().subtract(1, 'month')
                        .endOf('month')
                    ],
                    'Last 6 Months': [moment().subtract(6, 'months').startOf('month'), moment().endOf('month')],
                    'This Year': [moment().startOf('year'), moment().endOf('year')],
                },
                maxDate: moment()
            });
            const changeDatePickerText = (event, startDate, endDate) => {
                $(event.target).val(startDate.format('MMMM DD, YYYY') + ' - ' + endDate.format('MMMM DD, YYYY'));
            }


            $('.date-range').on('apply.daterangepicker', (event, picker) => changeDatePickerText(event, picker
                .startDate, picker.endDate));


            if ($('.date-range').val()) {
                let dateRange = $('.date-range').val().split(' - ');
                $('.date-range').data('daterangepicker').setStartDate(new Date(dateRange[0]));
                $('.date-range').data('daterangepicker').setEndDate(new Date(dateRange[1]));
            }

        })(jQuery)
    </script>
@endpush
