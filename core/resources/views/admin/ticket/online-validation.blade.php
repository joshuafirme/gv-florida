@extends('admin.layouts.app')

@section('panel')
    <div class="online-validation-toolbar">
        <div class="online-validation-tabs" role="tablist" aria-label="Ticket validation status">
            @foreach (['all' => 'All', 'to_validate' => 'To Validate', 'validated' => 'Validated'] as $key => $label)
                <a href="{{ route('admin.online.ticket.validation.index', array_filter([
                    'status' => $key,
                    'search' => $search,
                    'travel_date' => $travelDate,
                    'departure_time' => $departureTime,
                    'sort' => $sort,
                ])) }}"
                    class="online-validation-tab {{ $status === $key ? 'is-active' : '' }}">
                    {{ $label }} <span>{{ $counts[$key] }}</span>
                </a>
            @endforeach
        </div>
        <form action="{{ route('admin.online.ticket.validation.index') }}" method="GET" class="online-validation-filters">
            <input type="hidden" name="status" value="{{ $status }}">
            <div class="online-validation-search">
                <label for="validationSearch">@lang('Search')</label>
                <div class="online-validation-input">
                    <i class="las la-search"></i>
                    <input id="validationSearch" type="search" name="search" value="{{ $search }}"
                        placeholder="Search PNR, passenger, ref. or request no.">
                </div>
            </div>
            <div class="online-validation-filter-field">
                <label for="validationTravelDate">@lang('Travel Date')</label>
                <input id="validationTravelDate" class="form-control" type="date" name="travel_date"
                    value="{{ $travelDate }}">
            </div>
            <div class="online-validation-filter-field">
                <label for="validationDepartureTime">@lang('Departure Time')</label>
                <input id="validationDepartureTime" class="form-control" type="time" name="departure_time"
                    value="{{ $departureTime }}">
            </div>
            <div class="online-validation-filter-field">
                <label for="validationSort">@lang('Travel Date / Time Order')</label>
                <select id="validationSort" class="form-control" name="sort">
                    <option value="asc" @selected($sort === 'asc')>@lang('Earliest to Latest')</option>
                    <option value="desc" @selected($sort === 'desc')>@lang('Latest to Earliest')</option>
                </select>
            </div>
            <div class="online-validation-filter-actions">
                <button class="btn btn--primary" type="submit">
                    <i class="las la-filter"></i> @lang('Apply')
                </button>
                <a class="btn btn-light" href="{{ route('admin.online.ticket.validation.index', ['status' => $status]) }}">
                    <i class="las la-times"></i> @lang('Clear')
                </a>
            </div>
        </form>
    </div>

    <div class="card online-validation-card">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table--light style--two online-validation-table">
                    <thead>
                        <tr>
                            <th>Source</th>
                            <th>PNR</th>
                            <th>Reference No.</th>
                            <th>Journey</th>
                            <th>Trip</th>
                            <th>Seat</th>
                            <th>Fare</th>
                            <th>Passenger</th>
                            <th>Payment</th>
                            <th>Validated</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($tickets as $ticket)
                            <tr>
                                <td data-label="Source"><strong>Online</strong><span class="validation-meta">{{ $ticket['request_no'] }}</span></td>
                                <td data-label="PNR"><strong class="text--primary">{{ $ticket['pnr'] }}</strong></td>
                                <td data-label="Reference No."><strong>{{ $ticket['reference_no'] }}</strong></td>
                                <td data-label="Journey"><strong>{{ $ticket['journey_date'] }}</strong><span class="validation-meta">{{ $ticket['departure_time'] }}</span></td>
                                <td data-label="Trip"><strong>{{ $ticket['trip_class'] }}</strong><span class="validation-meta">{{ $ticket['trip_route'] }}</span></td>
                                <td data-label="Seat"><strong>{{ $ticket['seat'] }}</strong></td>
                                <td data-label="Fare" class="text-end">
                                    @if ($ticket['discount_amount'] > 0)
                                        <span class="validation-fare-line"><span>Original</span><del>{{ showAmount($ticket['original_fare']) }}</del></span>
                                        <span class="validation-fare-line validation-discount"><span>{{ $ticket['discount_name'] }} ({{ (float) $ticket['discount_percentage'] }}%)</span><strong>-{{ showAmount($ticket['discount_amount']) }}</strong></span>
                                        <span class="validation-fare-line validation-final-fare"><span>Final</span><strong>{{ showAmount($ticket['net_fare']) }}</strong></span>
                                    @else
                                        <strong>{{ showAmount($ticket['original_fare']) }}</strong>
                                    @endif
                                </td>
                                <td data-label="Passenger">
                                    <strong>{{ $ticket['passenger_name'] }}</strong>
                                    <span class="validation-meta">
                                        {{ $ticket['passenger_type'] }}{{ $ticket['passenger_id'] ? ' - ID ' . $ticket['passenger_id'] : '' }}
                                    </span>
                                    @if ($ticket['passenger_phone'])
                                        <span class="validation-meta">
                                            <i class="las la-phone"></i> {{ $ticket['passenger_phone'] }}
                                        </span>
                                    @endif
                                </td>
                                <td data-label="Payment">{{ $ticket['payment_method'] }}</td>
                                <td data-label="Validated">
                                    <strong>{{ $ticket['validated_by'] ?: '-' }}</strong>
                                    @if ($ticket['validated_at'])<span class="validation-meta">{{ $ticket['validated_at'] }}</span>@endif
                                </td>
                                <td data-label="Status"><span class="validation-status {{ $ticket['validated'] ? 'is-validated' : 'is-pending' }}">{{ $ticket['validated'] ? 'Validated' : 'To Validate' }}</span></td>
                                <td data-label="Action">
                                    <div class="validation-actions">
                                        <button type="button" class="btn btn-sm btn-outline--primary validation-details-btn"
                                            data-url="{{ $ticket['details_url'] }}" title="View and validate ticket">
                                            <i class="las {{ $ticket['validated'] ? 'la-eye' : 'la-check-circle' }}"></i>
                                            {{ $ticket['validated'] ? 'Details' : 'Validate' }}
                                        </button>
                                        <a href="{{ $ticket['rebook_url'] }}" class="btn btn-sm btn-outline--primary"
                                            title="Rebook Ticket" aria-label="Rebook Ticket" data-bs-toggle="tooltip"
                                            data-bs-placement="bottom"><i class="fa-solid fa-calendar-day"></i></a>
                                        <a href="{{ $ticket['transfer_url'] }}" class="btn btn-sm btn-outline--primary" title="Transfer ticket" data-bs-toggle="tooltip" data-bs-placement="bottom"><i class="las la-exchange-alt"></i></a>
                                        <a href="{{ $ticket['refund_url'] }}" class="btn btn-sm btn-outline--warning" title="Refund ticket"><i class="las la-undo-alt"></i></a>
                                        <a href="{{ $ticket['cancel_url'] }}" class="btn btn-sm btn-outline--danger" title="Cancel ticket"><i class="las la-ban"></i></a>
                                        <button type="button" class="btn btn-sm btn-outline--primary notify-passenger-btn"
                                            data-notify-url="{{ $ticket['notify_url'] }}" data-pnr="{{ $ticket['pnr'] }}"
                                            title="Notify Passenger">
                                            <i class="las la-bell"></i>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="12" class="text-center text-muted py-5">No paid online tickets match the selected filter.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        @if ($tickets->hasPages())
            <div class="card-footer py-4">{{ paginateLinks($tickets) }}</div>
        @endif
    </div>

    @include('admin.ticket.partials.notify-passenger-modal')

    <div class="modal fade" id="onlineValidationModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered validation-dialog">
            <div class="modal-content validation-modal-content">
                <div class="modal-header">
                    <div><h5 class="modal-title" id="validationModalTitle">Ticket</h5><span class="validation-modal-badge" id="validationModalBadge">To Validate</span></div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div id="validationLoading" class="text-center py-5"><div class="spinner-border text-primary"></div></div>
                    <div id="validationDetails" class="d-none"></div>
                </div>
                <div class="modal-footer validation-modal-footer">
                    <a href="#" target="_blank" rel="noopener" class="validation-print-link d-none" id="validationPrint"><i class="las la-eye"></i> View / Print</a>
                    <div class="ms-auto d-flex gap-2">
                        <button type="button" class="btn btn--warning d-none" id="openDiscountBtn"><i class="las la-percentage"></i> Apply Discount</button>
                        <button type="button" class="btn btn--success d-none" id="validateTicketBtn"><i class="las la-check-circle"></i> Validate Ticket</button>
                        <button type="button" class="btn btn-light d-none" data-bs-dismiss="modal" id="validationDoneBtn">Done</button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="discountOverrideModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered validation-dialog">
            <form class="modal-content validation-modal-content" id="discountOverrideForm">
                <div class="modal-header"><h5 class="modal-title">Apply Discount Override</h5><button type="button" class="btn-close" id="discountCloseBtn" aria-label="Close"></button></div>
                <div class="modal-body">
                    <div class="alert alert-danger d-none" id="discountError" role="alert" aria-live="assertive"></div>
                    <p class="validation-help" id="discountPassenger"></p>
                    <label class="validation-label">Discount Type</label>
                    <div class="discount-options" id="discountOptions"></div>
                    <div class="mb-3">
                        <label class="validation-label" for="discountPassengerName">Discounted Person's Name</label>
                        <input type="text" class="form-control" id="discountPassengerName" name="passenger_name" placeholder="Enter discounted passenger's full name" autocomplete="off" required>
                    </div>
                    <div class="mb-3">
                        <label class="validation-label" for="discountPassengerId">ID Number</label>
                        <input type="text" class="form-control" id="discountPassengerId" name="passenger_id" placeholder="Enter passenger ID number" required>
                    </div>
                    <div class="discount-computation">
                        <div><span>Original fare (collected online)</span><strong id="discountOriginalFare">-</strong></div>
                        <div><span id="discountFareLabel">Discounted fare</span><strong id="discountedFare">-</strong></div>
                        <div class="discount-credit"><span>Override credit</span><strong id="discountCredit">-</strong></div>
                    </div>
                    <div class="mb-3">
                        <label class="validation-label" for="discountReason">Reason</label>
                        <textarea class="form-control" id="discountReason" name="reason" rows="2" placeholder="Reason for applying the discount"></textarea>
                    </div>
                    <div class="mb-3">
                        <label class="validation-label" for="discountApprovalRemarks">Approval Remarks <span class="text-muted">(optional)</span></label>
                        <input type="text" class="form-control" id="discountApprovalRemarks" name="approval_remarks" placeholder="Optional approval remarks">
                    </div>
                    <div>
                        <label class="validation-label" for="discountAuthorizationCode"><i class="las la-key text--primary"></i> Authorization Code</label>
                        <input type="password" class="form-control" id="discountAuthorizationCode" name="authorization_code" placeholder="Authorized personnel code" autocomplete="new-password" aria-describedby="discountError" required>
                    </div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" id="discountBackBtn"><i class="las la-arrow-left"></i> Continue without discount</button><button type="submit" class="btn btn--primary" id="applyDiscountBtn">Apply Discount</button></div>
            </form>
        </div>
    </div>
