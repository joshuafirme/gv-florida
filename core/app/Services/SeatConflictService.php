<?php

namespace App\Services;

use App\Models\AdminSeatLock;
use App\Models\BookedTicket;
use App\Models\TransferSeatHold;
use App\Models\Trip;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class SeatConflictService
{
    public function unavailableSeatsForTrips(
        Collection $trips,
        Carbon|string $dateOfJourney,
        int|string|null $pickup = null,
        int|string|null $drop = null
    ): array {
        if ($trips->isEmpty()) {
            return [];
        }

        $date = Carbon::parse($dateOfJourney)->format('Y-m-d');
        $nextDate = Carbon::parse($date)->addDay()->format('Y-m-d');
        $tripIds = $trips->pluck('id')->all();
        (new \Illuminate\Database\Eloquent\Collection($trips->all()))->loadMissing('route');
        $bookings = BookedTicket::query()->whereIn('trip_id', $tripIds)
            ->where('date_of_journey', '>=', $date)->where('date_of_journey', '<', $nextDate)->holdingSeats()
            ->get(['trip_id', 'pickup_point', 'dropping_point', 'seats'])->groupBy('trip_id');
        $locks = AdminSeatLock::query()->active()->whereIn('trip_id', $tripIds)
            ->where('date_of_journey', '>=', $date)->where('date_of_journey', '<', $nextDate)
            ->get(['trip_id', 'seat_no'])->groupBy('trip_id');
        $holds = TransferSeatHold::query()->active()->whereIn('trip_id', $tripIds)
            ->where('date_of_journey', '>=', $date)->where('date_of_journey', '<', $nextDate)
            ->get(['trip_id', 'pickup_point_id', 'dropping_point_id', 'seat_no'])->groupBy('trip_id');

        // This snapshot is only for rendering one request; write-time checks still query live rows.
        return $trips->mapWithKeys(function (Trip $trip) use ($pickup, $drop, $bookings, $locks, $holds) {
            $bounds = $this->segmentBounds($trip, $pickup ?: $trip->start_from, $drop ?: $trip->end_to);
            $seats = $bookings->get($trip->id, collect())->filter(function ($booking) use ($trip, $bounds) {
                $bookedBounds = $this->segmentBounds($trip, $booking->pickup_point, $booking->dropping_point);

                return $bounds && $bookedBounds && $this->segmentsOverlapBounds($bounds, $bookedBounds);
            })->flatMap(fn ($booking) => $this->normalizeSeats($booking->seats))
                ->merge($locks->get($trip->id, collect())->pluck('seat_no'));
            $heldSeats = $holds->get($trip->id, collect())->filter(function ($hold) use ($trip, $bounds) {
                $heldBounds = $this->segmentBounds($trip, $hold->pickup_point_id, $hold->dropping_point_id);

                return !$bounds || ($heldBounds && $this->segmentsOverlapBounds($bounds, $heldBounds));
            })->pluck('seat_no');

            return [$trip->id => $this->normalizeSeats($seats->merge($heldSeats)->all())];
        })->all();
    }

    public function normalizeSeats(array|string|null $seats): array
    {
        if (is_string($seats)) {
            $seats = explode(',', $seats);
        }

        return collect($seats ?: [])
            ->map(fn ($seat) => strtoupper(trim((string) $seat)))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function isValidSegment(Trip $trip, int|string $pickup, int|string $drop): bool
    {
        $positions = $this->segmentPositions($trip, $pickup, $drop);

        if (!$positions) {
            return false;
        }

        [$pickupPosition, $dropPosition, $tripStart, $tripEnd] = $positions;

        if ($tripStart < $tripEnd) {
            return $pickupPosition >= $tripStart
                && $dropPosition <= $tripEnd
                && $pickupPosition < $dropPosition;
        }

        return $pickupPosition <= $tripStart
            && $dropPosition >= $tripEnd
            && $pickupPosition > $dropPosition;
    }

    public function segmentsOverlap(
        Trip $trip,
        int|string $firstPickup,
        int|string $firstDrop,
        int|string $secondPickup,
        int|string $secondDrop
    ): bool {
        $first = $this->segmentBounds($trip, $firstPickup, $firstDrop);
        $second = $this->segmentBounds($trip, $secondPickup, $secondDrop);

        return $first && $second && $this->segmentsOverlapBounds($first, $second);
    }

    public function conflicts(
        Trip $trip,
        Carbon|string $dateOfJourney,
        int|string $pickup,
        int|string $drop,
        array|string $seats,
        ?int $excludeTicketId = null,
        bool $lockForUpdate = false
    ): Collection {
        $selectedSeats = $this->normalizeSeats($seats);

        if (!$selectedSeats) {
            return collect();
        }

        return $this->overlappingBookings(
            $trip,
            $dateOfJourney,
            $pickup,
            $drop,
            $excludeTicketId,
            $lockForUpdate
        )->filter(function (BookedTicket $booking) use ($selectedSeats) {
            return count(array_intersect($selectedSeats, $this->normalizeSeats($booking->seats))) > 0;
        })->values();
    }

    public function unavailableSeats(
        Trip $trip,
        Carbon|string $dateOfJourney,
        int|string $pickup,
        int|string $drop,
        ?int $excludeTicketId = null,
        bool $lockForUpdate = false,
        ?string $excludeTransferHoldToken = null
    ): array {
        return collect($this->bookedSeats(
            $trip,
            $dateOfJourney,
            $pickup,
            $drop,
            $excludeTicketId,
            $lockForUpdate
        ))
            ->merge($this->lockedSeats($trip, $dateOfJourney, $lockForUpdate))
            ->merge($this->transferHeldSeats(
                $trip,
                $dateOfJourney,
                $pickup,
                $drop,
                $excludeTransferHoldToken,
                $lockForUpdate
            ))
            ->unique()
            ->values()
            ->all();
    }

    public function bookedSeats(
        Trip $trip,
        Carbon|string $dateOfJourney,
        int|string $pickup,
        int|string $drop,
        ?int $excludeTicketId = null,
        bool $lockForUpdate = false
    ): array {
        return $this->overlappingBookings(
            $trip,
            $dateOfJourney,
            $pickup,
            $drop,
            $excludeTicketId,
            $lockForUpdate
        )
            ->flatMap(fn (BookedTicket $booking) => $this->normalizeSeats($booking->seats))
            ->unique()
            ->values()
            ->all();
    }

    public function lockedSeats(
        Trip $trip,
        Carbon|string $dateOfJourney,
        bool $lockForUpdate = false
    ): array {
        $date = Carbon::parse($dateOfJourney)->startOfDay();
        $query = AdminSeatLock::query()
            ->active()
            ->where('trip_id', $trip->id)
            ->where('date_of_journey', '>=', $date->format('Y-m-d'))
            ->where('date_of_journey', '<', $date->copy()->addDay()->format('Y-m-d'));

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $this->normalizeSeats($query->pluck('seat_no')->all());
    }

    public function transferHeldSeats(
        Trip $trip,
        Carbon|string $dateOfJourney,
        int|string|null $pickup = null,
        int|string|null $drop = null,
        ?string $excludeToken = null,
        bool $lockForUpdate = false
    ): array {
        $requestedBounds = $pickup !== null && $drop !== null
            ? $this->segmentBounds($trip, $pickup, $drop)
            : null;
        return $this->normalizeSeats($this->activeTransferHolds(
            $trip,
            $dateOfJourney,
            $excludeToken,
            $lockForUpdate
        )
            ->filter(function (TransferSeatHold $hold) use ($trip, $requestedBounds) {
                if (!$requestedBounds) {
                    return true;
                }

                $holdBounds = $this->segmentBounds(
                    $trip,
                    $hold->pickup_point_id,
                    $hold->dropping_point_id
                );

                return $holdBounds && $this->segmentsOverlapBounds($requestedBounds, $holdBounds);
            })
            ->pluck('seat_no')
            ->all());
    }

    public function activeTransferHolds(
        Trip $trip,
        Carbon|string $dateOfJourney,
        ?string $excludeToken = null,
        bool $lockForUpdate = false
    ): Collection {
        $date = Carbon::parse($dateOfJourney)->startOfDay();
        $query = TransferSeatHold::query()
            ->active()
            ->where('trip_id', $trip->id)
            ->where('date_of_journey', '>=', $date->format('Y-m-d'))
            ->where('date_of_journey', '<', $date->copy()->addDay()->format('Y-m-d'));

        if ($excludeToken) {
            $query->where('token_hash', '!=', TransferSeatHoldService::tokenHash($excludeToken));
        }

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    private function overlappingBookings(
        Trip $trip,
        Carbon|string $dateOfJourney,
        int|string $pickup,
        int|string $drop,
        ?int $excludeTicketId,
        bool $lockForUpdate
    ): Collection {
        $requestedBounds = $this->segmentBounds($trip, $pickup, $drop);

        if (!$requestedBounds) {
            return collect();
        }

        $date = Carbon::parse($dateOfJourney)->startOfDay();
        $query = BookedTicket::query()
            ->where('trip_id', $trip->id)
            ->where('date_of_journey', '>=', $date->format('Y-m-d'))
            ->where('date_of_journey', '<', $date->copy()->addDay()->format('Y-m-d'))
            ->holdingSeats();

        if ($excludeTicketId) {
            $query->where('id', '!=', $excludeTicketId);
        }

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->get()->filter(function (BookedTicket $booking) use ($trip, $requestedBounds) {
            $bookedBounds = $this->segmentBounds($trip, $booking->pickup_point, $booking->dropping_point);

            if (!$bookedBounds || !$this->segmentsOverlapBounds($requestedBounds, $bookedBounds)) {
                return false;
            }

            return true;
        })->values();
    }

    public function conflictingSeats(Collection $conflicts, array|string $selectedSeats): array
    {
        $selectedSeats = $this->normalizeSeats($selectedSeats);

        return $conflicts
            ->flatMap(fn (BookedTicket $booking) => array_intersect($selectedSeats, $this->normalizeSeats($booking->seats)))
            ->unique()
            ->values()
            ->all();
    }

    private function segmentPositions(Trip $trip, int|string $pickup, int|string $drop): ?array
    {
        $trip->loadMissing('route');
        $stoppages = array_map('strval', array_values($trip->route?->stoppages ?: []));
        $pickupPosition = array_search((string) $pickup, $stoppages, true);
        $dropPosition = array_search((string) $drop, $stoppages, true);
        $tripStart = array_search((string) $trip->start_from, $stoppages, true);
        $tripEnd = array_search((string) $trip->end_to, $stoppages, true);

        if (in_array(false, [$pickupPosition, $dropPosition, $tripStart, $tripEnd], true)) {
            return null;
        }

        return [$pickupPosition, $dropPosition, $tripStart, $tripEnd];
    }

    private function segmentBounds(Trip $trip, int|string $pickup, int|string $drop): ?array
    {
        $positions = $this->segmentPositions($trip, $pickup, $drop);

        if (!$positions) {
            return null;
        }

        [$pickupPosition, $dropPosition] = $positions;

        return [min($pickupPosition, $dropPosition), max($pickupPosition, $dropPosition)];
    }

    private function segmentsOverlapBounds(array $first, array $second): bool
    {
        return max($first[0], $second[0]) < min($first[1], $second[1]);
    }
}
