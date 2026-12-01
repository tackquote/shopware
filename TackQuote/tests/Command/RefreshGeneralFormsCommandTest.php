<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Test\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use TackQuote\TackQuote\Command\RefreshGeneralFormsCommand;
use TackQuote\TackQuote\Service\GeneralFormsService;

/**
 * `tackquote:general-forms:refresh`: a malformed --sales-channel is refused before anything
 * is asked or saved, so a mistyped id never refreshes the global list instead.
 */
#[CoversClass(RefreshGeneralFormsCommand::class)]
class RefreshGeneralFormsCommandTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function malformedIds(): iterable
    {
        yield 'too short' => ['abc'];
        yield 'uppercase' => [str_repeat('A', 32)];
        yield 'dashed uuid' => ['0f8fad5b-d9cb-469f-a165-70867728950e'];
        yield 'empty' => [''];
    }

    #[DataProvider('malformedIds')]
    public function testAMalformedSalesChannelIdIsRefused(string $id): void
    {
        $forms = $this->createMock(GeneralFormsService::class);
        $forms->expects(self::never())->method('refresh');
        $tester = new CommandTester(new RefreshGeneralFormsCommand($forms));

        $code = $tester->execute(['--sales-channel' => $id]);

        self::assertSame(Command::INVALID, $code);
        self::assertStringContainsString('Nothing was refreshed', $tester->getDisplay());
    }

    public function testAWellFormedSalesChannelIdIsPassedThrough(): void
    {
        $id = str_repeat('a1', 16);
        $forms = $this->createMock(GeneralFormsService::class);
        $forms->expects(self::once())->method('refresh')->with($id)->willReturn([
            'ok' => true,
            'forms' => [['id' => 'f', 'name' => 'Contact', 'slug' => 'contact', 'embedUrl' => 'https://tackquote.com/f/acme/contact?embed=1']],
        ]);
        $tester = new CommandTester(new RefreshGeneralFormsCommand($forms));

        self::assertSame(Command::SUCCESS, $tester->execute(['--sales-channel' => $id]));
        self::assertStringContainsString("{{ tackquote_form('contact') }}", $tester->getDisplay());
    }

    public function testWithoutTheOptionTheGlobalListIsRefreshed(): void
    {
        $forms = $this->createMock(GeneralFormsService::class);
        $forms->expects(self::once())->method('refresh')->with(null)->willReturn(['ok' => true, 'forms' => []]);
        $tester = new CommandTester(new RefreshGeneralFormsCommand($forms));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
    }
}
