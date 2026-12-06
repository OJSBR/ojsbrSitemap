<?php

/**
 * @file plugins/generic/ojsbrSitemap/classes/SitemapTask.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SitemapTask
 *
 * @brief Generates the sitemaps of the journals where the plugin is enabled, in
 *        each language, when their content changed or once a day.
 *
 *        A run of the scheduler may be stopped by the server after some time (55 s
 *        where it runs every minute), so a run generates languages only while it is
 *        under BUDGET_SECONDS, one language at a time, and the next run goes on with
 *        the languages left. The page serves the files at once.
 */

namespace APP\plugins\generic\ojsbrSitemap\classes;

use APP\core\Application;
use APP\journal\Journal;
use APP\plugins\generic\ojsbrSitemap\OjsbrSitemapPlugin;
use PKP\plugins\PluginRegistry;
use PKP\scheduledTask\ScheduledTask;
use PKP\scheduledTask\ScheduledTaskHelper;

class SitemapTask extends ScheduledTask
{
    /** A run starts no new language after this many seconds. */
    public const BUDGET_SECONDS = 25;

    protected int $started = 0;

    public function getName(): string
    {
        return __('plugins.generic.ojsbrSitemap.task');
    }

    protected function executeActions(): bool
    {
        $this->started = time();
        $plugin = $this->getPlugin();
        $cache = $plugin->getCache();
        $success = true;
        foreach (Application::getContextDAO()->getAll(true)->toIterator() as $journal) { /** @var Journal $journal */
            // The scheduler registers the plugin without a context: it is enabled or
            // not per journal (pkp/pkp-lib#11793).
            if (!$plugin->getEnabled($journal->getId())) {
                $cache->clear($journal->getId());
                continue;
            }
            try {
                if (!$this->generate($plugin, $cache, $journal)) {
                    break;
                }
            } catch (\Throwable $e) {
                $success = false;
                $this->addExecutionLogEntry($journal->getPath() . ': ' . $e->getMessage(), ScheduledTaskHelper::SCHEDULED_TASK_MESSAGE_TYPE_ERROR);
            }
        }
        return $success;
    }

    /** Whether the run may start another language. */
    protected function hasTime(): bool
    {
        return time() - $this->started < self::BUDGET_SECONDS;
    }

    /**
     * Generate the sitemaps of a journal in the languages where they are stale. Each
     * language is replaced when its new version is ready: the old one is served
     * meanwhile.
     *
     * @return bool false: the run is out of time; the next run goes on
     */
    protected function generate(OjsbrSitemapPlugin $plugin, SitemapCache $cache, Journal $journal): bool
    {
        $locales = $journal->getSupportedLocales();
        $cache->keepOnly($journal->getId(), $locales);
        $signature = $plugin->getSignature($journal);
        $done = [];
        foreach ($locales as $locale) {
            if (!$cache->isStale($journal->getId(), $locale, $signature)) {
                continue;
            }
            if (!$this->hasTime()) {
                $this->log($journal, $done, true);
                return false;
            }
            $cache->store($journal->getId(), $locale, $plugin->generateSitemap($journal, $locale), $signature);
            $done[] = $locale;
        }
        $this->log($journal, $done, false);
        return true;
    }

    protected function log(Journal $journal, array $done, bool $stopped): void
    {
        if ($done || $stopped) {
            $this->addExecutionLogEntry(
                $journal->getPath() . ': ' . ($done ? implode(', ', $done) : '-') . ($stopped ? ' (the next run goes on)' : ''),
                ScheduledTaskHelper::SCHEDULED_TASK_MESSAGE_TYPE_COMPLETED
            );
        }
    }

    protected function getPlugin(): OjsbrSitemapPlugin
    {
        $plugin = PluginRegistry::getPlugin('generic', 'ojsbrsitemapplugin');
        return $plugin instanceof OjsbrSitemapPlugin ? $plugin : new OjsbrSitemapPlugin();
    }
}
