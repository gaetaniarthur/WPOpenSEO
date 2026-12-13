<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Block;
use WP_HTML_Processor;
use WP_HTML_Tag_Processor;
use WP_Post;

final class AutoLinks
{
    public const OPTION = 'csgs_seo_autolinks';
    public const DISABLED = '_csgs_seo_autolinks_disabled';
    private const HEADINGS = ['H1', 'H2', 'H3', 'H4', 'H5', 'H6'];
    public const PREVIEW = 'csgs_autolink_preview';
    private const SKIP = [
        'A', 'BUTTON', 'CODE', 'FORM', 'KBD', 'LABEL', 'MATH', 'NAV',
        'NOSCRIPT', 'OPTION', 'PRE', 'SAMP', 'SCRIPT', 'SELECT', 'STYLE', 'SVG', 'TEMPLATE', 'TEXTAREA',
    ];
    private int $previewId = 0;

    public function register(): void
    {
        add_action('template_redirect', [$this, 'preparePreview'], 0);
        add_filter('the_content', [$this, 'render'], 100);
        add_filter('render_block_core/post-content', [$this, 'renderBlock'], 100, 3);
    }

    public static function options(?array $stored=null): array
    {
        $stored ??= get_option(self::OPTION, []);
        return array_replace(['enabled' => false, 'limit' => 3, 'excluded' => [], 'maps' => [], 'types' => [],
            'term_ids' => [], 'classes' => [], 'headings' => false, 'case_sensitive' => false, 'partial' => false],
            is_array($stored) ? $stored : []);
    }

    public static function disabled(int $id): bool
    {
        $key = metadata_exists('post', $id, self::DISABLED) ? self::DISABLED : 'rank_math_auto_linking_disabled';
        return in_array(get_post_meta($id, $key, true), ['1',1,true,'on','true'],true);
    }

    public function excluded(int $id, array $options): bool
    {
        $type = get_post_type($id);
        if (in_array($id, $options['excluded'], true) || in_array($type, $options['types'], true) || self::disabled($id)) {
            return true;
        }
        if ($options['term_ids']) {
            foreach (get_object_taxonomies($type) as $taxonomy) {
                if (has_term($options['term_ids'], $taxonomy, $id)) {
                    return true;
                }
            }
        }
        return false;
    }

    public static function publicPost(int $id): ?WP_Post
    {
        $post = $id > 0 ? get_post($id) : null;
        return $post instanceof WP_Post && $post->post_status === 'publish' && $post->post_password === ''
            && in_array($post->post_type, Settings::types(), true) ? $post : null;
    }

    public static function destinationKey(string $url): string
    {
        $url = wp_parse_url($url);
        $home = wp_parse_url(home_url('/'));
        if (!is_array($url) || !is_array($home) || empty($url['host']) || empty($home['host'])
            || isset($url['user']) || isset($url['pass']) || ($url['scheme'] ?? '') !== ($home['scheme'] ?? '')
            || strcasecmp($url['host'], $home['host']) !== 0) {
            return '';
        }
        $defaultPort = $home['scheme'] === 'https' ? 443 : 80;
        if (($url['port'] ?? $defaultPort) !== ($home['port'] ?? $defaultPort)) {
            return '';
        }
        $path = rtrim($url['path'] ?? '/', '/');
        $query = $url['query'] ?? '';
        if (preg_match('/(?:^|&)((?:p|page_id|attachment_id)=\d+)(?:&|$)/', $query, $match)) {
            return $path . '?' . $match[1];
        }
        return $path ?: '/';
    }

    public function preparePreview(): void
    {
        if (!isset($_GET[self::PREVIEW])) {
            return;
        }
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        nocache_headers();
        $nonce = is_string($_GET[self::PREVIEW]) ? wp_unslash($_GET[self::PREVIEW]) : '';
        $id = get_queried_object_id();
        if (!is_singular() || !current_user_can('seo_maxxing_links') || !current_user_can('edit_post', $id)
            || !wp_verify_nonce($nonce, self::PREVIEW . '_' . $id) || !self::publicPost($id)) {
            wp_die('Prévia de links automáticos indisponível.', '', ['response' => 403]);
        }
        $this->previewId = $id;
    }

    public function render(string $html): string
    {
        global $wp_current_filter;
        $id = get_queried_object_id();
        if (!in_the_loop() || $id !== get_the_ID() || doing_filter('get_the_excerpt')
            || count(array_keys($wp_current_filter, 'the_content', true)) > 1) {
            return $html;
        }
        return $this->renderForPost($html, $id);
    }

    public function renderBlock(string $html, array $_block, WP_Block $instance): string
    {
        $id = get_queried_object_id();
        if (in_the_loop() || isset($instance->context['queryId']) || $id !== (int) ($instance->context['postId'] ?? 0)) {
            return $html;
        }
        return $this->renderForPost($html, $id);
    }

    private function renderForPost(string $html, int $id): string
    {
        if (!is_singular() || !is_main_query() || is_feed() || is_embed() || is_preview()) {
            return $html;
        }
        $preview = $id === $this->previewId;
        $options = self::options();
        $dynamic=class_exists(KeywordMaps::class)?KeywordMaps::dynamic():[];
        if ((!$preview && !$options['enabled'] && !$dynamic) || !self::publicPost($id)) {
            return $html;
        }
        $count = 0;
        if (($preview || $options['enabled']) && $options['maps'] && !$this->excluded($id, $options)) {
            $options['maps']=class_exists(KeywordMaps::class)?KeywordMaps::legacyMaps($options['maps']):$options['maps'];
            [$html, $count] = $this->insert($html, $id, $options, $preview);
        }
        foreach ($dynamic as $map) {
            if ($count>=(int)$options['limit']) {
                break;
            }
            $rule=KeywordMaps::options($map);
            if (!$this->excluded($id,$rule)) {
                $rule['limit']=min($rule['limit'],(int)$options['limit']-$count);
                [$html,$made]=$this->insert($html,$id,$rule,$preview);
                $count+=$made;
            }
        }
        if ($preview) {
            $label = $count === 1 ? '1 link automático' : $count . ' links automáticos';
            return '<aside class="csgs-seo-autolink-preview" style="padding:.75em;border:2px solid currentColor">'
                . '<strong>Prévia de links automáticos</strong> · ' . esc_html($label)
                . '</aside>' . $html;
        }
        return $html;
    }

