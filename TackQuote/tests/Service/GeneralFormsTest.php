<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Test\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use TackQuote\TackQuote\Service\GeneralFormLinks;
use TackQuote\TackQuote\Service\GeneralFormsService;
use TackQuote\TackQuote\Service\TackQuoteApiClient;
use TackQuote\TackQuote\Storefront\Framework\Twig\GeneralFormTwigExtension;

/**
 * TackQuote General forms (0.5.0): the link rules, the list request (asserted on what goes
 * out), the saved list the storefront reads, and the rendered frame.
 *
 * Mutations (applied, red, restored):
 *   S1  isAllowedHost() returns true          -> testTheAcceptRefuseTable
 *   S2  `e.source!==f.contentWindow` removed   -> testTheTwigFunctionRendersTheContractFrame
 *   S3  find() skips the second validate      -> testATamperedSavedLinkRendersNothing
 *   S4  refresh() saves on a failure          -> testAFailureKeepsTheSavedList
 */
#[CoversClass(GeneralFormLinks::class)]
#[CoversClass(GeneralFormsService::class)]
#[CoversClass(GeneralFormTwigExtension::class)]
#[CoversClass(TackQuoteApiClient::class)]
class GeneralFormsTest extends TestCase
{
    private const API = 'https://api.tackquote.com/v1';
    private const OK = 'https://tackquote.com/f/acme/contact-us?embed=1';

    /** @var list<array{method: string, url: string, headers: list<string>}> */
    private array $sent = [];

    /** @var array<string, mixed> */
    private array $config = [];

    /**
     * @return iterable<string, array{0: mixed, 1: string, 2: string}>
     */
    public static function links(): iterable
    {
        $ok = self::OK;
        yield 'issued link' => [$ok, self::API, $ok];
        yield 'host case folded' => ['https://TackQuote.com/f/acme/contact-us?embed=1', self::API, $ok];
        yield 'older workspace slug' => ['https://tackquote.com/f/Old_Slug-2/form1?embed=1', self::API, 'https://tackquote.com/f/Old_Slug-2/form1?embed=1'];
        yield 'http' => ['http://tackquote.com/f/acme/contact-us?embed=1', self::API, ''];
        yield 'other host' => ['https://evil.example/f/acme/contact-us?embed=1', self::API, ''];
        yield 'suffix trick' => ['https://tackquote.com.evil.example/f/acme/contact-us?embed=1', self::API, ''];
        yield 'subdomain when api. derives the host' => ['https://app.tackquote.com/f/acme/contact-us?embed=1', self::API, ''];
        yield 'port' => ['https://tackquote.com:8443/f/acme/contact-us?embed=1', self::API, ''];
        yield 'userinfo' => ['https://u:p@tackquote.com/f/acme/contact-us?embed=1', self::API, ''];
        yield 'fragment' => ['https://tackquote.com/f/acme/contact-us?embed=1#x', self::API, ''];
        yield 'extra query' => ['https://tackquote.com/f/acme/contact-us?embed=1&x=2', self::API, ''];
        yield 'embed=0' => ['https://tackquote.com/f/acme/contact-us?embed=0', self::API, ''];
        yield 'no query' => ['https://tackquote.com/f/acme/contact-us', self::API, ''];
        yield 'trailing slash' => ['https://tackquote.com/f/acme/contact-us/?embed=1', self::API, ''];
        yield 'capital in form slug' => ['https://tackquote.com/f/acme/Contact?embed=1', self::API, ''];
        yield 'extra segment' => ['https://tackquote.com/f/acme/x/y?embed=1', self::API, ''];
        yield 'dot segment' => ['https://tackquote.com/f/../admin?embed=1', self::API, ''];
        yield 'percent escape' => ['https://tackquote.com/f/acme/contact%2Dus?embed=1', self::API, ''];
        yield 'newline' => [$ok . "\n", self::API, ''];
        yield 'backslash' => ['https://tackquote.com\\@evil.example/f/acme/contact-us?embed=1', self::API, ''];
        yield 'one slash' => ['https:/tackquote.com/f/acme/contact-us?embed=1', self::API, ''];
        yield 'scheme-relative' => ['//tackquote.com/f/acme/contact-us?embed=1', self::API, ''];
        yield 'javascript' => ['javascript:alert(1)//tackquote.com/f/a/b?embed=1', self::API, ''];
        yield 'form slug over 120' => ['https://tackquote.com/f/acme/' . str_repeat('a', 121) . '?embed=1', self::API, ''];
        yield 'not a string' => [['x'], self::API, ''];
        yield 'self-hosted website' => ['https://example.org/f/acme/contact-us?embed=1', 'https://api.example.org/v1', 'https://example.org/f/acme/contact-us?embed=1'];
        yield 'tackquote.com under a self-hosted API' => [$ok, 'https://api.example.org/v1', ''];
        yield 'fallback: tackquote.com' => [$ok, 'http://localhost:3001/v1', $ok];
        yield 'fallback: lookalike' => ['https://nottackquote.com/f/acme/contact-us?embed=1', 'http://localhost:3001/v1', ''];
    }

