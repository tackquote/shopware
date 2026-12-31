<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Grid;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Price\CashRounding;
use Shopware\Core\Content\Product\SalesChannel\Detail\ProductConfiguratorLoader;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use TackQuote\TackQuote\Service\CombinedQuantityPricing;
use TackQuote\TackQuote\Service\QuoteOnlyModeService;
use TackQuote\TackQuote\Service\TackQuoteApiClient;

/**
 * What the size and color grid on a product with variants shows, checks and adds.
 *
 * TackQuote says how the variants lie in the grid and which of the seller's quantity rules
 * apply. Everything else is the shop's: which variants there are, stock, minimum, step and
 * largest quantity, and every price. A typed quantity is priced by Shopware's own cart
 * calculation (GridCart), so the grid shows what the cart charges.
 *
 * Null from any method means: no grid here, leave the page as it is.
 *
 * UNVERIFIED in a running shop: how long a check takes for a product with hundreds of
 * variants. Every check loads them all, because TackQuote's rules count the whole product.
 */
class OptionGridService
{
    public const CONFIG_ENABLED = 'TackQuote.config.optionGrid';
    public const CONFIG_VISITOR_PRICES = 'TackQuote.config.gridVisitorPrices';
    public const CAPABILITY = 'option_grid';

    /** TackQuote's own limits for one request. */
    public const MAX_VARIANTS = 500;
    public const MAX_LINES = 100;

    /**
     * TackQuote is asked about the PRODUCT, never about what a shopper types. The layout is
     * asked for again at once when the product changes here (it is part of the key), and
     * after this time for a rule the seller changed in TackQuote.
     */
    private const LAYOUT_SECONDS = 1800;
    private const CAPABILITY_SECONDS = 3600;
    /** The ping counts toward the seller's monthly allowance: an older server would be asked all month. */
    private const NO_CAPABILITY_SECONDS = 1800;
    /** When to try again after no answer. Until then, and for a day, the last answer is used. */
    private const NO_ANSWER_SECONDS = 300;
    private const LAST_ANSWER_SECONDS = 86400;

    /** The keys the shared grid file asks for, without their `tackquote.widget.` prefix. */
    public const TEXT = [
        'grid_add_all', 'grid_added', 'grid_adding', 'grid_ask_price', 'grid_backorder', 'grid_box_name',
        'grid_breaks_axes', 'grid_breaks_each', 'grid_breaks_together', 'grid_cart_unsure', 'grid_clear',
        'grid_cleared', 'grid_empty', 'grid_estimated', 'grid_find', 'grid_intro_between', 'grid_intro_max',
        'grid_intro_min', 'grid_intro_quote_price', 'grid_intro_store_price', 'grid_intro_your_price',
        'grid_left', 'grid_low_stock', 'grid_more', 'grid_more_to_check', 'grid_not_accepted', 'grid_not_made',
        'grid_nothing_added', 'grid_options_many', 'grid_options_one', 'grid_paste_ignored', 'grid_pasted',
        'grid_preorder', 'grid_price_failed', 'grid_problem_gone', 'grid_problem_max', 'grid_problem_max_total',
        'grid_problem_min', 'grid_problem_min_total', 'grid_problem_multiple', 'grid_problem_only_left',
        'grid_problem_pack', 'grid_problem_quote_only', 'grid_problem_stock', 'grid_problem_store_refused',
        'grid_quote', 'grid_quote_total', 'grid_quoted', 'grid_refused_all', 'grid_remove', 'grid_row_total',
        'grid_sign_in', 'grid_sold_out', 'grid_still_quote', 'grid_title', 'grid_title_list',
        'grid_total_includes', 'grid_type_first', 'grid_undo', 'grid_units', 'grid_units_many', 'grid_units_one',
        'grid_unpriced', 'grid_use', 'grid_view_cart', 'price_on_request', 'view_quote_cart',
    ];

