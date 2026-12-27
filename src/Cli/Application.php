<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use Symfony\Component\Console\Application as ConsoleApplication;

/**
 * Command-line entry point of code-surface.
 */
final class Application extends ConsoleApplication
{
    public function __construct()
    {
        parent::__construct(\CodeSurface\App\ToolInfo::NAME, \CodeSurface\App\ToolInfo::VERSION);
        $this->addCommands([new VersionsCommand(), new BuildCommand(), new AuditCommand(), new DiffCommand(), new DiffChainCommand(), new CheckCommand(), new McpCommand(), new DoctorCommand(), new NotesCommand(), new ChecksCommand(), new ClonesCommand(), new StoreCommand(), new WarmCommand(), new BuildDiffCommand(), new CoreStoreCommand(), new SourcesCommand(), new SurfacesCommand(), new ReposCommand(), new CompareCommand(), new CodebaseCommand()]);
    }
}
