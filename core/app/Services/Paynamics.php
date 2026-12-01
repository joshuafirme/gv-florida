<?php
namespace App\Services;

use App\Models\PaynamicsPaymentChannel;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Http;
use Storage;

class Paynamics
{
    public const ONLINE_EXPIRATION_MINUTES = 30;

    public $user;
    public $data;
    public function __construct($user)
    {
        $this->user = $user;
    }

    public static function expirationMinutes(bool $isKioskBooking): int
    {
        return $isKioskBooking
            ? PendingPaymentExpirationService::expirationMinutes()
            : self::ONLINE_EXPIRATION_MINUTES;
    }

    public static function isSandbox(): bool
    {
        return strtolower((string) config('paynamics.environment')) === 'sandbox';
    }

    public static function expiresAt(
        bool $isKioskBooking,
        ?CarbonInterface $startsAt = null
    ): CarbonImmutable {
        return CarbonImmutable::instance($startsAt ?? now())
            ->addMinutes(self::expirationMinutes($isKioskBooking));
    }

    public function createTransaction(PaynamicsPaymentChannel $channel, ?string $requestId = null)
    {
        try {
            $channel->loadMissing('paymentMethod');
            $pmethod = $channel->paymentMethod->code;
            $pchannel = $channel->code;
            $isKioskBooking = $this->data->isKioskBooking();
            $requestId ??= $this->data->deposit->providerRequestId();
            $expiresAt = $this->data->deposit->expiry_limit
                ? CarbonImmutable::parse($this->data->deposit->expiry_limit)
                : self::expiresAt($isKioskBooking);

            $final_amount = number_format((float) $this->data->deposit->final_amount, 2, '.', '');

            $seats = $this->data->seats ? $this->data->seats : session('seats');
            $orders = [];
            $orders[] = [
                "itemname" => "PNR: {$this->data->pnr_number} Seats: " . formatSeatLabel($seats),
                "quantity" => 1,
                "unitprice" => $final_amount,
                "totalprice" => $final_amount
            ];

            $merchantid = config('paynamics.merchant_id');
            $mkey = config('paynamics.merchant_key');
            $basicUser = config('paynamics.basic_auth_user');
            $basicPass = config('paynamics.basic_auth_pw');
            // $verify_ssl = app()->isProduction() ? true : false;
            // $verify_host = app()->isProduction() ? 1 : 0;
            $payment_action = "url_link";

            if ($pmethod == 'nonbank_otc') {
                $payment_action = "direct_otc";
            }

            $callbackParameters = ['request_id' => $requestId];

            $data = [
                "transaction" => [
                    "request_id" => $requestId,
                    "notification_url" => route('api.paynamics.notification'),
                    "response_url" => route('user.paynamics.response', $callbackParameters),
                    "cancel_url" => route('user.paynamics.cancel', $callbackParameters),
                    "pmethod" => $pmethod,
                    "pchannel" => $pchannel,
                    "payment_action" => $payment_action,
                    "collection_method" => "single_pay",
                    "payment_notification_status" => "1",
                    "payment_notification_channel" => "1",
                    "amount" => $final_amount,
                    "currency" => "PHP",
                    "trx_type" => "sale",
                    "expiry_limit" => $expiresAt->format('m/d/Y H:i:s'),
                ],
                "customer_info" => [
                    "fname" => $this->user ? $this->user->firstname : 'kiosk',
                    "lname" => $this->user ? $this->user->lastname : 'kiosk',
                    "mname" => "",
                    "email" => $this->user ? $this->user->email : 'kiosk@gmail.com',
                    "phone" => $this->user ? $this->user->mobile : '0',
                    "mobile" => $this->user ? $this->user->mobile : '0',
                    "dob" => ""
                ],
                "order_details" => [
                    "orders" => $orders,
                    "subtotalprice" => $final_amount,
                    "shippingprice" => "0.00",
                    "discountamount" => "0.00",
                    "totalorderamount" => $final_amount
                ]
            ];

            $rawTrx = $merchantid .
                ($data["transaction"]["request_id"] ?? '') .
                ($data["transaction"]["notification_url"] ?? '') .
                ($data["transaction"]["response_url"] ?? '') .
                ($data["transaction"]["cancel_url"] ?? '') .
                ($data["transaction"]["pmethod"] ?? '') .
                ($data["transaction"]["payment_action"] ?? '') .
                ($data["transaction"]["schedule"] ?? '') .
                ($data["transaction"]["collection_method"] ?? '') .
                ($data["transaction"]["deferred_period"] ?? '') .
                ($data["transaction"]["deferred_time"] ?? '') .
                ($data["transaction"]["dp_balance_info"] ?? '') .
                ($data["transaction"]["amount"] ?? '') .
                ($data["transaction"]["currency"] ?? '') .
                ($data["transaction"]["descriptor_note"] ?? '') .
                ($data["transaction"]["payment_notification_status"] ?? '') .
                ($data["transaction"]["payment_notification_channel"] ?? '') .
                $mkey;

            $signatureTrx = hash('sha512', $rawTrx);
            $data["transaction"]["signature"] = $signatureTrx;

            $rawCustomer = ($data["customer_info"]["fname"] ?? '') .
                ($data["customer_info"]["lname"] ?? '') .
                ($data["customer_info"]["mname"] ?? '') .
                ($data["customer_info"]["email"] ?? '') .
                ($data["customer_info"]["phone"] ?? '') .
                ($data["customer_info"]["mobile"] ?? '') .
                ($data["customer_info"]["dob"] ?? '') .
                $mkey;

            $signatureCustomer = hash('sha512', $rawCustomer);
            $data["customer_info"]["signature"] = $signatureCustomer;

            $jsonPayload = json_encode($data);
            $path = "paynamics/payloads/{$requestId}.json";
            Storage::put($path, $jsonPayload);

            $response = Http::withBasicAuth($basicUser, $basicPass)
                ->acceptJson()->connectTimeout(5)->timeout(20)
                ->withOptions(['verify' => (bool) config('paynamics.verify_ssl', true)])
                ->post($this->transactionUrl(), $data);
            $json_res = json_decode($response->body());
            $responsePath = "paynamics/responses/{$requestId}.json";
            if (($json_res->response_code ?? null) !== 'GR011' || !Storage::exists($responsePath)) {
                Storage::put($responsePath, $response->body());
            }
            if ($response->failed() && ($json_res->response_code ?? null) !== 'GR011') {
                throw new \RuntimeException('Paynamics could not start the payment. Your booking is saved; please check its payment status before retrying.');
            }

            if (!$json_res || !filled($json_res->request_id ?? null)) {
                throw new \RuntimeException('Paynamics returned an invalid transaction response.');
            }
            if ((string) $json_res->request_id !== $requestId) {
                throw new \RuntimeException('Paynamics returned a different payment request ID. Please check the payment status before retrying.');
            }

            // A retry must not extend the booking's existing payment window.
            $json_res->expiry_limit = $expiresAt->format('Y-m-d H:i:s');

            return $json_res;
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }
    }