    public function insert(string $html, int $source, array $options, bool $preview): array
    {
        $limit = (int) $options['limit'];
        $maps = $options['maps'];
        $skip = $options['headings'] ? self::SKIP : [...self::SKIP, ...self::HEADINGS];
        $allowed = $options['headings'] ? ['P', 'LI', ...self::HEADINGS] : ['P', 'LI'];
        $base = get_permalink($source);
        if (!$base || $limit < 1 || $html === '' || !method_exists(WP_HTML_Processor::class, 'set_modifiable_text')) {
            return [$html, 0];
        }
        $linked = [];
        $scanner = new WP_HTML_Tag_Processor($html);
        while ($scanner->next_tag('A')) {
            $href = $scanner->get_attribute('href');
            if (is_string($href)) {
                $absolute=LinkExtractor::absoluteUrl($href,$base);
                $linked[self::destinationKey($absolute) ?: $absolute] = true;
            }
        }
        $terms = [];
        $urls = [];
        foreach ($maps as $map) {
            $id = (int) $map['id'];
            if ($id === $source || ($id>0 && !self::publicPost($id))) {
                continue;
            }
            $url = esc_url($id>0 ? (string)get_permalink($id) : (string)($map['url']??''),['http','https']);
            $plain=html_entity_decode($url,ENT_QUOTES,'UTF-8');
            $key = self::destinationKey($plain) ?: $plain;
            if ($key === '' || isset($linked[$key])) {
                continue;
            }
            $urls[$id] = $url;
            foreach ($map['terms'] as $term) {
                $terms[] = [$term, $id];
            }
        }
        if (!$terms) {
            return [$html, 0];
        }
        usort($terms, static fn (array $a, array $b): int => strlen($b[0]) <=> strlen($a[0]));
        $pattern = $this->pattern($terms, $urls, $options);
        $processor = WP_HTML_Processor::create_fragment($html);
        if (!$processor) {
            return [$html, 0];
        }
        $replacements = [];
        $prefix = null;
        $skipDepth = null;
        while ($pattern && count($replacements) < $limit && $processor->next_token()) {
            $depth = $processor->get_current_depth();
            if ($skipDepth !== null) {
                if ($depth > $skipDepth) {
                    continue;
                }
                $skipDepth = null;
            }
            if ($processor->get_tag() && !$processor->is_tag_closer()) {
                if (in_array($processor->get_tag(), $skip, true)
                    || ($options['classes'] && array_intersect($options['classes'], iterator_to_array($processor->class_list())))
                    || $processor->get_attribute('hidden') !== null
                    || $processor->get_attribute('aria-hidden') === 'true'
                    || $processor->has_class('csgs-seo-no-autolink')) {
                    $skipDepth = $depth;
                }
                continue;
            }
            if ($processor->get_token_type() !== '#text') {
                continue;
            }
            $parents = $processor->get_breadcrumbs();
            if (!array_intersect($allowed, $parents) || array_intersect($skip, $parents)) {
                continue;
            }
            $content = $processor->get_modifiable_text();
            $offset = 0;
            $updated = '';
            while ($pattern && count($replacements) < $limit
                && preg_match($pattern, $content, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
                [$text, $position] = $match[0];
                $id = (int) $match['MARK'];
                $prefix ??= 'CSGSAUTOLINK' . wp_generate_uuid4() . '-';
                $marker = $prefix . count($replacements) . 'END';
                $anchor = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $replacements[$marker] = '<a href="' . $urls[$id] . '">'
                    . ($preview ? '<mark>' . $anchor . '</mark>' : $anchor) . '</a>';
                $updated .= substr($content, $offset, $position - $offset) . $marker;
                $offset = $position + strlen($text);
                if (empty($options['repeat'])) {
                    unset($urls[$id]);
                }
                $pattern = $this->pattern($terms, $urls, $options);
            }
            if ($updated !== '' && !$processor->set_modifiable_text($updated . substr($content, $offset))) {
                return [$html, 0];
            }
        }
        if (!$replacements || $processor->get_last_error() !== null || $processor->paused_at_incomplete_token()) {
            return [$html, 0];
        }
        return [strtr($processor->get_updated_html(), $replacements), count($replacements)];
    }

    private function pattern(array $terms, array $urls, array $options): string
    {
        $branches = [];
        foreach ($terms as [$term, $id]) {
            if (isset($urls[$id])) {
                $branches[] = str_replace(' ', '\s+', preg_quote($term, '~')) . '(*MARK:' . $id . ')';
            }
        }
        $pattern = '(?:' . implode('|', $branches) . ')';
        if (!$options['partial']) {
            $pattern = '(?<![\p{L}\p{M}\p{N}_])' . $pattern . '(?![\p{L}\p{M}\p{N}_])';
        }
        return $branches ? '~' . $pattern . '~u' . ($options['case_sensitive'] ? '' : 'i') : '';
    }
}
