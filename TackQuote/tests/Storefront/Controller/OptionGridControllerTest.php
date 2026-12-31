<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Test\Storefront\Controller;

use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use TackQuote\TackQuote\Grid\GridRateLimit;
use TackQuote\TackQuote\Grid\OptionGridService;
use TackQuote\TackQuote\Storefront\Controller\OptionGridController;

class OptionGridControllerTest extends TestCase
{
    public function testAnswersNoGridBadLinesAndTooMany(): void
    {
        $id = str_repeat('a', 32);
        $grid = $this->createMock(OptionGridService::class);
        $grid->method('describe')->willReturn(null);
        $grid->expects(self::exactly(30))->method('add')->with('p', [$id => 2])->willReturn(['added' => [$id]]);
        $controller = new OptionGridController($grid, new GridRateLimit(new ArrayAdapter()));
        $context = $this->createStub(SalesChannelContext::class);
        $post = static fn (string $lines): Request => new Request([], ['productId' => 'p', 'lines' => $lines], server: ['REMOTE_ADDR' => '192.0.2.1']);

        $none = $controller->describe($post(''), $context);
        self::assertSame([404, '{"code":"no_grid"}'], [$none->getStatusCode(), $none->getContent()]);
        self::assertSame(400, $controller->add($post('nonsense'), $context)->getStatusCode());
        for ($i = 0; $i < 30; ++$i) {
            self::assertSame(200, $controller->add($post('[{"id":"' . $id . '","quantity":2}]'), $context)->getStatusCode());
        }
        $many = $controller->add($post('[{"id":"' . $id . '","quantity":2}]'), $context);
        self::assertSame([429, '{"code":"too_many_requests"}'], [$many->getStatusCode(), $many->getContent()]);
    }
}
