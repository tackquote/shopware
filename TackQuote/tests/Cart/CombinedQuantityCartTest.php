<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Test\Cart;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRule;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Content\Product\Cart\ProductCartProcessor;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use TackQuote\TackQuote\Cart\CombinedQuantityPriceCollector;
use TackQuote\TackQuote\Service\CombinedQuantityPricing;

/**
 * Variants counting together, through Shopware's OWN product collector, price calculator
 * and tax calculators, in the order services.xml gives. Only the database is replaced.
 */
class CombinedQuantityCartTest extends ShopwareCartTestCase
{
    public function testVariantsReachAStepTogetherThatNeitherReachesAlone(): void
    {
        self::assertSame(
            [self::RED => [8.0, 40.0], self::BLUE => [8.0, 48.0]],
            $this->prices($this->cart([self::RED => 5, self::BLUE => 6]))
        );
    }

    public function testSwitchedOffTheCartIsShopwaresOwn(): void
    {
        $this->on = false;
        $cart = $this->calculate($this->cart([self::RED => 5, self::BLUE => 6]));

        self::assertSame([self::RED => [10.0, 50.0], self::BLUE => [10.0, 60.0]], $this->read($cart));
        self::assertCount(1, $this->loads, 'Only Shopware may load products while the switch is off.');
        self::assertNotSame(CombinedQuantityPriceCollector::CONTEXT_HASH, $cart->get(self::RED)?->getDataContextHash());

        $this->calculate($this->reloaded($cart));
        $keeps = $cart->get(self::RED)?->getDataTimestamp() == $this->catalogue[self::RED]->getCreatedAt();
        self::assertCount($keeps ? 1 : 2, $this->loads, 'Shopware 6.7 needs no products for an unchanged cart; before, it loads them once itself.');
    }

    public function testTheLastStepAndTheEdgesOfAStep(): void
    {
        self::assertSame(10.0, $this->prices($this->cart([self::RED => 4, self::BLUE => 5]))[self::RED][0], '9 is the first step.');
        self::assertSame(8.0, $this->prices($this->cart([self::RED => 5, self::BLUE => 5]))[self::RED][0], '10 is the second.');
        self::assertSame(8.0, $this->prices($this->cart([self::RED => 48, self::BLUE => 1]))[self::BLUE][0], '49 is the second.');
        self::assertSame(6.0, $this->prices($this->cart([self::RED => 49, self::BLUE => 1]))[self::BLUE][0], '50 is the last.');
        self::assertSame(6.0, $this->prices($this->cart([self::RED => 600, self::BLUE => 1]))[self::BLUE][0], 'The last has no end.');
    }

    public function testAVariantWithItsOwnPricesUsesItsOwnSteps(): void
    {
        // 20 units in all: the inherited list says 8.00, the variant's own list says 15.00.
        self::assertSame(
            [self::RED => [8.0, 96.0], self::OWN => [15.0, 120.0]],
            $this->prices($this->cart([self::RED => 12, self::OWN => 8]))
        );
        // 19 in all: the variant's own first step still holds.
        self::assertSame(20.0, $this->prices($this->cart([self::RED => 11, self::OWN => 8]))[self::OWN][0]);
    }

    public function testAVariantWithoutStepsKeepsItsPriceButItsUnitsCount(): void
    {
        $this->catalogue[self::OWN] = $this->product(self::OWN, self::PARENT, 7.0, []);
        self::assertSame(
            [self::RED => [8.0, 32.0], self::OWN => [7.0, 42.0]],
            $this->prices($this->cart([self::RED => 4, self::OWN => 6]))
        );
    }

    public function testOtherProductsInTheCartAreNotCounted(): void
    {
        self::assertSame(
            [self::RED => [10.0, 50.0], self::BLUE => [10.0, 40.0], self::OTHER => [10.0, 80.0], self::SINGLE => [10.0, 90.0]],
            $this->prices($this->cart([self::RED => 5, self::BLUE => 4, self::OTHER => 8, self::SINGLE => 9]))
        );
    }

