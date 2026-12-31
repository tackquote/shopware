<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Grid;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartRuleLoader;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItemFactoryRegistry;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * The shopper's cart for the size grid: read it, work out what it WOULD charge with the
 * typed units in it, and add them.
 *
 * The preview is Shopware's own calculation of a copy, not ours, so customer rules, tax
 * display, currency, promotions and every other plugin's cart code count in it exactly as
 * in the cart. Struct::__clone copies deeply (CloneTrait), and the loader writes the rules
 * it finds into the context, so both are copies and neither original is touched.
 *
 * UNVERIFIED: cart code of another extension that writes somewhere other than the cart it is
 * given (its own table, a session) would also do so during a preview.
 */
class GridCart
{
    public function __construct(
        private readonly CartService $carts,
        private readonly CartRuleLoader $previewLoader,
        private readonly LineItemFactoryRegistry $lineItems,
    ) {
    }

    public function current(SalesChannelContext $context): Cart
    {
        return $this->carts->getCart($context->getToken(), $context);
    }

    /** @param array<string, int> $lines Product id => units. */
    public function preview(Cart $cart, array $lines, SalesChannelContext $context): Cart
    {
        $cart = clone $cart;
        $context = clone $context;
        foreach ($this->items($lines, $context) as $item) {
            $cart->add($item);
        }

        return $this->previewLoader
            ->loadByCart($context, $cart, new CartBehavior($context->getPermissions()))
            ->getCart();
    }

    /** @param array<string, int> $lines Product id => units. */
    public function add(Cart $cart, array $lines, SalesChannelContext $context): Cart
    {
        return $this->carts->add($cart, $this->items($lines, $context), $context);
    }

    /**
     * Units of each product in the cart, bundles left out.
     *
     * @return array<string, int>
     */
    public static function units(Cart $cart): array
    {
        $units = [];
        foreach ($cart->getLineItems() as $line) {
            $id = $line->getReferencedId();
            if ($id !== null && $line->getType() === LineItem::PRODUCT_LINE_ITEM_TYPE) {
                $units[$id] = ($units[$id] ?? 0) + $line->getQuantity();
            }
        }

        return $units;
    }

    /**
     * The same item Shopware's product form posts (buy-widget-form.html.twig).
     *
     * @param array<string, int> $lines
     *
     * @return list<LineItem>
     */
    private function items(array $lines, SalesChannelContext $context): array
    {
        $items = [];
        foreach ($lines as $id => $quantity) {
            $items[] = $this->lineItems->create([
                'id' => (string) $id,
                'referencedId' => (string) $id,
                'type' => LineItem::PRODUCT_LINE_ITEM_TYPE,
                'quantity' => $quantity,
                'stackable' => true,
                'removable' => true,
            ], $context);
        }

        return $items;
    }
}
