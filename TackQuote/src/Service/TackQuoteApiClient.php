<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Service;

use Psr\Log\LoggerInterface;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Talks to the TackQuote API on behalf of this Shopware store.
 *
 * Today only one inbound endpoint is generic/public enough for a storefront
 * plugin to call without a full API-key-authenticated integration:
 *
 *   POST {apiUrl}/widget/quote-request
 *   Body: { tenantSlug, firstName, lastName, email, company, phone, message, currency?, items[] }
 *
 * (see apps/api/src/modules/quotes/widget.controller.ts — @Public(), no auth,
 * resolves the tenant by `tenantSlug`). It is the same endpoint the generic
 * `tack-widget.js` snippet uses on any storefront, and it creates a real
 * draft Quote + Buyer in TackQuote.
 *
 * Since 0.6.0, when an API key is configured, a quote request goes FIRST to the
 * API-key route `POST {apiUrl}/integrations/shopware/quote-requests` (labels the quote
 * as coming from Shopware, registers the buyer under the seller's policy, returns a
 * portal link), and placed / paid orders are pushed to
 * `POST {apiUrl}/integrations/shopware/order-sync`. A TackQuote server older than those
 * routes answers 404; the request then falls back to the public widget endpoint above,
 * so the storefront button keeps working against any server version.
 */
class TackQuoteApiClient
{
    private const CONFIG_DOMAIN = 'TackQuote.config.';

    /**
     * Last-resort fallback only. The authoritative default is the <defaultValue> on the
     * apiUrl field in Resources/config/config.xml, which Shopware applies on install;
     * this covers the case where the setting has been explicitly blanked. Kept as a
     * named constant so the duplication is visible — if you change one, change both.
     */
    private const DEFAULT_API_URL = 'https://api.tackquote.com/v1';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly SystemConfigService $systemConfig,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function getApiUrl(?string $salesChannelId = null): string
    {
        $url = (string) ($this->systemConfig->get(self::CONFIG_DOMAIN . 'apiUrl', $salesChannelId) ?? '');
        $url = $url !== '' ? $url : self::DEFAULT_API_URL;

        return rtrim($url, '/');
    }

    public function getTenantSlug(?string $salesChannelId = null): ?string
    {
        $slug = $this->systemConfig->get(self::CONFIG_DOMAIN . 'tenantSlug', $salesChannelId);

        return $slug !== null && $slug !== '' ? (string) $slug : null;
    }

    public function getApiKey(?string $salesChannelId = null): ?string
    {
        $key = $this->systemConfig->get(self::CONFIG_DOMAIN . 'apiKey', $salesChannelId);

        return $key !== null && $key !== '' ? (string) $key : null;
    }

    // NOTE: there is deliberately no isButtonEnabled()/getButtonLabel() here. Both
    // existed, were called from nowhere, and re-read `enableButton` / `buttonLabel` with
    // their own hardcoded PHP defaults — while the Twig template reads the same two
    // settings straight from config(). That is two sources of truth for one setting, and
    // the PHP copy would silently disagree the moment config.xml's default changed.

