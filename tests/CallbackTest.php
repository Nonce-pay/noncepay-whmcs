<?php

namespace NoncePay\Whmcs\Tests;

use NoncePay\Whmcs\Api;
use NoncePay\Whmcs\Callback;
use NoncePay\Whmcs\PublicKey;
use NoncePay\Whmcs\Tests\Support\FakeWhmcs;
use NoncePay\Whmcs\Tests\Support\MemoryStore;
use PHPUnit\Framework\TestCase;

final class CallbackTest extends TestCase
{
    const LINK = '3f6c2a1e-8b4d-4c7a-9e21-5d0f7b9a6c13';
    const CHECKOUT = 'chk_2pX7mK9qL4nR1vT8wB5sY3';
    const NOW = 1700000100;

    /** @var MemoryStore */
    private $store;
    /** @var FakeWhmcs */
    private $whmcs;

    protected function setUp(): void
    {
        $this->store = new MemoryStore();
        $this->store->insertLink($this->row());
        $this->whmcs = new FakeWhmcs();
        $this->whmcs->invoices[42] = ['status' => 'Unpaid', 'balance' => '49.90', 'currency' => 'USD'];
    }

    private function row(array $overrides = []): array
    {
        return array_merge([
            'invoice_id' => 42,
            'link_id' => self::LINK,
            'payment_url' => 'https://noncepay.app/pay/?id=' . self::LINK,
            'success_token' => 'secret',
            'amount' => '49.9',
            'currency' => 'USD',
            'tolerance' => '0.5',
            'invoice_amount' => '49.9',
            'invoice_currency' => 'USD',
            'expires_at' => 1800000000,
            'status' => 'open',
            'created_at' => 1700000000,
        ], $overrides);
    }

    private function paid(array $overrides = []): string
    {
        return json_encode(array_merge([
            'type' => 'payment',
            'link_id' => self::LINK,
            'value' => '49.90',
            'currency' => 'USD',
            'paid_amount_fiat' => '49.90',
            'paid_coin' => 'trc20_usdt',
            'paid_amount' => '49.9',
            'exchange_rate' => '1',
            'txids' => 'abc123',
            'address_in' => 'TXyz',
            'is_paid' => '1',
        ], $overrides));
    }

    private function handle(string $body, ?string $signature = null, array $query = ['invoice_id' => '42']): array
    {
        $api = new Api('https://api.test', function () {
            return [200, json_encode(['object' => 'public_key', 'pem' => PublicKeyTest::pem()])];
        });
        $callback = new Callback($this->store, $this->whmcs, new PublicKey($api, $this->store, ''), self::NOW);
        return $callback->handle($body, $signature ?? PublicKeyTest::sign($body), $query);
    }

    public function testRecordsThePaymentOfAPaidLink(): void
    {
        $this->assertSame([200, '*ok*'], $this->handle($this->paid()));
        $this->assertSame([['invoice_id' => 42, 'transid' => self::LINK, 'amount' => '49.9']], $this->whmcs->payments);
        $this->assertSame('paid', $this->store->links[0]['status']);
        $this->assertSame('Success', $this->whmcs->lastStatus());
    }

    public function testRejectsABadSignatureSoNoncePayRetries(): void
    {
        $this->assertSame([401, 'Bad signature'], $this->handle($this->paid(), PublicKeyTest::sign('something else')));
        $this->assertSame([401, 'Bad signature'], $this->handle($this->paid(), ''));
        $this->assertSame([], $this->whmcs->payments);
        $this->assertSame('Invalid signature', $this->whmcs->lastStatus());
    }

    public function testRecordsADuplicateCallbackOnce(): void
    {
        $this->handle($this->paid());
        $this->whmcs->invoices[42]['status'] = 'Unpaid';
        $this->assertSame([200, '*ok*'], $this->handle($this->paid()));
        $this->assertCount(1, $this->whmcs->payments);
        $this->assertSame('Duplicate, already recorded', $this->whmcs->lastStatus());
    }

    public function testTheInvoiceComesFromTheStoredLinkNotTheUnsignedUrl(): void
    {
        $this->whmcs->invoices[99] = ['status' => 'Unpaid', 'balance' => '500', 'currency' => 'USD'];
        $this->handle($this->paid(), null, ['invoice_id' => '99']);
        $this->assertSame(42, $this->whmcs->payments[0]['invoice_id']);
    }

    public function testAcknowledgesDepositCallbacksWithoutRecordingAnything(): void
    {
        $body = json_encode(['uuid' => 'd1', 'coin' => 'trc20_usdt', 'value_coin' => '10', 'pending' => '0', 'txid_in' => 'abc']);
        $this->assertSame([200, '*ok*'], $this->handle($body, null, ['invoice_id' => '42', 'noncepay_link' => self::LINK]));
        $this->assertSame([], $this->whmcs->payments);
        $this->assertSame('Deposit notification', $this->whmcs->lastStatus());
    }

    public function testIgnoresAnUnknownLink(): void
    {
        $this->assertSame([200, '*ok*'], $this->handle($this->paid(['link_id' => 'ffffffff-0000-4000-8000-000000000000'])));
        $this->assertSame([], $this->whmcs->payments);
    }

