<?php

/**
 * @file plugins/generic/ojsbrSitemap/classes/OjsbrSitemapSettingsForm.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class OjsbrSitemapSettingsForm
 *
 * @brief The settings of a journal: the pages it takes out of its sitemap.
 */

namespace APP\plugins\generic\ojsbrSitemap\classes;

use APP\core\Application;
use APP\plugins\generic\ojsbrSitemap\OjsbrSitemapPlugin;
use APP\template\TemplateManager;
use PKP\context\Context;
use PKP\form\Form;
use PKP\form\validation\FormValidatorCSRF;
use PKP\form\validation\FormValidatorPost;

class OjsbrSitemapSettingsForm extends Form
{
    public function __construct(
        public OjsbrSitemapPlugin $plugin,
        public Context $context
    ) {
        parent::__construct($plugin->getTemplateResource('settings.tpl'));
        $this->addCheck(new FormValidatorPost($this));
        $this->addCheck(new FormValidatorCSRF($this));
    }

    public function initData()
    {
        $this->setData('excludedPaths', implode("\n", $this->plugin->getExcludedPaths($this->context->getId())));
        parent::initData();
    }

    public function readInputData()
    {
        $this->readUserVars(['excludedPaths']);
        parent::readInputData();
    }

    public function fetch($request, $template = null, $display = false)
    {
        TemplateManager::getManager($request)->assign('pluginName', $this->plugin->getName());
        return parent::fetch($request, $template, $display);
    }

    /**
     * Save the pages, one path per line; the sitemaps are generated again at the next
     * run of the scheduled task (the paths are part of the state they are built from).
     */
    public function execute(...$functionArgs)
    {
        $paths = preg_split('/\R/', (string) $this->getData('excludedPaths')) ?: [];
        $paths = array_values(array_unique(array_filter(array_map(fn (string $line) => SitemapTransformer::path($this->withoutBase($line)), $paths), 'strlen')));
        $this->plugin->updateSetting($this->context->getId(), OjsbrSitemapPlugin::SETTING_EXCLUDED, implode("\n", $paths), 'string');
        $this->plugin->getCache()->clear($this->context->getId());
        return parent::execute(...$functionArgs);
    }

    /**
     * A whole address of a page of the journal, as an editor may paste it, without the
     * address of the journal in any of its languages.
     */
    protected function withoutBase(string $line): string
    {
        $line = trim($line);
        if (!preg_match('#^https?://#i', $line)) {
            return $line;
        }
        $request = Application::get()->getRequest();
        $bases = [];
        foreach (array_merge($this->context->getSupportedLocales(), ['']) as $locale) {
            $bases[] = $request->getDispatcher()->url($request, Application::ROUTE_PAGE, $this->context->getPath(), urlLocaleForPage: $locale);
        }
        usort($bases, fn ($a, $b) => strlen($b) - strlen($a));
        foreach ($bases as $base) {
            if (str_starts_with($line, $base . '/')) {
                return substr($line, strlen($base) + 1);
            }
        }
        return $line;
    }
}
