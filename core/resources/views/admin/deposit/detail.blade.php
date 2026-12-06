@extends('admin.layouts.app')
@section('panel')
    @php
        $fareSummary = $deposit->bookedTicket->fareSummary();
        $hasValidatedPassengers = $fareSummary['validated_count'] > 0;
        $passengerTypes = collect($deposit->bookedTicket->passenger_manifest ?: [])->map(fn ($entry) =>
            ($entry['passenger_type'] ?? 'regular') === 'discounted' ? ($entry['discount_name'] ?? 'Discounted') : 'Regular'
        )->unique()->implode(', ');
    @endphp
    @if ((int) $deposit->status !== \App\Constants\Status::PAYMENT_SUCCESS && $deposit->requiresPaynamicsReconciliation())
        <div class="alert alert-warning" role="alert">
            <strong>@lang('Payment requires manual reconciliation.')</strong>
            @lang('The passenger may already have been charged. Do not collect another payment until settlement is verified.')
            @include('admin.deposit.partials.reconciliation')
        </div>
    @endif
    @if ($deposit->booking_review_reason)
        <div class="alert alert-warning" role="alert">
            <strong>@lang('Payment received. Booking requires review.')</strong>
            {{ $deposit->booking_review_reason }}
        </div>
    @endif
    <div class="row mb-none-30 justify-content-center">
        <div class="col-xl-4 col-md-6 mb-30">
            <div class="card overflow-hidden box--shadow1">
                <div class="card-body">
                    <h5 class="mb-20 text-muted">@lang('Deposit Via') @if ($deposit->method_code < 5000)
                            {{ __($deposit->gateway?->name ?: 'Not selected') }}
                        @else
                            @lang('Google Pay')
                        @endif
                    </h5>
                    <ul class="list-group">
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            @lang('Date')
                            <span class="fw-bold">{{ showDateTime($deposit->created_at) }}</span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            @lang('Transaction Number')
                            <span class="fw-bold">{{ $deposit->trx }}</span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            <span class="text-muted">@lang('Trip / Route')</span>
                            <span class="fw-bold text-dark text-end">
                                {{ $deposit->bookedTicket->pickup->name }}
                                <i class="las la-long-arrow-alt-right mx-1 text-muted"></i>
                                {{ $deposit->bookedTicket->drop->name }}
                            </span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            @lang('PNR Number')
                            <span class="fw-bold">{{ $deposit->bookedTicket->pnr_number }}</span>
                        </li>

                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            @lang('Travel Date')
                            <span class="fw-bold">{{ $deposit->bookedTicket->date_of_journey }}</span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            @lang('Departure Time')
                            <span class="fw-bold">
                                {{ $deposit->bookedTicket->trip?->schedule?->start_from
                                    ? date('h:i A', strtotime($deposit->bookedTicket->trip->schedule->start_from))
                                    : '-' }}
                            </span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            @lang('Seat Number(s)')
                            <span class="fw-bold">
                                {{ formatSeatLabel($seats) ?: '-' }}
                            </span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            @lang('Passenger Name')
                            <span class="fw-bold text-end">
                                {{ $passengerNames->isNotEmpty() ? $passengerNames->implode(', ') : '-' }}
                            </span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            @lang('Contact Number')
                            <span class="fw-bold text-end">
                                {{ $passengerContacts->isNotEmpty() ? $passengerContacts->implode(', ') : '-' }}
                            </span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            @lang('Passenger Type')
                            <span class="fw-bold">{{ $passengerTypes ?: getPassengerType($deposit) }}</span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            @lang('Username')
                            @if ($deposit->user)
                                <span class="fw-bold">
                                    <a
                                        href="{{ route('admin.users.detail', $deposit->user_id) }}"><span>@</span>{{ @$deposit->user->username }}</a>
                                </span>
                            @endif
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            @lang('Method')
                            <span class="fw-bold">
                                @if ($deposit->method_code < 5000)
                                    {{ __($deposit->gateway?->name ?: 'Not selected') }}
                                @else
                                    @lang('Google Pay')
                                @endif
                            </span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            @lang('Fare Amount')
                            <span class="fw-bold">{{ showAmount($hasValidatedPassengers ? $fareSummary['fare'] : $deposit->amount) }}</span>
                        </li>
                        @if ($hasValidatedPassengers)
                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                @lang('Original Fare')
                                <span class="fw-bold">{{ showAmount($fareSummary['original_fare']) }}</span>
                            </li>
                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                @lang('Validation Discount')
                                <span class="fw-bold">{{ showAmount($fareSummary['discount_amount']) }}</span>
                            </li>
                        @endif
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            @lang('Payment Fee')
                            <span class="fw-bold text-end" style="min-width: 0; max-width: 70%;">
                                {{ showAmount($deposit->charge) }}
                                @include('partials.payment-fee-computation')
                            </span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            @lang('After Charge')
                            <span class="fw-bold">{{ showAmount($deposit->amount + $deposit->charge) }}</span>
                        </li>
                        {{-- <li class="list-group-item d-flex justify-content-between align-items-center">
                            @lang('Rate')
                            <span class="fw-bold">1 {{ __(gs('cur_text')) }}
                                = {{ showAmount($deposit->rate, currencyFormat: false) }}
                                {{ __($deposit->baseCurrency()) }}</span>
                        </li> --}}
                        @if ($deposit->userDiscount)
                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                {{ $deposit->userDiscount->description }} @lang('Discount')
                                ({{ number_format($deposit->userDiscount->percentage) }}%)
                                <span
                                    class="fw-bold">{{ showAmount($deposit->userDiscount->amount, currencyFormat: false) }}
                                    {{ __($deposit->method_currency) }}</span>
                            </li>
                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                @lang('ID Number')
                                <span class="fw-bold">{{ $deposit->userDiscount->id_number }}</span>
                            </li>
                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                @lang('Discounted Passenger Name')
                                <span class="fw-bold">{{ $deposit->userDiscount->passenger_name }}</span>
                            </li>
                        @endif
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            @lang('Total Amount')
                            <span class="fw-bold">{{ showAmount($deposit->final_amount, currencyFormat: false) }}
                                {{ __($deposit->method_currency) }}</span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            @lang('Status')
                            @php echo $deposit->statusBadge @endphp
                        </li>
                        @if ($deposit->admin_feedback)
                            <li class="list-group-item">
                                <strong>@lang('Admin Response')</strong>
                                <br>
                                <p>{{ __($deposit->admin_feedback) }}</p>
                            </li>
                        @endif
                    </ul>
                </div>
            </div>
        </div>
        @if ($details || ($deposit->status == Status::PAYMENT_PENDING && blank($deposit->pchannel)))
            <div class="col-xl-8 col-md-6 mb-30">
                <div class="card overflow-hidden box--shadow1">
                    <div class="card-body">
                        <h5 class="card-title border-bottom pb-2">@lang('Point of Sale')</h5>
                        <div class="row">
                            <div class="col-6">
                                <div class="mb-3">
                                    <label class="form-label">Amount</label>
                                    <input type="text" id="amount" class="form-control money"
                                        value="{{ number_format($deposit->final_amount, 2, '.') }}" placeholder="0.00"
                                        readonly>
                                    <small id="amountError" class="text-danger"></small>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Amount Tendered</label>
                                    <input type="text" id="cash" class="form-control money" placeholder="0.00">
                                    <small id="cashError" class="text-danger"></small>

                                    <div class="mt-2 mb-3">
                                        <button class="btn btn-sm btn-outline-secondary quickCash"
                                            data-value="100">100</button>
                                        <button class="btn btn-sm btn-outline-secondary quickCash"
                                            data-value="500">500</button>
                                        <button class="btn btn-sm btn-outline-secondary quickCash"
                                            data-value="1000">1000</button>
                                        <button class="btn btn-sm btn-outline-secondary quickCash"
                                            data-value="1500">1500</button>
                                        <button class="btn btn-sm btn-outline-secondary quickCash"
                                            data-value="2000">2000</button>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Change</label>
                                    <input type="text" id="change" class="form-control" readonly>
                                </div>
                            </div>
                            <div class="col-6">
                                <button disabled data-id="{{ $deposit->bookedTicket->id }}"
                                    class="btn btn-outline--primary w-auto" id="printBtn"><i class="fa-solid fa-print"></i>
                                    Review Payment [F9]</button>
                            </div>
                        </div>
                        @if ($details != null)
                            @foreach (json_decode($details) as $val)
                                @if ($deposit->method_code >= 1000)
                                    <div class="row mt-4">
                                        <div class="col-md-12">
                                            <h6>{{ __(@$val->name) }}</h6>
                                            @if ($val->type == 'checkbox')
                                                {{ implode(',', $val->value) }}
                                            @elseif($val->type == 'file')
                                                @if (@$val->value)
                                                    <a
                                                        href="{{ route('admin.download.attachment', encrypt(getFilePath('verify') . '/' . $val->value)) }}"><i
                                                            class="fa-regular fa-file"></i> @lang('Attachment') </a>
                                                @else
                                                    @lang('No File')
                                                @endif
                                            @else
                                                <p>{{ __(@$val->value) }}</p>
                                            @endif
                                        </div>
                                    </div>
                                @endif
                            @endforeach
                            @if ($deposit->method_code < 1000)
                                @include('admin.deposit.gateway_data', [
                                    'details' => json_decode($details),
                                ])
                            @endif
                        @endif
                        @if ($deposit->status == Status::PAYMENT_PENDING)
                            <div class="row mt-4">
                                <div class="col-md-12">
                                    @php
                                        $passenger_type = strtolower(getPassengerType($deposit));
                                    @endphp
                                    @if (str_contains($passenger_type, 'reserved') || str_contains($passenger_type, 'vip'))
                                        <button class="btn btn-outline--success btn-sm ms-1 confirmationBtn"
                                            data-action="{{ route('admin.deposit.approve', $deposit->id) }}"
                                            data-question="@lang('Are you sure to approve this transaction?')"><i class="las la-check"></i>
                                            @lang('Approve')
                                        </button>
                                    @endif

                                    <button class="btn btn-outline--danger btn-sm ms-1" data-bs-toggle="modal"
                                        data-bs-target="#rejectModal"><i class="las la-ban"></i> @lang('Reject')
                                    </button>
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        @endif
    </div>

    @if ($deposit->paynamicsAttempts->isNotEmpty())
        <h6 class="mt-4 mb-3">@lang('Paynamics Payment Attempts')</h6>
        <div class="table-responsive mb-4">
            <table class="table table--light style--two">
                <thead>
                    <tr>
                        <th>@lang('Request ID')</th>
                        <th>@lang('Provider Reference')</th>
                        <th>@lang('Amount')</th>
                        <th>@lang('Status')</th>
                        <th>@lang('Response Code')</th>
                        <th>@lang('Review')</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($deposit->paynamicsAttempts as $attempt)
                        <tr>
                            <td class="text-break">{{ $attempt->request_id }}</td>
                            <td>{{ $attempt->pay_reference ?: '-' }}</td>
                            <td>{{ $attempt->currency }} {{ number_format((float) $attempt->amount, 2) }}</td>
                            <td>{{ ucfirst($attempt->status) }}</td>
                            <td>{{ $attempt->response_code ?: '-' }}</td>
                            <td class="text-wrap">
                                {{ $attempt->review_reason ?: '-' }}
                                @if ($attempt->reconciled_at)
                                    <small class="d-block">@lang('Last checked'): {{ showDateTime($attempt->reconciled_at) }} / @lang('Admin ID'): {{ $attempt->reconciled_by_admin_id }}</small>
                                @endif
                                @include('admin.deposit.partials.reconciliation', ['reconciliationRequestId' => $attempt->request_id])
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="modal fade" id="printConfirmModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">

                <div class="modal-header">
                    <h5 class="modal-title">Confirm Payment — {{ $deposit->bookedTicket->pnr_number }}</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>

                <div class="modal-body">

                    <table class="table table-sm">
                        <tr>
                            <th>Trip / Route</th>
                            <td>{{ $deposit->bookedTicket->pickup->name }} → {{ $deposit->bookedTicket->drop->name }}</td>
                        </tr>
                        <tr>
                            <th>Departure</th>
                            <td>
                                {{ showDateTime($deposit->bookedTicket->date_of_journey, 'M d, Y') }}
                                {{ date('h:i A', strtotime($deposit->bookedTicket->trip->schedule->start_from)) }}
                            </td>
                        </tr>
                        <tr>
                            <th>Bus Type</th>
                            <td>{{ $deposit->bookedTicket->trip->fleetType->name }}</td>
                        </tr>
                        <tr>
                            <th>PNR</th>
                            <td>{{ $deposit->bookedTicket->pnr_number }}</td>
                        </tr>
                        <tr>
                            <th>Seat(s)</th>
                            <td>{{ formatSeatLabel($deposit->bookedTicket->seats ?: []) }}</td>
                        </tr>
                        <tr>
                            <th>Ticket No.(s)</th>
                            <td>
                                @if ($deposit->status == Status::PAYMENT_SUCCESS)
                                    {{ $deposit->bookedTicket->slipSeriesNumbers->pluck('id')->implode(', ') }}
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <th>Transaction ID</th>
                            <td id="m_transaction"></td>
                        </tr>
                        <tr>
                            <th>Customer Name</th>
                            <td id="m_customer"></td>
                        </tr>
                        <tr>
                            <th>Amount Due</th>
                            <td id="m_amount"></td>
                        </tr>
                        <tr>
                            <th>Amount Tendered</th>
                            <td id="m_cash"></td>
                        </tr>
                        <tr>
                            <th>Change</th>
                            <td id="m_change"></td>
                        </tr>
                        <tr>
                            <th>Payment Method</th>
                            <td id="m_method"></td>
                        </tr>
                        <tr>
                            <th>Date & Time</th>
                            <td id="m_datetime"></td>
                        </tr>
                    </table>

                </div>

                <div class="modal-footer">
                    <button class="btn btn-secondary" data-bs-dismiss="modal">
                        Cancel
                    </button>

                    <button class="btn btn-primary" id="confirmPrint">
                        Confirm & Print [Enter]
                    </button>
                </div>

            </div>
        </div>
    </div>

    {{-- REJECT MODAL --}}
    <div id="rejectModal" class="modal fade" tabindex="-1" role="dialog">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">@lang('Reject Deposit Confirmation')</h5>
                    <button type="button" class="close" data-bs-dismiss="modal" aria-label="Close">
                        <i class="las la-times"></i>
                    </button>
                </div>
                <form action="{{ route('admin.deposit.reject') }}" method="POST">
                    @csrf
                    <input type="hidden" name="id" value="{{ $deposit->id }}">
                    <div class="modal-body">
                        <p>@lang('Are you sure to') <span class="fw-bold">@lang('reject')</span> <span
                                class="fw-bold text--success">{{ showAmount($deposit->amount) }}</span> @lang('deposit of')
                            <span
                                class="fw-bold">{{ $deposit->user ? @$deposit->user->username : ' this transaciton' }}</span>?
                        </p>

                        <div class="form-group">
                            <label class="mt-2">@lang('Reason for Rejection')</label>
                            <textarea name="message" maxlength="255" class="form-control" rows="5" required>{{ old('message') }}</textarea>
                        </div>

                    </div>
                    <div class="modal-footer">
                        <button type="submit" class="btn btn--primary w-100 h-45">@lang('Submit')</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <x-confirmation-modal />
