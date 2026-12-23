<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\Audit\LicenceAudit;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'audit', description: 'Check snapshots against the licence boundary (no bodies, markup, long strings or host paths)')]
final class AuditCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('files', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'surface.json files');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $failed = false;
        foreach ((array) $input->getArgument('files') as $file) {
            $violations = (new LicenceAudit())->audit((string) file_get_contents($file));
            $output->writeln(sprintf('%s %s (%d violations)', $violations === [] ? 'PASS' : 'FAIL', $file, count($violations)));
            foreach (array_slice($violations, 0, 50) as $v) {
                $output->writeln('  ' . $v);
            }
            $failed = $failed || $violations !== [];
        }
        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
