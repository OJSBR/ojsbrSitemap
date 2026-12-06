{**
 * plugins/generic/ojsbrSitemap/templates/settings.tpl
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * Settings of a journal: the pages it takes out of its sitemap.
 *}
<script>
	$(function() {ldelim}
		$('#ojsbrSitemapSettings').pkpHandler('$.pkp.controllers.form.AjaxFormHandler');
	{rdelim});
</script>

<form class="pkp_form" id="ojsbrSitemapSettings" method="POST" action="{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="settings" save=true}">
	{csrf}
	{include file="controllers/notification/inPlaceNotification.tpl" notificationId="ojsbrSitemapSettingsNotification"}

	{fbvFormArea id="ojsbrSitemapExcludedArea"}
		{fbvFormSection title="plugins.generic.ojsbrSitemap.settings.excluded"}
			<p class="pkp_help">{translate key="plugins.generic.ojsbrSitemap.settings.excluded.description"}</p>
			{fbvElement type="textarea" id="excludedPaths" name="excludedPaths" value=$excludedPaths rows=6}
		{/fbvFormSection}
	{/fbvFormArea}

	{fbvFormButtons submitText="common.save"}
</form>
