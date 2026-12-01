<?php

namespace NoncePay\Whmcs;

/**
 * The signed NoncePay notifications of an invoice.
 *
 * handleEvent(): API v2 events of a checkout (NoncePay-Signature over "<t>.<raw body>"); any 2xx acknowledges.
 * handle(): v1 callbacks of the links created before the module used API v2 (x-ca-signature over the raw
 * body, json=1). Answers *ok* (HTTP 200) to every signed notification it has handled or can never handle,
 * so NoncePay stops retrying; anything else (bad signature, busy, an error) is retried by NoncePay.
 */
final class Callback
{
    const OK = [200, '*ok*'];
    const EVENT_OK = [200, 'OK'];
    const TOLERANCE = 300;
    const PAYABLE_STATUSES = ['Unpaid', 'Payment Pending'];

    /** @var Store */
    private $store;
    /** @var Whmcs */
    private $whmcs;
    /** @var PublicKey */
    private $key;
    /** @var int */
    private $now;

    public function __construct(Store $store, Whmcs $whmcs, PublicKey $key, int $now)
    {
        $this->store = $store;
        $this->whmcs = $whmcs;
        $this->key = $key;
        $this->now = $now;
    }

    /**
     * @return array{0:int,1:string} HTTP status and body.
     */
    public function handle(string $body, string $signature, array $query): array
    {
        if (!$this->key->verify($body, $signature)) {
            $this->whmcs->logTransaction(['query' => self::scalars($query), 'signature' => $signature === '' ? 'missing' : 'invalid'], 'Invalid signature');
            return [401, 'Bad signature'];
        }

        $fields = json_decode($body, true);
        if (!is_array($fields)) {
            $this->whmcs->logTransaction(['query' => self::scalars($query), 'body' => substr($body, 0, 500)], 'Unreadable callback');
            return self::OK;
        }
        $fields = self::scalars($fields);

        if (($fields['type'] ?? '') !== 'payment') {
            $this->whmcs->logTransaction(array_merge(['invoice_id' => (string) ($query['invoice_id'] ?? '')], $fields), 'Deposit notification');
            return self::OK;
        }

        $linkId = (string) ($fields['link_id'] ?? '');
        $row = preg_match('/^[A-Za-z0-9-]{1,64}$/', $linkId) ? $this->store->findLink($linkId) : null;
        if ($row === null || ($fields['is_paid'] ?? '') !== '1') {
            $this->whmcs->logTransaction($fields, 'Unknown link, ignored');
            return self::OK;
        }

        return $this->settleLocked($row, $fields, $fields['value'] ?? null, $fields['currency'] ?? '', $fields['paid_amount_fiat'] ?? null, self::OK);
    }

