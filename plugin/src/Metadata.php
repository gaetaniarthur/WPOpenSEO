<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;
use WP_Term;
use WP_User;

final class Metadata
{
    private bool $robotsNoindex = false;
    private ?Schema $schema=null;

    public function bindSchema(Schema $schema): void
    {
        $this->schema=$schema;
    }

    public function __construct(private readonly Settings $settings)
    {
    }

    public function register(): void
    {
        add_action('wp', [$this, 'prepare']);
        add_action('template_redirect', [$this, 'redirectArchive'], 9);
        add_action('wp_head', [$this, 'verify'], 4);
    }

    public function prepare(): void
    {
        if (is_admin() || is_feed() || is_embed() || is_preview()) {
            return;
        }
        $listing = Listing::context();
        $context = is_404() ? '404' : ($listing ?: (is_front_page() ? 'front' : ''));
        $isContent = is_singular(Settings::types()) || $context === 'blog';
        if (!$isContent && $context === '') {
            return;
        }
        $post = get_queried_object();
        global $wp_query;
        $page = max(1, (int) get_query_var('paged'), (int) get_query_var('page'));
        $total = (int) $wp_query->max_num_pages;
        $titles = $this->settings->titles();
        $controls = !$listing || is_404() ? [] : ($titles['listings'][$listing] ?? []);
        $omit = !empty($titles['omit_noindex_canonical']);
        add_filter('wp_robots', function (array $robots) use ($omit): array {
            return $this->finalRobots($robots, $omit);
        }, PHP_INT_MAX);

        $singularData = false;
        if ($isContent && $post instanceof WP_Post) {
            if ($post->post_status !== 'publish') {
                add_filter('wp_robots', 'wp_robots_sensitive_page', 25);
                return;
            }
            if ($post->post_password !== '') {
                add_filter('wp_robots', 'wp_robots_no_robots', 25);
                return;
            }
            if (is_singular() && $page > 1) {
                $total = $wp_query->generate_postdata($post)['numpages'] ?? 1;
            }
            $data = $this->resolve($post, $page, $total);
            if (Commerce::hidden($post)) {
                $data['index']='noindex';
                $data['follow']='nofollow';
            }
            // Leave WordPress canonical redirects alone. Change only the document tag.
            if ($context === 'blog' && $page > 1) {
                $data['has_custom_canonical'] = false;
                $data['canonical'] = get_pagenum_link($page, false);
            }
            $singularData = true;
        } elseif ($context !== '') {
            $data = $this->resolveContext($context, $this->archiveVariables($context, $post), $page, $total, $post);
        } else {
            return;
        }

        // The main query can include descendants even if a parent term has no posts of its own.
        if ((is_paged() && $titles['noindex_paged'])
            || ($post instanceof WP_Term && $titles['noindex_empty'] && $wp_query->post_count === 0)) {
            $data['index'] = 'noindex';
        }
        if (isset($_GET['replytocom'])) {
            $data['index'] = 'noindex';
            $data['follow'] = 'nofollow';
        }
        if ($context === 'search' && $data['index'] === 'index') {
            remove_filter('wp_robots', 'wp_robots_noindex_search');
        }
        $canonical = $data['canonical'];
        $publishCanonical = !$singularData || $data['has_custom_canonical'];
        if (!empty($controls['canonical']) && (!$singularData || !$data['has_custom_canonical'])) {
            $canonical = Listing::url($page, $listing, $controls['query_args'] ?? []);
            $publishCanonical = true;
        }
        if ($publishCanonical && $canonical !== '') {
            remove_action('wp_head', 'rel_canonical');
        }
        $modified = $post instanceof WP_Post && is_singular() && $post->post_modified > $post->post_date
            ? get_post_datetime($post, 'modified') : false;
        $siteName = $this->settings->get()['social_site_name'] ?: get_bloginfo('name');
        add_action('wp_head', function () use ($data, $singularData, $publishCanonical, $canonical, $listing, $controls, $page, $total, $omit, $modified, $siteName): void {
            if ($publishCanonical && (!$omit || !$this->robotsNoindex)) {
                $this->outputLink('canonical', $canonical);
            }
            if (!empty($controls['adjacent']) && !$this->robotsNoindex && $page <= $total) {
                if ($page > 1) {
                    $this->outputLink('prev', Listing::url($page - 1, $listing, $controls['query_args'] ?? []));
                }
                if ($page < $total) {
                    $this->outputLink('next', Listing::url($page + 1, $listing, $controls['query_args'] ?? []));
                }
            }
            $this->meta('name', 'description', $data['description']);
            $this->meta('property', 'og:locale', str_replace('-', '_', get_locale()));
            $this->meta('property', 'og:site_name', $this->plain($siteName));
            $this->meta('property', 'og:updated_time', $modified ? $modified->format(DATE_W3C) : '');
            $this->meta('property', 'og:type', $data['og_type']);
            if ($singularData || $data['og_type'] !== '') {
                $this->meta('property', 'og:url', $canonical ?: (is_search() ? get_search_link() : ''));
            }
            $site=$this->settings->get();
            $this->printSocial($data);
            $object=get_queried_object();
            if ($object instanceof WP_Post && is_singular() && $this->schema && Modules::enabled('schema')) {
                $data['object_schema']=$this->schema->socialNodes($object);
            }
            foreach (SocialMetadata::tags($data,$site,$object) as $tag=>$values) {
                foreach ((array)$values as $value) {
                    if (is_scalar($value)) $this->meta(str_starts_with($tag,'twitter:')?'name':'property',$tag,wp_strip_all_tags((string)$value));
                }
            }
        }, 5);

        add_filter('wp_robots', static function (array $robots) use ($data): array {
            if ($data['index'] === 'noindex') {
                unset($robots['index']);
                $robots['noindex'] = true;
            } elseif ($data['index'] === 'index' && empty($robots['noindex'])) {
                $robots['index'] = true;
            }
            if ($data['follow'] === 'nofollow') {
                unset($robots['follow']);
                $robots['nofollow'] = true;
            } elseif ($data['follow'] === 'follow' && empty($robots['nofollow'])) {
                $robots['follow'] = true;
            }
            foreach (Settings::ROBOTS as $key) {
                if (($data[$key] ?? '') === '1') {
                    $robots[$key] = true;
                } elseif (($data[$key] ?? '') === '0') {
                    unset($robots[$key]);
                }
            }
            foreach (Settings::ROBOTS_LIMITS as $key) {
                if (isset($data[$key])) {
                    $robots[$key] = $data[$key];
                }
            }
            return $robots;
        }, 25);
        if ($data['title'] !== '') {
            add_filter('pre_get_document_title', static fn (): string => esc_html($data['title']));
        }
    }

