@if ((int) $deposit->status !== \App\Constants\Status::PAYMENT_SUCCESS
    && (filled($deposit->pchannel) || strtolower((string) $deposit->gateway?->alias) === 'paynamics')
    && collect(['admin.deposit.list', 'admin.deposit.initiated', 'admin.deposit.rejected', 'admin.deposit.expired'])
        ->contains(fn ($permission) => auth('admin')->user()?->isPermitted($permission)))
    <form method="POST" action="{{ route('admin.deposit.reconcile', $deposit->id) }}" class="d-inline-block"
        onsubmit="this.querySelector('button').disabled = true;">
        @csrf
        <input type="hidden" name="request_id" value="{{ $reconciliationRequestId ?? $deposit->paynamicsAttempts->first(fn ($attempt) => in_array($attempt->status, ['uncertain', 'review', 'creating', 'paid'], true))?->request_id ?? $deposit->providerRequestId() }}">
        <button type="submit" class="btn btn-sm btn-outline--warning text-wrap" title="@lang('Check the existing payment with Paynamics without creating a new charge')">
            <i class="las la-sync-alt" aria-hidden="true"></i> @lang('Manual Reconciliation')
        </button>
    </form>
@endif
