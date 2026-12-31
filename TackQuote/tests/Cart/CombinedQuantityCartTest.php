<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Tests\Cart;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\CashRounding;
use Shopware\Core\Checkout\Cart\Price\GrossPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\NetPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\QuantityPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRule;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Cart\Tax\TaxCalculator;
use Shopware\Core\Content\Product\Aggregate\ProductPrice\ProductPriceCollection;
use Shopware\Core\Content\Product\Aggregate\ProductPrice\ProductPriceEntity;
use Shopware\Core\Content\Product\Cart\ProductCartProcessor;
use Shopware\Core\Content\Product\Cart\ProductFeatureBuilder;
use Shopware\Core\Content\Product\Cart\ProductGatewayInterface;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\Price\ProductPriceCalculator;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Cache\EntityCacheKeyGenerator;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\Price;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\PriceCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\System\Tax\TaxCollection;
use Shopware\Core\System\Unit\UnitCollection;
use TackQuote\TackQuote\Cart\CombinedQuantityDataCollector;
use TackQuote\TackQuote\Cart\CombinedQuantityPriceCollector;
use TackQuote\TackQuote\Service\CombinedQuantityPricing;

/**
 * Variants counting together, through Shopware's OWN product collector, price calculator
 * and tax calculators, in the order services.xml gives. Only the database is replaced.
 */
class CombinedQuantityCartTest extends TestCase
{
    private const PARENT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const RED = 'a1000000000000000000000000000000';
    private const BLUE = 'a2000000000000000000000000000000';
    private const OWN = 'a3000000000000000000000000000000';
    private const OTHER = 'b1000000000000000000000000000000';
    private const SINGLE = 'c1000000000000000000000000000000';
    private const EVERYONE = '11111111111111111111111111111111';
    private const DEALERS = '22222222222222222222222222222222';
    private const EURO = Defaults::CURRENCY;
    private const DOLLAR = 'dddddddddddddddddddddddddddddddd';

    /** @var array<string, SalesChannelProductEntity> */
    private array $catalogue = [];

    /** @var list<list<string>> */
    private array $loads = [];

    private bool $on = true;
    private string $taxState = CartPrice::TAX_STATE_GROSS;
    private string $currency = self::EURO;
    private float $factor = 1.0;

    /** @var list<string> */
    private array $rules = [self::EVERYONE];

    protected function setUp(): void
    {
        // 1 to 9: 10.00, 10 to 49: 8.00, 50 and more: 6.00 (gross; net at 25 % tax).
        $steps = [[1, 9, 10.0], [10, 49, 8.0], [50, null, 6.0]];
        $this->catalogue = [
            self::RED => $this->product(self::RED, self::PARENT, 10.0, $steps),
            self::BLUE => $this->product(self::BLUE, self::PARENT, 10.0, $steps),
            self::OWN => $this->product(self::OWN, self::PARENT, 20.0, [[1, 19, 20.0], [20, null, 15.0]]),
            self::OTHER => $this->product(self::OTHER, 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 10.0, $steps),
            self::SINGLE => $this->product(self::SINGLE, null, 10.0, $steps),
        ];
    }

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
        self::assertCount(1, $this->loads, 'An unchanged cart needs no products at all.');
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

    // ── The cart, as Shopware runs it ───────────────────────────────────────

    /** @return array<string, array{0: float, 1: float}> */
    private function prices(Cart $cart): array
    {
        return $this->read($this->calculate($cart));
    }

    /** @return array<string, array{0: float, 1: float}> */
    private function read(Cart $cart): array
    {
        $out = [];
        foreach ($cart->getLineItems()->filterType(LineItem::PRODUCT_LINE_ITEM_TYPE) as $line) {
            $price = $line->getPrice();
            self::assertNotNull($price);
            $out[$line->getId()] = [round($price->getUnitPrice(), 6), round($price->getTotalPrice(), 6)];
        }

        return $out;
    }

