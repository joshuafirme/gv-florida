<?php

namespace App\Services;

use App\Constants\Status;
use App\Models\BookedTicket;
use App\Models\CashierTransactionEvent;
use App\Models\OnlineTicketValidation;
use App\Models\SlipSeriesNumber;
use Illuminate\Support\Facades\DB;

class OnlineTicketValidationSyncService
{
    public function synchronize(OnlineTicketValidation $validation, bool $repair = false): ?BookedTicket
    {
        if (!$validation->validated_at) {
            return null;
        }

        return DB::transaction(function () use ($validation, $repair) {
            $slip = SlipSeriesNumber::query()->lockForUpdate()->find($validation->slip_series_number_id);
            $ticket = $slip ? BookedTicket::query()->lockForUpdate()->find($slip->booked_ticket_id) : null;
            if (!$ticket || !$ticket->user_id || $ticket->isKioskBooking()
                || (int) $ticket->status !== Status::BOOKED_APPROVED) {
                return null;
            }

            // A historical validation must not replace a more recent transfer fare.
            if ($repair && CashierTransactionEvent::query()
                ->where('slip_series_number_id', $slip->id)
                ->whereIn('status', TicketTransferService::TRANSACTION_STATUSES)
                ->where('processed_at', '>', $validation->validated_at)
                ->exists()) {
                return null;
            }

            $seats = collect($ticket->seats ?: $ticket->slipSeriesNumbers()->pluck('seat')->all())
                ->map(fn ($seat) => (string) $seat)->unique()->values();
            $resolver = app(TicketPassengerResolver::class);
            $manifest = $seats->map(function (string $seat) use ($ticket, $resolver) {
                $passenger = $resolver->forSeat($ticket, $seat);
                $entry = $passenger['entry'];
                $baseFare = (float) ($entry['base_fare'] ?? $ticket->unit_price);

                return array_merge([
                    'name' => $passenger['name'],
                    'passenger_type' => 'regular',
                    'contact_number' => $passenger['contact_number'],
                    'base_fare' => $baseFare,
                    'discount_amount' => 0,
                    'fare' => $baseFare,
                ], $entry, ['seat' => $seat]);
            });
            $index = $manifest->search(fn (array $entry) => strcasecmp($entry['seat'], (string) $slip->seat) === 0);
            if ($index === false) {
                return null;
            }

            $entry = $manifest[$index];
            if ((int) ($entry['online_validation_id'] ?? 0) === (int) $validation->id) {
                return $ticket;
            }

            if ($validation->discount_id) {
                $validation->loadMissing('discount');
                $entry = array_merge($entry, [
                    'name' => $validation->passenger_name ?: $entry['name'],
                    'passenger_type' => 'discounted',
                    'discount_id' => $validation->discount_id,
                    'discount_name' => $validation->discount?->name ?: 'Discounted',
                    'discount_percentage' => (float) $validation->discount_percentage,
                    'id_number' => $validation->passenger_id,
                    'base_fare' => (float) $validation->original_fare,
                    'discount_amount' => (float) $validation->discount_amount,
                    'fare' => (float) $validation->net_fare,
                ]);
            }

            $entry['online_validation_id'] = $validation->id;
            $entry['validation_original_fare'] = (float) $validation->original_fare;
            $entry['validated_at'] = $validation->validated_at->toIso8601String();
            $entry['validated_by_admin_id'] = $validation->validated_by_admin_id;
            $manifest[$index] = $entry;

            $ticket->passenger_manifest = $manifest->values()->all();
            $ticket->sub_total = round((float) $manifest->sum('fare'), 2);
            $ticket->saveQuietly();

            return $ticket;
        });
    }
}
