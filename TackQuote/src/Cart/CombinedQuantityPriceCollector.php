<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Cart;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartDataCollectorInterface;
use Shopware\Core\Checkout\Cart\CartProcessorInterface;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use TackQuote\TackQuote\Service\CombinedQuantityPricing;

/**
 * Picks each variant's advanced-price step from the units of ALL variants of its product
 * in the cart.
 *
 * Runs right AFTER Shopware's product collector (priority 5000), which has set each line's
 * own price and applied minimum, maximum and step, and BEFORE promotions (4900), so a
 * promotion works on the price that is charged. A variant with prices of its own is looked
 * up in its own list; one without is looked up in the list it inherits.
 *
 * Products inside a bundle or container keep Shopware's own price: their quantity belongs
 * to the bundle.
 */
class CombinedQuantityPriceCollector implements CartDataCollectorInterface, CartProcessorInterface
{
    /**
     * Never equal to one of Shopware's hashes, so Shopware loads the product and sets its
     * own price again as soon as this collector is no longer there to do it.
     */
    public const CONTEXT_HASH = 'tackquote-combined-quantity';

    private const DATA_KEY = 'tackquote-combined-lines';

    public function __construct(private readonly CombinedQuantityPricing $pricing)
    {
    }

    public function collect(CartDataCollection $data, Cart $original, SalesChannelContext $context, CartBehavior $behavior): void
    {
        $data->remove(self::DATA_KEY);
        if (!$this->pricing->isEnabled($context->getSalesChannelId())) {
            return;
        }

        $changed = [];
        $families = [];
        $together = [];
        foreach ($original->getLineItems() as $line) {
            if (!$this->pricing->applies($line, $behavior)) {
                continue;
            }
            $product = $data->get(CombinedQuantityPricing::dataKey((string) $line->getReferencedId()));
            $parentId = $product instanceof SalesChannelProductEntity ? $product->getParentId() : null;
            if ($parentId === null) {
                continue;
            }
            $families[$parentId][] = [$line, $product];
            $together[$parentId] = ($together[$parentId] ?? 0) + $line->getQuantity();
        }

        foreach ($families as $parentId => $members) {
            if (\count($members) < 2) {
                continue;
            }
            foreach ($members as [$line, $product]) {
                $line->setPriceDefinition(CombinedQuantityPricing::definition(
                    CombinedQuantityPricing::combinedPriceAt($product, $line->getQuantity(), $together[$parentId]),
                    $line->getQuantity()
                ));
                $changed[$line->getId()] = true;
            }
        }
        $data->set(self::DATA_KEY, $changed);
    }

    /** After Shopware's product processor: in 6.5 that one writes the hash as well. */
    public function process(CartDataCollection $data, Cart $original, Cart $toCalculate, SalesChannelContext $context, CartBehavior $behavior): void
    {
        foreach ($toCalculate->getLineItems() as $line) {
            if (isset(($data->get(self::DATA_KEY) ?? [])[$line->getId()])) {
                $line->setDataContextHash(self::CONTEXT_HASH);
            }
        }
    }
}
