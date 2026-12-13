<?php
/**
 * Plugin Name: SEO Maxxing Open Source
 * Description: SEO editorial, dados estruturados, mapas XML, links e relatórios para WordPress.
 * Version: 0.19.4
 * Requires PHP: 8.3
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: csgs-seo
 */

declare(strict_types=1);

namespace Csgs\Seo;

if (!defined('ABSPATH')) {
    exit;
}

// The two distributions share block names and storage. Load one emitter per site.
if (defined('SEO_MAXXING_ENTRY')) {
    add_action('admin_notices', static function (): void {
        echo '<div class="notice notice-warning"><p>Há duas edições do SEO Maxxing ativas. Mantenha apenas uma por site.</p></div>';
    });
    return;
}
define('SEO_MAXXING_ENTRY', __FILE__);

require_once __DIR__ . '/src/Settings.php';
require_once __DIR__ . '/src/Access.php';
require_once __DIR__ . '/src/Modules.php';
require_once __DIR__ . '/src/CatalogLinks.php';
require_once __DIR__ . '/src/Commerce.php';
require_once __DIR__ . '/src/Maintenance.php';
require_once __DIR__ . '/src/InlineSeo.php';
require_once __DIR__ . '/src/IndexNow.php';
require_once __DIR__ . '/src/SearchConsoleStore.php';
require_once __DIR__ . '/src/RankTracker.php';
require_once __DIR__ . '/src/GoogleReadClient.php';
require_once __DIR__ . '/src/AdSenseClient.php';
require_once __DIR__ . '/src/AdSense.php';
require_once __DIR__ . '/src/AnalyticsStore.php';
require_once __DIR__ . '/src/AnalyticsHistory.php';
require_once __DIR__ . '/src/AnalyticsClient.php';
require_once __DIR__ . '/src/Analytics.php';
require_once __DIR__ . '/src/AnalyticsTag.php';
require_once __DIR__ . '/src/SearchConsoleClient.php';
require_once __DIR__ . '/src/SearchConsole.php';
require_once __DIR__ . '/src/Listing.php';
require_once __DIR__ . '/src/Metadata.php';
require_once __DIR__ . '/src/TemplateTokens.php';
require_once __DIR__ . '/src/SocialImage.php';
require_once __DIR__ . '/src/SocialMetadata.php';
require_once __DIR__ . '/src/SocialOverlay.php';
require_once __DIR__ . '/src/SocialWatermark.php';
require_once __DIR__ . '/src/Redirects.php';
require_once __DIR__ . '/src/RedirectHits.php';
require_once __DIR__ . '/src/ImageSources.php';
require_once __DIR__ . '/src/Sitemap.php';
require_once __DIR__ . '/src/NewsSitemap.php';
require_once __DIR__ . '/src/HtmlSitemap.php';
require_once __DIR__ . '/src/LocalSitemap.php';
require_once __DIR__ . '/src/LegacySchema.php';
require_once __DIR__ . '/src/TermGraph.php';
require_once __DIR__ . '/src/PageSchema.php';
require_once __DIR__ . '/src/ElementorBridge.php';
require_once __DIR__ . '/src/SpecializedSchemaPresets.php';
require_once __DIR__ . '/src/SchemaPresetDetails.php';
require_once __DIR__ . '/src/SchemaPresets.php';
require_once __DIR__ . '/src/BlockSettings.php';
require_once __DIR__ . '/src/SchemaBlocks.php';
require_once __DIR__ . '/src/DiscoveryBlocks.php';
require_once __DIR__ . '/src/SeoScore.php';
require_once __DIR__ . '/src/LocalDirectory.php';
require_once __DIR__ . '/src/SchemaComposition.php';
require_once __DIR__ . '/src/SchemaLinkRelations.php';
require_once __DIR__ . '/src/SchemaBlockCard.php';
require_once __DIR__ . '/src/TableOfContents.php';
require_once __DIR__ . '/src/LocalLocations.php';
require_once __DIR__ . '/src/Schema.php';
require_once __DIR__ . '/src/PageCache.php';
require_once __DIR__ . '/src/Monitor404.php';
require_once __DIR__ . '/src/LinkExtractor.php';
require_once __DIR__ . '/src/AutoLinks.php';
require_once __DIR__ . '/src/LinkAudit.php';
require_once __DIR__ . '/src/LinkEditor.php';
require_once __DIR__ . '/src/MapCatalog.php';
require_once __DIR__ . '/src/KeywordMaps.php';
require_once __DIR__ . '/src/MapDocument.php';
require_once __DIR__ . '/src/MapJobs.php';
require_once __DIR__ . '/src/LinkExports.php';
require_once __DIR__ . '/src/LinkReplacement.php';
require_once __DIR__ . '/src/LinkEdit.php';
require_once __DIR__ . '/src/PublicHttp.php';
require_once __DIR__ . '/src/VideoCatalog.php';
require_once __DIR__ . '/src/VideoSources.php';
require_once __DIR__ . '/src/VideoWorker.php';
require_once __DIR__ . '/src/AnalyzerSource.php';
require_once __DIR__ . '/src/AnalyzerSignals.php';
require_once __DIR__ . '/src/SeoAnalyzer.php';
require_once __DIR__ . '/src/AnalyzerHistory.php';
require_once __DIR__ . '/src/ExternalLinkChecks.php';
require_once __DIR__ . '/src/RobotsRules.php';
require_once __DIR__ . '/src/ExternalLinkBatch.php';
require_once __DIR__ . '/src/PublicationPolicy.php';
require_once __DIR__ . '/src/WorkStore.php';
require_once __DIR__ . '/src/LocalState.php';
require_once __DIR__ . '/src/ChangeJournal.php';
require_once __DIR__ . '/src/TransferMap.php';
require_once __DIR__ . '/src/TransferPackage.php';
require_once __DIR__ . '/src/Restore.php';
require_once __DIR__ . '/src/LinkCsv.php';
require_once __DIR__ . '/src/EditorialCsv.php';
require_once __DIR__ . '/src/RecoveryAdmin.php';
require_once __DIR__ . '/src/ServiceStore.php';
require_once __DIR__ . '/src/PageSpeed.php';
require_once __DIR__ . '/src/ReportData.php';
require_once __DIR__ . '/src/SeoReports.php';
require_once __DIR__ . '/src/Trends.php';

