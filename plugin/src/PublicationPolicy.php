<?php

declare(strict_types=1);

namespace Csgs\Seo;

require_once __DIR__.'/ArchiveLinks.php';

use WP_HTML_Tag_Processor;
use WP_Post;

final class PublicationPolicy
{
    public const PAGE = 'csgs-seo-publication';
    public const OPTION = 'csgs_seo_publication';
    public const SWITCHES = [
        'add_img_alt' => 'Adicionar atributos ALT ausentes',
        'add_img_title' => 'Adicionar atributos TITLE ausentes',
        'add_img_caption' => 'Adicionar legendas ausentes',
        'add_img_description' => 'Adicionar descrições ausentes',
        'new_window_external_links' => 'Abrir links externos em nova aba/janela',
        'nofollow_external_links' => 'Nofollow para links externos',
        'nofollow_image_links' => 'Nofollow para links de arquivos de imagem',
        'attachment_redirect_urls' => 'Redirecionar anexos',
    ];
    public const MEDIA=[
        'add_avatar_alt'=>'Gerar ALT de avatares pelo nome público',
        'fill_empty_alt'=>'Preencher também ALT vazio em imagens sem indicação decorativa',
        'block_captions_only'=>'Adicionar legendas apenas às figuras dos blocos de imagem',
    ];
    public const FORMATS = ['alt', 'title', 'caption', 'description'];
    public const CASES = ['' => 'Manter como está', 'titlecase' => 'Iniciais maiúsculas',
        'sentencecase' => 'Início da frase em maiúscula', 'lowercase' => 'Minúsculas', 'uppercase' => 'Maiúsculas'];
    public const BREADCRUMBS = [
        'breadcrumb_enabled' => 'Ativar trilhas no Schema do site',
        'breadcrumb_hide_home' => 'Ocultar link da página inicial',
        'breadcrumb_blog_page' => 'Mostrar página do blog',
        'breadcrumb_ancestor_categories' => 'Mostrar categorias ancestrais',
        'breadcrumb_hide_title' => 'Ocultar o título atual na trilha visível de páginas e posts',
    ];
    public const TEXTS = [
        'nofollow_domains' => 'Domínios Nofollow',
        'nofollow_exclude_domains' => 'Domínios excluídos do Nofollow',
        'affiliate_link_prefixes' => 'Prefixos de links de afiliados',
        'attachment_redirect_default' => 'Redirecionar anexos órfãos',
    ];

    public function options(): array
    {
        $options = get_option(self::OPTION, []);
        return is_array($options) ? $options : [];
    }

    public function sanitize(mixed $input): array
    {
        $input = is_array($input) ? $input : [];
        // The Rank Math option file encodes checkboxes as 'on'. Native forms send '1'.
        if (($input['add_img_alt']??'')==='on') $input+=['fill_empty_alt'=>true];
        if (($input['add_img_caption']??'')==='on') $input+=['block_captions_only'=>true];
        $options = ArchiveLinks::options($input);
        foreach (self::SWITCHES + self::MEDIA + self::BREADCRUMBS as $key => $label) {
            $options[$key] = in_array($input[$key] ?? false, [true, '1', 'on'], true);
        }
        foreach (self::FORMATS as $field) {
            $key = "img_{$field}_format";
            $options[$key] = is_string($input[$key] ?? null) ? sanitize_text_field($input[$key]) : '%title%';
            $key = "img_{$field}_change_case";
            $mode = $input[$key] ?? '';
            $options[$key] = is_string($mode) && isset(self::CASES[$mode]) ? $mode : '';
            $key = "img_{$field}_replacements";
            $options[$key] = is_string($input[$key] ?? null) ? sanitize_textarea_field(substr($input[$key], 0, 4096)) : '';
        }
        foreach (['nofollow_domains', 'nofollow_exclude_domains', 'affiliate_link_prefixes'] as $key) {
            $options[$key] = is_string($input[$key] ?? null) ? sanitize_textarea_field(substr($input[$key], 0, 8192)) : '';
        }
        $options['attachment_redirect_default'] = Settings::url($input['attachment_redirect_default'] ?? '');
        $robots = $input['robots_txt_content'] ?? '';
        $options['robots_txt_content'] = is_string($robots)
            ? trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', wp_check_invalid_utf8(substr($robots, 0, 32768))) ?? '') : '';
        $options['breadcrumb_separator'] = is_string($input['breadcrumb_separator'] ?? null)
            ? sanitize_text_field(substr($input['breadcrumb_separator'], 0, 40)) : '';
        $options['breadcrumb_home_link'] = Settings::url($input['breadcrumb_home_link'] ?? '');
        $options['breadcrumb_prefix'] = is_string($input['breadcrumb_prefix'] ?? null)
            ? sanitize_text_field(substr($input['breadcrumb_prefix'], 0, 255)) : '';
        return $options;
    }

