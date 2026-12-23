<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\Mcp\Server;
use CodeSurface\Mcp\Tools;
use CodeSurface\Support\Paths;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'mcp', description: 'Run the MCP server over stdio')]
final class McpCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store root (default: <data folder>/store, see `doctor`)');
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root (default: discovered)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rc = \CodeSurface\Runtime\RuntimeConfig::fromInput($input);
        $tools = new Tools($rc->appRoot, $rc->store(), $rc->checks(), $rc);
        (new Server($tools))->serve(STDIN, STDOUT);
        return Command::SUCCESS;
    }
}
