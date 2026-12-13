<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;


/** Third-party page caches may subscribe to these two notifications. */
final class CacheEvents
{
    public static function marcar_renovar_tudo(string $reason): void
    {
        do_action('seo_maxxing/refresh_site', $reason);
    }

    public static function renovar_urls(array $urls): void
    {
        do_action('seo_maxxing/refresh_urls', $urls);
    }
}

final class PageCache
{
    public const EXTRA = 'csgs_seo_schema_cache_extra';
    private const REFRESH = [\Csgs\Seo\CacheEvents::class, 'marcar_renovar_tudo'];
    private const REFRESH_URLS = [\Csgs\Seo\CacheEvents::class, 'renovar_urls'];
    private bool $schemaQueued = false;
    private array $changedUrls = [];

    public function register(): void
    {
        if (!has_action('seo_maxxing/refresh_site') && !has_action('seo_maxxing/refresh_urls')) {
            return;
        }
        add_action('add_option_' . Schema::OPTION, function (string $_option, mixed $value): void {
            $this->afterEntitySave(null, $value);
        }, 10, 2);
        add_action('update_option_' . Schema::OPTION, [$this, 'afterEntitySave'], 10, 2);
        add_action('delete_option_' . Schema::OPTION, [$this, 'requestRefresh'], 10, 0);
        $options = [PublicationPolicy::OPTION, Settings::OPTION, Settings::TITLES, Sitemap::OPTION, AutoLinks::OPTION, AnalyticsTag::OPTION, VideoCatalog::OPTION];
        foreach (['add_option_', 'update_option_', 'delete_option_'] as $hook) {
            foreach ($options as $option) {
                add_action($hook . $option, static fn () => (self::REFRESH)('csgs-seo: configurações de publicação'), 10, 0);
            }
        }
        add_action('csgs_seo_redirects_changed', static fn () => (self::REFRESH)('csgs-seo: redirecionamentos'));
        add_action('post_updated', [$this, 'afterAutolinkDestinationChange'], 10, 3);
        add_action('deleted_post', [$this, 'refreshAutolinkDestination']);
        add_action('csgs_seo_schema_models_changed', fn () => $this->queueSchemaRefresh('csgs-seo: modelos de dados estruturados'));
        add_action('csgs_seo_locations_changed', fn () => $this->queueSchemaRefresh('csgs-seo: unidades de SEO local'));
        if (is_callable(self::REFRESH_URLS)) {
            add_action(self::EXTRA, [$this, 'refreshExcluded']);
            foreach (['post', 'term', 'user'] as $kind) {
                foreach (['added', 'updated', 'deleted'] as $change) {
                    add_action("{$change}_{$kind}_meta", function ($ids, int $id, string $key) use ($kind): void {
                        if ($id > 0 && ($key === Settings::META || ($kind === 'post' && (in_array($key, [PageSchema::META, AutoLinks::DISABLED,
                            VideoCatalog::META,VideoCatalog::INFO],true) || in_array($key,VideoCatalog::options()['fields'],true))))) {
                            $this->queueMetadataRefresh($kind, $id);
                        }
                    }, 10, 3);
                }
            }
        }
    }

    private function queueMetadataRefresh(string $kind, int $id): void
    {
        $url = match ($kind) {
            'post' => get_post_status($id) === 'publish' ? get_permalink($id) : false,
            'term' => get_term_link($id),
            'user' => get_author_posts_url($id),
        };
        if (!is_string($url) || $url === '') {
            return;
        }
        if (!$this->changedUrls) {
            add_action('shutdown', fn () => (self::REFRESH_URLS)(array_keys($this->changedUrls)));
        }
        $this->changedUrls[$url] = true;
    }

    private function queueSchemaRefresh(string $reason): void
    {
        if (!$this->schemaQueued) {
            $this->schemaQueued = true;
            $this->scheduleExcluded();
            add_action('shutdown', static fn () => (self::REFRESH)($reason));
        }
    }

    public function afterEntitySave(mixed $previous, mixed $current): void
    {
        if ($this->publishedSettings($previous) !== $this->publishedSettings($current)) {
            $this->requestRefresh();
        }
    }

    public function afterAutolinkDestinationChange(int $id, WP_Post $current, WP_Post $previous): void
    {
        foreach (['post_name', 'post_status', 'post_password', 'post_parent', 'post_date', 'post_type', 'post_author'] as $field) {
            if ($current->$field !== $previous->$field) {
                $this->refreshAutolinkDestination($id);
                return;
            }
        }
    }

    public function refreshAutolinkDestination(int $id): void
    {
        $options = AutoLinks::options();
        if (($options['enabled'] && in_array($id, array_column($options['maps'], 'id'), true))
            || MapCatalog::hasDynamicTarget($id)) {
            (self::REFRESH)('csgs-seo: destino de link automático');
            $this->scheduleExcluded();
        }
    }

    public function requestRefresh(): void
    {
        (self::REFRESH)('csgs-seo: entidade SEO local');
        $this->scheduleExcluded();
    }

    private function scheduleExcluded(): void
    {
        if (is_callable(self::REFRESH_URLS) && !wp_next_scheduled(self::EXTRA)) {
            wp_schedule_single_event(time() + 5, self::EXTRA);
        }
    }

    /** Include public noindex pages skipped by the sitemap warmer. */
    public function refreshExcluded(int|string $after = 0): void
    {
        global $wpdb;
        $types = Settings::types();
        $slots = implode(',', array_fill(0, count($types), '%s'));
        $ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM %i WHERE ID > %d AND post_status='publish'
            AND post_password='' AND post_type IN ($slots) ORDER BY ID LIMIT 50", [$wpdb->posts, $after, ...$types]));
        $settings = new Settings();
        $site = $settings->get();
        $titles = $settings->titles();
        $reading = $settings->readingPages();
        $urls = [];
        _prime_post_caches($ids, false, true);
        foreach ($ids as $id) {
            $post = get_post($id);
            if ($post && ($settings->postFields($post,$site,$titles,$reading)['index'] ?? '') === 'noindex') {
                $urls[] = get_permalink($post);
            }
        }
        if ($urls) {
            (self::REFRESH_URLS)($urls);
        }
        if (count($ids) === 50) {
            wp_schedule_single_event(time() + 10, self::EXTRA, [(int) end($ids)]);
        }
    }

    private function publishedSettings(mixed $value): array
    {
        if (!is_array($value) || empty($value['enabled'])) {
            return [];
        }
        unset($value['local_modified']);
        ksort($value);
        return $value;
    }
}
