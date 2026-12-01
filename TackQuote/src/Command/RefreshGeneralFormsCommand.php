<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TackQuote\TackQuote\Service\GeneralFormsService;

/**
 * `bin/console tackquote:general-forms:refresh [--sales-channel=<id>]` (0.5.0).
 *
 * Asks TackQuote for the seller's General forms and saves them for the storefront's
 * `tackquote_form()` Twig function. Run it after adding or renaming a form in TackQuote
 * (or from cron, at most every five minutes). Exit 1 when TackQuote refused or could not
 * be reached; the saved list is then kept. Exit 2, with nothing asked or saved, when
 * --sales-channel is not a Shopware id (32 lowercase hex characters): a mistyped id must
 * not quietly refresh the global list instead.
 */
class RefreshGeneralFormsCommand extends Command
{
    public function __construct(private readonly GeneralFormsService $forms)
    {
        parent::__construct('tackquote:general-forms:refresh');
    }

    protected function configure(): void
    {
        $this->setDescription('Load your TackQuote General forms for the storefront tackquote_form() function.')
            ->addOption('sales-channel', null, InputOption::VALUE_REQUIRED, 'Sales channel id (default: the global plugin settings)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $channel = $input->getOption('sales-channel');
        if ($channel !== null) {
            if (!\is_string($channel) || preg_match('/^[0-9a-f]{32}$/', $channel) !== 1) {
                $output->writeln('<error>--sales-channel must be a sales channel id: 32 lowercase hexadecimal characters. Nothing was refreshed.</error>');

                return Command::INVALID;
            }
        }
        $result = $this->forms->refresh($channel);
        if (!$result['ok']) {
            $output->writeln('<error>' . OutputFormatter::escape((string) ($result['error'] ?? '')) . '</error>');

            return Command::FAILURE;
        }
        foreach ($result['forms'] as $form) {
            $output->writeln(OutputFormatter::escape($form['name']) . "  {{ tackquote_form('" . $form['slug'] . "') }}");
        }
        $output->writeln(sprintf('%d form(s) saved.', \count($result['forms'])));

        return Command::SUCCESS;
    }
}

