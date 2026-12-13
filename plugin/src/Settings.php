<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;
use WP_Term;

final class Settings
{
    public const OPTION = 'csgs_seo_settings';
    public const TITLES = 'csgs_seo_titles';
    public const META = '_csgs_seo_metadata';
    public const TYPES = ['post', 'page'];
    public const CONTEXTS = ['front', 'blog', 'category', 'post_tag', 'author', 'date', 'search', '404'];
    public const SEPARATORS = ['–', '-', '—', '|', ':', '•', '»'];
    public const ROBOTS = ['noarchive', 'nosnippet', 'noimageindex'];
    public const ROBOTS_LIMITS = ['max-snippet', 'max-video-preview', 'max-image-preview'];
    public const SOCIAL_TYPES = ['website' => 'Site', 'article' => 'Artigo', 'profile' => 'Perfil', 'product' => 'Produto'];
    public const VERIFICATION = [
        'google' => 'google-site-verification',
        'bing' => 'msvalidate.01',
        'yandex' => 'yandex-verification',
        'baidu' => 'baidu-site-verification',
        'pinterest' => 'p:domain_verify',
        'norton' => 'norton-safeweb-site-verification',
    ];

    public static function defaults(): array
    {
        return [
            'version' => 1,
            'enabled' => true,
            'types' => ['post' => [], 'page' => []],
            'default_image' => '',
            'default_card' => '',
            'social_site_name' => '',
            'sharing' => [],
            'schema_social_image' => false,
            'elementor_social_images' => true,
            'verification' => [],
        ];
    }

    public static function rankMathActive(): bool
    {
        return defined('RANK_MATH_VERSION') || function_exists('rank_math');
    }

    public static function types(): array
    {
        return array_values(array_unique([...self::TYPES, ...array_keys(array_filter(
            get_post_types(['public' => true, '_builtin' => false], 'objects'), 'is_post_type_viewable',
        ))]));
    }

    public static function contexts(): array
    {
        return array_values(array_unique([...self::CONTEXTS, ...array_keys(array_filter(
            get_taxonomies(['public' => true], 'objects'), 'is_taxonomy_viewable',
        )), ...array_map(static fn (string $type): string => 'archive-' . $type, self::types())]));
    }

    public function get(): array
    {
        $stored = get_option(self::OPTION, []);
        return is_array($stored) ? array_replace(self::defaults(), $stored) : self::defaults();
    }

    public function sanitizeOptions(mixed $input): array
    {
        $input = is_array($input) ? $input : [];
        $result = self::defaults();
        $result['enabled'] = ($input['enabled'] ?? '') === '1' || ($input['enabled'] ?? null) === true;
        $result['sharing'] = SocialMetadata::clean((array)($input['sharing'] ?? $this->get()['sharing']));
        $result['default_image'] = self::url($input['default_image'] ?? '');
        $result['social_site_name'] = is_string($input['social_site_name'] ?? null) ? sanitize_text_field($input['social_site_name']) : '';
        $result['schema_social_image'] = in_array($input['schema_social_image'] ?? false, ['1', true], true);
        $result['elementor_social_images'] = in_array($input['elementor_social_images'] ?? false, ['1', true], true);
        if (in_array($input['default_card'] ?? '', ['summary', 'summary_large_image'], true)) {
            $result['default_card'] = $input['default_card'];
        }
        foreach (self::types() as $type) {
            $result['types'][$type] = $this->sanitizeFields($input['types'][$type] ?? []);
            unset($result['types'][$type]['canonical'], $result['types'][$type]['focus_keyword']);
        }
        foreach (self::VERIFICATION as $provider => $name) {
            $value = $input['verification'][$provider] ?? '';
            if (is_string($value) && preg_match('/^[A-Za-z0-9_.=+\/-]{1,256}$/D', trim($value))) {
                $result['verification'][$provider] = trim($value);
            }
        }
        return $result;
    }

    public function titles(): array
    {
        $stored = get_option(self::TITLES, []);
        return is_array($stored) ? array_replace(self::titleDefaults(), $stored) : self::titleDefaults();
    }

