<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_HTML_Tag_Processor;
use WP_Http;

final class SchemaLinkRelations
{
    private const ATTRIBUTE = 'data-schema-attribute';
    private const PROPERTIES = ['about', 'mentions'];

    public static function enqueueClassic(): void
    {
        $screen = get_current_screen();
        if ($screen?->base !== 'post' || !in_array($screen->post_type, Settings::types(), true)
            || $screen->is_block_editor() || !post_type_supports($screen->post_type, 'editor')) {
            return;
        }
        $asset = 'assets/schema-classic.js';
        wp_enqueue_script('csgs-seo-schema-classic', plugins_url($asset, dirname(__DIR__) . '/seo-maxxing.php'),
            ['jquery', 'wplink'], (string) filemtime(dirname(__DIR__) . '/' . $asset), true);
    }

    public static function enqueueEditor(): void
    {
        $asset = 'assets/schema-link-relations.js';
        wp_enqueue_script('csgs-seo-schema-link-relations', plugins_url($asset, dirname(__DIR__) . '/seo-maxxing.php'),
            ['wp-format-library', 'wp-rich-text', 'wp-block-editor', 'wp-data', 'wp-element'],
            (string) filemtime(dirname(__DIR__) . '/' . $asset), true);
    }

    public static function apply(array &$nodes, string $pageId, string $content, string $base): void
    {
        if (stripos($content, self::ATTRIBUTE) === false) {
            return;
        }
        foreach ($nodes as &$page) {
            if (($page['@id'] ?? '') !== $pageId) {
                continue;
            }
            foreach (self::relations($content, $base) as $property => $links) {
                $existing = $page[$property] ?? [];
                if (!is_array($existing) || !array_is_list($existing)) {
                    $existing = [$existing];
                }
                foreach ($links as $link) {
                    if (!in_array($link, $existing)) {
                        $existing[] = $link;
                    }
                }
                $page[$property] = $existing;
            }
            break;
        }
    }

    private static function relations(string $content, string $base): array
    {
        $links = [];
        $tags = new WP_HTML_Tag_Processor($content);
        $properties = [];
        $templateDepth = 0;
        while ($tags->next_token()) {
            $token = $tags->get_token_name();
            if ($token === 'TEMPLATE') {
                $templateDepth = max(0, $templateDepth + ($tags->is_tag_closer() ? -1 : 1));
                continue;
            }
            if ($templateDepth > 0) {
                continue;
            }
            if ($token === 'A') {
                if ($tags->is_tag_closer()) {
                    if ($properties && ($name = trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $text))) !== '') {
                        $link = ['@type' => 'Thing', 'name' => $name, 'sameAs' => $url];
                        foreach ($properties as $property) {
                            $links[$property][] = $link;
                        }
                    }
                    $properties = [];
                    continue;
                }
                $markers = preg_split('/\s+/', (string) $tags->get_attribute(self::ATTRIBUTE));
                $properties = array_intersect(self::PROPERTIES, $markers);
                $url = $properties ? self::linkUrl((string) $tags->get_attribute('href'), $base) : '';
                $properties = $url === '' ? [] : $properties;
                $text = '';
            } elseif ($properties && $token === '#text') {
                $text .= $tags->get_modifiable_text();
            } elseif ($properties && $token === 'BR') {
                $text .= ' ';
            }
        }
        return $links;
    }

    private static function linkUrl(string $href, string $base): string
    {
        [$destination, $fragment] = array_pad(explode('#', trim($href), 2), 2, '');
        $url = $destination === '' && $fragment !== '' ? Settings::url($base) : LinkExtractor::absoluteUrl($destination, $base);
        return $url === '' || $fragment === '' ? $url : esc_url_raw($url . '#' . $fragment, ['http', 'https']);
    }
}
