<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Service;

use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * The seller's TackQuote General forms, saved for the storefront (0.5.0).
 *
 * refresh() asks TackQuote (TackQuoteApiClient::getGeneralForms()) and saves the cleaned
 * list in system config `TackQuote.config.generalForms` (JSON) for that sales channel (or
 * globally). It is run by the `tackquote:general-forms:refresh` console command, never by a
 * storefront request; a failure keeps the saved list. find() is what the storefront uses:
 * a form in the saved list, by slug, its link checked again against the CURRENT API URL.
 */
class GeneralFormsService
{
    public const CONFIG_KEY = 'TackQuote.config.generalForms';

    public function __construct(
        private readonly TackQuoteApiClient $client,
        private readonly SystemConfigService $systemConfig,
    ) {
    }

    /**
     * @return array{ok: bool, forms: list<array{id: string, name: string, slug: string, embedUrl: string}>, error?: string}
     */
    public function refresh(?string $salesChannelId = null): array
    {
        $answer = $this->client->getGeneralForms($salesChannelId);
        if (!$answer['ok']) {
            return ['ok' => false, 'forms' => $this->saved($salesChannelId), 'error' => (string) ($answer['error'] ?? '')];
        }
        $forms = GeneralFormLinks::cleanList($answer['data'] ?? [], $this->client->getApiUrl($salesChannelId));
        $this->systemConfig->set(self::CONFIG_KEY, (string) json_encode($forms), $salesChannelId);

        return ['ok' => true, 'forms' => $forms];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function saved(?string $salesChannelId = null): array
    {
        $raw = $this->systemConfig->get(self::CONFIG_KEY, $salesChannelId);
        $list = \is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        return \is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    /**
     * @return array{name: string, slug: string, embedUrl: string}|null
     */
    public function find(mixed $slug, ?string $salesChannelId = null): ?array
    {
        if (!\is_string($slug) || preg_match(GeneralFormLinks::SLUG_PATTERN, $slug) !== 1) {
            return null;
        }
        $apiBase = $this->client->getApiUrl($salesChannelId);
        foreach ($this->saved($salesChannelId) as $form) {
            if (($form['slug'] ?? null) !== $slug || !isset($form['embedUrl'])) {
                continue;
            }
            $url = GeneralFormLinks::validateEmbedUrl($form['embedUrl'], $apiBase);
            if ($url === '' || GeneralFormLinks::slugOf($url) !== $slug) {
                return null;
            }

            return [
                'name' => \is_string($form['name'] ?? null) ? $form['name'] : $slug,
                'slug' => $slug,
                'embedUrl' => $url,
            ];
        }

        return null;
    }
}
