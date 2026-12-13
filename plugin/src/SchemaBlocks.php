<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Block;

final class SchemaBlocks
{
    public const INLINE = ['a' => ['href' => true, 'rel' => true, 'target' => true], 'b' => [], 'strong' => [], 'em' => [],
        'i' => [], 'code' => [], 'br' => [], 's' => [], 'u' => [], 'sub' => [], 'sup' => [], 'span' => ['class' => true]];
    private array $questions = [];
    private array $guides = [];

    public function __construct(public readonly TableOfContents $toc = new TableOfContents())
    {
    }

    public function register(): void
    {
        $this->toc->register();
        $asset = 'assets/schema-blocks.js';
        wp_register_script('csgs-seo-schema-blocks', plugins_url($asset, dirname(__DIR__) . '/seo-maxxing.php'),
            ['wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-data', 'wp-url', 'wp-server-side-render'], (string) filemtime(dirname(__DIR__) . '/' . $asset), true);
        add_action('enqueue_block_editor_assets', static function (): void {
            wp_add_inline_script('csgs-seo-schema-blocks', 'window.csgsBlockSettings=' . wp_json_encode([
                'defaults' => BlockSettings::get(), 'sizes' => BlockSettings::sizes(),
                'headingBlocks' => apply_filters('csgs_seo_toc_heading_blocks', []),
            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
        });
        foreach (['faq' => 'FAQ', 'howto' => 'Passo a passo'] as $kind => $title) {
            register_block_type('csgs-seo/' . $kind, [
                'title' => $title, 'category' => 'text', 'api_version' => 3,
                'attributes' => ['title' => ['type' => 'string', 'default' => ''], 'items' => ['type' => 'array', 'default' => []],
                    'anchor' => ['type' => 'string'], 'legacyHtml' => ['type' => 'string'], 'dynamic' => ['type' => 'boolean'],
                    'legacyFormat' => ['type' => 'boolean'],
                    'hideTitle' => ['type' => 'boolean'], 'description' => ['type' => 'string'], 'image' => ['type' => 'string'],
                    'duration' => ['type' => 'string'], 'durationLabel' => ['type' => 'string'], 'listStyle' => ['type' => 'string'],
                    'estimatedCost' => ['type' => 'string'], 'costCurrency' => ['type' => 'string'], 'supply' => ['type' => 'string'],
                    'tools' => ['type' => 'string'], 'material' => ['type' => 'string'],
                    'imageID' => ['type' => 'integer'], 'imageAlt' => ['type' => 'string'], 'tocTitleAnchor' => ['type' => 'string'],
                    'sizeSlug' => ['type' => 'string'], 'mainSizeSlug' => ['type' => 'string']] + BlockSettings::attributes(),
                'supports' => BlockSettings::supports(),
                'editor_script' => 'csgs-seo-schema-blocks',
                'uses_context' => ['postId'],
                'render_callback' => fn (array $attributes, string $content, WP_Block $block): string =>
                    $this->render($kind, $attributes, $block),
            ]);
        }
    }

    private function render(string $kind, array $attributes, WP_Block $block): string
    {
        $items = [];
        $dynamic = !empty($attributes['dynamic']);
        $faq = $kind === 'faq';
        $defaults = BlockSettings::get()[$kind];
        $attributes += $defaults;
        $title = is_string($attributes['title'] ?? null) ? sanitize_text_field($attributes['title']) : '';
        $values = is_array($attributes['items'] ?? null) ? $attributes['items'] : [];
        foreach ($values as $value) {
            if (!is_array($value) || (!empty($value['hidden'])) || !is_string($value['label'] ?? null) || !is_string($value['text'] ?? null)) {
                continue;
            }
            $label = sanitize_text_field($value['label']);
            $body = $dynamic ? wp_kses_post($value['text']) : sanitize_textarea_field($value['text']);
            $anchor = self::anchor($value['anchor'] ?? '');
            [$image, $alt] = self::media($value, $attributes['sizeSlug']);
            if (($label !== '' || (!$faq && $dynamic)) && ($body !== '' || (!$faq && $dynamic && ($label !== '' || $image !== '')))) {
                $items[] = [$label, $body, $anchor, $image, $dynamic ? wp_kses($value['label'], self::INLINE) : esc_html($label), $alt];
            }
        }
        $snapshot = $dynamic ? wp_kses_post($attributes['legacyHtml'] ?? '') : '';
        if ($items === []) {
            return $snapshot;
        }
        $title = $title ?: $defaults['title'];
        $description = wp_kses_post($attributes['description'] ?? '');
        [$image, $alt] = self::media($attributes, $attributes['mainSizeSlug'] ?? 'full');
        $duration = $attributes['duration'] ?? '';
        $duration = preg_match('/^P(?=\d|T\d)(?:\d{1,4}D)?(?:T(?=\d)(?:\d{1,4}H)?(?:\d{1,4}M)?(?:\d{1,4}S)?)?$/D', $duration) ? $duration : '';
        $details = $faq ? [] : self::guideDetails($attributes);
        if (is_singular(Settings::types()) && (int) ($block->context['postId'] ?? 0) === get_queried_object_id()) {
            if ($faq) {
                foreach ($items as [$label, $body, $anchor, $questionImage]) {
                    $this->rememberQuestion($label, $body, $anchor, $questionImage);
                }
            } else {
                $identity = array_map(static fn (array $item): array => array_slice($item, 0, $dynamic ? 5 : 2), $items);
                $this->guides[substr(hash('sha256', serialize([$title, $identity])), 0, 16)] = array_filter([
                    '@type' => 'HowTo', 'name' => $title,
                    'step' => array_map(static fn (array $item): array => self::step($item, !empty($attributes['legacyFormat'])), $items),
                    'description' => $description === '' ? '' : wp_strip_all_tags($description),
                    'image' => $image, 'totalTime' => $duration,
                ]) + $details;
            }
        }
        if ($snapshot !== '') {
            return $snapshot;
        }
        $html = '<section ' . BlockSettings::wrapper($attributes) . '>';
        if (empty($attributes['hideTitle'])) {
            $headingTag = BlockSettings::tag($attributes['headingTag'] ?? '', 'h2');
            $titleAnchor = self::anchor($attributes['tocTitleAnchor'] ?? '');
            $html .= '<' . $headingTag . ($titleAnchor !== '' ? ' id="' . esc_attr($titleAnchor) . '"' : '') . '>' . esc_html($title) . '</' . $headingTag . '>';
        }
        if (!$faq) {
            $html .= self::image($image, $alt) . ($description === '' ? '' : wpautop($description));
            if ($duration !== '') {
                $time = new \DateInterval($duration);
                $parts = array_filter([
                    $time->d ? $time->d . ($time->d === 1 ? ' dia' : ' dias') : '',
                    $time->h ? $time->h . ' h' : '',
                    $time->i ? $time->i . ' min' : '',
                    $time->s ? $time->s . ' s' : '',
                ]);
                $label = sanitize_text_field($attributes['durationLabel'] ?? '');
                $html .= '<p>' . ($label === '' ? '' : esc_html($label) . ' ') . '<time datetime="' . esc_attr($duration) . '">'
                    . esc_html($parts ? implode(' ', $parts) : '0 min') . '</time></p>';
            }
            if (isset($details['estimatedCost'])) {
                $cost = $details['estimatedCost'];
                $html .= '<p><strong>Custo estimado</strong> ' . esc_html($cost['value'] . ' ' . $cost['currency']) . '</p>';
            }
            foreach (['supply' => 'Insumos', 'tool' => 'Ferramentas'] as $key => $label) {
                if (isset($details[$key])) {
                    $html .= '<p><strong>' . esc_html($label) . '</strong></p><ul><li>'
                        . implode('</li><li>', array_map('esc_html', array_column($details[$key], 'name'))) . '</li></ul>';
                }
            }
            if (isset($details['material'])) {
                $html .= '<p><strong>Materiais</strong> ' . esc_html($details['material']) . '</p>';
            }
        }
        $tag = match ($attributes['listStyle']) {
            'ordered' => 'ol', 'unordered' => 'ul', default => 'div',
        };
        $itemTag = $tag === 'div' ? 'div' : 'li';
        $titleTag = BlockSettings::tag($attributes['titleWrapper'], $defaults['titleWrapper']);
        $titleClass = BlockSettings::classes($attributes['titleCssClasses'] ?? '');
        $contentClass = BlockSettings::classes($attributes['contentCssClasses'] ?? '');
        $html .= '<' . $tag . BlockSettings::classes($attributes['listCssClasses'] ?? '') . '>';
        foreach ($items as [$label, $body, $anchor, $image, $heading, $alt]) {
            $id = $anchor === '' ? '' : ' id="' . esc_attr($anchor) . '"';
            $text = $dynamic ? wpautop($body) : nl2br(esc_html($body), false);
            $headingId = $label !== '' && str_starts_with($titleTag, 'h') ? $id : '';
            $heading = $label === '' ? '' : '<' . $titleTag . $titleClass . $headingId . '>' . $heading . '</' . $titleTag . '>';
            $content = self::image($image, $alt) . ($dynamic ? $text : '<p>' . $text . '</p>');
            $html .= '<' . $itemTag . ($headingId === '' ? $id : '') . '>' . $heading . '<div' . $contentClass . '>' . $content . '</div></' . $itemTag . '>';
        }
        return $html . '</' . $tag . '></section>';
    }

    private static function step(array $item, bool $legacy): array
    {
        [$label, $body, $anchor, $image] = $item;
        $step = ['@type' => 'HowToStep'] + ($anchor !== '' ? ['url' => '#' . rawurlencode($anchor)] : [])
            + ($image !== '' ? ['image' => $image] : []);
        if (!$legacy) {
            return $step + ['name' => $label, 'text' => $body];
        }
        if ($label === '' || $body === '') {
            return $step + ['text' => $body !== '' ? $body : $label];
        }
        return $step + ['name' => $label, 'itemListElement' => [['@type' => 'HowToDirection', 'text' => $body]]];
    }

    private static function guideDetails(array $attributes): array
    {
        $details = [];
        $cost = sanitize_text_field($attributes['estimatedCost'] ?? '');
        $currency = strtoupper(sanitize_text_field($attributes['costCurrency'] ?? ''));
        if ($cost !== '') {
            $details['estimatedCost'] = ['@type' => 'MonetaryAmount', 'value' => $cost,
                'currency' => preg_match('/^[A-Z]{3}$/D', $currency) ? $currency : 'USD'];
        }
        foreach (['supply' => ['supply', 'HowToSupply'], 'tools' => ['tool', 'HowToTool']] as $field => [$key, $type]) {
            $lines = preg_split('/\R/u', $attributes[$field] ?? '', -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($lines as $line) {
                $name = sanitize_text_field($line);
                if ($name !== '') {
                    $details[$key][] = ['@type' => $type, 'name' => $name];
                }
            }
        }
        $material = sanitize_text_field($attributes['material'] ?? '');
        return $material === '' ? $details : $details + ['material' => $material];
    }

    public static function anchor(mixed $value): string
    {
        return is_string($value) && preg_match('/^[^\s\x00-\x1f\x7f]{1,200}$/uD', $value) ? $value : '';
    }

    private static function media(array $item, string $size): array
    {
        $id = LegacySchema::id($item['imageID'] ?? null);
        $url = $id ? wp_get_attachment_image_url($id, $size) : false;
        $alt = $item['imageAlt'] ?? ($id ? get_post_meta($id, '_wp_attachment_image_alt', true) : '');
        return [Settings::url($url ?: ($item['image'] ?? '')), is_string($alt) ? sanitize_text_field($alt) : ''];
    }

    private static function image(string $url, string $alt): string
    {
        return $url === '' ? '' : '<img src="' . esc_url($url) . '" alt="' . esc_attr($alt) . '" loading="lazy">';
    }

    public function addQuestions(array $items): void
    {
        foreach ($items as $item) {
            $this->rememberQuestion($item['question'], $item['answer'], '', $item['image'] ?? '', $item['url'] ?? '');
        }
    }

    private function rememberQuestion(string $question, string $answer, string $anchor, string $image = '', string $url = ''): void
    {
        $key = hash('sha256', serialize([$question, $answer]));
        $this->questions[$key] = [
            '@type' => 'Question', 'name' => $question, 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer],
        ] + ($url !== '' ? ['url' => $url] : [])
            + ($anchor !== '' ? ['url' => '#' . rawurlencode($anchor)] : [])
            + ($image !== '' ? ['image' => $image] : []) + ($this->questions[$key] ?? []);
    }

    public function nodes(string $url, string $pageId): array
    {
        $nodes = [];
        if ($this->questions) {
            $items = array_map(static function (array $item) use ($url): array {
                if (isset($item['url']) && str_starts_with($item['url'], '#')) {
                    $item['url'] = $url . $item['url'];
                }
                return $item;
            }, array_values($this->questions));
            $nodes[] = ['@type' => 'FAQPage', '@id' => $url . '#faq-blocos',
                'isPartOf' => ['@id' => $pageId], 'mainEntity' => $items];
        }
        foreach ($this->guides as $id => $guide) {
            foreach ($guide['step'] as &$step) {
                if (isset($step['url'])) {
                    $step['url'] = $url . $step['url'];
                }
            }
            unset($step);
            $nodes[] = $guide + ['@id' => $url . '#passo-a-passo-' . $id, 'mainEntityOfPage' => ['@id' => $pageId]];
        }
        return array_merge($nodes, $this->toc->nodes($url));
    }
}
