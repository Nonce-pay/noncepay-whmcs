<?php

namespace NoncePay\Whmcs\Tests;

use NoncePay\Whmcs\Gateway;
use NoncePay\Whmcs\Lang;
use NoncePay\Whmcs\Settings;
use NoncePay\Whmcs\Tests\Support\FakeApi;
use NoncePay\Whmcs\Tests\Support\FakeWhmcs;
use NoncePay\Whmcs\Tests\Support\MemoryStore;
use PHPUnit\Framework\TestCase;

final class GatewayTest extends TestCase
{
    const NOW = 1700000000;

    /** @var MemoryStore */
    private $store;
    /** @var FakeApi */
    private $fake;
    /** @var FakeWhmcs */
    private $whmcs;

    protected function setUp(): void
    {
        $this->store = new MemoryStore();
        $this->fake = new FakeApi();
        $this->whmcs = new FakeWhmcs();
        $this->whmcs->invoices[42] = ['status' => 'Unpaid', 'balance' => '49.90', 'currency' => 'USD'];
    }

    private function params(array $overrides = []): array
    {
        return array_merge([
            'invoiceid' => 42,
            'invoicenum' => '',
            'amount' => '49.90',
            'currency' => 'USD',
            'systemurl' => 'https://billing.acme.test/',
            'returnurl' => 'https://billing.acme.test/viewinvoice.php?id=42',
            'companyname' => 'Acme <Hosting>',
            'paymentmethod' => 'noncepay',
            'clientdetails' => ['language' => ''],
            'address_evm' => '0xf39Fd6e51aad88F6F4ce6aB8827279cffFb92266',
            'address_tron' => 'TJzXZQhbhJB3dA2TmxmvyPxk2nKsmZ6yWf',
            'coins' => 'trc20/usdt,bep20/usdt',
            'logo_url' => 'https://acme.test/logo.png',
            'tolerance' => '0.5',
        ], $overrides);
    }

    private function gateway(array $overrides = [], int $now = self::NOW, string $language = 'english'): Gateway
    {
        $params = $this->params($overrides);
        return new Gateway($params, Settings::fromParams($params), $this->store, $this->fake->api(), $this->whmcs, new Lang($language), $now);
    }

    private function pay(Gateway $gateway): array
    {
        return $gateway->render(['id' => '42', 'noncepay' => 'pay']);
    }

    public function testShowsAButtonWithoutCallingTheApi(): void
    {
        $html = $this->gateway()->render(['id' => '42'])['html'];
        $this->assertStringContainsString('action="https://billing.acme.test/viewinvoice.php"', $html);
        $this->assertStringContainsString('name="noncepay" value="pay"', $html);
        $this->assertStringContainsString('Pay with crypto', $html);
        $this->assertSame([], $this->fake->calls);
    }

    public function testCreatesACheckoutForTheInvoice(): void
    {
        $result = $this->pay($this->gateway());

        $this->assertSame('https://checkout.noncepay.app/?id=00000000-0000-4000-8000-000000000001', $result['redirect']);
        $this->assertSame('https://api.test/v2/checkouts', $this->fake->calls[0]);
        $this->assertSame('POST', $this->fake->requests[0]['method']);
        $this->assertSame([
            'type' => 'payment',
            'amount' => '49.9',
            'currency' => 'usd',
            'wallets' => [
                'evm' => '0xf39Fd6e51aad88F6F4ce6aB8827279cffFb92266',
                'tron' => 'TJzXZQhbhJB3dA2TmxmvyPxk2nKsmZ6yWf',
            ],
            'assets' => [['asset' => 'usdt', 'network' => 'tron'], ['asset' => 'usdt', 'network' => 'bsc']],
            'webhook_url' => 'https://billing.acme.test/modules/gateways/callback/noncepay.php?invoice_id=42',
            'redirect_url' => 'https://billing.acme.test/viewinvoice.php?id=42',
            'description' => 'Invoice #42',
            'merchant_name' => 'Acme <Hosting>',
            'logo_url' => 'https://acme.test/logo.png',
            'expires_at' => '2023-11-21T22:13:20Z',
            'tolerance_percent' => '0.5',
            'metadata' => ['invoice_id' => '42'],
        ], $this->fake->body(0));

        $row = $this->store->links[0];
        $this->assertSame(42, $row['invoice_id']);
        $this->assertSame('chk_0000000000000000000001', $row['link_id']);
        $this->assertSame('token-1', $row['success_token']);
        $this->assertSame(['49.9', 'USD', '0.5', '49.9', 'USD'], [$row['amount'], $row['currency'], $row['tolerance'], $row['invoice_amount'], $row['invoice_currency']]);
    }

    public function testUsesTheInvoiceNumberAndTheClientLanguage(): void
    {
        $this->pay($this->gateway(['invoicenum' => 'INV-2026-0042', 'tolerance' => '0'], self::NOW, 'french'));
        $body = $this->fake->body(0);
        $this->assertSame('Facture n° INV-2026-0042', $body['description']);
        $this->assertArrayNotHasKey('tolerance_percent', $body);
    }

    public function testSendsASplitWalletAsAListAndEveryCoinWhenNoneIsChosen(): void
    {
        $this->pay($this->gateway([
            'address_evm' => '',
            'address_tron' => '',
            'address_btc' => '0.7@bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq|0.30@bc1qw508d6qejxtdg4y5r3zarvary0c5xw7kv8f3t4',
            'coins' => '',
        ]));
        $body = $this->fake->body(0);
        $this->assertSame(['btc' => [
            ['address' => 'bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq', 'share' => '0.7'],
            ['address' => 'bc1qw508d6qejxtdg4y5r3zarvary0c5xw7kv8f3t4', 'share' => '0.3'],
        ]], $body['wallets']);
        $this->assertArrayNotHasKey('assets', $body);
    }

