<?php

namespace App\Services;

use App\Constants\Status;
use App\Http\Controllers\Gateway\PaymentController;
use App\Models\AdminNotification;
use App\Models\Deposit;
use App\Models\PaynamicsPaymentAttempt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PaynamicsPaymentService
{
    public const RECONCILIATION_MESSAGE = 'Your payment may have been charged but has not been confirmed. Please contact support with your PNR for manual reconciliation. Do not pay again.';

    public static function hasUncertainResponse(mixed $transaction): bool
    {
        $code = strtoupper(trim((string) data_get($transaction, 'response_code')));
        $message = (string) data_get($transaction, 'response_message').' '.(string) data_get($transaction, 'response_advise');

        return in_array($code, ['', 'GR052'], true)
            || preg_match('/no[\s_-]*proc(?:essor)?[\s_-]*response/i', $message) === 1;
    }

    public function remember(Deposit $deposit, ?string $requestId = null): PaynamicsPaymentAttempt
    {
        $requestId ??= $deposit->providerRequestId();
        $attempt = PaynamicsPaymentAttempt::firstOrCreate(['request_id' => $requestId], [
            'deposit_id' => $deposit->id,
            'amount' => (float) $deposit->final_amount,
            'currency' => $deposit->method_currency ?: 'PHP',
            'pmethod' => $deposit->pmethod,
            'pchannel' => $deposit->pchannel,
        ]);
        if ((int) $attempt->deposit_id !== (int) $deposit->id) {
            throw new RuntimeException('This payment request is already linked to another booking.');
        }

        return $attempt;
    }

    public function begin(Deposit $deposit, bool $newRequest = false): PaynamicsPaymentAttempt
    {
        return DB::transaction(function () use ($deposit, $newRequest) {
            $locked = Deposit::whereKey($deposit->id)->lockForUpdate()->firstOrFail();
            if (! in_array((int) $locked->status, [Status::PAYMENT_INITIATE, Status::PAYMENT_PENDING], true)) {
                throw new RuntimeException('This payment is already completed or its payment window has expired.');
            }
            if (app(PendingPaymentExpirationService::class)->isDue($locked)) {
                throw new RuntimeException('The payment window has expired. Please make a new booking.');
            }
            $current = $this->remember($locked);
            if ($locked->requiresPaynamicsReconciliation()) {
                throw new RuntimeException(self::RECONCILIATION_MESSAGE);
            }
            if ($newRequest) {
                $locked->paynamics_request_id = generateReqID();
                $locked->save();
                $current = $this->remember($locked);
            }
            $current->status = 'creating';
            $current->save();
            $deposit->refresh();

            return $current;
        });
    }

    public function record(Deposit $deposit, string $requestId, mixed $transaction): void
    {
        $attempt = $this->remember($deposit, $requestId);
        DB::transaction(function () use ($attempt, $transaction) {
            $attempt = PaynamicsPaymentAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            $code = strtoupper(trim((string) data_get($transaction, 'response_code')));
            // Duplicate responses must not erase a usable QR/payment URL or a confirmed payment.
            if ($attempt->status === 'paid' || ($code === 'GR011' && $attempt->response)) {
                return;
            }
            $status = match ($code) {
                'GR001' => 'paid',
                'GR033' => 'pending',
                '', 'GR011' => 'uncertain',
                default => 'failed',
            };
            if (self::hasUncertainResponse($transaction)
                || ($attempt->status === 'uncertain' && $attempt->review_reason && $code !== 'GR001')) {
                $status = 'uncertain';
            } elseif ($attempt->status === 'review' && $code !== 'GR001') {
                $status = 'review';
            }
            $reviewReason = $attempt->review_reason;
            if ($status === 'uncertain' && ! $reviewReason) {
                $reviewReason = self::RECONCILIATION_MESSAGE.' Provider response: '.($code ?: 'Not received')
                    .' '.trim((string) data_get($transaction, 'response_message'));
            }
            $attempt->fill([
                'status' => $status,
                'response_code' => $code ?: null,
                'pay_reference' => data_get($transaction, 'pay_reference') ?: $attempt->pay_reference,
                'response' => $transaction ? (array) $transaction : null,
                'review_reason' => $status === 'paid' ? null : $reviewReason,
            ])->save();
        });
        if ($attempt->fresh()->status === 'uncertain') {
            DB::transaction(function () use ($deposit, $requestId) {
                $locked = Deposit::whereKey($deposit->id)->lockForUpdate()->firstOrFail();
                if ($locked->providerRequestId() === $requestId && (int) $locked->status === Status::PAYMENT_PENDING) {
                    $locked->status = Status::PAYMENT_INITIATE;
                    $locked->save();
                }
            });
        }
    }

    public function resolve(array $requestIds, ?string $payReference = null): ?Deposit
    {
        $requestIds = array_values(array_filter(array_unique(array_map('trim', $requestIds))));
        if (! $requestIds && ! $payReference) {
            return null;
        }

        // Attempt identifiers take precedence over a mutable session or provider reference.
        if ($requestIds) {
            // Separate indexed lookups avoid an OR/EXISTS scan of every deposit.
            $depositIds = Deposit::whereIn('trx', $requestIds)->limit(2)->pluck('id')
                ->merge(Deposit::whereIn('paynamics_request_id', $requestIds)->limit(2)->pluck('id'))
                ->merge(PaynamicsPaymentAttempt::whereIn('request_id', $requestIds)->distinct()->limit(2)->pluck('deposit_id'))
                ->unique()->values();
            if ($depositIds->count() > 1) {
                throw new RuntimeException('The payment identifiers refer to different bookings. Staff verification is required.');
            }
            if ($depositIds->isNotEmpty()) {
                return Deposit::find($depositIds->first());
            }
        }

        if ($payReference) {
            $attempt = PaynamicsPaymentAttempt::where('pay_reference', $payReference)->first();

            return $attempt?->deposit ?: Deposit::where('pay_reference', $payReference)->first();
        }

        return null;
    }

    public function confirm(Deposit $deposit, string $requestId, mixed $transaction): bool
    {
        if (strtoupper(trim((string) data_get($transaction, 'response_code'))) !== 'GR001'
            || self::hasUncertainResponse($transaction)) {
            return false;
        }
        $attempt = $this->remember($deposit, $requestId);
        $amount = data_get($transaction, 'amount');
        $currency = data_get($transaction, 'currency');
        if (($amount !== null && (! is_numeric($amount) || abs((float) $amount - (float) $attempt->amount) > .005))
            || ($currency && strcasecmp($currency, $attempt->currency) !== 0)
            || abs((float) $attempt->amount - (float) $deposit->final_amount) > .005) {
            $attempt->fill([
                'status' => 'review', 'response_code' => 'GR001',
                'review_reason' => 'Confirmed payment amount or currency differs from the booking.',
            ])->save();
            throw new RuntimeException('The confirmed payment amount or currency does not match this booking. Staff verification is required.');
        }

        $this->record($deposit, $requestId, $transaction);
        // Persist the winning request and payment status under the same row lock.
        $updated = PaymentController::userDataUpdate($deposit->fresh(), allowLateProviderPayment: true, providerPayment: [
            'paynamics_request_id' => $requestId,
            'pay_reference' => data_get($transaction, 'pay_reference') ?: $deposit->pay_reference,
            'pchannel' => data_get($transaction, 'pchannel') ?: $attempt->pchannel ?: $deposit->pchannel,
            'pmethod' => $attempt->pmethod ?: $deposit->pmethod,
        ]);
        $deposit->refresh();
        if ($updated) {
            app(PaynamicsPaymentBroadcaster::class)->paymentUpdated($deposit->trx, [
                'state' => 'success',
                'is_paid' => true,
                'transaction_id' => $deposit->trx,
                'payment_method' => $deposit->pchannel ?: 'Paynamics',
                'amount' => (float) $deposit->final_amount,
                'amount_display' => number_format((float) $deposit->final_amount, 2),
                'updated_at' => $deposit->updated_at?->toIso8601String(),
                'details' => [
                    'state' => 'success',
                    'request_id' => $deposit->providerRequestId(),
                    'response_code' => 'GR001',
                    'pay_reference' => $deposit->pay_reference,
                    'payment_channel' => $deposit->pchannel ?: 'Paynamics',
                    'timestamp' => $deposit->updated_at?->format('M j, Y g:i:s A'),
                    'message' => $deposit->booking_review_reason ?: 'Payment successfully confirmed.',
                ],
            ]);
        }
        if (! $updated && (int) $deposit->status === Status::PAYMENT_SUCCESS && $deposit->providerRequestId() !== $requestId) {
            DB::transaction(function () use ($attempt, $deposit, $requestId) {
                $attempt = PaynamicsPaymentAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
                if (! $attempt->review_reason) {
                    $attempt->review_reason = 'Additional successful payment for an already paid booking. Verify and refund any duplicate collection.';
                    $attempt->save();
                    $notification = new AdminNotification;
                    $notification->forceFill([
                        'user_id' => $deposit->user_id,
                        'title' => 'Duplicate payment requires review: '.$requestId,
                        'click_url' => route('admin.deposit.details', $deposit->id),
                    ])->save();
                }
            });
        }

        return $updated;
    }
}
