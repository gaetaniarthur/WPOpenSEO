<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_HTML_Tag_Processor;
use WP_Post;
use WP_Query;

final class Sitemap
{
    public const OPTION = 'csgs_seo_sitemap';
    public const PAGE = 'csgs-seo-sitemap';
    private const REVISION = 'csgs_seo_sitemap_revision';
    private const NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';
    private const IMAGE_NS = 'http://www.google.com/schemas/sitemap-image/1.1';
    public const PROVIDERS = ['post' => 'Posts', 'page' => 'Páginas', 'category' => 'Categorias'];

    /** Invalidation is per site, including when a CLI worker switches blogs. */
    private array $dirty = [];
    private array $deferredPosts = [];
    private array $changedPosts = [];

    public function __construct(
        private readonly Settings $settings,
        private readonly LocalSitemap $local,
        private readonly ?Schema $schema = null,
    ) {
    }

    public function options(): array
    {
        $stored = get_option(self::OPTION, []);
        $defaults = [
            'enabled' => true,
            'limit' => 200,
            'post' => true,
            'page' => true,
            'category' => true,
            'local' => false,
            'images' => true,
            'featured' => false,
            'image_fields' => [],
            'news_config'=>['enabled'=>false,'types'=>['post']],
            'stylesheet' => false,
            'excluded_posts' => [],
            'excluded_terms' => [],
            'excluded_authors' => [],
            'excluded_author_roles' => [],
        ];
        $defaults += array_fill_keys(array_keys(self::providers()), false);
        return is_array($stored) ? array_replace($defaults, $stored) : $defaults;
    }

    public static function providers(): array
    {
        $providers = self::PROVIDERS + ['author' => 'Autores'];
        foreach (array_diff(Settings::types(), ['post', 'page']) as $type) {
            $providers['type-' . $type] = get_post_type_object($type)->labels->name;
        }
        foreach (get_taxonomies(['public' => true], 'objects') as $taxonomy) {
            if ($taxonomy->name !== 'category' && is_taxonomy_viewable($taxonomy)) {
                $providers['tax-' . $taxonomy->name] = $taxonomy->labels->name;
            }
        }
        return $providers;
    }

