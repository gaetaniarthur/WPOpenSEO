<?php

declare(strict_types=1);

namespace Csgs\Seo;

use DOMDocument;
use DOMElement;
use WP_Http;
use WP_Post;

final class LinkExtractor
{
    public function links(WP_Post $post): array
    {
        $base = get_permalink($post);
        if (!$base) {
            return [];
        }
        $data = get_post_meta($post->ID, '_elementor_data', true);
        $elements = is_string($data) && get_post_meta($post->ID, '_elementor_edit_mode', true) === 'builder'
            ? json_decode($data, true, 128) : null;
        $raw = [];
        if (is_array($elements) && $elements !== []) {
            $this->elements($elements, $raw);
        } else {
            $this->html($post->post_content, $raw);
            $this->reusableBlocks(parse_blocks($post->post_content), $raw, [$post->ID => true]);
        }

        $result = [];
        $targets = [];
        $home = wp_parse_url(home_url('/'));
        if (!is_array($home)) {
            return [];
        }
        $self = Redirects::requestPath((string) wp_parse_url($base, PHP_URL_PATH));
        foreach ($raw as [$href, $anchor, $rel, $target]) {
            $url = self::absoluteUrl($href, $base);
            if ($url === '') {
                continue;
            }
            $address = wp_parse_url($url);
            if (!is_array($address)) {
                continue;
            }
            $internal = self::sameSite($address, $home);
            $path = $internal ? Redirects::requestPath($address['path'] ?? '/') : null;
            if ($internal && ($path === null || self::excluded($path)
                || ($path === $self && !isset($address['query']) && !wp_parse_url($base, PHP_URL_QUERY)))) {
                continue;
            }
            $targetId = $internal ? ($targets[$url] ??= $this->target($url)) : 0;
            if ($targetId === $post->ID) {
                continue;
            }
            $result[] = [
                'url' => $url, 'kind' => $internal ? 'internal' : 'external', 'target_id' => $targetId,
                'anchor' => $this->text($anchor, 500), 'rel' => $this->text(strtolower($rel), 150),
                'target' => $this->text($target, 40),
                'status' => !$internal ? 'external' : (self::canProbe($address, $home, $path) ? 'pending' : 'unverified'),
            ];
        }
        return $result;
    }

    public static function canProbe(array $address, array $home, ?string $path): bool
    {
        $rawPath = $address['path'] ?? '/';
        $decoded = rawurldecode($rawPath);
        return self::sameSite($address, $home) && ($address['scheme'] ?? '') === ($home['scheme'] ?? '')
            && $path !== null && !self::excluded($path)
            && !isset($address['query']) && !isset($address['user']) && !isset($address['pass'])
            && !str_starts_with($rawPath, '//') && !preg_match('~%(?:25|2F|5C)~i', $rawPath)
            && !preg_match('~(?:^|/)(?:\.{1,2})(?:/|$)|[\\\\\x00-\x20\x7f]~', $decoded);
    }

    private static function sameSite(array $address, array $home): bool
    {
        return !empty($address['host']) && !empty($home['host']) && strcasecmp($address['host'], $home['host']) === 0
            && ($address['port'] ?? null) === ($home['port'] ?? null);
    }

    private static function excluded(string $path): bool
    {
        return ($path !== '' && Redirects::protectedPath($path))
            || preg_match('~\.(?:jpg|jpeg|png|gif|bmp|webp|svg|pdf|mp3|zip|css|js)$|^(?:wp-content|wp-includes)(?:/|$)~i', $path) === 1;
    }

