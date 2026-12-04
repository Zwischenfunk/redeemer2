<?php

namespace App\Command;

use App\Mailbox\MailboxChecker;
use App\Mailbox\MailboxStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Command line twin of the browser endpoint (PAR-MAIL-06): `app:mailbox:verify <email> [<id> [<debug> [<forcesmtp>]]]`,
 * the same argument order as the legacy `php verifymail.php`.
 *
 * Standard output is exactly one JSON line (the answer of `MailboxChecker`, the same keys as the browser answer), so a
 * script can parse it. The SMTP dialogue of `debug` = 1 goes to standard error; the legacy script mixed it into the
 * output. `forcesmtp` = 1 skips the database cache. The exit code is 0 for every answer, also for failed probes and
 * for an address with a wrong format: those are results, not errors. There is no member session on the command line.
 */
#[AsCommand(name: 'app:mailbox:verify', description: 'Checks whether a mailbox accepts mail and prints the status as one JSON line')]
final class VerifyMailboxCommand extends Command
{
    public function __construct(private readonly MailboxChecker $checker)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setHelp(sprintf('Prints the answer of the mailbox status contract %s (docs/paritaet.md, section 7.4) as one JSON line.', MailboxStatus::CONTRACT_VERSION))
            ->addArgument('email', InputArgument::REQUIRED, 'The address to check')
            ->addArgument('id', InputArgument::OPTIONAL, 'Any text; it is returned unchanged in the answer', '')
            ->addArgument('debug', InputArgument::OPTIONAL, '1 prints the SMTP dialogue to standard error', '0')
            ->addArgument('forcesmtp', InputArgument::OPTIONAL, '1 ignores the answer in the database and asks the mail server', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $trace = '1' === $input->getArgument('debug')
            ? static fn (string $line) => $errors->writeln($line, OutputInterface::OUTPUT_RAW) // dialogue lines contain "<" and ">"
            : null;

        $status = $this->checker->check((string) $input->getArgument('email'), (string) $input->getArgument('id'), '1' === $input->getArgument('forcesmtp'), null, $trace);
        $output->writeln(json_encode($status->toArray(), JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
