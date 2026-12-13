<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_CLI;

final class RankMathSettingsImport
{
    public function __construct(
        private readonly Settings $settings,
        private readonly PublicationPolicy $publication,
        private readonly Sitemap $sitemap,
        private readonly Schema $schema,
    ) {
    }

    /**
     * Preview or copy supported settings from the local Rank Math options.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Add missing settings, preserving existing SEO Maxxing values.
     */
    public function __invoke(array $args, array $flags): void
    {
        try {
            WP_CLI::line(wp_json_encode($this->process(isset($flags['apply']))));
        } catch (\RuntimeException $error) {
            WP_CLI::error($error->getMessage());
        }
    }

    private ?array $file=null;

    public function fromFile(array $file,bool $apply): array
    {
        $this->file=['modules'=>array_filter((array)($file['modules']??[]),'is_string')];
        try {
            foreach (['general','titles','sitemap'] as $group) {
                $raw=$file[$group]??$file['rank-math-options-'.$group]??[];
                if (!is_array($raw)) throw new \InvalidArgumentException('Formato de configuração incompatível.');
                $this->file[$group]=array_filter($raw,static fn($key)=>is_string($key) &&
                    !preg_match('/(?:api[_-]?key|token|cookie|pass(word)?|client_secret|license|oauth|analytics_account|recipients)/i',$key),ARRAY_FILTER_USE_KEY);
            }
            return $this->process($apply,true);
        } finally { $this->file=null; }
    }