    /**
     * Verify the stored API key against TackQuote (GitHub #330).
     *
     * WHY THIS EXISTS: `getApiKey()` had no consumer. The plugin config asked the
     * merchant to paste a TackQuote API key and then never read it — a field that
     * looks like a working credential and is decoration. The storefront quote
     * button was never fake (it posts to the PUBLIC tenant-slug widget endpoint
     * and still does, unchanged), but the key itself did nothing.
     *
     * Hits `GET {apiUrl}/integrations/shopware/ping`, the API-key-authenticated
     * route added alongside this, which mirrors the proven OpenCart/Woo/Magento
     * plugin pings. Returns the resolved tenant id so the merchant can tell a key
     * for the WRONG account from a valid one — `ok: true` alone cannot.
     *
     * Returns a structured result rather than throwing: this is called from a
     * settings screen, where "could not reach" and "key rejected" are different
     * messages a merchant can act on, and an exception would surface as neither.
     *
     * @return array{ok: bool, tenantId?: string, error?: string}
     */
    public function ping(?string $salesChannelId = null): array
    {
        $apiKey = $this->getApiKey($salesChannelId);
        if ($apiKey === null) {
            return ['ok' => false, 'error' => 'No TackQuote API key is configured.'];
        }

        try {
            $response = $this->httpClient->request(
                'GET',
                $this->getApiUrl($salesChannelId) . '/integrations/shopware/ping',
                [
                    'headers' => [
                        'X-API-Key' => $apiKey,
                        'Accept' => 'application/json',
                    ],
                    'timeout' => 10,
                    // Never follow a redirect: it would carry the API key to another address.
                    'max_redirects' => 0,
                ]
            );

            $status = $response->getStatusCode();
            if ($status === 401 || $status === 403) {
                return ['ok' => false, 'error' => 'TackQuote rejected this API key.'];
            }
            if ($status >= 400) {
                // Deliberately does NOT echo the response body: it can carry
                // request context, and this string reaches the admin UI and logs.
                return ['ok' => false, 'error' => sprintf('TackQuote returned HTTP %d.', $status)];
            }

            $payload = $response->toArray(false);
            $tenantId = isset($payload['tenantId']) ? (string) $payload['tenantId'] : null;
            if (($payload['ok'] ?? false) !== true || $tenantId === null || $tenantId === '') {
                // A 200 without a tenant is not a working key. Refusing here keeps
                // this from becoming the "HTTP 200, nothing happened" shape.
                return ['ok' => false, 'error' => 'TackQuote responded without a tenant; the key may be invalid.'];
            }

            return ['ok' => true, 'tenantId' => $tenantId];
        } catch (TransportExceptionInterface $e) {
            return ['ok' => false, 'error' => 'Could not reach TackQuote. Check the API URL, DNS and TLS.'];
        }
    }

    /**
     * The seller's TackQuote General forms (0.5.0): `{forms: [{id, name, slug, embedUrl}]}`.
     *
     * `GET {apiUrl}/integrations/shopware/general-forms` with the same `X-API-Key` header as
     * ping(), checked against TackQuote's live route.
     * Called only by GeneralFormsService::refresh() (the `tackquote:general-forms:refresh`
     * console command), never on a shopper's request.
     *
     * @return array{ok: bool, status: int, data?: array<mixed>, error?: string}
     */
    public function getGeneralForms(?string $salesChannelId = null): array
    {
        $apiKey = $this->getApiKey($salesChannelId);
        if ($apiKey === null) {
            return ['ok' => false, 'status' => 0, 'error' => 'No TackQuote API key is configured.'];
        }

        try {
            $response = $this->httpClient->request(
                'GET',
                $this->getApiUrl($salesChannelId) . '/integrations/shopware/general-forms',
                [
                    'headers' => [
                        'X-API-Key' => $apiKey,
                        'Accept' => 'application/json',
                    ],
                    'timeout' => 10,
                    // Never follow a redirect: it would carry the API key to another address.
                    'max_redirects' => 0,
                ]
            );

            $status = $response->getStatusCode();
            if ($status === 401 || $status === 403) {
                return ['ok' => false, 'status' => $status, 'error' => 'TackQuote rejected this API key.'];
            }
            if ($status === 404) {
                return ['ok' => false, 'status' => $status, 'error' => 'This TackQuote server does not list General forms yet. Try again after TackQuote is updated.'];
            }
            if ($status >= 400) {
                return ['ok' => false, 'status' => $status, 'error' => sprintf('TackQuote returned HTTP %d.', $status)];
            }
            $payload = $response->toArray(false);
            if (!isset($payload['forms']) || !\is_array($payload['forms'])) {
                return ['ok' => false, 'status' => $status, 'error' => 'TackQuote answered the form list in a shape this plugin does not read. Update the plugin, or try again later.'];
            }

            return ['ok' => true, 'status' => $status, 'data' => $payload];
        } catch (TransportExceptionInterface $e) {
            return ['ok' => false, 'status' => 0, 'error' => 'Could not reach TackQuote. Check the API URL, DNS and TLS.'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'error' => 'TackQuote answered the form list in a shape this plugin does not read. Update the plugin, or try again later.'];
        }
    }

