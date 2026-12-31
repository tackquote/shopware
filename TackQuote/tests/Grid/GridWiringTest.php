<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Test\Grid;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartRuleLoader;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Compiler\ResolveChildDefinitionsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\XmlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use TackQuote\TackQuote\Grid\GridLines;
use TackQuote\TackQuote\Grid\GridRateLimit;
use TackQuote\TackQuote\Grid\OptionGridService;
use TackQuote\TackQuote\Grid\PreviewCartPersister;

/** What the grid needs from files that no PHP type check looks at. */
class GridWiringTest extends TestCase
{
    private const RESOURCES = __DIR__ . '/../../src/Resources';

    /** The grid is shared with TackQuote's other storefronts; change it there and copy it. */
    public function testTheSharedGridFileIsTheSharedOne(): void
    {
        self::assertSame(
            '7904ca23c44857b369f5db27db89a6f9ad14316abcd3a3d3ba3f3be1c20d408e',
            hash_file('sha256', self::RESOURCES . '/public/option-grid.js')
        );
    }

    public function testEveryWordOfTheGridExistsInBothLanguages(): void
    {
        preg_match_all('/tackquote\.widget\.([a-z_]+)/', (string) file_get_contents(self::RESOURCES . '/public/option-grid.js'), $used);
        self::assertGreaterThan(50, \count(array_unique($used[1])));
        self::assertSame([], array_values(array_diff(array_unique($used[1]), OptionGridService::TEXT)));

        $placeholders = [];
        foreach (['en_GB/storefront.en-GB.json', 'de_DE/storefront.de-DE.json'] as $file) {
            $words = json_decode((string) file_get_contents(self::RESOURCES . '/snippet/' . $file), true, 512, \JSON_THROW_ON_ERROR)['tackQuote']['grid'];
            foreach ([...OptionGridService::TEXT, 'too_many', 'steps', 'partly', 'quote_only', 'line_remove', 'lines_title'] as $key) {
                self::assertNotSame('', $words[$key] ?? '', $file . ': ' . $key);
                self::assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}|]/u', $words[$key], $file . ': ' . $key);
                preg_match_all('/\{\w+\}|%\w+%/', $words[$key], $found);
                sort($found[0]);
                $placeholders[$key][] = $found[0];
            }
        }
        foreach ($placeholders as $key => [$english, $german]) {
            self::assertSame($english, $german, $key);
        }
    }

    /** The preview must never save: its loader is Shopware's with our persister in its place. */
    public function testThePreviewCartIsNeverStored(): void
    {
        $loader = $this->service('tackquote.grid.preview_cart_loader');
        self::assertSame(CartRuleLoader::class, (string) $loader['parent']);
        $first = $loader->xpath("s:argument[@key='index_0']") ?: [];
        self::assertSame(PreviewCartPersister::class, (string) ($first[0]['id'] ?? ''));

        $type = (new \ReflectionClass(CartRuleLoader::class))->getConstructor()?->getParameters()[0]->getType();
        self::assertInstanceOf(\ReflectionNamedType::class, $type);
        self::assertSame(AbstractCartPersister::class, $type->getName(), 'index_0 no longer is the persister.');

        $given = $this->service('TackQuote\TackQuote\Grid\GridCart')->xpath('s:argument') ?: [];
        self::assertSame('tackquote.grid.preview_cart_loader', (string) $given[1]['id']);

        // As Symfony builds it: the persister replaced, Shopware's other arguments kept.
        $container = new ContainerBuilder();
        $container->setDefinition(CartRuleLoader::class, new Definition(CartRuleLoader::class, [new Reference('shopwares.persister'), 'processor']));
        (new XmlFileLoader($container, new FileLocator(self::RESOURCES . '/config')))->load('services.xml');
        (new ResolveChildDefinitionsPass())->process($container);
        self::assertEquals(
            [new Reference(PreviewCartPersister::class), 'processor'],
            $container->getDefinition('tackquote.grid.preview_cart_loader')->getArguments()
        );
        self::assertEquals(new Reference('shopwares.persister'), $container->getDefinition(CartRuleLoader::class)->getArgument(0));

        $context = $this->createStub(SalesChannelContext::class);
        $persister = new PreviewCartPersister();
        $persister->save(new Cart('token'), $context);
        $this->expectException(\Throwable::class);
        $persister->load('token', $context);
    }

    public function testOffUnlessTheSellerTurnsItOnAndPricesShownUnlessTurnedOff(): void
    {
        $xml = simplexml_load_file(self::RESOURCES . '/config/config.xml');
        self::assertNotFalse($xml);
        $default = [];
        foreach ($xml->xpath('//input-field') ?: [] as $field) {
            $default['TackQuote.config.' . $field->name] = (string) $field->defaultValue;
        }
        self::assertSame('false', $default[OptionGridService::CONFIG_ENABLED]);
        self::assertSame('true', $default[OptionGridService::CONFIG_VISITOR_PRICES]);
    }

    public function testOnlyWholePositiveQuantitiesOfRealIdsAreRead(): void
    {
        $id = str_repeat('a', 32);
        self::assertSame([$id => 5], GridLines::parse('[{"id":"' . $id . '","quantity":2},{"id":"' . strtoupper($id) . '","quantity":3}]'));
        self::assertSame([], GridLines::parse('[]'));
        foreach (['', 'x', '5', '[5]', '[{"id":"' . $id . '"}]', '[{"id":"' . $id . '","quantity":0}]',
            '[{"id":"' . $id . '","quantity":-1}]', '[{"id":"' . $id . '","quantity":1.5}]', '[{"id":"' . $id . '","quantity":"2"}]',
            '[{"id":"../x","quantity":1}]', '[' . str_repeat(' ', 70000) . ']'] as $bad) {
            self::assertNull(GridLines::parse($bad), substr($bad, 0, 60));
        }
    }

    public function testOneAddressMayOnlyAskSoOften(): void
    {
        $limit = new GridRateLimit(new ArrayAdapter());
        for ($i = 0; $i < 30; ++$i) {
            self::assertTrue($limit->allows('add', '192.0.2.1'));
        }
        self::assertFalse($limit->allows('add', '192.0.2.1'));
        self::assertTrue($limit->allows('add', '192.0.2.2'));
        self::assertTrue($limit->allows('check', '192.0.2.1'));
    }

    private function service(string $id): \SimpleXMLElement
    {
        $xml = simplexml_load_file(self::RESOURCES . '/config/services.xml');
        self::assertNotFalse($xml);
        $xml->registerXPathNamespace('s', 'http://symfony.com/schema/dic/services');
        $found = $xml->xpath("//s:service[@id='" . $id . "']") ?: [];
        self::assertCount(1, $found, $id);
        $found[0]->registerXPathNamespace('s', 'http://symfony.com/schema/dic/services');

        return $found[0];
    }
}
