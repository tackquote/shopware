<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Test\Storefront\Controller;

use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Routing\RouterInterface;
use TackQuote\TackQuote\Service\CombinedQuantityPricing;
use TackQuote\TackQuote\Service\TackQuoteApiClient;
use TackQuote\TackQuote\Storefront\Controller\QuoteRequestController;
use TackQuote\TackQuote\Test\Cart\ShopwareCartTestCase;

/** A quote for several variants carries the prices the grid showed for them. */
class QuoteSeveralVariantsTest extends ShopwareCartTestCase
{
    public function testVariantsAreQuotedAtTheCartsPrices(): void
    {
        $typed = [self::RED => 5, self::BLUE => 6, self::OTHER => 9];
        foreach ([true, false] as $on) {
            $this->on = $on;
            $charged = $this->prices($this->cart($typed));
            $items = $this->items($typed);
            self::assertSame(array_column($charged, 0), array_column($items ?? [], 'unitPrice'));
            self::assertSame([5, 6, 9], array_column($items ?? [], 'quantity'));
            self::assertSame(array_keys($typed), array_column($items ?? [], 'productId'));
        }
    }

    public function testOneUnknownProductStopsTheRequest(): void
    {
        self::assertNull($this->items([self::RED => 5, 'f0000000000000000000000000000000' => 1]));
    }

    /**
     * @param array<string, int> $lines
     *
     * @return list<array<string, mixed>>|null
     */
    private function items(array $lines): ?array
    {
        $products = $this->createStub(SalesChannelRepository::class);
        $products->method('search')->willReturnCallback(function (Criteria $criteria): EntitySearchResult {
            $found = array_map(static fn ($p) => clone $p, array_intersect_key($this->catalogue, array_flip($criteria->getIds())));
            $this->productPrices()->calculate($found, $this->context());

            return new EntitySearchResult('sales_channel_product', \count($found), new ProductCollection($found), null, $criteria, Context::createDefaultContext());
        });
        $router = $this->createStub(RouterInterface::class);
        $router->method('generate')->willReturn('https://shop.test/p');
        $container = new Container();
        $container->set('router', $router);
        $controller = new QuoteRequestController(
            new TackQuoteApiClient(new MockHttpClient(), $this->config()),
            $products,
            new CombinedQuantityPricing($this->config())
        );
        $controller->setContainer($container);

        return (new \ReflectionMethod($controller, 'items'))->invoke($controller, $lines, $this->context());
    }
}
