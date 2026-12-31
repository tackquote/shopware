<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Grid;

use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Stores nothing. Shopware's CartRuleLoader saves the cart it calculates; the size grid
 * calculates a cart the shopper has not asked for, so its loader is given this instead.
 */
class PreviewCartPersister extends AbstractCartPersister
{
    public function getDecorated(): AbstractCartPersister
    {
        throw new DecorationPatternException(self::class);
    }

    public function load(string $token, SalesChannelContext $context): Cart
    {
        throw CartException::tokenNotFound($token);
    }

    public function save(Cart $cart, SalesChannelContext $context): void
    {
    }

    public function delete(string $token, SalesChannelContext $context): void
    {
    }

    public function replace(string $oldToken, string $newToken, SalesChannelContext $context): void
    {
    }
}