    public function register(): void
    {
        $settings = $this->options();
        ArchiveLinks::register($settings);
        $imageRules = [];
        foreach (self::FORMATS as $field) {
            $imageRules[] = $settings["img_{$field}_change_case"] ?? '';
            $imageRules[] = $settings["img_{$field}_replacements"] ?? '';
        }
        if (array_filter($imageRules) || array_filter(array_intersect_key($settings, self::SWITCHES)) || !empty($settings['affiliate_link_prefixes'])) {
            add_filter('the_content', fn (string $html): string => $this->content($html, $settings), 40);
            add_filter('elementor/frontend/the_content', fn (string $html): string =>
                doing_filter('the_content') ? $html : $this->content($html, $settings), 20);
        }
        if (!empty($settings['add_img_alt'])||!empty($settings['add_img_title'])||array_filter($imageRules)) {
            add_filter('post_thumbnail_html',fn($html,$id)=>$this->content((string)$html,$settings,get_post($id),true),30,2);
            add_filter('woocommerce_single_product_image_thumbnail_html',fn($html)=>$this->content((string)$html,$settings,get_post(),true),30);
        }
        if (!empty($settings['add_avatar_alt'])) {
            add_filter('get_avatar',static function($html,$user) {
                if (!is_string($html)||is_admin()) return $html;
                $tag=new \WP_HTML_Tag_Processor($html);
                if (!$tag->next_tag('IMG') || (string)$tag->get_attribute('alt')!==''
                    || $tag->get_attribute('aria-hidden')==='true' || in_array($tag->get_attribute('role'),['none','presentation'],true)) return $html;
                $profile=match(true) {
                    $user instanceof \WP_User=>$user,
                    $user instanceof \WP_Post=>get_userdata((int)$user->post_author),
                    $user instanceof \WP_Comment && $user->user_id=>get_userdata((int)$user->user_id),
                    is_numeric($user)=>get_userdata((int)$user),
                    default=>false,
                };
                $name=$profile?$profile->display_name:($user instanceof \WP_Comment?$user->comment_author:'');
                if (!$name || is_email($name)) return $html;
                $tag->set_attribute('alt','Avatar de '.wp_strip_all_tags($name));
                return $tag->get_updated_html();
            },99,2);
        }
        if (!empty($settings['attachment_redirect_urls'])) {
            add_action('template_redirect', fn () => $this->attachment($settings), 3);
        }
        if (!empty($settings['robots_txt_content'])) {
            add_filter('robots_txt', static fn (string $text, bool $public): string =>
                $public ? $settings['robots_txt_content'] . "\n" : $text, 9, 2);
        }
    }