    /**
     * The API-key quote route (0.6.0): `POST {apiUrl}/integrations/shopware/quote-requests`,
     * body on TackQuote's shared storefront-plugin contract (`buyerEmail`, names, `phone`,
     * `companyName`, `note`, `currency`, `lineItems[]`).
     *
     * Returns the widget-shaped result (`success`, `quoteNumber`, plus `portalUrl`) when
     * TackQuote created the quote. Returns null, so the caller falls back to the public
     * widget endpoint, when there is no API key, or when TackQuote answers 404 (a server
     * older than this route) or 401/403 (the key is wrong or lacks `quotes:write`; logged,
     * so the merchant can fix it, while the shopper still gets a quote). Any other error is
     * thrown: falling back on a 400 or a 5xx could create the quote twice.
     *
     * @param array{firstName?: string, lastName?: string, email: string, company?: string, phone?: string} $buyer
     * @param array<int, array{name: string, sku?: string, quantity: int, unitPrice?: float, productUrl?: string, productId?: string}> $items
     *
     * @return array<string, mixed>|null
     */
    public function submitPluginQuoteRequest(
        array $buyer,
        array $items,
        string $message,
        ?string $salesChannelId = null,
        ?string $currency = null,
    ): ?array {
        $apiKey = $this->getApiKey($salesChannelId);
        if ($apiKey === null) {
            return null;
        }

        $payload = [
            'buyerEmail' => (string) $buyer['email'],
            'firstName' => (string) ($buyer['firstName'] ?? ''),
            'lastName' => (string) ($buyer['lastName'] ?? ''),
            'phone' => (string) ($buyer['phone'] ?? ''),
            'note' => $message,
            'lineItems' => array_map(static function (array $item): array {
                $line = [
                    'name' => (string) $item['name'],
                    'quantity' => (int) $item['quantity'],
                ];
                if (isset($item['sku']) && $item['sku'] !== '') {
                    $line['sku'] = (string) $item['sku'];
                }
                if (isset($item['unitPrice'])) {
                    $line['unitPrice'] = (float) $item['unitPrice'];
                }
                if (isset($item['productId']) && $item['productId'] !== '') {
                    $line['externalProductId'] = (string) $item['productId'];
                }

                return $line;
            }, $items),
        ];
        $company = trim((string) ($buyer['company'] ?? ''));
        if ($company !== '') {
            $payload['companyName'] = $company;
        }
        $currency = strtoupper(trim((string) $currency));
        if (preg_match('/^[A-Z]{3}$/', $currency) === 1) {
            $payload['currency'] = $currency;
        }

        try {
            $response = $this->httpClient->request(
                'POST',
                $this->getApiUrl($salesChannelId) . '/integrations/shopware/quote-requests',
                [
                    'json' => $payload,
                    'headers' => [
                        'X-API-Key' => $apiKey,
                        'Accept' => 'application/json',
                    ],
                    'timeout' => 10,
                    // Never follow a redirect: it would carry the API key to another address.
                    'max_redirects' => 0,
                ]
            );
            $status = $response->getStatusCode();
            $data = json_decode($response->getContent(false), true);
            $data = is_array($data) ? $data : [];
        } catch (TransportExceptionInterface $e) {
            $this->logger?->error('TackQuote quote-request transport error', ['exception' => $e->getMessage()]);
            throw new QuoteRequestRejectedException('Could not reach TackQuote. Please try again shortly.', 0, $e);
        }

        if ($status === 404 || $status === 401 || $status === 403) {
            $this->logger?->warning('TackQuote API-key quote route unavailable; using the public widget endpoint', ['status' => $status]);

            return null;
        }
        if ($status >= 400) {
            $message = self::serverMessage($data, 'TackQuote rejected the quote request.');
            $this->logger?->warning('TackQuote quote-request rejected', ['status' => $status, 'message' => $message]);
            throw new QuoteRequestRejectedException($message, $status, fields: self::refusedFields($data));
        }
        $quoteNumber = isset($data['quoteNumber']) ? (string) $data['quoteNumber'] : '';
        if ($quoteNumber === '') {
            // A 2xx with no quote is not a quote: never report success for it.
            throw new QuoteRequestRejectedException('TackQuote answered without a quote number.', 502);
        }

        return [
            'success' => true,
            'quoteNumber' => $quoteNumber,
            'portalUrl' => isset($data['portalUrl']) ? (string) $data['portalUrl'] : null,
            'awaitingApproval' => ($data['awaitingApproval'] ?? false) === true,
        ];
    }