    public function __construct(
        private readonly TackQuoteApiClient $api,
        private readonly SalesChannelRepository $products,
        private readonly ProductConfiguratorLoader $configurator,
        private readonly GridCart $gridCart,
        private readonly CombinedQuantityPricing $pricing,
        private readonly QuoteOnlyModeService $quoteOnly,
        private readonly SystemConfigService $config,
        private readonly CashRounding $rounding,
        private readonly CacheInterface $cache,
        private readonly GridRateLimit $rateLimit,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function describe(string $productId, SalesChannelContext $context): ?array
    {
        $channel = $context->getSalesChannelId();
        if (!$this->isOn($channel) || !$this->serverHasTheGrid($channel)) {
            return null;
        }
        $variants = $this->variantsOf($productId, $context);
        $ask = $variants === null ? null : $this->ask($variants, $context);
        $layout = $ask === null ? null : $this->layout($ask, $channel);
        if ($variants === null || $layout === null) {
            return null;
        }

        $shown = $this->pricesShown($context);
        $units = GridCart::units($this->gridCart->current($context));
        $inCart = array_sum(array_intersect_key($units, $variants));
        $names = array_column($ask['variants'], 'name', 'id');
        $cells = [];
        $steps = false;
        foreach ($layout['cells'] as $cell) {
            $id = (string) $cell['id'];
            $product = $variants[$id];
            $cell['name'] = $names[$id];
            $cell['sku'] = (string) $product->getProductNumber();
            $stock = self::stockShown($product);
            if ($stock !== null) {
                $cell['stock'] = $stock;
            }
            if ($shown) {
                $had = $units[$id] ?? 0;
                [$min, $step] = self::limits($product);
                $after = $had > 0 ? $had + $step : $min;
                $cell['unitPrice'] = $this->unitPrice($product, $after, $inCart - $had + $after, $channel);
                $steps = $steps || $product->getCalculatedPrices()->count() > 1;
            }
            $cells[] = $cell;
        }

        $grid = ['cells' => $cells, 'currency' => $context->getCurrency()->getIsoCode(), 'name' => self::nameOf(reset($variants))] + $layout;
        unset($grid['breaks']);
        if ($steps) {
            $grid['breaks'] = $this->pricing->isEnabled($channel) ? 'together' : 'each';
        }
        $images = self::images($layout, $variants);
        if ($images !== null) {
            $grid['images'] = $images;
        }

        return [
            'status' => 'ok',
            'grid' => $grid,
            'prices' => $shown ? 'store' : null,
            'noPrice' => 'sign_in',
            'cart' => !$this->quoteOnly->appliesTo($context),
            'decimals' => $context->getItemRounding()->getDecimals(),
            'text' => $this->text(),
        ];
    }

    /**
     * Price and check the typed boxes as the cart will be after the press.
     *
     * @param array<string, int> $lines Variant id => units.
     *
     * @return array<string, mixed>|null
     */
    public function check(string $productId, array $lines, SalesChannelContext $context): ?array
    {
        $channel = $context->getSalesChannelId();
        if (!$this->isOn($channel)) {
            return null;
        }
        $variants = $this->variantsOf($productId, $context);
        if ($variants === null) {
            return null;
        }
        $cart = $this->gridCart->current($context);
        $out = ['lines' => [], 'problems' => [], 'notes' => [], 'cart' => $this->cartAnswer($cart, $variants)];
        if ($lines === []) {
            return $out;
        }
        if (\count($lines) > self::MAX_LINES) {
            foreach ($lines as $id => $quantity) {
                $out['lines'][] = ['id' => (string) $id, 'quantity' => $quantity];
            }
            $out['problems'][] = $this->problem(null, 'TOO_MANY_LINES', 'all', [], 'too_many', ['%count%' => self::MAX_LINES]);

            return $out;
        }

        $known = array_intersect_key($lines, $variants);
        $ask = $this->ask($variants, $context);
        $layout = $ask === null || !$this->serverHasTheGrid($channel) ? null : $this->layout($ask, $channel);
        // Without a layout the shop's own price and rules still hold: they are what the cart uses.
        $problems = $layout === null ? [] : $this->rulesBroken($layout, $known);
        $judged = array_filter(array_column($problems, 'id'));

        $shown = $this->pricesShown($context);
        $quoteOnly = $this->quoteOnly->appliesTo($context);
        $preview = $known === [] ? $cart : $this->gridCart->preview($cart, $known, $context);
        $units = GridCart::units($cart);
        $together = array_sum(array_intersect_key($units, $variants)) + array_sum($known);
        $total = 0.0;
        $unpriced = 0;
        foreach ($lines as $id => $quantity) {
            $id = (string) $id;
            $line = ['id' => $id, 'quantity' => $quantity];
            $product = $variants[$id] ?? null;
            if ($product === null) {
                $problem = $this->problem($id, 'NOT_AVAILABLE', 'all');
            } else {
                $had = $cart->get($id)?->getQuantity() ?? 0;
                $after = $preview->get($id);
                $exact = $after !== null && $after->getQuantity() === $had + $quantity;
                $problem = $quoteOnly ? null : $this->storeProblem($product, $had, $quantity, $exact);
                if ($shown) {
                    // A quantity the cart would not take is priced from the same steps instead.
                    $line['unitPrice'] = $exact && $after->getPrice() !== null
                        ? $after->getPrice()->getUnitPrice()
                        : $this->unitPrice($product, $had + $quantity, $together, $channel);
                    $line['lineTotal'] = $exact && $had === 0 && $after->getPrice() !== null
                        ? $after->getPrice()->getTotalPrice()
                        : $this->rounding->cashRound($line['unitPrice'] * $quantity, $context->getItemRounding());
                    $total += $line['lineTotal'];
                }
            }
            // One sentence for a box: the seller's rule first.
            if ($problem !== null && !\in_array($id, $judged, true)) {
                $problems[] = $problem;
            }
            $unpriced += isset($line['unitPrice']) ? 0 : 1;
            $out['lines'][] = $line;
        }
        $out['problems'] = $problems;
        if ($shown) {
            $out['unpriced'] = $unpriced;
            if ($unpriced === 0) {
                $out['total'] = $this->rounding->cashRound($total, $context->getItemRounding());
            }
        }

        return $out;
    }

    /**
     * @param array<string, int> $lines Variant id => units.
     *
     * @return array<string, mixed>|null
     */
    public function add(string $productId, array $lines, SalesChannelContext $context): ?array
    {
        if (!$this->isOn($context->getSalesChannelId())) {
            return null;
        }
        $variants = $this->variantsOf($productId, $context);
        if ($variants === null) {
            return null;
        }
        $cart = $this->gridCart->current($context);
        $before = GridCart::units($cart);
        $known = \array_slice(array_intersect_key($lines, $variants), 0, self::MAX_LINES, true);
        $quoteOnly = $this->quoteOnly->appliesTo($context);
        if ($known !== [] && !$quoteOnly) {
            $cart = $this->gridCart->add($cart, $known, $context);
        }

        // The cart says what went in, not our request: Shopware may cap or drop a line.
        $after = GridCart::units($cart);
        $out = ['added' => [], 'refused' => [], 'reasons' => []];
        foreach ($lines as $id => $quantity) {
            $id = (string) $id;
            $gained = ($after[$id] ?? 0) - ($before[$id] ?? 0);
            if ($gained >= $quantity) {
                $out['added'][] = $id;
                continue;
            }
            $out['refused'][] = $id;
            if ($quoteOnly) {
                $out['reasons'][$id] = $this->say('quote_only');
            } elseif ($gained > 0) {
                $out['reasons'][$id] = $this->say('partly', ['%count%' => $gained]);
            }
        }
        $out['reasons'] = (object) $out['reasons'];
        $out['cart'] = $this->cartAnswer($cart, $variants);

        return $out;
    }

    // ── What TackQuote is asked ─────────────────────────────────────────────

    private function isOn(string $channel): bool
    {
        return $this->config->getBool(self::CONFIG_ENABLED, $channel) && $this->api->getApiKey($channel) !== null;
    }

    private function serverHasTheGrid(string $channel): bool
    {
        return $this->kept('capability', $channel, '', function () use ($channel): array {
            $has = $this->api->hasCapability(self::CAPABILITY, $channel);

            return [$has !== null, $has, $has === true ? self::CAPABILITY_SECONDS : self::NO_CAPABILITY_SECONDS];
        }) === true;
    }

    /**
     * The layout, kept for a while: it changes only when the product or the seller's rules do.
     *
     * @param array<string, mixed> $ask
     *
     * @return array<string, mixed>|null
     */
    private function layout(array $ask, string $channel): ?array
    {
        return $this->kept('layout', $channel, json_encode($ask, \JSON_THROW_ON_ERROR), function () use ($ask, $channel): array {
            $answer = $this->rateLimit->allows('ask', $channel) ? $this->api->optionGrid($ask, $channel) : null;

            return [
                $answer !== null,
                self::usableLayout($answer, array_column($ask['variants'], 'id')),
                $answer === null ? self::NO_ANSWER_SECONDS : self::LAYOUT_SECONDS,
            ];
        });
    }

    /**
     * TackQuote's answer, asked again when it is due. When none comes, the last one stays in
     * use. "No grid" is an answer too and replaces the last one.
     *
     * @param \Closure(): array{0: bool, 1: mixed, 2: int} $ask Answered, the value, seconds to keep it.
     */
    private function kept(string $what, string $channel, string $content, \Closure $ask): mixed
    {
        $last = $this->key('last-' . $what, $channel, $content);
        $new = false;
        [$answered, $value] = $this->cache->get(
            $this->key($what, $channel, $content),
            function (ItemInterface $item) use ($ask, &$new): array {
                [$answered, $value, $seconds] = $ask();
                $item->expiresAfter($seconds);
                $new = $answered;

                return [$answered, $value];
            }
        );
        if ($new) {
            $this->cache->delete($last);
        }
        if ($answered && !$new) {
            return $value;
        }

        return $this->cache->get($last, static function (ItemInterface $item) use ($value): mixed {
            $item->expiresAfter(self::LAST_ANSWER_SECONDS);

            return $value;
        });
    }

    private function key(string $what, string $channel, string $content): string
    {
        return 'tackquote-grid-' . $what . '-' . hash('sha256', implode("\n", [
            $this->api->getApiUrl($channel), (string) $this->api->getApiKey($channel), $content,
        ]));
    }

    /**
     * The grid's fields as the contract names them, or null when a box is not one of ours.
     *
     * @param array<string, mixed>|null $answer
     * @param list<string>              $ids
     *
     * @return array<string, mixed>|null
     */
    private static function usableLayout(?array $answer, array $ids): ?array
    {
        $grid = $answer['grid'] ?? null;
        if (($answer['status'] ?? null) !== 'ok' || !\is_array($grid) || !\is_array($grid['cells'] ?? null) || $grid['cells'] === []) {
            return null;
        }
        $cells = [];
        foreach ($grid['cells'] as $cell) {
            if (!\is_array($cell) || !\in_array($cell['id'] ?? null, $ids, true)) {
                return null;
            }
            $cells[] = array_intersect_key($cell, array_flip(['id', 'row', 'column', 'group', 'label', 'min', 'step', 'max']));
        }

        return ['cells' => $cells] + array_intersect_key($grid, array_flip([
            'kind', 'rowAxis', 'columnAxis', 'groupAxis', 'rows', 'columns', 'groups', 'minTotal', 'maxTotal', 'maxLines',
        ]));
    }

    /**
     * The product's options and variants, in the shop's own order.
     *
     * @param array<string, SalesChannelProductEntity> $variants
     *
     * @return array{currency: string, options: list<array<string, mixed>>, variants: list<array<string, mixed>>}|null
     */
    private function ask(array $variants, SalesChannelContext $context): ?array
    {
        $options = [];
        $groupOf = [];
        $nameOf = [];
        foreach ($this->configurator->load(reset($variants), $context) as $group) {
            $values = [];
            foreach ($group->getOptions() ?? [] as $option) {
                $name = mb_substr(trim((string) ($option->getTranslation('name') ?? $option->getName())), 0, 255);
                if ($name === '') {
                    return null;
                }
                $groupOf[$option->getId()] = \count($options);
                $nameOf[$option->getId()] = $name;
                $values[$name] = true;
            }
            $title = mb_substr(trim((string) ($group->getTranslation('name') ?? $group->getName())), 0, 255);
            if ($title === '') {
                return null;
            }
            if ($values !== []) {
                // PHP turns a "38" key into a number; the contract wants text.
                $options[] = ['name' => $title, 'values' => array_map('strval', array_keys($values))];
            }
        }
        if ($options === [] || \count($options) > 10) {
            return null;
        }

        $asked = [];
        $seen = [];
        foreach ($variants as $id => $product) {
            $values = array_fill(0, \count($options), '');
            foreach ($product->getOptionIds() ?? [] as $optionId) {
                if (isset($groupOf[$optionId])) {
                    $values[$groupOf[$optionId]] = $nameOf[$optionId];
                }
            }
            // Two variants that read the same cannot be told apart in a grid.
            $same = implode("\n", $values);
            if (isset($seen[$same])) {
                return null;
            }
            $seen[$same] = true;
            $chosen = implode(', ', array_filter($values, static fn (string $v): bool => $v !== ''));
            $asked[] = array_filter([
                'id' => (string) $id,
                'sku' => mb_strlen((string) $product->getProductNumber()) <= 128 ? (string) $product->getProductNumber() : '',
                'name' => mb_substr(self::nameOf($product) . ($chosen === '' ? '' : ' (' . $chosen . ')'), 0, 500),
                'values' => $values,
            ], static fn (mixed $v): bool => $v !== '');
        }

        return ['currency' => $context->getCurrency()->getIsoCode(), 'options' => $options, 'variants' => $asked];
    }

    /**
     * The seller's rules the typed units break, read from the layout: a box's `min` is already
     * a multiple of its `step`, which joins the pack size and the order multiple. No signed-in
     * shopper has other rules here, because TackQuote is never told who is asking.
     *
     * Not in the layout, so not judged: an order multiple that is not a whole number, and a
     * total across all variants when TackQuote files them under more than one product.
     *
     * @param array<string, mixed> $layout
     * @param array<string, int>   $lines  Typed units; what is in the cart is not counted, as in TackQuote.
     *
     * @return list<array<string, mixed>>
     */
    private function rulesBroken(array $layout, array $lines): array
    {
        $problems = [];
        foreach ($layout['cells'] as $cell) {
            $quantity = $lines[$cell['id']] ?? 0;
            if ($quantity < 1) {
                continue;
            }
            $step = max(1, (int) ($cell['step'] ?? 1));
            $min = max(1, (int) ($cell['min'] ?? 1));
            $max = is_numeric($cell['max'] ?? null) ? (float) $cell['max'] : \INF;
            $broken = match (true) {
                $quantity % $step !== 0 => ['ORDER_MULTIPLE', $step],
                $quantity < $min => ['MIN_ORDER_QTY', $min],
                $quantity > $max => ['MAX_ORDER_QTY', $cell['max'] + 0],
                default => null,
            };
            if ($broken !== null) {
                $use = max($min, (int) ceil($quantity / $step) * $step);
                if ($use > $max) {
                    $use = (int) floor($max / $step) * $step;
                }
                $problems[] = $this->problem($cell['id'], $broken[0], 'all', ['limit' => $broken[1]] + ($use >= $min ? ['use' => $use] : []));
            }
        }
        $total = array_sum($lines);
        foreach (['minTotal' => 'MIN_PARENT_QTY', 'maxTotal' => 'MAX_PARENT_QTY'] as $key => $code) {
            $limit = is_numeric($layout[$key] ?? null) ? $layout[$key] + 0 : null;
            if ($total > 0 && $limit !== null && ($key === 'minTotal' ? $total < $limit : $total > $limit)) {
                $problems[] = $this->problem(null, $code, 'all', ['limit' => $limit, 'actual' => $total]);
            }
        }

        return $problems;
    }

    // ── What the shop says ──────────────────────────────────────────────────

    /**
     * Every variant of the shown product that this sales channel sells, by id.
     *
     * @return array<string, SalesChannelProductEntity>|null
     */
    private function variantsOf(string $productId, SalesChannelContext $context): ?array
    {
        // The DAL throws on a malformed id.
        if (!preg_match('/^[0-9a-f]{32}$/i', $productId)) {
            return null;
        }
        $shown = $this->products->search(new Criteria([strtolower($productId)]), $context)->first();
        $parentId = $shown instanceof SalesChannelProductEntity ? $shown->getParentId() : null;
        if ($parentId === null) {
            return null;
        }
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('parentId', $parentId));
        $criteria->addAssociation('prices');
        $criteria->setLimit(self::MAX_VARIANTS + 1);
        $variants = [];
        foreach ($this->products->search($criteria, $context)->getEntities() as $product) {
            if ($product instanceof SalesChannelProductEntity) {
                $variants[$product->getId()] = $product;
            }
        }
        // Always in one order, so the same product gives the same request.
        ksort($variants);

        return \count($variants) >= 2 && \count($variants) <= self::MAX_VARIANTS ? $variants : null;
    }

