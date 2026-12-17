<?php

class NOWPaymentsAPI {
    private $apiKey;
    private $apiUrl;
    private $ipnSecret;
    private $environment;

    public function __construct() {
        $this->environment = $_ENV['NOW_PAYMENTS_ENVIRONMENT'] ?? 'sandbox';
        
        if ($this->environment === 'production') {
            $this->apiKey = $_ENV['NOW_PAYMENTS_API_KEY_PRODUCTION'] ?? getenv('NOW_PAYMENTS_API_KEY_PRODUCTION') ?: '';
            $this->apiUrl = $_ENV['NOW_PAYMENTS_API_URL_PRODUCTION'] ?? getenv('NOW_PAYMENTS_API_URL_PRODUCTION') ?: 'https://api.nowpayments.io/v1';
            $this->ipnSecret = $_ENV['NOW_PAYMENTS_IPN_SECRET_PRODUCTION'] ?? getenv('NOW_PAYMENTS_IPN_SECRET_PRODUCTION') ?: '';
        } else {
            $this->apiKey = $_ENV['NOW_PAYMENTS_API_KEY_SANDBOX'] ?? getenv('NOW_PAYMENTS_API_KEY_SANDBOX') ?: '';
            $this->apiUrl = $_ENV['NOW_PAYMENTS_API_URL_SANDBOX'] ?? getenv('NOW_PAYMENTS_API_URL_SANDBOX') ?: 'https://api-sandbox.nowpayments.io/v1';
            $this->ipnSecret = $_ENV['NOW_PAYMENTS_IPN_SECRET_SANDBOX'] ?? getenv('NOW_PAYMENTS_IPN_SECRET_SANDBOX') ?: '';
        }
    }