    public static function absoluteUrl(string $href, string $base): string
    {
        $href = trim($href);
        if ($href === '' || $href[0] === '#' || strlen($href) > 2048 || preg_match('~[\\\\\x00-\x20\x7f]~', $href)) {
            return '';
        }
        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $href) && !preg_match('~^https?://~i', $href)) {
            return '';
        }
        $href = explode('#', $href, 2)[0];
        if (str_starts_with($href, '?')) {
            $href = explode('?', $base, 2)[0] . $href;
        } elseif (!preg_match('~^https?://~i', $href)) {
            $href = WP_Http::make_absolute_url($href, $base);
        }
        return Settings::url($href);
    }

    private function target(string $url): int
    {
        $id = url_to_postid($url);
        $post = $id > 0 ? get_post($id) : null;
        return $post instanceof WP_Post && $post->post_status === 'publish' && $post->post_password === ''
            && is_post_type_viewable($post->post_type) ? $post->ID : 0;
    }

    private function html(string $html, array &$links): void
    {
        if ($html === '' || stripos($html, '<a') === false) {
            return;
        }
        $document = new DOMDocument();
        if (!$document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return;
        }
        foreach ($document->getElementsByTagName('a') as $node) {
            $links[] = [$node->getAttribute('href'), $this->anchor($node), $node->getAttribute('rel'), $node->getAttribute('target')];
        }
    }

    private function anchor(DOMElement $node): string
    {
        $text = trim($node->textContent);
        if ($text !== '') {
            return $text;
        }
        $image = $node->getElementsByTagName('img')->item(0);
        return $image instanceof DOMElement ? $image->getAttribute('alt') : $node->getAttribute('aria-label');
    }

    private function reusableBlocks(array $blocks, array &$links, array $visited): void
    {
        foreach ($blocks as $block) {
            $id = (int) ($block['attrs']['ref'] ?? 0);
            if (($block['blockName'] ?? '') === 'core/block' && $id > 0 && !isset($visited[$id]) && count($visited) < 32) {
                $reference = get_post($id);
                if ($reference instanceof WP_Post && $reference->post_type === 'wp_block' && $reference->post_status === 'publish'
                    && $reference->post_password === '') {
                    $this->html($reference->post_content, $links);
                    $this->reusableBlocks(parse_blocks($reference->post_content), $links, $visited + [$id => true]);
                }
            }
            if (!empty($block['innerBlocks'])) {
                $this->reusableBlocks($block['innerBlocks'], $links, $visited);
            }
        }
    }

    private function elements(array $elements, array &$links): void
    {
        foreach ($elements as $element) {
            if (is_array($element['settings'] ?? null)) {
                $this->widgetSettings($element['settings'], $links);
            }
            if (is_array($element['elements'] ?? null)) {
                $this->elements($element['elements'], $links);
            }
        }
    }

    private function widgetSettings(array $settings, array &$links): void
    {
        $text = $settings['text'] ?? $settings['title'] ?? $settings['label'] ?? '';
        foreach ($settings as $key => $value) {
            if (is_array($value) && self::isLinkControl((string) $key) && is_string($value['url'] ?? null)) {
                $rel = !empty($value['nofollow']) ? 'nofollow' : '';
                if (is_string($value['custom_attributes'] ?? null)) {
                    foreach (explode(',', $value['custom_attributes']) as $attribute) {
                        [$name, $content] = array_pad(explode('|', $attribute, 2), 2, '');
                        if (strtolower(trim($name)) === 'rel') {
                            $rel = trim($rel . ' ' . $content);
                        }
                    }
                }
                $links[] = [$value['url'], is_string($text) ? $text : '', $rel, !empty($value['is_external']) ? '_blank' : ''];
            } elseif (is_array($value) && !str_starts_with((string) $key, '__')) {
                $this->widgetSettings($value, $links);
            } elseif (is_string($value) && self::isHtmlSetting((string) $key)) {
                $this->html($value, $links);
            }
        }
    }

    public static function isLinkControl(string $key): bool
    {
        return preg_match('/(?:^|_)link(?:_[0-9]+)?$/D', $key) === 1;
    }

    public static function isHtmlSetting(string $key): bool
    {
        return in_array($key, ['editor', 'title', 'description', 'text', 'html', 'tab_content'], true);
    }

    private function text(string $value, int $limit): string
    {
        return sanitize_text_field(wp_check_invalid_utf8(substr($value, 0, $limit), true));
    }
}
