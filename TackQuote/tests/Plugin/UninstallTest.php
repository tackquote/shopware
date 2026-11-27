<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Test\Plugin;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Symfony\Component\DependencyInjection\Container;
use TackQuote\TackQuote\TackQuote;

/**
 * Uninstall without "keep data" removes the saved General forms list (Fable S1).
 *
 * Mutation (applied, red, restored): skip the DELETE -> testUninstallRemovesTheSavedList.
 */
#[CoversClass(TackQuote::class)]
class UninstallTest extends TestCase
{
    private function plugin(Connection $connection): TackQuote
    {
        $container = new Container();
        $container->set(Connection::class, $connection);
        $plugin = new TackQuote(true, __DIR__);
        $plugin->setContainer($container);

        return $plugin;
    }

    public function testUninstallRemovesTheSavedList(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())->method('executeStatement')
            ->with('DELETE FROM system_config WHERE configuration_key = :key', ['key' => 'TackQuote.config.generalForms']);
        $context = $this->createStub(UninstallContext::class);
        $context->method('keepUserData')->willReturn(false);
        $this->plugin($connection)->uninstall($context);
    }

    public function testKeepUserDataKeepsIt(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::never())->method('executeStatement');
        $context = $this->createStub(UninstallContext::class);
        $context->method('keepUserData')->willReturn(true);
        $this->plugin($connection)->uninstall($context);
    }
}
