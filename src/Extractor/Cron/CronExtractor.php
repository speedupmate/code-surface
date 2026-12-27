<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\Cron;

use CodeSurface\Extractor\Support\XmlItems;
use CodeSurface\Parse\Xml\XmlService;
use CodeSurface\Snapshot\Key;
use CodeSurface\Snapshot\StringCap;

/**
 * `cron`: jobs of `etc/crontab.xml` as `job:<group>/<name>` and groups of `etc/cron_groups.xml` as `group:<id>`.
 * A job has a schedule, or the setting its schedule is read from; with neither it only runs when a setting adds one.
 */
final class CronExtractor extends XmlItems
{
    public const VERSION = 1;

    public function id(): string
    {
        return 'cron';
    }

    public function version(): int
    {
        return self::VERSION;
    }

    protected function files(): array
    {
        return ['~^etc/crontab\.xml$~' => 'jobs', '~^etc/cron_groups\.xml$~' => 'groups'];
    }

    protected function jobs(\DOMElement $root, string $file): void
    {
        foreach (XmlService::children($root, 'group') as $group) {
            $id = $this->name($group, 'id');
            foreach ($id === null ? [] : XmlService::children($group, 'job') as $job) {
                $name = $this->name($job, 'name');
                if ($name !== null) {
                    $this->add('job:' . Key::segment($id) . '/' . Key::segment($name), ['config_path' => self::child($job, 'config_path'), 'instance' => self::className($job, 'instance'),
                        'method' => self::text($job, 'method'), 'schedule' => self::child($job, 'schedule')], $file, $job);
                }
            }
        }
    }

    protected function groups(\DOMElement $root, string $file): void
    {
        foreach (XmlService::children($root, 'group') as $group) {
            $id = $this->name($group, 'id');
            if ($id !== null) {
                $settings = array_map(static fn (\DOMElement $s): string => StringCap::apply($s->localName . '=' . trim($s->textContent)), XmlService::children($group));
                sort($settings, SORT_STRING);
                $this->add('group:' . Key::segment($id), ['settings' => $settings], $file, $group);
            }
        }
    }
}