    public function queryTransaction(?string $originalRequestId = null)
    {
        $merchantid = config('paynamics.merchant_id');
        $mkey = config('paynamics.merchant_key');
        $basicUser = config('paynamics.basic_auth_user');
        $basicPass = config('paynamics.basic_auth_pw');

        $org_trxid2 = $originalRequestId ?: (string) session('paynamics_request_id', '');
        if ($org_trxid2 === '') {
            throw new \InvalidArgumentException('The original Paynamics request ID is required.');
        }

        $req_id = generateReqID();
        $rawTrx = $merchantid . $req_id . $org_trxid2 . $mkey;

        $signatureTrx = hash('sha512', $rawTrx);
        $data = [
            "request_id" => $req_id,
            "org_trxid2" => $org_trxid2,
            "signature" => $signatureTrx
        ];

        $response = Http::withBasicAuth($basicUser, $basicPass)
            ->acceptJson()->connectTimeout(5)->timeout(15)
            ->withOptions(['verify' => (bool) config('paynamics.verify_ssl', true)])
            ->post($this->transactionUrl() . '/query', $data);
        $httpStatus = $response->status();
        $transaction = json_decode($response->body());

        if (!is_object($transaction)) {
            throw new \RuntimeException('Paynamics returned an invalid query response.');
        }

        if ($httpStatus >= 400) {
            throw new \RuntimeException(
                'Paynamics query failed: ' . ($transaction->response_message ?? "HTTP {$httpStatus}")
            );
        }

        return $transaction;
    }

    private function transactionUrl(): string
    {
        $endpoint = rtrim((string) config('paynamics.endpoint'), '/');

        return str_ends_with($endpoint, '/transactions') ? $endpoint : $endpoint . '/transactions';
    }
}
