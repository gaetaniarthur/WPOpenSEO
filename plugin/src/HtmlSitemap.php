<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;
use WP_Query;
use WP_Term;
use WP_User;

final class HtmlSitemap
{
    public const OPTION = 'csgs_seo_html_sitemap';
    public const PAGE = 'csgs-seo-html-sitemap';
    public const SHORTCODE = 'csgs_seo_html_sitemap';
    public const SORTS = ['published' => 'Data de publicação', 'modified' => 'Data de modificação',
        'alphabetical' => 'Ordem alfabética', 'post_id' => 'ID do post'];
    private const REVISION = 'csgs_seo_html_sitemap_revision';

    public function __construct(
        private readonly Settings $settings,
        private readonly Metadata $metadata,
        private readonly Sitemap $sitemap,
    ) {
    }

    public function postTypes(): array
    {
        $types = array_filter(get_post_types(['public' => true], 'objects'), 'is_post_type_viewable');
        if (!get_option('wp_attachment_pages_enabled')) {
            unset($types['attachment']);
        }
        return $types;
    }

    public function taxonomies(): array
    {
        $taxonomies = array_filter(get_taxonomies(['public' => true], 'objects'), 'is_taxonomy_viewable');
        unset($taxonomies['wp_pattern_category']);
        return $taxonomies;
    }

    public function options(): array
    {
        $stored = get_option(self::OPTION, []);
        $defaults = [
            'enabled' => false, 'display' => 'shortcode', 'page' => 0, 'sort' => 'published',
            'dates' => true, 'titles' => 'titles', 'types' => array_keys($this->postTypes()),
            'taxonomies' => ['category'], 'empty_terms' => [], 'authors' => true, 'empty_authors' => false,
            'exclude_roles' => array_values(array_diff(array_keys(wp_roles()->roles), ['administrator', 'editor', 'author'])),
            'exclude_users' => [],
        ];
        return is_array($stored) ? array_replace($defaults, $stored) : $defaults;
    }

    public function sanitize(mixed $input): array
    {
        $input = is_array($input) ? $input : [];
        $result = [];
        foreach (['enabled', 'dates', 'authors', 'empty_authors'] as $key) {
            $result[$key] = in_array($input[$key] ?? false, ['1', true], true);
        }
        $result['display'] = ($input['display'] ?? '') === 'page' ? 'page' : 'shortcode';
        $pageId = filter_var($input['page'] ?? null, FILTER_VALIDATE_INT);
        $page = $pageId > 0 ? get_post($pageId) : null;
        $result['page'] = $page instanceof WP_Post && $page->post_type === 'page' && $page->post_status === 'publish'
            && $page->post_password === '' ? $page->ID : 0;
        $result['titles'] = ($input['titles'] ?? '') === 'seo_titles' ? 'seo_titles' : 'titles';
        $sort = $input['sort'] ?? '';
        $result['sort'] = is_string($sort) && isset(self::SORTS[$sort]) && !($result['titles'] === 'seo_titles' && $sort === 'alphabetical')
            ? $sort : 'published';
        $taxonomies = array_keys($this->taxonomies());
        foreach (['types' => array_keys($this->postTypes()), 'taxonomies' => $taxonomies,
            'empty_terms' => $taxonomies, 'exclude_roles' => array_keys(wp_roles()->roles)] as $key => $available) {
            $selected = is_array($input[$key] ?? null) ? array_filter($input[$key], 'is_string') : [];
            $result[$key] = array_values(array_intersect($available, $selected));
        }
        $users = $input['exclude_users'] ?? '';
        $result['exclude_users'] = is_string($users) ? array_values(array_filter(wp_parse_id_list($users))) : [];
        return $result;
    }

    public function register(): void
    {
        $options = get_option(self::OPTION, []);
        if (empty($options['enabled'])) {
            return;
        }
        if (($options['display'] ?? 'shortcode') === 'page') {
            add_filter('the_content', [$this, 'appendToPage']);
            return;
        }
        foreach ([self::SHORTCODE, 'rank_math_html_sitemap', 'aioseo_html_sitemap'] as $tag) {
            if (!shortcode_exists($tag)) {
                add_shortcode($tag, [$this, 'render']);
            }
        }
    }

