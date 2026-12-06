<?php

/**
 * @file plugins/generic/ojsbrSitemap/tests/SitemapCacheTest.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SitemapCacheTest
 *
 * @brief The files of the generated sitemaps: when one is served, when the
 *        sitemaps of a journal are generated again. No database is needed.
 */

namespace APP\plugins\generic\ojsbrSitemap\tests;

use APP\plugins\generic\ojsbrSitemap\classes\SitemapCache;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\tests\PKPTestCase;

#[CoversClass(SitemapCache::class)]
class SitemapCacheTest extends PKPTestCase
{
    protected string $dir;

    protected SitemapCache $cache;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/ojsbrSitemapTest' . getmypid();
        $this->cache = new SitemapCache($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*/{*,.*.tmp}', GLOB_BRACE) ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->dir . '/*') ?: [] as $dir) {
            rmdir($dir);
        }
        is_dir($this->dir) && rmdir($this->dir);
        parent::tearDown();
    }

    /** A sitemap of a language: its index and two parts. */
    protected function parts(string $mark = ''): array
    {
        return ['' => "<sitemapindex>{$mark}</sitemapindex>", 'pages' => "<urlset>p{$mark}</urlset>", 'articles-2026' => "<urlset>a{$mark}</urlset>"];
    }

    public function testAStoredSitemapIsServedUntilItIsAWeekOld(): void
    {
        $this->assertNull($this->cache->fresh(1, 'en'));
        $this->cache->store(1, 'en', $this->parts(), 'a');
        $file = $this->cache->fresh(1, 'en');
        $this->assertNotNull($file);
        $this->assertSame($this->cache->file(1, 'en'), $file);
        $this->assertSame('<urlset>a</urlset>', file_get_contents($this->cache->fresh(1, 'en', 'articles-2026')));
        $this->assertNull($this->cache->fresh(1, 'en', 'articles-2025'), 'A part the sitemap does not have.');
        $this->assertNull($this->cache->fresh(1, 'es'), 'Another language has no file.');
        $this->assertNull($this->cache->fresh(2, 'en'), 'Another journal has no file.');
        $this->assertNotNull($this->cache->fresh(1, 'en', '', time() + SitemapCache::MAX_AGE_SECONDS));
        $this->assertNull($this->cache->fresh(1, 'en', '', time() + SitemapCache::MAX_AGE_SECONDS + 60), 'A file the task stopped updating is not served.');
    }

    public function testASitemapIsStoredWithItsIndex(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->cache->store(1, 'en', ['pages' => '<urlset/>'], 'a');
    }

    public function testThePartsTheIndexNoLongerListsAreRemoved(): void
    {
        $this->cache->store(1, 'pt', $this->parts(), 'a');
        $this->cache->store(1, 'pt_BR', $this->parts(), 'a');
        $this->cache->store(1, 'pt', ['' => '<sitemapindex/>', 'pages' => '<urlset/>'], 'b');
        $this->assertNull($this->cache->fresh(1, 'pt', 'articles-2026'));
        $this->assertNotNull($this->cache->fresh(1, 'pt', 'pages'));
        $this->assertNotNull($this->cache->fresh(1, 'pt_BR', 'articles-2026'), 'Another language whose code starts the same is not touched.');
    }

    public function testTheNamesOfTheParts(): void
    {
        foreach (['pages', 'issues', 'articles-2026', 'articles-1999', 'articles-undated'] as $part) {
            $this->assertTrue(SitemapCache::isPart($part), $part);
        }
        foreach (['', 'index', 'articles-', 'articles-26', 'articles-2026.xml', '../etc', 'PAGES', 'articles-2026/x'] as $part) {
            $this->assertFalse(SitemapCache::isPart($part), $part);
        }
    }

    public function testAnEmptyFileIsNotServed(): void
    {
        $this->cache->store(1, 'en', ['' => ''], 'a');
        $this->assertNull($this->cache->fresh(1, 'en'));
    }

    public function testALocaleOrAPartCannotLeaveTheDirectory(): void
    {
        $this->assertSame($this->dir . '/1/etcpasswd.xml', $this->cache->file(1, '../../etc/passwd'));
        $this->assertSame($this->dir . '/1/pt_BR.xml', $this->cache->file(1, 'pt_BR'));
        $this->assertSame($this->dir . '/1/pt_BR.articles-2026.xml', $this->cache->file(1, 'pt_BR', 'articles-2026'));
        $this->assertSame($this->dir . '/1/en.etcpasswd.xml', $this->cache->file(1, 'en', '../../etc/passwd'));
    }

    public function testEachLanguageIsGeneratedAgainWhenTheContentChangesOrOnceADay(): void
    {
        $now = time();
        $this->assertTrue($this->cache->isStale(1, 'en', 'a'), 'Never generated.');
        $this->cache->store(1, 'en', $this->parts(), 'a', $now);
        $this->assertFalse($this->cache->isStale(1, 'en', 'a', $now + 3600));
        $this->assertTrue($this->cache->isStale(1, 'pt_BR', 'a', $now + 3600), 'Another language was not generated yet.');
        $this->assertTrue($this->cache->isStale(1, 'en', 'b', $now + 3600), 'The content changed.');
        $this->assertTrue($this->cache->isStale(1, 'en', 'a', $now + SitemapCache::REFRESH_SECONDS), 'A day old.');
        $this->cache->store(1, 'pt_BR', $this->parts(), 'a', $now);
        $this->assertFalse($this->cache->isStale(1, 'en', 'a', $now + 3600), 'Storing a language keeps the state of the others.');
    }

    public function testTheStateOfTheFormerVersionMakesEveryLanguageStale(): void
    {
        mkdir($this->dir . '/1', 0755, true);
        file_put_contents($this->dir . '/1/state.json', json_encode(['signature' => 'a', 'generated' => time()]));
        file_put_contents($this->dir . '/1/en.xml', '<urlset/>');
        $this->assertTrue($this->cache->isStale(1, 'en', 'a'));
    }

    public function testOnlyTheLanguagesOfTheJournalAreKept(): void
    {
        foreach (['en', 'pt_BR', 'es'] as $locale) {
            $this->cache->store(1, $locale, $this->parts(), 'a');
        }
        $this->cache->store(2, 'es', $this->parts(), 'a');
        $this->cache->keepOnly(1, ['en', 'pt_BR']);
        $this->assertNotNull($this->cache->fresh(1, 'en'));
        $this->assertNotNull($this->cache->fresh(1, 'pt_BR', 'pages'));
        $this->assertNull($this->cache->fresh(1, 'es'));
        $this->assertNull($this->cache->fresh(1, 'es', 'pages'));
        $this->assertTrue($this->cache->isStale(1, 'es', 'a'));
        $this->assertNotNull($this->cache->fresh(2, 'es'), 'Another journal is not touched.');
        $this->cache->clear(1);
        $this->assertNull($this->cache->fresh(1, 'en'));
        $this->assertNotNull($this->cache->fresh(2, 'es'));
    }
}
