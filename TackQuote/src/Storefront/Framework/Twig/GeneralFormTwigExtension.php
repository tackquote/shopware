<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Storefront\Framework\Twig;

use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\RequestStack;
use TackQuote\TackQuote\Service\GeneralFormLinks;
use TackQuote\TackQuote\Service\GeneralFormsService;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `{{ tackquote_form('contact-us') }}` in any storefront template (0.4.0): one of the
 * seller's TackQuote General forms, framed from the TackQuote website.
 *
 * Renders only a form in the saved list (GeneralFormsService::find(), link checked again),
 * for the current sales channel, and nothing otherwise. Every attribute is HTML-escaped
 * here; the height listener holds only JSON-encoded values with HTML-significant
 * characters escaped, so the function's output is marked safe.
 */
class GeneralFormTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly GeneralFormsService $forms,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('tackquote_form', [$this, 'render'], ['is_safe' => ['html']]),
        ];
    }

    public function render(mixed $slug): string
    {
        $request = $this->requestStack->getCurrentRequest();
        $context = $request?->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);
        $salesChannelId = $context instanceof SalesChannelContext ? $context->getSalesChannelId() : null;

        $form = $this->forms->find($slug, $salesChannelId);
        if ($form === null) {
            return '';
        }
        $v = GeneralFormLinks::frameVariables($form);
        $e = static fn (string $s): string => htmlspecialchars($s, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');

        return '<div class="tackquote-general-form-wrap">'
            . '<iframe src="' . $e($v['embed_url']) . '" id="' . $e($v['frame_id']) . '" title="' . $e($v['title']) . '"'
            . ' class="tackquote-general-form" style="width:100%;border:0;min-height:' . (int) $v['min_height'] . 'px"'
            . ' loading="lazy" referrerpolicy="strict-origin-when-cross-origin"'
            . ' sandbox="allow-scripts allow-forms allow-same-origin allow-popups"></iframe>'
            . '<script' . $this->nonceAttribute($this->requestStack->getMainRequest() ?? $request) . '>' . $v['listener'] . '</script></div>';
    }

    /**
     * ` nonce="…"` when the request carries a CSP nonce (Shopware keeps it in the request
     * attribute `_cspNonce`, PlatformRequest::ATTRIBUTE_CSP_NONCE; CoreSubscriber sets it on
     * every kernel request and writes it into the CSP header of that request's response),
     * else ''. Read from the MAIN request, whose response is the one the browser gets: inside
     * an inline sub-request (a Twig `render()` fragment) the main request is still on the
     * stack, so its nonce is used, not the sub-request's own. An ESI fragment fetched by the
     * HTTP cache is its own main request with its own CSP header. The `?? $request` only
     * applies when no main request exists, and then the current request is null as well, so
     * no nonce is written; it is not a fallback that changes the nonce for a sub-request.
     */
    private function nonceAttribute(?\Symfony\Component\HttpFoundation\Request $request): string
    {
        $nonce = $request?->attributes->get('_cspNonce');
        if (!\is_string($nonce) || preg_match('#^[A-Za-z0-9+/=_-]{1,128}$#D', $nonce) !== 1) {
            return '';
        }

        return ' nonce="' . htmlspecialchars($nonce, \ENT_QUOTES, 'UTF-8') . '"';
    }
}