@endsection

@push('script')
    <script src="{{ asset('assets/admin/js/vendor/qz-tray.min.js') }}"></script>
    <script src="{{ asset('assets/admin/js/qz-printer.js') }}"></script>
    <script>
        $(document).ready(function() {

            const params = new URLSearchParams(window.location.search);

            const newly_approved = params.get('newly_approved');

            if (newly_approved) {
                setTimeout(() => {
                    window.open(localStorage.getItem('to_print_ticket'), '_blank');
                }, 1000);
            }

            $('#cash').focus();

            const BASE_URL = "{{ url('/') }}/";


            function printPDF(id) {

                let btn = $('#printBtn');
                let default_btn = btn.html();
                btn.html("Printing...")
                btn.prop('disabled', true);

                connectQZ()

                    .then(() => {


                        return getPrinter();
                    })

                    .then(printer => {

                        let config = qz.configs.create(printer, {
                            scaleContent: true,
                            colorType: 'color'
                        });

                        return getReservationSlip(id, config);
                    })

                    .then(() => {

                        $('#status').text('✅ Printed successfully!');
                    })

                    .catch(err => {

                        console.log('catch called');
                        return getReservationSlip(id);

                        console.error(err);

                        alert('Print Error: ' + err);
                    });
            }

            function getReservationSlip(id, config = null) {
                let fileUrl = ''; // Variable to store URL for later use

                return fetch(BASE_URL + 'api/ticket/download/reservation-slip/' + id +
                        '?admin_request=true&admin_id={{ auth('admin')->id() }}')
                    .then(res => {
                        // 1. Fetch doesn't throw errors for 400 status codes automatically.
                        // We must parse the JSON first, then check if it was successful.
                        return res.json().then(data => {
                            if (!res.ok || data.success === false) {
                                // This manually forces the code to jump straight to the .catch() block
                                throw new Error(data.message || 'Failed to generate reservation slip.');
                            }
                            return data;
                        });
                    })
                    .then(data => {
                        fileUrl = data.reservation_slip_url || data.file_url; // Capture the URL
                        console.log('data', data)
                        // Start the print process
                        return qz.print(config, [{
                            type: 'pdf',
                            format: 'file',
                            data: fileUrl,
                            options: {
                                autoRotate: true
                            }
                        }]);
                    })
                    .then(() => {
                        console.log("Print job finished. Opening file...");

                        // Open the PDF in a new tab
                        if (fileUrl) {
                            localStorage.setItem('to_print_ticket', fileUrl);
                            const params = new URLSearchParams(window.location.search);
                            params.set('newly_approved', true);
                            window.location.search = params.toString();
                        }
                    })
                    .catch(err => {
                        console.error("Print or Fetch error:", err);

                        // 2. Show the error message to the admin
                        notify('error', err.message);

                        // 3. Reset the print button so it isn't stuck on "Printing..."
                        $('#printBtn').html('<i class="fa-solid fa-print"></i> Review Payment [F9]').prop('disabled',
                            false);

                        // 4. If the error was due to expiration, reload the page after 2 seconds
                        if (err.message.includes('expired')) {
                            setTimeout(() => {
                                window.location.reload();
                            }, 2000);
                        }
                    });
            }

            function cleanMoneyInput(value) {
                return value.replace(/[^\d.,]/g, '');
            }

            function parseNumber(val) {
                if (!val) {
                    return 0;
                }
                return parseFloat(val.replace(/,/g, '')) || 0;
            }

            function formatNumber(num) {
                return num.toLocaleString('en-US', {
                    minimumFractionDigits: 2,
                    maximumFractionDigits: 2
                });
            }

            function validateForm() {

                let amount = parseNumber($('#amount').val());
                let cash = parseNumber($('#cash').val());

                let valid = true;

                $('#amountError').text('');
                $('#cashError').text('');

                $('#cash').removeClass('is-invalid');

                if (amount <= 0) {
                    $('#amountError').text('Amount must be greater than zero.');
                    valid = false;
                }

                if (cash <= 0) {
                    $('#cashError').text('Cash received must be greater than zero.');
                    valid = false;
                }

                if (cash < amount) {
                    $('#cashError').text('Cash is less than the amount due.');
                    $('#cash').addClass('is-invalid');
                    valid = false;
                }

                $('#printBtn').prop('disabled', !valid);

                return valid;
            }

            function computeChange() {

                let amount = parseNumber($('#amount').val());
                let cash = parseNumber($('#cash').val());

                let change = cash - amount;

                $('#change').val(formatNumber(change >= 0 ? change : 0));

                validateForm();
            }

            // Format numbers on blur
            // $('.money').on('blur', function() {

            //     let num = parseNumber($(this).val());
            //     $(this).val(formatNumber(num));

            //     computeChange();
            // });

            // Recompute while typing
            $('.money').on('input', function() {
                let cleaned = cleanMoneyInput($(this).val());
                $(this).val(cleaned);
                computeChange();
            });

            $('#cash').on('keypress', function(e) {

                if (e.which === 13) { // Enter key
                    e.preventDefault();

                    if ($('#printBtn').prop('disabled') === false) {
                        $('#printBtn').click();
                    }
                }

            });


            $(document).on('keydown', function(e) {
                if (!validateForm()) return;
                // F9 key
                if (e.key === 'F9') {
                    e.preventDefault();
                    $('#printBtn').click();
                }

            });

            $(document).on('click', '#printBtn', function() {

                if (!validateForm()) return;

                let amount = $('#amount').val();
                let cash = $('#cash').val();
                let change = $('#change').val();

                // Example values (replace with your blade variables)
                $('#m_transaction').text(
                    "{{ $deposit->trx ?? $deposit->bookedTicket->id }}");
                $('#m_customer').text("{{ $deposit->bookedTicket?->user?->firstname ?: 'N/A' }}");
                $('#m_amount').text(amount);
                $('#m_cash').text(cash);
                $('#m_change').text(change);
                $('#m_method').text("Cash");

                let now = new Date().toLocaleString();
                $('#m_datetime').text(now);

                let modal = new bootstrap.Modal(document.getElementById('printConfirmModal'));
                modal.show();

            });

            $('.quickCash').click(function() {

                let value = $(this).data('value');
                console.log(value)
                $('#cash').val(formatNumber(value));

                computeChange();

            });

            $('#printConfirmModal').on('keypress', function(e) {

                if (e.which === 13) {
                    e.preventDefault();
                    $('#confirmPrint').click();
                }

            });

            $('#confirmPrint').on('click', function() {
                let btn = $(this);
                let originalText = btn.html();

                // 1. Lock button and show loading state
                btn.html('<i class="las la-spinner la-spin"></i> Validating...').prop('disabled', true);

                let ticketId = "{{ $deposit->bookedTicket->id }}";
                let depositId = "{{ $deposit->id }}"; // Deposit ID for validation

                // 2. Call the validation API
                $.ajax({
                    url: BASE_URL + 'api/ticket/validate-deposit/' +
                        depositId, // Adjust URL path based on your route config
                    type: 'GET',
                    success: function(response) {
                        if (response.success) {
                            // 3. Validation Passed -> Hide Modal and Print
                            bootstrap.Modal.getInstance(document.getElementById(
                                'printConfirmModal')).hide();
                            printPDF(ticketId);

                            // Optional: Reset button text in case modal is reopened
                            btn.html(originalText).prop('disabled', false);
                        } else {
                            // 4. Validation Failed -> Show error and reload page
                            notify('error', response.message);
                            bootstrap.Modal.getInstance(document.getElementById(
                                'printConfirmModal')).hide();

                            // Reload page after 2 seconds to reflect the expired/processed status
                            setTimeout(() => {
                                window.location.reload();
                            }, 2000);
                        }
                    },
                    error: function() {
                        notify('error',
                            'Something went wrong during validation. Please try again.');
                        btn.html(originalText).prop('disabled', false);
                    }
                });
            });

        });
    </script>
@endpush
