<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Service;

/**
 * The link rules and the frame for TackQuote General forms (0.5.0).
 *
 * A General form is a form the seller builds in TackQuote (Forms) for any purpose. The
 * plugin never renders or submits one itself: it FRAMES the form's hosted page from the
 * TackQuote website, which runs the spam check, the limits and the submission. Nothing a
 * visitor types reaches Shopware, and no storefront route is added for it.
 *
 * Only a link of exactly the shape TackQuote issues is framed, checked again on every
 * render: https; no user, password, port or fragment; the TackQuote website host that
 * belongs to the API URL (the API host without its leading `api.`; when the API host is
 * not `api.<host>`, tackquote.com or one of its subdomains); `/f/<workspace>/<form>`; the
 * query exactly `embed=1`.
 */
final class GeneralFormLinks
{
    public const HEIGHT_MESSAGE = 'tackquote:form-height';
    public const INITIAL_HEIGHT = 640;
    public const MIN_HEIGHT = 100;
    public const MAX_HEIGHT = 10000;
    public const MAX_URL_LENGTH = 2048;

    /** `/f/<workspace>/<form>`: TackQuote's tenant slug rule, then lowercase words joined by single hyphens. */
    public const PATH_PATTERN = '#^/f/([A-Za-z0-9][A-Za-z0-9_-]{0,99})/([a-z0-9]+(?:-[a-z0-9]+)*)$#D';

    /** A form slug as a template names it. */
    public const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';

    /** A form id as TackQuote issues it (a UUID). */
    public const ID_PATTERN = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/D';

    /**
     * The website host that belongs to an API base URL, or '' when the API host is not
     * `api.<dotted host>`.
     *
     * @param string $apiBase
     *
     * @return string
     */
    public static function embedHostForApi($apiBase)
    {
        $host = strtolower((string) parse_url((string) $apiBase, PHP_URL_HOST));

        return preg_match('/^api\.((?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9])$/D', $host, $m) === 1
            ? $m[1]
            : '';
    }

    /**
     * @param string $host lowercase
     * @param string $apiBase
     *
     * @return bool
     */
    public static function isAllowedHost($host, $apiBase)
    {
        $expected = self::embedHostForApi($apiBase);
        if ($expected !== '') {
            return $host === $expected;
        }

        return $host === 'tackquote.com' || (strlen($host) > 14 && substr($host, -14) === '.tackquote.com');
    }

    /**
     * The link rebuilt from its checked parts, or '' when it is not one TackQuote issues.
     *
     * @param mixed $url
     * @param string $apiBase
     *
     * @return string
     */
    public static function validateEmbedUrl($url, $apiBase)
    {
        if (!is_string($url) || $url === '' || strlen($url) > self::MAX_URL_LENGTH
            || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return '';
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'], $parts['path'], $parts['query'])) {
            return '';
        }
        if (strtolower($parts['scheme']) !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment'])) {
            return '';
        }
        $host = strtolower($parts['host']);
        // The raw link must start exactly so; refuses `https:/host`, `https:///host` and the like.
        if (stripos($url, 'https://' . $host . '/') !== 0 || preg_match('/^[a-z0-9.-]+$/D', $host) !== 1) {
            return '';
        }
        if (!self::isAllowedHost($host, $apiBase)) {
            return '';
        }
        if (preg_match(self::PATH_PATTERN, $parts['path'], $m) !== 1 || strlen($m[2]) > 120) {
            return '';
        }
        if ($parts['query'] !== 'embed=1') {
            return '';
        }

        return 'https://' . $host . $parts['path'] . '?embed=1';
    }

    /**
     * @param string $checkedUrl
     *
     * @return string the form part of a checked link, or ''
     */
    public static function slugOf($checkedUrl)
    {
        $path = (string) parse_url((string) $checkedUrl, PHP_URL_PATH);

        return preg_match(self::PATH_PATTERN, $path, $m) === 1 ? $m[2] : '';
    }

    /**
     * TackQuote's list answer, keeping only entries with a UUID id and a valid link.
     *
     * @param mixed $answer
     * @param string $apiBase
     *
     * @return array<int, array{id: string, name: string, slug: string, embedUrl: string}>
     */
    public static function cleanList($answer, $apiBase)
    {
        $out = [];
        if (!is_array($answer) || !isset($answer['forms']) || !is_array($answer['forms'])) {
            return $out;
        }
        foreach ($answer['forms'] as $form) {
            if (!is_array($form) || !isset($form['id'], $form['embedUrl']) || !is_string($form['id'])
                || preg_match(self::ID_PATTERN, $form['id']) !== 1) {
                continue;
            }
            $url = self::validateEmbedUrl($form['embedUrl'], $apiBase);
            if ($url === '') {
                continue;
            }
            $name = isset($form['name']) && is_string($form['name']) ? trim(strip_tags($form['name'])) : '';
            $out[] = [
                'id' => strtolower($form['id']),
                'name' => $name !== '' ? $name : self::slugOf($url),
                'slug' => self::slugOf($url),
                'embedUrl' => $url,
            ];
        }

        return $out;
    }

    /**
     * Template variables for one form: the iframe's attributes and its height listener.
     * Every value the listener holds is JSON-encoded with HTML-significant characters
     * escaped, so it cannot end its own `<script>` element.
     *
     * @param array{name: string, slug: string, embedUrl: string} $form a findSaved() result
     *
     * @return array{embed_url: string, frame_id: string, title: string, min_height: int, listener: string}
     */
    public static function frameVariables(array $form)
    {
        $id = 'tackquote-form-' . $form['slug'] . '-' . bin2hex(random_bytes(4));
        $origin = 'https://' . strtolower((string) parse_url($form['embedUrl'], PHP_URL_HOST));
        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $listener = sprintf(
            '(function(){var f=document.getElementById(%1$s),o=%2$s;if(!f||!window.addEventListener){return;}'
            . 'window.addEventListener("message",function(e){if(e.origin!==o||e.source!==f.contentWindow){return;}'
            . 'var d=e.data;if(!d||typeof d!=="object"||d.type!==%3$s){return;}var h=d.height;'
            . 'if(typeof h!=="number"||!isFinite(h)){return;}'
            . 'f.style.minHeight="0";f.style.height=Math.min(%5$d,Math.max(%4$d,Math.ceil(h)))+"px";});})();',
            json_encode($id, $flags),
            json_encode($origin, $flags),
            json_encode(self::HEIGHT_MESSAGE, $flags),
            self::MIN_HEIGHT,
            self::MAX_HEIGHT
        );

        return [
            'embed_url' => $form['embedUrl'],
            'frame_id' => $id,
            'title' => $form['name'] !== '' ? $form['name'] : 'TackQuote form',
            'min_height' => self::INITIAL_HEIGHT,
            'listener' => $listener,
        ];
    }
}