    #[DataProvider('links')]
    public function testTheAcceptRefuseTable(mixed $url, string $api, string $expected): void
    {
        static::assertSame($expected, GeneralFormLinks::validateEmbedUrl($url, $api));
    }

    private function service(int $status, string $body): GeneralFormsService
    {
        $this->config += ['apiUrl' => self::API, 'apiKey' => 'tq_key'];
        $systemConfig = $this->createStub(SystemConfigService::class);
        $systemConfig->method('get')->willReturnCallback(fn (string $key) => $this->config[str_replace('TackQuote.config.', '', $key)] ?? null);
        $systemConfig->method('set')->willReturnCallback(function (string $key, mixed $value): void {
            $this->config[str_replace('TackQuote.config.', '', $key)] = $value;
        });
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($status, $body) {
            $this->sent[] = ['method' => $method, 'url' => $url, 'headers' => $options['headers'] ?? [], 'max_redirects' => $options['max_redirects'] ?? null];

            return new MockResponse($body, ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']]);
        });

        return new GeneralFormsService(new TackQuoteApiClient($http, $systemConfig), $systemConfig);
    }

    private function listBody(): string
    {
        return (string) json_encode(['forms' => [
            ['id' => '0F8FAD5B-D9CB-469F-A165-70867728950E', 'name' => 'Contact <b>us</b>', 'slug' => 'contact-us', 'embedUrl' => self::OK],
            ['id' => '7c9e6679-7425-40de-944b-e07fc1f90ae7', 'name' => 'Bad', 'embedUrl' => 'https://evil.example/f/acme/x?embed=1'],
            'junk',
        ]]);
    }

    public function testTheListIsAskedWithTheApiKeyAndSavedCleaned(): void
    {
        $service = $this->service(200, $this->listBody());
        $result = $service->refresh();

        static::assertTrue($result['ok']);
        static::assertCount(1, $this->sent);
        static::assertSame('GET', $this->sent[0]['method']);
        static::assertSame(self::API . '/integrations/shopware/general-forms', $this->sent[0]['url']);
        static::assertContains('X-API-Key: tq_key', $this->sent[0]['headers']);
        static::assertSame(0, $this->sent[0]['max_redirects'], 'the API key must never follow a redirect');
        static::assertSame([[
            'id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'name' => 'Contact us', 'slug' => 'contact-us', 'embedUrl' => self::OK,
        ]], $result['forms']);
        static::assertSame($result['forms'], json_decode((string) $this->config['generalForms'], true));
        static::assertSame(self::OK, $service->find('contact-us')['embedUrl'] ?? null);
    }