    /** Collectors by priority, then the product processor, twice, as CartRuleLoader does at least. */
    private function calculate(Cart $cart, ?CartBehavior $behavior = null): Cart
    {
        $behavior ??= new CartBehavior();
        $context = $this->context();
        $quantityPrices = $this->calculator();
        $gateway = $this->createStub(ProductGatewayInterface::class);
        $gateway->method('get')->willReturnCallback(function (array $ids): ProductCollection {
            $this->loads[] = array_values($ids);
            $prices = $this->productPrices();
            $found = array_map(static fn (SalesChannelProductEntity $p) => clone $p, array_intersect_key($this->catalogue, array_flip($ids)));
            $prices->calculate($found, $this->context());

            return new ProductCollection($found);
        });
        $features = $this->createStub(ProductFeatureBuilder::class);
        $hashes = $this->createStub(EntityCacheKeyGenerator::class);
        $hashes->method('getSalesChannelContextHash')->willReturn('shopware');
        $connection = $this->createStub(Connection::class);
        // "When was each product last changed?": not since the cart was stored. So Shopware
        // keeps the price of an unchanged line, which is what these tests are about.
        $stored = [];
        foreach ($cart->getLineItems() as $line) {
            $stored[(string) $line->getReferencedId()] = $line->getDataTimestamp()?->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        }
        $connection->method('fetchAllKeyValue')->willReturn($stored);

        $core = $this->shopwares(ProductCartProcessor::class, [$gateway, $quantityPrices, $features, $this->productPrices(), $hashes, $connection]);
        $pricing = new CombinedQuantityPricing($this->config());
        $combined = new CombinedQuantityPriceCollector($pricing);
        $processors = [5000 => $core, $this->priority(CombinedQuantityPriceCollector::class, 'processor') => $combined];
        krsort($processors);
        $collectors = [
            5000 => $core,
            $this->priority(CombinedQuantityDataCollector::class) => new CombinedQuantityDataCollector($pricing, $gateway),
            $this->priority(CombinedQuantityPriceCollector::class) => $combined,
        ];
        krsort($collectors);

        $data = new CartDataCollection();
        for ($pass = 0; $pass < 2; ++$pass) {
            foreach ($collectors as $collector) {
                $collector->collect($data, $cart, $context, $behavior);
            }
            $next = new Cart($cart->getToken());
            foreach ($processors as $processor) {
                $processor->process($data, $cart, $next, $context, $behavior);
            }
            $cart = $next;
        }
        foreach ($cart->getLineItems() as $line) {
            $line->markUnmodified();
        }

        return $cart;
    }

    /**
     * One of Shopware's classes with the arguments that matter; 6.7 added some after them.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     * @param list<object>    $known
     *
     * @return T
     */
    private function shopwares(string $class, array $known): object
    {
        $parameters = (new \ReflectionClass($class))->getConstructor()?->getParameters() ?? [];
        foreach (\array_slice($parameters, \count($known)) as $parameter) {
            $type = $parameter->getType();
            self::assertInstanceOf(\ReflectionNamedType::class, $type);
            /** @var class-string $needed */
            $needed = $type->getName();
            $known[] = (new \ReflectionClass($needed))->isFinal()
                ? $this->shopwares($needed, [])
                : $this->createStub($needed);
        }

        return new $class(...$known);
    }

    /** The cart as the next request reads it from the database. */
    private function reloaded(Cart $cart): Cart
    {
        $copy = unserialize(serialize($cart));
        self::assertInstanceOf(Cart::class, $copy);

        return $copy;
    }

    private function priority(string $class, string $kind = 'collector'): int
    {
        $xml = simplexml_load_file(__DIR__ . '/../../src/Resources/config/services.xml');
        self::assertNotFalse($xml);
        $xml->registerXPathNamespace('s', 'http://symfony.com/schema/dic/services');
        $tag = $xml->xpath("//s:service[@id='" . $class . "']/s:tag[@name='shopware.cart." . $kind . "']") ?: [];
        self::assertCount(1, $tag, $class . ' is not registered as a cart ' . $kind . '.');
        $priority = (int) $tag[0]['priority'];
        self::assertGreaterThan(4900, $priority, 'Promotions (4900) must see the price that is charged.');

        return $priority;
    }

    private function calculator(): QuantityPriceCalculator
    {
        return new QuantityPriceCalculator(
            new GrossPriceCalculator(new TaxCalculator(), new CashRounding()),
            new NetPriceCalculator(new TaxCalculator(), new CashRounding())
        );
    }

