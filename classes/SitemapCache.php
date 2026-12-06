<?php

/**
 * @file plugins/generic/ojsbrSitemap/classes/SitemapCache.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SitemapCache
 *
 * @brief The sitemaps generated ahead of time. For each journal and language: the
 *        sitemap index (<locale>.xml) and its parts (<locale>.<part>.xml: pages,
 *        issues, articles of each year), with the state of the content each
 *        language was generated from.
 */

namespace APP\plugins\generic\ojsbrSitemap\classes;

class SitemapCache
{
    /** A sitemap is regenerated at least this often, even when no content changed. */
    public const REFRESH_SECONDS = 86400;

    /** A file older than this is not served: the scheduled task is not running. */
    public const MAX_AGE_SECONDS = 7 * 86400;

    /** The part that is the sitemap index of a language. */
    public const INDEX = '';

    public function __construct(protected string $dir)
    {
    }

    /**
     * Whether a name is the name of a part of a sitemap: pages, issues, articles-<year>
     * or articles-undated.
     */
    public static function isPart(string $part): bool
    {
        return (bool) preg_match('/^(pages|issues|articles-(\d{4}|undated))$/', $part);
    }

    public function file(int $contextId, string $locale, string $part = self::INDEX): string
    {
        $locale = (string) preg_replace('/[^A-Za-z0-9_@]/', '', $locale);
        $part = (string) preg_replace('/[^a-z0-9-]/', '', $part);
        return "{$this->dir}/{$contextId}/{$locale}" . ($part === '' ? '' : ".{$part}") . '.xml';
    }

    protected function stateFile(int $contextId): string
    {
        return "{$this->dir}/{$contextId}/state.json";
    }

    /**
     * The path of a sitemap to serve, or null when there is none or it is too old.
     */
    public function fresh(int $contextId, string $locale, string $part = self::INDEX, ?int $now = null): ?string
    {
        $file = $this->file($contextId, $locale, $part);
        clearstatcache(true, $file);
        if (!is_file($file) || filesize($file) === 0) {
            return null;
        }
        return ($now ?? time()) - filemtime($file) <= self::MAX_AGE_SECONDS ? $file : null;
    }

    /**
     * Whether the sitemap of a journal in a language must be generated again: it was
     * never generated, the content changed since then, or it is a day old.
     */
    public function isStale(int $contextId, string $locale, string $signature, ?int $now = null): bool
    {
        $state = $this->state($contextId)['locales'][$locale] ?? null;
        return !is_array($state)
            || ($state['signature'] ?? null) !== $signature
            || ($now ?? time()) - (int) ($state['generated'] ?? 0) >= self::REFRESH_SECONDS
            || !is_file($this->file($contextId, $locale));
    }

    /**
     * Store the sitemap of a language: its parts first, then the index, so the index
     * never lists a part that is not there yet; then the parts it no longer lists are
     * removed and the state is recorded. Each file is written next to its final name
     * and renamed, so a request never reads a file being written.
     *
     * @param array<string, string> $parts part => XML; the index is the part ''
     */
    public function store(int $contextId, string $locale, array $parts, string $signature, ?int $now = null): void
    {
        if (!isset($parts[self::INDEX])) {
            throw new \InvalidArgumentException('A sitemap is stored with its index.');
        }
        foreach ($parts as $part => $xml) {
            if ($part !== self::INDEX) {
                $this->write($this->file($contextId, $locale, (string) $part), $xml);
            }
        }
        $this->write($this->file($contextId, $locale), $parts[self::INDEX]);

        $keep = array_map(fn ($part) => $this->file($contextId, $locale, (string) $part), array_keys($parts));
        foreach ($this->filesOf($contextId, $locale) as $file) {
            if (!in_array($file, $keep, true)) {
                @unlink($file);
            }
        }

        $state = $this->state($contextId);
        $state['locales'][$locale] = ['signature' => $signature, 'generated' => $now ?? time()];
        $this->write($this->stateFile($contextId), json_encode($state));
    }

    /**
     * Remove the sitemaps of a journal (plugin turned off).
     */
    public function clear(int $contextId): void
    {
        foreach (glob("{$this->dir}/{$contextId}/*") ?: [] as $file) {
            @unlink($file);
        }
    }

    /**
     * Remove the sitemaps of languages the journal no longer has.
     *
     * @param string[] $locales
     */
    public function keepOnly(int $contextId, array $locales): void
    {
        $keep = array_map(fn (string $locale) => basename($this->file($contextId, $locale), '.xml'), $locales);
        foreach (glob("{$this->dir}/{$contextId}/*.xml") ?: [] as $file) {
            if (!in_array(explode('.', basename($file))[0], $keep, true)) {
                @unlink($file);
            }
        }
        $state = $this->state($contextId);
        if (isset($state['locales'])) {
            $state['locales'] = array_intersect_key($state['locales'], array_flip($locales));
            $this->write($this->stateFile($contextId), json_encode($state));
        }
    }

    /**
     * The files of the sitemap of a language: the index and the parts.
     *
     * @return string[]
     */
    protected function filesOf(int $contextId, string $locale): array
    {
        $index = $this->file($contextId, $locale);
        $prefix = substr($index, 0, -strlen('.xml'));
        return array_values(array_filter(
            glob("{$this->dir}/{$contextId}/*.xml") ?: [],
            fn (string $file) => $file === $index || (str_starts_with($file, $prefix . '.') && self::isPart(substr($file, strlen($prefix) + 1, -strlen('.xml'))))
        ));
    }

    protected function state(int $contextId): array
    {
        $file = $this->stateFile($contextId);
        $state = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($state) ? $state : [];
    }

    protected function write(string $file, string $content): void
    {
        $this->makeDir(dirname($file));
        $temporary = $file . '.' . getmypid() . '.tmp';
        if (file_put_contents($temporary, $content) !== strlen($content) || !rename($temporary, $file)) {
            @unlink($temporary);
            throw new \RuntimeException("The sitemap could not be written to {$file}.");
        }
    }

    protected function makeDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException("The directory {$dir} could not be created.");
        }
    }
}