    public function registerInvalidation(): void
    {
        foreach (['add_option_', 'update_option_', 'delete_option_'] as $hook) {
            add_action($hook . self::OPTION, [$this, 'invalidate'], 10, 0);
        }
        if (empty(get_option(self::OPTION, [])['enabled'])) {
            return;
        }
        foreach (['profile_update', 'user_register', 'deleted_user', 'add_user_role', 'remove_user_role', 'set_user_role'] as $hook) {
            add_action($hook, [$this, 'invalidate'], 10, 0);
        }
        add_action('clean_post_cache', function (int $id, WP_Post $post): void {
            if (!in_array($post->post_type, [...Settings::TYPES, 'attachment'], true) && is_post_type_viewable($post->post_type)) {
                $this->invalidate();
            }
        }, 10, 2);
        add_action('clean_term_cache', function (array $ids, string $taxonomy): void {
            if ($taxonomy !== 'category' && $taxonomy !== '') {
                $this->invalidate();
            }
        }, 10, 2);
        add_action('set_object_terms', function (int $id, mixed $terms, array $termIds, string $taxonomy): void {
            if ($taxonomy !== 'category') {
                $this->invalidate();
            }
        }, 10, 4);
        foreach (['post', 'term', 'user'] as $type) {
            foreach (['added', 'updated', 'deleted'] as $operation) {
                add_action("{$operation}_{$type}_meta", function (mixed $id, int $objectId, string $key): void {
                    if (in_array($key, ['rank_math_title', 'rank_math_robots'], true)) {
                        $this->invalidate();
                    }
                }, 10, 3);
            }
        }
    }

    public function invalidate(): void
    {
        update_option(self::REVISION, wp_generate_uuid4(), true);
    }

    public function appendToPage(string $content): string
    {
        if (is_page() && is_main_query() && in_the_loop() && get_the_ID() === (int) $this->options()['page']
            && !post_password_required()) {
            return $content . $this->render();
        }
        return $content;
    }

    public function render(): string
    {
        if (!get_option('blog_public')) {
            return '';
        }
        $options = $this->options();
        $dateFormat = (string) get_option('date_format', 'F j, Y');
        $key = 'csgs_html_map_' . md5(home_url('/') . '|' . get_locale());
        $signature = hash('sha256', serialize([
            $options, $this->sitemap->revision(), get_option(self::REVISION), $dateFormat,
            get_option('blogname'), get_option('blogdescription'), get_option('tag_base'),
        ]));
        $cached = get_transient($key);
        if (is_array($cached) && ($cached['signature'] ?? '') === $signature) {
            return $cached['html'];
        }

        $titles = $this->settings->titles();
        $shared = $this->sitemap->options();
        $content = '';
        foreach ($this->postTypes() as $name => $type) {
            if (in_array($name, $options['types'], true)) {
                $content .= $this->section('post-' . $name, $type->labels->name,
                    $this->posts($name, $options, $shared['excluded_posts'], $titles), $dateFormat);
            }
        }
        foreach ($this->taxonomies() as $name => $taxonomy) {
            if (in_array($name, $options['taxonomies'], true)) {
                $content .= $this->section('term-' . $name, $taxonomy->labels->name,
                    $this->terms($name, $options, $shared['excluded_terms'], $titles), $dateFormat);
            }
        }
        if ($options['authors'] && !$titles['disable_author'] && ($titles['contexts']['author']['index'] ?? '') !== 'noindex') {
            $content .= $this->section('authors', 'Autores', $this->authors($options, $titles), $dateFormat);
        }
        $html = $content === '' ? '' : '<nav class="csgs-seo-html-sitemap" aria-label="Mapa do site">' . $content . '</nav>';
        set_transient($key, ['signature' => $signature, 'html' => $html], 15 * MINUTE_IN_SECONDS);
        return $html;
    }

    private function posts(string $type, array $options, array $excluded, array $titles): array
    {
        $order = match ($options['sort']) {
            'alphabetical' => ['title' => 'ASC', 'ID' => 'DESC'],
            'modified' => ['modified' => 'DESC', 'ID' => 'DESC'],
            'post_id' => ['ID' => 'DESC'],
            default => ['date' => 'DESC', 'ID' => 'DESC'],
        };
        $site = $this->settings->get();
        $reading = $this->settings->readingPages();
        $hierarchical = is_post_type_hierarchical($type);
        $nodes = [];
        $page = 1;
        do {
            $query = new WP_Query([
                'post_type' => $type, 'post_status' => 'publish', 'has_password' => false, 'post__not_in' => $excluded,
                'orderby' => $order, 'posts_per_page' => 200, 'paged' => $page++, 'no_found_rows' => true,
                'ignore_sticky_posts' => true,
            ]);
            foreach ($query->posts as $post) {
                $custom = $this->settings->post($post->ID);
                $fields = $this->settings->postFields($post, $site, $titles, $reading, $custom);
                if (!isset($custom['index']) && $this->legacyNoindex('post', $post->ID)) {
                    continue;
                }
                $url = Sitemap::indexablePostUrl($post, $fields);
                if ($url === null) {
                    continue;
                }
                $name = $post->post_title;
                if ($options['titles'] === 'seo_titles') {
                    $legacy = get_post_meta($post->ID, 'rank_math_title', true);
                    if (empty($custom['title']) && is_string($legacy) && $legacy !== '') {
                        $fields['title'] = $legacy;
                    }
                    $name = $this->metadata->postTitle($post, $fields, $titles) ?: $name;
                }
                $nodes[$post->ID] = ['url' => $url, 'title' => $name, 'parent' => $hierarchical ? $post->post_parent : 0,
                    'date' => $options['dates'] ? $post->post_date : ''];
            }
        } while ($query->post_count === 200);
        return $this->groupByParent($nodes);
    }