    public function sanitize(mixed $input): array
    {
        $input = is_array($input) ? $input : [];
        $result = [];
        foreach (['enabled', 'local', 'images', 'featured', 'stylesheet', ...array_keys(self::providers())] as $key) {
            $result[$key] = in_array($input[$key] ?? null, ['1', true], true);
        }
        $result['news_config']=NewsSitemap::options((array)($input['news_config']??[]));
        $result['image_fields']=[];
        foreach (Settings::types() as $type) {
            if ($fields=ImageSources::fields($input['image_fields'][$type]??[])) $result['image_fields'][$type]=$fields;
        }
        $limit = filter_var($input['limit'] ?? null, FILTER_VALIDATE_INT);
        $result['limit'] = $limit === false ? 200 : max(1, min(1000, $limit));
        foreach (['excluded_posts', 'excluded_terms', 'excluded_authors'] as $key) {
            $value = $input[$key] ?? '';
            $ids = is_string($value) ? preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY) : $value;
            $ids = is_array($ids) ? filter_var_array($ids, FILTER_VALIDATE_INT) : [];
            $ids = array_filter($ids, static fn ($id) => is_int($id) && $id > 0);
            $result[$key] = array_values(array_unique($ids));
        }
        $roles = is_array($input['excluded_author_roles'] ?? null) ? array_filter($input['excluded_author_roles'], 'is_string') : [];
        $result['excluded_author_roles'] = array_values(array_intersect(array_keys(wp_roles()->roles), $roles));
        return $result;
    }

    public function registerInvalidation(): void
    {
        // A reader can see the first revision before the writer commits. Rotate
        // again at the transaction boundary, before preload, or at request end.
        add_action('csgs_seo/sitemap/after_batch', fn () => $this->finishBatch(true), 10, 0);
        add_action('shutdown', function (): void {
            foreach (array_keys($this->dirty) as $blog) {
                $switch = $blog !== get_current_blog_id();
                if ($switch) {
                    switch_to_blog($blog);
                }
                try {
                    $this->finishBatch(false);
                } finally {
                    if ($switch) {
                        restore_current_blog();
                    }
                }
            }
        }, PHP_INT_MAX);
        // Bulk imports may temporarily disable clean_post_cache(). The action
        // still fires on writes, so the object and query caches can be renewed.
        foreach (['save_post', 'deleted_post'] as $hook) {
            add_action($hook, function (int $id, WP_Post $post): void {
                if (!in_array($post->post_type, [...Settings::types(), 'attachment', Schema::MODEL], true)) {
                    return;
                }
                $blog = get_current_blog_id();
                $this->changedPosts[$blog][$id] = $post->post_type;
                if (!empty($GLOBALS['_wp_suspend_cache_invalidation'])) {
                    $this->deferredPosts[$blog][$id] = $post->post_type;
                    $this->invalidate();
                }
            }, 10, 2);
        }
        add_action('clean_post_cache', function (int $id, WP_Post $post): void {
            if (in_array($post->post_type,['attachment',Schema::MODEL],true) || in_array($post->post_type, Settings::types(), true)) {
                $this->changedPosts[get_current_blog_id()][$id] = $post->post_type;
                $this->invalidate();
            }
        }, 10, 2);
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
            add_action($hook, function ($metaId, int $postId, string $key): void {
                if (in_array($key, [Settings::META, '_thumbnail_id','_wp_attached_file','_wp_attachment_metadata',
                    '_wp_attachment_image_alt',ImageSources::POLICY,ImageSources::LEGACY,VideoCatalog::META,VideoCatalog::INFO,PageSchema::META,
                    Schema::META,LegacySchema::META,'_elementor_data'], true) || in_array($key,VideoCatalog::options()['fields'],true)
                    || in_array($key,(array)($this->options()['image_fields'][get_post_type($postId)]??[]),true)
                    || in_array($key,['_elementor_edit_mode','_product_image_gallery'],true)) {
                    $this->changedPosts[get_current_blog_id()][$postId] ??= '';
                    $this->invalidate();
                }
            }, 10, 3);
        }
        add_action('clean_term_cache', function (array $ids, string $taxonomy): void {
            if ($taxonomy === '' || is_taxonomy_viewable($taxonomy)) {
                $this->invalidate();
            }
        }, 10, 2);
        add_action('set_object_terms', function ($id, $terms, $ttIds, string $taxonomy): void {
            if (is_taxonomy_viewable($taxonomy)) {
                $this->invalidate();
            }
        }, 10, 4);
        add_action('deleted_term_relationships', function ($id, $terms, string $taxonomy): void {
            if (is_taxonomy_viewable($taxonomy)) {
                $this->invalidate();
            }
        }, 10, 3);
        foreach (['added_term_meta', 'updated_term_meta', 'deleted_term_meta', 'added_user_meta', 'updated_user_meta', 'deleted_user_meta'] as $hook) {
            add_action($hook, function ($metaId, int $id, string $key): void {
                if ($key === Settings::META) {
                    $this->invalidate();
                }
            }, 10, 3);
        }
        foreach (['profile_update', 'user_register', 'deleted_user', 'add_user_role', 'remove_user_role', 'set_user_role'] as $hook) {
            add_action($hook, fn () => $this->invalidate(), 10, 0);
        }
        $options = [self::OPTION, Settings::OPTION, Settings::TITLES, PublicationPolicy::OPTION, VideoCatalog::OPTION,Schema::OPTION,
            LocalLocations::OPTION,'upload_path','upload_url_path','uploads_use_yearmonth_folders',
            'show_on_front', 'page_on_front', 'page_for_posts', 'permalink_structure', 'category_base', 'tag_base', 'home', 'siteurl', 'blog_public'];
        foreach (['updated_option', 'added_option', 'deleted_option'] as $hook) {
            add_action($hook, function (string $option) use ($options): void {
                if (in_array($option, $options, true)) {
                    $this->invalidate();
                }
            });
        }
    }

    public function register(): void
    {
        if (!$this->options()['enabled']) {
            return;
        }
        add_filter('wp_sitemaps_enabled', '__return_false');
        add_filter('robots_txt', static function (string $output, bool $public): string {
            $line = 'Sitemap: ' . home_url('/sitemap_index.xml');
            foreach (preg_split('/\R/', $output) ?: [] as $existing) {
                if (strcasecmp(trim($existing), $line) === 0) {
                    return $output;
                }
            }
            return $public ? rtrim($output) . "\n\n" . $line . "\n" : $output;
        }, 10, 2);
        add_action('template_redirect', [$this, 'respond'], 0);
    }

    public function respond(): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            return;
        }
        $path = Redirects::requestPath($_SERVER['REQUEST_URI'] ?? '');
        if ($path === 'sitemap.xsl') {
            if (!get_option('blog_public') || !$this->options()['stylesheet']) {
                $this->notFound();
            }
            status_header(200);
            nocache_headers();
            header('Content-Type: application/xml; charset=UTF-8');
            header('X-Robots-Tag: noindex');
            if ($method === 'GET') {
                readfile(dirname(__DIR__) . '/assets/sitemap.xsl');
            }
            exit;
        }
        $localRoute = in_array($path, [LocalSitemap::SITEMAP, LocalSitemap::KML], true);
        if (!$localRoute && ($path === null || !preg_match('/^(?:sitemap_index|wp-sitemap|([a-z0-9_-]+)-sitemap([1-9][0-9]{0,5})?)\.xml$/D', $path, $route))) {
            return;
        }
        if (!get_option('blog_public')) {
            $this->notFound();
        }
        if ($path === 'wp-sitemap.xml') {
            nocache_headers();
            wp_safe_redirect(home_url('/sitemap_index.xml'), 301, 'SEO Maxxing');
            exit;
        }

        $options = $this->options();
        if (!Modules::enabled('schema')) $options['local']=false;
        if ($localRoute) {
            $location = $options['local'] ? $this->local->document() : [];
            if (!$location) {
                $this->notFound();
            }
            if ($path === LocalSitemap::KML) {
                $this->local->kml($location['places'], $method);
            }
            $this->xml('urlset', 'url', [
                ['loc' => home_url('/' . LocalSitemap::KML), 'lastmod' => $location['lastmod']],
                ...$location['pages'],
            ], $method);
        }
        $provider = $route[1] ?? '';
        $providers = self::providers();
        if (Modules::enabled('news') && !empty($options['news_config']['enabled'])) {
            $providers['news']='Notícias';
            $options['news']=true;
        }
        $video = VideoCatalog::options();
        if ($video['enabled'] && $video['map'] && (!$video['hide'] || current_user_can('seo_maxxing_sitemap')
            || preg_match('/bot|crawl|slurp|spider|mediapartners/i',$_SERVER['HTTP_USER_AGENT'] ?? ''))) {
            $providers['video'] = 'Vídeos';
            $options['video'] = true;
        }
        $parts = [];
        if ($provider === '') {
            foreach ($providers as $type => $label) {
                if ($options[$type]) {
                    $entries = $this->entries($type, $options);
                    $count = count($entries);
                    for ($page = 1; $page <= ceil($count / $options['limit']); $page++) {
                        $suffix = $page > 1 ? (string) $page : '';
                        $part = ['loc' => home_url("/$type-sitemap$suffix.xml")];
                        $slice = array_slice($entries, ($page - 1) * $options['limit'], $options['limit']);
                        // All dated editorial providers use UTC W3C timestamps.
                        $dates = array_filter(array_column($slice, 'lastmod'));
                        if ($dates) {
                            $part['lastmod'] = max($dates);
                        }
                        $parts[] = $part;
                    }
                }
            }
            if ($options['local'] && ($location = $this->local->document())) {
                $parts[] = ['loc' => home_url('/' . LocalSitemap::SITEMAP), 'lastmod' => $location['lastmod']];
            }
            $this->xml('sitemapindex', 'sitemap', $parts, $method);
        }
        if (!isset($providers[$provider]) || empty($options[$provider])) {
            $this->notFound();
        }
        $page = (int) ($route[2] ?? 1);
        $parts = array_slice($this->entries($provider, $options), ($page - 1) * $options['limit'], $options['limit']);
        if ($parts === []) {
            $this->notFound();
        }
        $this->xml('urlset', 'url', $parts, $method);
    }

    private function entries(string $type, array $options): array
    {
        if ($type==='news') return NewsSitemap::entries($this->settings,$options);
        $key = $this->cacheKey($type, $this->revision());
        $entries = get_transient($key);
        if (is_array($entries)) {
            return $entries;
        }

        $entries = match (true) {
            $type === 'video' => $this->videos($options),
            $type === 'category' => $this->terms('category', $options),
            str_starts_with($type, 'tax-') => $this->terms(substr($type, 4), $options),
            $type === 'author' => $this->authors($options),
            str_starts_with($type, 'type-') => $this->posts(substr($type, 5), $options),
            default => $this->posts($type, $options),
        };
        set_transient($key, $entries, 15 * MINUTE_IN_SECONDS);
        return $entries;
    }

    private function cacheKey(string $type, string $revision): string
    {
        // Older entries can contain the static page date for the posts listing.
        return "csgs_seo_map_v4_{$type}_{$revision}";
    }

    private function invalidate(): void
    {
        ImageSources::reset();
        $this->dirty[get_current_blog_id()] = true;
        $this->rotate();
    }

    private function finishBatch(bool $explicit): void
    {
        $blog = get_current_blog_id();
        if (!$explicit && empty($this->dirty[$blog])) {
            return;
        }
        $deferred = $this->deferredPosts[$blog] ?? [];
        // Redis is outside the SQL transaction. Even with normal WP hooks a
        // request can have cached a WP_Post which the writer then rolled back.
        if ($explicit) {
            $deferred += $this->changedPosts[$blog] ?? [];
        }
        unset($this->deferredPosts[$blog], $this->changedPosts[$blog], $this->dirty[$blog]);
        if ($deferred) {
            foreach ($deferred as $id => $type) {
                wp_cache_delete($id, 'posts');
                wp_cache_delete($id, 'post_meta');
                foreach (get_object_taxonomies($type) as $taxonomy) {
                    wp_cache_delete($id, $taxonomy . '_relationships');
                }
            }
            wp_cache_set_posts_last_changed();
            wp_cache_set_terms_last_changed();
        }
        $this->rotate();
    }

    private function rotate(): void
    {
        $previous = $this->revision();
        update_option(self::REVISION, wp_generate_uuid4(), false);
        foreach ([...array_keys(self::providers()),'video'] as $type) {
            delete_transient($this->cacheKey($type, $previous));
        }
    }

    public function revision(): string
    {
        return (string) get_option(self::REVISION, 'initial');
    }

    private function terms(string $taxonomy, array $options): array
    {
        global $wpdb;
        $titles = $this->settings->titles();
        $defaults = array_replace($titles['robots'] ?? [], $titles['contexts'][$taxonomy] ?? []);
        $terms = get_terms([
            'taxonomy' => $taxonomy, 'hide_empty' => true, 'exclude' => $options['excluded_terms'], 'orderby' => 'term_id',
        ]);
        $entries = [];
        if (is_wp_error($terms) || !$terms) {
            return [];
        }
        // Direct relationships only. A parent must not inherit its children's
        // dates. One aggregate for the taxonomy avoids a query for each term.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT tt.term_id, MAX(p.post_modified_gmt) AS modified
             FROM $wpdb->term_taxonomy tt
             JOIN $wpdb->term_relationships tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
             JOIN $wpdb->posts p ON p.ID = tr.object_id
             WHERE tt.taxonomy = %s AND p.post_status IN ('publish','inherit')
               AND p.post_password = '' AND p.post_modified_gmt > '0000-00-00 00:00:00'
             GROUP BY tt.term_id", $taxonomy
        ), ARRAY_A);
        $dates = array_column($rows, 'modified', 'term_id');
        $utc = new \DateTimeZone('UTC');
        foreach ($terms as $term) {
            $link = get_term_link($term);
            if (!is_wp_error($link) && $this->archiveEligible($link, array_replace($defaults, $this->settings->archive($term)))) {
                $entry = ['loc' => $link];
                if (isset($dates[$term->term_id])) {
                    $raw = $dates[$term->term_id];
                    $modified = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw, $utc);
                    if ($modified && $modified->format('Y-m-d H:i:s') === $raw) {
                        $entry['lastmod'] = $modified->format(DATE_W3C);
                    }
                }
                $entries[] = $entry;
            }
        }
        return $entries;
    }

    private function authors(array $options): array
    {
        $titles = $this->settings->titles();
        if ($titles['disable_author']) {
            return [];
        }
        global $wpdb;
        $authors=$wpdb->get_results("SELECT post_author, MAX(post_modified_gmt) AS modified FROM $wpdb->posts
            WHERE post_type='post' AND post_status='publish' AND post_password='' GROUP BY post_author",ARRAY_A);
        $dates=array_column($authors,'modified','post_author');
        $ids = array_diff(array_keys($dates), $options['excluded_authors']);
        if (!$ids) {
            return [];
        }
        $entries = [];
        foreach (get_users(['include' => $ids, 'role__not_in' => $options['excluded_author_roles'], 'orderby' => 'ID']) as $author) {
            $url = get_author_posts_url($author->ID);
            $fields = array_replace($titles['robots'] ?? [], $titles['contexts']['author'] ?? [], $this->settings->archive($author));
            if ($this->archiveEligible($url, $fields)) {
                $entry=['loc'=>$url];
                $raw=$dates[$author->ID]??'';
                $modified=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$raw,new \DateTimeZone('UTC'));
                if ($modified && $modified->format('Y-m-d H:i:s')===$raw) {
                    $entry['lastmod']=$modified->format(DATE_W3C);
                }
                $entries[]=$entry;
            }
        }
        return $entries;
    }

    private function archiveEligible(string $url, array $fields): bool
    {
        return ($fields['index'] ?? '') !== 'noindex' && (!isset($fields['canonical'])
            || untrailingslashit($fields['canonical']) === untrailingslashit($url));
    }

    private function posts(string $type, array $options): array
    {
        $site = $this->settings->get();
        $titles = $this->settings->titles();
        $readingPages = $this->settings->readingPages();
        $blogId = $readingPages['blog'] ?? 0;
        $excluded = $options['excluded_posts'];
        $entries = [];
        if ($blogId > 0 && $options['post'] && $type === 'page') {
            $excluded[] = $blogId;
        }
        if ($type === 'post' && $blogId > 0 && !in_array($blogId, $excluded, true)) {
            $blog = get_post($blogId);
            if ($blog instanceof WP_Post && $blog->post_status === 'publish' && $blog->post_password === '') {
                $entry = $this->postEntry($blog, $this->settings->postFields($blog, $site, $titles, $readingPages), $options, $blogId);
                if ($entry !== null) {
                    $entries[] = $entry;
                }
            }
        }
        $batch = 200;
        $page = 1;
        do {
            $query = new WP_Query([
                'post_type' => $type, 'post_status' => 'publish', 'has_password' => false,
                'post__not_in' => $excluded, 'orderby' => 'ID', 'order' => 'ASC',
                'posts_per_page' => $batch, 'paged' => $page++, 'no_found_rows' => true,
                'ignore_sticky_posts' => true, 'update_post_term_cache' => false,
            ]);
            foreach ($query->posts as $post) {
                $entry = $this->postEntry($post, $this->settings->postFields($post, $site, $titles, $readingPages), $options, $blogId);
                if ($entry !== null) {
                    $entries[] = $entry;
                }
            }
        } while ($query->post_count === $batch);
        return $entries;
    }

    private function videos(array $options): array
    {
        $types = array_intersect(VideoCatalog::options()['types'],Settings::types());
        if (!$types) {
            return [];
        }
        $site = $this->settings->get();
        $titles = $this->settings->titles();
        $reading = $this->settings->readingPages();
        $entries = [];
        $page = 1;
        do {
            $query = new WP_Query(['post_type'=>array_values($types),'post_status'=>'publish','has_password'=>false,
                'post__not_in'=>$options['excluded_posts'],'orderby'=>'ID','order'=>'ASC','posts_per_page'=>100,
                'paged'=>$page++,'no_found_rows'=>true,'ignore_sticky_posts'=>true]);
            foreach ($query->posts as $post) {
                $fields = $this->settings->postFields($post,$site,$titles,$reading);
                $loc = self::indexablePostUrl($post,$fields);
                if (!$loc || !str_starts_with($loc,home_url('/'))) {
                    continue;
                }
                $videos = [];
                $models = $this->schema?->videoNodes($post,$loc) ?? [];
                foreach (VideoCatalog::records($post,$models) as $item) {
                    if ($video = VideoCatalog::xmlFields($item,$loc)) {
                        $videos[] = $video;
                    }
                }
                if ($videos) {
                    $entries[] = ['loc'=>$loc,'lastmod'=>get_post_modified_time(DATE_W3C,true,$post),'videos'=>$videos];
                }
            }
        } while ($query->post_count===100);
        return $entries;
    }

    private function postEntry(WP_Post $post, array $fields, array $options, int $blogId): ?array
    {
        $url = self::indexablePostUrl($post, $fields);
        if ($url === null) {
            return null;
        }
        // The static page's timestamp does not track changes to the posts listing.
        $entry = ['loc' => $url];
        if ($post->ID !== $blogId) {
            $entry['lastmod'] = get_post_modified_time(DATE_W3C, true, $post);
        }
        return $entry + [
            'images' => $options['images'] ? ImageSources::collect($post,(bool)$options['featured'],(array)($options['image_fields'][$post->post_type]??[])) : [],
        ];
    }

    public static function indexablePostUrl(WP_Post $post, array $fields): ?string
    {
        $url = get_permalink($post);
        if (!$url || Commerce::hidden($post) || ($fields['index'] ?? '') === 'noindex'
            || (isset($fields['canonical']) && untrailingslashit($fields['canonical']) !== untrailingslashit($url))) {
            return null;
        }
        return $url;
    }

    private function notFound(): never
    {
        status_header(404);
        nocache_headers();
        exit;
    }

    private function xml(string $root, string $item, array $entries, string $method): never
    {
        status_header(200);
        nocache_headers();
        header('Content-Type: application/xml; charset=UTF-8');
        header('X-Robots-Tag: noindex');
        if ($method === 'HEAD') {
            exit;
        }
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        if ($this->options()['stylesheet']) {
            echo '<?xml-stylesheet type="text/xsl" href="' . esc_xml(home_url('/sitemap.xsl')) . '"?>' . "\n";
        }
        printf('<%s xmlns="%s" xmlns:image="%s"%s>', $root, self::NS, self::IMAGE_NS,
            isset($entries[0]['news'])?' xmlns:news="'.NewsSitemap::NS.'"':(isset($entries[0]['videos'])?' xmlns:video="http://www.google.com/schemas/sitemap-video/1.1"':''));
        foreach ($entries as $entry) {
            printf("\n<%s><loc>%s</loc>", $item, esc_xml($entry['loc']));
            if (!empty($entry['lastmod'])) {
                printf('<lastmod>%s</lastmod>', esc_xml($entry['lastmod']));
            }
            foreach ($entry['images'] ?? [] as $image) {
                printf('<image:image><image:loc>%s</image:loc></image:image>', esc_xml($image));
            }
            if (isset($entry['news'])) NewsSitemap::render($entry['news']);
            if (isset($entry['videos'])) {
                VideoCatalog::render($entry['videos']);
            }
            printf('</%s>', $item);
        }
        printf("\n</%s>\n", $root);
        exit;
    }
}