    public function sanitizeTitles(mixed $input): array
    {
        $input = is_array($input) ? $input : [];
        $result = self::titleDefaults();
        if (in_array($input['separator'] ?? null, self::SEPARATORS, true)) {
            $result['separator'] = $input['separator'];
        }
        foreach (['noindex_empty', 'noindex_paged', 'omit_noindex_canonical', 'disable_author', 'disable_date',
            'schema_author_local_ids', 'schema_author_wp_avatar'] as $key) {
            $result[$key] = in_array($input[$key] ?? null, ['1', true], true);
        }
        $result['robots'] = array_intersect_key($this->sanitizeFields($input['robots'] ?? []),
            array_flip(['index', 'follow', ...self::ROBOTS, ...self::ROBOTS_LIMITS]));
        foreach (self::types() as $type) {
            $taxonomy = $input['primary_taxonomy'][$type] ?? $result['primary_taxonomy'][$type] ?? '';
            if (is_string($taxonomy) && ($taxonomy === '' || is_object_in_taxonomy($type, $taxonomy))) {
                $result['primary_taxonomy'][$type] = $taxonomy;
            }
        }
        foreach (self::contexts() as $context) {
            $fields = $this->sanitizeFields($input['contexts'][$context] ?? []);
            $result['contexts'][$context] = array_diff_key($fields, array_flip(['focus_keyword', 'primary_term', 'pillar', 'canonical']));
            if ($context !== '404') {
                foreach (Listing::OPTIONS as $key) {
                    if (in_array($input['listings'][$context][$key] ?? null, ['1', true], true)) {
                        $result['listings'][$context][$key] = true;
                    }
                }
                $parameters = $input['listings'][$context]['query_args'] ?? '';
                $keys = is_string($parameters)
                    ? (preg_split('/[\s,]+/', substr($parameters, 0, 2000), -1, PREG_SPLIT_NO_EMPTY) ?: [])
                    : (is_array($parameters) ? array_slice($parameters, 0, 64) : []);
                $keys = array_values(array_unique(array_filter($keys, static fn (mixed $key): bool =>
                    is_string($key) && preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $key) === 1)));
                if ($keys !== []) {
                    $result['listings'][$context]['query_args'] = array_slice($keys, 0, 24);
                }
            }
        }
        unset($result['contexts']['404']['index']);
        return $result;
    }

    public function readingPages(): array
    {
        if (get_option('show_on_front') !== 'page') {
            return [];
        }
        return array_filter([
            'front' => (int) get_option('page_on_front'),
            'blog' => (int) get_option('page_for_posts'),
        ]);
    }

    public function postFields(WP_Post $post, array $site, array $titles, array $readingPages, ?array $overrides = null): array
    {
        $context = $post->post_type === 'page' ? array_search($post->ID, $readingPages, true) : false;
        return array_replace(
            $titles['robots'] ?? [],
            $site['types'][$post->post_type] ?? [],
            $context === false ? [] : ($titles['contexts'][$context] ?? []),
            $overrides ?? $this->post($post->ID),
        );
    }

    public function post(int $id): array
    {
        $stored = get_post_meta($id, self::META, true);
        return is_array($stored) ? $stored : [];
    }

    public function primaryTerm(WP_Post $post): ?WP_Term
    {
        $id = (int) ($this->post($post->ID)['primary_term'] ?? 0);
        $taxonomy = $this->titles()['primary_taxonomy'][$post->post_type] ?? '';
        if (!$id || $taxonomy === '' || !has_term($id, $taxonomy, $post)) {
            return null;
        }
        $term = get_term($id, $taxonomy);
        return $term instanceof WP_Term ? $term : null;
    }

    public function primaryTaxonomyTerms(WP_Post $post, array $titles): string
    {
        $taxonomy = $titles['primary_taxonomy'][$post->post_type] ?? '';
        if ($taxonomy === '' || !is_object_in_taxonomy($post->post_type, $taxonomy)) {
            return '';
        }
        $terms = wp_get_object_terms($post->ID, $taxonomy, ['fields' => 'names']);
        return is_wp_error($terms) ? '' : implode(', ', $terms);
    }

    public function archive(WP_Term|\WP_User $object): array
    {
        $stored = $object instanceof WP_Term ? get_term_meta($object->term_id, self::META, true)
            : get_user_meta($object->ID, self::META, true);
        return is_array($stored) ? $stored : [];
    }

    public function saveArchive(WP_Term|\WP_User $object, mixed $input): void
    {
        $type = $object instanceof WP_Term ? 'term' : 'user';
        $id = $object instanceof WP_Term ? $object->term_id : $object->ID;
        $fields = $this->sanitizeFields($input);
        if ($fields === []) {
            delete_metadata($type, $id, self::META);
        } else {
            update_metadata($type, $id, self::META, wp_slash($fields));
        }
    }

    public function savePost(int $id, mixed $input): void
    {
        $fields = $this->sanitizeFields($input);
        $historical = $this->post($id)['legacy_score'] ?? null;
        if (is_int($historical)) {
            $fields['legacy_score'] = $historical;
        }
        if ($fields === []) {
            delete_post_meta($id, self::META);
            return;
        }
        // WordPress removes one level of slashes when writing metadata.
        update_post_meta($id, self::META, wp_slash($fields));
    }

    public function sanitizeFields(mixed $input): array
    {
        if (!is_array($input)) {
            return [];
        }
        $fields = [];
        foreach (['title', 'description', 'social_title', 'social_description', 'twitter_title', 'twitter_description'] as $key) {
            if (is_string($input[$key] ?? null)) {
                // WordPress strips %da as a URL escape even when it starts the %date% template variable.
                $tokens=[];
                $protected=preg_replace_callback('/%[a-z][a-z0-9_]*(?:\([^%]*\))?%/i',static function($m)use(&$tokens){
                    $key='SXVAR'.count($tokens).'_'.substr(hash('sha256',$m[0]),0,12);
                    $tokens[$key]=sanitize_text_field(str_replace('%','&#37;',$m[0]));
                    return $key;
                },$input[$key]);
                $fields[$key] = strtr(sanitize_text_field($protected??''),array_map(static fn($v)=>str_replace('&#37;','%',$v),$tokens));
            }
        }
        if (is_string($input['breadcrumb_title']??null)) {
            $fields['breadcrumb_title']=mb_substr(sanitize_text_field($input['breadcrumb_title']),0,255);
        }
        foreach (['social','twitter'] as $network) {
            $value=SocialOverlay::slug($input[$network.'_overlay']??'');
            if ($value!=='') $fields[$network.'_overlay']=$value;
            $pos=$input[$network.'_position']??'';
            if (is_string($pos) && $pos!=='' && isset(SocialMetadata::POSITIONS[$pos])) $fields[$network.'_position']=$pos;
        }
        if (is_string($input['focus_keyword'] ?? null)) {
            $fields['focus_keyword'] = sanitize_text_field(wp_check_invalid_utf8(substr($input['focus_keyword'], 0, 8192), true));
        }
        foreach (['canonical', 'social_image', 'twitter_image', 'schema_author_image'] as $key) {
            $fields[$key] = self::url($input[$key] ?? '');
        }
        foreach ([
            'index' => ['index', 'noindex'],
            'follow' => ['follow', 'nofollow'],
            'card' => ['summary', 'summary_large_image'],
            'og_type' => array_keys(self::SOCIAL_TYPES),
            'schema_default' => ['off', 'Service', ...SchemaPresets::ARTICLES],
        ] as $key => $allowed) {
            if (in_array($input[$key] ?? null, $allowed, true)) {
                $fields[$key] = $input[$key];
            }
        }
        foreach ([...self::ROBOTS, 'pillar'] as $key) {
            if (in_array($input[$key] ?? null, ['1', '0'], true)) {
                $fields[$key] = $input[$key];
            }
        }
        $term = filter_var($input['primary_term'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($term !== false) {
            $fields['primary_term'] = (string) $term;
        }
        foreach (['max-snippet', 'max-video-preview'] as $key) {
            $limit = filter_var($input[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => -1]]);
            if ($limit !== false) {
                $fields[$key] = (string) $limit;
            }
        }
        if (in_array($input['max-image-preview'] ?? null, ['none', 'standard', 'large'], true)) {
            $fields['max-image-preview'] = $input['max-image-preview'];
        }
        return array_filter($fields, static fn ($value): bool => $value !== '');
    }

    private static function titleDefaults(): array
    {
        return [
            'separator' => '–',
            'noindex_empty' => false,
            'noindex_paged' => false,
            'omit_noindex_canonical' => false,
            'listings' => [],
            'robots' => [],
            'disable_author' => false,
            'schema_author_local_ids' => false,
            'schema_author_wp_avatar' => false,
            'disable_date' => false,
            'primary_taxonomy' => ['post' => 'category', 'page' => ''],
            'contexts' => [],
        ];
    }

    public static function url(mixed $input): string
    {
        if (!is_string($input) || strlen($input) > 2048) {
            return '';
        }
        $input = trim($input);
        if (!preg_match('~^https?://~i', $input)) {
            return '';
        }
        $url = esc_url_raw($input, ['http', 'https']);
        $parts = wp_parse_url($url);
        if ($parts === false || empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return '';
        }
        return $url;
    }
}
