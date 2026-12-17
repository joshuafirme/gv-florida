@if (isset($printBatch) && $printBatch['count'] > 1)
    <div class="note">
        Print Batch {{ $printBatch['number'] }} of {{ $printBatch['count'] }}
        &middot; Transactions {{ $printBatch['first'] }}-{{ $printBatch['last'] }} of {{ $printBatch['total'] }}
        &middot; Summary: Full Period
    </div>
@endif