    private function finalRobots(array $robots, bool $omitCanonical): array
    {
        $this->robotsNoindex = !empty($robots['noindex']);
        if ($this->robotsNoindex) {
            unset($robots['index']);
            if ($omitCanonical) {
                remove_action('wp_head', 'rel_canonical');
            }
        } else {
            $robots['index'] = true;
        }
        if (!empty($robots['nofollow'])) {
            unset($robots['follow']);
        } else {
            $robots['follow'] = true;
        }
        if ($this->robotsNoindex || !empty($robots['nosnippet'])) {
            foreach (Settings::ROBOTS_LIMITS as $key) {
                unset($robots[$key]);
            }
        }
        return $robots;
    }

    public function redirectArchive(): void
    {
        if ((!is_author() && !is_date()) || is_404() || is_feed() || is_embed() || is_preview()
            || !in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
            return;
        }
        $titles = $this->settings->titles();
        if ((is_author() && $titles['disable_author']) || (is_date() && $titles['disable_date'])) {
            if (wp_safe_redirect(home_url('/'), 301, 'SEO Maxxing')) {
                exit;
            }
        }
    }

    public function canonicalOmitted(): bool
    {
        return $this->robotsNoindex && !empty($this->settings->titles()['omit_noindex_canonical']);
    }

    public function resolve(WP_Post $post, int $page = 1, int $total = 1, ?array $overrides = null): array
    {
        $site = $this->settings->get();
        $titles = $this->settings->titles();
        $readingPages = $this->settings->readingPages();
        $fields = $this->settings->postFields($post, $site, $titles, $readingPages, $overrides);
        $variables = $this->postVariables($post, $titles, $page, $total);
        $data = $this->editorialText($post, $fields, $variables);
        $homeImage=($readingPages['front']??0)===$post->ID;
        $image = $fields['social_image'] ?? ($homeImage ? $site['default_image'] : (get_the_post_thumbnail_url($post, 'full')
            ?: SocialImage::fromContent($post, $site['elementor_social_images']) ?: $site['default_image']));
        $socialTitle = $this->render($fields['social_title'] ?? '', $variables);
        $socialDescription = $this->render($fields['social_description'] ?? '', $variables);
        return $data + array_intersect_key($fields,array_flip(SocialOverlay::FIELDS)) + [
            'og_type' => $fields['og_type'] ?? (Commerce::supported($post) ? 'product' : (is_front_page() || $post->post_type === 'page' ? 'website' : 'article')),
            'social_title' => $socialTitle !== '' ? $socialTitle : ($data['title'] ?: $variables['%title%']),
            'social_description' => $socialDescription !== '' ? $socialDescription : $data['description'],
            'article_schema' => $fields['schema_default'] ?? '',
            'social_image' => $image ?: '',
            'social_image_alt' => $this->plain(explode(',', $fields['focus_keyword'] ?? '', 2)[0]) ?: $variables['%title%'],
            'twitter_title' => $this->render($fields['twitter_title'] ?? '', $variables),
            'twitter_description' => $this->render($fields['twitter_description'] ?? '', $variables),
            'twitter_image' => $fields['twitter_image'] ?? '',
            'preferred_card' => $fields['card'] ?? $site['default_card'],
            'card' => $fields['card'] ?? ($site['default_card'] ?: ($image || !empty($fields['twitter_image']) ? 'summary_large_image' : 'summary')),
        ];
    }