    private function pricesShown(SalesChannelContext $context): bool
    {
        $customer = $context->getCustomer();
        if ($customer !== null && !$customer->getGuest()) {
            return true;
        }

        // On unless switched off, also in a shop updated before the setting was saved.
        return $this->config->get(self::CONFIG_VISITOR_PRICES, $context->getSalesChannelId()) !== false;
    }

    private function unitPrice(SalesChannelProductEntity $product, int $quantity, int $together, string $channel): float
    {
        return ($this->pricing->isEnabled($channel)
            ? CombinedQuantityPricing::combinedPriceAt($product, $quantity, $together)
            : CombinedQuantityPricing::priceAt($product, $quantity))->getUnitPrice();
    }

    /** @return array{0: int, 1: int} Smallest quantity and step. */
    private static function limits(SalesChannelProductEntity $product): array
    {
        return [max(1, $product->getMinPurchase() ?? 1), max(1, $product->getPurchaseSteps() ?? 1)];
    }

    /**
     * Why Shopware's cart would not take the typed units as typed (ProductCartProcessor::
     * validateStock judges the whole line, so units already in the cart count).
     *
     * @return array<string, mixed>|null
     */
    private function storeProblem(SalesChannelProductEntity $product, int $had, int $typed, bool $accepted): ?array
    {
        $id = $product->getId();
        [$min, $step] = self::limits($product);
        $max = $product->getCalculatedMaxPurchase();
        $total = $had + $typed;
        if ($max < $min) {
            return $this->problem($id, 'SOLD_OUT', 'cart');
        }
        if ($total > $max) {
            $stock = $product->getAvailableStock() ?? $product->getStock();
            $short = $product->getIsCloseout() && $stock < $max + $step;

            return $this->problem($id, $short ? 'INSUFFICIENT_STOCK' : 'MAX_ORDER_QTY', 'cart', self::use($max - $had) + ['limit' => $max]);
        }
        if ($total < $min) {
            return $this->problem($id, 'MIN_ORDER_QTY', 'cart', ['limit' => $min, 'use' => $min - $had]);
        }
        if (($total - $min) % $step !== 0) {
            $next = $min + (int) ceil(($total - $min) / $step) * $step;
            $use = self::use(($next <= $max ? $next : $next - $step) - $had);

            return $min % $step === 0
                ? $this->problem($id, 'ORDER_MULTIPLE', 'cart', $use + ['limit' => $step])
                : $this->problem($id, 'STORE_REFUSED', 'cart', $use, 'steps', ['%min%' => $min, '%step%' => $step]);
        }

        // The rules read here allow it, the cart did not (another extension's rule).
        return $accepted ? null : $this->problem($id, 'STORE_REFUSED', 'cart');
    }

