@if ($feeComputation = $deposit?->paymentFeeComputation())
    <small style="display: block; font-size: 0.85em; line-height: 1.4; overflow-wrap: anywhere;">{{ $feeComputation }}</small>
@endif