register_activation_hook(__FILE__, [Access::class,'install']);
register_deactivation_hook(__FILE__, static fn () => wp_unschedule_hook(AdSense::EVENT));
register_deactivation_hook(__FILE__, [Monitor404::class, 'unschedule']);
register_deactivation_hook(__FILE__, static fn () => wp_unschedule_hook(IndexNow::EVENT));
register_deactivation_hook(__FILE__, static fn () => wp_unschedule_hook('sx_home_refresh'));
register_deactivation_hook(__FILE__, static fn () => wp_unschedule_hook(SearchConsole::EVENT));
register_deactivation_hook(__FILE__, static fn () => wp_unschedule_hook(Analytics::EVENT));
register_deactivation_hook(__FILE__, static fn () => wp_unschedule_hook(VideoWorker::EVENT));
register_deactivation_hook(__FILE__, [LinkAudit::class, 'unschedule']);
register_deactivation_hook(__FILE__, static fn()=>wp_unschedule_hook(MapJobs::EVENT));
register_deactivation_hook(__FILE__, static fn()=>wp_unschedule_hook(LinkExports::EVENT));
register_deactivation_hook(__FILE__, static fn()=>wp_unschedule_hook(LinkExports::GC));
register_deactivation_hook(__FILE__, static fn()=>wp_unschedule_hook(Restore::EVENT));
register_deactivation_hook(__FILE__, static fn()=>wp_unschedule_hook(ServiceStore::EVENT));
register_deactivation_hook(__FILE__, [ExternalLinkBatch::class, 'unschedule']);
register_deactivation_hook(__FILE__, static fn () => wp_unschedule_hook(LinkReplacement::EVENT));
register_deactivation_hook(__FILE__, static fn () => wp_unschedule_hook(PageCache::EXTRA));