    private function terms(string $taxonomy, array $options, array $excluded, array $titles): array
    {
        if (($titles['contexts'][$taxonomy]['index'] ?? '') === 'noindex') {
            return [];
        }
        $query = ['taxonomy' => $taxonomy, 'hide_empty' => false, 'exclude' => $excluded, 'orderby' => 'name'];
        $terms = get_terms($query);
        if (is_wp_error($terms)) {
            return [];
        }
        $hierarchical = is_taxonomy_hierarchical($taxonomy);
        $roots = in_array($taxonomy, $options['empty_terms'], true) ? null : get_terms(
            array_replace($query, ['hide_empty' => true]),
        );
        if (is_wp_error($roots)) {
            return [];
        }
        $nodes = [];
        foreach ($terms as $term) {
            if ($this->legacyNoindex('term', $term->term_id) || is_wp_error($url = get_term_link($term))) {
                continue;
            }
            $nodes[$term->term_id] = ['url' => $url, 'title' => $this->archiveName($term, $taxonomy, $options, $titles),
                'parent' => $hierarchical ? $term->parent : 0, 'date' => ''];
        }
        $groups = $this->groupByParent($nodes);
        if ($roots !== null) {
            $groups[0] = array_intersect_key($groups[0], array_fill_keys(wp_list_pluck($roots, 'term_id'), true));
        }
        if ($options['sort'] !== 'alphabetical') {
            foreach ($groups as $parent => &$children) {
                if ($parent !== 0) {
                    krsort($children, SORT_NUMERIC);
                }
            }
            unset($children);
        }
        return $groups;
    }

    private function authors(array $options, array $titles): array
    {
        [$by, $order] = match ($options['sort']) {
            'alphabetical' => ['display_name', 'ASC'],
            'post_id' => ['ID', 'DESC'],
            default => ['user_registered', 'DESC'],
        };
        $types = array_diff(array_keys($this->postTypes()), ['attachment']);
        $nodes = [];
        $users = get_users(['orderby' => [$by => $order, 'ID' => 'DESC'], 'order' => $order,
            'exclude' => $options['exclude_users'], 'role__not_in' => $options['exclude_roles'],
            'has_published_posts' => $options['empty_authors'] ? false : $types]);
        foreach ($users as $author) {
            if (!$this->legacyNoindex('user', $author->ID)) {
                $nodes[$author->ID] = ['url' => get_author_posts_url($author->ID, $author->user_nicename),
                    'title' => $this->archiveName($author, 'author', $options, $titles), 'date' => ''];
            }
        }
        return [0 => $nodes];
    }

    private function archiveName(WP_Term|WP_User $object, string $context, array $options, array $titles): string
    {
        $fallback = $object instanceof WP_User ? $object->display_name : $object->name;
        if ($options['titles'] !== 'seo_titles') {
            return $fallback;
        }
        $custom = $object instanceof WP_User
            ? get_user_meta($object->ID, 'rank_math_title', true)
            : get_term_meta($object->term_id, 'rank_math_title', true);
        $template = is_string($custom) && $custom !== '' ? $custom : ($titles['contexts'][$context]['title'] ?? '');
        return $this->metadata->archiveTitle($object, $context, $template, $titles) ?: $fallback;
    }

    private function legacyNoindex(string $type, int $id): bool
    {
        $robots = get_metadata($type, $id, 'rank_math_robots', true);
        return is_array($robots) && in_array('noindex', $robots, true) && !in_array('index', $robots, true);
    }

    private function groupByParent(array $nodes): array
    {
        $groups = [0 => []];
        foreach ($nodes as $id => $node) {
            $parent = $node['parent'];
            $groups[$parent !== $id && isset($nodes[$parent]) ? $parent : 0][$id] = $node;
        }
        return $groups;
    }

    private function section(string $group, string $title, array $nodes, string $dateFormat): string
    {
        if (!$nodes || empty($nodes[0])) {
            return '';
        }
        return '<section data-sitemap-group="' . esc_attr($group) . '"><h2>' . esc_html($title) . '</h2>'
            . $this->list($nodes, 0, $dateFormat) . '</section>';
    }

    private function list(array &$nodes, int $parent, string $dateFormat): string
    {
        $html = '<ul>';
        foreach ($nodes[$parent] as $id => $node) {
            $html .= '<li><a href="' . esc_url($node['url']) . '">' . esc_html($node['title']) . '</a>';
            if ($node['date'] !== '') {
                $html .= ' <time datetime="' . esc_attr(substr($node['date'], 0, 10)) . '">('
                    . esc_html(mysql2date($dateFormat, $node['date'])) . ')</time>';
            }
            if (!empty($nodes[$id])) {
                $html .= $this->list($nodes, $id, $dateFormat);
            }
            $html .= '</li>';
        }
        return $html . '</ul>';
    }
}
