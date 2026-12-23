<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\Docs\NotesRepository;
use CodeSurface\Runtime\RuntimeConfig;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'notes', description: 'Upgrade notes (hyva-docs) of this instance: `notes status`, or `notes sync` to clone or pull them with the instance\'s own git access')]
final class NotesCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('action', InputArgument::OPTIONAL, 'status or sync', 'status');
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root (default: discovered)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $notes = NotesRepository::fromRuntime(RuntimeConfig::fromInput($input));
        $action = (string) $input->getArgument('action');
        if ($action === 'sync') {
            $r = $notes->sync();
            $output->writeln("{$r['action']} {$r['commit']}");
            return Command::SUCCESS;
        }
        if ($action !== 'status') {
            throw new \InvalidArgumentException("Unknown action $action: use status or sync");
        }
        $s = $notes->status();
        $output->writeln(sprintf('%s %s%s', $s['state'], $s['path'], $s['commit'] !== null ? " {$s['commit']} (origin {$s['origin']})" : ($s['url'] === null ? ' (optional; to use them, set notes_url and run `notes sync`)' : " (run `notes sync`; origin {$s['url']})")));
        return $s['state'] === 'present' ? Command::SUCCESS : Command::FAILURE;
    }
}
