<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Test\Subscriber;

use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\System\SystemConfig\Util\ConfigReader;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use TackQuote\TackQuote\Service\TackQuoteApiClient;
use TackQuote\TackQuote\Subscriber\NewKeyNoticeSubscriber;

/** The settings page as Shopware's own reader makes it from config.xml, with and without the notice. */
class NewKeyNoticeSubscriberTest extends TestCase
{
    private const ROUTE = 'api.action.core.system-config';
    private const NEEDS_KEY = ['ok' => true, 'capabilities' => ['lifecycle', 'option_grid_needs_key']];

    private int $pings = 0;

    public function testTheSellerIsToldToCreateANewKeyInBothLanguages(): void
    {
        $before = $this->labels($this->page());
        foreach ([self::ROUTE, self::ROUTE . '.get-schema'] as $route) {
            foreach ([$this->page(), [['title' => null, 'cards' => $this->page()]]] as $page) {
                $after = $this->labels($this->open($page, self::NEEDS_KEY, $route));
                foreach (NewKeyNoticeSubscriber::NOTICES as $field => $texts) {
                    foreach (['en-GB', 'de-DE'] as $locale) {
                        self::assertSame($before[$field][$locale] . '. ' . $texts[$locale], $after[$field][$locale]);
                        unset($after[$field][$locale]);
                    }
                    self::assertSame([], $after[$field]);
                }
                self::assertEquals(array_diff_key($before, NewKeyNoticeSubscriber::NOTICES), array_filter($after), 'Every other field keeps its label.');
            }
        }
    }

    public function testNothingIsSaidUnlessTackQuoteAsksForANewKey(): void
    {
        $page = $this->page();
        $same = (new JsonResponse($page))->getContent();
        foreach ([['ok' => true, 'capabilities' => ['option_grid']], ['ok' => true, 'capabilities' => []], ['ok' => true], null] as $ping) {
            self::assertSame($same, $this->answer($page, $ping, self::ROUTE)->getContent());
        }
    }

    public function testOtherPagesAreLeftAloneAndCostNoCall(): void
    {
        $page = $this->page();
        $same = (new JsonResponse($page))->getContent();
        foreach ([
            [self::ROUTE, 'core.basicInformation', 200, 'key'],
            [self::ROUTE . '.value', 'TackQuote.config', 200, 'key'],
            [self::ROUTE, 'TackQuote.config', 403, 'key'],
            [self::ROUTE, 'TackQuote.config', 200, ''],
        ] as [$route, $domain, $status, $key]) {
            self::assertSame($same, $this->answer($page, self::NEEDS_KEY, $route, $domain, $status, $key)->getContent());
        }
        self::assertSame(0, $this->pings);
    }

    public function testTheSettingsNameEveryPermissionInPlainWords(): void
    {
        $help = [];
        foreach ($this->page() as $card) {
            foreach ($card['elements'] as $field) {
                $help[$field['name']] = $field['config']['helpText'] ?? [];
            }
        }
        $notice = NewKeyNoticeSubscriber::NOTICES;
        foreach (['en-GB', 'de-DE'] as $locale) {
            foreach ([$help['TackQuote.config.apiKey'][$locale], $notice['TackQuote.config.apiKey'][$locale]] as $text) {
                foreach (['quotes:write', 'orders:write', 'storefront:read'] as $permission) {
                    self::assertStringContainsString($permission, $text);
                }
            }
            self::assertStringContainsString('storefront:read', $help['TackQuote.config.optionGrid'][$locale]);
            foreach ([$help['TackQuote.config.optionGrid'][$locale], ...array_column($notice, $locale)] as $text) {
                self::assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}]/u', $text);
            }
        }
    }

    public function testShopwareCallsIt(): void
    {
        self::assertSame([KernelEvents::RESPONSE => 'onResponse'], NewKeyNoticeSubscriber::getSubscribedEvents());
        $xml = simplexml_load_file(__DIR__ . '/../../src/Resources/config/services.xml');
        self::assertNotFalse($xml);
        $xml->registerXPathNamespace('s', 'http://symfony.com/schema/dic/services');
        self::assertCount(1, $xml->xpath("//s:service[@id='" . NewKeyNoticeSubscriber::class . "']/s:tag[@name='kernel.event_subscriber']") ?: []);
    }

    /** @return list<array<string, mixed>> The cards, as ConfigurationService::getConfiguration answers them. */
    private function page(): array
    {
        $read = (new ConfigReader())->read(__DIR__ . '/../../src/Resources/config/config.xml');
        $cards = isset($read[0]['cards']) ? array_merge(...array_column($read, 'cards')) : $read;
        foreach ($cards as &$card) {
            foreach ($card['elements'] as &$field) {
                $config = $field;
                unset($config['name'], $config['type']);
                $field = ['name' => 'TackQuote.config.' . $field['name'], 'type' => $field['type'] ?? null, 'config' => $config];
            }
            unset($field);
        }

        return $cards;
    }

    /**
     * @param array<mixed> $page
     *
     * @return array<string, array<string, string>>
     */
    private function labels(array $page): array
    {
        $labels = [];
        foreach (isset($page[0]['cards']) ? $page[0]['cards'] : $page as $card) {
            foreach ($card['elements'] as $field) {
                $labels[$field['name']] = $field['config']['label'];
            }
        }

        return $labels;
    }

    /**
     * @param array<mixed>              $page
     * @param array<string, mixed>|null $ping
     *
     * @return array<mixed>
     */
    private function open(array $page, ?array $ping, string $route): array
    {
        return json_decode((string) $this->answer($page, $ping, $route)->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<mixed>              $page
     * @param array<string, mixed>|null $ping Null: TackQuote does not answer.
     */
    private function answer(array $page, ?array $ping, string $route, string $domain = 'TackQuote.config', int $status = 200, string $key = 'key'): JsonResponse
    {
        $settings = $this->createStub(SystemConfigService::class);
        $settings->method('get')->willReturnCallback(static fn (string $name): ?string => [
            'TackQuote.config.apiKey' => $key, 'TackQuote.config.apiUrl' => 'https://tack.test/v1',
        ][$name] ?? null);
        $http = new MockHttpClient(function () use ($ping): MockResponse {
            ++$this->pings;

            return new MockResponse($ping === null ? '' : json_encode($ping, \JSON_THROW_ON_ERROR), ['http_code' => $ping === null ? 503 : 200]);
        });
        $request = new Request(['domain' => $domain]);
        $request->attributes->set('_route', $route);
        $response = new JsonResponse($page, $status);
        (new NewKeyNoticeSubscriber(new TackQuoteApiClient($http, $settings)))->onResponse(
            new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response)
        );

        return $response;
    }
}
