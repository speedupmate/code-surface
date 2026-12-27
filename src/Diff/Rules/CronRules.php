<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\Delta;
use CodeSurface\Diff\DiffContext;

/** `cron` rules. Letters per usage: override (a job or group an extension declares again), reference (a job it names). */
final class CronRules extends RuleTable
{
    public const RULES = [
        'cron.job.added' => [],
        'cron.job.removed' => ['override' => 'p', 'reference' => 'p'],
        'cron.job.changed' => ['override' => 'p', 'reference' => 'p'],
        'cron.job.schedule-changed' => [],
        'cron.group.added' => [],
        'cron.group.removed' => ['override' => 'p', 'reference' => 'p'],
        'cron.group.changed' => [],
    ];

    public function usages(string $type): array
    {
        return self::u('override', 'reference');
    }

    public function classify(string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification
    {
        return $this->simple($change, "cron.$type.added", "cron.$type.removed", $type, $deltas, static fn (Delta $d): string => match ($d->attribute()) {
            'schedule', 'config_path' => "cron.$type.schedule-changed",
            default => "cron.$type.changed",
        });
    }
}
