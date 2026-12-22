<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Console\Command;

use AxiTrace\Tracking\Model\Delivery\OutboxProcessor;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `bin/magento axitrace:retry-failed` - sends everything that waits for delivery now,
 * failed rows included, without waiting for the next attempt of the cron.
 *
 * bin/magento constructs every command on every call, so the processor comes as a
 * generated proxy (etc/di.xml): a problem in this module cannot break other commands.
 */
class RetryFailedEventsCommand extends Command
{
    public function __construct(
        private readonly OutboxProcessor $processor,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('axitrace:retry-failed');
        $this->setDescription('Sends waiting and failed AxiTrace purchases and refunds now.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $sent = $this->processor->run(true);
            if ($sent === null) {
                $output->writeln('<comment>AxiTrace: cron is sending right now, try again in a minute.</comment>');

                return Command::FAILURE;
            }
            $output->writeln('<info>AxiTrace: ' . $sent . ' event(s) sent. Details: var/log/axitrace.log</info>');

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $output->writeln('<error>AxiTrace: ' . $e::class . ': ' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }
    }
}
