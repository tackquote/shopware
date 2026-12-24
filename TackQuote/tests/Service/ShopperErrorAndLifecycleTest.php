<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Test\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use TackQuote\TackQuote\Service\QuoteRequestRejectedException;
use TackQuote\TackQuote\Service\TackQuoteApiClient;

/**
 * Lane n10: the shopper error line (G4) and the lifecycle notice (G2).
 *
 * Mutation targets (each must turn this file red, then be restored):
 *   L1  shopperMessage() returns the message for every status      -> testOnlyA400Or422...
 *   L2  the key route's 4xx/5xx rejection loses its status          -> testAKeyRoute422...
 *   L3  notifyLifecycle() drops the capability check                -> testAnOlderTackQuote...
 *   L4  notifyLifecycle() lets a transport error escape             -> testATransportError...
 */
#[CoversClass(TackQuoteApiClient::class)]
#[CoversClass(QuoteRequestRejectedException::class)]
class ShopperErrorAndLifecycleTest extends TestCase
{
    /** @var list<array{method: string, url: string, body: array<string, mixed>, timeout: mixed, max_redirects: mixed}> */
    private array $sent = [];

    /** @param array<string, array{0: int, 1: string}|\Throwable> $routes URL suffix => [status, body] */
    private function client(array $routes): TackQuoteApiClient
    {
        $config = ['tenantSlug' => 'demo', 'apiUrl' => 'http://api:3001/v1', 'apiKey' => 'tk_test'];
        $systemConfig = $this->createStub(SystemConfigService::class);
        $systemConfig->method('get')->willReturnCallback(
            static fn (string $key) => $config[str_replace('TackQuote.config.', '', $key)] ?? null
        );

        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($routes) {
            $this->sent[] = [
                'method' => $method,
                'url' => $url,
                'body' => json_decode($options['body'] ?? '{}', true) ?: [],
                'timeout' => $options['timeout'] ?? null,
                'max_redirects' => $options['max_redirects'] ?? null,
            ];
            foreach ($routes as $suffix => $answer) {
                if (str_ends_with($url, $suffix)) {
                    if ($answer instanceof \Throwable) {
                        return new MockResponse('', ['error' => $answer->getMessage()]);
                    }

                    return new MockResponse($answer[1], ['http_code' => $answer[0], 'response_headers' => ['content-type' => 'application/json']]);
                }
            }

            return new MockResponse('{}', ['http_code' => 500]);
        });

        return new TackQuoteApiClient($http, $systemConfig);
    }

    /** @return iterable<string, array{int, bool}> */
    public static function statuses(): iterable
    {
        yield 'no answer' => [0, false];
        yield '400' => [400, true];
        yield '422' => [422, true];
        yield '401' => [401, false];
        yield '403' => [403, false];
        yield '404' => [404, false];
        yield '500' => [500, false];
        yield '503' => [503, false];
    }

    #[DataProvider('statuses')]
    public function testOnlyA400Or422ReachesTheShopper(int $status, bool $shown): void
    {
        $e = new QuoteRequestRejectedException('Plan limit reached', $status);
        static::assertSame($shown ? 'Plan limit reached' : null, $e->shopperMessage());
    }

    public function testAKeyRoute422KeepsItsStatusAndMessage(): void
    {
        $client = $this->client([
            '/integrations/shopware/quote-requests' => [422, '{"statusCode":422,"message":["Industry is required."]}'],
        ]);
        try {
            $client->submitQuoteRequest(['firstName' => 'Ada', 'email' => 'ada@example.com'], [['name' => 'X', 'quantity' => 1]], '');
            static::fail('expected a rejection');
        } catch (QuoteRequestRejectedException $e) {
            static::assertSame(422, $e->status);
            static::assertSame('Industry is required.', $e->shopperMessage());
        }
    }

    public function testAKeyRoute500IsNotShownToTheShopper(): void
    {
        $client = $this->client([
            '/integrations/shopware/quote-requests' => [500, '{"statusCode":500,"message":"Internal server error"}'],
        ]);
        try {
            $client->submitQuoteRequest(['firstName' => 'Ada', 'email' => 'ada@example.com'], [['name' => 'X', 'quantity' => 1]], '');
            static::fail('expected a rejection');
        } catch (QuoteRequestRejectedException $e) {
            static::assertSame(500, $e->status);
            static::assertNull($e->shopperMessage());
        }
    }

    public function testLifecycleIsSentWithTheVersionAnd3sWhenThePingListsIt(): void
    {
        $client = $this->client([
            '/integrations/shopware/ping' => [200, '{"ok":true,"tenantId":"t","capabilities":["lifecycle"]}'],
            '/integrations/shopware/plugin-lifecycle' => [201, '{"ok":true}'],
        ]);
        static::assertTrue($client->notifyLifecycle('deactivated', '0.6.0'));
        static::assertCount(2, $this->sent);
        static::assertSame('POST', $this->sent[1]['method']);
        static::assertSame(['event' => 'deactivated', 'pluginVersion' => '0.6.0'], $this->sent[1]['body']);
        // Symfony HttpClient normalises the timeout option to a float before the mock sees it.
        static::assertSame(3.0, (float) $this->sent[1]['timeout']);
        static::assertSame(0, $this->sent[1]['max_redirects']);
    }

    public function testAnOlderTackQuoteIsNotSentTheNotice(): void
    {
        $client = $this->client([
            '/integrations/shopware/ping' => [200, '{"ok":true,"tenantId":"t","capabilities":["quotes"]}'],
        ]);
        static::assertFalse($client->notifyLifecycle('activated', '0.6.0'));
        static::assertCount(1, $this->sent);
    }

    public function testATransportErrorNeverEscapes(): void
    {
        $client = $this->client(['/integrations/shopware/ping' => new \RuntimeException('timeout')]);
        static::assertFalse($client->notifyLifecycle('uninstalled'));
    }
}
