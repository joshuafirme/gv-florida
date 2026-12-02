<?php

use App\Constants\Status;
use App\Services\Paynamics;
use App\Services\PaynamicsPaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('booked_tickets')
            ->where('user_id', '>', 0)
            ->where(fn ($query) => $query->whereNull('kiosk_id')->orWhere('kiosk_id', 0))
            ->where(fn ($query) => $query->whereNull('payment_source_deposit_id')->orWhere('payment_source_deposit_id', 0))
            ->whereIn('status', [Status::BOOKED_PENDING, Status::BOOKED_EXPIRED])
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('deposits')
                ->whereColumn('deposits.booked_ticket_id', 'booked_tickets.id'))
            ->select(['id', 'user_id', 'status', 'sub_total', 'created_at'])
            ->chunkById(100, function ($tickets) {
                foreach ($tickets as $ticket) {
                    DB::transaction(function () use ($ticket) {
                        DB::table('booked_tickets')->where('id', $ticket->id)->lockForUpdate()->first();
                        if (DB::table('deposits')->where('booked_ticket_id', $ticket->id)->exists()) {
                            return;
                        }
                        $expires = Paynamics::expiresAt(false, CarbonImmutable::parse($ticket->created_at));
                        $expired = $expires->isPast() || (int) $ticket->status === Status::BOOKED_EXPIRED;
                        DB::table('deposits')->insert([
                            'booked_ticket_id' => $ticket->id, 'user_id' => $ticket->user_id,
                            'trx' => generateReqID(), 'method_code' => 0, 'method_currency' => 'PHP',
                            'amount' => $ticket->sub_total, 'charge' => 0, 'rate' => 1,
                            'final_amount' => $ticket->sub_total,
                            'status' => $expired ? Status::PAYMENT_EXPIRED : Status::PAYMENT_INITIATE,
                            'expiry_limit' => $expires, 'created_at' => $ticket->created_at, 'updated_at' => now(),
                        ]);
                        if ($expired && (int) $ticket->status === Status::BOOKED_PENDING) {
                            DB::table('booked_tickets')->where('id', $ticket->id)->update(['status' => Status::BOOKED_EXPIRED]);
                        }
                    });
                }
            });

        // Import local evidence only; migrations must never call the payment provider.
        DB::table('deposits')->where('status', '!=', Status::PAYMENT_SUCCESS)
            ->whereNotNull('pchannel')->where('pchannel', '!=', '')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('paynamics_payment_attempts')
                ->whereColumn('paynamics_payment_attempts.deposit_id', 'deposits.id'))
            ->chunkById(100, function ($deposits) {
                foreach ($deposits as $deposit) {
                    $requestId = $deposit->paynamics_request_id ?: $deposit->trx;
                    if (! preg_match('/^[A-Za-z0-9_-]+$/', $requestId)) {
                        continue;
                    }
                    $responses = [];
                    foreach (["paynamics/responses/{$requestId}.json", "paynamics/{$requestId}.json", "paynamics/direct-otc/{$requestId}.json"] as $path) {
                        if (Storage::exists($path)) {
                            $responses[] = json_decode(Storage::get($path), true);
                        }
                    }
                    $response = collect($responses)->first(fn ($item) => PaynamicsPaymentService::hasUncertainResponse($item))
                        ?? ($responses[0] ?? null);
                    $uncertain = PaynamicsPaymentService::hasUncertainResponse($response);
                    $code = strtoupper(trim((string) data_get($response, 'response_code')));
                    // Cached successes also require a fresh merchant query before crediting money.
                    $status = $uncertain || in_array($code, ['GR001', 'GR011'], true) ? 'uncertain' : ($code === 'GR033' ? 'pending' : 'failed');
                    DB::table('paynamics_payment_attempts')->insertOrIgnore([
                        'deposit_id' => $deposit->id, 'request_id' => $requestId, 'status' => $status,
                        'response_code' => $code ?: null, 'pay_reference' => data_get($response, 'pay_reference') ?: $deposit->pay_reference,
                        'amount' => $deposit->final_amount, 'currency' => $deposit->method_currency ?: 'PHP',
                        'pmethod' => $deposit->pmethod, 'pchannel' => $deposit->pchannel,
                        'response' => $response ? json_encode($response) : null,
                        'review_reason' => $status === 'uncertain' ? PaynamicsPaymentService::RECONCILIATION_MESSAGE : null,
                        'created_at' => $deposit->created_at, 'updated_at' => now(),
                    ]);
                    if ($status === 'uncertain' && (int) $deposit->status === Status::PAYMENT_PENDING) {
                        DB::table('deposits')->where('id', $deposit->id)->where('status', Status::PAYMENT_PENDING)
                            ->update(['status' => Status::PAYMENT_INITIATE]);
                    }
                }
            });
    }

    public function down(): void
    {
        // These are real booking records, not disposable migration seed data.
    }
};