    /**
     * Push one order to TackQuote (0.6.0): `POST {apiUrl}/integrations/shopware/order-sync`.
     * Called from OrderSyncSubscriber after checkout and when a payment is marked paid.
     * Never throws: an order push must not break a checkout or a payment state change.
     *
     * @param array<string, mixed> $order the storefront-plugin order-sync body
     *
     * @return array{ok: bool, status: int, orderId?: string, error?: string}
     */
    public function pushOrder(array $order, ?string $salesChannelId = null): array
    {
        $apiKey = $this->getApiKey($salesChannelId);
        if ($apiKey === null) {
            return ['ok' => false, 'status' => 0, 'error' => 'No TackQuote API key is configured.'];
        }

        try {
            $response = $this->httpClient->request(
                'POST',
                $this->getApiUrl($salesChannelId) . '/integrations/shopware/order-sync',
                [
                    'json' => $order,
                    'headers' => [
                        'X-API-Key' => $apiKey,
                        'Accept' => 'application/json',
                    ],
                    'timeout' => 10,
                    // Never follow a redirect: it would carry the API key to another address.
                    'max_redirects' => 0,
                ]
            );
            $status = $response->getStatusCode();
            if ($status >= 400) {
                return ['ok' => false, 'status' => $status, 'error' => sprintf('TackQuote returned HTTP %d.', $status)];
            }
            $data = $response->toArray(false);
            if (($data['received'] ?? false) !== true) {
                return ['ok' => false, 'status' => $status, 'error' => 'TackQuote did not confirm the order.'];
            }

            return ['ok' => true, 'status' => $status, 'orderId' => isset($data['orderId']) ? (string) $data['orderId'] : ''];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'error' => 'Could not reach TackQuote. Check the API URL, DNS and TLS.'];
        }
    }

    public function isConfigured(?string $salesChannelId = null): bool
    {
        return $this->getTenantSlug($salesChannelId) !== null;
    }

    /**
     * Submits a quote request to TackQuote's public widget endpoint.
     *
     * @param array{firstName?: string, lastName?: string, email: string, company?: string, phone?: string} $buyer
     * @param array<int, array{name: string, sku?: string, quantity: int, unitPrice?: float, productUrl?: string}> $items
     * @param string|null $currency ISO 4217 alpha-3 code of the sales channel (e.g. "EUR").
     *                              Omitted from the payload when null/unrecognised, in which
     *                              case TackQuote falls back to the tenant's configured
     *                              currency and only then to USD.
     *
     * @return array<string, mixed>
     */
    public function submitQuoteRequest(
        array $buyer,
        array $items,
        string $message,
        ?string $salesChannelId = null,
        ?string $currency = null,
    ): array {
        if (empty($buyer['email'])) {
            throw new \InvalidArgumentException('Buyer email is required.');
        }
        if (empty($items)) {
            throw new \InvalidArgumentException('At least one line item is required.');
        }

        // 0.6.0: the API-key route first. null means "this server or key cannot take it",
        // and the request continues to the public widget endpoint exactly as before.
        $viaKey = $this->submitPluginQuoteRequest($buyer, $items, $message, $salesChannelId, $currency);
        if ($viaKey !== null) {
            return $viaKey;
        }

        $tenantSlug = $this->getTenantSlug($salesChannelId);
        if ($tenantSlug === null) {
            throw new \RuntimeException('TackQuote is not configured for this sales channel (missing tenant slug).');
        }

        // `productId` is for the API-key route only: the widget endpoint refuses fields it
        // does not list.
        $items = array_map(static function (array $item): array {
            unset($item['productId']);

            return $item;
        }, $items);

        $payload = [
            'tenantSlug' => $tenantSlug,
            'firstName' => $buyer['firstName'] ?? '',
            'lastName' => $buyer['lastName'] ?? '',
            'email' => $buyer['email'],
            'company' => $buyer['company'] ?? '',
            'phone' => $buyer['phone'] ?? '',
            'message' => $message,
            'items' => $items,
        ];

        // Without this the quote was created in TackQuote's hardcoded USD regardless of what
        // this sales channel actually trades in. Send it only when it is a plausible ISO 4217
        // alpha-3 code, so a misconfigured store falls back to the API's default rather than
        // pushing junk into the quote's currency column.
        $currency = strtoupper(trim((string) $currency));
        if (preg_match('/^[A-Z]{3}$/', $currency) === 1) {
            $payload['currency'] = $currency;
        }

        try {
            $response = $this->httpClient->request('POST', $this->getApiUrl($salesChannelId) . '/widget/quote-request', [
                'json' => $payload,
                'headers' => ['Content-Type' => 'application/json'],
                'timeout' => 10,
            ]);

            $status = $response->getStatusCode();
            $data = json_decode($response->getContent(false), true);
            $data = is_array($data) ? $data : [];
        } catch (TransportExceptionInterface $e) {
            $this->logger?->error('TackQuote quote-request transport error', ['exception' => $e->getMessage()]);
            throw new QuoteRequestRejectedException('Could not reach TackQuote. Please try again shortly.', 0, $e);
        }

        if ($status >= 400 || ($data['success'] ?? null) === false) {
            $this->logger?->warning('TackQuote quote-request rejected', ['status' => $status, 'response' => $data]);
            // A 2xx carrying success:false is a refusal TackQuote worded for the shopper.
            throw new QuoteRequestRejectedException(
                self::serverMessage($data, 'TackQuote rejected the quote request.'),
                $status >= 400 ? $status : 422,
                fields: self::refusedFields($data),
            );
        }

        return $data;
    }

    /** The events `POST /integrations/shopware/plugin-lifecycle` accepts. */
    public const LIFECYCLE_EVENTS = ['installed', 'activated', 'deactivated', 'uninstalled'];

    /**
     * Tell TackQuote the plugin was activated, deactivated or uninstalled (lane n10 G2):
     * `POST {apiUrl}/integrations/shopware/plugin-lifecycle` with `{event, pluginVersion?}`.
     * Sent only when the ping's `capabilities` lists `lifecycle` (an older TackQuote has no
     * such route), 3 s per call, no redirects, never throws: a slow or older TackQuote must
     * never stop a merchant changing the plugin.
     */
    public function notifyLifecycle(string $event, ?string $pluginVersion = null, ?string $salesChannelId = null): bool
    {
        $apiKey = $this->getApiKey($salesChannelId);
        if ($apiKey === null || !in_array($event, self::LIFECYCLE_EVENTS, true)) {
            return false;
        }
        $base = $this->getApiUrl($salesChannelId);
        $options = [
            'headers' => ['X-API-Key' => $apiKey, 'Accept' => 'application/json'],
            'timeout' => 3,
            'max_duration' => 3,
            'max_redirects' => 0,
        ];

        try {
            $ping = $this->httpClient->request('GET', $base . '/integrations/shopware/ping', $options);
            if ($ping->getStatusCode() >= 300) {
                return false;
            }
            $capabilities = $ping->toArray(false)['capabilities'] ?? null;
            if (!is_array($capabilities) || !in_array('lifecycle', $capabilities, true)) {
                return false;
            }
            $body = ['event' => $event];
            if ($pluginVersion !== null && $pluginVersion !== '') {
                $body['pluginVersion'] = $pluginVersion;
            }
            $response = $this->httpClient->request('POST', $base . '/integrations/shopware/plugin-lifecycle', $options + ['json' => $body]);

            return $response->getStatusCode() < 300;
        } catch (\Throwable $e) {
            $this->logger?->info('TackQuote lifecycle notice not sent', ['event' => $event, 'exception' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Whether this TackQuote server and account offer a feature: ping's `capabilities`
     * (absent on older servers and when the account has lapsed). Null when it did not answer.
     */
    public function hasCapability(string $capability, ?string $salesChannelId = null): ?bool
    {
        $answer = $this->storefrontCall('GET', '/integrations/shopware/ping', [], $salesChannelId);
        if ($answer === null) {
            return null;
        }

        return is_array($answer['capabilities'] ?? null) && in_array($capability, $answer['capabilities'], true);
    }

    /**
     * How a product's variants lie in the size grid and the seller's quantity rules for them.
     * The route also takes typed `lines`; they are never sent, because the layout
     * already holds the rules and a visitor's typing should not cost a call.
     *
     * `POST {apiUrl}/storefront-pricing/option-grid`. No buyer email is ever sent: this
     * shop's cart charges the shop's own prices, so TackQuote's are not asked for.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>|null Null when TackQuote gave no usable answer.
     */
    public function optionGrid(array $body, ?string $salesChannelId = null): ?array
    {
        return $this->storefrontCall('POST', '/storefront-pricing/option-grid', ['json' => $body], $salesChannelId);
    }

    /**
     * A call made while a shopper waits: short, and any failure is null, never an error.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>|null
     */
    private function storefrontCall(string $method, string $path, array $options, ?string $salesChannelId): ?array
    {
        $apiKey = $this->getApiKey($salesChannelId);
        if ($apiKey === null) {
            return null;
        }
        try {
            $response = $this->httpClient->request($method, $this->getApiUrl($salesChannelId) . $path, $options + [
                'headers' => ['X-API-Key' => $apiKey, 'Accept' => 'application/json'],
                'timeout' => 6,
                'max_duration' => 8,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                $this->logger?->info('TackQuote size grid: no answer', ['path' => $path, 'status' => $status]);

                return null;
            }

            return $response->toArray(false);
        } catch (\Throwable $e) {
            $this->logger?->info('TackQuote size grid: no answer', ['path' => $path, 'exception' => $e->getMessage()]);

            return null;
        }
    }

    /** TackQuote's `message` (a string or a list of strings), or the fallback. */
    private static function serverMessage(array $data, string $fallback): string
    {
        $message = $data['message'] ?? null;
        if (is_array($message)) {
            $message = implode(', ', array_filter($message, 'is_string'));
        }

        return is_string($message) && trim($message) !== '' ? $message : $fallback;
    }

    /**
     * The fields an answer refuses, by their path in the request. Such an answer has a list for a
     * `message`, written for developers. An older TackQuote sends only that list, where each text
     * starts with the path.
     *
     * @param array<string, mixed> $data
     *
     * @return list<string> Empty when the message is a sentence written for people.
     */
    private static function refusedFields(array $data): array
    {
        $fields = [];
        foreach (is_array($data['fields'] ?? null) ? $data['fields'] : [] as $field) {
            $fields[] = is_array($field) && is_string($field['field'] ?? null) ? $field['field'] : '';
        }
        if ($fields === [] && is_array($data['message'] ?? null)) {
            foreach ($data['message'] as $text) {
                $fields[] = is_string($text) ? explode(' ', $text)[0] : '';
            }
        }

        return $fields;
    }
}