    public function content(string $html, array $settings, ?WP_Post $context=null,bool $imageOnly=false): string
    {
        if (is_admin() || is_preview() || is_feed()) {
            return $html;
        }
        $post = $context??get_post();
        $counters = [];
        if ($post instanceof WP_Post && $post->post_type === 'attachment' && !empty($settings['add_img_description'])
            && trim(wp_strip_all_tags($html)) === '') {
            $html .= esc_html($this->format('description', $settings, $post, '', $counters));
        } elseif ($post instanceof WP_Post && $post->post_type === 'attachment' && trim($html) !== '') {
            $html = $this->formatPlainText('description', $settings, $html);
        }
        if (stripos($html, '<img') === false && stripos($html, '<a') === false) {
            return $html;
        }
        $tags = new WP_HTML_Tag_Processor($html);
        $home = wp_parse_url(home_url('/'), PHP_URL_HOST);
        $include = $this->lines($settings['nofollow_domains'] ?? '');
        $exclude = $this->lines($settings['nofollow_exclude_domains'] ?? '');
        $affiliate = $this->lines($settings['affiliate_link_prefixes'] ?? '');
        while ($tags->next_tag()) {
            if (!$imageOnly && $tags->get_tag() === 'A') {
                $this->link($tags, (string) $home, $settings, $include, $exclude, $affiliate);
            }
            if ($tags->get_tag() !== 'IMG' || !$post instanceof WP_Post) {
                continue;
            }
            $src = $this->imageSource($tags);
            foreach (['alt', 'title'] as $field) {
                $current = $tags->get_attribute($field);
                $value = match (true) {
                    ($current === null || ($field==='alt' && $current==='' && !empty($settings['fill_empty_alt'])
                        && $tags->get_attribute('aria-hidden')!=='true' && !in_array($tags->get_attribute('role'),['none','presentation'],true)))
                        && !empty($settings['add_img_' . $field]) => $this->format($field, $settings, $post, $src, $counters),
                    is_string($current) && $current !== '' => $this->transform($field, $settings, $current),
                    default => $current,
                };
                if (is_string($value) && ($value !== '' || is_string($current)) && $value !== $current) {
                    $tags->set_attribute($field, $value);
                }
            }
        }
        $html = $tags->get_updated_html();
        if ($imageOnly || (empty($settings['add_img_caption']) && empty($settings['img_caption_change_case']) && empty($settings['img_caption_replacements']))
            || !$post instanceof WP_Post || stripos($html, '<figure') === false) {
            return $html;
        }
        $figures = '~(?:<!--.*?(?:-->|$)|<(script|style|textarea|title)\b[^>]*>.*?(?:</\1\s*>|$))(*SKIP)(*F)'
            . '|<figure\b[^>]*>(?:(?!</?figure\b).)*</figure\s*>~is';
        return preg_replace_callback($figures, function (array $match) use ($settings, $post, &$counters): string {
            $figure = new WP_HTML_Tag_Processor($match[0]);
            if (!empty($settings['block_captions_only']) && (!$figure->next_tag('FIGURE') || !$figure->has_class('wp-block-image'))) return $match[0];
            if (!$figure->next_tag('IMG')) {
                return $match[0];
            }
            $src = $this->imageSource($figure);
            $figure = new WP_HTML_Tag_Processor($match[0]);
            if ($figure->next_tag('FIGCAPTION')) {
                return preg_replace_callback('~(<figcaption\b[^>]*>)([^<]*)(</figcaption\s*>)~i',
                    fn (array $parts): string => $parts[1] . $this->formatPlainText('caption', $settings, $parts[2]) . $parts[3],
                    $match[0], 1,
                ) ?? $match[0];
            }
            if (empty($settings['add_img_caption'])) {
                return $match[0];
            }
            $caption = $this->format('caption', $settings, $post, $src, $counters);
            $closing = strripos($match[0], '</figure');
            return $caption === '' || $closing === false ? $match[0] : substr_replace(
                $match[0], '<figcaption>' . esc_html($caption) . '</figcaption>', $closing, 0,
            );
        }, $html) ?? $html;
    }