    public function process(bool $apply, bool $withFingerprint = false): array
    {
        if ($apply && !ChangeJournal::active()) {
            global $wpdb;
            return ChangeJournal::batch('settings',[$wpdb->options],fn()=> $this->process(true,$withFingerprint));
        }
        $general = $this->source('general');
        $titles = $this->source('titles');
        $legacySitemap = $this->source('sitemap');
        if (!$general && !$titles && !$legacySitemap) {
            throw new \RuntimeException('As configurações locais do Rank Math não foram encontradas.');
        }
        $policies = array_intersect_key($general, PublicationPolicy::SWITCHES + PublicationPolicy::MEDIA + PublicationPolicy::TEXTS
            + array_fill_keys(array_merge(
                array_map(static fn (string $field): string => "img_{$field}_format", PublicationPolicy::FORMATS),
                array_map(static fn (string $field): string => "img_{$field}_change_case", PublicationPolicy::FORMATS),
            ), true));
        if (in_array($general['add_img_caption']??'',['on','1',1,true],true)) $policies['block_captions_only']=true;
        if (in_array($general['add_img_alt']??'',['on','1',1,true],true)) $policies['fill_empty_alt']=true;
        $policies += $this->switches($general, ['breadcrumb_enabled' => 'breadcrumbs',
            'breadcrumb_blog_page' => 'breadcrumbs_blog_page', 'breadcrumb_hide_title' => 'breadcrumbs_remove_post_title',
            'breadcrumb_ancestor_categories' => 'breadcrumbs_ancestor_categories']);
        if (current_theme_supports('rank-math-breadcrumbs')) {
            $policies['breadcrumb_enabled'] = true;
        }
        $home = $this->switches($general, ['show' => 'breadcrumbs_home']);
        if (isset($home['show'])) {
            $policies['breadcrumb_hide_home'] = !$home['show'];
        }
        foreach (['separator', 'home_link', 'prefix'] as $field) {
            if (is_string($general['breadcrumbs_' . $field] ?? null)) {
                $policies['breadcrumb_' . $field] = $general['breadcrumbs_' . $field];
            }
        }
        if (array_key_exists('strip_category_base',$general)) $policies['strip_category_base']=$general['strip_category_base'];
        if (!empty($titles['url_author_base']) && !in_array($titles['disable_author_archives']??false,['on','1',true,1],true)) {
            $policies['url_author_base']=$titles['url_author_base'];
        }
        if ($this->file===null) {
            global $wpdb;
            $map=$wpdb->get_results($wpdb->prepare('SELECT user_id,meta_value FROM %i WHERE meta_key=%s ORDER BY user_id LIMIT 500',
                $wpdb->usermeta,'rank_math_permalink'),OBJECT_K);
            if ($map) $policies['author_paths']=array_map(static fn($row)=>$row->meta_value,$map);
        }
        $policies = array_intersect_key($this->publication->sanitize($policies), $policies);

        $site = [];
        foreach (['google' => 'google_verify', 'bing' => 'bing_verify', 'baidu' => 'baidu_verify',
            'yandex' => 'yandex_verify', 'pinterest' => 'pinterest_verify', 'norton' => 'norton_verify'] as $key => $legacy) {
            if (isset($general[$legacy])) {
                $site['verification'][$key] = $general[$legacy];
            }
        }
        if ($titles) {
            $site['default_card'] = ($titles['twitter_card_type'] ?? '') === 'summary_large_image' ? 'summary_large_image' : 'summary';
            $site['schema_social_image'] = true;
            $site['elementor_social_images'] = true;
            if ($profiles=SocialMetadata::legacy($titles)) $site['sharing']=$profiles;
            if (is_string($titles['website_name'] ?? null)) {
                $site['social_site_name'] = $titles['website_name'];
            }
            if ($image = SocialImage::legacyUrl($titles['open_graph_image'] ?? '', $titles['open_graph_image_id'] ?? null)) {
                $site['default_image'] = $image;
            }
        }
        foreach (Settings::types() as $type) {
            $fields = $this->fields($titles, 'pt_' . $type);
            if ($overlay=SocialOverlay::slug($titles['pt_'.$type.'_image_overlay']??'')) $fields['social_overlay']=$overlay;
            if ($titles && in_array($type, ['post', 'page'], true)) {
                $fields['og_type'] = 'article';
            } elseif ($titles && $type === 'product' && class_exists('WooCommerce')) {
                $fields['og_type'] = 'product';
            }
            $mode = $titles['pt_' . $type . '_default_rich_snippet'] ?? null;
            $article = $mode === 'article' ? ($titles['pt_' . $type . '_default_article_type'] ?? null) : $mode;
            if (in_array($article, SchemaPresets::ARTICLES, true)) {
                $fields['schema_default'] = $article;
            } elseif (in_array($mode, ['off', 'service'], true)) {
                $fields['schema_default'] = $mode === 'service' ? 'Service' : 'off';
            }
            if ($fields) {
                $site['types'][$type] = $fields;
            }
        }
        $site = $this->onlyValid($site, $this->settings->sanitizeOptions($site));

        $contexts = ['front' => 'homepage', 'author' => 'author_archive', 'date' => 'date_archive',
            'search' => 'search', '404' => '404'];
        foreach (get_taxonomies(['public' => true]) as $taxonomy) {
            $contexts[$taxonomy] = 'tax_' . $taxonomy;
        }
        $siteTitles = [];
        foreach ($contexts as $key => $prefix) {
            $fields = $this->fields($titles, $prefix);
            if ($key === 'author' && array_key_exists('author_custom_robots', $titles)) {
                $fields = array_intersect_key($fields, ['title' => true, 'description' => true]);
                if (in_array($titles['author_custom_robots'], ['on', 'true', '1', true, 1], true)) {
                    $fields += array_diff_key($this->fields($titles, 'author'), ['title' => true, 'description' => true])
                        + ['index' => 'index', 'follow' => 'follow'];
                }
            }
            if ($fields) {
                $siteTitles['contexts'][$key] = $fields;
            }
        }
        if (isset($titles['title_separator'])) {
            $siteTitles['separator'] = $titles['title_separator'];
        }
        foreach (Settings::types() as $type) {
            $taxonomy = $titles['pt_' . $type . '_primary_taxonomy'] ?? null;
            if (is_string($taxonomy) && ($taxonomy === '' || is_object_in_taxonomy($type, $taxonomy))) {
                $siteTitles['primary_taxonomy'][$type] = $taxonomy;
            }
        }
        $global = ['global_robots' => $titles['robots_global'] ?? [], 'global_advanced_robots' => $titles['advanced_robots_global'] ?? []];
        if ($globalRobots = $this->fields($global, 'global')) {
            $siteTitles['robots'] = $globalRobots;
        }
        $siteTitles += $this->switches($titles, ['noindex_empty' => 'noindex_empty_taxonomies', 'noindex_paged' => 'noindex_archive_subpages',
            'disable_date' => 'disable_date_archives']);
        if (array_key_exists('disable_author_archives', $titles)) {
            // Rank Math redirects author archives only for a normalized boolean true.
            $siteTitles['disable_author'] = in_array($titles['disable_author_archives'], ['on', 'true', true], true);
            // The Schema author provider also treats the numeric toggle as disabling the archive ID.
            $siteTitles['schema_author_local_ids'] = $siteTitles['disable_author'] || in_array($titles['disable_author_archives'], ['1', 1], true);
        }
        $search = $this->switches($titles, ['noindex' => 'noindex_search']);
        if ($search !== []) {
            $siteTitles['contexts']['search']['index'] = $search['noindex'] ? 'noindex' : 'index';
        }
        if ($titles) {
            $siteTitles['schema_author_wp_avatar'] = (bool) get_option('show_avatars');
            foreach (Settings::contexts() as $context) {
                $siteTitles['contexts'][$context]['og_type'] = match ($context) {
                    'front', 'blog' => 'website',
                    'author' => 'profile',
                    default => 'article',
                };
            }
            if ($image = SocialImage::legacyUrl($titles['homepage_facebook_image'] ?? '', $titles['homepage_facebook_image_id'] ?? null)) {
                $siteTitles['contexts']['front']['social_image'] = $image;
            }
            $siteTitles['omit_noindex_canonical'] = true;
            // Rank Math applies these defaults to archive and posts listings through its frontend hooks.
            $listingContexts = array_diff(Settings::contexts(), ['search', '404']);
            $siteTitles['listings'] = array_fill_keys($listingContexts, array_fill_keys(Listing::OPTIONS, true));
            $siteTitles['listings']['search'] = ['collection' => true];
        }
        $siteTitles = $this->onlyValid($siteTitles, $this->settings->sanitizeTitles($siteTitles));

        $sitemap = $this->switches($legacySitemap, ['images' => 'include_images', 'featured' => 'include_featured_image',
            'author' => 'authors_sitemap', 'post' => 'pt_post_sitemap', 'page' => 'pt_page_sitemap',
            'category' => 'tax_category_sitemap', 'local' => 'local_sitemap']);
        foreach (array_keys(Sitemap::providers()) as $provider) {
            if (str_starts_with($provider, 'tax-')) {
                $sitemap += $this->switches($legacySitemap, [$provider => 'tax_' . substr($provider, 4) . '_sitemap']);
            } elseif (str_starts_with($provider, 'type-')) {
                $sitemap += $this->switches($legacySitemap, [$provider => 'pt_' . substr($provider, 5) . '_sitemap']);
            }
        }
        foreach (['limit' => 'items_per_page', 'excluded_posts' => 'exclude_posts', 'excluded_terms' => 'exclude_terms'] as $key => $legacy) {
            if (isset($legacySitemap[$legacy])) {
                $sitemap[$key] = $legacySitemap[$legacy];
            }
        }
        foreach (['excluded_authors' => 'exclude_users', 'excluded_author_roles' => 'exclude_roles'] as $key => $legacy) {
            if (isset($legacySitemap[$legacy])) {
                $sitemap[$key] = $legacySitemap[$legacy];
            }
        }
        foreach (Settings::types() as $type) {
            if ($fields=ImageSources::fields($legacySitemap['pt_'.$type.'_image_customfields']??[])) $sitemap['image_fields'][$type]=$fields;
        }
        if (!empty($legacySitemap['news_sitemap_post_type'])) {
            $types=(array)$legacySitemap['news_sitemap_post_type'];
            $modules=$this->file===null?(array)get_option('rank_math_modules',[]):(array)($this->file['modules']??[]);
            $news=['name'=>$legacySitemap['news_sitemap_name']??'','types'=>$types,'enabled'=>in_array('news-sitemap',$modules,true)];
            foreach (Settings::types() as $type) {
                $terms=[];
                $exclude=(array)($legacySitemap['news_sitemap_exclude_'.$type.'_terms']??[]);
                array_walk_recursive($exclude,static function($id)use(&$terms){if (is_scalar($id)) $terms=array_merge($terms,wp_parse_id_list((string)$id));});
                $news['excluded'][$type]=$terms;
            }
            $sitemap['news_config']=$news;
        }
        $sitemap = array_intersect_key($this->sitemap->sanitize($sitemap), $sitemap);
        $groups = [PublicationPolicy::OPTION => $policies, Settings::OPTION => $site,
            Settings::TITLES => $siteTitles, Sitemap::OPTION => $sitemap,
            Schema::OPTION => $this->entity($titles, $general),
            BlockSettings::OPTION => $this->blockSettings($general)];
        foreach (Settings::types() as $type) {
            foreach (['link_suggestions'=>'enabled','ls_use_fk'=>'focus'] as $old=>$field) {
                $name='pt_'.$type.'_'.$old;
                if ($field==='focus' && in_array($titles[$name]??'',['titles','focus_keywords'],true)) {
                    $groups['csgs_seo_link_editor'][$type][$field]=$titles[$name]==='focus_keywords';
                    continue;
                }
                if (array_key_exists($name,$titles) && in_array($titles[$name],['on','off','1','0','true','false',true,false,0,1],true)) {
                    $groups['csgs_seo_link_editor'][$type][$field]=in_array($titles[$name],['on','1','true',true,1],true);
                }
            }
        }
        $formSanitizers = [
            'csgs_seo_link_editor' => static fn($v)=>$v,
            PublicationPolicy::OPTION => [$this->publication, 'sanitize'],
            Settings::OPTION => [$this->settings, 'sanitizeOptions'],
            Settings::TITLES => [$this->settings, 'sanitizeTitles'],
            Sitemap::OPTION => [$this->sitemap, 'sanitize'],
            Schema::OPTION => [$this->schema, 'sanitizeEntity'],
            BlockSettings::OPTION => [BlockSettings::class, 'sanitize'],
        ];
        $report = [];
        $plan = [];
        foreach ($groups as $option => $values) {
            $existing = get_option($option, []);
            if (!is_array($existing)) {
                throw new \RuntimeException("A opção local $option precisa de revisão antes da migração.");
            }
            if ($option === Settings::TITLES && array_key_exists('listings', $existing)) {
                unset($values['listings']);
            }
            $merged = $this->addMissing($existing, $values);
            if ($merged === $existing) {
                continue;
            }
            $report[$option] = array_keys($values);
            if ($withFingerprint) {
                $plan[$option] = [$existing, $merged];
            }
            if ($apply) {
                $original = get_option($option,null);
                ChangeJournal::watch(['option',$option], $original===null ? [] : [$existing]);
                $this->store($option, $merged, $formSanitizers[$option]);
            }
        }
        $result = ['applied' => $apply, 'groups' => (object) $report];
        return $withFingerprint ? $result + ['_fingerprint' => hash('sha256', serialize($plan))] : $result;
    }

