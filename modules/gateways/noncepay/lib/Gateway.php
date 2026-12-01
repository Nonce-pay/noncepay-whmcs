<?php

namespace NoncePay\Whmcs;

/**
 * The invoice side: the "Pay with crypto" button, the NoncePay checkout behind it, and the notice
 * shown when the customer comes back from the payment page.
 */
final class Gateway
{
    const LINK_DAYS = 7;
    // A stored link is reused only while it has at least this long left to be paid.
    const REUSE_MARGIN = 3600;
    const MAX_DESCRIPTION = 128;

    /** @var array */
    private $params;
    /** @var Settings */
    private $settings;
    /** @var Store */
    private $store;
    /** @var Api */
    private $api;
    /** @var Whmcs */
    private $whmcs;
    /** @var Lang */
    private $lang;
    /** @var int */
    private $now;

    public function __construct(array $params, Settings $settings, Store $store, Api $api, Whmcs $whmcs, Lang $lang, int $now)
    {
        $this->params = $params;
        $this->settings = $settings;
        $this->store = $store;
        $this->api = $api;
        $this->whmcs = $whmcs;
        $this->lang = $lang;
        $this->now = $now;
    }

    /**
     * @param array $query The invoice page's query string.
     * @return array{redirect?:string,html?:string}
     */
    public function render(array $query): array
    {
        $invoiceId = (int) $this->params['invoiceid'];

        // A checkout comes back with checkout_id (stored as its link id) beside the link_id of v1 links.
        $linkId = is_string($query['checkout_id'] ?? null) && $query['checkout_id'] !== '' ? $query['checkout_id']
            : (is_string($query['link_id'] ?? null) ? $query['link_id'] : '');
        $token = is_string($query['success_token'] ?? null) ? $query['success_token'] : '';
        if ($linkId !== '' && $token !== '') {
            $row = $this->store->findLink($linkId);
            if ($row && (int) $row['invoice_id'] === $invoiceId && hash_equals((string) $row['success_token'], $token)) {
                return ['html' => $this->confirmingNotice()];
            }
        }

        if ($this->settings->errors) {
            return ['html' => $this->alert($this->lang->get('not_configured'))];
        }
        $currency = strtoupper((string) $this->params['currency']);
        if (!Settings::currencySupported($currency)) {
            return ['html' => $this->alert($this->lang->get('currency_unsupported', $currency))];
        }

        $wantsPay = ($query['noncepay'] ?? null) === 'pay' && (int) ($query['id'] ?? 0) === $invoiceId;
        if (!$wantsPay) {
            return ['html' => $this->button()];
        }

        try {
            return ['redirect' => $this->paymentUrl()];
        } catch (ApiException $e) {
            $this->whmcs->logTransaction(['invoice_id' => $invoiceId, 'error' => $e->getMessage()], 'Link creation failed');
            return ['html' => $this->alert($this->lang->get('unavailable')) . $this->button()];
        }
    }

    /**
     * The payment page of the invoice's open checkout for its current balance, created when there is none.
     * A link created before the module used API v2 is still reused while open.
     *
     * @throws ApiException
     */
    public function paymentUrl(): string
    {
        $invoiceId = (int) $this->params['invoiceid'];
        $amount = Decimal::parse((string) $this->params['amount']);
        if ($amount === null || Decimal::isZero($amount)) {
            throw new ApiException('Invoice ' . $invoiceId . ' has no amount to pay');
        }
        $currency = strtoupper((string) $this->params['currency']);

        $row = $this->store->reusableLink($invoiceId, $amount, $currency, $this->now + self::REUSE_MARGIN);
        if ($row) {
            $id = (string) $row['link_id'];
            try {
                $status = strpos($id, 'chk_') === 0 ? $this->api->checkoutStatus($id) : $this->api->linkStatus($id);
            } catch (ApiException $e) {
                $status = 'open';
            }
            if ($status === 'open' || $status === 'paid') {
                return (string) $row['payment_url'];
            }
        }

        $invoice = $this->whmcs->invoice($invoiceId);
        if ($invoice === null) {
            throw new ApiException('Invoice ' . $invoiceId . ' not found');
        }
        $expiresAt = $this->now + self::LINK_DAYS * 86400;
        $checkout = $this->api->createCheckout($this->checkoutBody($amount, $currency, $expiresAt));
        $this->store->insertLink([
            'invoice_id' => $invoiceId,
            'link_id' => $checkout['id'],
            'payment_url' => $checkout['url'],
            'success_token' => $checkout['success_token'],
            'amount' => $amount,
            'currency' => $currency,
            'tolerance' => $this->settings->tolerance,
            'invoice_amount' => (string) (Decimal::parse($invoice['balance']) ?? ''),
            'invoice_currency' => $invoice['currency'],
            'expires_at' => $expiresAt,
            'status' => 'open',
            'created_at' => $this->now,
        ]);
        return $checkout['url'];
    }

