<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Service;

use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Price\Struct\ReferencePriceDefinition;
use Shopware\Core\Content\Product\Cart\ProductCartProcessor;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Which of a product's own advanced prices a quantity reaches, when the variants of one
 * product count together. The cart (Cart\CombinedQuantity*Collector) and the option grid
 * both ask here, so they cannot disagree.
 *
 * Every price is one Shopware calculated for this customer: `calculatedPrices` already
 * holds the right currency, net or gross display and the matching customer rule. Only the
 * QUANTITY it is looked up with changes. TackQuote prices never enter.
 *
 * Read in the shopware/core source of 6.5.0.0, 6.5.8.14, 6.6.10.22 and 6.7.17.1
 * (Content/Product/Cart/ProductCartProcessor.php): the step loop, the definition, the
 * three cases where the cart keeps a line's price, and the `product-<id>` data key.
 */
class CombinedQuantityPricing
{
    public const CONFIG_KEY = 'TackQuote.config.combineVariantQuantities';

    public function __construct(private readonly SystemConfigService $config)
    {
    }

    /** Off unless the seller turned it on: it changes what the shop charges. */
    public function isEnabled(?string $salesChannelId): bool
    {
        return $this->config->getBool(self::CONFIG_KEY, $salesChannelId);
    }

    /**
     * Whether the line is a product at the shop's price. A line whose price was set by
     * hand, by an app, or kept from an order is not: it stays as it is and its units
     * count toward nobody's step.
     */
    public function applies(LineItem $line, CartBehavior $behavior): bool
    {
        if ($line->getType() !== LineItem::PRODUCT_LINE_ITEM_TYPE || !$line->getReferencedId()) {
            return false;
        }
        if ($behavior->hasPermission(ProductCartProcessor::SKIP_PRODUCT_RECALCULATION)) {
            return false;
        }
        if ($line->hasExtension(ProductCartProcessor::CUSTOM_PRICE)
            && $behavior->hasPermission(ProductCartProcessor::ALLOW_PRODUCT_PRICE_OVERWRITES)) {
            return false;
        }

        // The first 6.5 releases have no such mark (absent in 6.5.0.0, present in 6.5.8.14).
        return $line->getPriceDefinition() === null
            || !method_exists($line, 'isModifiedByApp') || !$line->isModifiedByApp();
    }

    public static function dataKey(string $productId): string
    {
        return 'product-' . $productId;
    }

    /** Shopware's own step for a quantity (ProductCartProcessor::getPriceDefinition). */
    public static function priceAt(SalesChannelProductEntity $product, int $quantity): CalculatedPrice
    {
        $price = $product->getCalculatedPrice();
        foreach ($product->getCalculatedPrices() as $step) {
            $price = $step;
            if ($quantity <= $step->getQuantity()) {
                break;
            }
        }

        return $price;
    }

    /**
     * The price of `$quantity` units when `$together` units of the product are ordered.
     * Counting together never makes a line dearer than on its own.
     */
    public static function combinedPriceAt(SalesChannelProductEntity $product, int $quantity, int $together): CalculatedPrice
    {
        $own = self::priceAt($product, $quantity);
        if ($together <= $quantity) {
            return $own;
        }
        $combined = self::priceAt($product, $together);

        return $combined->getUnitPrice() < $own->getUnitPrice() ? $combined : $own;
    }

    /** What the cart is given for that step (ProductCartProcessor::buildPriceDefinition). */
    public static function definition(CalculatedPrice $price, int $quantity): QuantityPriceDefinition
    {
        $definition = new QuantityPriceDefinition($price->getUnitPrice(), $price->getTaxRules(), $quantity);
        if ($price->getListPrice() !== null) {
            $definition->setListPrice($price->getListPrice()->getPrice());
        }
        if ($price->getReferencePrice() !== null) {
            $definition->setReferencePriceDefinition(new ReferencePriceDefinition(
                $price->getReferencePrice()->getPurchaseUnit(),
                $price->getReferencePrice()->getReferenceUnit(),
                $price->getReferencePrice()->getUnitName()
            ));
        }
        if ($price->getRegulationPrice() !== null) {
            $definition->setRegulationPrice($price->getRegulationPrice()->getPrice());
        }

        return $definition;
    }
}
