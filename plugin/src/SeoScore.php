<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;

final class SeoScore
{
    public const CALCULATED = '_csgs_seo_calculated_score';
    private const REVISION = 'rank-math-1.0.283-csgs2';

    public function __construct(
        private readonly Settings $settings,
        private readonly Metadata $metadata,
        private readonly Schema $schema,
    ) {
    }

    public function register(): void
    {
        add_action('wp_ajax_csgs_seo_score_data', [$this, 'data']);
        add_action('wp_ajax_csgs_seo_score_save', [$this, 'save']);
    }

    public static function enqueue(): void
    {
        $plugin = dirname(__DIR__) . '/seo-maxxing.php';
        wp_enqueue_script('csgs-seo-score-engine', plugins_url('assets/vendor/rank-math-deterministic.js', $plugin),
            ['lodash', 'wp-autop', 'wp-hooks', 'wp-i18n', 'wp-url', 'wp-wordcount'], '1.0.283-csgs1', true);
        wp_enqueue_script('csgs-seo-score', plugins_url('assets/seo-score.js', $plugin), ['csgs-seo-score-engine'], (string) filemtime(dirname($plugin) . '/assets/seo-score.js'), true);
    }

    public static function panel(WP_Post $post): void
    {
        printf('<section data-csgs-score data-post="%d" data-nonce="%s" data-endpoint="%s"><h3>Análise SEO do conteúdo</h3>',
            $post->ID, esc_attr(wp_create_nonce('csgs_seo_score_' . $post->ID)), esc_url(admin_url('admin-ajax.php')));
        $saved = (new Settings())->post($post->ID)['legacy_score'] ?? null;
        if (is_int($saved)) {
            printf('<p>Nota histórica do Rank Math <strong>%d/100</strong></p>', $saved);
        }
        echo '<p><button type="button" class="button" data-score-run>Calcular nota SEO</button> ';
        echo '<span role="status" data-score-status></span></p><div data-score-results></div></section>';
    }