    private function productPrices(): ProductPriceCalculator
    {
        $units = $this->createStub(EntityRepository::class);
        $units->method('search')->willReturn(
            new EntitySearchResult('unit', 0, new UnitCollection(), null, new Criteria(), Context::createDefaultContext())
        );

        return $this->shopwares(ProductPriceCalculator::class, [$units, $this->calculator()]);
    }

    private function config(): SystemConfigService
    {
        $config = $this->createStub(SystemConfigService::class);
        $config->method('getBool')->willReturnCallback(fn (string $key): bool => $key === CombinedQuantityPricing::CONFIG_KEY && $this->on);

        return $config;
    }

    private function context(): SalesChannelContext
    {
        $inner = $this->createStub(Context::class);
        $inner->method('getCurrencyFactor')->willReturn($this->factor);
        $context = $this->createStub(SalesChannelContext::class);
        $context->method('getContext')->willReturn($inner);
        $context->method('getSalesChannelId')->willReturn('channel');
        $context->method('getTaxState')->willReturn($this->taxState);
        $context->method('getCurrencyId')->willReturn($this->currency);
        $context->method('getRuleIds')->willReturn($this->rules);
        $context->method('getItemRounding')->willReturn(new CashRoundingConfig(2, 0.01, true));
        $context->method('getTaxRules')->willReturn(new TaxCollection());
        $context->method('buildTaxRules')->willReturnCallback(static fn () => new TaxRuleCollection([new TaxRule(25.0)]));

        return $context;
    }

    // ── Products ────────────────────────────────────────────────────────────

    /** @param array<string, int> $quantities */
    private function cart(array $quantities): Cart
    {
        $cart = new Cart('token');
        foreach ($quantities as $id => $quantity) {
            $cart->add($this->line($id, $quantity));
        }

        return $cart;
    }

    private function line(string $id, int $quantity): LineItem
    {
        $line = new LineItem($id, LineItem::PRODUCT_LINE_ITEM_TYPE, $id, $quantity);
        $line->setStackable(true)->setRemovable(true);
        $line->markModified();

        return $line;
    }

    /**
     * @param list<array{0: int, 1: ?int, 2: float, 3?: float}>      $steps  From, to, price, list price.
     * @param list<array{0: int, 1: ?int, 2: float, 3?: float}>|null $dealer The same for the dealers' rule.
     */
    private function product(string $id, ?string $parentId, float $price, array $steps, ?array $dealer = null): SalesChannelProductEntity
    {
        $prices = new ProductPriceCollection();
        foreach ([self::EVERYONE => $steps, self::DEALERS => $dealer ?? []] as $rule => $list) {
            foreach ($list as $i => $step) {
                $entity = new ProductPriceEntity();
                $entity->setId($id . $rule . $i);
                $entity->setProductId($id);
                $entity->setRuleId($rule);
                $entity->setQuantityStart($step[0]);
                $entity->setQuantityEnd($step[1]);
                $entity->setPrice($this->money($step[2], $step[3] ?? null));
                $prices->add($entity);
            }
        }
        $product = new SalesChannelProductEntity();
        $product->setId($id);
        $product->setUniqueIdentifier($id);
        $product->setParentId($parentId);
        $product->setTaxId('tax');
        $product->setPrice($this->money($price));
        $product->setPrices($prices);
        $product->setProductNumber('SKU-' . substr($id, 0, 2));
        $product->setTranslated(['name' => 'Shirt', 'customFields' => []]);
        $product->setStates(['is-physical']);
        if (method_exists($product, 'setType')) {
            $product->setType('physical');
        }
        $product->setStock(1000);
        $product->setIsCloseout(false);
        $product->setIsNew(false);
        $product->setCalculatedMaxPurchase(1000);
        $product->setCreatedAt(new \DateTimeImmutable('2026-01-01'));
        $product->setMarkAsTopseller(false);
        $product->setShippingFree(false);

        return $product;
    }

    private function money(float $gross, ?float $list = null): PriceCollection
    {
        return new PriceCollection([new Price(
            self::EURO,
            $gross / 1.25,
            $gross,
            true,
            $list === null ? null : new Price(self::EURO, $list / 1.25, $list, true)
        )]);
    }
}