    private function blockSettings(array $general): array
    {
        $toc = [];
        $title = $general['toc_block_title'] ?? null;
        if (is_string($title) && trim($title) !== '') {
            $toc['title'] = sanitize_text_field($title);
        }
        $list = match ($general['toc_block_list_style'] ?? null) {
            'ul' => 'unordered', 'ol' => 'ordered', 'div' => 'none', default => '',
        };
        if ($list !== '') {
            $toc['listStyle'] = $list;
        }
        if (is_array($general['toc_block_exclude_headings'] ?? null)) {
            $toc['excludeLevels'] = [];
            foreach ($general['toc_block_exclude_headings'] as $key => $value) {
                $level = is_string($key) && !empty($value) && $value !== 'off' ? $key : $value;
                if (is_string($level) && preg_match('/^h([1-6])$/iD', $level, $match)) {
                    $toc['excludeLevels'][] = (int) $match[1];
                }
            }
        }
        return $toc ? ['toc' => $toc + ['minLevel' => 1, 'maxLevel' => 6, 'titleWrapper' => 'h2']] : [];
    }

    private function store(string $option, array $merged, callable $formSanitizer): void
    {
        // The import already validates the selected fields. Form sanitizers interpret omitted
        // checkboxes as unchecked and would turn defaults off during a partial import.
        $hook = 'sanitize_option_' . $option;
        $priority = has_filter($hook, $formSanitizer);
        if ($priority !== false) {
            remove_filter($hook, $formSanitizer, $priority);
        }
        try {
            update_option($option, $merged, false);
            if (get_option($option) !== $merged) {
                throw new \RuntimeException("Falha ao salvar $option. Confira os grupos já processados ao repetir a migração.");
            }
        } finally {
            if ($priority !== false) {
                add_filter($hook, $formSanitizer, $priority);
            }
        }
    }