    public function editorial(WP_Post $post, ?array $overrides = null): array
    {
        $titles = $this->settings->titles();
        $fields = $this->settings->postFields($post, $this->settings->get(), $titles, $this->settings->readingPages(), $overrides);
        return $this->editorialText($post, $fields, $this->postVariables($post, $titles));
    }

    private function editorialText(WP_Post $post, array $fields, array $variables): array
    {
        return $this->resolveText($fields, $variables, $variables['%excerpt%']) + [
            'canonical' => ($fields['canonical'] ?? wp_get_canonical_url($post)) ?: '',
            'has_custom_canonical' => isset($fields['canonical']),
        ];
    }

    public function postVariables(WP_Post $post, array $titles, int $page = 1, int $total = 1): array
    {
        return $this->commonVariables($titles, $page, $total) + TemplateTokens::values($post,$this->settings) + [
            '%title%' => $this->plain($post->post_title),
            '%excerpt%' => $this->plain(TemplateTokens::excerpt($post)),
            '%date%' => get_the_date('', $post) ?: '',
            '%modified%' => get_the_modified_date('', $post) ?: '',
            '%name%' => $this->plain((string) get_the_author_meta('display_name', $post->post_author)),
            '%postname%' => $post->post_name,
            '%posttype%' => get_post_type_object($post->post_type)->labels->singular_name ?? '',
        ];
    }

    public function postTitle(WP_Post $post, array $fields, array $titles): string
    {
        return $this->render($fields['title'] ?? '', $this->postVariables($post, $titles));
    }

