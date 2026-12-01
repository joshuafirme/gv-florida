<?php

namespace App\Models;

use App\Constants\Status;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BookedTicket extends Model
{

    protected $casts = [
        'source_destination' => 'array',
        'seats' => 'array',
        'passenger_manifest' => 'array',
    ];

    protected $appends = ['photo'];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            $last = self::max('series_number') ?? 99999;
            $model->series_number = $last + 1;
        });

        static::saved(function ($model) {
            $model->broadcastScheduleBoardUpdate();
        });

        static::deleted(function ($model) {
            $model->broadcastScheduleBoardUpdate();
        });
    }

    public function broadcastScheduleBoardUpdate(): void
    {
        $dateOfJourney = null;

        if ($this->date_of_journey) {
            try {
                $dateOfJourney = Carbon::parse($this->date_of_journey)->format('Y-m-d');
            } catch (\Throwable $exception) {
                $dateOfJourney = null;
            }
        }

        $callback = function () use ($dateOfJourney) {
            app(\App\Services\ScheduleBoardBroadcaster::class)->passengerTransaction([
                'ticket_id' => $this->id,
                'trip_id' => $this->trip_id,
                'counter_id' => $this->pickup_point,
                'date_of_journey' => $dateOfJourney,
                'status' => $this->status,
                'seat_count' => count($this->seats ?? []),
            ]);
        };

        try {
            if (\DB::transactionLevel() > 0) {
                \DB::afterCommit($callback);
                return;
            }

            $callback();
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Check for conflicting tickets that overlap with this ticket's seats.
     *
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function getConflicts()
    {
        $trip = $this->trip()->with('route')->firstOrFail();
        $seatConflicts = app(\App\Services\SeatConflictService::class);
        $conflicts = $seatConflicts->conflicts(
            $trip,
            $this->date_of_journey,
            $this->pickup_point,
            $this->dropping_point,
            $this->seats ?: [],
            $this->id
        );
        $lockedSeats = array_intersect(
            $seatConflicts->normalizeSeats($this->seats ?: []),
            $seatConflicts->lockedSeats($trip, $this->date_of_journey)
        );

        if ($lockedSeats) {
            $conflicts->push((object) [
                'admin_seat_lock' => true,
                'seats' => array_values($lockedSeats),
            ]);
        }

        return $conflicts;
    }

    public function deposit()
    {
        return $this->hasOne(Deposit::class);
    }

    public function paymentSourceDeposit()
    {
        return $this->belongsTo(Deposit::class, 'payment_source_deposit_id');
    }

    public function getPaymentRecordAttribute(): ?Deposit
    {
        $deposit = $this->relationLoaded('deposit')
            ? $this->getRelation('deposit')
            : $this->deposit()->first();

        if ($deposit) {
            return $deposit;
        }

        return $this->relationLoaded('paymentSourceDeposit')
            ? $this->getRelation('paymentSourceDeposit')
            : $this->paymentSourceDeposit()->first();
    }

    public function useCanonicalPaymentRecord(): self
    {
        $paymentRecord = $this->payment_record;
        $this->setRelation('deposit', $paymentRecord);

        return $this;
    }

    public function fareSummary(): array
    {
        $manifest = collect($this->passenger_manifest ?: []);
        $fare = $manifest->isNotEmpty() && $manifest->every(fn ($entry) => isset($entry['fare']))
            ? (float) $manifest->sum('fare')
            : (float) $this->sub_total;
        $discount = (float) $manifest->sum('discount_amount');

        return [
            'original_fare' => round($fare + $discount, 2),
            'discount_amount' => round($discount, 2),
            'fare' => round($fare, 2),
            'validated_count' => $manifest->filter(fn ($entry) => !empty($entry['validated_at']))->count(),
            'passenger_count' => $manifest->count(),
        ];
    }

    public function slipSeriesNumbers()
    {
        return $this->hasMany(SlipSeriesNumber::class, 'booked_ticket_id');
    }

    public function transactionEvents()
    {
        return $this->hasMany(CashierTransactionEvent::class);
    }

    public function activeSlipSeriesNumbers()
    {
        return $this->hasMany(SlipSeriesNumber::class, 'booked_ticket_id')
            ->whereDoesntHave('refund')
            ->whereDoesntHave('cancellation')
            ->whereDoesntHave('voidRecord');
    }

    public function ensureSlipSeriesNumbers()
    {
        $seats = collect($this->seats ?: []);

        if ($seats->isEmpty()) {
            $seats = collect($this->passenger_manifest ?: [])->pluck('seat');
        }

        $seats = $seats
            ->map(fn ($seat) => trim((string) $seat))
            ->filter()
            ->unique()
            ->values();

        $existingSeats = $this->slipSeriesNumbers()
            ->pluck('seat')
            ->map(fn ($seat) => (string) $seat);

        foreach ($seats->diff($existingSeats) as $seat) {
            $this->slipSeriesNumbers()->create(['seat' => $seat]);
        }

        $this->unsetRelation('slipSeriesNumbers');
        $this->unsetRelation('activeSlipSeriesNumbers');

        return $this->slipSeriesNumbers()->orderBy('id')->get();
    }

    public function refunds()
    {
        return $this->hasMany(TicketRefund::class);
    }

    public function cancellations()
    {
        return $this->hasMany(TicketCancellation::class);
    }

    public function voids()
    {
        return $this->hasMany(TicketVoid::class);
    }

    public function approvedBy()
    {
        return $this->hasOne(Admin::class, 'id', 'approved_by');
    }

    public function kiosk()
    {
        return $this->hasOne(Kiosk::class, 'id', 'kiosk_id');
    }

    public function isKioskBooking(): bool
    {
        return (int) $this->kiosk_id > 0;
    }

    public function getPhotoAttribute()
    {
        return $this->where('status', Status::DISABLE);
    }

    public function trip()
    {
        return $this->belongsTo(Trip::class);
    }
    public function pickup()
    {
        return $this->belongsTo(Counter::class, 'pickup_point');
    }
    public function drop()
    {
        return $this->belongsTo(Counter::class, 'dropping_point');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    //scope
    public function scopePending($query)
    {
        $query->where('status', Status::BOOKED_PENDING);
    }

    public function scopeBooked($query)
    {
        $query->where('status', Status::BOOKED_APPROVED);
    }

    public function scopeHoldingSeats(Builder $query, ?CarbonInterface $at = null): Builder
    {
        $currentTime = $at ? CarbonImmutable::instance($at) : CarbonImmutable::now();
        $kioskLegacyCutoff = $currentTime
            ->subMinutes(\App\Services\PendingPaymentExpirationService::expirationMinutes(true))
            ->format('Y-m-d H:i:s');
        $defaultLegacyCutoff = $currentTime
            ->subMinutes(\App\Services\PendingPaymentExpirationService::expirationMinutes(false))
            ->format('Y-m-d H:i:s');
        $currentTimestamp = $currentTime->format('Y-m-d H:i:s');

        return $query->where(function (Builder $statusQuery) use (
            $currentTimestamp,
            $kioskLegacyCutoff,
            $defaultLegacyCutoff
        ) {
            $statusQuery->where('status', Status::BOOKED_APPROVED)
                ->orWhere(function (Builder $pendingQuery) use (
                    $currentTimestamp,
                    $kioskLegacyCutoff,
                    $defaultLegacyCutoff
                ) {
                    $pendingQuery->where('status', Status::BOOKED_PENDING)
                        ->where(function (Builder $activeQuery) use (
                            $currentTimestamp,
                            $kioskLegacyCutoff,
                            $defaultLegacyCutoff
                        ) {
                            $activeQuery->where(function (Builder $withoutDeposit) use (
                                $kioskLegacyCutoff,
                                $defaultLegacyCutoff
                            ) {
                                $withoutDeposit->whereDoesntHave('deposit')
                                    ->where(function (Builder $bookingExpiry) use (
                                        $kioskLegacyCutoff,
                                        $defaultLegacyCutoff
                                    ) {
                                        $bookingExpiry->where(function (Builder $kioskBooking) use ($kioskLegacyCutoff) {
                                            $kioskBooking->where('kiosk_id', '>', 0)
                                                ->where('created_at', '>', $kioskLegacyCutoff);
                                        })->orWhere(function (Builder $otherBooking) use ($defaultLegacyCutoff) {
                                            $otherBooking->where(function (Builder $source) {
                                                $source->whereNull('kiosk_id')
                                                    ->orWhere('kiosk_id', '<=', 0);
                                            })->where('created_at', '>', $defaultLegacyCutoff);
                                        });
                                    });
                            })->orWhereHas('deposit', function (Builder $depositQuery) use (
                                $currentTimestamp,
                                $kioskLegacyCutoff,
                                $defaultLegacyCutoff
                            ) {
                                $depositQuery
                                    ->whereIn('status', [Status::PAYMENT_INITIATE, Status::PAYMENT_PENDING])
                                    ->where(function (Builder $expirationQuery) use (
                                        $currentTimestamp,
                                        $kioskLegacyCutoff,
                                        $defaultLegacyCutoff
                                    ) {
                                        $expirationQuery->where('processing_lease_expires_at', '>', $currentTimestamp)
                                            ->orWhere(function (Builder $voucherExpiry) use (
                                                $currentTimestamp,
                                                $kioskLegacyCutoff,
                                                $defaultLegacyCutoff
                                            ) {
                                                $voucherExpiry->where(function (Builder $configuredExpiry) use (
                                                    $currentTimestamp
                                                ) {
                                                    $configuredExpiry->whereNotNull('expiry_limit')
                                                        ->where('expiry_limit', '!=', '')
                                                        ->where('expiry_limit', '>', $currentTimestamp);
                                                })->orWhere(function (Builder $legacyExpiry) use (
                                                    $kioskLegacyCutoff,
                                                    $defaultLegacyCutoff
                                                ) {
                                                    $legacyExpiry->where(function (Builder $missingExpiry) {
                                                        $missingExpiry->whereNull('expiry_limit')
                                                            ->orWhere('expiry_limit', '');
                                                    })->where(function (Builder $sourceExpiry) use (
                                                        $kioskLegacyCutoff,
                                                        $defaultLegacyCutoff
                                                    ) {
                                                        $sourceExpiry->where(function (Builder $kioskBooking) use ($kioskLegacyCutoff) {
                                                            $kioskBooking->where('booked_tickets.kiosk_id', '>', 0)
                                                                ->where('deposits.created_at', '>', $kioskLegacyCutoff);
                                                        })->orWhere(function (Builder $otherBooking) use ($defaultLegacyCutoff) {
                                                            $otherBooking->where(function (Builder $source) {
                                                                $source->whereNull('booked_tickets.kiosk_id')
                                                                    ->orWhere('booked_tickets.kiosk_id', '<=', 0);
                                                            })->where('deposits.created_at', '>', $defaultLegacyCutoff);
                                                        });
                                                    });
                                                });
                                            });
                                    });
                            });
                        });
                });
        });
    }

    public function scopeRejected($query)
    {
        $query->where('status', Status::BOOKED_REJECTED);
    }

    public function scopeRefunded($query)
    {
        $query->where('status', Status::BOOKED_REFUNDED);
    }

    public function scopeCancelled($query)
    {
        $query->where('status', Status::BOOKED_CANCELLED);
    }
}