    private function entity(array $titles, array $general): array
    {
        $label = is_string($general['breadcrumbs_home_label'] ?? null)
            ? ['breadcrumb_home' => $general['breadcrumbs_home_label']] : [];
        $kind = $titles['knowledgegraph_type'] ?? '';
        if (!in_array($kind, ['person', 'company'], true)) {
            return $label ? array_intersect_key($this->schema->sanitizeEntity($label), $label) : [];
        }
        $business = $titles['local_business_type'] ?? '';
        $local = $kind === 'company' && is_string($business) && $business !== ''
            && $business !== 'Organization' && preg_match('/^[A-Za-z][A-Za-z0-9]*$/D', $business);
        $entity = ['enabled' => true, 'type' => $kind === 'person' ? 'Person' : ($local ? 'LocalBusiness' : 'Organization'),
            'local_graph' => (bool) $local, 'page_relationships' => 'page_types'];
        foreach (['site_name' => 'website_name', 'alternate' => 'website_alternate_name', 'name' => 'knowledgegraph_name',
            'description' => 'organization_description', 'logo' => 'knowledgegraph_logo', 'url' => 'url',
            'email' => 'email', 'about' => 'local_seo_about_page', 'contact' => 'local_seo_contact_page'] as $target => $source) {
            if (isset($titles[$source]) && is_scalar($titles[$source])) {
                $entity[$target] = (string) $titles[$source];
            }
        }
        if (empty($entity['site_name']) && !empty($entity['name'])) {
            $entity['site_name'] = $entity['name'];
        }
        foreach ((array)($titles['additional_info'] ?? []) as $row) {
            if (!is_array($row) || !is_string($row['value'] ?? null)) continue;
            $field = match ($row['type'] ?? '') {
                'legalName' => 'legal_name', 'vatID' => 'vat_id', default => null,
            };
            if ($field && trim($row['value']) !== '') $entity[$field] = trim($row['value']);
        }
        $profiles = [];
        foreach (['social_url_facebook','twitter_author_names','social_additional_profiles'] as $key) {
            if ($key === 'twitter_author_names') {
                $handle = $titles[$key] ?? '';
                if (is_string($handle) && preg_match('/^@?([A-Za-z0-9_]{1,15})$/D', trim($handle), $matches)) {
                    $profiles[] = 'https://twitter.com/' . $matches[1];
                }
                continue;
            }
            foreach ((array)($titles[$key] ?? []) as $line) {
                if (!is_string($line)) continue;
                foreach (preg_split('/\R/', $line) as $url) {
                    if ($url = Settings::url(trim($url))) $profiles[] = $url;
                }
            }
        }
        if ($profiles) $entity['same_as'] = array_values(array_unique($profiles));
        if (!empty($entity['logo'])) {
            $props = SocialImage::properties($entity['logo']);
            foreach (['width','height'] as $key) {
                if (!empty($props[$key])) $entity['logo_'.$key] = (int)$props[$key];
            }
        }
        $entity += $label;
        $address = $titles['local_address'] ?? [];
        if ($local && is_array($address)) {
            foreach (['street' => 'streetAddress', 'city' => 'addressLocality', 'region' => 'addressRegion',
                'postal' => 'postalCode', 'country' => 'addressCountry'] as $target => $source) {
                if (is_string($address[$source] ?? null)) {
                    $entity[$target] = $address[$source];
                }
            }
        }
        $geo = $titles['geo'] ?? null;
        if ($local && is_string($geo) && strlen($geo) < 100 && substr_count($geo, ',') === 1) {
            [$latitude, $longitude] = array_map('trim', explode(',', $geo));
            if (Schema::coordinate($latitude, 90) !== null && Schema::coordinate($longitude, 180) !== null) {
                $entity['latitude'] = $latitude;
                $entity['longitude'] = $longitude;
            }
        }
        $numbers = $titles['phone_numbers'] ?? [];
        if ($local && is_array($numbers) && is_array($numbers[0] ?? null) && is_string($numbers[0]['number'] ?? null)) {
            $entity['telephone'] = $numbers[0]['number'];
        }
        $hours = $titles['opening_hours'] ?? [];
        if ($local && is_array($hours)) {
            $days = ['Monday' => 'Mo', 'Tuesday' => 'Tu', 'Wednesday' => 'We', 'Thursday' => 'Th',
                'Friday' => 'Fr', 'Saturday' => 'Sa', 'Sunday' => 'Su'];
            $opening = [];
            foreach (array_slice($hours, 0, 100) as $entry) {
                $day = is_array($entry) ? ($entry['day'] ?? null) : null;
                $time = is_array($entry) ? ($entry['time'] ?? null) : null;
                if (is_string($day) && isset($days[$day]) && is_string($time)
                    && preg_match('/^(?:[01]\\d|2[0-3]):[0-5]\\d-(?:(?:[01]\\d|2[0-3]):[0-5]\\d|24:00)$/D', $time)) {
                    $opening[] = $days[$day] . ' ' . $time;
                }
            }
            if ($opening) {
                $entity['opening_hours'] = $opening;
            }
        }
        return array_intersect_key($this->schema->sanitizeEntity($entity), $entity);
    }

