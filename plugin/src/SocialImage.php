<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;

final class SocialImage
{
    private static array $content = [];
    private static array $assets = [];

    public static function legacyUrl(mixed $url, mixed $attachment): string
    {
        $id = is_scalar($attachment)
            ? filter_var($attachment, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if ($id && wp_attachment_is_image($id)) {
            $image = wp_get_attachment_image_url($id, 'full');
            if ($image) {
                return $image;
            }
        }
        return Settings::url($url);
    }

    public static function fromContent(WP_Post $post, bool $includeElementor): string
    {
        return self::$content[intval($includeElementor)][$post->ID] ??= self::readContent($post, $includeElementor);
    }

    private static function readContent(WP_Post $post, bool $includeElementor): string
    {
        $base = get_permalink($post) ?: home_url('/');
        if (stripos($post->post_content, '<img') !== false) {
            $tags = new \WP_HTML_Tag_Processor($post->post_content);
            while ($tags->next_tag('IMG')) {
                $src = $tags->get_attribute('src');
                if (is_string($src) && ($url = LinkExtractor::absoluteUrl($src, $base)) !== '') {
                    return $url;
                }
            }
        }
        if (!$includeElementor || get_post_meta($post->ID, '_elementor_edit_mode', true) !== 'builder') {
            return '';
        }
        $raw = get_post_meta($post->ID, '_elementor_data', true);
        $elements = is_string($raw) && strlen($raw) <= 2 * MB_IN_BYTES ? json_decode($raw, true, 32) : null;
        $budget = 2000;
        return is_array($elements) ? self::fromElements($elements, $base, $budget) : '';
    }

    private static function fromElements(array $elements, string $base, int &$budget): string
    {
        foreach ($elements as $element) {
            if (--$budget < 0) {
                return '';
            }
            if (!is_array($element)) {
                continue;
            }
            if (in_array($element['widgetType']??'',['html','text-editor'],true)) {
                $markup=$element['settings'][$element['widgetType']==='html'?'html':'editor']??'';
                if (is_string($markup) && str_contains($markup,'<img')) {
                    $tags=new \WP_HTML_Tag_Processor($markup);
                    while ($tags->next_tag('IMG')) {
                        $src=$tags->get_attribute('src');
                        if (is_string($src) && ($url=LinkExtractor::absoluteUrl($src,$base))!=='') return $url;
                    }
                }
            }
            if (in_array($element['widgetType'] ?? '', ['image', 'image-box'], true)) {
                $image = $element['settings']['image'] ?? null;
                if (is_array($image)) {
                    $id = filter_var($image['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    $url = $id && wp_attachment_is_image($id) ? wp_get_attachment_image_url($id, 'full') : '';
                    if ($url || (is_string($image['url'] ?? null) && ($url = LinkExtractor::absoluteUrl($image['url'], $base)))) {
                        return $url;
                    }
                }
            }
            if (is_array($element['elements'] ?? null) && ($url = self::fromElements($element['elements'], $base, $budget))) {
                return $url;
            }
        }
        return '';
    }

    public static function properties(string $url): array
    {
        return $url === '' ? [] : (self::$assets[$url] ??= self::readProperties($url));
    }

    private static function readProperties(string $url): array
    {
        $id = attachment_url_to_postid($url);
        $image = $id && wp_attachment_is_image($id) ? wp_get_attachment_image_src($id, 'full') : false;
        if (!$image) {
            return [];
        }
        return array_filter([
            'width' => (string) $image[1],
            'height' => (string) $image[2],
            'alt' => (string) get_post_meta($id, '_wp_attachment_image_alt', true),
            'type' => get_post_mime_type($id) ?: '',
        ], static fn (string $value): bool => $value !== '' && $value !== '0');
    }
}