@endsection

@push('style')
<style>
    .online-validation-toolbar{align-items:center;display:flex;gap:14px;justify-content:space-between;margin-bottom:14px}.online-validation-tabs{background:#f1f2f5;border:1px solid #dfe2e7;border-radius:7px;display:flex;padding:3px}.online-validation-tab{border-radius:5px;color:#4d5561;font-size:12px;font-weight:600;padding:8px 12px}.online-validation-tab span{background:#e2e5e9;border-radius:999px;font-size:10px;margin-left:3px;padding:2px 6px}.online-validation-tab.is-active{background:var(--primary-color,#df2a82);color:#fff!important}.online-validation-tab.is-active span{background:rgba(255,255,255,.22);color:#fff}.online-validation-search{max-width:360px;position:relative;width:100%}.online-validation-search i{color:#8b929c;font-size:18px;left:12px;position:absolute;top:12px}.online-validation-search input{background:#f7f8fa;border:1px solid #d4d8df;border-radius:7px;height:42px;padding:0 12px 0 38px;width:100%}.online-validation-table{min-width:1580px}.online-validation-table th{white-space:nowrap}.online-validation-table td{font-size:12px;vertical-align:top}.validation-meta{color:#7d8490;display:block;font-size:10px;margin-top:2px}.validation-discount{color:#c56b00}.validation-status{border:1px solid;border-radius:999px;display:inline-flex;font-size:10px;font-weight:700;padding:4px 9px;white-space:nowrap}.validation-status.is-validated{background:#eaf8f0;border-color:#b5e3c7;color:#168044}.validation-status.is-pending{background:#eaf7fc;border-color:#afe0ef;color:#19738d}.validation-actions{display:flex;gap:5px}.validation-dialog{max-width:610px}.validation-modal-content{border:0;border-radius:10px;box-shadow:0 24px 65px rgba(0,0,0,.3);overflow:hidden}.validation-modal-content .modal-header{align-items:flex-start;border-color:#e7e9ed;padding:18px 20px}.validation-modal-content .modal-title{font-size:17px;font-weight:700;margin-bottom:7px}.validation-modal-content .modal-body{max-height:68vh;overflow-y:auto;padding:16px 20px}.validation-modal-badge{background:#eaf7fc;border:1px solid #afe0ef;border-radius:999px;color:#19738d;font-size:10px;font-weight:700;padding:4px 9px}.validation-modal-badge.is-validated{background:#eaf8f0;border-color:#b5e3c7;color:#168044}.validation-detail-group{border:1px solid #e1e4e9;border-radius:8px;overflow:hidden}.validation-detail-row{align-items:flex-start;border-bottom:1px solid #e9ebef;display:flex;gap:18px;justify-content:space-between;padding:10px 12px}.validation-detail-row:last-child{border-bottom:0}.validation-detail-row span{color:#747d8b;font-size:11px}.validation-detail-row strong{color:#222c3a;font-size:12px;max-width:68%;text-align:right}.validation-detail-row .negative{color:#c16900}.validation-modal-footer{align-items:center}.validation-print-link{color:#525b68;font-size:12px}.validation-help{color:#687180;font-size:12px}.validation-label{color:#4b5360;display:block;font-size:12px;font-weight:600;margin-bottom:6px}.discount-options{display:flex;flex-wrap:wrap;gap:7px;margin-bottom:16px}.discount-option{background:#fff;border:1px solid #d5d9df;border-radius:999px;color:#4d5561;font-size:11px;padding:7px 12px}.discount-option.is-active{background:#fff5fa;border-color:var(--primary-color,#df2a82);color:var(--primary-color,#df2a82);font-weight:700}.discount-computation{background:#f7f8fa;border:1px solid #e1e4e9;border-radius:8px;margin-bottom:16px;padding:10px 12px}.discount-computation div{display:flex;font-size:12px;justify-content:space-between;padding:5px 0}.discount-computation .discount-credit{border-top:1px solid #e1e4e9;color:#bd6500;margin-top:4px;padding-top:9px}@media(max-width:767px){.online-validation-toolbar{align-items:stretch;flex-direction:column}.online-validation-search{max-width:none}.online-validation-tabs{overflow-x:auto}.validation-modal-footer{align-items:stretch;flex-direction:column}.validation-modal-footer .ms-auto{margin-left:0!important;width:100%}.validation-modal-footer .btn{flex:1}}
</style>
<style>
    .validation-fare-line{display:flex;font-size:10px;gap:10px;justify-content:space-between;white-space:nowrap}
    .validation-final-fare{border-top:1px solid #e5e7eb;margin-top:3px;padding-top:3px}
    .online-validation-toolbar{align-items:flex-end;flex-wrap:wrap}
    .online-validation-filters{align-items:end;display:grid;flex:1 1 900px;gap:10px;grid-template-columns:minmax(180px,1.5fr) minmax(125px,.7fr) minmax(125px,.7fr) minmax(190px,1fr) auto;justify-content:end;min-width:0}
    .online-validation-filter-field{min-width:0}
    .online-validation-filter-field label,.online-validation-search>label{color:#606875;display:block;font-size:11px;font-weight:600;margin-bottom:5px}
    .online-validation-input{position:relative}
    .online-validation-search{max-width:none}
    .online-validation-search .online-validation-input i{left:12px;top:12px}
    .online-validation-filter-field .form-control,.online-validation-search input{background:#fff;border:1px solid #d4d8df;border-radius:7px;height:42px}
    .online-validation-filter-actions{display:flex;gap:7px}
    .online-validation-filter-actions .btn{align-items:center;display:inline-flex;height:42px;justify-content:center;white-space:nowrap}
    @media(max-width:1199px){.online-validation-toolbar{align-items:stretch;flex-direction:column}.online-validation-filters{flex:auto;grid-template-columns:repeat(2,minmax(0,1fr));width:100%}.online-validation-search,.online-validation-filter-actions{grid-column:1/-1}}
    @media(max-width:767px){.online-validation-filters{grid-template-columns:1fr 1fr}.online-validation-search{grid-column:1/-1}.online-validation-filter-actions{grid-column:1/-1}.online-validation-filter-actions .btn{flex:1}}
    @media(max-width:575px){.online-validation-filters{grid-template-columns:1fr}.online-validation-search,.online-validation-filter-actions{grid-column:auto}}
</style>
@endpush

@push('script')
<script>
(function($){
    const detailsElement=document.getElementById('onlineValidationModal');
    const discountElement=document.getElementById('discountOverrideModal');
    const detailsModal=new bootstrap.Modal(detailsElement);
    const discountModal=new bootstrap.Modal(discountElement,{backdrop:'static',keyboard:false});
    const money=new Intl.NumberFormat('en-PH',{style:'currency',currency:'PHP'});
    let current=null;
    let selectedDiscount=null;
    let discountDecisionPending=false;
    let discountInFlight=false;
    let validationInFlight=false;
    let modalTransition=false;
    let detailsRequest=0;
    const escape=value=>$('<div>').text(value??'-').html();
    const row=(label,value,className='')=>`<div class="validation-detail-row"><span>${escape(label)}</span><strong class="${className}">${escape(value)}</strong></div>`;
    function errorMessage(xhr){return xhr.responseJSON?.errors?Object.values(xhr.responseJSON.errors).flat()[0]:(xhr.responseJSON?.message||'Unable to complete the request.');}
    function syncActions(){
        const busy=discountInFlight||validationInFlight||modalTransition;
        $('#validateTicketBtn').prop('disabled',!current||current.validated||discountDecisionPending||busy);
        $('#openDiscountBtn').prop('disabled',!current||current.validated||busy);
    }
    function switchModal(fromElement,fromModal,toElement,toModal){
        modalTransition=true;
        syncActions();
        fromElement.addEventListener('hidden.bs.modal',function(){
            toElement.addEventListener('shown.bs.modal',function(){
                modalTransition=false;
                syncActions();
                if(toElement===discountElement)$('#discountPassengerName').trigger('focus');
            },{once:true});
            toModal.show();
        },{once:true});
        fromModal.hide();
    }
    function showDiscountError(message,authorizationError=false){
        $('#discountError').text(message).removeClass('d-none');
        $('#discountAuthorizationCode').toggleClass('is-invalid',authorizationError).attr('aria-invalid',String(authorizationError));
        if(authorizationError)$('#discountAuthorizationCode').val('');
        notify('error',message);
    }
    function render(ticket){
        current=ticket;
        $('#validationModalTitle').text(`Ticket - ${ticket.pnr}`);
        $('#validationModalBadge').text(ticket.validated?'Validated':'Paid - To Validate').toggleClass('is-validated',ticket.validated);
        const details=[
            row('Reference No.',ticket.reference_no),row('Payment Request No.',ticket.request_no),row('PNR',ticket.pnr),
            row('Passenger',ticket.passenger_name),row('Passenger Type',ticket.passenger_type+(ticket.passenger_id?` - ID ${ticket.passenger_id}`:'')),
            row('Email Address',ticket.passenger_email||'-'),row('Phone Number',ticket.passenger_phone||'-'),
            row('Trip',`${ticket.trip_class} - ${ticket.trip_route}`),row('Journey',`${ticket.journey_date} - ${ticket.departure_time}`),
            row('Seat No.',ticket.seat),row('Drop-Off',`${ticket.drop_off}${ticket.km_post?` - KM ${ticket.km_post}`:''}`),
            row('Fare Paid Online',money.format(ticket.original_fare)),
        ];
        if(ticket.discount_amount>0){details.push(row('Discount Override',`-${money.format(ticket.discount_amount)} (${ticket.discount_name})`,'negative'),row('Net After Override',money.format(ticket.net_fare)),row('Authorized By',ticket.discount_authorized_by||'-'),row('Authorization Date & Time',ticket.discount_authorized_at||'-'),row('Approval Remarks',ticket.approval_remarks||'-'));}
        details.push(row('Payment',`${ticket.payment_method} - ${ticket.payment_status}`),row('Validation',ticket.validated?`Validated by ${ticket.validated_by} - ${ticket.validated_at}`:'Not yet validated'));
        $('#validationDetails').html(`<div class="validation-detail-group">${details.join('')}</div>`).removeClass('d-none');
        $('#validationLoading').addClass('d-none');
        $('#validationPrint').attr('href',ticket.print_url).toggleClass('d-none',!ticket.validated);
        $('#openDiscountBtn').toggleClass('d-none',ticket.validated||ticket.discount_amount>0);
        $('#validateTicketBtn').toggleClass('d-none',ticket.validated).data('url',ticket.validate_url);
        $('#validationDoneBtn').toggleClass('d-none',!ticket.validated);
        syncActions();
    }
    function load(url){
        if(discountDecisionPending||discountInFlight||validationInFlight||modalTransition)return;
        const requestId=++detailsRequest;
        current=null;
        $('#validationLoading').removeClass('d-none');$('#validationDetails').addClass('d-none').empty();
        $('#openDiscountBtn,#validateTicketBtn,#validationDoneBtn,#validationPrint').addClass('d-none');
        if(!detailsElement.classList.contains('show')){
            modalTransition=true;
            detailsElement.addEventListener('shown.bs.modal',function(){modalTransition=false;syncActions();},{once:true});
        }
        detailsModal.show();
        $.getJSON(url).done(ticket=>{if(requestId===detailsRequest)render(ticket);}).fail(xhr=>{if(requestId!==detailsRequest)return;notify('error',errorMessage(xhr));detailsModal.hide();});
    }
    $(document).on('click','.validation-details-btn',function(){load($(this).data('url'));});
    $('#openDiscountBtn').on('click',function(){
        if(!current||current.validated||discountInFlight||validationInFlight||modalTransition)return;
        discountDecisionPending=true;
        selectedDiscount=null;$('#discountPassenger').text(`${current.passenger_name} - PNR ${current.pnr} - Ref. ${current.reference_no}`);
        $('#discountPassengerName').val(current.booking_passenger_name||'');$('#discountPassengerId,#discountReason,#discountApprovalRemarks,#discountAuthorizationCode').val('');$('#discountAuthorizationCode').removeClass('is-invalid').attr('aria-invalid','false');$('#discountError').empty().addClass('d-none');
        $('#discountOriginalFare').text(money.format(current.original_fare));$('#discountedFare,#discountCredit').text('-');
        $('#discountOptions').html((current.discounts||[]).map(d=>`<button type="button" class="discount-option" data-id="${d.id}" data-name="${escape(d.name)}" data-percentage="${d.percentage}">${escape(d.name)} - ${Number(d.percentage)}%</button>`).join(''));
        switchModal(detailsElement,detailsModal,discountElement,discountModal);
    });
    $(document).on('click','.discount-option',function(){
        if(discountInFlight||modalTransition)return;
        $('.discount-option').removeClass('is-active');$(this).addClass('is-active');selectedDiscount={id:$(this).data('id'),name:$(this).data('name'),percentage:Number($(this).data('percentage'))};
        const netFare=Math.round((current.original_fare*(1-(selectedDiscount.percentage/100)))/5)*5;const amount=Math.max(current.original_fare-netFare,0);$('#discountFareLabel').text(`Discounted fare (${selectedDiscount.name})`);$('#discountedFare').text(money.format(netFare));$('#discountCredit').text(`-${money.format(amount)}`);
    });
    $('#discountBackBtn,#discountCloseBtn').on('click',function(){
        if(discountInFlight||modalTransition)return;
        if(!window.confirm(@json(__('Continue without applying the discount?'))))return;
        discountDecisionPending=false;
        switchModal(discountElement,discountModal,detailsElement,detailsModal);
    });
    discountElement.addEventListener('hide.bs.modal',function(event){
        if(discountInFlight||discountDecisionPending)event.preventDefault();
    });
    $('#discountOverrideModal').on('hidden.bs.modal',function(){$('#discountAuthorizationCode').val('').attr('type','password');});
    $('#discountOverrideForm').on('submit',function(event){
        event.preventDefault();
        if(!current||current.validated||!discountDecisionPending||discountInFlight||modalTransition)return;
        if(!selectedDiscount){showDiscountError('Select a discount type.');return;}
        const ticket=current;
        const data={_token:'{{ csrf_token() }}',discount_id:selectedDiscount.id,passenger_name:$('#discountPassengerName').val(),passenger_id:$('#discountPassengerId').val(),reason:$('#discountReason').val(),approval_remarks:$('#discountApprovalRemarks').val(),authorization_code:$('#discountAuthorizationCode').val()};
        discountInFlight=true;
        $('#discountOverrideForm :input').prop('disabled',true);
        $('#discountError').empty().addClass('d-none');
        syncActions();
        $.ajax({url:ticket.discount_url,method:'POST',dataType:'json',headers:{Accept:'application/json'},data})
            .done(result=>{
                if(current!==ticket)return;
                if(!result?.ticket||String(result.ticket.slip_id)!==String(ticket.slip_id)||!result.ticket.discount_authorized_at){
                    showDiscountError('The discount could not be confirmed. Please try again.');
                    return;
                }
                discountInFlight=false;
                discountDecisionPending=false;
                notify('success',result.message);
                render(result.ticket);
                switchModal(discountElement,discountModal,detailsElement,detailsModal);
            })
            .fail(xhr=>{
                if(current!==ticket)return;
                showDiscountError(errorMessage(xhr),Boolean(xhr.responseJSON?.errors?.authorization_code));
            })
            .always(()=>{
                discountInFlight=false;
                $('#discountOverrideForm :input').prop('disabled',false);
                syncActions();
                if(discountDecisionPending&&!modalTransition)$('#discountAuthorizationCode').trigger('focus');
            });
    });
    $('#validateTicketBtn').on('click',function(){
        if(!current||current.validated||discountDecisionPending||discountInFlight||validationInFlight||modalTransition)return;
        if(!window.confirm(@json(__('Are you sure you want to validate this ticket?')))){return;}
        validationInFlight=true;
        syncActions();
        $.ajax({url:current.validate_url,method:'POST',dataType:'json',headers:{Accept:'application/json'},data:{_token:'{{ csrf_token() }}'}})
            .done(result=>{
                if(!result||typeof result.print_url!=='string'||!result.print_url){
                    notify('error','Ticket validation could not be confirmed. Please check its status before trying again.');
                    validationInFlight=false;syncActions();return;
                }
                notify('success',result.message);window.open(result.print_url,'_blank','noopener');setTimeout(()=>window.location.reload(),500);
            })
            .fail(xhr=>{notify('error',errorMessage(xhr));validationInFlight=false;syncActions();});
    });
})(jQuery);
</script>
@endpush