    public function testReusesALinkCreatedBeforeApiV2WhileItIsOpen(): void
    {
        $this->store->insertLink([
            'invoice_id' => 42, 'link_id' => '3f6c2a1e-8b4d-4c7a-9e21-5d0f7b9a6c13',
            'payment_url' => 'https://noncepay.app/pay/?id=3f6c2a1e-8b4d-4c7a-9e21-5d0f7b9a6c13', 'success_token' => 'old',
            'amount' => '49.9', 'currency' => 'USD', 'tolerance' => '0.5', 'invoice_amount' => '49.9', 'invoice_currency' => 'USD',
            'expires_at' => self::NOW + 86400, 'status' => 'open', 'created_at' => self::NOW - 86400,
        ]);
        $this->assertSame('https://noncepay.app/pay/?id=3f6c2a1e-8b4d-4c7a-9e21-5d0f7b9a6c13', $this->pay($this->gateway())['redirect']);
        $this->assertSame(['https://api.test/link/3f6c2a1e-8b4d-4c7a-9e21-5d0f7b9a6c13/'], $this->fake->calls);
        $html = $this->gateway()->render(['id' => '42', 'link_id' => '3f6c2a1e-8b4d-4c7a-9e21-5d0f7b9a6c13', 'success_token' => 'old'])['html'];
        $this->assertStringContainsString('Payment received', $html);

        $this->fake->responses['/link/'] = [200, json_encode(['status' => 'success', 'link_status' => 'expired'])];
        $this->pay($this->gateway());
        $this->assertSame(1, $this->fake->count('/v2/checkouts'));
    }

    public function testReusesTheOpenLinkOnReload(): void
    {
        $first = $this->pay($this->gateway());
        $second = $this->pay($this->gateway([], self::NOW + 3600));
        $this->assertSame($first, $second);
        $this->assertSame(1, $this->fake->count('/v2/checkouts'));
        $this->assertSame('https://api.test/v2/checkouts/chk_0000000000000000000001', $this->fake->calls[1]);
    }

    public function testCreatesANewLinkWhenTheBalanceChanges(): void
    {
        $this->pay($this->gateway());
        $this->whmcs->invoices[42]['balance'] = '59.90';
        $second = $this->pay($this->gateway(['amount' => '59.90']));
        $this->assertStringEndsWith('000000000002', $second['redirect']);
        $this->assertSame('59.9', $this->fake->body(1)['amount']);
    }

    public function testCreatesANewLinkWhenTheOldOneIsAboutToExpireOrWasDisabled(): void
    {
        $this->pay($this->gateway());
        $this->pay($this->gateway([], self::NOW + 7 * 86400 - 1800));
        $this->assertSame(2, $this->fake->count('/v2/checkouts'));

        $this->fake->responses['/v2/checkouts/'] = [200, json_encode(['object' => 'checkout', 'status' => 'disabled'])];
        $this->pay($this->gateway([], self::NOW + 7 * 86400 - 1800));
        $this->assertSame(3, $this->fake->count('/v2/checkouts'));
    }

    public function testRefusesACurrencyNoncePayCannotPrice(): void
    {
        $html = $this->pay($this->gateway(['currency' => 'XAF']))['html'];
        $this->assertStringContainsString('Invoices in XAF cannot be paid in crypto', $html);
        $this->assertSame([], $this->fake->calls);
    }

    public function testShowsAnErrorWhenMisconfiguredOrTheApiFails(): void
    {
        $html = $this->pay($this->gateway(['address_evm' => '', 'address_tron' => '', 'coins' => '']))['html'];
        $this->assertStringContainsString('not available for this invoice', $html);

        $this->fake->responses['/v2/checkouts'] = [400, json_encode(['error' => ['code' => 'invalid_destination', 'message' => 'Invalid address', 'param' => 'wallets.evm']])];
        $html = $this->pay($this->gateway())['html'];
        $this->assertStringContainsString('temporarily unavailable', $html);
        $this->assertStringContainsString('name="noncepay" value="pay"', $html);
        $this->assertSame('Link creation failed', $this->whmcs->lastStatus());
        $this->assertStringContainsString('invalid_destination: Invalid address (wallets.evm)', end($this->whmcs->logs)['data']['error']);
        $this->assertSame([], $this->store->links);
    }

    public function testIgnoresAPayRequestForAnotherInvoice(): void
    {
        $result = $this->gateway()->render(['id' => '43', 'noncepay' => 'pay']);
        $this->assertArrayHasKey('html', $result);
        $this->assertSame([], $this->fake->calls);
    }

    public function testShowsTheConfirmingNoticeOnlyForTheRightToken(): void
    {
        $this->pay($this->gateway());
        $back = ['id' => '42', 'link_id' => '00000000-0000-4000-8000-000000000001', 'checkout_id' => 'chk_0000000000000000000001'];

        $html = $this->gateway()->render($back + ['success_token' => 'token-1'])['html'];
        $this->assertStringContainsString('Payment received', $html);
        $this->assertSame([], $this->whmcs->payments, 'the redirect never records a payment');

        $html = $this->gateway()->render($back + ['success_token' => 'forged'])['html'];
        $this->assertStringNotContainsString('Payment received', $html);
    }

    public function testEscapesTheRedirectFallback(): void
    {
        $html = $this->gateway()->redirectHtml('https://noncepay.app/pay/?id="><script>');
        $this->assertStringNotContainsString('"><script>', $html);
    }
}