    private function link(WP_HTML_Tag_Processor $tags, string $home, array $settings, array $include, array $exclude, array $affiliate): void
    {
        $href = $tags->get_attribute('href');
        if (!is_string($href) || $href === '') {
            return;
        }
        $url = wp_parse_url($href);
        if (!$url || (isset($url['scheme']) && !in_array(strtolower($url['scheme']), ['http', 'https'], true))) {
            return;
        }
        $host = strtolower($url['host'] ?? $home);
        $external = strcasecmp(preg_replace('/^www\./i', '', $host), preg_replace('/^www\./i', '', $home)) !== 0;
        $path = $url['path'] ?? '';
        $sponsored = false;
        foreach ($affiliate as $prefix) {
            if (!$external && $prefix[0] === '/' && str_starts_with($path, $prefix)) {
                $sponsored = true;
                break;
            }
        }
        if (!$external && !$sponsored) {
            return;
        }
        $rel = preg_split('/\s+/', trim((string) $tags->get_attribute('rel')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $add = [];
        if ($sponsored) {
            $add[] = 'sponsored';
        }
        if ((!empty($settings['nofollow_external_links']) || (!empty($settings['nofollow_image_links'])
                    && preg_match('/\.(?:png|jpe?g|gif|webp|avif|svg|bmp|ico)$/iD', $path)))
            && ($include === [] || $this->hasDomain($host, $include)) && !$this->hasDomain($host, $exclude)) {
            $add[] = 'nofollow';
        }
        if (!empty($settings['new_window_external_links']) && $tags->get_attribute('target') === null) {
            $tags->set_attribute('target', '_blank');
            $add[] = 'noopener';
        }
        if ($add !== []) {
            $tags->set_attribute('rel', implode(' ', [...$rel, ...array_diff($add, array_map('strtolower', $rel))]));
        }
    }

    private function hasDomain(string $host, array $domains): bool
    {
        foreach ($domains as $domain) {
            $domain = strtolower(ltrim($domain, '.'));
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }
        return false;
    }

    private function lines(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", $value))));
    }

    private function imageSource(WP_HTML_Tag_Processor $tag): string
    {
        foreach (['data-src', 'data-layzr', 'data-ct-lazy', 'src'] as $key) {
            $source = $tag->get_attribute($key);
            if (is_string($source) && $source !== '' && !str_starts_with($source, 'data:')) {
                return $source;
            }
        }
        return '';
    }

    private function format(string $field, array $settings, WP_Post $post, string $src, array &$counters): string
    {
        $path = wp_parse_url($src, PHP_URL_PATH);
        $filename = is_string($path) ? rawurldecode(pathinfo($path, PATHINFO_FILENAME)) : '';
        $filename = preg_replace('/-\d+x\d+$/D', '', $filename) ?? $filename;
        $template = $settings["img_{$field}_format"] ?? '%title%';
        $numbers = [];
        $template = preg_replace_callback('/%count\(([A-Za-z0-9_-]{1,64})\)%/', static function (array $match) use (&$counters, &$numbers): string {
            $name = $match[1];
            if (!isset($numbers[$name])) {
                $counters[$name] = ($counters[$name] ?? 0) + 1;
                $numbers[$name] = (string) $counters[$name];
            }
            return $numbers[$name];
        }, $template) ?? $template;
        return $this->transform($field, $settings, trim(strtr($template, [
            '%title%' => wp_strip_all_tags($post->post_title),
            '%sitename%' => get_bloginfo('name'),
            '%filename%' => str_replace(['-', '_'], ' ', $filename),
        ])));
    }

    private function formatPlainText(string $field, array $settings, string $html): string
    {
        if (str_contains($html, '<')) {
            return $html;
        }
        $original = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = $this->transform($field, $settings, $original);
        return $text === $original ? $html : esc_html($text);
    }

    private function transform(string $field, array $settings, string $value): string
    {
        $rules = $settings["img_{$field}_replacements"] ?? '';
        foreach ($rules === '' ? [] : $this->lines($rules) as $rule) {
            [$from, $to] = array_pad(explode('|', $rule, 2), 2, null);
            if ($from !== '' && $to !== null) {
                $value = str_replace($from, $to, $value);
            }
        }
        return match ($settings["img_{$field}_change_case"] ?? '') {
            'uppercase' => function_exists('mb_strtoupper') ? mb_strtoupper($value, 'UTF-8') : strtoupper($value),
            'lowercase' => function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value),
            'titlecase' => function_exists('mb_convert_case') ? mb_convert_case($value, MB_CASE_TITLE, 'UTF-8') : ucwords(strtolower($value)),
            'sentencecase' => function_exists('mb_strtolower') && $value !== ''
                ? mb_strtoupper(mb_substr($value, 0, 1, 'UTF-8'), 'UTF-8') . mb_strtolower(mb_substr($value, 1, null, 'UTF-8'), 'UTF-8')
                : ucfirst(strtolower($value)),
            default => $value,
        };
    }

    private function attachment(array $settings): void
    {
        if (!is_attachment() || is_preview() || !in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
            return;
        }
        $post = get_queried_object();
        $parent = $post instanceof WP_Post && $post->post_parent ? get_post($post->post_parent) : null;
        $target = $parent instanceof WP_Post && is_post_publicly_viewable($parent) && $parent->post_password === ''
            ? get_permalink($parent) : ($settings['attachment_redirect_default'] ?? '');
        if ($target && $post instanceof WP_Post && $target !== get_attachment_link($post) && wp_redirect($target, 301, 'SEO Maxxing')) {
            exit;
        }
    }
}
