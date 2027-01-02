<?php

namespace Tests\Feature;

use App\Constants\Status;
use App\Http\Controllers\Admin\OnlineTicketValidationController;
use App\Models\SlipSeriesNumber;
use App\Services\CashierTransactionRecorder;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OnlineDiscountAuthorizationResponseTest extends TestCase
{
    public function test_invalid_authorization_returns_json_instead_of_an_html_redirect(): void
    {
        $request = $this->request('admin.online.ticket.validation.discount');
        $exception = ValidationException::withMessages(['authorization_code' => 'Invalid Authorization Code']);

        $response = app(ExceptionHandler::class)->render($request, $exception);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertSame(['Invalid Authorization Code'], $response->getData(true)['errors']['authorization_code']);
        $this->assertFalse($response->headers->has('Location'));
    }

    public function test_incorrect_code_is_audited_without_applying_a_discount_or_validating_the_ticket(): void
    {
        Schema::create('admins', function (Blueprint $table) {
            $table->id();
            $table->string('authorization_code_lookup')->nullable();
        });
        Schema::create('discounts', function (Blueprint $table) {
            $table->id();
            $table->boolean('status')->default(true);
        });
        Schema::create('online_ticket_validations', function (Blueprint $table) {
            $table->id();
        });
        (require database_path('migrations/2026_07_17_000001_create_cashier_transaction_events_table.php'))->up();
        DB::table('discounts')->insert(['id' => 1, 'status' => Status::ENABLE]);
        $this->mock(CashierTransactionRecorder::class)->shouldNotReceive('recordOnlineDiscountOverride');
        $request = $this->request('admin.online.ticket.validation.discount');
        $request->merge([
            'discount_id' => 1, 'passenger_name' => 'Passenger', 'passenger_id' => 'SC-123',
            'authorization_code' => 'incorrect-test-code',
        ]);
        $slip = (new SlipSeriesNumber())->forceFill(['id' => 101, 'booked_ticket_id' => 1, 'seat' => 'D1']);

        try {
            app(OnlineTicketValidationController::class)->applyDiscount($request, $slip);
            $this->fail('An incorrect authorization code must be rejected.');
        } catch (ValidationException $exception) {
            $response = app(ExceptionHandler::class)->render($request, $exception);
        }

        $this->assertSame(422, $response->getStatusCode());
        $this->assertArrayHasKey('authorization_code', $response->getData(true)['errors']);
        $this->assertDatabaseCount('online_ticket_validations', 0);
        $this->assertDatabaseHas('cashier_transaction_events', ['status' => 'Authorization Failed']);
        $this->assertStringNotContainsString('incorrect-test-code', DB::table('cashier_transaction_events')->value('snapshot'));
        $this->assertFalse(session()->hasOldInput('authorization_code'));
    }

    public function test_ajax_validation_and_details_errors_also_remain_json(): void
    {
        foreach (['validate', 'details'] as $action) {
            $request = $this->request('admin.online.ticket.validation.' . $action);
            $request->headers->set('Accept', '*/*');
            $request->headers->set('X-Requested-With', 'XMLHttpRequest');
            $response = app(ExceptionHandler::class)->render($request, ValidationException::withMessages(['ticket' => 'Ticket is not eligible.']));
            $this->assertSame(422, $response->getStatusCode());
            $this->assertSame('application/json', $response->headers->get('Content-Type'));
        }
    }

    public function test_html_validation_forms_and_unrelated_routes_keep_their_existing_redirect_behavior(): void
    {
        foreach ([['admin.online.ticket.validation.discount', false], ['admin.other.form', true]] as [$route, $json]) {
            $request = $this->request($route, $json);
            $response = app(ExceptionHandler::class)->render($request, ValidationException::withMessages(['field' => 'Required']));
            $this->assertSame(302, $response->getStatusCode());
        }
    }

    public function test_api_validation_errors_keep_their_json_response(): void
    {
        $request = Request::create('/api/test-validation', 'POST');
        $request->setLaravelSession(app('session.store'));
        $this->app->instance('request', $request);
        $response = app(ExceptionHandler::class)->render($request, ValidationException::withMessages(['field' => 'Required']));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
    }

    private function request(string $routeName, bool $json = true): Request
    {
        $request = Request::create('/admin/online-ticket-validation/101/discount', 'POST');
        $request->setLaravelSession(app('session.store'));
        $route = (new Route('POST', 'admin/online-ticket-validation/{slip}/discount', fn () => null))->name($routeName);
        $request->setRouteResolver(fn () => $route);
        $request->headers->set('Accept', $json ? 'application/json' : 'text/html');
        $this->app->instance('request', $request);

        return $request;
    }
}
