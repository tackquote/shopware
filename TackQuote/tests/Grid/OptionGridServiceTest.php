<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Test\Grid;

use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartRuleLoader;
use Shopware\Core\Checkout\Cart\LineItemFactoryRegistry;
use Shopware\Core\Checkout\Cart\Price\CashRounding;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\RuleLoaderResult;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Product\Aggregate\ProductMedia\ProductMediaEntity;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\Detail\ProductConfiguratorLoader;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionCollection;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionEntity;
use Shopware\Core\Content\Property\PropertyGroupCollection;
use Shopware\Core\Content\Property\PropertyGroupEntity;
use Shopware\Core\Content\Rule\RuleCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\Translation\TranslatorInterface;
use TackQuote\TackQuote\Grid\GridCart;
use TackQuote\TackQuote\Grid\GridRateLimit;
use TackQuote\TackQuote\Grid\OptionGridService;
use TackQuote\TackQuote\Service\CombinedQuantityPricing;
use TackQuote\TackQuote\Service\QuoteOnlyModeService;
use TackQuote\TackQuote\Service\TackQuoteApiClient;
use TackQuote\TackQuote\Test\Cart\ShopwareCartTestCase;

/**
 * The grid's answers beside Shopware's own cart calculation (ShopwareCartTestCase): the
 * price in the grid is compared with the line the same cart then charges.
 */