    public function testRaisesAShortfallWithinToleranceToTheInvoiceAmount(): void
    {
        $this->handle($this->paid(['paid_amount_fiat' => '49.66']));
        $this->assertSame('49.9', $this->whmcs->payments[0]['amount']);
    }

    public function testRecordsNothingBelowTheTolerance(): void
    {
        $this->assertSame([200, '*ok*'], $this->handle($this->paid(['paid_amount_fiat' => '49.65'])));
        $this->assertSame([], $this->whmcs->payments);
        $this->assertSame('Amount mismatch, review manually', $this->whmcs->lastStatus());
    }

    public function testRecordsNothingWhenTheSignedAmountIsNotTheStoredLink(): void
    {
        $this->handle($this->paid(['value' => '4.99', 'paid_amount_fiat' => '4.99']));
        $this->handle($this->paid(['currency' => 'EUR']));
        $this->assertSame([], $this->whmcs->payments);
    }

    public function testRecordsAnOverpaymentInFull(): void
    {
        $this->handle($this->paid(['paid_amount_fiat' => '60.12']));
        $this->assertSame('60.12', $this->whmcs->payments[0]['amount']);
    }

    public function testRecordsTheInvoiceBalanceWhenTheLinkWasPricedInAnotherCurrency(): void
    {
        $this->store->links[0] = $this->row(['amount' => '49.9', 'currency' => 'USD', 'invoice_amount' => '4500', 'invoice_currency' => 'XAF']);
        $this->handle($this->paid(['paid_amount_fiat' => '55']));
        $this->assertSame('4500', $this->whmcs->payments[0]['amount']);
    }

    public function testLeavesAnInvoiceThatIsNoLongerUnpaidForReview(): void
    {
        $this->whmcs->invoices[42]['status'] = 'Cancelled';
        $this->assertSame([200, '*ok*'], $this->handle($this->paid()));
        $this->assertSame([], $this->whmcs->payments);
        $this->assertSame('Paid link on a Cancelled invoice, review manually', $this->whmcs->lastStatus());
    }

    public function testAsksForARetryWhenBusyOrWhenWhmcsRefuses(): void
    {
        $this->whmcs->lockFree = false;
        $this->assertSame(503, $this->handle($this->paid())[0]);
        $this->whmcs->lockFree = true;
        $this->whmcs->refusePayment = true;
        $this->assertSame(503, $this->handle($this->paid())[0]);
        $this->assertSame('open', $this->store->links[0]['status']);
        $this->whmcs->refusePayment = false;
        $this->assertSame([200, '*ok*'], $this->handle($this->paid()));
        $this->assertCount(1, $this->whmcs->payments);
    }

    private function checkout(): void
    {
        $this->store->insertLink($this->row([
            'link_id' => self::CHECKOUT,
            'payment_url' => 'https://checkout.noncepay.app/?id=5b0f6a2c-1d3e-4f5a-8b7c-9d0e1f2a3b4c',
        ]));
    }

    private function event(string $type = 'checkout.paid', array $data = [], string $id = 'evt_7tR2kM9pQ4xL1nV8wC5bZ3'): string
    {
        $base = strpos($type, 'checkout.') === 0
            ? ['object' => 'checkout', 'id' => self::CHECKOUT, 'type' => 'payment', 'status' => 'paid', 'amount' => '49.90',
                'currency' => 'usd', 'amount_paid' => '49.90', 'amount_due' => '0.00', 'metadata' => ['invoice_id' => '42']]
            : ['object' => 'payment', 'id' => 'pay_8hQ2nV5kW1xC7mB3pL9rT4', 'address_id' => 'addr_4vJ9kQ2mXnL8pR7sT1wY3z',
                'checkout_id' => self::CHECKOUT, 'status' => 'forwarded', 'asset' => 'usdt', 'network' => 'tron', 'amount' => '49.97',
                'metadata' => ['invoice_id' => '42']];
        return json_encode(['object' => 'event', 'id' => $id, 'type' => $type, 'created_at' => '2023-11-14T22:15:00Z',
            'data' => array_merge($base, $data)]);
    }

    private function signature(string $body, int $t = self::NOW): string
    {
        return 't=' . $t . ',v1=' . PublicKeyTest::sign($t . '.' . $body);
    }

    private function handleEvent(string $body, ?string $signature = null): array
    {
        $api = new Api('https://api.test', function () {
            return [200, json_encode(['object' => 'public_key', 'pem' => PublicKeyTest::pem()])];
        });
        $callback = new Callback($this->store, $this->whmcs, new PublicKey($api, $this->store, ''), self::NOW);
        return $callback->handleEvent($body, $signature ?? $this->signature($body), ['invoice_id' => '42']);
    }