    private function fields(array $source, string $prefix): array
    {
        $fields = [];
        foreach (['title', 'description'] as $key) {
            if (is_string($source[$prefix . '_' . $key] ?? null)) {
                $fields[$key] = $source[$prefix . '_' . $key];
            }
        }
        $robots = $source[$prefix . '_robots'] ?? [];
        if (is_array($robots)) {
            foreach (['index' => 'noindex', 'follow' => 'nofollow'] as $key => $negative) {
                if (in_array($negative, $robots, true)) {
                    $fields[$key] = $negative;
                } elseif (in_array($key, $robots, true)) {
                    $fields[$key] = $key;
                }
            }
            foreach (Settings::ROBOTS as $key) {
                if (in_array($key, $robots, true)) {
                    $fields[$key] = '1';
                }
            }
        }
        $limits = $source[$prefix . '_advanced_robots'] ?? null;
        return is_array($limits) ? $fields + array_intersect_key($limits, array_flip(Settings::ROBOTS_LIMITS)) : $fields;
    }

    private function switches(array $source, array $keys): array
    {
        $result = [];
        foreach ($keys as $key => $legacy) {
            $value = $source[$legacy] ?? null;
            if (in_array($value, ['on', 'off', '1', '0', true, false, 1, 0], true)) {
                $result[$key] = in_array($value, ['on', '1', true, 1], true);
            }
        }
        return $result;
    }

    private function source(string $family): array
    {
        if ($this->file!==null) return $this->file[$family]??[];
        global $wpdb;
        $raw = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM $wpdb->options WHERE option_name=%s AND LENGTH(option_value) <= 1048576",
            'rank-math-options-' . $family,
        ));
        $value = is_string($raw) && is_serialized($raw)
            ? @unserialize($raw, ['allowed_classes' => false, 'max_depth' => 12]) : [];
        return is_array($value) ? $value : [];
    }

    private function onlyValid(array $requested, array $result): array
    {
        $selected = array_intersect_key($result, $requested);
        foreach ($selected as $key => $value) {
            if (is_array($value) && is_array($requested[$key])) {
                $selected[$key] = $this->onlyValid($requested[$key], $value);
            }
        }
        return array_filter($selected, static fn (mixed $value): bool => $value !== []);
    }

    private function addMissing(array $existing, array $values): array
    {
        foreach ($values as $key => $value) {
            if (!array_key_exists($key, $existing)) {
                $existing[$key] = $value;
            } elseif (is_array($existing[$key]) && is_array($value) && !array_is_list($value)) {
                $existing[$key] = $this->addMissing($existing[$key], $value);
            }
        }
        return $existing;
    }
}