    public function archiveTitle(WP_Term|WP_User $object, string $context, string $template, array $titles): string
    {
        $variables = $this->commonVariables($titles, 1, 1) + $this->archiveVariables($context, $object);
        return $this->render($template, $variables);
    }

    public function resolveContext(string $context, array $variables = [], int $page = 1, int $total = 1, mixed $object = null): array
    {
        $site = $this->settings->get();
        $titles = $this->settings->titles();
        $fields = array_replace($titles['robots'] ?? [], $titles['contexts'][$context] ?? []);
        if ($object instanceof WP_Term || $object instanceof WP_User) {
            $fields = array_replace($fields, $this->settings->archive($object));
        }
        if ($context === '404') {
            $fields['index'] = 'noindex';
        }
        if ($context === 'front' || $context === 'blog') {
            $variables += ['%title%' => get_bloginfo('name'), '%excerpt%' => get_bloginfo('description')];
        }
        $variables = $this->commonVariables($titles, $page, $total) + $variables;
        $data = $this->resolveText($fields, $variables);
        $data['canonical'] = $page === 1 ? ($fields['canonical'] ?? '') : '';
        $data['og_type'] = $fields['og_type'] ?? '';
        $data['card'] = $fields['card'] ?? ($data['og_type'] !== '' ? ($site['default_card'] ?: 'summary') : '');
        foreach (['social_title', 'social_description', 'twitter_title', 'twitter_description'] as $key) {
            $data[$key] = $this->render($fields[$key] ?? '', $variables);
        }
        $data['social_image'] = $fields['social_image'] ?? ($data['og_type'] !== '' ? $site['default_image'] : '');
        $data['twitter_image'] = $fields['twitter_image'] ?? '';
        $data['social_image_alt'] = '';
        $data+=array_intersect_key($fields,array_flip(SocialOverlay::FIELDS));
        if ($data['og_type'] !== '') {
            $data['social_title'] = $data['social_title'] ?: $data['title'];
            $data['social_description'] = $data['social_description'] ?: $data['description'];
        }
        return $data;
    }

    private function archiveVariables(string $context, mixed $object): array
    {
        return match (true) {
            $object instanceof WP_Term => [
                '%term%' => $this->plain($object->name),
                '%term_description%' => $this->plain($object->description),
            ],
            $object instanceof WP_User => ['%name%' => $this->plain($object->display_name)],
            $context === 'date' => ['%date%' => $this->plain((string) get_the_date(is_year() ? 'Y' : (is_month() ? 'F Y' : '')))],
            $context === 'search' => ['%search_query%' => $this->plain(get_search_query(false))],
            default => [],
        };
    }

    private function commonVariables(array $titles, int $page, int $total): array
    {
        $pagination = '';
        if ($page > 1 && $total > 1) {
            $format = str_starts_with(get_locale(), 'pt') ? 'Página %1$d de %2$d' : 'Page %1$d of %2$d';
            $pagination = $titles['separator'] . ' ' . sprintf($format, $page, $total);
        }
        return [
            '%sitename%' => $this->plain(get_bloginfo('name')),
            '%sitedesc%' => $this->plain(get_bloginfo('description')),
            '%sep%' => $titles['separator'],
            '%separator%' => $titles['separator'],
            '%page%' => $pagination,
            '%pagenumber%' => (string) $page,
        ];
    }

    private function resolveText(array $fields, array $variables, string $description = ''): array
    {
        return [
            'title' => $this->render($fields['title'] ?? '', $variables),
            'description' => $this->render($fields['description'] ?? $description, $variables),
            'index' => $fields['index'] ?? '',
            'follow' => $fields['follow'] ?? '',
        ] + array_intersect_key($fields, array_flip([...Settings::ROBOTS, ...Settings::ROBOTS_LIMITS]));
    }

