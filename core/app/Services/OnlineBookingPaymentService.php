<?php

namespace App\Services;

use App\Constants\Status;
use App\Models\BookedTicket;
use App\Models\Deposit;
use Illuminate\Support\Facades\DB;

class OnlineBookingPaymentService
{
    public function ensureDeposit(BookedTicket $ticket): Deposit
    {
        return DB::transaction(function () use ($ticket) {
            $deposit = Deposit::where('booked_ticket_id', $ticket->id)->lockForUpdate()->first();
            $ticket = BookedTicket::whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            $deposit ??= $ticket->payment_record;
            if ($deposit) {
                if (! $deposit->expiry_limit && in_array((int) $deposit->status, [Status::PAYMENT_INITIATE, Status::PAYMENT_PENDING], true)) {
                    $deposit->expiry_limit = Paynamics::expiresAt($ticket->isKioskBooking(), $deposit->created_at);
                    $deposit->save();
                }

                return $deposit;
            }

            if (! in_array((int) $ticket->status, [Status::BOOKED_PENDING, Status::BOOKED_EXPIRED], true)) {
                throw new \RuntimeException('This booking cannot accept another payment. Please contact support with your PNR.');
            }
            $expiresAt = Paynamics::expiresAt(false, $ticket->created_at);
            $expired = $expiresAt->isPast() || (int) $ticket->status === Status::BOOKED_EXPIRED;
            $deposit = new Deposit;
            $deposit->forceFill([
                'user_id' => $ticket->user_id,
                'booked_ticket_id' => $ticket->id,
                'trx' => generateReqID(),
                'method_code' => 0,
                'method_currency' => 'PHP',
                'amount' => $ticket->sub_total,
                'charge' => 0,
                'rate' => 1,
                'final_amount' => $ticket->sub_total,
                'status' => $expired ? Status::PAYMENT_EXPIRED : Status::PAYMENT_INITIATE,
                'expiry_limit' => $expiresAt,
                'created_at' => $ticket->created_at,
            ])->save();

            if ($expired && (int) $ticket->status === Status::BOOKED_PENDING) {
                $ticket->status = Status::BOOKED_EXPIRED;
                $ticket->save();
            }

            return $deposit;
        }, 3);
    }
}
