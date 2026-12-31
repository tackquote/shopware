<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Cart;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartDataCollectorInterface;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Content\Product\Cart\ProductGatewayInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use TackQuote\TackQuote\Service\CombinedQuantityPricing;

/**
 * Runs BEFORE Shopware's product collector (priority 5000). Shopware loads only the lines
 * that changed; the others keep the price they had. But one line's new quantity can move
 * its sisters to another step, so their products are loaded here as well, the way Shopware
 * loads its own, and Shopware then prices every one of them afresh.
 */
class CombinedQuantityDataCollector implements CartDataCollectorInterface
{
    public function __construct(
        private readonly CombinedQuantityPricing $pricing,
        private readonly ProductGatewayInterface $products
    ) {
    }

    public function collect(CartDataCollection $data, Cart $original, SalesChannelContext $context, CartBehavior $behavior): void
    {
        if (!$this->pricing->isEnabled($context->getSalesChannelId())) {
            return;
        }

        $lines = 0;
        $missing = [];
        foreach ($original->getLineItems() as $line) {
            if (!$this->pricing->applies($line, $behavior)) {
                continue;
            }
            ++$lines;
            $id = (string) $line->getReferencedId();
            // A line without a parent id is new (Shopware loads it itself) or has no variants.
            if ($line->hasPayloadValue('parentId') && $line->getPayloadValue('parentId')
                && !$data->has(CombinedQuantityPricing::dataKey($id))) {
                $missing[$id] = $id;
            }
        }
        if ($lines < 2 || $missing === []) {
            return;
        }

        foreach ($this->products->get(array_values($missing), $context) as $product) {
            $data->set(CombinedQuantityPricing::dataKey($product->getId()), $product);
        }
    }
}
