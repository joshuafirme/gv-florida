<?php

namespace Tests\Feature;

use App\Constants\Status;
use App\Http\Controllers\Gateway\PaymentController;
use App\Http\Controllers\Gateway\Paynamics\ProcessController;
use App\Models\BookedTicket;
use App\Models\Deposit;
use App\Models\Gateway;
use App\Models\GatewayCurrency;
use App\Models\PaynamicsPaymentChannel;
use App\Models\PaynamicsPaymentMethod;
use App\Models\User;
use App\Services\OnlineBookingPaymentService;
use App\Services\PaymentGatewayService;
use App\Services\ScheduleBoardBroadcaster;
use App\Services\SeatConflictService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BookingPerTicketPaymentFeeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Schema::create('booked_tickets', function (Blueprint $t) {
            $t->id();
            foreach (['user_id', 'kiosk_id', 'trip_id', 'pickup_point', 'dropping_point'] as $name) {
                $t->unsignedBigInteger($name)->nullable();
            }
            $t->decimal('unit_price')->default(2300);
            $t->decimal('sub_total');
            $t->json('seats');
            $t->json('passenger_manifest')->nullable();
            $t->date('date_of_journey');
            $t->unsignedTinyInteger('status')->default(Status::BOOKED_PENDING);
            $t->timestamps();
        });
        Schema::create('deposits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('booked_ticket_id');
            $t->unsignedInteger('method_code');
            $t->string('method_currency');
            $t->string('trx');
            foreach (['amount', 'charge', 'rate', 'final_amount', 'btc_amount'] as $name) {
                $t->decimal($name, 28, 8)->default(0);
            }
            foreach (['btc_wallet', 'success_url', 'failed_url', 'pmethod', 'pchannel'] as $name) {
                $t->string($name)->nullable();
            }
            $t->unsignedTinyInteger('status')->default(Status::PAYMENT_INITIATE);
            $t->timestamp('expiry_limit')->nullable();
            $t->timestamps();
        });
        (require database_path('migrations/2026_12_01_000001_track_paynamics_payment_attempts.php'))->up();
        (require database_path('migrations/2026_12_06_000001_add_payment_fee_breakdown_to_deposits.php'))->up();
        Schema::create('discounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedTinyInteger('status');
        });
        Schema::create('user_discounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('deposit_id');
        });
        Schema::create('trips', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('vehicle_route_id')->nullable();
        });
        DB::table('trips')->insert(['id' => 1]);
        $this->actingAs((new User)->forceFill(['id' => 7]));
        $this->mock(ScheduleBoardBroadcaster::class)->shouldReceive('passengerTransaction')->andReturnNull();
        $conflicts = $this->mock(SeatConflictService::class);
        $conflicts->shouldReceive('conflicts')->andReturn(new Collection);
        $conflicts->shouldReceive('normalizeSeats')->andReturnUsing(fn ($seats) => $seats);
        $conflicts->shouldReceive('lockedSeats')->andReturn([]);
    }

    #[DataProvider('paymentCases')]
    public function test_booking_saves_the_correct_per_ticket_charge(int $methodCode, int $count, float $fixed, float $percentage, float $expected, bool $legacy = false, bool $placeholder = false): void
    {
        $seats = array_map(fn ($number) => 'D'.$number, range(1, $count));
        $subtotal = 2300 * $count;
        $ticketId = DB::table('booked_tickets')->insertGetId([
            'user_id' => 7, 'kiosk_id' => $methodCode === 1001 ? 1 : null, 'trip_id' => 1,
            'pickup_point' => 1, 'dropping_point' => 2, 'sub_total' => $subtotal,
            'seats' => json_encode($seats), 'date_of_journey' => now()->addWeek()->toDateString(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($legacy) {
            DB::table('deposits')->insert([
                'booked_ticket_id' => $ticketId, 'method_code' => $methodCode, 'method_currency' => 'PHP',
                'trx' => 'LEGACY-PAYMENT', 'amount' => $subtotal, 'charge' => $expected,
                'final_amount' => $subtotal + $expected, 'rate' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $initialPayment = $placeholder
            ? app(OnlineBookingPaymentService::class)->ensureDeposit(BookedTicket::findOrFail($ticketId))
            : null;
        $gateway = (new GatewayCurrency)->forceFill([
            'name' => $methodCode === 1001 ? 'Cash' : 'Paynamics', 'method_code' => $methodCode,
            'currency' => 'PHP', 'fixed_charge' => $fixed, 'percent_charge' => $percentage, 'rate' => 1,
        ]);
        $gateway->setRelation('method', (new Gateway)->forceFill(['alias' => $methodCode === 1001 ? 'cash' : 'paynamics']));
        $gateways = $this->mock(PaymentGatewayService::class);
        $gateways->shouldReceive('validateGatewayCurrency')->once()->andReturn($gateway);
        if ($methodCode === 126) {
            $channel = (new PaynamicsPaymentChannel)->forceFill(['code' => 'gcash']);
            $channel->setRelation('paymentMethod', (new PaynamicsPaymentMethod)->forceFill(['code' => 'wallet']));
            $gateways->shouldReceive('validatePaynamicsChannel')->once()->andReturn($channel);
            $this->mock(ProcessController::class)->shouldReceive('redirect')->once()->andReturn(redirect('/fake-paynamics'));
        }
        session(['booked_ticket_id' => $ticketId, 'seats' => $seats, 'kiosk_id' => $methodCode === 1001 ? 1 : null]);
        $passengers = array_map(fn ($seat) => ['seat' => $seat, 'name' => 'Test Passenger', 'passenger_type' => 'regular'], $seats);
        $response = app(PaymentController::class)->depositInsert(Request::create('/deposit', 'POST', [
            'gateway' => $methodCode, 'currency' => 'PHP', 'amount' => $subtotal,
            'passengers' => json_encode($passengers), 'use_shared_contact' => 1, 'shared_contact_number' => '09171234567',
            'pmethod' => 'wallet', 'pchannel' => 'gcash', 'ticket_count' => 1,
        ]));
        $deposit = Deposit::sole();
        $this->assertSame($expected, (float) $deposit->charge);
        $this->assertSame($subtotal + $expected, (float) $deposit->final_amount);
        $this->assertSame($methodCode === 1001 ? Status::PAYMENT_PENDING : Status::PAYMENT_INITIATE, (int) $deposit->status);
        $this->assertSame($methodCode === 1001 ? route('user.deposit.done') : url('/fake-paynamics'), $response->getTargetUrl());
        if ($initialPayment) {
            $this->assertSame($initialPayment->id, $deposit->id);
            $this->assertSame($initialPayment->trx, $deposit->trx);
            $this->assertSame((string) $initialPayment->expiry_limit, (string) $deposit->expiry_limit);
        }
        if ($legacy) {
            $this->assertNull($deposit->fee_breakdown);
            $this->assertSame('', $deposit->paymentFeeComputation());
        } else {
            $this->assertSame($count, $deposit->fee_breakdown['ticket_count']);
        }
    }

    public static function paymentCases(): array
    {
        return [
            'cash: three tickets' => [1001, 3, 50, 0, 150],
            'paynamics: three tickets' => [126, 3, 50, 0, 150],
            'cash: one ticket' => [1001, 1, 50, 0, 50],
            'paynamics: one ticket' => [126, 1, 50, 0, 50],
            'cash: percentage fee' => [1001, 3, 50, 2, 288],
            'paynamics: percentage fee' => [126, 3, 50, 2, 288],
            'cash: zero fee' => [1001, 3, 0, 0, 0],
            'legacy: preserve stored fee' => [1001, 3, 50, 0, 50, true],
            'legacy: preserve paynamics fee' => [126, 3, 50, 0, 50, true],
            'placeholder: three paynamics tickets' => [126, 3, 50, 0, 150, false, true],
            'placeholder: percentage fee' => [126, 3, 50, 2, 288, false, true],
        ];
    }
}