    private function makeRequest($endpoint, $method = 'GET', $data = null) {
        $url = $this->apiUrl . $endpoint;
        
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'x-api-key: ' . $this->apiKey,
                'Content-Type: application/json'
            ],
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => false
        ]);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            if ($data) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            }
        }

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($error) {
            throw new Exception("CURL Error: " . $error);
        }

        $decodedResponse = json_decode($response, true);
        
        if ($httpCode >= 400) {
            $errorMessage = $decodedResponse['message'] ?? 'Unknown API error';
            throw new Exception("API Error ({$httpCode}): " . $errorMessage);
        }

        return $decodedResponse;
    }

    public function getAvailableCurrencies() {
        return $this->makeRequest('/currencies');
    }

    public function getMerchantCoins() {
        return $this->makeRequest('/merchant/coins');
    }

    private function normalizePayCurrency($payCurrency) {
        $c = strtolower(trim((string)$payCurrency));
        $aliases = [
            'usdt' => 'usdttrc20',
            'bnb' => 'bnbbsc',
            'usdc' => 'usdcerc20',
        ];
        return $aliases[$c] ?? $c;
    }

    public function getEstimatedPrice($fromCurrency, $toCurrency, $amount) {
        $endpoint = "/estimate?amount={$amount}&currency_from={$fromCurrency}&currency_to={$toCurrency}";
        return $this->makeRequest($endpoint);
    }

    public function getMinimumPaymentAmount($fromCurrency, $toCurrency) {
        $endpoint = "/min-amount?currency_from={$fromCurrency}&currency_to={$toCurrency}";
        return $this->makeRequest($endpoint);
    }

    public function createPayment($paymentData) {
        $frontendUrl = $_ENV['FRONTEND_URL'] ?? getenv('FRONTEND_URL') ?: 'https://xsmmarket.com';
        $webhookUrl = $_ENV['NOW_PAYMENTS_WEBHOOK_URL'] ?? getenv('NOW_PAYMENTS_WEBHOOK_URL') ?: 'https://xsmmarket.com/api/webhooks/nowpayments.php';
        $defaultData = [
            'ipn_callback_url' => $webhookUrl,
            'success_url' => rtrim($frontendUrl, '/') . '/payment/success',
            'cancel_url' => rtrim($frontendUrl, '/') . '/payment/cancel'
        ];
        if ($this->environment !== 'production') {
            $defaultData['case'] = 'success';
        }

        $data = array_merge($defaultData, $paymentData);
        if (!empty($data['pay_currency'])) {
            $data['pay_currency'] = $this->normalizePayCurrency($data['pay_currency']);
        }
        return $this->makeRequest('/payment', 'POST', $data);
    }

    public function getPaymentStatus($paymentId) {
        return $this->makeRequest("/payment/{$paymentId}");
    }

    public function getPaymentsList($limit = 10, $page = 0) {
        $endpoint = "/payment/?limit={$limit}&page={$page}";
        return $this->makeRequest($endpoint);
    }

    public function verifyIPN($requestBody, $signature) {
        $calculatedSignature = hash_hmac('sha512', $requestBody, $this->ipnSecret);
        return hash_equals($calculatedSignature, $signature);
    }

    public function getSupportedCurrencies() {
        $knownNames = [
            'usdttrc20' => 'Tether USDT (TRC-20)',
            'usdtbsc'   => 'Tether USDT (BEP-20 / BSC)',
            'usdterc20' => 'Tether USDT (ERC-20)',
            'usdtsol'   => 'Tether USDT (Solana)',
            'usdtmatic' => 'Tether USDT (Polygon)',
            'usdtton'   => 'Tether USDT (TON)',
            'bnbbsc'    => 'BNB (BSC / BEP-20)',
            'bnbmainnet'=> 'BNB (Beacon Chain)',
            'btc'       => 'Bitcoin (BTC)',
            'eth'       => 'Ethereum (ETH)',
            'ltc'       => 'Litecoin (LTC)',
            'sol'       => 'Solana (SOL)',
            'trx'       => 'TRON (TRX)',
            'xrp'       => 'Ripple (XRP)',
            'doge'      => 'Dogecoin (DOGE)',
            'ton'       => 'Toncoin (TON)',
            'usdcerc20' => 'USD Coin (ERC-20)',
            'usdcbsc'   => 'USD Coin (BEP-20)',
            'usdcsol'   => 'USD Coin (Solana)',
            'usdcmatic' => 'USD Coin (Polygon)',
            'ada'       => 'Cardano (ADA)',
            'dot'       => 'Polkadot (DOT)',
            'matic'     => 'Polygon (MATIC)',
            'pol'       => 'Polygon (POL)',
            'avax'      => 'Avalanche (AVAX)',
            'bch'       => 'Bitcoin Cash (BCH)',
            'xlm'       => 'Stellar (XLM)',
            'shib'      => 'Shiba Inu (SHIB)',
            'link'      => 'Chainlink (LINK)',
        ];

        $priorityOrder = [
            'usdttrc20', 'usdtbsc', 'bnbbsc', 'btc', 'eth', 'sol', 'ltc',
            'trx', 'usdterc20', 'usdtsol', 'usdcerc20', 'usdcbsc', 'xrp', 'doge', 'ton', 'ada', 'dot'
        ];

        $codes = [];
        try {
            $merchantRes = $this->getMerchantCoins();
            if (!empty($merchantRes['selectedCurrencies']) && is_array($merchantRes['selectedCurrencies'])) {
                $codes = $merchantRes['selectedCurrencies'];
            } elseif (!empty($merchantRes['currencies']) && is_array($merchantRes['currencies'])) {
                $codes = $merchantRes['currencies'];
            }
        } catch (Throwable $e) {
            error_log('NOWPayments /merchant/coins fallback: ' . $e->getMessage());
        }

        if (empty($codes)) {
            try {
                $allRes = $this->getAvailableCurrencies();
                if (!empty($allRes['currencies']) && is_array($allRes['currencies'])) {
                    $codes = $allRes['currencies'];
                }
            } catch (Throwable $e) {
                error_log('NOWPayments /currencies fallback: ' . $e->getMessage());
            }
        }

        if (empty($codes)) {
            $codes = ['usdttrc20', 'usdtbsc', 'bnbbsc', 'btc', 'eth', 'ltc', 'sol', 'trx', 'xrp', 'ada', 'dot', 'usdcerc20'];
        }

        $codes = array_values(array_unique(array_map('strtolower', array_filter($codes))));

        // Sort so popular coins appear first, remaining coins alphabetically
        usort($codes, function ($a, $b) use ($priorityOrder) {
            $pa = array_search($a, $priorityOrder, true);
            $pb = array_search($b, $priorityOrder, true);
            if ($pa !== false && $pb !== false) return $pa - $pb;
            if ($pa !== false) return -1;
            if ($pb !== false) return 1;
            return strcmp($a, $b);
        });

        $result = [];
        foreach ($codes as $code) {
            $result[] = [
                'code' => $code,
                'name' => $knownNames[$code] ?? strtoupper($code),
            ];
        }
        return $result;
    }

    public function createEscrowPayment($dealId, $amount, $currency = 'usd', $payCurrency = 'btc') {
        $orderId = "deal_{$dealId}_" . time();
        
        $paymentData = [
            'price_amount' => floatval($amount),
            'price_currency' => strtolower($currency),
            'pay_currency' => strtolower($payCurrency),
            'order_id' => $orderId,
            'order_description' => "Escrow payment for deal #{$dealId}",
            'customer_email' => null // Will be set by the calling function
        ];

        return $this->createPayment($paymentData);
    }
    
    public function getIPNSecret() {
        return $this->ipnSecret;
    }

    public function getApiUrl() {
        return $this->apiUrl;
    }
}