    public function testRecordsTheCheckoutPaidEvent(): void
    {
        $this->checkout();
        $this->assertSame([200, 'OK'], $this->handleEvent($this->event()));
        $this->assertSame([['invoice_id' => 42, 'transid' => self::CHECKOUT, 'amount' => '49.9']], $this->whmcs->payments);
        $this->assertSame('paid', $this->store->links[1]['status']);
        $this->assertSame('open', $this->store->links[0]['status'], 'the v1 link of the invoice is untouched');
        $this->assertSame('Success', $this->whmcs->lastStatus());
    }

    public function testRejectsAMissingTamperedForeignOrStaleEventSignature(): void
    {
        $this->checkout();
        $body = $this->event();
        $tampered = str_replace('"amount_paid":"49.90"', '"amount_paid":"99.90"', $body);
        $foreign = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_sign(self::NOW . '.' . $body, $raw, $foreign, OPENSSL_ALGO_SHA256);
        $reserialized = json_encode(json_decode($body, true), JSON_PRETTY_PRINT);

        $this->assertSame([401, 'Bad signature'], $this->handleEvent($body, ''));
        $this->assertSame([401, 'Bad signature'], $this->handleEvent($tampered, $this->signature($body)));
        $this->assertSame([401, 'Bad signature'], $this->handleEvent($body, 't=' . self::NOW . ',v1=' . base64_encode($raw)));
        $this->assertSame([401, 'Bad signature'], $this->handleEvent($reserialized, $this->signature($body)));
        $this->assertSame([401, 'Bad signature'], $this->handleEvent($body, $this->signature($body, self::NOW - 301)));
        $this->assertSame([401, 'Bad signature'], $this->handleEvent($body, 'v1=' . PublicKeyTest::sign($body)));
        $this->assertSame([], $this->whmcs->payments);
        $this->assertSame(['missing', 'invalid', 'invalid', 'invalid', 'stale', 'invalid'], array_map(function ($log) {
            return $log['data']['signature'];
        }, $this->whmcs->logs));
    }

    public function testRecordsAReplayedOrResentEventOnce(): void
    {
        $this->checkout();
        $body = $this->event();
        $this->handleEvent($body);
        $this->whmcs->invoices[42]['status'] = 'Unpaid';
        $this->assertSame([200, 'OK'], $this->handleEvent($body));
        $this->assertSame([200, 'OK'], $this->handleEvent($body, $this->signature($body, self::NOW - 60)));
        $this->assertSame([200, 'OK'], $this->handleEvent($this->event('checkout.paid', [], 'evt_other')));
        $this->assertCount(1, $this->whmcs->payments);
        $this->assertSame('Duplicate, already recorded', $this->whmcs->lastStatus());
    }

    public function testLogsPaymentAndExpiredEventsWithoutRecording(): void
    {
        $this->checkout();
        foreach (['payment.detected', 'payment.forwarded', 'payment.below_minimum', 'checkout.expired'] as $type) {
            $this->assertSame([200, 'OK'], $this->handleEvent($this->event($type)));
            $this->assertSame('Event ' . $type, $this->whmcs->lastStatus());
        }
        $this->assertSame([], $this->whmcs->payments);
        $this->assertSame('open', $this->store->links[1]['status']);
    }

    public function testRefusesAnEventOfAnUnknownCheckout(): void
    {
        $this->checkout();
        $this->assertSame([400, 'Unknown checkout'], $this->handleEvent($this->event('checkout.paid', ['id' => 'chk_0000000000000000000009'])));
        $this->assertSame([400, 'Unknown checkout'], $this->handleEvent($this->event('payment.forwarded', ['checkout_id' => null])));
        $this->assertSame([400, 'Unknown checkout'], $this->handleEvent($this->event('checkout.paid', ['id' => self::LINK])));
        $this->assertSame([], $this->whmcs->payments);
    }

    public function testRecordsNothingWhenTheCheckoutIsNotCovered(): void
    {
        $this->checkout();
        $this->assertSame([200, 'OK'], $this->handleEvent($this->event('checkout.paid', ['amount_paid' => '49.65'])));
        $this->handleEvent($this->event('checkout.paid', ['amount' => '4.99', 'amount_paid' => '4.99']));
        $this->handleEvent($this->event('checkout.paid', ['amount_paid' => null]));
        $this->assertSame([], $this->whmcs->payments);
        $this->assertSame('Amount mismatch, review manually', $this->whmcs->lastStatus());

        $this->handleEvent($this->event('checkout.paid', ['amount_paid' => '60.12']));
        $this->assertSame('60.12', $this->whmcs->payments[0]['amount']);
    }

    public function testAsksForARetryOfAnEventWhenWhmcsRefuses(): void
    {
        $this->checkout();
        $this->whmcs->refusePayment = true;
        $this->assertSame(503, $this->handleEvent($this->event())[0]);
        $this->whmcs->refusePayment = false;
        $this->assertSame([200, 'OK'], $this->handleEvent($this->event()));
        $this->assertCount(1, $this->whmcs->payments);
    }

    public function testAV1CallbackStillPaysALinkCreatedBeforeApiV2(): void
    {
        $this->checkout();
        $this->assertSame([200, '*ok*'], $this->handle($this->paid()));
        $this->assertSame(self::LINK, $this->whmcs->payments[0]['transid']);
    }
}