    /** @return array<string, int> */
    private static function use(int $quantity): array
    {
        return $quantity > 0 ? ['use' => $quantity] : [];
    }

    /**
     * @param array<string, mixed>      $numbers
     * @param array<string, int|string> $params
     *
     * @return array<string, mixed>
     */
    private function problem(?string $id, string $code, string $blocks, array $numbers = [], string $say = 'grid_problem_store_refused', array $params = []): array
    {
        return ['id' => $id, 'code' => $code, 'blocks' => $blocks, 'message' => $this->say($say, $params)] + $numbers;
    }

    /** The stock note the product page itself shows (delivery-information.html.twig); never a count. */
    private static function stockShown(SalesChannelProductEntity $product): ?string
    {
        [$min] = self::limits($product);
        if ($product->getCalculatedMaxPurchase() < $min) {
            return 'sold_out';
        }
        if ($product->getReleaseDate() !== null && $product->getReleaseDate() > new \DateTimeImmutable()) {
            return 'preorder';
        }

        return $product->getStock() < $min && $product->getDeliveryTimeId() !== null && $product->getRestockTime() ? 'backorder' : null;
    }

    /**
     * One picture per row, when a row has one of its own.
     *
     * @param array<string, mixed>                     $layout
     * @param array<string, SalesChannelProductEntity> $variants
     *
     * @return list<string|null>|null
     */
    private static function images(array $layout, array $variants): ?array
    {
        $urls = [];
        foreach ($layout['cells'] as $cell) {
            if (\is_int($cell['row'] ?? null)) {
                $urls[$cell['row']][self::imageOf($variants[$cell['id']]) ?? ''] = true;
            }
        }
        $images = [];
        foreach (array_keys($layout['rows'] ?? []) as $row) {
            $own = array_keys($urls[$row] ?? []);
            $images[] = \count($own) === 1 && $own[0] !== '' ? (string) $own[0] : null;
        }

        return \count(array_unique(array_filter($images))) >= 2 ? $images : null;
    }

