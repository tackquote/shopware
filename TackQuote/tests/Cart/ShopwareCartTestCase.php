<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Test\Cart;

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
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRule;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Cart\Tax\TaxCalculator;
use Shopware\Core\Checkout\Customer\CustomerEntity;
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
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\System\Tax\TaxCollection;
use Shopware\Core\System\Unit\UnitCollection;
use TackQuote\TackQuote\Cart\CombinedQuantityDataCollector;
use TackQuote\TackQuote\Cart\CombinedQuantityPriceCollector;
use TackQuote\TackQuote\Service\CombinedQuantityPricing;

/**
 * A catalogue and a cart run through Shopware's OWN product collector, price calculator and
 * tax calculators, in the order services.xml gives. Only the database is replaced.
 */
abstract class ShopwareCartTestCase extends TestCase
{
    protected const PARENT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    protected const RED = 'a1000000000000000000000000000000';
    protected const BLUE = 'a2000000000000000000000000000000';
    protected const OWN = 'a3000000000000000000000000000000';
    protected const OTHER = 'b1000000000000000000000000000000';
    protected const SINGLE = 'c1000000000000000000000000000000';
    protected const EVERYONE = '11111111111111111111111111111111';
    protected const DEALERS = '22222222222222222222222222222222';
    protected const EURO = Defaults::CURRENCY;
    protected const DOLLAR = 'dddddddddddddddddddddddddddddddd';

    /** @var array<string, SalesChannelProductEntity> */
    protected array $catalogue = [];

    /** @var list<list<string>> */
    protected array $loads = [];

    protected bool $on = true;
    protected ?CustomerEntity $customer = null;
    protected string $taxState = CartPrice::TAX_STATE_GROSS;
    protected string $currency = self::EURO;
    protected float $factor = 1.0;

    /** @var list<string> */
    protected array $rules = [self::EVERYONE];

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

    // ── The cart, as Shopware runs it ───────────────────────────────────────

    /** @return array<string, array{0: float, 1: float}> */
    protected function prices(Cart $cart): array
    {
        return $this->read($this->calculate($cart));
    }

    /** @return array<string, array{0: float, 1: float}> */
    protected function read(Cart $cart): array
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
    protected function calculate(Cart $cart, ?CartBehavior $behavior = null): Cart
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
        // "When was each product last changed?": 6.7 then keeps the price of an unchanged line.
        // 6.5 and 6.6 compare that date with the time of their own last load, so they load again.
        $stored = array_map(
            static fn (SalesChannelProductEntity $p): ?string => ($p->getUpdatedAt() ?? $p->getCreatedAt())?->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            $this->catalogue
        );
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
    protected function shopwares(string $class, array $known): object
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
    protected function reloaded(Cart $cart): Cart
    {
        $copy = unserialize(serialize($cart));
        self::assertInstanceOf(Cart::class, $copy);

        return $copy;
    }

    protected function priority(string $class, string $kind = 'collector'): int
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

    protected function calculator(): QuantityPriceCalculator
    {
        return new QuantityPriceCalculator(
            new GrossPriceCalculator(new TaxCalculator(), new CashRounding()),
            new NetPriceCalculator(new TaxCalculator(), new CashRounding())
        );
    }

    protected function productPrices(): ProductPriceCalculator
    {
        $units = $this->createStub(EntityRepository::class);
        $units->method('search')->willReturn(
            new EntitySearchResult('unit', 0, new UnitCollection(), null, new Criteria(), Context::createDefaultContext())
        );

        return $this->shopwares(ProductPriceCalculator::class, [$units, $this->calculator()]);
    }

    protected function config(): SystemConfigService
    {
        $config = $this->createStub(SystemConfigService::class);
        $config->method('getBool')->willReturnCallback(fn (string $key, ?string $channel = null): bool => $key === CombinedQuantityPricing::CONFIG_KEY && $channel === 'channel' && $this->on);

        return $config;
    }

    protected function context(): SalesChannelContext
    {
        $inner = $this->createStub(Context::class);
        $inner->method('getCurrencyFactor')->willReturn($this->factor);
        $context = $this->createStub(SalesChannelContext::class);
        $context->method('getContext')->willReturn($inner);
        $context->method('getSalesChannelId')->willReturn('channel');
        $context->method('getToken')->willReturn('token');
        $context->method('getPermissions')->willReturn([]);
        $context->method('getCustomer')->willReturn($this->customer);
        $currency = new CurrencyEntity();
        $currency->setId($this->currency);
        $currency->setIsoCode($this->currency === self::EURO ? 'EUR' : 'USD');
        $context->method('getCurrency')->willReturn($currency);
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
    protected function cart(array $quantities): Cart
    {
        $cart = new Cart('token');
        foreach ($quantities as $id => $quantity) {
            $cart->add($this->line($id, $quantity));
        }

        return $cart;
    }

    protected function line(string $id, int $quantity): LineItem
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
    protected function product(string $id, ?string $parentId, float $price, array $steps, ?array $dealer = null): SalesChannelProductEntity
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

    protected function money(float $gross, ?float $list = null): PriceCollection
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