    /** The POST /v2/checkouts body. */
    public function checkoutBody(string $amount, string $currency, int $expiresAt): array
    {
        $invoiceId = (int) $this->params['invoiceid'];
        $number = trim((string) ($this->params['invoicenum'] ?? ''));
        $body = [
            'type' => 'payment',
            'amount' => $amount,
            'currency' => strtolower($currency),
            'wallets' => array_map([self::class, 'destination'], $this->settings->wallets),
        ];
        if ($this->settings->assets) {
            $body['assets'] = $this->settings->assets;
        }
        $body['webhook_url'] = $this->callbackUrl();
        $body['redirect_url'] = (string) $this->params['returnurl'];
        $body['description'] = Settings::truncate(
            $this->lang->get('invoice', $number !== '' ? $number : (string) $invoiceId),
            self::MAX_DESCRIPTION
        );
        if ($this->settings->merchantName !== '') {
            $body['merchant_name'] = $this->settings->merchantName;
        }
        if ($this->settings->logoUrl !== '') {
            $body['logo_url'] = $this->settings->logoUrl;
        }
        $body['expires_at'] = gmdate('Y-m-d\TH:i:s\Z', $expiresAt);
        if (!Decimal::isZero($this->settings->tolerance)) {
            $body['tolerance_percent'] = $this->settings->tolerance;
        }
        $body['metadata'] = ['invoice_id' => (string) $invoiceId];
        return $body;
    }

    /**
     * A wallet setting as a v2 destination: the address, or the split "0.7@addrA|0.3@addrB" as a list.
     *
     * @return string|array<int,array{address:string,share:string}>
     */
    private static function destination(string $wallet)
    {
        if (strpos($wallet, '@') === false) {
            return $wallet;
        }
        return array_map(function ($output) {
            $parts = explode('@', $output);
            return ['address' => (string) end($parts), 'share' => count($parts) === 2 ? (string) Decimal::parse($parts[0]) : ''];
        }, explode('|', $wallet));
    }

    public function callbackUrl(): string
    {
        $module = (string) ($this->params['paymentmethod'] ?? 'noncepay');
        return rtrim((string) $this->params['systemurl'], '/') . '/modules/gateways/callback/' . rawurlencode($module)
            . '.php?invoice_id=' . (int) $this->params['invoiceid'];
    }

    private function button(): string
    {
        $action = rtrim((string) $this->params['systemurl'], '/') . '/viewinvoice.php';
        return '<form method="get" action="' . self::e($action) . '" class="noncepay-pay">'
            . '<input type="hidden" name="id" value="' . (int) $this->params['invoiceid'] . '">'
            . '<input type="hidden" name="noncepay" value="pay">'
            . '<button type="submit" class="btn btn-primary">' . self::e($this->lang->get('pay')) . '</button>'
            . '<p class="small text-muted" style="margin-top:6px">' . self::e($this->lang->get('pay_hint')) . '</p>'
            . '</form>';
    }

    private function confirmingNotice(): string
    {
        $url = rtrim((string) $this->params['systemurl'], '/') . '/viewinvoice.php?id=' . (int) $this->params['invoiceid'];
        return '<div class="alert alert-success noncepay-confirming">' . self::e($this->lang->get('confirming'))
            . ' <a href="' . self::e($url) . '">' . self::e($this->lang->get('refresh')) . '</a></div>';
    }

    private function alert(string $message): string
    {
        return '<div class="alert alert-warning noncepay-error">' . self::e($message) . '</div>';
    }

    /** Fallback when headers are already sent: a link, followed automatically. */
    public function redirectHtml(string $url): string
    {
        return '<p><a href="' . self::e($url) . '" class="btn btn-primary">' . self::e($this->lang->get('continue')) . '</a></p>'
            . '<script>window.location.href = ' . json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) . ';</script>';
    }

    public static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
