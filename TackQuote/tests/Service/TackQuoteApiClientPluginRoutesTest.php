<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Test\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use TackQuote\TackQuote\Service\TackQuoteApiClient;

/**
 * 0.6.0: the API-key quote route and the order push.
 *
 * Mutation targets (each must turn this file red, then be restored):
 *   P1  the 404 fallback removed (`return null` -> throw)          -> testFallsBackOn...
 *   P2  fallback also on a 500                                      -> testA500IsThrown...
 *   P3  `productId` no longer stripped before the widget endpoint   -> testWidgetPathDrops...
 *   P4  a 2xx with no quote number reported as success              -> testA2xxWithout...
 *   P5  pushOrder treats a 200 without `received: true` as ok       -> testPushOrderNeeds...
 *   P6  the key route follows redirects                             -> testKeyRouteNever...
 */
#[CoversClass(TackQuoteApiClient::class)]
class TackQuoteApiClientPluginRoutesTest extends TestCase
{
    /** @var list<array{method: string, url: string, body: array<string, mixed>, headers: list<string>, max_redirects: mixed}> */
    private array $sent = [];

    /**
     * @param array<string, mixed>                       $config
     * @param array<string, array{0: int, 1: string}>    $routes URL suffix => [status, body]
     */
    private function client(array $config, array $routes): TackQuoteApiClient
    {
        $config += ['tenantSlug' => 'demo', 'apiUrl' => 'http://api:3001/v1'];
        $systemConfig = $this->createStub(SystemConfigService::class);
        $systemConfig->method('get')->willReturnCallback(
            static fn (string $key) => $config[str_replace('TackQuote.config.', '', $key)] ?? null
        );

        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($routes) {
            $this->sent[] = [
                'method' => $method,
                'url' => $url,
                'body' => json_decode($options['body'] ?? '{}', true) ?: [],
                'headers' => $options['headers'] ?? [],
                'max_redirects' => $options['max_redirects'] ?? null,
            ];
            foreach ($routes as $suffix => [$status, $body]) {
                if (str_ends_with($url, $suffix)) {
                    return new MockResponse($body, [
                        'http_code' => $status,
                        'response_headers' => ['content-type' => 'application/json'],
                    ]);
                }
            }

            return new MockResponse('{}', ['http_code' => 500]);
        });

