<?php

use App\Http\Controllers\Api\BookedTicketController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Gateway\Paynamics\ProcessController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

if (!function_exists('get_client_ip')) {
    function get_client_ip()
    {
        $ipaddress = '';
        if (isset($_SERVER['HTTP_CLIENT_IP']))
            $ipaddress = $_SERVER['HTTP_CLIENT_IP'];
        else if (isset($_SERVER['HTTP_X_FORWARDED_FOR']))
            $ipaddress = $_SERVER['HTTP_X_FORWARDED_FOR'];
        else if (isset($_SERVER['HTTP_X_FORWARDED']))
            $ipaddress = $_SERVER['HTTP_X_FORWARDED'];
        else if (isset($_SERVER['HTTP_FORWARDED_FOR']))
            $ipaddress = $_SERVER['HTTP_FORWARDED_FOR'];
        else if (isset($_SERVER['HTTP_FORWARDED']))
            $ipaddress = $_SERVER['HTTP_FORWARDED'];
        else if (isset($_SERVER['REMOTE_ADDR']))
            $ipaddress = $_SERVER['REMOTE_ADDR'];
        else
            $ipaddress = 'UNKNOWN';
        return $ipaddress;
    }
}

Route::get('get-ip', [PaymentController::class, 'getIp']);

Route::
        namespace('Api')->name('api.')->group(function () {


            Route::post('auth-admin-passcode', 'UserController@authAdminPasscode');
            Route::post('paynamics/notification', [ProcessController::class, 'notification'])
                ->withoutMiddleware('maintenance')->name('paynamics.notification');
            Route::get('ticket/download/reservation-slip/{id}', 'UserController@reservationSlip')->name('reservationSlip');
            Route::get('ticket/validate-deposit/{id}', [UserController::class, 'validateDepositAPI'])->name('ticket.validate-deposit');
            Route::get('ticket/download/print-ticket/{id}', 'UserController@printTicket')->name('printTicket');
            

            Route::post('ticket/update-expired', [BookedTicketController::class, 'updateExpiredTicket'])->name('ticket.updateExpiredTicket');
            

            Route::get('qz/sign', function () {
                $toSign = request()->input('data');

                // Load private key (from file or env)
                $privateKey = openssl_get_privatekey(file_get_contents(storage_path('qz/private-key.pem')));
                $signature = null;
                openssl_sign($toSign, $signature, $privateKey, "sha512");

                return response(base64_encode($signature))
                    ->header('Content-Type', 'text/plain');
            });


            Route::controller('AppController')->group(function () {
                Route::get('general-setting', 'generalSetting');
                Route::get('get-countries', 'getCountries');
                Route::get('language/{key}', 'getLanguage');
                Route::get('policies', 'policies');
                Route::get('faq', 'faq');
            });

            Route::namespace('Auth')->group(function () {
                Route::controller('LoginController')->group(function () {
                    Route::post('login', 'login');
                    Route::post('check-token', 'checkToken');
                    Route::post('social-login', 'socialLogin');
                });
                Route::post('register', 'RegisterController@register');

                Route::controller('ForgotPasswordController')->group(function () {
                    Route::post('password/email', 'sendResetCodeEmail');
                    Route::post('password/verify-code', 'verifyCode');
                    Route::post('password/reset', 'reset');
                });
            });

            Route::middleware('auth:sanctum')->group(function () {

                Route::post('user-data-submit', 'UserController@userDataSubmit');

                //authorization
                Route::middleware('registration.complete')->controller('AuthorizationController')->group(function () {
                    Route::get('authorization', 'authorization');
                    Route::get('resend-verify/{type}', 'sendVerifyCode');
                    Route::post('verify-email', 'emailVerification');
                    Route::post('verify-mobile', 'mobileVerification');
                    Route::post('verify-g2fa', 'g2faVerification');
                });

                Route::middleware(['check.status'])->group(function () {

                    Route::middleware('registration.complete')->group(function () {
                        Route::get('dashboard', function () {
                            return auth()->user();
                        });


                        Route::controller('UserController')->group(function () {

                            Route::post('profile-setting', 'submitProfile');
                            Route::post('change-password', 'submitPassword');

                            Route::get('user-info', 'userInfo');

                            //Report
                            Route::any('deposit/history', 'depositHistory');
                            Route::get('transactions', 'transactions');

                            Route::post('add-device-token', 'addDeviceToken');
                            Route::get('push-notifications', 'pushNotifications');
                            Route::post('push-notifications/read/{id}', 'pushNotificationsRead');

                            //2FA
                            Route::get('twofactor', 'show2faForm');
                            Route::post('twofactor/enable', 'create2fa');
                            Route::post('twofactor/disable', 'disable2fa');

                            Route::post('delete-account', 'deleteAccount');

                        });



                        // Payment
                        Route::controller('PaymentController')->group(function () {
                            Route::get('deposit/methods', 'methods');
                            Route::post('deposit/insert', 'depositInsert');
                        });

                        Route::controller('TicketController')->prefix('ticket')->group(function () {
                            Route::get('/', 'supportTicket');
                            Route::post('create', 'storeSupportTicket');
                            Route::get('view/{ticket}', 'viewTicket');
                            Route::post('reply/{id}', 'replyTicket');
                            Route::post('close/{id}', 'closeTicket');
                            Route::get('download/{attachment_id}', 'ticketDownload');
                        });

                    });
                });

                Route::get('logout', 'Auth\LoginController@logout');
            });
        });