    public function testTheCustomersRuleDecidesTheListOfPrices(): void
    {
        $steps = [[1, 9, 10.0], [10, null, 8.0]];
        $dealer = [[1, 4, 9.0], [5, null, 5.0]];
        foreach ([self::RED, self::BLUE] as $id) {
            $this->catalogue[$id] = $this->product($id, self::PARENT, 10.0, $steps, $dealer);
        }
        self::assertSame(10.0, $this->prices($this->cart([self::RED => 3, self::BLUE => 3]))[self::RED][0]);
        $this->rules = [self::DEALERS, self::EVERYONE];
        self::assertSame(5.0, $this->prices($this->cart([self::RED => 3, self::BLUE => 3]))[self::RED][0]);
        $this->rules = [];
        self::assertSame(10.0, $this->prices($this->cart([self::RED => 9, self::BLUE => 9]))[self::RED][0], 'No rule matches: the plain price.');
    }

    public function testNetDisplay(): void
    {
        $this->taxState = CartPrice::TAX_STATE_NET;
        self::assertSame(
            [self::RED => [6.4, 32.0], self::BLUE => [6.4, 38.4]],
            $this->prices($this->cart([self::RED => 5, self::BLUE => 6]))
        );
    }

    public function testAnotherCurrency(): void
    {
        $this->currency = self::DOLLAR;
        $this->factor = 1.1;
        self::assertSame(
            [self::RED => [8.8, 44.0], self::BLUE => [8.8, 52.8]],
            $this->prices($this->cart([self::RED => 5, self::BLUE => 6]))
        );
    }

    public function testTheTotalCountsWhatShopwareAllowsNotWhatWasTyped(): void
    {
        // 60 were asked of red, 8 may be bought: 8 + 1 is still the first step.
        $this->catalogue[self::RED]->setCalculatedMaxPurchase(8);
        self::assertSame(
            [self::RED => [10.0, 80.0], self::BLUE => [10.0, 10.0]],
            $this->prices($this->cart([self::RED => 60, self::BLUE => 1]))
        );
        // Packs of 6: 11 becomes 6, and 6 + 3 is 9.
        $this->catalogue[self::RED]->setCalculatedMaxPurchase(600);
        $this->catalogue[self::RED]->setMinPurchase(6);
        $this->catalogue[self::RED]->setPurchaseSteps(6);
        self::assertSame(
            [self::RED => [10.0, 60.0], self::BLUE => [10.0, 30.0]],
            $this->prices($this->cart([self::RED => 11, self::BLUE => 3]))
        );
    }

    public function testCountingTogetherNeverMakesALineDearer(): void
    {
        foreach ([self::RED, self::BLUE] as $id) {
            $this->catalogue[$id] = $this->product($id, self::PARENT, 10.0, [[1, 9, 10.0], [10, null, 12.0]]);
        }
        self::assertSame(10.0, $this->prices($this->cart([self::RED => 5, self::BLUE => 6]))[self::RED][0]);
    }

    public function testListPriceMovesWithTheStep(): void
    {
        foreach ([self::RED, self::BLUE] as $id) {
            $this->catalogue[$id] = $this->product($id, self::PARENT, 10.0, [[1, 9, 10.0, 13.0], [10, null, 8.0, 11.0]]);
        }
        $line = $this->calculate($this->cart([self::RED => 5, self::BLUE => 6]))->get(self::RED);
        self::assertSame(11.0, $line?->getPrice()?->getListPrice()?->getPrice());
    }

    public function testChangingOneLineMovesItsSisterAndRemovingItMovesItBack(): void
    {
        $cart = $this->reloaded($this->calculate($this->cart([self::RED => 5])));
        self::assertSame(10.0, $this->read($cart)[self::RED][0]);

        $cart->add($this->line(self::BLUE, 5));
        $cart = $this->reloaded($this->calculate($cart));
        self::assertSame([self::RED => [8.0, 40.0], self::BLUE => [8.0, 40.0]], $this->read($cart));

        $cart->get(self::BLUE)?->setQuantity(45);
        $cart = $this->reloaded($this->calculate($cart));
        self::assertSame(6.0, $this->read($cart)[self::RED][0], 'Red did not change, but its step did.');

        $cart->remove(self::BLUE);
        self::assertSame([self::RED => [10.0, 50.0]], $this->read($this->calculate($cart)));
    }

    public function testTurningTheSwitchOffPutsShopwaresPriceBackInAnOpenCart(): void
    {
        $cart = $this->reloaded($this->calculate($this->cart([self::RED => 5, self::BLUE => 6])));
        self::assertSame(8.0, $this->read($cart)[self::RED][0]);
        $this->on = false;
        self::assertSame(10.0, $this->read($this->calculate($cart))[self::RED][0]);
    }