        return new TackQuoteApiClient($http, $systemConfig);
    }

    /** @return array<int, array<string, mixed>> */
    private static function items(): array
    {
        return [[
            'name' => 'Enormous Copper Car',
            'sku' => 'SW10001',
            'quantity' => 40,
            'unitPrice' => 900.29,
            'productUrl' => 'https://shop.example.test/p/1',
            'productId' => '0123456789abcdef0123456789abcdef',
        ]];
    }

    /** @return array<string, string> */
    private static function buyer(): array
    {
        return ['firstName' => 'Ada', 'lastName' => 'L', 'email' => 'ada@example.com', 'company' => 'Acme'];
    }

    public function testWithAKeyTheQuoteGoesToTheShopwareRouteOnTheSharedContract(): void
    {
        $client = $this->client(['apiKey' => 'tk_test'], [
            '/integrations/shopware/quote-requests' => [201, '{"id":"q1","quoteNumber":"Q-000007","portalUrl":"https://portal.example.test/x","awaitingApproval":false}'],
        ]);

        $result = $client->submitQuoteRequest(self::buyer(), self::items(), 'hello', null, 'eur');

        static::assertCount(1, $this->sent);
        static::assertSame('http://api:3001/v1/integrations/shopware/quote-requests', $this->sent[0]['url']);
        $body = $this->sent[0]['body'];
        static::assertSame('ada@example.com', $body['buyerEmail']);
        static::assertSame('Acme', $body['companyName']);
        static::assertSame('hello', $body['note']);
        static::assertSame('EUR', $body['currency']);
        static::assertSame(
            [['name' => 'Enormous Copper Car', 'quantity' => 40, 'sku' => 'SW10001', 'unitPrice' => 900.29, 'externalProductId' => '0123456789abcdef0123456789abcdef']],
            $body['lineItems']
        );
        static::assertSame(['success' => true, 'quoteNumber' => 'Q-000007', 'portalUrl' => 'https://portal.example.test/x', 'awaitingApproval' => false], $result);
    }

    public function testKeyRouteNeverFollowsARedirect(): void
    {
        $client = $this->client(['apiKey' => 'tk_test'], [
            '/integrations/shopware/quote-requests' => [201, '{"quoteNumber":"Q-1"}'],
        ]);
        $client->submitQuoteRequest(self::buyer(), self::items(), '', null, 'EUR');
        static::assertSame(0, $this->sent[0]['max_redirects']);
    }

    /** @return iterable<string, array{int}> */
    public static function fallbackStatuses(): iterable
    {
        yield 'older TackQuote (404)' => [404];
        yield 'key rejected (401)' => [401];
        yield 'key lacks the scope (403)' => [403];
    }

    #[DataProvider('fallbackStatuses')]
    public function testFallsBackToTheWidgetEndpoint(int $status): void
    {
        $client = $this->client(['apiKey' => 'tk_test'], [
            '/integrations/shopware/quote-requests' => [$status, '{}'],
            '/widget/quote-request' => [200, '{"success":true,"quoteNumber":"TK-2026-000001"}'],
        ]);

        $result = $client->submitQuoteRequest(self::buyer(), self::items(), '', null, 'EUR');

        static::assertCount(2, $this->sent);
        static::assertStringEndsWith('/widget/quote-request', $this->sent[1]['url']);
        static::assertSame('TK-2026-000001', $result['quoteNumber']);
    }

    public function testWidgetPathDropsProductIdItDoesNotList(): void
    {
        $client = $this->client([], [
            '/widget/quote-request' => [200, '{"success":true,"quoteNumber":"TK-1"}'],
        ]);
        $client->submitQuoteRequest(self::buyer(), self::items(), '', null, 'EUR');

        static::assertCount(1, $this->sent, 'no API key: the key route is not called');
        static::assertArrayNotHasKey('productId', $this->sent[0]['body']['items'][0]);
        static::assertSame('SW10001', $this->sent[0]['body']['items'][0]['sku']);
    }

    public function testA500IsThrownNotRetriedOnTheWidget(): void
    {
        $client = $this->client(['apiKey' => 'tk_test'], [
            '/integrations/shopware/quote-requests' => [500, '{}'],
            '/widget/quote-request' => [200, '{"success":true,"quoteNumber":"TK-1"}'],
        ]);
        try {
            $client->submitQuoteRequest(self::buyer(), self::items(), '', null, 'EUR');
            static::fail('a 500 must not be reported as a quote');
        } catch (\RuntimeException) {
            static::assertCount(1, $this->sent, 'a second quote must not be created on the widget');
        }
    }

    public function testA2xxWithoutAQuoteNumberIsNotSuccess(): void
    {
        $client = $this->client(['apiKey' => 'tk_test'], [
            '/integrations/shopware/quote-requests' => [200, '{"id":"q1"}'],
        ]);
        $this->expectException(\RuntimeException::class);
        $client->submitQuoteRequest(self::buyer(), self::items(), '', null, 'EUR');
    }

    public function testPushOrderPostsTheOrderWithTheKey(): void
    {
        $client = $this->client(['apiKey' => 'tk_test'], [
            '/integrations/shopware/order-sync' => [201, '{"received":true,"orderId":"o1"}'],
        ]);
        $result = $client->pushOrder(['externalOrderId' => 'abc', 'total' => 10.0]);

        static::assertSame(['ok' => true, 'status' => 201, 'orderId' => 'o1'], $result);
        static::assertSame('http://api:3001/v1/integrations/shopware/order-sync', $this->sent[0]['url']);
        static::assertSame(['externalOrderId' => 'abc', 'total' => 10.0], $this->sent[0]['body']);
        static::assertSame(0, $this->sent[0]['max_redirects']);
    }

    public function testPushOrderNeedsReceivedTrue(): void
    {
        $client = $this->client(['apiKey' => 'tk_test'], [
            '/integrations/shopware/order-sync' => [200, '{"ok":true}'],
        ]);
        static::assertFalse($client->pushOrder(['externalOrderId' => 'abc'])['ok']);
    }

    public function testPushOrderWithoutAKeySendsNothing(): void
    {
        $client = $this->client([], []);
        static::assertFalse($client->pushOrder(['externalOrderId' => 'abc'])['ok']);
        static::assertSame([], $this->sent);
    }
}
