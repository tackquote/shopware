<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Storefront\Controller;

use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;
use TackQuote\TackQuote\Grid\GridLines;
use TackQuote\TackQuote\Grid\GridRateLimit;
use TackQuote\TackQuote\Grid\OptionGridService;

/**
 * The size grid's three questions (Resources/public/tackquote-grid.js asks them). Only a
 * product id and quantities are read from the browser; the rest is looked up here.
 *
 * An answer with `code` means nothing was done. POST, so no cache keeps one shopper's cart
 * or price for another.
 */
#[Route(defaults: ['_routeScope' => ['storefront']])]
class OptionGridController extends StorefrontController
{
    public function __construct(
        private readonly OptionGridService $grid,
        private readonly GridRateLimit $rateLimit,
    ) {
    }

    #[Route(path: '/tackquote/option-grid', name: 'frontend.tackquote.option-grid', defaults: ['XmlHttpRequest' => true], methods: ['POST'])]
    public function describe(Request $request, SalesChannelContext $context): JsonResponse
    {
        return $this->answer('grid', $request, fn (string $id): ?array => $this->grid->describe($id, $context));
    }

    #[Route(path: '/tackquote/option-grid/check', name: 'frontend.tackquote.option-grid.check', defaults: ['XmlHttpRequest' => true], methods: ['POST'])]
    public function check(Request $request, SalesChannelContext $context): JsonResponse
    {
        return $this->withLines('check', $request, fn (string $id, array $lines): ?array => $this->grid->check($id, $lines, $context));
    }

    #[Route(path: '/tackquote/option-grid/add', name: 'frontend.tackquote.option-grid.add', defaults: ['XmlHttpRequest' => true], methods: ['POST'])]
    public function add(Request $request, SalesChannelContext $context): JsonResponse
    {
        return $this->withLines('add', $request, fn (string $id, array $lines): ?array => $this->grid->add($id, $lines, $context));
    }

    /** @param \Closure(string, array<string, int>): ?array<string, mixed> $ask */
    private function withLines(string $what, Request $request, \Closure $ask): JsonResponse
    {
        $lines = GridLines::parse((string) $request->request->get('lines', ''));

        return $lines === null
            ? new JsonResponse(['code' => 'bad_request'], 400)
            : $this->answer($what, $request, static fn (string $id): ?array => $ask($id, $lines));
    }

    /** @param \Closure(string): ?array<string, mixed> $ask */
    private function answer(string $what, Request $request, \Closure $ask): JsonResponse
    {
        if (!$this->rateLimit->allows($what, $request->getClientIp())) {
            return new JsonResponse(['code' => 'too_many_requests'], 429);
        }
        $answer = $ask((string) $request->request->get('productId', ''));

        return $answer === null ? new JsonResponse(['code' => 'no_grid'], 404) : new JsonResponse($answer);
    }
}
