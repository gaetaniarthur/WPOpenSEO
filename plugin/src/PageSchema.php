<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;

final class PageSchema
{
    public const META = '_csgs_seo_page_schema';
    public const PAGE_TYPES = ['CollectionPage' => 'Página de coleção', 'AboutPage' => 'Página sobre', 'ContactPage' => 'Página de contato'];

    private array $data = [];
    private ?string $documentBreadcrumb = null;
    private ?array $services = null;
    private string $homeLabel = '';
    private bool $servicesVisible = false;
    private bool $existingItemList = false;
    private ?WP_Post $post = null;

    public function __construct(private readonly Metadata $metadata, private readonly Settings $settings)
    {
    }

    public function register(): void
    {
        add_shortcode('csgs_seo_breadcrumb', [$this, 'renderBreadcrumb']);
        add_shortcode('csgs_seo_service_list', [$this, 'renderServices']);
        if (!Settings::rankMathActive()) {
            add_shortcode('rank_math_breadcrumb', [$this, 'renderBreadcrumb']);
        }
    }

    public function settings(int $id): array
    {
        $data = get_post_meta($id, self::META, true);
        return is_array($data) ? $data : [];
    }

    public function save(int $id, array $input, ?array $editorChanges = null): bool
    {
        $data = array_filter($editorChanges ?? array_intersect_key($this->settings($id), array_flip(['local_models', 'removed_models'])));
        $pageType = $input['page_type'] ?? '';
        if (is_string($pageType) && isset(self::PAGE_TYPES[$pageType])) {
            $data['page_type'] = $pageType;
        }
        foreach (['breadcrumb', 'separate_faq'] as $key) {
            $data[$key] = ($input[$key] ?? '') === '1';
        }
        foreach (['list_name', 'faq_name'] as $key) {
            $data[$key] = $this->text($input[$key] ?? '', 500);
        }
        $description = $input['list_description'] ?? '';
        $data['list_description'] = is_string($description)
            ? sanitize_textarea_field(wp_check_invalid_utf8(substr($description, 0, 5000), true)) : '';
        $data['image_url'] = Settings::url($input['image_url'] ?? '');
        foreach (['image_width', 'image_height'] as $key) {
            $data[$key] = self::dimension($input[$key] ?? null);
        }
        $data['models'] = $this->settings($id)['models'] ?? [];
        if (is_string($input['models'] ?? null) && strlen($input['models']) <= 2000) {
            $modelIds = preg_split('/[\s,]+/', $input['models'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $modelIds = array_slice(array_unique(array_filter(array_map('intval', array_filter($modelIds, 'ctype_digit')))), 0, 50);
            $data['models'] = $modelIds ? array_map('intval', get_posts([
                'post_type' => Schema::MODEL, 'post_status' => 'publish', 'post__in' => $modelIds,
                'fields' => 'ids', 'orderby' => 'post__in', 'numberposts' => count($modelIds),
                'update_post_meta_cache' => false, 'update_post_term_cache' => false,
            ])) : [];
        }
        $rawPrimary = $input['primary_model'] ?? $this->settings($id)['primary_model'] ?? 0;
        $localId = filter_var($rawPrimary, FILTER_VALIDATE_INT);
        $primary = LegacySchema::id($rawPrimary);
        if ($localId < 0 && isset($data['local_models'][$localId]) && $data['local_models'][$localId]['type'] !== 'FAQPage') {
            $data['primary_model'] = $localId;
        } elseif ($primary && get_post_type($primary) === Schema::MODEL && get_post_status($primary) === 'publish') {
            $data['primary_model'] = $primary;
        }
        $links = $input['services'] ?? '';
        $lines = is_string($links) ? (preg_split('/\R/', substr($links, 0, 20000)) ?: []) : [];
        $data['services'] = [];
        foreach (array_slice($lines, 0, 100) as $line) {
            [$rawId, $label] = array_pad(explode('|', $line, 2), 2, '');
            $rawId = trim($rawId);
            if (ctype_digit($rawId) && (int) $rawId > 0 && (int) $rawId !== $id) {
                $data['services'][(int) $rawId] ??= $this->text($label, 500);
            }
        }
        if (array_filter($data)) {
            update_post_meta($id, self::META, wp_slash($data));
        } else {
            delete_post_meta($id, self::META);
            $data = [];
        }
        return $this->settings($id) === $data;
    }

    public static function dimension(mixed $value): int
    {
        if (!is_int($value) && (!is_string($value) || !ctype_digit($value))) {
            return 0;
        }
        $size = (int) $value;
        return $size > 0 && $size <= 100000 ? $size : 0;
    }

    public function prepare(WP_Post $post, string $homeLabel): void
    {
        $this->post = $post;
        $this->data = $this->settings($post->ID);
        $this->homeLabel = $homeLabel;
        $this->documentBreadcrumb = null;
        if ($this->hasServices()) {
            add_filter('the_content', [$this, 'detectServices'], PHP_INT_MAX);
            add_filter('elementor/frontend/the_content', [$this, 'detectServices'], PHP_INT_MAX);
        }
    }

    public function detectServices(string $html): string
    {
        $current = get_post();
        if ($this->servicesVisible || !$current instanceof WP_Post || $current->ID !== $this->post?->ID
            || !str_contains($html, 'data-csgs-seo-services=')) {
            return $html;
        }
        $items = $this->serviceItems($this->post, $this->data);
        $this->servicesVisible = $items !== [] && str_contains($html, $this->marker($items));
        return $html;
    }

    public function renderBreadcrumb(mixed $attributes = [], ?string $content = null, string $tag = ''): string
    {
        $options = (new PublicationPolicy())->options();
        $items = $this->breadcrumbItems($options);
        if (!$items) {
            return '';
        }
        $hideTitle = !empty($options['breadcrumb_hide_title']) && is_singular();
        if ($hideTitle) {
            array_pop($items);
        } elseif (is_paged()) {
            $items[] = ['name' => sprintf('Página %d', get_query_var('paged'))];
        }
        if (!$items) {
            return '';
        }
        // Existing Elementor templates style the old shortcode by its nav and span classes.
        $legacy = $tag === 'rank_math_breadcrumb' && !empty($options['breadcrumb_enabled']);
        $separator = $options['breadcrumb_separator'] ?? ($legacy ? '-' : '');
        $prefix = $options['breadcrumb_prefix'] ?? '';
        $html = $legacy ? '<nav aria-label="breadcrumbs" class="rank-math-breadcrumb"><p>'
            : '<nav class="csgs-seo-breadcrumb" aria-label="Caminho de navegação">';
        $html .= $prefix !== '' ? '<span class="label">' . esc_html($prefix) . '</span> ' : '';
        $html .= $legacy ? '' : '<ol>';
        foreach ($items as $index => $item) {
            $last = $index === array_key_last($items);
            $link = !empty($item['@id']) && (!$last || $hideTitle);
            $name = esc_html($item['name']);
            $html .= $legacy ? '' : ($link ? '<li>' : '<li aria-current="page">');
            $html .= $link ? '<a href="' . esc_url($item['@id']) . '">' . $name . '</a>'
                : ($legacy ? '<span class="last">' . $name . '</span>' : $name);
            if (!$last && $separator !== '') {
                $html .= ($legacy ? '<span class="separator"> ' : ' <span aria-hidden="true"> ') . esc_html($separator) . ' </span>';
            }
            $html .= $legacy ? '' : '</li>';
        }
        return $html . ($legacy ? '</p></nav>' : '</ol></nav>');
    }

    public function renderServices(): string
    {
        $post = $this->current();
        if (!$post) {
            return '';
        }
        $items = $this->serviceItems($post, $this->data ?: $this->settings($post->ID));
        if (!$items) {
            return '';
        }
        $html = '<ol class="csgs-seo-service-list" ' . $this->marker($items) . '>';
        foreach ($items as $item) {
            $html .= '<li><a href="' . esc_url($item['url']) . '">' . esc_html($item['name']) . '</a></li>';
        }
        return $html . '</ol>';
    }

    public function separateFaq(): bool
    {
        return !empty($this->data['separate_faq']);
    }

    public function hasServices(): bool
    {
        return !empty($this->data['services']);
    }

    public function noteExistingItemList(mixed $id): void
    {
        if ($this->hasServices() && is_string($id) && ($url = get_permalink($this->post)) && $id === $url . '#lista-servicos') {
            $this->existingItemList = true;
        }
    }

    public function faqName(string $default): string
    {
        return ($this->data['faq_name'] ?? '') ?: $default;
    }

    public function graph(array &$page, string $entityId): array
    {
        if (!$this->post) {
            return [];
        }
        $url = $page['url'];
        if (isset($this->data['page_type']) && isset(self::PAGE_TYPES[$this->data['page_type']])) {
            $types = (array) $page['@type'];
            $types = array_values(array_diff($types, ['WebPage', $this->data['page_type']]));
            array_unshift($types, $this->data['page_type']);
            $page['@type'] = count($types) === 1 ? $types[0] : $types;
        }
        $locale = get_bloginfo('language');
        if (array_filter($this->data)) {
            $page['inLanguage'] = $locale;
            $page['name'] = $this->metadata->resolve($this->post)['title'] ?: $page['name'];
            foreach (['datePublished' => false, 'dateModified' => true] as $key => $modified) {
                $date = get_post_datetime($this->post, $modified ? 'modified' : 'date', 'local');
                if ($date) {
                    $page[$key] = $date->format(DATE_W3C);
                }
            }
        }
        $nodes = [];
        $image = $this->data['image_url'] ?? '';
        $properties = [];
        if ($image === '') {
            $site = $this->settings->get();
            $image = get_the_post_thumbnail_url($this->post, 'full') ?: SocialImage::fromContent($this->post, $site['elementor_social_images']);
            $properties = SocialImage::properties($image);
            if ($image === '' && $site['schema_social_image']) {
                $fields = $this->settings->post($this->post->ID);
                foreach ([$fields['social_image'] ?? '', $fields['twitter_image'] ?? '', $site['default_image']] as $fallback) {
                    if ($properties = SocialImage::properties($fallback)) {
                        $image = $fallback;
                        break;
                    }
                }
            }
        }
        if ($image) {
            if (!$properties && empty($this->data['image_width']) && empty($this->data['image_height'])) {
                $properties = SocialImage::properties($image);
            }
            $page['primaryImageOfPage'] = ['@id' => $image];
            $nodes[] = array_filter([
                '@type' => 'ImageObject', '@id' => $image, 'url' => $image, 'inLanguage' => $locale,
                'width' => isset($properties['width']) ? (int) $properties['width'] : ($this->data['image_width'] ?? 0),
                'height' => isset($properties['height']) ? (int) $properties['height'] : ($this->data['image_height'] ?? 0),
                'caption' => $properties['alt'] ?? '',
            ]);
        }
        if ($this->servicesVisible && !$this->existingItemList) {
            $items = $this->serviceItems($this->post, $this->data);
            $nodes[] = array_filter([
                '@type' => 'ItemList', '@id' => $url . '#lista-servicos',
                'name' => ($this->data['list_name'] ?? '') ?: $page['name'],
                'description' => $this->data['list_description'] ?? '',
                'isPartOf' => ['@id' => $page['@id']], 'about' => ['@id' => $entityId],
                'itemListOrder' => 'https://schema.org/ItemListOrderAscending',
                'numberOfItems' => count($items), 'itemListElement' => $items,
            ]);
        }
        return $nodes;
    }

    public function breadcrumbsEnabled(): bool
    {
        return !empty($this->data['breadcrumb']) || !empty((new PublicationPolicy())->options()['breadcrumb_enabled']);
    }

    public function noteDocumentBreadcrumb(mixed $id): void
    {
        $this->documentBreadcrumb ??= is_string($id) ? $id : '';
    }

    /** Explicit models and structured data rendered by Elementor take precedence. */
    public function breadcrumbNodes(string $url, array $existing = [], ?array &$page = null): array
    {
        if (!$this->breadcrumbsEnabled() || is_front_page()) {
            return [];
        }
        $id = $this->documentBreadcrumb;
        foreach ($existing as $node) {
            if (LegacySchema::hasType($node, 'BreadcrumbList') && !empty($node['itemListElement'])) {
                $id = is_string($node['@id'] ?? null) ? $node['@id'] : '';
                break;
            }
        }
        if ($id !== null) {
            if ($page !== null && $id !== '') {
                $page['breadcrumb'] = ['@id' => $id];
            }
            return [];
        }
        $options = (new PublicationPolicy())->options();
        $items = [];
        foreach ($this->breadcrumbItems($options) as $item) {
            if (is_home() && empty($item['@id']) && !empty($item['name'])) {
                $blog = (int) get_option('page_for_posts');
                if ($blog && get_post_status($blog) === 'publish' && ($link = get_permalink($blog))
                    && untrailingslashit($link) !== untrailingslashit(home_url('/'))) {
                    $item['@id'] = $link;
                }
            }
            if (!empty($item['@id'])) {
                $items[] = ['@type' => 'ListItem', 'position' => count($items) + 1, 'item' => $item];
            }
        }
        if (!$items) {
            return [];
        }
        if (is_home() && ($number = (int) get_query_var('paged')) > 1) {
            $items[] = ['@type'=>'ListItem','position'=>count($items)+1,'name'=>'Página '.$number];
        }
        $id = $url . '#breadcrumb';
        if ($page !== null) {
            $page['breadcrumb'] = ['@id' => $id];
        }
        return [['@type' => 'BreadcrumbList', '@id' => $id, 'itemListElement' => $items]];
    }

    private function trailTitle(WP_Post|\WP_Term|\WP_User $object,string $fallback): string
    {
        $fields=$object instanceof WP_Post ? $this->settings->post($object->ID) : $this->settings->archive($object);
        $title=$fields['breadcrumb_title']??'';
        return is_string($title) && trim($title)!=='' ? wp_strip_all_tags($title) : $fallback;
    }

    private function breadcrumbItems(array $options): array
    {
        if (is_front_page() || is_feed() || is_embed() || is_preview()) {
            return [];
        }
        $object = get_queried_object();
        $entity = get_option(Schema::OPTION, []);
        $label = $this->post ? $this->homeLabel : (is_array($entity) ? ($entity['breadcrumb_home'] ?? '') : '');
        $home = ($options['breadcrumb_home_link'] ?? '') ?: home_url(!empty($options['breadcrumb_enabled']) ? '' : '/');
        $items = empty($options['breadcrumb_hide_home']) ? [$home => ['@id' => $home, 'name' => $label ?: 'Início']] : [];
        $ancestors = !empty($options['breadcrumb_ancestor_categories']);
        if (is_home()) {
            if ($object instanceof WP_Post) {
                $items[] = ['name' => $this->trailTitle($object,wp_strip_all_tags(get_the_title($object)))];
            }
            return array_values($items);
        }
        if (!empty($options['breadcrumb_blog_page']) && (is_singular('post') || is_category() || is_tag())) {
            $blogId = $this->settings->readingPages()['blog'] ?? 0;
            $blog = $blogId ? get_post($blogId) : null;
            if ($blog instanceof WP_Post && $this->isPublic($blog) && ($url = get_permalink($blog))) {
                $items[$url] = ['@id' => $url, 'name' => $this->trailTitle($blog,wp_strip_all_tags(get_the_title($blog)))];
            }
        }
        if (is_singular()) {
            if (!$object instanceof WP_Post || !$this->isPublic($object)) {
                return [];
            }
            if (!$object->post_parent) {
                $term = $this->settings->primaryTerm($object);
                $taxonomy = $this->settings->titles()['primary_taxonomy'][$object->post_type] ?? '';
                if (!$term && $taxonomy !== '') {
                    $terms = get_the_terms($object, $taxonomy);
                    $term = is_array($terms) ? ($terms[0] ?? null) : null;
                }
                if ($term instanceof \WP_Term) {
                    $items += $this->termTrail($term, $ancestors);
                }
            }
            foreach ([...array_reverse(get_post_ancestors($object)), $object->ID] as $id) {
                $ancestor = get_post($id);
                if ($ancestor instanceof WP_Post && $this->isPublic($ancestor) && ($url = get_permalink($ancestor))) {
                    $items[$url] ??= ['@id' => $url, 'name' => $this->trailTitle($ancestor,wp_strip_all_tags(get_the_title($ancestor)))];
                }
            }
            return array_values($items);
        }
        if ($object instanceof \WP_Term) {
            return array_values($items + $this->termTrail($object, $ancestors));
        }
        if (is_search() || is_404() || is_archive()) {
            $name = is_search() ? sprintf('Resultados para %s', get_search_query(false))
                : (is_404() ? 'Página não encontrada' : wp_strip_all_tags(get_the_archive_title()));
            if ($object instanceof \WP_User) $name=$this->trailTitle($object,$name);
            $items[] = ['name' => $name];
            return array_values($items);
        }
        return [];
    }

    private function termTrail(\WP_Term $term, bool $includeAncestors): array
    {
        $ids = $includeAncestors ? array_reverse(get_ancestors($term->term_id, $term->taxonomy, 'taxonomy')) : [];
        $items = [];
        foreach ([...$ids, $term->term_id] as $id) {
            $item = get_term($id, $term->taxonomy);
            if ($item instanceof \WP_Term && !is_wp_error($url = get_term_link($item))) {
                $items[$url] = ['@id' => $url, 'name' => $this->trailTitle($item,$item->name)];
            }
        }
        return $items;
    }

    private function serviceItems(WP_Post $post, array $data): array
    {
        if ($this->services !== null) {
            return $this->services;
        }
        $labels = $data['services'] ?? [];
        unset($labels[$post->ID]);
        if (!$labels) {
            return $this->services = [];
        }
        $targets = get_posts([
            'post__in' => array_keys($labels), 'posts_per_page' => count($labels), 'orderby' => 'post__in',
            'post_type' => Settings::TYPES, 'post_status' => 'publish', 'has_password' => false,
            'update_post_meta_cache' => false,
        ]);
        $items = [];
        foreach ($targets as $target) {
            if ($this->isPublic($target) && ($url = get_permalink($target))) {
                $items[] = ['@type' => 'ListItem', 'position' => count($items) + 1, 'url' => $url,
                    'name' => $labels[$target->ID] ?: wp_strip_all_tags(get_the_title($target))];
            }
        }
        return $this->services = $items;
    }

    private function marker(array $items): string
    {
        return 'data-csgs-seo-services="' . hash('sha256', serialize($items)) . '"';
    }

    private function current(): ?WP_Post
    {
        $post = get_post();
        return is_singular(Settings::TYPES) && $post instanceof WP_Post && $post->ID === get_queried_object_id()
            && $this->isPublic($post) ? $post : null;
    }

    private function isPublic(WP_Post $post): bool
    {
        return in_array($post->post_type, Settings::TYPES, true) && $post->post_status === 'publish' && $post->post_password === '';
    }

    private function text(mixed $value, int $limit): string
    {
        return is_string($value) ? sanitize_text_field(wp_check_invalid_utf8(substr($value, 0, $limit), true)) : '';
    }
}