    private function render(string $text, array $variables): string
    {
        return $this->plain(preg_replace('/[ \t]+/', ' ', strtr($text, $variables+TemplateTokens::parameters($text,$variables))) ?? '');
    }

    public function verify(): void
    {
        if (!is_front_page() || is_paged() || is_preview() || is_feed() || is_embed() || is_404()) {
            return;
        }
        foreach ($this->settings->get()['verification'] as $provider => $token) {
            if (isset(Settings::VERIFICATION[$provider])) {
                $this->meta('name', Settings::VERIFICATION[$provider], $token);
            }
        }
    }

    private function outputLink(string $rel, string $url): void
    {
        if ($url !== '') {
            printf("<link rel=\"%s\" href=\"%s\" />\n", esc_attr($rel), esc_url($url));
        }
    }

    private function printSocial(array $data): void
    {
        $social = [
            'title' => $data['social_title'],
            'description' => $data['social_description'],
            'image' => $data['social_image'],
        ];
        $sharing=SocialMetadata::clean((array)$this->settings->get()['sharing']);
        $original=$social['image'];
        $facebook=SocialOverlay::options($sharing,$data,'social');
        $social['image']=SocialWatermark::compose($original,$facebook);
        $twCustom=!empty($data['twitter_overlay']) || !empty($data['twitter_position']);
        if (!empty($data['twitter_image']) || $twCustom) {
            $twitter=$twCustom?SocialOverlay::options($sharing,$data,'twitter'):$facebook;
            $data['twitter_image']=SocialWatermark::compose($data['twitter_image']?:$original,$twitter);
        }
        $cover = $this->cover($social['image'], 'facebook');
        $twitterCover = $this->cover($data['twitter_image'] ?: $social['image'], 'twitter');
        $social['image'] = $cover['url'];
        $data['twitter_image'] = $twitterCover['url'];
        $this->meta('name', 'twitter:card', $data['card']);
        foreach ($social as $name => $value) {
            $this->meta('property', 'og:' . $name, $value);
            if ($name === 'image') {
                $properties = SocialImage::properties($original);
                if ($original!==$value) $properties['type']='image/jpeg';
                if (isset($cover['properties'])) $properties = $cover['properties'];
                if ($properties && is_singular()) {
                    $properties['alt'] ??= $data['social_image_alt'];
                }
                foreach ($properties as $property => $content) {
                    $this->meta('property', 'og:image:' . $property, $content);
                }
                if (str_starts_with($value, 'https://')) {
                    $this->meta('property', 'og:image:secure_url', $value);
                }
            }
            $this->meta('name', 'twitter:' . $name, $data['twitter_' . $name] ?: $value);
        }
    }

    private function cover(string $url, string $network): array
    {
        $image = ['url'=>$url];
        // Public provider extension.
        $image = apply_filters('seo_maxxing/social_image', $image, $network, get_queried_object());
        if (!is_array($image) || !is_string($image['url'] ?? null) || $image['url'] === $url
            || !($replacement = Settings::url($image['url']))) {
            return ['url'=>$url];
        }
        $props = [];
        foreach (['width','height'] as $key) {
            if (is_numeric($image[$key] ?? null) && (int)$image[$key] > 0) $props[$key] = (string)(int)$image[$key];
        }
        if (is_string($image['alt'] ?? null)) $props['alt'] = wp_strip_all_tags($image['alt']);
        if (is_string($image['type'] ?? null) && str_starts_with($image['type'],'image/')) $props['type'] = $image['type'];
        return ['url'=>$replacement,'properties'=>$props];
    }

    private function meta(string $attribute, string $name, string $value): void
    {
        if ($value !== '') {
            printf("<meta %s=\"%s\" content=\"%s\" />\n", esc_attr($attribute), esc_attr($name), esc_attr($value));
        }
    }

    private function plain(string $value): string
    {
        return trim(wp_specialchars_decode(wp_strip_all_tags(strip_shortcodes($value), true), ENT_QUOTES));
    }
}
