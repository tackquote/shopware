<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Test\Storefront\Controller;

use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductVariationBuilder;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionCollection;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionEntity;
use Shopware\Core\Content\Property\PropertyGroupEntity;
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
     * MUTANTS: drop the `options.group` association, or the options from lineName(), or read
     * getName() instead of the translation, or drop mb_substr -> red.
     */
    public function testALineNamesTheChosenOptionsAsTheShopperReadsThem(): void
    {
        $red = $this->catalogue[self::RED];
        $red->setTranslated(['name' => 'Hemd']);
        $red->setProductNumber('SHIRT-RED-S');
        // Size comes first in the database, color first in the shop.
        $red->setOptions(new PropertyGroupOptionCollection([
            $this->option('s', 'Size', 'Groesse', 2, 'S'),
            $this->option('red', 'Color', 'Farbe', 1, 'Rot'),
        ]));
        $this->catalogue[self::SINGLE]->setTranslated(['name' => 'Tasse']);

        $items = $this->items([self::RED => 5, self::SINGLE => 1]) ?? [];
        self::assertSame(['Hemd (Rot, S)', 'Tasse'], array_column($items, 'name'));
        // What TackQuote finds the product by stays as it was.
        self::assertSame('SHIRT-RED-S', $items[0]['sku']);
        self::assertSame([self::RED, self::SINGLE], array_column($items, 'productId'));

        // One product from the button, not from the grid.
        self::assertSame(['Hemd (Rot, S)'], array_column($this->items([self::RED => 1]) ?? [], 'name'));

        $red->setTranslated(['name' => str_repeat("\u{00e4}", 499)]);
        self::assertSame(500, mb_strlen($this->items([self::RED => 1])[0]['name'] ?? ''));
    }

    private function option(string $id, string $group, string $translatedGroup, int $position, string $name): PropertyGroupOptionEntity
    {
        $owner = new PropertyGroupEntity();
        $owner->setId($group);
        $owner->setName($group);
        $owner->setTranslated(['name' => $translatedGroup]);
        $owner->setPosition($position);
        $option = new PropertyGroupOptionEntity();
        $option->setId($id);
        $option->setName($id);
        $option->setTranslated(['name' => $name]);
        $option->setGroupId($group);
        $option->setGroup($owner);

        return $option;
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
            foreach ($found as $product) {
                // ProductSubscriber: the options of a product are there only when they were asked for.
                if (!$criteria->hasAssociation('options') || !$criteria->getAssociation('options')->hasAssociation('group')) {
                    $product->assign(['options' => null]);
                }
                (new ProductVariationBuilder())->build($product);
            }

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