    /**
     * An API v2 event. Only checkout.paid records a payment, with the checkout id as transaction id, so a
     * replayed or resent event is recorded once; the other events are logged.
     *
     * @return array{0:int,1:string} HTTP status and body.
     */
    public function handleEvent(string $body, string $signatureHeader, array $query): array
    {
        $parts = [];
        foreach (explode(',', $signatureHeader) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) === 2 && !isset($parts[$pair[0]])) {
                $parts[$pair[0]] = $pair[1];
            }
        }
        $t = $parts['t'] ?? '';
        $signed = preg_match('/^\d{1,12}$/', $t) === 1 && isset($parts['v1']);
        if (!$signed || abs($this->now - (int) $t) > self::TOLERANCE || !$this->key->verify($t . '.' . $body, (string) $parts['v1'])) {
            $reason = $signatureHeader === '' ? 'missing' : ($signed && abs($this->now - (int) $t) > self::TOLERANCE ? 'stale' : 'invalid');
            $this->whmcs->logTransaction(['query' => self::scalars($query), 'signature' => $reason], 'Invalid signature');
            return [401, 'Bad signature'];
        }

        $event = json_decode($body, true);
        $data = is_array($event) && is_array($event['data'] ?? null) ? $event['data'] : null;
        if ($data === null) {
            $this->whmcs->logTransaction(['query' => self::scalars($query), 'body' => substr($body, 0, 500)], 'Unreadable event');
            return [400, 'Unreadable event'];
        }
        $type = (string) ($event['type'] ?? '');
        $fields = array_merge(['event_id' => (string) ($event['id'] ?? ''), 'event_type' => $type], self::scalars($data));

        $checkoutId = (string) (strpos($type, 'checkout.') === 0 ? ($data['id'] ?? '') : ($data['checkout_id'] ?? ''));
        $row = preg_match('/^chk_[A-Za-z0-9]{1,60}$/', $checkoutId) ? $this->store->findLink($checkoutId) : null;
        if ($row === null) {
            $this->whmcs->logTransaction($fields, 'Unknown checkout, ignored');
            return [400, 'Unknown checkout'];
        }

        if ($type !== 'checkout.paid') {
            $this->whmcs->logTransaction(array_merge(['invoice_id' => (string) $row['invoice_id']], $fields), 'Event ' . $type);
            return self::EVENT_OK;
        }
        return $this->settleLocked($row, $fields, $data['amount'] ?? null, $data['currency'] ?? '', $data['amount_paid'] ?? null, self::EVENT_OK);
    }

    /** @param array{0:int,1:string} $ok */
    private function settleLocked(array $row, array $fields, $value, $currency, $paid, array $ok): array
    {
        $invoiceId = (int) $row['invoice_id'];
        if (!$this->whmcs->lock('invoice_' . $invoiceId)) {
            return [503, 'Busy, retry later'];
        }
        try {
            return $this->settle($row, array_merge(['invoice_id' => (string) $invoiceId], $fields), $value, $currency, $paid, $invoiceId, $ok);
        } catch (\Throwable $e) {
            $this->whmcs->logTransaction(array_merge($fields, ['error' => $e->getMessage()]), 'Error, NoncePay will retry');
            return [503, 'Error, retry later'];
        } finally {
            $this->whmcs->unlock('invoice_' . $invoiceId);
        }
    }

    private function settle(array $row, array $log, $rawValue, $currency, $rawPaid, int $invoiceId, array $ok): array
    {
        $linkId = (string) $row['link_id'];

        if ($this->whmcs->transactionExists($linkId)) {
            $this->store->markPaid($linkId, $this->now);
            $this->whmcs->logTransaction($log, 'Duplicate, already recorded');
            return $ok;
        }

        $value = Decimal::parse(is_scalar($rawValue) ? (string) $rawValue : null);
        $paid = Decimal::parse(is_scalar($rawPaid) ? (string) $rawPaid : null);
        $sameLink = $value !== null && Decimal::cmp($value, (string) $row['amount']) === 0
            && is_string($currency) && strtoupper($currency) === strtoupper((string) $row['currency']);
        if (!$sameLink || $paid === null || !Decimal::covers($paid, (string) $row['amount'], (string) $row['tolerance'])) {
            $this->whmcs->logTransaction($log, 'Amount mismatch, review manually');
            return $ok;
        }

        $invoice = $this->whmcs->invoice($invoiceId);
        if ($invoice === null || !in_array($invoice['status'], self::PAYABLE_STATUSES, true)) {
            $this->store->markPaid($linkId, $this->now);
            $status = $invoice === null ? 'missing' : $invoice['status'];
            $this->whmcs->logTransaction($log, 'Paid link on a ' . $status . ' invoice, review manually');
            return $ok;
        }

        $amount = $this->amountToRecord($row, $paid);
        if ($amount === null) {
            $this->store->markPaid($linkId, $this->now);
            $this->whmcs->logTransaction($log, 'Paid link without an invoice amount, review manually');
            return $ok;
        }

        if (!$this->whmcs->addPayment($invoiceId, $linkId, $amount)) {
            throw new \RuntimeException('addInvoicePayment refused the payment');
        }
        $this->store->markPaid($linkId, $this->now);
        $log['recorded_amount'] = $amount;
        $log['note'] = 'Fee recorded as 0: the NoncePay fee is deducted from the crypto forwarded to your wallet.';
        $this->whmcs->logTransaction($log, 'Success');
        return $ok;
    }

    /**
     * In the invoice currency: what was paid, raised to the link amount when short within the tolerance
     * (an overpayment becomes client credit). Priced in another currency ("Convert To For Processing"),
     * the invoice balance recorded when the link was created.
     */
    private function amountToRecord(array $row, string $paid): ?string
    {
        if (strtoupper((string) $row['currency']) === strtoupper((string) $row['invoice_currency'])) {
            return Decimal::max($paid, (string) $row['amount']);
        }
        $balance = Decimal::parse((string) $row['invoice_amount']);
        return $balance === null || Decimal::isZero($balance) ? null : $balance;
    }

    /** Only string fields, so nothing nested or odd reaches the log or the checks. */
    private static function scalars(array $fields): array
    {
        $out = [];
        foreach ($fields as $key => $value) {
            if (is_scalar($value)) {
                $out[(string) $key] = substr((string) $value, 0, 2000);
            }
        }
        return $out;
    }
}
