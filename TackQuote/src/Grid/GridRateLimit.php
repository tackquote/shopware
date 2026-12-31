<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Grid;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/**
 * The grid's routes are open to every visitor and cost the shop work, so one address may
 * only ask so often. The address itself is not stored. `ask` is the calls the whole shop
 * makes to TackQuote for grids, whoever causes them.
 */
class GridRateLimit
{
    /** Requests per five minutes. */
    private const LIMITS = ['grid' => 30, 'check' => 150, 'add' => 30, 'ask' => 60];

    public function __construct(private readonly CacheItemPoolInterface $pool)
    {
    }

    public function allows(string $what, ?string $who): bool
    {
        $factory = new RateLimiterFactory(
            ['id' => 'tackquote_grid_' . $what, 'policy' => 'fixed_window', 'limit' => self::LIMITS[$what], 'interval' => '5 minutes'],
            new CacheStorage($this->pool)
        );

        return $factory->create(hash('sha256', $who ?? ''))->consume()->isAccepted();
    }
}