add_action('plugins_loaded', static function (): void {
    Access::register();
    Modules::register();
    if (Modules::enabled('commerce')) Commerce::register();
    Maintenance::register();
    if (Modules::enabled('adsense')) (new AdSense(new AdSenseClient()))->register();
    $settings = new Settings();
    $indexNow = new IndexNow($settings);
    if (Modules::enabled('indexnow')) $indexNow->register();
    $console = new SearchConsole(new SearchConsoleClient());
    if (Modules::enabled('rank')) RankTracker::register();
    RecoveryAdmin::register();
    if (Modules::enabled('reports')) ServiceStore::register();
    if (Modules::enabled('video')) VideoWorker::register();
    if (Modules::enabled('search')) $console->register();
    $analytics = new Analytics(new AnalyticsClient());
    if (Modules::enabled('analytics')) $analytics->register();
    $metadata = new Metadata($settings);
    (new InlineSeo($settings))->register();
    $cli = defined('WP_CLI') && WP_CLI;
    if (is_admin() || wp_doing_cron() || $cli) {
        require_once __DIR__ . '/src/HomeWidget.php';
        (new HomeWidget($console, $analytics))->register();
    }
    $redirects = new Redirects();
    $publication = new PublicationPolicy();
    $pageSchema = new PageSchema($metadata, $settings);
    $pageSchema->register();
    $locations = new LocalLocations($settings);
    $locations->register();
    $schemaBlocks = new SchemaBlocks();
    BlockSettings::register();
    add_action('init', [$schemaBlocks, 'register']);
    add_action('init', [new DiscoveryBlocks($settings, $locations), 'register']);
    $schema = new Schema(new LegacySchema($metadata, $settings), $pageSchema, $locations, $settings, $metadata, $schemaBlocks);
    $schema->register();
    add_filter('seo_maxxing/setup_entity',[$schema,'sanitizeEntity']);
    if (Modules::enabled('schema')) TermGraph::register();
    $sitemap = new Sitemap($settings, new LocalSitemap($schema, $locations),$schema);
    $sitemap->registerInvalidation();
    ImageSources::register();
    $htmlSitemap = new HtmlSitemap($settings, $metadata, $sitemap);
    $htmlSitemap->registerInvalidation();
    $monitor404 = new Monitor404();
    if (Modules::enabled('monitor')) $monitor404->register();
    $linkAudit = new LinkAudit(new LinkExtractor());
    if (Modules::enabled('links')) $linkAudit->register();
    if (Modules::enabled('links')) (new LinkEditor($linkAudit,$settings))->register();
    $mapJobs=new MapJobs($linkAudit);
    if (Modules::enabled('links')) $mapJobs->register();
    $exports=new LinkExports($linkAudit);
    if (Modules::enabled('links')) $exports->register();
    $externalBatch = new ExternalLinkBatch($linkAudit, new ExternalLinkChecks());
    if (Modules::enabled('links')) $externalBatch->register();
    $replacements = new LinkReplacement($linkAudit);
    if (Modules::enabled('links')) add_action(LinkReplacement::EVENT, [$replacements, 'process'], 10, 4);

    if (is_admin() || $cli) {
        require_once __DIR__ . '/src/LinkCheckArchive.php';
        require_once __DIR__ . '/src/RankMathImport.php';
        require_once __DIR__ . '/src/RankMathSchemaImport.php';
        require_once __DIR__ . '/src/RankMathRedirectImport.php';
        require_once __DIR__ . '/src/RankMathSettingsImport.php';
        $metadataImport = new RankMathImport($settings);
        $schemaImport = new RankMathSchemaImport($schema);
        $redirectImport = new RankMathRedirectImport($redirects);
        $settingsImport = new RankMathSettingsImport($settings, $publication, $sitemap, $schema);
    }

    if (is_admin()) {
        add_action('admin_init', [RedirectHits::class, 'prepare']);
        require_once __DIR__ . '/src/RedirectCsv.php';
        require_once __DIR__ . '/src/RedirectServerExport.php';
        require_once __DIR__ . '/src/RedirectCategories.php';
        add_action('admin_post_' . RedirectServerExport::ACTION, [new RedirectServerExport($redirects), 'download']);
        add_action('admin_post_' . RedirectCategories::ACTION, [new RedirectCategories($redirects), 'save']);
        require_once __DIR__ . '/src/LinkReplacementAdmin.php';
        (new LinkReplacementAdmin($replacements))->register();
        require_once __DIR__ . '/src/AutoLinksAdmin.php';
        require_once __DIR__ . '/src/AdminMedia.php';
        require_once __DIR__ . '/src/EditorialAdmin.php';
        require_once __DIR__ . '/src/EditorialChanges.php';
        require_once __DIR__ . '/src/ElementorTools.php';
        require_once __DIR__ . '/src/Admin.php';
        require_once __DIR__ . '/src/AdminWorkspace.php';
        require_once __DIR__ . '/src/IndexNowAdmin.php';
        (new IndexNowAdmin($indexNow))->register();
        require_once __DIR__ . '/src/SearchConsoleAdmin.php';
        (new SearchConsoleAdmin($console))->register();
        require_once __DIR__ . '/src/AnalyticsAdmin.php';
        (new AnalyticsAdmin($analytics))->register();
        require_once __DIR__ . '/src/RankTrackerAdmin.php';
        (new RankTrackerAdmin($console))->register();
        require_once __DIR__ . '/src/AnalyzerAdmin.php';
        require_once __DIR__ . '/src/ServicesAdmin.php';
        if (Modules::enabled('reports')) ServicesAdmin::register();
        (new AnalyzerAdmin())->register();
        require_once __DIR__ . '/src/VideoAdmin.php';
        (new VideoAdmin())->register();
        (new AdminWorkspace($settings, $sitemap, $monitor404))->register();
        require_once __DIR__ . '/src/SchemaAdmin.php';
        require_once __DIR__ . '/src/LegacyBlockConverter.php';
        require_once __DIR__ . '/src/BlockMigrationAdmin.php';
        require_once __DIR__ . '/src/SchemaUrlImport.php';
        require_once __DIR__ . '/src/Monitor404Admin.php';
        require_once __DIR__ . '/src/LinkAuditAdmin.php';
        require_once __DIR__ . '/src/LinkCenter.php';
        require_once __DIR__ . '/src/MigrationAdmin.php';
        $schemaAdmin = new SchemaAdmin($schema, $pageSchema, $locations);
        (new Admin($settings, $metadata, $redirects, $sitemap, $schema, $monitor404, $htmlSitemap, $publication, $pageSchema, $schemaAdmin))->register();
        (new AutoLinksAdmin())->register();
        (new RedirectCsv($redirects))->register();
        $score = new SeoScore($settings, $metadata, $schema);
        $score->register();
        (new EditorialAdmin($settings, $metadata, $score, new EditorialChanges($settings)))->register();
        if (Modules::enabled('schema')) $schemaAdmin->register();
        (new BlockMigrationAdmin(new LegacyBlockConverter($schema)))->register();
        if (Modules::enabled('schema')) (new SchemaUrlImport())->register();
        (new Monitor404Admin($monitor404))->register();
        (new LinkAuditAdmin($linkAudit, $externalBatch))->register();
        (new LinkCenter($mapJobs,$exports))->register();
        (new MigrationAdmin($settingsImport, $metadataImport, $schemaImport, $redirectImport,$schema))->register();
    }

    if ($cli) {
        \WP_CLI::add_command('csgs-seo import-ga4', [AnalyticsStore::class, 'import'], ['synopsis'=>'[--file=<path>] [--apply]']);
        \WP_CLI::add_command('csgs-seo import-rank-tracker', [RankTracker::class, 'import'], ['synopsis'=>'[--file=<path>] [--apply]']);
        \WP_CLI::add_command('csgs-seo import-analyzer', [AnalyzerHistory::class,'import'], ['synopsis'=>'[--file=<path>] [--apply]']);
        \WP_CLI::add_command('csgs-seo import-search-console', [SearchConsoleStore::class, 'import'], ['synopsis'=>'[--file=<path>] [--apply]']);
        \WP_CLI::add_command('csgs-seo import-indexnow', static function (array $args, array $flags): void {
            $rows = get_option('rank_math_indexnow_log', []);
            if (isset($flags['file'])) {
                $path = realpath($flags['file']);
                if (!$path || !is_file($path) || filesize($path) > MB_IN_BYTES) {
                    \WP_CLI::error('Informe um JSON local de até 1 MiB.');
                }
                $rows = json_decode((string) file_get_contents($path), true);
            }
            if (!is_array($rows) || !array_is_list($rows)) {
                \WP_CLI::error('Histórico inválido.');
            }
            $count = IndexNow::import($rows, isset($flags['apply']));
            \WP_CLI::success($count . (isset($flags['apply']) ? ' registros importados.' : ' registros disponíveis.'));
        }, ['synopsis'=>'[--file=<path>] [--apply]']);
        \WP_CLI::add_command('csgs-seo import-link-checks', [LinkCheckArchive::class, 'import'], ['synopsis' => '[--file=<path>] [--apply]']);
        \WP_CLI::add_command('csgs-seo import-rank-math', $metadataImport);
        \WP_CLI::add_command('csgs-seo import-rank-math-schema', $schemaImport);
        \WP_CLI::add_command('csgs-seo import-rank-math-redirects', $redirectImport);
        \WP_CLI::add_command('csgs-seo import-rank-math-settings', $settingsImport);
        \WP_CLI::add_command('csgs-seo audit-links', static function (array $args, array $flags) use ($linkAudit): void {
            if (!Modules::enabled('links')) \WP_CLI::error('Ative o módulo de links.');
            if (isset($flags['start']) && !$linkAudit->start()) {
                \WP_CLI::error('A auditoria precisa da extensão DOM e do armazenamento do WordPress disponível.');
            }
            if (!$linkAudit->ready()) {
                \WP_CLI::error('Inicie a auditoria no painel ou use --start.');
            }
            $batches = max(1, min(100, (int) ($flags['batches'] ?? 1)));
            for ($batch = 0; $batch < $batches && !$linkAudit->complete(); $batch++) {
                $linkAudit->run();
            }
            \WP_CLI::line(wp_json_encode(['complete' => $linkAudit->complete()]));
        }, ['synopsis' => '[--start] [--batches=<count>]']);
    }

    if (!Settings::rankMathActive() && $settings->get()['enabled']) {
        if (Modules::enabled('schema')) ElementorBridge::register();
        LocalDirectory::register($locations,new SeoScore($settings,$metadata,$schema));
        if (Modules::enabled('analytics')) add_action('wp_head',[AnalyticsTag::class,'optOut'],0);
        if (Modules::enabled('analytics')) add_action('wp_footer',[AnalyticsTag::class,'render'],PHP_INT_MAX);
        (new PageCache())->register();
        $metadata->register();
        if (Modules::enabled('redirects')) $redirects->register();
        if (Modules::enabled('publication')) $publication->register();
        if (Modules::enabled('sitemap')) $sitemap->register();
        if (Modules::enabled('sitemap')) add_action('init', [$htmlSitemap, 'register'], 20);
        if (Modules::enabled('monitor')) $monitor404->registerFrontend();
        if (Modules::enabled('links')) (new AutoLinks())->register();
        if (Modules::enabled('schema')) add_action('wp', [$schema, 'prepare']);
    }
});
