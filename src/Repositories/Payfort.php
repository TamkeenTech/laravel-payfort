<?php

namespace TamkeenTech\Payfort\Repositories;

use Illuminate\Support\Facades\Http;
use TamkeenTech\Payfort\Events\PayfortMessageLog;
use TamkeenTech\Payfort\Exceptions\PaymentFailed;
use Illuminate\Support\Str;

abstract class Payfort
{
    protected $merchant;

    protected $fort_id;

    protected $language;

    protected $sandbox_mode;

    protected $SHA_type;

    protected $installment_url;

    protected $response;

    public $currency;

    protected $merchant_extras = [];

    protected $email = "";

    protected $redirect_url = "";

    protected $apple_pay = [];

    public $amount;

    public function __construct()
    {
        $this->language = config('payfort.language');
        $this->sandbox_mode = config('payfort.sandbox_mode');
        $this->SHA_type = config('payfort.SHA_type');
        $this->currency = config('payfort.currency');
    }

    protected function getOperationUrl(): string
    {
        return $this->sandbox_mode ?
            'https://sbpaymentservices.payfort.com/FortAPI/paymentApi' :
            'https://paymentservices.payfort.com/FortAPI/paymentApi';
    }

    protected function generateMerchantReference(): string
    {
        return Str::uuid();
    }

    protected function getGatewayUrl(): string
    {
        $base_uri = $this->sandbox_mode ?
            config('payfort.gateway_sandbox_host') :
            config('payfort.gateway_host');

        return "{$base_uri}FortAPI/paymentPage";
    }

    /**
     * calculate fort signature.
     *
     * @param  array  $data
     * @param  string  $signType  request or response
     * @return string fort signature
     */
    public function calculateSignature(array $data, $signType = 'request')
    {
        unset($data['r']);
        unset($data['signature']);
        unset($data['integration_type']);
        unset($data['token']);
        unset($data['3ds']);

        $shaString = '';
        ksort($data);
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $shaString .= "$k={";
                foreach ($v as $k2 => $v2) {
                    $shaString .= "$k2=$v2, ";
                }
                $shaString = rtrim($shaString, ', ');
                $shaString .= '}';
            } else {
                $shaString .= "$k=$v";
            }
        }

        $phrase = $signType == 'request' ?
            $this->merchant['SHA_request_phrase'] :
            $this->merchant['SHA_response_phrase'];

        return $this->hashSignature($phrase . $shaString . $phrase, (string) $phrase);
    }

    /**
     * Hash the signature string using the merchant SHA type,
     * will use the global SHA type if the merchant does not define one.
     *
     * @param  string  $shaString
     * @param  string  $phrase  used as the secret key for the HMAC types
     * @return string
     */
    private function hashSignature(string $shaString, string $phrase): string
    {
        $type = strtolower($this->merchant['SHA_type'] ?? $this->SHA_type);

        if (str_starts_with($type, 'hmac-')) {
            return hash_hmac(substr($type, 5), $shaString, $phrase);
        }

        return hash($type, $shaString);
    }

    /**
     * Send host to host request to the Fort.
     *
     * @param  array  $postData
     * @param  string  $gatewayUrl
     * @param  bool  $shouldBeLogged
     * @return array
     */
    public function callApi($postData, $gatewayUrl, $shouldBeLogged = true): array
    {
        $res = Http::post($gatewayUrl, $postData);

        $res = $res->json();

        // save response log
        if ($shouldBeLogged) {
            PayfortMessageLog::dispatch($postData, $res);
        }

        return $res;
    }

    /**
     * Convert Amount with dicemal points.
     *
     * @param  float  $amount
     * @param  string  $currencyCode
     * @return float
     */
    public function convertFortAmount($amount)
    {
        $decimalPoints = $this->getCurrencyDecimalPoints();

        return round($amount * (pow(10, $decimalPoints)), $decimalPoints);
    }

    /**
     * set payfort merchant to be used
     * will use default if not set
     *
     * @param  array  $merchant
     * @return self
     */
    public function setMerchant(array $merchant): self
    {
        $this->merchant = $merchant;

        return $this;
    }

    public function setFortId($fort_id): self
    {
        $this->fort_id = $fort_id;

        return $this;
    }

    public function setAmount($amount): self
    {
        $this->amount = $amount;

        return $this;
    }

    /**
     * Prepare merchant extras
     *
     * @param  array  $extras
     * @return self
     */
    public function setMerchantExtras(array $extras): self
    {
        foreach ($extras as $key => $value) {
            $merchant_key = $key !== 0 ? "merchant_extra{$key}" : "merchant_extra";
            $this->merchant_extras[$merchant_key] = $value;
        }

        return $this;
    }

    public function setEmail($email): self
    {
        $this->email = $email;

        return $this;
    }

    public function setRedirectUrl($url): self
    {
        $this->redirect_url = $url;

        return $this;
    }

    /**
     * Fort id for testing
     * 101010101010 --> throw 07666 transaction declined
     */
    public function isTestingFortId($fort_id)
    {
        $fort_ids = [
            '101010101010' => '07666 - حركة مرفوضة',
        ];

        if (app()->environment('staging') && isset($fort_ids[$fort_id])) {
            throw new PaymentFailed($fort_ids[$fort_id]);
        }
    }

    public function setApplePayParams(array $apple_data): self
    {
        $this->apple_pay = $apple_data;

        return $this;
    }

    abstract public function handle();

    private function getCurrencyDecimalPoints()
    {
        $decimalPoint = 2;

        $currency = $this->currency;

        $arrCurrencies = [
            'JOD' => 3,
            'KWD' => 3,
            'OMR' => 3,
            'TND' => 3,
            'BHD' => 3,
            'LYD' => 3,
            'IQD' => 3,
        ];

        if (isset($arrCurrencies[$currency])) {
            $decimalPoint = $arrCurrencies[$currency];
        }

        return $decimalPoint;
    }
}