    public function data(): void
    {
        $post = $this->authorizedPost();
        $id = $post->ID;
        $batch = ($_POST['saved_document'] ?? '') === '1';
        if ($batch && !EditorialChanges::editable($id)) {
            wp_send_json_error(['message' => 'Conteúdo indisponível para recálculo.'], 403);
        }
        $input = !$batch && is_array($_POST['fields'] ?? null) ? wp_unslash($_POST['fields']) : [];
        $fields = $this->settings->sanitizeFields($input);
        $draft = clone $post;
        if (!$batch && is_string($_POST['document_title'] ?? null)) {
            $draft->post_title = sanitize_text_field(wp_unslash($_POST['document_title']));
        }
        $slug = $_POST['document_slug'] ?? null;
        if (!$batch && is_string($slug) && ($draftSlug = sanitize_title(wp_unslash($slug)))) {
            $draft->post_name = $draftSlug;
        }
        $effective = $fields + array_diff_key($this->settings->post($id), $input);
        $seo = $this->metadata->editorial($draft, $effective);
        $keywords = $effective['focus_keyword'] ?? '';
        $terms = array_map('trim', explode(',', $keywords));
        $terms = $terms[0] === '' ? [] : array_values(array_filter($terms, static fn (string $term): bool => $term !== ''));
        $builder = self::usesElementor($id);
        if ($batch && ($builder || !$terms || strlen($post->post_content) > MB_IN_BYTES)) {
            $message = $builder ? 'Abra a prévia do Elementor para analisar os widgets deste conteúdo.'
                : (!$terms ? 'Sem palavra-chave principal.' : 'O conteúdo excede o tamanho aceito para análise.');
            wp_send_json_error(['message' => $message], 422);
        }
        if (count($terms) > 50) {
            wp_send_json_error(['message' => 'Use até 50 palavras-chave por análise.'], 400);
        }
        $reading = $this->settings->readingPages();
        $policy = (new PublicationPolicy())->options();
        $domains = static fn (string $key): array => preg_split('/[\s,]+/', trim($policy[$key] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $woocommerce = $post->post_type === 'product' && class_exists('WooCommerce');
        $shop = $woocommerce || ($post->post_type === 'download' && defined('EDD_VERSION'));
        $schemas = [];
        if ($shop) {
            foreach ($this->schema->matching($post) as $model) {
                if ($model['type'] === 'Product') {
                    $schemas[] = ['@type' => 'Product'];
                }
            }
        }
        $thumbnail = get_post_thumbnail_id($id);
        $locale = get_locale();
        $language = explode('_', $locale, 2)[0];
        $diacritics = in_array($language, ['de', 'ru'], true) ? $language : 'en';
        // Rank Math Free 1.0.283, GPL-3.0-or-later. Unsupported languages have no power-word test.
        $words = dirname(__DIR__) . '/assets/vendor/powerwords/' . sanitize_key($language) . '.php';
        $toc = defined('ELEMENTOR_PRO_VERSION') || is_plugin_active('wp-shortcode/wp-shortcode.php')
            || is_plugin_active('wp-shortcode-pro/wp-shortcode-pro.php');
        wp_send_json_success([
            'title' => $seo['title'] ?: $draft->post_title,
            'description' => $seo['description'],
            'keywords' => $terms,
            'keywordIsNew' => !$terms || $this->keywordIsNew($id, $terms[0]),
            'localeFull' => $locale,
            'powerWords' => is_file($words) ? array_map('strtolower', require $words) : [],
            'diacritics' => require dirname(__DIR__) . '/assets/vendor/diacritics/' . $diacritics . '.php',
            'parentDomain' => (string) wp_parse_url(home_url(), PHP_URL_HOST),
            'noFollowExternalLinks' => !empty($policy['nofollow_external_links']),
            'noFollowDomains' => $domains('nofollow_domains'),
            'noFollowExcludeDomains' => $domains('nofollow_exclude_domains'),
            'context' => array_search($id, $reading, true) ?: '',
            'postType' => $post->post_type,
            'builder' => $builder,
            'shop' => $shop,
            'woo' => $woocommerce,
            'reviews' => $woocommerce && comments_open($id),
            'schemas' => $schemas,
            'url' => get_permalink($draft) ?: '',
            'slug' => rawurldecode($draft->post_name),
            'thumbnail' => get_the_post_thumbnail_url($id) ?: '',
            'thumbnailAlt' => $thumbnail ? (string) get_post_meta($thumbnail, '_wp_attachment_image_alt', true) : '',
            'content' => strlen($post->post_content) > MB_IN_BYTES ? null
                : ($batch && has_blocks($post) ? $post->post_content : wpautop($post->post_content)),
            'toc' => $toc,
            'snapshot' => $batch ? $this->proof($post, $this->signature($post, $seo)) : '',
        ]);
    }

    public function save(): void
    {
        $post = $this->authorizedPost();
        if (!EditorialChanges::editable($post->ID)) {
            wp_send_json_error(['message' => 'Conteúdo indisponível para recálculo.'], 403);
        }
        $score = filter_var($_POST['score'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100]]);
        $snapshot = $_POST['snapshot'] ?? null;
        $signature = $this->signature($post);
        $keyword = explode(',', $this->settings->post($post->ID)['focus_keyword'] ?? '', 2)[0];
        if ($score === false || trim($keyword) === '' || self::usesElementor($post->ID) || strlen($post->post_content) > MB_IN_BYTES
            || !is_string($snapshot) || !hash_equals($this->proof($post, $signature), $snapshot)) {
            wp_send_json_error(['message' => 'A análise expirou ou o conteúdo foi alterado. Recalcule a nota.'], 409);
        }
        $record = ['score' => $score, 'signature' => $signature];
        if (!update_post_meta($post->ID, self::CALCULATED, $record) && get_post_meta($post->ID, self::CALCULATED, true) !== $record) {
            wp_send_json_error(['message' => 'Não foi possível gravar a nota.'], 500);
        }
        wp_send_json_success(['score' => $score]);
    }

    public function isCurrent(WP_Post $post, array $record): bool
    {
        return !self::usesElementor($post->ID) && ($record['signature'] ?? '') === $this->signature($post);
    }

    private function authorizedPost(): WP_Post
    {
        $id = filter_var($_POST['post_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $post = $id ? get_post($id) : null;
        if (!$post instanceof WP_Post || !in_array($post->post_type, Settings::types(), true) || !current_user_can('edit_post', $id)) {
            wp_send_json_error(['message' => 'Conteúdo indisponível para análise.'], 403);
        }
        check_ajax_referer('csgs_seo_score_' . $id);
        return $post;
    }

    private function signature(WP_Post $post, ?array $seo = null): string
    {
        $seo ??= $this->metadata->editorial($post);
        $thumbnail = get_post_thumbnail_id($post);
        $policy = (new PublicationPolicy())->options();
        return hash('sha256', serialize([self::REVISION, $post->post_content, $post->post_title,
            $post->post_name, $post->post_type, $post->post_status, get_permalink($post), get_locale(), $this->settings->readingPages(),
            $seo['title'], $seo['description'], $this->settings->post($post->ID)['focus_keyword'] ?? '',
            $policy['nofollow_external_links'] ?? '', $policy['nofollow_domains'] ?? '', $policy['nofollow_exclude_domains'] ?? '',
            $thumbnail, $thumbnail ? get_post_meta($thumbnail, '_wp_attachment_image_alt', true) : '',
            get_the_post_thumbnail_url($post), get_option('active_plugins'), get_site_option('active_sitewide_plugins'),
            $post->post_type === 'product' && class_exists('WooCommerce') ? comments_open($post) : false,
            in_array($post->post_type, ['product', 'download'], true) ? $this->schema->matching($post) : [],
        ]));
    }

    private function proof(WP_Post $post, string $signature): string
    {
        return hash_hmac('sha256', $post->ID . '|' . get_current_user_id() . '|' . $signature, wp_salt('nonce'));
    }

    private static function usesElementor(int $id): bool
    {
        return get_post_meta($id, '_elementor_edit_mode', true) === 'builder';
    }

    private function keywordIsNew(int $id, string $keyword): bool
    {
        global $wpdb;
        $candidates = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID FROM %i p INNER JOIN %i m ON m.post_id=p.ID
             WHERE p.post_status='publish' AND p.ID<>%d AND m.meta_key IN (%s, %s) AND m.meta_value LIKE %s",
            $wpdb->posts, $wpdb->postmeta, $id, Settings::META, 'rank_math_focus_keyword', '%' . $wpdb->esc_like($keyword) . '%',
        ));
        $normalized = static fn (string $text): string => strtolower(remove_accents(trim($text)));
        foreach ($candidates ?: [] as $candidate) {
            $fields = $this->settings->post((int) $candidate);
            $term = $fields['focus_keyword'] ?? get_post_meta($candidate, 'rank_math_focus_keyword', true);
            if (is_string($term) && $normalized(explode(',', $term, 2)[0]) === $normalized($keyword)) {
                return false;
            }
        }
        return true;
    }
}
