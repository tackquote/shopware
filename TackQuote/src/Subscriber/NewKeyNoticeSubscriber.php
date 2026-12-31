<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Subscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use TackQuote\TackQuote\Service\TackQuoteApiClient;

/**
 * Tells the seller, on this plugin's settings page, that the size grid needs a new key.
 *
 * TackQuote's ping lists `option_grid_needs_key` instead of `option_grid` when the account
 * may use the grid but the saved key lacks `storefront:read`. A key cannot be given more
 * permissions later, and Shopware has no Connect, so the seller makes a new one.
 *
 * The Administration draws the settings page from the JSON Shopware's own route answers
 * (SystemConfigController), labels included, so the notice is added to two labels there and
 * needs no Administration build. Only the key for all sales channels is checked: Shopware
 * asks for the page once, without saying which channel is chosen.
 *
 * UNVERIFIED in a running shop: how the longer labels look on 6.5 and 6.7 (read in the
 * source of 6.6's Administration only).
 */
class NewKeyNoticeSubscriber implements EventSubscriberInterface
{
    public const CAPABILITY = 'option_grid_needs_key';

    /** The second one is 6.7's new route for the same page; 6.8 removes the first. */
    private const ROUTES = ['api.action.core.system-config', 'api.action.core.system-config.get-schema'];

    public const NOTICES = [
        'TackQuote.config.apiKey' => [
            'en-GB' => 'The size and color grid needs a new key. In TackQuote, create a key with the permissions quotes:write, orders:write and storefront:read, then paste it here and save.',
            'de-DE' => 'Die Größen- und Farbtabelle benötigt einen neuen Schlüssel. Erstellen Sie in TackQuote einen Schlüssel mit den Berechtigungen quotes:write, orders:write und storefront:read, fügen Sie ihn hier ein und speichern Sie.',
        ],
        'TackQuote.config.optionGrid' => [
            'en-GB' => 'Not shown in your shop yet: it needs a new TackQuote API key, see above.',
            'de-DE' => 'Noch nicht im Shop sichtbar: Dafür ist ein neuer TackQuote API-Schlüssel nötig, siehe oben.',
        ],
    ];

    public function __construct(private readonly TackQuoteApiClient $api)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => 'onResponse'];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();
        if (!\in_array($request->attributes->get('_route'), self::ROUTES, true)
            || rtrim((string) $request->query->get('domain'), '.') !== 'TackQuote.config'
            || !$response instanceof JsonResponse
            || !$response->isSuccessful()
            || $this->api->hasCapability(self::CAPABILITY) !== true) {
            return;
        }

        // Objects, not arrays, so that an empty {} stays one.
        $page = json_decode((string) $response->getContent());
        self::addNotices($page);
        $response->setData($page);
    }

    /** The fields lie in cards, which 6.7's new route puts in tabs. */
    private static function addNotices(mixed $part): void
    {
        if (!\is_array($part) && !\is_object($part)) {
            return;
        }
        $notice = \is_object($part) && \is_string($part->name ?? null) ? self::NOTICES[$part->name] ?? null : null;
        if ($notice === null) {
            foreach ((array) $part as $inner) {
                self::addNotices($inner);
            }

            return;
        }
        foreach ($notice as $locale => $text) {
            if (\is_string($part->config->label->{$locale} ?? null)) {
                $part->config->label->{$locale} .= '. ' . $text;
            }
        }
    }
}
