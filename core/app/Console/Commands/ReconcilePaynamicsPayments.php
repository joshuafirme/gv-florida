<?php

namespace App\Console\Commands;

use App\Constants\Status;
use App\Models\BookedTicket;
use App\Models\Deposit;
use App\Models\Gateway;
use App\Services\OnlineBookingPaymentService;
use App\Services\Paynamics;
use App\Services\PaynamicsPaymentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class ReconcilePaynamicsPayments extends Command
{
    protected $signature = 'paynamics:reconcile {pnr?} {--recover-attempts : Recover request IDs from stored merchant payloads} {--apply : Query Paynamics and synchronize verified payments} {--limit=5}';

    protected $description = 'Check online payments, preserving their PNR and every provider request ID';

    public function handle(PaynamicsPaymentService $payments, OnlineBookingPaymentService $bookings): int
    {
        $pnr = trim((string) $this->argument('pnr'));
        if ($this->option('recover-attempts') && $pnr === '') {
            $this->error('Specify a PNR when recovering historical attempts.');

            return self::FAILURE;
        }
        $ticket = $pnr ? BookedTicket::where('pnr_number', $pnr)->where('user_id', '>', 0)
            ->where(fn ($q) => $q->whereNull('kiosk_id')->orWhere('kiosk_id', 0))->first() : null;
        if ($pnr && ! $ticket) {
            $this->error('No online booking matches this PNR.');

            return self::FAILURE;
        }
        if ($ticket && $this->option('apply')) {
            $bookings->ensureDeposit($ticket);
            if ($this->option('recover-attempts')) {
                $this->recoverAttempts($ticket->fresh()->payment_record, $pnr, $payments);
            }
        }
        $query = Deposit::with(['bookedTicket', 'paynamicsAttempts'])->whereHas('bookedTicket', fn ($q) => $q
            ->where('user_id', '>', 0)->where(fn ($source) => $source->whereNull('kiosk_id')->orWhere('kiosk_id', 0)));
        if ($ticket) {
            $query->where('booked_ticket_id', $ticket->id);
        } else {
            $query->whereIn('status', [Status::PAYMENT_INITIATE, Status::PAYMENT_PENDING, Status::PAYMENT_EXPIRED, Status::PAYMENT_REJECT])
                ->whereNotNull('pchannel')->where('created_at', '>=', now()->subDays(2));
        }
        $failures = 0;
        foreach ($query->orderBy('paynamics_checked_at')->orderBy('id')->limit(max(1, min((int) $this->option('limit'), 100)))->get() as $deposit) {
            $this->line($deposit->bookedTicket->pnr_number.' | '.$deposit->trx.' | '.$deposit->providerRequestId());
            if (! $this->option('apply')) {
                continue;
            }
            if ((int) $deposit->status === Status::PAYMENT_SUCCESS) {
                $this->info('Already paid; no additional charge or confirmation was made.');

                continue;
            }
            $deposit->paynamics_checked_at = now();
            $deposit->save();
            $ids = $deposit->paynamicsAttempts->pluck('request_id')->prepend($deposit->providerRequestId())->unique();
            foreach ($ids as $requestId) {
                try {
                    $transaction = (new Paynamics(null))->queryTransaction($requestId);
                    $payments->record($deposit, $requestId, $transaction);
                    if (data_get($transaction, 'response_code') === 'GR001') {
                        $payments->confirm($deposit, $requestId, $transaction);
                        $this->info('Verified payment synchronized with the original PNR.');
                        break;
                    }
                } catch (\Throwable $exception) {
                    report($exception);
                    $this->warn('Could not verify request '.$requestId.'; no successful payment was assumed.');
                    $failures++;
                }
            }
        }
        if (! $this->option('apply')) {
            $this->comment('Read-only preview. Add --apply to query Paynamics and synchronize confirmed payments.');
        }

        return $failures ? self::FAILURE : self::SUCCESS;
    }

    private function recoverAttempts(Deposit $deposit, string $pnr, PaynamicsPaymentService $payments): void
    {
        foreach (Storage::files('paynamics/payloads') as $path) {
            $payload = json_decode(Storage::get($path), true);
            $orders = data_get($payload, 'order_details.orders', []);
            $matches = collect($orders)->contains(fn ($order) => preg_match('/\bPNR:\s*'.preg_quote($pnr, '/').'(?:\s|$)/i', (string) ($order['itemname'] ?? '')) === 1);
            $requestId = data_get($payload, 'transaction.request_id');
            if (! $matches || ! is_string($requestId) || $requestId === '') {
                continue;
            }
            $attempt = $payments->remember($deposit, $requestId);
            if ($attempt->wasRecentlyCreated) {
                $attempt->fill([
                    'amount' => data_get($payload, 'transaction.amount', $deposit->final_amount),
                    'currency' => data_get($payload, 'transaction.currency', 'PHP'),
                    'pmethod' => data_get($payload, 'transaction.pmethod'),
                    'pchannel' => data_get($payload, 'transaction.pchannel'),
                ])->save();
                $responsePath = 'paynamics/responses/'.$requestId.'.json';
                $payments->record($deposit, $requestId, Storage::exists($responsePath) ? json_decode(Storage::get($responsePath)) : null);
            }
            if (! (int) $deposit->method_code) {
                $deposit->method_code = Gateway::where('alias', 'paynamics')->value('code') ?: 0;
                $deposit->pmethod = $attempt->pmethod;
                $deposit->pchannel = $attempt->pchannel;
                $deposit->save();
            }
            $this->info('Recovered linked request '.$requestId);
        }
    }
}