class OptionGridServiceTest extends ShopwareCartTestCase
{
    /** @var array<string, mixed> */
    private array $settings = [
        'TackQuote.config.apiKey' => 'key',
        'TackQuote.config.apiUrl' => 'https://tack.test/v1',
        OptionGridService::CONFIG_ENABLED => true,
        OptionGridService::CONFIG_VISITOR_PRICES => true,
    ];

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>, 3: list<string>, 4: array<string, mixed>}> */
    private array $asked = [];

    /** @var array<string, mixed>|null */
    private ?array $ping = ['ok' => true, 'capabilities' => ['option_grid']];
    /** @var array<string, mixed>|null */
    private ?array $layout = null;

    private Cart $stored;
    private int $adds = 0;
    private bool $blockedByAnother = false;
    private ArrayAdapter $cache;
    private ?SalesChannelContext $asking = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cache = new ArrayAdapter();
        $this->stored = new Cart('token');
        foreach ([self::RED => ['red', 's'], self::BLUE => ['blue', 's'], self::OWN => ['red', '38']] as $id => $options) {
            $this->catalogue[$id]->setOptionIds($options);
        }
        $this->layout = ['status' => 'ok', 'grid' => [
            'kind' => 'grid', 'rowAxis' => 'Color', 'columnAxis' => 'Size', 'groupAxis' => null,
            'rows' => ['Blue', 'Red'], 'columns' => ['S', '38'], 'groups' => [],
            'cells' => [
                ['id' => self::BLUE, 'row' => 0, 'column' => 0, 'group' => null, 'label' => 'Blue, S', 'min' => 1, 'step' => 1, 'max' => null],
                ['id' => self::RED, 'row' => 1, 'column' => 0, 'group' => null, 'label' => 'Red, S', 'min' => 1, 'step' => 1, 'max' => null],
                ['id' => self::OWN, 'row' => 1, 'column' => 1, 'group' => null, 'label' => 'Red, 38', 'min' => 1, 'step' => 1, 'max' => null],
            ],
            'minTotal' => null, 'maxTotal' => null, 'maxLines' => 100,
        ]];
    }

    // ── What is shown ───────────────────────────────────────────────────────

    public function testTheGridHasTheShopsNamesPricesAndText(): void
    {
        $answer = $this->grid()->describe(self::RED, $this->context());

        self::assertNotNull($answer);
        self::assertSame('ok', $answer['status']);
        self::assertSame('store', $answer['prices']);
        self::assertTrue($answer['cart']);
        self::assertSame('EUR', $answer['grid']['currency']);
        self::assertSame('Shirt', $answer['grid']['name']);
        self::assertSame(
            [[self::BLUE, 'Shirt (Blue, S)', 'SKU-a2', 10.0], [self::RED, 'Shirt (Red, S)', 'SKU-a1', 10.0], [self::OWN, 'Shirt (Red, 38)', 'SKU-a3', 20.0]],
            array_map(static fn (array $c): array => [$c['id'], $c['name'], $c['sku'], $c['unitPrice']], $answer['grid']['cells'])
        );
        self::assertSame('tackQuote.grid.grid_add_all', $answer['text']['tackquote.widget.grid_add_all']);
    }

    public function testTackQuoteIsAskedAsItsContractSays(): void
    {
        $this->grid()->describe(self::RED, $this->context());

        self::assertSame(['GET', 'https://tack.test/v1/integrations/shopware/ping'], \array_slice($this->asked[0], 0, 2));
        [$method, $url, $body, $headers] = $this->asked[1];
        self::assertSame(['POST', 'https://tack.test/v1/storefront-pricing/option-grid'], [$method, $url]);
        self::assertContains('X-API-Key: key', $headers);
        self::assertSame([0, 8.0], [$this->asked[1][4]['max_redirects'], (float) $this->asked[1][4]['max_duration']], 'The key goes nowhere else, and a page never waits long.');
        // Never a buyer: this cart charges the shop's own price. An unknown field is refused.
        self::assertSame(['currency', 'options', 'variants'], array_keys($body));
        self::assertSame([['name' => 'Color', 'values' => ['Blue', 'Red']], ['name' => 'Size', 'values' => ['S', '38']]], $body['options']);
        self::assertSame(['id' => self::RED, 'sku' => 'SKU-a1', 'name' => 'Shirt (Red, S)', 'values' => ['Red', 'S']], $body['variants'][0]);
        self::assertCount(3, $body['variants']);
    }

    public function testAnOlderServerIsNeverAskedForAGrid(): void
    {
        foreach ([['ok' => true], ['ok' => true, 'capabilities' => ['lifecycle']], ['ok' => true, 'capabilities' => ['option_grid_needs_key']], null] as $ping) {
            $this->ping = $ping;
            $this->asked = [];
            $this->cache->clear();
            self::assertNull($this->grid()->describe(self::RED, $this->context()));
            self::assertCount(1, $this->asked, 'Only the ping.');
        }
    }

    public function testSwitchedOffOrNotConnectedNothingIsAsked(): void
    {
        foreach ([[OptionGridService::CONFIG_ENABLED, false], ['TackQuote.config.apiKey', '']] as [$key, $value]) {
            $before = $this->settings;
            $this->settings[$key] = $value;
            self::assertNull($this->grid()->describe(self::RED, $this->context()));
            self::assertNull($this->grid()->check(self::RED, [self::RED => 1], $this->context()));
            self::assertNull($this->grid()->add(self::RED, [self::RED => 1], $this->context()));
            $this->settings = $before;
        }
        self::assertSame([], $this->asked);
        self::assertSame(0, $this->adds);
    }

    public function testNoGridWhenTackQuoteSaysNoneOrSendsAnUnknownBox(): void
    {
        $layout = $this->layout;
        $this->layout = ['status' => 'none'];
        self::assertNull($this->grid()->describe(self::RED, $this->context()));
        $this->layout = $layout;
        $this->layout['grid']['cells'][0]['id'] = self::OTHER;
        $this->cache->clear();
        self::assertNull($this->grid()->describe(self::RED, $this->context()));
        $this->layout = null;
        $this->cache->clear();
        self::assertNull($this->grid()->describe(self::RED, $this->context()));
    }

    public function testNoGridForAProductWithoutVariantsOrABadId(): void
    {
        foreach ([self::SINGLE, self::OTHER, 'x', ''] as $id) {
            self::assertNull($this->grid()->describe($id, $this->context()), $id);
        }
        // Two variants that read the same cannot be told apart.
        $this->catalogue[self::BLUE]->setOptionIds(['red', 's']);
        self::assertNull($this->grid()->describe(self::RED, $this->context()));
        // One variant left: the normal product form is enough.
        unset($this->catalogue[self::BLUE], $this->catalogue[self::OWN]);
        self::assertNull($this->grid()->check(self::RED, [self::RED => 1], $this->context()));
    }

    public function testTheLayoutIsKeptButPricesAreNot(): void
    {
        $this->grid()->describe(self::RED, $this->context());
        $this->catalogue[self::RED] = $this->product(self::RED, self::PARENT, 7.0, []);
        $this->catalogue[self::RED]->setOptionIds(['red', 's']);
        $answer = $this->grid()->describe(self::RED, $this->context());

        self::assertCount(2, $this->asked);
        self::assertSame(7.0, $answer['grid']['cells'][1]['unitPrice'] ?? null);
    }

    public function testVisitorPricesSwitch(): void
    {
        $shown = fn (): array => [
            $this->grid()->describe(self::RED, $this->context()),
            $this->grid()->check(self::RED, [self::RED => 2], $this->context()),
        ];
        unset($this->settings[OptionGridService::CONFIG_VISITOR_PRICES]);
        self::assertSame('store', $shown()[0]['prices'] ?? null, 'On before it was ever saved.');

        $this->settings[OptionGridService::CONFIG_VISITOR_PRICES] = false;
        foreach ([null, $this->customer(true)] as $visitor) {
            $this->customer = $visitor;
            [$grid, $check] = $shown();
            self::assertNull($grid['prices'] ?? null);
            self::assertSame('sign_in', $grid['noPrice'] ?? null);
            self::assertArrayNotHasKey('breaks', $grid['grid'] ?? []);
            self::assertStringNotContainsString('rice"', (string) json_encode([$grid['grid'] ?? null, $check['lines'] ?? null]));
            self::assertStringNotContainsString('otal"', (string) json_encode($check['lines'] ?? null));
            self::assertArrayNotHasKey('total', $check ?? []);
        }
        $this->customer = $this->customer(false);
        [$grid, $check] = $shown();
        self::assertSame('store', $grid['prices'] ?? null);
        self::assertSame(20.0, $check['total'] ?? null);
    }

    public function testTheNoteAboutStepsFollowsTheSwitch(): void
    {
        self::assertSame('together', $this->grid()->describe(self::RED, $this->context())['grid']['breaks'] ?? null);
        $this->on = false;
        self::assertSame('each', $this->grid()->describe(self::RED, $this->context())['grid']['breaks'] ?? null);
        foreach ([self::RED => ['red', 's'], self::BLUE => ['blue', 's'], self::OWN => ['red', '38']] as $id => $options) {
            $this->catalogue[$id] = $this->product($id, self::PARENT, 10.0, []);
            $this->catalogue[$id]->setOptionIds($options);
        }
        self::assertArrayNotHasKey('breaks', $this->grid()->describe(self::RED, $this->context())['grid'] ?? []);
    }

    public function testStockNotesAndPictures(): void
    {
        $this->catalogue[self::RED]->setCalculatedMaxPurchase(0);
        $this->catalogue[self::BLUE]->setReleaseDate(new \DateTimeImmutable('+1 month'));
        $this->catalogue[self::OWN]->setStock(0);
        $this->catalogue[self::OWN]->setDeliveryTimeId('soon');
        $this->catalogue[self::OWN]->setRestockTime(5);
        foreach ([self::RED => 'red', self::BLUE => 'blue', self::OWN => 'red'] as $id => $picture) {
            $this->picture($id, $picture);
        }
        $grid = $this->grid()->describe(self::RED, $this->context())['grid'] ?? [];
        self::assertSame(['preorder', 'sold_out', 'backorder'], array_column($grid['cells'], 'stock'));
        self::assertSame(['/blue.jpg', '/red.jpg'], $grid['images']);

        // The red row has two pictures: none is its own, and one picture alone says nothing.
        $this->picture(self::OWN, 'other');
        self::assertArrayNotHasKey('images', $this->grid()->describe(self::RED, $this->context())['grid'] ?? []);
    }

    // ── The price is the cart's ─────────────────────────────────────────────

    /** @return iterable<string, array{bool, string, array<string, int>, array<string, int>}> */
    public static function carts(): iterable
    {
        foreach ([true, false] as $on) {
            foreach ([CartPrice::TAX_STATE_GROSS, CartPrice::TAX_STATE_NET] as $tax) {
                $name = ($on ? 'on' : 'off') . ', ' . $tax . ', ';
                yield $name . 'empty cart' => [$on, $tax, [], [self::RED => 5, self::BLUE => 6]];
                yield $name . 'some in the cart' => [$on, $tax, [self::RED => 4, self::OTHER => 30], [self::RED => 3, self::BLUE => 3]];
                yield $name . 'own steps' => [$on, $tax, [self::BLUE => 15], [self::OWN => 6]];
                yield $name . 'one unit' => [$on, $tax, [], [self::BLUE => 1]];
            }
        }
    }

    /**
     * @param array<string, int> $had
     * @param array<string, int> $typed
     */
    #[DataProvider('carts')]
    public function testTheGridShowsWhatTheCartThenCharges(bool $on, string $tax, array $had, array $typed): void
    {
        $this->on = $on;
        $this->taxState = $tax;
        $this->stored = $this->calculate($this->cart($had));
        $before = serialize($this->stored);

        $this->asking = $this->context();
        $check = $this->grid()->check(self::RED, $typed, $this->asking);
        self::assertSame([], $check['problems'] ?? null);
        self::assertSame($before, serialize($this->stored), 'Looking at a price must not change the cart.');

        $this->grid()->add(self::RED, $typed, $this->context());
        $charged = $this->read($this->stored);
        $total = 0.0;
        foreach ($check['lines'] ?? [] as $line) {
            self::assertSame($charged[$line['id']][0], $line['unitPrice'], $line['id']);
            self::assertEqualsWithDelta($line['unitPrice'] * $line['quantity'], $line['lineTotal'], 0.001);
            $total += $line['lineTotal'];
        }
        self::assertCount(\count($typed), $check['lines'] ?? []);
        self::assertEqualsWithDelta($total, $check['total'] ?? null, 0.001);
        self::assertSame(0, $check['unpriced'] ?? null);
    }

    public function testTheSwitchChangesTheShownPrice(): void
    {
        $typed = [self::RED => 5, self::BLUE => 6];
        self::assertSame([8.0, 8.0], array_column($this->grid()->check(self::RED, $typed, $this->context())['lines'] ?? [], 'unitPrice'));
        $this->on = false;
        self::assertSame([10.0, 10.0], array_column($this->grid()->check(self::RED, $typed, $this->context())['lines'] ?? [], 'unitPrice'));
    }

    public function testTheFirstPriceCountsWhatIsInTheCart(): void
    {
        $this->stored = $this->calculate($this->cart([self::RED => 9]));
        $prices = fn (): array => array_column($this->grid()->describe(self::RED, $this->context())['grid']['cells'] ?? [], 'unitPrice', 'id');
        self::assertSame([self::BLUE => 8.0, self::RED => 8.0, self::OWN => 20.0], $prices());
        $this->on = false;
        self::assertSame([self::BLUE => 10.0, self::RED => 8.0, self::OWN => 20.0], $prices());
    }

    // ── What the cart would not take ────────────────────────────────────────

    /** @return iterable<string, array{array<string, int|bool>, int, int, string, array<string, int>}> */
    public static function limits(): iterable
    {
        yield 'below the minimum' => [['min' => 5], 0, 3, 'MIN_ORDER_QTY', ['limit' => 5, 'use' => 5]];
        yield 'over the maximum' => [['max' => 8], 0, 9, 'MAX_ORDER_QTY', ['limit' => 8, 'use' => 8]];
        yield 'over the maximum with the cart' => [['max' => 8], 6, 3, 'MAX_ORDER_QTY', ['limit' => 8, 'use' => 2]];
        yield 'cart already full' => [['max' => 8], 8, 1, 'MAX_ORDER_QTY', ['limit' => 8]];
        yield 'over the stock' => [['max' => 4, 'stock' => 4], 0, 5, 'INSUFFICIENT_STOCK', ['limit' => 4, 'use' => 4]];
        yield 'packs' => [['min' => 6, 'step' => 6], 0, 7, 'ORDER_MULTIPLE', ['limit' => 6, 'use' => 12]];
        yield 'packs, last one' => [['min' => 6, 'step' => 6, 'max' => 12], 0, 11, 'ORDER_MULTIPLE', ['limit' => 6, 'use' => 12]];
        yield 'steps from an odd minimum' => [['min' => 3, 'step' => 5], 0, 4, 'STORE_REFUSED', ['use' => 8]];
        yield 'sold out' => [['max' => 0, 'stock' => 0], 0, 1, 'SOLD_OUT', []];
    }

    /**
     * @param array<string, int|bool> $rule
     * @param array<string, int>      $numbers
     */
    #[DataProvider('limits')]
    public function testShopwaresOwnLimits(array $rule, int $had, int $typed, string $code, array $numbers): void
    {
        if ($had > 0) {
            $this->stored = $this->calculate($this->cart([self::RED => $had]));
        }
        $red = $this->catalogue[self::RED];
        $red->setMinPurchase($rule['min'] ?? 1);
        $red->setPurchaseSteps($rule['step'] ?? 1);
        $red->setCalculatedMaxPurchase($rule['max'] ?? 1000);
        if (isset($rule['stock'])) {
            $red->setIsCloseout(true);
            $red->setStock($rule['stock']);
            $red->setAvailableStock($rule['stock']);
        }
        $check = $this->grid()->check(self::RED, [self::RED => $typed, self::BLUE => 1], $this->context());
        self::assertCount(1, $check['problems'] ?? []);
        $problem = $check['problems'][0];
        self::assertSame([self::RED, $code, 'cart'], [$problem['id'], $problem['code'], $problem['blocks']]);
        ksort($numbers);
        $got = array_intersect_key($problem, ['limit' => 1, 'use' => 1]);
        ksort($got);
        self::assertSame($numbers, $got);
        self::assertSame(0, $check['unpriced'] ?? null, 'It can still be quoted, so it keeps a price.');

        // The suggested quantity is one the cart takes.
        if (isset($problem['use'])) {
            self::assertSame([], $this->grid()->check(self::RED, [self::RED => $problem['use']], $this->context())['problems'] ?? null);
        }
    }

    public function testARuleOfAnotherExtensionIsSaidToo(): void
    {
        $this->blockedByAnother = true;
        $problems = $this->grid()->check(self::RED, [self::RED => 2], $this->context())['problems'] ?? [];
        self::assertSame(['STORE_REFUSED'], array_column($problems, 'code'));
    }

    /** @return iterable<string, array{array<string, int|null>, int, string|null, array<string, int>}> */
    public static function sellersRules(): iterable
    {
        // Each row is what TackQuote's own check answers for the same rule and quantity.
        yield 'right' => [['min' => 12, 'step' => 6, 'max' => 24], 18, null, []];
        yield 'the least' => [['min' => 12, 'step' => 6, 'max' => 24], 12, null, []];
        yield 'the most' => [['min' => 12, 'step' => 6, 'max' => 24], 24, null, []];
        yield 'too few' => [['min' => 12, 'step' => 6, 'max' => 24], 6, 'MIN_ORDER_QTY', ['limit' => 12, 'use' => 12]];
        yield 'too many' => [['min' => 12, 'step' => 6, 'max' => 26], 30, 'MAX_ORDER_QTY', ['limit' => 26, 'use' => 24]];
        yield 'not a pack' => [['min' => 12, 'step' => 6, 'max' => 24], 13, 'ORDER_MULTIPLE', ['limit' => 6, 'use' => 18]];
        yield 'not a pack, under the least' => [['min' => 12, 'step' => 6, 'max' => null], 5, 'ORDER_MULTIPLE', ['limit' => 6, 'use' => 12]];
        yield 'not a pack, over the most' => [['min' => 6, 'step' => 6, 'max' => 10], 11, 'ORDER_MULTIPLE', ['limit' => 6, 'use' => 6]];
        yield 'no quantity fits' => [['min' => 12, 'step' => 12, 'max' => 10], 12, 'MAX_ORDER_QTY', ['limit' => 10]];
    }

    /**
     * @param array<string, int|null> $rule
     * @param array<string, int>      $numbers
     */
    #[DataProvider('sellersRules')]
    public function testTheSellersRulesAreReadFromTheLayout(array $rule, int $typed, ?string $code, array $numbers): void
    {
        $this->layout['grid']['cells'][1] = $rule + $this->layout['grid']['cells'][1];
        $problems = $this->grid()->check(self::RED, [self::RED => $typed, self::BLUE => 1], $this->context())['problems'] ?? null;
        if ($code === null) {
            self::assertSame([], $problems);

            return;
        }
        self::assertCount(1, $problems ?? []);
        self::assertSame([self::RED, $code, 'all'], [$problems[0]['id'], $problems[0]['code'], $problems[0]['blocks']]);
        self::assertEquals($numbers, array_intersect_key($problems[0], ['limit' => 1, 'use' => 1]));
    }

    public function testTheSellersTotalAcrossAllVariants(): void
    {
        $this->layout['grid']['minTotal'] = 10;
        $this->layout['grid']['maxTotal'] = 20;
        $this->stored = $this->calculate($this->cart([self::OWN => 9]));
        $said = fn (int $red): array => array_map(
            static fn (array $p): array => [$p['id'], $p['code'], $p['limit'], $p['actual'], $p['blocks']],
            $this->grid()->check(self::RED, [self::RED => $red, self::BLUE => 5], $this->context())['problems'] ?? []
        );
        self::assertSame([[null, 'MIN_PARENT_QTY', 10, 9, 'all']], $said(4), 'The cart is not counted; the grid itself allows for it.');
        self::assertSame([], $said(5));
        self::assertSame([], $said(15));
        self::assertSame([[null, 'MAX_PARENT_QTY', 20, 21, 'all']], $said(16));
    }

    public function testTheSellersRuleIsSaidBeforeTheShops(): void
    {
        $this->layout['grid']['cells'][1] = ['min' => 4, 'step' => 4] + $this->layout['grid']['cells'][1];
        $this->catalogue[self::RED]->setCalculatedMaxPurchase(5);
        $check = $this->grid()->check(self::RED, [self::RED => 6], $this->context());
        self::assertSame(['ORDER_MULTIPLE'], array_column($check['problems'] ?? [], 'code'));
    }

    public function testWithoutAnAnswerTheShopsOwnPriceAndRulesStillHold(): void
    {
        $this->layout = null;
        $check = $this->grid()->check(self::RED, [self::RED => 2], $this->context());
        self::assertSame([20.0, []], [$check['total'] ?? null, $check['problems'] ?? null]);
    }

    /** A visitor's typing must not cost calls. */
    public function testTypingNeverAsksTackQuote(): void
    {
        $this->grid()->describe(self::RED, $this->context());
        self::assertCount(2, $this->asked, 'The ping and the layout.');
        for ($i = 1; $i <= 40; ++$i) {
            $this->customer = $i % 2 ? null : $this->customer(false);
            $this->stored = $this->calculate($this->cart([self::BLUE => $i]));
            self::assertNotNull($this->grid()->check($i % 3 ? self::RED : self::BLUE, [self::RED => $i], $this->context()));
        }
        $this->grid()->add(self::RED, [self::RED => 1], $this->context());
        self::assertCount(2, $this->asked);
    }

    public function testTheWholeShopAsksOnlySoOften(): void
    {
        for ($i = 0; $i < 70; ++$i) {
            // As another product each time.
            $this->catalogue[self::RED]->setProductNumber('SKU-' . $i);
            $shown = $this->grid()->describe(self::RED, $this->context());
            self::assertSame($i < 60, $shown !== null, (string) $i);
        }
        self::assertCount(61, $this->asked);
        self::assertSame(20.0, $this->grid()->check(self::RED, [self::RED => 2], $this->context())['total'] ?? null);
    }

    public function testHowLongAnswersAreKept(): void
    {
        $kept = (new \ReflectionClass(OptionGridService::class))->getConstants();
        self::assertSame(1800, $kept['LAYOUT_SECONDS'], 'The README says 30 minutes.');
        self::assertSame(3600, $kept['CAPABILITY_SECONDS']);
        self::assertSame(1800, $kept['NO_CAPABILITY_SECONDS'], 'The ping counts toward the allowance.');
    }

    public function testWithoutANewAnswerTheLastOneStays(): void
    {
        [$ping, $layout] = [$this->ping, $this->layout];
        $layout['grid']['cells'][1]['min'] = 5;
        $this->layout = $layout;
        $first = $this->grid()->describe(self::RED, $this->context());
        self::assertNotNull($first);

        // Both answers are due and TackQuote is away, twice.
        for ($i = 0; $i < 2; ++$i) {
            $this->ping = $this->layout = null;
            $this->due();
            $this->asked = [];
            self::assertEquals($first, $this->grid()->describe(self::RED, $this->context()));
            self::assertCount(2, $this->asked, 'It was asked again.');
            $check = $this->grid()->check(self::RED, [self::RED => 2], $this->context());
            self::assertSame(['MIN_ORDER_QTY'], array_column($check['problems'] ?? [], 'code'));
            self::assertCount(2, $this->asked, 'And not on every page.');
        }

        // Back, with another rule.
        $layout['grid']['cells'][1]['min'] = 7;
        [$this->ping, $this->layout] = [$ping, $layout];
        $this->due();
        self::assertSame(7, $this->grid()->describe(self::RED, $this->context())['grid']['cells'][1]['min'] ?? null);
        $this->layout = null;
        $this->due();
        self::assertSame(7, $this->grid()->describe(self::RED, $this->context())['grid']['cells'][1]['min'] ?? null, 'The newest answer is the last one.');
    }

    public function testNoGridIsAnAnswerThatReplacesTheLast(): void
    {
        [$ping, $layout] = [$this->ping, $this->layout];
        foreach (['layout' => ['status' => 'none'], 'ping' => ['ok' => true]] as $which => $no) {
            [$this->ping, $this->layout] = [$ping, $layout];
            $this->cache->clear();
            self::assertNotNull($this->grid()->describe(self::RED, $this->context()));
            $this->{$which} = $no;
            $this->due();
            self::assertNull($this->grid()->describe(self::RED, $this->context()));
            $this->{$which} = null;
            $this->due();
            self::assertNull($this->grid()->describe(self::RED, $this->context()), 'The grid that was switched off does not come back.');
        }
    }

    public function testACheckKnowsTheCartAndTheProduct(): void
    {
        $this->stored = $this->calculate($this->cart([self::BLUE => 7, self::OTHER => 2]));
        $check = $this->grid()->check(self::RED, [self::RED => 2, self::OTHER => 3], $this->context());
        self::assertSame([self::OTHER], array_column($check['problems'] ?? [], 'id'), 'Only variants of the shown product.');
        self::assertSame('NOT_AVAILABLE', $check['problems'][0]['code']);
        self::assertArrayNotHasKey('total', $check, 'One line has no price, so there is no total.');
        self::assertEquals((object) [self::BLUE => 7], $check['cart']['units']);
        self::assertSame(9, $check['cart']['count']);
    }

    public function testTooManyLinesAreNotSentAnywhere(): void
    {
        $lines = [];
        for ($i = 0; $i < 101; ++$i) {
            $lines[str_pad(dechex($i), 32, 'e', \STR_PAD_LEFT)] = 1;
        }
        $check = $this->grid()->check(self::RED, $lines, $this->context());
        self::assertSame(['TOO_MANY_LINES'], array_column($check['problems'] ?? [], 'code'));
        self::assertSame([], $this->asked);
    }

    // ── Adding ──────────────────────────────────────────────────────────────

    public function testAddSaysWhatTheCartTook(): void
    {
        $this->catalogue[self::BLUE]->setCalculatedMaxPurchase(4);
        $this->catalogue[self::OWN]->setCalculatedMaxPurchase(0);
        $done = $this->grid()->add(self::RED, [self::RED => 3, self::BLUE => 6, self::OWN => 1, self::OTHER => 2], $this->context());

        self::assertSame([self::RED], $done['added'] ?? null);
        self::assertSame([self::BLUE, self::OWN, self::OTHER], $done['refused'] ?? null);
        self::assertEquals((object) [self::BLUE => 'tackQuote.grid.partly 4'], $done['reasons']);
        self::assertEquals((object) [self::RED => 3, self::BLUE => 4], $done['cart']['units']);
        self::assertNull($this->stored->get(self::OTHER), 'Another product cannot be added through this grid.');
    }

    public function testQuoteOnlyShopAddsNothing(): void
    {
        $this->settings[QuoteOnlyModeService::CONFIG_ENABLED] = true;
        $done = $this->grid()->add(self::RED, [self::RED => 3], $this->context());
        self::assertSame([[], [self::RED], 0], [$done['added'] ?? null, $done['refused'] ?? null, $this->adds]);
        self::assertFalse($this->grid()->describe(self::RED, $this->context())['cart'] ?? null);
    }

    /** The time to ask TackQuote again has come; its last answers are still kept. */
    private function due(): void
    {
        foreach (array_keys($this->cache->getValues()) as $key) {
            if (preg_match('/^tackquote-grid-(capability|layout)-/', (string) $key)) {
                $this->cache->deleteItem((string) $key);
            }
        }
    }

    // ── The shop around it ──────────────────────────────────────────────────

    private function grid(): OptionGridService
    {
        $config = $this->config();
        $loader = $this->createStub(CartRuleLoader::class);
        $loader->method('loadByCart')->willReturnCallback(function ($context, Cart $cart): RuleLoaderResult {
            self::assertNotSame($this->asking, $context, 'The loader writes into the context it is given.');
            $cart = $this->calculate($cart);
            if ($this->blockedByAnother) {
                $cart->remove(self::RED);
            }

            return new RuleLoaderResult($cart, new RuleCollection());
        });
        $carts = $this->createStub(CartService::class);
        $carts->method('getCart')->willReturnCallback(fn (): Cart => $this->stored);
        $carts->method('add')->willReturnCallback(function (Cart $cart, array $items): Cart {
            ++$this->adds;
            foreach ($items as $item) {
                $cart->add($item);
            }

            return $this->stored = $this->calculate($cart);
        });
        $items = $this->createStub(LineItemFactoryRegistry::class);
        $items->method('create')->willReturnCallback(fn (array $data) => $this->line($data['id'], $data['quantity']));
        $products = $this->createStub(SalesChannelRepository::class);
        $products->method('search')->willReturnCallback(function (Criteria $criteria): EntitySearchResult {
            $parent = $criteria->getFilters()[0] ?? null;
            $found = array_map(static fn (SalesChannelProductEntity $p) => clone $p, array_filter(
                $this->catalogue,
                static fn (SalesChannelProductEntity $p): bool => $parent === null
                    ? \in_array($p->getId(), $criteria->getIds(), true)
                    : $p->getParentId() === $parent->getValue()
            ));
            $this->productPrices()->calculate($found, $this->context());

            return new EntitySearchResult('sales_channel_product', \count($found), new ProductCollection($found), null, $criteria, Context::createDefaultContext());
        });
        $configurator = $this->createStub(ProductConfiguratorLoader::class);
        $configurator->method('load')->willReturnCallback(fn () => new PropertyGroupCollection([
            $this->group('Color', ['blue' => 'Blue', 'red' => 'Red']), $this->group('Size', ['s' => 'S', '38' => '38']),
        ]));
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $body = json_decode((string) ($options['body'] ?? ''), true) ?? [];
            $this->asked[] = [$method, $url, $body, $options['headers'], $options];
            $answer = $method === 'GET' ? $this->ping : $this->layout;

            return $answer === null
                ? new MockResponse('no', ['http_code' => 503])
                : new MockResponse((string) json_encode($answer), ['response_headers' => ['content-type: application/json']]);
        });
        $words = $this->createStub(TranslatorInterface::class);
        $words->method('trans')->willReturnCallback(static fn (string $id, array $p = []): string => trim($id . ' ' . implode(' ', $p)));

        return new OptionGridService(
            new TackQuoteApiClient($http, $config),
            $products,
            $configurator,
            new GridCart($carts, $loader, $items),
            new CombinedQuantityPricing($config),
            new QuoteOnlyModeService($config),
            $config,
            new CashRounding(),
            $this->cache,
            new GridRateLimit($this->cache),
            $words,
        );
    }

    protected function config(): SystemConfigService
    {
        $config = $this->createStub(SystemConfigService::class);
        $get = function (string $key, ?string $channel = null): mixed {
            self::assertSame('channel', $channel, $key . ' is a setting of one sales channel.');

            return $key === CombinedQuantityPricing::CONFIG_KEY ? $this->on : ($this->settings[$key] ?? null);
        };
        $config->method('get')->willReturnCallback($get);
        $config->method('getBool')->willReturnCallback(static fn (string $key, ?string $channel = null): bool => (bool) $get($key, $channel));
        $config->method('getString')->willReturnCallback(static fn (string $key, ?string $channel = null): string => (string) $get($key, $channel));

        return $config;
    }

    private function customer(bool $guest): CustomerEntity
    {
        $customer = new CustomerEntity();
        $customer->setGuest($guest);

        return $customer;
    }

    /** @param array<string|int, string> $options */
    private function group(string $name, array $options): PropertyGroupEntity
    {
        $group = new PropertyGroupEntity();
        $group->setId($name);
        $group->setTranslated(['name' => $name]);
        $list = new PropertyGroupOptionCollection();
        foreach ($options as $id => $value) {
            $option = new PropertyGroupOptionEntity();
            $option->setId((string) $id);
            $option->setTranslated(['name' => $value]);
            $list->add($option);
        }
        $group->setOptions($list);

        return $group;
    }

    private function picture(string $id, string $name): void
    {
        $media = new MediaEntity();
        $media->setId($name);
        $media->setUrl('/' . $name . '.jpg');
        $cover = new ProductMediaEntity();
        $cover->setId($name);
        $cover->setMedia($media);
        $this->catalogue[$id]->setCover($cover);
    }
}
