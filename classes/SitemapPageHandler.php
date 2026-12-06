<?php

/**
 * @file plugins/generic/ojsbrSitemap/classes/SitemapPageHandler.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SitemapPageHandler
 *
 * @brief The sitemap pages. Of a journal: the sitemap index (sitemap) and its parts
 *        (sitemap?part=pages, issues, articles-<year>), from the files the scheduled
 *        task generated or, when there are none, built at once. Of the site: the
 *        index of OJS, with the parts of each journal where the plugin is enabled
 *        in place of the journal sitemap, since an index may not list an index.
 */

namespace APP\plugins\generic\ojsbrSitemap\classes;

use APP\core\Application;
use APP\core\Request;
use APP\journal\Journal;
use APP\pages\sitemap\SitemapHandler;
use APP\plugins\generic\ojsbrSitemap\OjsbrSitemapPlugin;
use DOMDocument;
use DOMElement;
use PKP\facades\Locale;
use PKP\pages\sitemap\PKPSitemapHandler;

class SitemapPageHandler extends SitemapHandler
{
    public const SITEMAP_NAMESPACE = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    public function __construct(protected OjsbrSitemapPlugin $plugin)
    {
        parent::__construct();
    }

    /**
     * Serve the sitemap index or a part of it, with the headers OJS sends with the sitemap.
     */
    public function index($args, $request)
    {
        $context = $request->getContext();
        if (!$context instanceof Journal) {
            $this->send($this->siteIndex($request)->saveXML());
            return;
        }
        $part = (string) $request->getUserVar('part');
        if ($part !== SitemapCache::INDEX && !SitemapCache::isPart($part)) {
            $this->notFound();
            return;
        }
        $cache = $this->plugin->getCache();
        $locale = Locale::getLocale();
        $file = $cache->fresh($context->getId(), $locale, $part);
        if ($file !== null) {
            $this->send(null, $file);
            return;
        }
        // No file yet (the scheduled tasks are not running, or the journal was just
        // enabled): built now and kept for the next requests.
        $parts = $this->plugin->buildSitemap($request, $context);
        try {
            $cache->store($context->getId(), $locale, $parts, $this->plugin->getSignature($context));
        } catch (\Throwable $e) {
            error_log('ojsbrSitemap: the sitemap of journal ' . $context->getId() . ' was not kept: ' . $e->getMessage());
        }
        isset($parts[$part]) ? $this->send($parts[$part]) : $this->notFound();
    }

    /**
     * The sitemap OJS builds for a journal without its articles and issues: home page,
     * announcements, about pages and custom pages.
     */
    public function pagesOfJournal(Request $request): DOMDocument
    {
        return PKPSitemapHandler::_createContextSitemap($request);
    }

    /** A url element, as OJS writes it. */
    public function urlElement(DOMDocument $doc, string $loc): DOMElement
    {
        return $this->_createUrlTree($doc, $loc);
    }

    /**
     * The sitemap index of the site: for a journal where the plugin is enabled and its
     * index was generated, the parts it lists; for the others, its sitemap, as OJS does.
     */
    public function siteIndex(Request $request): DOMDocument
    {
        $doc = $this->_createSitemapIndex($request);
        $root = $doc->documentElement;
        $cache = $this->plugin->getCache();
        foreach (Application::getContextDAO()->getAll(true)->toIterator() as $journal) { /** @var Journal $journal */
            if (!$this->plugin->getEnabled($journal->getId())) {
                continue;
            }
            $locale = in_array(Locale::getLocale(), $journal->getSupportedLocales(), true) ? Locale::getLocale() : $journal->getPrimaryLocale();
            $file = $cache->fresh($journal->getId(), $locale);
            $index = new DOMDocument();
            if ($file === null || !@$index->load($file) || $index->documentElement?->localName !== 'sitemapindex') {
                continue;
            }
            $sitemapUrl = $request->url($journal->getPath(), 'sitemap');
            foreach (iterator_to_array($root->childNodes) as $entry) {
                if ($entry instanceof DOMElement && trim($entry->textContent) === $sitemapUrl) {
                    foreach ($index->documentElement->childNodes as $part) {
                        if ($part instanceof DOMElement) {
                            $root->insertBefore($doc->importNode($part, true), $entry);
                        }
                    }
                    $root->removeChild($entry);
                }
            }
        }
        return $doc;
    }

    protected function send(?string $xml, ?string $file = null): void
    {
        header('Content-Type: application/xml');
        header('Cache-Control: private');
        header('Content-Disposition: inline; filename=sitemap.xml');
        header('Content-Length: ' . ($file !== null ? filesize($file) : strlen((string) $xml)));
        $file !== null ? readfile($file) : print($xml);
    }

    protected function notFound(): void
    {
        http_response_code(404);
        header('Content-Type: text/plain');
        echo 'Not Found';
    }
}