    public function testPingNeverFollowsARedirectWithTheKey(): void
    {
        $seen = null;
        $systemConfig = $this->createStub(SystemConfigService::class);
        $systemConfig->method('get')->willReturnCallback(static fn (string $key) => ['TackQuote.config.apiKey' => 'tq_key', 'TackQuote.config.apiUrl' => self::API][$key] ?? null);
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$seen) {
            $seen = $options['max_redirects'] ?? null;

            return new MockResponse('{"ok":true,"tenantId":"t"}', ['http_code' => 200]);
        });
        (new TackQuoteApiClient($http, $systemConfig))->ping();
        static::assertSame(0, $seen);
    }

    public function testAFailureKeepsTheSavedList(): void
    {
        $this->config['generalForms'] = (string) json_encode([['id' => 'x', 'name' => 'Kept', 'slug' => 'contact-us', 'embedUrl' => self::OK]]);
        $service = $this->service(401, '{"statusCode":401}');
        $result = $service->refresh();

        static::assertFalse($result['ok']);
        static::assertSame('TackQuote rejected this API key.', $result['error'] ?? null);
        static::assertSame('Kept', $result['forms'][0]['name']);
        static::assertNotNull($service->find('contact-us'));
        static::assertStringContainsString('does not list General forms yet', $this->service(404, '{}')->refresh()['error'] ?? '');
        static::assertFalse($this->service(200, '{"unexpected":true}')->refresh()['ok']);
    }

    public function testNoApiKeySendsNothing(): void
    {
        $this->config['apiKey'] = null;
        static::assertFalse($this->service(200, $this->listBody())->refresh()['ok']);
        static::assertSame([], $this->sent);
    }

    public function testATamperedSavedLinkRendersNothing(): void
    {
        $this->config['generalForms'] = (string) json_encode([['name' => 'x', 'slug' => 'contact-us', 'embedUrl' => 'https://evil.example/f/acme/contact-us?embed=1']]);
        $service = $this->service(200, '{}');
        static::assertNull($service->find('contact-us'));
        $this->config['generalForms'] = (string) json_encode([['name' => 'x', 'slug' => 'contact-us', 'embedUrl' => self::OK]]);
        static::assertNull($service->find('other'));
        static::assertNull($service->find("contact-us'"));
        $this->config['apiUrl'] = 'https://api.example.org/v1';
        static::assertNull($service->find('contact-us'), 'a link that no longer passes under the current API URL');
    }

    public function testTheTwigFunctionRendersTheContractFrame(): void
    {
        $this->config['generalForms'] = (string) json_encode([['name' => 'Trade "quote" <b>', 'slug' => 'contact-us', 'embedUrl' => self::OK]]);
        $stack = new RequestStack();
        $stack->push(new Request());
        $twig = new GeneralFormTwigExtension($stack, $this->service(200, '{}'));
        $html = $twig->render('contact-us');

        static::assertStringContainsString('src="https://tackquote.com/f/acme/contact-us?embed=1"', $html);
        static::assertMatchesRegularExpression('/id="tackquote-form-contact-us-[0-9a-f]{8}"/', $html);
        static::assertStringContainsString('title="Trade &quot;quote&quot; &lt;b&gt;"', $html);
        static::assertStringContainsString('sandbox="allow-scripts allow-forms allow-same-origin allow-popups"', $html);
        static::assertStringContainsString('referrerpolicy="strict-origin-when-cross-origin"', $html);
        static::assertStringContainsString('loading="lazy"', $html);
        foreach (['o="https:\/\/tackquote.com"', 'e.origin!==o', 'e.source!==f.contentWindow', 'd.type!=="tackquote:form-height"',
            'typeof h!=="number"||!isFinite(h)', 'Math.min(10000,Math.max(100,'] as $needle) {
            static::assertStringContainsString($needle, $html);
        }
        // The 640 px starting min-height is lifted by the first valid height message, after
        // every check, so a short form or its sent state can shrink below it.
        $reset = strpos($html, 'f.style.minHeight="0";f.style.height=Math.min(10000,Math.max(100,');
        static::assertNotFalse($reset, 'the listener lifts the starting min-height');
        static::assertGreaterThan(strpos($html, 'typeof h!=="number"||!isFinite(h)'), $reset);
        static::assertGreaterThan(strpos($html, 'e.source!==f.contentWindow'), $reset);
        static::assertSame('', $twig->render('missing'));
        static::assertSame('tackquote_form', $twig->getFunctions()[0]->getName());
        static::assertStringContainsString('<script>', $html, 'no nonce attribute without a request nonce');
    }

    public function testTheListenerCarriesTheRequestCspNonce(): void
    {
        $this->config['generalForms'] = (string) json_encode([['name' => 'x', 'slug' => 'contact-us', 'embedUrl' => self::OK]]);
        $request = new Request();
        $request->attributes->set('_cspNonce', 'abc123+/=');
        $stack = new RequestStack();
        $stack->push($request);
        $html = (new GeneralFormTwigExtension($stack, $this->service(200, '{}')))->render('contact-us');
        static::assertStringContainsString('<script nonce="abc123+/=">', $html);

        // A sub-request without the attribute: the main request's nonce is used.
        $sub = new RequestStack();
        $sub->push($request);
        $sub->push(new Request());
        static::assertStringContainsString('<script nonce="abc123+/=">', (new GeneralFormTwigExtension($sub, $this->service(200, '{}')))->render('contact-us'));

        $bad = new Request();
        $bad->attributes->set('_cspNonce', '"><img>');
        $stack2 = new RequestStack();
        $stack2->push($bad);
        static::assertStringContainsString('<script>', (new GeneralFormTwigExtension($stack2, $this->service(200, '{}')))->render('contact-us'));
    }
}
