<?php

namespace Tests\Feature;

use App\Constants\Status;
use App\Http\Controllers\Admin\DepositController;
use App\Http\Controllers\Gateway\PaymentController;
use App\Http\Controllers\Gateway\Paynamics\ProcessController;
use App\Http\Controllers\User\UserController;
use App\Models\Admin;
use App\Models\BookedTicket;
use App\Models\Deposit;
use App\Models\GatewayCurrency;
use App\Models\PaynamicsPaymentAttempt;
use App\Models\PaynamicsPaymentChannel;
use App\Models\PaynamicsPaymentMethod;
use App\Models\User;
use App\Services\BookingNotificationService;
use App\Services\CashierTransactionRecorder;
use App\Services\OnlineBookingPaymentService;
use App\Services\PaymentGatewayService;
use App\Services\PaymentSuccessNotifier;
use App\Services\PaynamicsPaymentBroadcaster;
use App\Services\PaynamicsPaymentService;
use App\Services\PendingPaymentExpirationService;
use App\Services\ScheduleBoardBroadcaster;
use App\Services\SeatConflictService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

class PaynamicsPaymentRecoveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(10, 0));
        config(['paynamics.endpoint' => 'https://paynamics.example.test/paygate/', 'paynamics.basic_auth_user' => 'test', 'paynamics.basic_auth_pw' => 'test', 'paynamics.merchant_id' => 'test', 'paynamics.merchant_key' => 'test']);
        Http::preventStrayRequests();
        Storage::fake('local');
        Cache::put('GeneralSetting', (object) ['cur_sym' => 'PHP ', 'cur_text' => 'PHP', 'currency_format' => 1]);

        Schema::create('booked_tickets', function (Blueprint $t) {
            $t->id();
            foreach (['user_id', 'kiosk_id', 'trip_id', 'payment_source_deposit_id', 'pickup_point', 'dropping_point'] as $field) {
                $t->unsignedBigInteger($field)->nullable();
            }
            $t->string('pnr_number');
            $t->unsignedTinyInteger('status')->default(Status::BOOKED_PENDING);
            $t->decimal('sub_total')->default(1000);
            $t->decimal('unit_price')->default(1000);
            $t->json('seats')->nullable();
            $t->json('passenger_manifest')->nullable();
            $t->date('date_of_journey')->nullable();
            $t->timestamps();
        });
        Schema::create('deposits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('booked_ticket_id');
            $t->string('trx');
            $t->unsignedInteger('method_code')->default(126);
            foreach (['pchannel', 'pmethod', 'pay_reference'] as $field) {
                $t->string($field)->nullable();
            }
            $t->string('method_currency')->default('PHP');
            foreach (['amount', 'charge', 'rate', 'final_amount'] as $field) {
                $t->decimal($field, 28, 8)->default(0);
            }
            $t->unsignedTinyInteger('status')->default(Status::PAYMENT_INITIATE);
            $t->timestamp('expiry_limit')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamp('processing_lease_expires_at')->nullable();
            $t->timestamps();
        });
        (require database_path('migrations/2026_12_01_000001_track_paynamics_payment_attempts.php'))->up();
        (require database_path('migrations/2026_08_15_000001_create_paynamics_webhook_logs_table.php'))->up();
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('email')->nullable();
            $t->string('firstname')->nullable();
            $t->string('lastname')->nullable();
        });
        Schema::create('user_discounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('deposit_id');
            $t->string('passenger_name')->nullable();
            $t->text('passenger_manifest')->nullable();
        });
        Schema::create('discounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedTinyInteger('status')->default(1);
        });
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT_WS', fn ($separator, ...$values) => implode($separator, array_filter($values)));
        Schema::create('trips', fn (Blueprint $t) => $t->id());
        Schema::create('gateways', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('code');
            $t->string('name');
            $t->string('alias');
        });
        Schema::create('slip_series_numbers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('booked_ticket_id');
            $t->string('seat');
            $t->timestamps();
        });
        Schema::create('admin_notifications', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('title');
            $t->string('click_url');
            $t->timestamps();
        });
        Schema::create('gateway_currencies', function (Blueprint $t) {
            $t->id();
            $t->string('method_code');
            $t->string('currency');
            $t->string('name');
        });
        DB::table('users')->insert(['id' => 7, 'email' => 'passenger@example.test']);
        DB::table('trips')->insert(['id' => 1]);
        DB::table('gateways')->insert(['code' => 126, 'name' => 'Paynamics', 'alias' => 'paynamics']);
        DB::table('gateway_currencies')->insert(['method_code' => '126', 'currency' => 'PHP', 'name' => 'Paynamics']);
        $this->actingAs((new User)->forceFill(['id' => 7]));
        $this->mock(ScheduleBoardBroadcaster::class)->shouldReceive('passengerTransaction')->andReturnNull();
        $this->mock(PaynamicsPaymentBroadcaster::class)->shouldReceive('paymentUpdated')->andReturnTrue();
        $this->mock(CashierTransactionRecorder::class)->shouldReceive('recordSold')->andReturnNull();
        $this->mock(PaymentSuccessNotifier::class)->shouldReceive('send')->andReturnTrue();
        $this->mock(BookingNotificationService::class)->shouldIgnoreMissing();
    }

    public function test_failed_create_can_retry_under_the_same_pnr_without_losing_either_request_id(): void
    {
        $deposit = $this->payment();
        $count = 0;
        Http::fake(function ($request) use (&$count) {
            return Http::response([
                'request_id' => $request['transaction']['request_id'],
                'response_code' => ++$count === 1 ? 'GR003' : 'GR033',
                'payment_action_info' => $count === 1 ? null : 'https://paynamics.example.test/pay/retry',
            ]);
        });
        $controller = $this->paymentController();
        session(['booked_ticket_id' => $deposit->booked_ticket_id]);
        $request = Request::create('/paynamics/redirect', 'POST', ['pmethod' => 'wallet', 'pchannel' => 'gcash']);
        $controller->redirect($request);
        $response = $controller->redirect($request);

        $this->assertSame('https://paynamics.example.test/pay/retry', $response->getTargetUrl(), json_encode(session('notify')));
        $this->assertSame('ORIGINAL-REQUEST', $deposit->fresh()->trx);
        $this->assertNotSame('ORIGINAL-REQUEST', $deposit->fresh()->providerRequestId());
        $this->assertSame(1, Deposit::count());
        $this->assertSame(2, PaynamicsPaymentAttempt::where('deposit_id', $deposit->id)->count());
        $this->assertSame($deposit->id, app(PaynamicsPaymentService::class)->resolve(['ORIGINAL-REQUEST'])->id);
        $this->assertSame($deposit->id, app(PaynamicsPaymentService::class)->resolve([$deposit->fresh()->providerRequestId()])->id);
        $this->assertTrue($this->display($deposit->bookedTicket)['can_pay']);
    }

    public function test_successful_retry_webhook_updates_the_original_booking_and_is_idempotent(): void
    {
        $deposit = $this->payment();
        $service = app(PaynamicsPaymentService::class);
        $service->record($deposit, $deposit->trx, (object) ['response_code' => 'GR003']);
        $retry = $service->begin($deposit, true);
        Http::fake(['*/query' => Http::response(['response_code' => 'GR001', 'amount' => '1000.00', 'currency' => 'PHP', 'pay_reference' => 'PAID-RETRY'])]);
        $request = Request::create('/api/paynamics/notification', 'POST', ['request_id' => $retry->request_id, 'response_code' => 'GR001']);
        $controller = app(ProcessController::class);
        $response = $controller->notification($request);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertSame(200, $controller->notification($request)->getStatusCode());

        $this->assertSame(Status::PAYMENT_SUCCESS, (int) $deposit->fresh()->status);
        $this->assertSame('ORIGINAL-REQUEST', $deposit->fresh()->trx);
        $this->assertSame($retry->request_id, $deposit->fresh()->providerRequestId());
        $this->assertSame(Status::BOOKED_APPROVED, (int) $deposit->bookedTicket->fresh()->status);
        $this->assertSame(1, DB::table('slip_series_numbers')->count());
        $this->assertSame(1, DB::table('admin_notifications')->count());
        app(PaymentSuccessNotifier::class)->shouldHaveReceived('send')->once();
        $this->assertSame('Paid', $this->display($deposit->bookedTicket->fresh())['payment_status']);
    }

    public function test_an_older_request_can_still_confirm_after_a_retry_changed_the_active_request(): void
    {
        $deposit = $this->payment();
        $service = app(PaynamicsPaymentService::class);
        $service->record($deposit, $deposit->trx, (object) ['response_code' => 'GR003']);
        $retry = $service->begin($deposit, true);
        $service->confirm($deposit, 'ORIGINAL-REQUEST', (object) ['response_code' => 'GR001', 'amount' => 1000]);

        $this->assertSame('ORIGINAL-REQUEST', $deposit->fresh()->providerRequestId());
        $this->assertSame($deposit->id, $service->resolve([$retry->request_id])->id);
        $this->assertSame(Status::PAYMENT_SUCCESS, (int) $deposit->fresh()->status);
    }

    public function test_success_after_local_expiry_is_recorded_and_available_seats_are_confirmed(): void
    {
        $deposit = $this->payment(Status::PAYMENT_EXPIRED);
        DB::table('booked_tickets')->where('id', $deposit->booked_ticket_id)->update(['status' => Status::BOOKED_EXPIRED]);
        $this->mock(SeatConflictService::class)->shouldReceive('unavailableSeats')->once()->andReturn([]);

        app(PaynamicsPaymentService::class)->confirm($deposit, $deposit->trx, (object) ['response_code' => 'GR001', 'amount' => 1000]);

        $this->assertSame(Status::PAYMENT_SUCCESS, (int) $deposit->fresh()->status);
        $this->assertSame(Status::BOOKED_APPROVED, (int) $deposit->bookedTicket->fresh()->status);
        $this->assertNull($deposit->fresh()->booking_review_reason);
    }

    public function test_late_payment_does_not_double_book_reassigned_seats(): void
    {
        $deposit = $this->payment(Status::PAYMENT_EXPIRED);
        DB::table('booked_tickets')->where('id', $deposit->booked_ticket_id)->update(['status' => Status::BOOKED_EXPIRED]);
        $this->mock(SeatConflictService::class)->shouldReceive('unavailableSeats')->once()->andReturn(['D1']);

        app(PaynamicsPaymentService::class)->confirm($deposit, $deposit->trx, (object) ['response_code' => 'GR001', 'amount' => 1000]);

        $this->assertSame(Status::PAYMENT_SUCCESS, (int) $deposit->fresh()->status);
        $this->assertSame(Status::BOOKED_EXPIRED, (int) $deposit->bookedTicket->fresh()->status);
        $this->assertNotEmpty($deposit->fresh()->booking_review_reason);
        $this->assertSame(0, DB::table('slip_series_numbers')->count());
        $display = $this->display($deposit->bookedTicket->fresh());
        $this->assertSame('Paid', $display['payment_status']);
        $this->assertSame('Needs Assistance', $display['ticket_status']);
        $this->assertFalse($display['can_access_voucher']);
    }

    public function test_an_unsigned_success_is_not_trusted_when_the_provider_still_says_pending(): void
    {
        $deposit = $this->payment();
        Http::fake(['*/query' => Http::response(['response_code' => 'GR033'])]);
        $response = app(ProcessController::class)->notification(Request::create('/notification', 'POST', [
            'request_id' => $deposit->trx, 'response_code' => 'GR001',
        ]));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(Status::PAYMENT_INITIATE, (int) $deposit->fresh()->status);
        $this->assertSame(0, DB::table('slip_series_numbers')->count());
    }

    public function test_a_mismatched_amount_is_not_credited_to_the_booking(): void
    {
        $deposit = $this->payment();
        try {
            app(PaynamicsPaymentService::class)->confirm($deposit, $deposit->trx, (object) ['response_code' => 'GR001', 'amount' => 500]);
            $this->fail('A different payment amount was accepted.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('amount or currency', $exception->getMessage());
        }
        $this->assertSame(Status::PAYMENT_INITIATE, (int) $deposit->fresh()->status);
    }

    public function test_missing_deposits_and_missing_expiry_do_not_hide_pay_now_for_a_valid_booking(): void
    {
        $deposit = $this->payment();
        $ticket = $deposit->bookedTicket;
        $deposit->delete();
        $this->assertTrue($this->display($ticket->fresh())['can_pay']);
        $first = app(OnlineBookingPaymentService::class)->ensureDeposit($ticket);
        $second = app(OnlineBookingPaymentService::class)->ensureDeposit($ticket);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Deposit::count());
        $this->assertSame(0, (int) $first->method_code);
        $this->assertEquals(now()->addMinutes(30)->timestamp, strtotime($first->expiry_limit));
        $first->expiry_limit = null;
        $first->save();
        $this->assertTrue($this->display($ticket->fresh())['can_pay']);
        $response = app(PaymentController::class)->resumePayment($ticket->fresh());
        $this->assertStringContainsString('booked_ticket_id=', $response->getTargetUrl());
    }

    public function test_an_in_flight_attempt_cannot_be_replaced_by_another_click(): void
    {
        $deposit = $this->payment();
        $service = app(PaynamicsPaymentService::class);
        $service->begin($deposit);
        $this->expectExceptionMessage('Do not pay again');
        $service->begin($deposit, true);
    }

    public function test_the_background_reconciler_repairs_missed_notifications(): void
    {
        $deposit = $this->payment(Status::PAYMENT_PENDING);
        Http::fake(['*/query' => Http::response(['response_code' => 'GR001', 'amount' => 1000, 'currency' => 'PHP'])]);
        $this->artisan('paynamics:reconcile', ['pnr' => $deposit->bookedTicket->pnr_number])->assertSuccessful();
        Http::assertNothingSent();
        $this->artisan('paynamics:reconcile', ['pnr' => $deposit->bookedTicket->pnr_number, '--apply' => true])->assertSuccessful();
        $this->assertSame(Status::PAYMENT_SUCCESS, (int) $deposit->fresh()->status);
        app(PaynamicsPaymentBroadcaster::class)->shouldHaveReceived('paymentUpdated')->once();
    }

    public function test_request_timeout_blocks_passenger_retry_and_can_be_manually_reconciled(): void
    {
        $deposit = $this->payment();
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/query')) {
                return Http::response(['response_code' => 'GR001', 'amount' => 1000, 'currency' => 'PHP']);
            }
            throw new \Illuminate\Http\Client\ConnectionException('Simulated timeout after provider acceptance');
        });
        $controller = $this->paymentController();
        session(['booked_ticket_id' => $deposit->booked_ticket_id]);
        $request = Request::create('/redirect', 'POST', ['pmethod' => 'wallet', 'pchannel' => 'gcash']);
        $controller->redirect($request);
        $this->assertSame('uncertain', PaynamicsPaymentAttempt::firstOrFail()->status);
        $this->assertFalse($this->display($deposit->bookedTicket->fresh())['can_pay']);
        $controller->redirect($request);
        $this->assertSame(1, PaynamicsPaymentAttempt::count());
        $this->assertSame(Status::PAYMENT_INITIATE, (int) $deposit->fresh()->status);
        Http::assertNothingSent();
        $this->manualReconcile($deposit->fresh());
        $this->assertSame(Status::PAYMENT_SUCCESS, (int) $deposit->fresh()->status);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['org_trxid2'] === 'ORIGINAL-REQUEST');
    }

    public function test_duplicate_request_response_is_queried_instead_of_blindly_charging_again(): void
    {
        $deposit = $this->payment();
        Http::fake(function ($request) {
            return str_ends_with($request->url(), '/query')
                ? Http::response(['response_code' => 'GR001', 'amount' => 1000, 'currency' => 'PHP'])
                : Http::response(['response_code' => 'GR011', 'request_id' => $request['transaction']['request_id']]);
        });
        session(['booked_ticket_id' => $deposit->booked_ticket_id]);
        $this->paymentController()->redirect(Request::create('/redirect', 'POST', ['pmethod' => 'wallet', 'pchannel' => 'gcash']));
        $this->assertSame(Status::PAYMENT_SUCCESS, (int) $deposit->fresh()->status);
        $this->assertSame(1, PaynamicsPaymentAttempt::count());
        Http::assertSentCount(2);
    }

    public function test_a_failed_provider_query_keeps_the_payment_unconfirmed_for_retry(): void
    {
        $deposit = $this->payment();
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('Simulated provider outage'));
        $response = app(ProcessController::class)->notification(Request::create('/notification', 'POST', [
            'request_id' => $deposit->trx, 'response_code' => 'GR001',
        ]));
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(Status::PAYMENT_INITIATE, (int) $deposit->fresh()->status);
    }

    public function test_all_payments_can_search_the_original_pnr_and_any_attempt_request_id(): void
    {
        $deposit = $this->payment();
        app(PaynamicsPaymentService::class)->remember($deposit, 'RETRY-SEARCHABLE');
        foreach (['PNR-RECOVERY', 'ORIGINAL-REQUEST', 'RETRY-SEARCHABLE'] as $search) {
            $this->assertSame($deposit->id, Deposit::paymentSearch($search, false)->sole()->id);
        }
    }

    public function test_an_explicit_unknown_callback_does_not_fall_back_to_a_different_session_booking(): void
    {
        $deposit = $this->payment();
        session(['booked_ticket_id' => $deposit->booked_ticket_id, 'Track' => $deposit->trx]);
        $request = Request::create('/response', 'GET', ['request_id' => 'UNKNOWN-REQUEST']);
        $lookup = new ReflectionMethod(ProcessController::class, 'callbackDeposit');
        $this->assertNull($lookup->invoke(app(ProcessController::class), $request));
        Http::assertNothingSent();
    }

    public function test_recovery_can_relink_a_request_id_overwritten_by_the_legacy_retry_flow(): void
    {
        $deposit = $this->payment();
        $deposit->trx = 'LEGACY-LATEST-ID';
        $deposit->save();
        Storage::put('paynamics/payloads/ORIGINAL-REQUEST.json', json_encode([
            'transaction' => ['request_id' => 'ORIGINAL-REQUEST', 'amount' => 1000, 'currency' => 'PHP', 'pmethod' => 'wallet', 'pchannel' => 'gcash'],
            'order_details' => ['orders' => [['itemname' => 'PNR: PNR-RECOVERY Seats: D1']]],
        ]));
        Http::fake(fn ($request) => Http::response([
            'response_code' => $request['org_trxid2'] === 'ORIGINAL-REQUEST' ? 'GR001' : 'GR033',
            'amount' => 1000, 'currency' => 'PHP',
        ]));
        $this->artisan('paynamics:reconcile', ['pnr' => 'PNR-RECOVERY', '--recover-attempts' => true, '--apply' => true])->assertSuccessful();
        $this->assertSame(Status::PAYMENT_SUCCESS, (int) $deposit->fresh()->status);
        $this->assertSame('LEGACY-LATEST-ID', $deposit->fresh()->trx);
        $this->assertSame('ORIGINAL-REQUEST', $deposit->fresh()->providerRequestId());
    }

    public function test_missing_payment_backfill_is_idempotent_and_does_not_make_old_holds_payable_again(): void
    {
        $deposit = $this->payment();
        $ticketId = $deposit->booked_ticket_id;
        $deposit->delete();
        DB::table('booked_tickets')->where('id', $ticketId)->update(['created_at' => now()->subHour()]);
        $migration = require database_path('migrations/2026_12_01_000002_restore_missing_online_payment_records.php');
        $migration->up();
        $migration->up();
        $this->assertSame(1, Deposit::count());
        $this->assertSame(Status::PAYMENT_EXPIRED, (int) Deposit::first()->status);
        $this->assertSame(Status::BOOKED_EXPIRED, (int) BookedTicket::find($ticketId)->status);
        $this->assertFalse($this->display(BookedTicket::find($ticketId))['can_pay']);
    }

    public function test_a_verified_decline_after_qr_creation_retries_instead_of_reopening_the_failed_url(): void
    {
        $deposit = $this->payment(Status::PAYMENT_PENDING);
        $original = (object) ['request_id' => $deposit->trx, 'response_code' => 'GR033', 'payment_action_info' => 'https://paynamics.example.test/old'];
        app(PaynamicsPaymentService::class)->record($deposit, $deposit->trx, $original);
        Storage::put('paynamics/responses/'.$deposit->trx.'.json', json_encode($original));
        Http::fake(function ($request) {
            return str_ends_with($request->url(), '/query')
                ? Http::response(['response_code' => 'GR003', 'amount' => 1000])
                : Http::response(['response_code' => 'GR033', 'request_id' => $request['transaction']['request_id'], 'payment_action_info' => 'https://paynamics.example.test/retry']);
        });
        app(ProcessController::class)->notification(Request::create('/notification', 'POST', ['request_id' => $deposit->trx, 'response_code' => 'GR003']));
        $response = $this->paymentController()->resume($deposit->fresh());
        $this->assertSame('https://paynamics.example.test/retry', $response->getTargetUrl());
        $this->assertSame(2, PaynamicsPaymentAttempt::count());
        $this->assertSame('ORIGINAL-REQUEST', $deposit->fresh()->trx);
    }

    public function test_an_additional_successful_payment_is_flagged_without_changing_the_first_receipt(): void
    {
        $deposit = $this->payment();
        $service = app(PaynamicsPaymentService::class);
        $paid = (object) ['response_code' => 'GR001', 'amount' => 1000];
        $service->confirm($deposit, 'ORIGINAL-REQUEST', $paid);
        $service->confirm($deposit->fresh(), 'SECOND-PAID-REQUEST', $paid);
        $service->confirm($deposit->fresh(), 'SECOND-PAID-REQUEST', $paid);
        $this->assertSame('ORIGINAL-REQUEST', $deposit->fresh()->providerRequestId());
        $this->assertSame(1, DB::table('slip_series_numbers')->count());
        $this->assertSame(2, DB::table('admin_notifications')->count());
        $this->assertNotEmpty(PaynamicsPaymentAttempt::where('request_id', 'SECOND-PAID-REQUEST')->first()->review_reason);
        app(PaymentSuccessNotifier::class)->shouldHaveReceived('send')->once();
    }

    public function test_booking_notification_failure_does_not_interrupt_payment_confirmation(): void
    {
        $deposit = $this->payment();
        $this->mock(BookingNotificationService::class)->shouldReceive('send')->andThrow(new \RuntimeException('Simulated notification outage'));
        app(PaynamicsPaymentService::class)->confirm($deposit, $deposit->trx, (object) ['response_code' => 'GR001', 'amount' => 1000]);
        $this->assertSame(Status::PAYMENT_SUCCESS, (int) $deposit->fresh()->status);
        app(PaymentSuccessNotifier::class)->shouldHaveReceived('send')->once();
    }

    public function test_pending_notifications_do_not_downgrade_a_completed_payment(): void
    {
        $deposit = $this->payment();
        $service = app(PaynamicsPaymentService::class);
        $service->confirm($deposit, $deposit->trx, (object) ['response_code' => 'GR001', 'amount' => 1000]);
        $service->record($deposit, $deposit->trx, (object) ['response_code' => 'GR033']);
        $this->assertSame('paid', PaynamicsPaymentAttempt::first()->status);
        $this->assertSame(Status::PAYMENT_SUCCESS, (int) $deposit->fresh()->status);
    }

    public function test_retries_do_not_extend_the_original_thirty_minute_window(): void
    {
        $deposit = $this->payment();
        $expiry = (string) $deposit->expiry_limit;
        Http::fake(fn ($request) => Http::response([
            'request_id' => $request['transaction']['request_id'],
            'response_code' => $request['transaction']['request_id'] === 'ORIGINAL-REQUEST' ? 'GR003' : 'GR033',
            'payment_action_info' => 'https://paynamics.example.test/pay',
        ]));
        $controller = $this->paymentController();
        session(['booked_ticket_id' => $deposit->booked_ticket_id]);
        $request = Request::create('/redirect', 'POST', ['pmethod' => 'wallet', 'pchannel' => 'gcash']);
        $controller->redirect($request);
        $this->travel(10)->minutes();
        $controller->redirect($request);
        $this->assertSame($expiry, $deposit->fresh()->expiry_limit);
        Http::assertSent(fn ($request) => $request['transaction']['expiry_limit'] === '12/01/2026 10:30:00');
    }

    public function test_releasing_a_placeholder_hold_keeps_its_pnr_visible_for_audit(): void
    {
        $deposit = $this->payment();
        $deposit->delete();
        $ticket = BookedTicket::firstOrFail();
        $placeholder = app(OnlineBookingPaymentService::class)->ensureDeposit($ticket);
        session(['booked_ticket_id' => $ticket->id]);
        app(PaymentController::class)->releaseSeats(Request::create('/release', 'POST', ['booked_ticket_id' => $ticket->id]));
        $this->assertSame(Status::BOOKED_EXPIRED, (int) $ticket->fresh()->status);
        $this->assertSame(Status::PAYMENT_EXPIRED, (int) $placeholder->fresh()->status);
        $this->assertSame('PNR-RECOVERY', $placeholder->bookedTicket->pnr_number);
    }

    public function test_gr052_hides_pay_now_and_prevents_a_direct_retry_from_creating_a_new_request(): void
    {
        $deposit = $this->payment();
        Http::fake(fn ($request) => Http::response([
            'request_id' => $request['transaction']['request_id'],
            'response_code' => 'GR052', 'response_message' => 'System Error',
        ]));
        session(['booked_ticket_id' => $deposit->booked_ticket_id]);
        $request = Request::create('/redirect', 'POST', ['pmethod' => 'wallet', 'pchannel' => 'gcash']);
        $this->paymentController()->redirect($request);
        $display = $this->display($deposit->bookedTicket->fresh());
        $this->assertFalse($display['can_pay']);
        $this->assertNull($display['pay_url']);
        $this->assertSame('Under Review', $display['payment_status']);
        $this->paymentController()->redirect($request);
        $this->assertSame(1, PaynamicsPaymentAttempt::count());
        $this->assertSame('uncertain', PaynamicsPaymentAttempt::first()->status);
        Http::assertSentCount(1);
    }

    public function test_no_proc_response_stays_blocked_even_if_a_later_query_is_pending_or_failed(): void
    {
        $deposit = $this->payment(Status::PAYMENT_PENDING);
        $payments = app(PaynamicsPaymentService::class);
        $payments->record($deposit, $deposit->trx, (object) ['response_code' => 'GR999', 'response_message' => 'No proc response']);
        $this->assertSame(Status::PAYMENT_INITIATE, (int) $deposit->fresh()->status);
        foreach (['GR033', 'GR003'] as $code) {
            $payments->record($deposit, $deposit->trx, (object) ['response_code' => $code]);
            $this->assertFalse($this->display($deposit->bookedTicket->fresh())['can_pay']);
        }
        $this->expectExceptionMessage('Do not pay again');
        $payments->begin($deposit, true);
    }

    public function test_manual_reconciliation_queries_the_same_request_and_retains_staff_audit(): void
    {
        $deposit = $this->payment(Status::PAYMENT_REJECT);
        app(PaynamicsPaymentService::class)->record($deposit, $deposit->trx, (object) ['response_code' => 'GR052']);
        Http::fake(['*/query' => Http::response(['response_code' => 'GR001', 'amount' => 1000, 'currency' => 'PHP'])]);
        $this->manualReconcile($deposit);
        $this->manualReconcile($deposit->fresh());
        $this->assertSame(Status::PAYMENT_SUCCESS, (int) $deposit->fresh()->status);
        $this->assertSame(Status::BOOKED_APPROVED, (int) $deposit->bookedTicket->fresh()->status);
        $this->assertSame(9, PaynamicsPaymentAttempt::first()->reconciled_by_admin_id);
        $this->assertNotNull(PaynamicsPaymentAttempt::first()->reconciled_at);
        $this->assertSame('ORIGINAL-REQUEST', $deposit->fresh()->trx);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/query') && $request['org_trxid2'] === $deposit->trx);
        app(PaymentSuccessNotifier::class)->shouldHaveReceived('send')->once();
    }

    public function test_unresolved_manual_reconciliation_never_marks_payment_paid_or_allows_retry(): void
    {
        $deposit = $this->payment();
        app(PaynamicsPaymentService::class)->record($deposit, $deposit->trx, null);
        Http::fake(['*/query' => Http::response(['response_code' => 'GR052', 'response_message' => 'System Error'])]);
        $this->manualReconcile($deposit);
        $this->assertSame(Status::PAYMENT_INITIATE, (int) $deposit->fresh()->status);
        $this->assertFalse($this->display($deposit->bookedTicket->fresh())['can_pay']);
        $this->assertStringContainsString('GR052', session('notify')[0][1]);
        $this->assertSame(0, DB::table('slip_series_numbers')->count());
        Http::assertSentCount(1);
    }

    public function test_manual_reconciliation_requires_an_authorized_admin(): void
    {
        $deposit = $this->payment();
        try {
            $this->manualReconcile($deposit, false);
            $this->fail('An unauthorized administrator must not reconcile a payment.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        Http::assertNothingSent();
    }

    public function test_reconciliation_control_is_visible_to_authorized_staff_for_initiated_and_rejected_payments(): void
    {
        $deposit = $this->payment();
        $admin = Mockery::mock(Admin::class)->makePartial();
        $admin->forceFill(['id' => 9]);
        $admin->shouldReceive('isPermitted')->andReturn(true);
        $this->actingAs($admin, 'admin');
        foreach ([Status::PAYMENT_INITIATE, Status::PAYMENT_REJECT] as $status) {
            $deposit->status = $status;
            $html = view('admin.deposit.partials.reconciliation', ['deposit' => $deposit])->render();
            $this->assertStringContainsString('Manual Reconciliation', $html);
            $this->assertStringContainsString(route('admin.deposit.reconcile', $deposit->id), $html);
            $this->assertStringContainsString('ORIGINAL-REQUEST', $html);
        }
        $deposit->status = Status::PAYMENT_SUCCESS;
        $this->assertStringNotContainsString('Manual Reconciliation', view('admin.deposit.partials.reconciliation', ['deposit' => $deposit])->render());
    }

    public function test_a_gr052_notification_preserves_uncertainty_even_when_the_merchant_query_is_pending(): void
    {
        $deposit = $this->payment(Status::PAYMENT_PENDING);
        Http::fake(['*/query' => Http::response(['response_code' => 'GR033'])]);
        $response = app(ProcessController::class)->notification(Request::create('/notification', 'POST', [
            'request_id' => $deposit->trx, 'response_code' => 'GR052',
        ]));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('uncertain', PaynamicsPaymentAttempt::first()->status);
        $this->assertFalse($this->display($deposit->bookedTicket->fresh())['can_pay']);
        $this->assertSame('review', (new ReflectionMethod(ProcessController::class, 'paymentStatusPayload'))
            ->invoke(app(ProcessController::class), $deposit->fresh(), null)['state']);
    }

    public function test_success_recorded_before_confirmation_cannot_offer_a_second_payment(): void
    {
        $deposit = $this->payment();
        app(PaynamicsPaymentService::class)->record($deposit, $deposit->trx, (object) ['response_code' => 'GR001', 'amount' => 1000]);
        $this->assertFalse($this->display($deposit->bookedTicket->fresh())['can_pay']);
        $this->expectExceptionMessage('Do not pay again');
        app(PaynamicsPaymentService::class)->begin($deposit, true);
    }

    public function test_no_proc_response_is_not_success_even_when_the_outer_code_is_successful(): void
    {
        $deposit = $this->payment();
        $payments = app(PaynamicsPaymentService::class);
        $transaction = (object) ['response_code' => 'GR001', 'response_message' => 'No proc response', 'amount' => 1000];
        $payments->record($deposit, $deposit->trx, $transaction);
        $this->assertFalse($payments->confirm($deposit, $deposit->trx, $transaction));
        $payments->record($deposit, $deposit->trx, (object) ['response_code' => 'GR033']);
        $this->assertFalse($this->display($deposit->bookedTicket->fresh())['can_pay']);
        $this->assertSame(Status::PAYMENT_INITIATE, (int) $deposit->fresh()->status);
    }

    public function test_legacy_gr052_is_imported_without_contacting_the_provider(): void
    {
        $deposit = $this->payment(Status::PAYMENT_PENDING);
        Storage::put('paynamics/responses/'.$deposit->trx.'.json', json_encode(['response_code' => 'GR052']));
        (require database_path('migrations/2026_12_01_000002_restore_missing_online_payment_records.php'))->up();
        $this->assertFalse($this->display($deposit->bookedTicket->fresh())['can_pay']);
        $this->assertSame(Status::PAYMENT_INITIATE, (int) $deposit->fresh()->status);
        $this->assertSame('GR052', PaynamicsPaymentAttempt::first()->response_code);
        Http::assertNothingSent();
    }

    public function test_a_webhook_completed_during_form_validation_cannot_be_reset_by_the_stale_submission(): void
    {
        $deposit = $this->payment();
        $deposit->forceFill(['pchannel' => null, 'pmethod' => null])->save();
        $manifest = [['seat' => 'D1', 'name' => 'Original Passenger', 'contact_number' => '09171234567']];
        $gateways = $this->mock(PaymentGatewayService::class);
        $gateways->shouldReceive('validateGatewayCurrency')->once()->andReturnUsing(function () use ($deposit, $manifest) {
            DB::table('deposits')->where('id', $deposit->id)->update(['status' => Status::PAYMENT_SUCCESS]);
            DB::table('booked_tickets')->where('id', $deposit->booked_ticket_id)->update([
                'status' => Status::BOOKED_APPROVED, 'passenger_manifest' => json_encode($manifest),
            ]);

            return (new GatewayCurrency)->forceFill(['name' => 'Cash', 'gateway_alias' => 'cash']);
        });
        session(['booked_ticket_id' => $deposit->booked_ticket_id]);
        $response = app(PaymentController::class)->depositInsert(Request::create('/deposit', 'POST', [
            'gateway' => 'cash', 'currency' => 'PHP', 'amount' => 1000,
            'passengers' => json_encode([['seat' => 'D1', 'name' => 'Stale Passenger', 'passenger_type' => 'regular']]),
            'use_shared_contact' => 1, 'shared_contact_number' => '09171234567',
        ]));
        $this->assertSame(route('user.deposit.done'), $response->getTargetUrl());
        $this->assertSame(Status::PAYMENT_SUCCESS, (int) $deposit->fresh()->status);
        $this->assertSame($manifest, $deposit->bookedTicket->fresh()->passenger_manifest);
    }

    public function test_identifier_resolution_uses_point_lookups_and_deduplicates_attempts(): void
    {
        $deposit = $this->payment();
        $service = app(PaynamicsPaymentService::class);
        $first = $service->begin($deposit);
        $service->record($deposit, $first->request_id, (object) ['response_code' => 'GR003']);
        $retry = $service->begin($deposit, true);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $resolved = $service->resolve([$deposit->trx, $first->request_id, $retry->request_id]);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertSame($deposit->id, $resolved->id);
        $this->assertCount(4, $queries);
        $this->assertStringNotContainsString('exists', implode(' ', array_column($queries, 'query')));
        $this->assertStringNotContainsString(' or ', implode(' ', array_column($queries, 'query')));
        $this->assertNull($service->resolve(['UNKNOWN-REQUEST']));
        Http::assertNothingSent();
    }

    public function test_identifier_resolution_rejects_ambiguity_between_legacy_and_retry_records(): void
    {
        $first = $this->payment();
        $second = $this->payment();
        $second->forceFill(['trx' => 'SECOND-REQUEST'])->save();
        $service = app(PaynamicsPaymentService::class);
        $firstAttempt = $service->begin($first);
        $service->record($first, $firstAttempt->request_id, (object) ['response_code' => 'GR003']);
        $retry = $service->begin($first, true);
        $otherAttempt = $service->begin($second);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('different bookings');
        $service->resolve([$first->trx, $retry->request_id, $otherAttempt->request_id]);
    }

    public function test_legacy_payment_reference_fallback_is_preserved(): void
    {
        $deposit = $this->payment();
        $deposit->forceFill(['pay_reference' => 'LEGACY-PROVIDER-REF'])->save();

        $this->assertSame($deposit->id, app(PaynamicsPaymentService::class)->resolve([], 'LEGACY-PROVIDER-REF')->id);
        $this->assertNull(app(PaynamicsPaymentService::class)->resolve([], 'UNKNOWN-PROVIDER-REF'));
    }

    private function manualReconcile(Deposit $deposit, bool $permitted = true)
    {
        $admin = Mockery::mock(Admin::class)->makePartial();
        $admin->forceFill(['id' => 9]);
        $admin->shouldReceive('isPermitted')->andReturn($permitted);
        $request = Request::create('/reconcile', 'POST', ['request_id' => $deposit->providerRequestId()]);
        $request->setUserResolver(fn ($guard = null) => $guard === 'admin' ? $admin : null);

        return app(DepositController::class)->reconcilePayment($request, $deposit);
    }

    private function payment(int $status = Status::PAYMENT_INITIATE): Deposit
    {
        $ticketId = DB::table('booked_tickets')->insertGetId([
            'user_id' => 7, 'trip_id' => 1, 'pickup_point' => 1, 'dropping_point' => 2,
            'pnr_number' => 'PNR-RECOVERY', 'date_of_journey' => '2026-12-17', 'seats' => json_encode(['D1']),
            'sub_total' => 1000, 'status' => Status::BOOKED_PENDING, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $deposit = new Deposit;
        $deposit->forceFill([
            'user_id' => 7, 'booked_ticket_id' => $ticketId, 'trx' => 'ORIGINAL-REQUEST',
            'method_code' => 126, 'method_currency' => 'PHP', 'final_amount' => 1000, 'amount' => 1000,
            'pmethod' => 'wallet', 'pchannel' => 'gcash', 'status' => $status, 'expiry_limit' => now()->addMinutes(30),
        ])->save();

        return $deposit;
    }

    private function display(BookedTicket $ticket): array
    {
        $ticket->setRelation('deposit', $ticket->payment_record);
        foreach (['trip', 'pickup', 'drop', 'user'] as $relation) {
            $ticket->setRelation($relation, null);
        }

        return (new ReflectionMethod(UserController::class, 'ticketDisplayData'))->invoke(app(UserController::class), $ticket);
    }

    private function paymentController(): ProcessController
    {
        $channel = (new PaynamicsPaymentChannel)->forceFill(['code' => 'gcash']);
        $channel->setRelation('paymentMethod', (new PaynamicsPaymentMethod)->forceFill(['code' => 'wallet']));
        $gateways = Mockery::mock(PaymentGatewayService::class);
        $gateways->shouldReceive('validateGatewayCurrency')->andReturn(new GatewayCurrency);
        $gateways->shouldReceive('validatePaynamicsChannel')->andReturn($channel);
        $controller = Mockery::mock(ProcessController::class, [$gateways, app(PendingPaymentExpirationService::class)])->makePartial();
        $controller->shouldReceive('bookedQuery')->andReturn(collect());

        return $controller;
    }
}