    private static function imageOf(SalesChannelProductEntity $product): ?string
    {
        $media = $product->getCover()?->getMedia();
        if ($media === null) {
            return null;
        }
        $best = null;
        foreach ($media->getThumbnails() ?? [] as $thumbnail) {
            if ($thumbnail->getWidth() >= 80 && ($best === null || $thumbnail->getWidth() < $best->getWidth())) {
                $best = $thumbnail;
            }
        }

        return ($best?->getUrl() ?: $media->getUrl()) ?: null;
    }

    private static function nameOf(SalesChannelProductEntity $product): string
    {
        return trim((string) ($product->getTranslation('name') ?? $product->getName())) ?: (string) $product->getProductNumber();
    }

    /**
     * @param array<string, SalesChannelProductEntity> $variants
     *
     * @return array{units: object, count: int}
     */
    private function cartAnswer(Cart $cart, array $variants): array
    {
        $units = GridCart::units($cart);

        return ['units' => (object) array_intersect_key($units, $variants), 'count' => array_sum($units)];
    }

    // ── Words ───────────────────────────────────────────────────────────────

    /** @param array<string, int|string> $params */
    private function say(string $key, array $params = []): string
    {
        return $this->translator->trans('tackQuote.grid.' . $key, $params);
    }

    /** @return array<string, string> */
    private function text(): array
    {
        $text = [];
        foreach (self::TEXT as $key) {
            $text['tackquote.widget.' . $key] = $this->say($key);
        }

        return $text;
    }
}
