<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Test\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use TackQuote\TackQuote\Service\QuoteRequestRejectedException;
use TackQuote\TackQuote\Service\TackQuoteApiClient;

/**
 * Lane n10: the shopper error line (G4) and the lifecycle notice (G2).
 *
 * Mutation targets (each must turn this file red, then be restored):
 *   L1  shopperMessage(): drop the status check                     -> testOnlyA400Or422...
 *       shopperMessage(): drop `$fields !== [] ||`, or return
 *       $message at the end                                         -> testRawTextIsNeverShown
 *   L2  the client loses the status, the fields or the logged text  -> testARefusalKeepsItsFields...
 *   L5  QuoteRequestController: show $e->getMessage()               -> QuoteRequestControllerLogicTest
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
    private function client(array $routes, ?LoggerInterface $logger = null, string $apiKey = 'tk_test'): TackQuoteApiClient
    {
        $config = ['tenantSlug' => 'demo', 'apiUrl' => 'http://api:3001/v1', 'apiKey' => $apiKey];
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

        return new TackQuoteApiClient($http, $systemConfig, $logger);
    }

    /** The English sentences the shop really has. */
    private static function trans(string $snippet, array $parameters): string
    {
        static $texts;
        $texts ??= json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/src/Resources/snippet/en_GB/storefront.en-GB.json'), true);
        $text = $texts;
        foreach (explode('.', $snippet) as $key) {
            $text = $text[$key];
        }

        return strtr($text, $parameters);
    }

    /** @param list<string> $fields */
    private static function shown(string $message, int $status = 400, array $fields = []): string
    {
        return (new QuoteRequestRejectedException($message, $status, fields: $fields))->shopperMessage(self::trans(...));
    }

    private const GENERAL = 'We could not send your quote request right now. Please try again later or contact the store.';

    #[DataProvider('otherStatuses')]
    public function testOnlyA400Or422SaysMore(int $status): void
    {
        static::assertSame(self::GENERAL, self::shown('Industry is required.', $status, ['email']));
    }

    /** @return iterable<array{int}> */
    public static function otherStatuses(): iterable
    {
        foreach ([0, 401, 403, 404, 500, 503] as $status) {
            yield [$status];
        }
    }

    public function testTheFieldsAreNamedAsOnTheForm(): void
    {
        static::assertSame('A valid email address is required.', self::shown('x', 400, ['note', 'buyerEmail']));
        static::assertSame('A valid email address is required.', self::shown('x', 422, ['email']));
        static::assertSame(
            'Please check these details. They may be missing, too long or not valid: First name, Company, Message, Details the store asks for.',
            self::shown('x', 422, ['customFields.a', 'note', 'message', 'lineItems.0.name', 'companyName', 'company', 'firstName'])
        );
    }

    public function testRawTextIsNeverShown(): void
    {
        static::assertSame(self::GENERAL, self::shown('The widget is required.', 400, ['items']));
        static::assertSame(self::GENERAL, self::shown('The widget is required.', 400, ['']));
        foreach (['buyerEmail is required', 'Invalid tenant', 'Plan limit reached', '', str_repeat('Industry is required. ', 60)] as $message) {
            static::assertSame(self::GENERAL, self::shown($message));
        }
    }

    public function testWhatTheSellerAsksForIsShown(): void
    {
        foreach (['Industry is required.', 'Industry is required. Terms must be accepted.', 'Size must be one of: 1, 2.5.'] as $message) {
            static::assertSame($message, self::shown($message));
        }
        static::assertSame(
            'This store sells to businesses only. Please enter your company name.',
            self::shown('A company name is required to register, this store sells to businesses only.')
        );
        static::assertStringStartsWith(
            'Please use your company email address.',
            self::shown('Please register with your company email address. Personal and temporary email providers are not accepted for company accounts.')
        );
    }

    public function testEveryLanguageHasEverySentence(): void
    {
        $keys = [];
        foreach (['en_GB/storefront.en-GB', 'de_DE/storefront.de-DE'] as $file) {
            $texts = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/src/Resources/snippet/' . $file . '.json'), true);
            $keys[] = [array_keys($texts['tackQuote']['message']), array_keys($texts['tackQuote']['form'])];
            static::assertStringContainsString('%fields%', $texts['tackQuote']['message']['checkFields']);
        }
        static::assertSame($keys[0], $keys[1]);
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function answers(): iterable
    {
        $raw = '"message":["buyerEmail must be an email","lineItems.0.name must be shorter than or equal to 500 characters"]';

        yield 'named' => ['{' . $raw . ',"fields":[{"field":"note","message":"x"}]}', 'buyerEmail must be an email, lineItems.0.name must', ['note']];
        yield 'an older TackQuote' => ['{' . $raw . '}', 'buyerEmail must be an email, lineItems.0.name must', ['buyerEmail', 'lineItems.0.name']];
        yield 'a sentence' => ['{"message":"Industry is required."}', 'Industry is required.', []];
    }

    /** @param list<string> $fields */
    #[DataProvider('answers')]
    public function testARefusalKeepsItsFieldsAndTheLogHasTheOriginal(string $body, string $logged, array $fields): void
    {
        foreach (['tk_test' => '/integrations/shopware/quote-requests', '' => '/widget/quote-request'] as $key => $route) {
            $logger = new class extends \Psr\Log\AbstractLogger {
                public string $text = '';

                public function log($level, string|\Stringable $message, array $context = []): void
                {
                    $this->text .= json_encode($context);
                }
            };
            try {
                $this->client([$route => [422, $body]], $logger, (string) $key)
                    ->submitQuoteRequest(['firstName' => 'Ada', 'email' => 'ada@example.com'], [['name' => 'X', 'quantity' => 1]], '');
                static::fail('expected a rejection');
            } catch (QuoteRequestRejectedException $e) {
                static::assertSame(422, $e->status);
                static::assertSame($fields, $e->fields);
                static::assertStringStartsWith($logged, $e->getMessage());
            }
            static::assertStringContainsString(explode(',', $logged)[0], $logger->text, $route);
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