    public function testAnUnchangedCartIsStoredTheSameEveryTime(): void
    {
        $cart = $this->reloaded($this->calculate($this->cart([self::RED => 5, self::BLUE => 6])));
        $before = [$cart->get(self::RED)?->getDataContextHash(), $cart->get(self::RED)?->getDataTimestamp()?->format('c u')];
        $cart = $this->calculate($cart);
        self::assertSame($before, [$cart->get(self::RED)?->getDataContextHash(), $cart->get(self::RED)?->getDataTimestamp()?->format('c u')]);
    }

    public function testAPriceSetByHandStaysAndDoesNotCount(): void
    {
        $line = $this->line(self::RED, 30);
        $line->addExtension(ProductCartProcessor::CUSTOM_PRICE, new ArrayEntity());
        $line->setPriceDefinition(new QuantityPriceDefinition(3.0, new TaxRuleCollection([new TaxRule(25.0)]), 30));
        $cart = $this->cart([self::BLUE => 5]);
        $cart->add($line);
        $behavior = new CartBehavior([ProductCartProcessor::ALLOW_PRODUCT_PRICE_OVERWRITES => true]);

        self::assertSame([self::BLUE => [10.0, 50.0], self::RED => [3.0, 90.0]], $this->read($this->calculate($cart, $behavior)));
    }

    public function testAnOrderBeingEditedKeepsItsPrices(): void
    {
        $cart = new Cart('order');
        foreach ([self::RED => 5, self::BLUE => 6] as $id => $quantity) {
            $line = $this->line($id, $quantity);
            $line->setPriceDefinition(new QuantityPriceDefinition(9.5, new TaxRuleCollection([new TaxRule(25.0)]), $quantity));
            $line->setPayloadValue('parentId', self::PARENT);
            $cart->add($line);
        }
        $behavior = new CartBehavior([ProductCartProcessor::SKIP_PRODUCT_RECALCULATION => true]);
        self::assertSame([self::RED => [9.5, 47.5], self::BLUE => [9.5, 57.0]], $this->read($this->calculate($cart, $behavior)));
    }

    public function testAnAppsPriceStaysAndDoesNotCount(): void
    {
        if (!method_exists(LineItem::class, 'markModifiedByApp')) {
            self::markTestSkipped('This Shopware has no such mark.');
        }
        $cart = $this->calculate($this->cart([self::RED => 5, self::BLUE => 6]));
        $cart->get(self::RED)?->setPriceDefinition(new QuantityPriceDefinition(1.0, new TaxRuleCollection([new TaxRule(25.0)]), 5));
        $cart->get(self::RED)?->markModifiedByApp();

        self::assertSame([self::RED => [1.0, 5.0], self::BLUE => [10.0, 60.0]], $this->read($this->calculate($cart)));
    }

    public function testAProductInsideABundleKeepsShopwaresPrice(): void
    {
        $bundle = new LineItem('bundle', LineItem::CONTAINER_LINE_ITEM, null, 1);
        $bundle->setStackable(true);
        $bundle->addChild($this->line(self::RED, 40));
        $cart = $this->cart([self::BLUE => 5]);
        $cart->add($bundle);
        $cart = $this->calculate($cart);

        self::assertSame(10.0, $this->read($cart)[self::BLUE][0]);
        self::assertSame(8.0, $bundle->getChildren()->get(self::RED)?->getPrice()?->getUnitPrice());
    }

    public function testSwitchReadsTheSalesChannelAndIsOffByDefault(): void
    {
        $config = $this->createMock(SystemConfigService::class);
        $config->expects(self::once())->method('getBool')
            ->with('TackQuote.config.combineVariantQuantities', 'channel')->willReturn(false);
        self::assertFalse((new CombinedQuantityPricing($config))->isEnabled('channel'));

        $xml = simplexml_load_file(__DIR__ . '/../../src/Resources/config/config.xml');
        self::assertNotFalse($xml);
        $default = $xml->xpath("//input-field[name='combineVariantQuantities']/defaultValue") ?: [];
        self::assertSame(['false'], array_map('strval', $default));
    }
}
