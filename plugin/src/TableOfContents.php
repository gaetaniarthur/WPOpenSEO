<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Block;
use WP_HTML_Tag_Processor;

final class TableOfContents
{
    private const HEADINGS = ['H1', 'H2', 'H3', 'H4', 'H5', 'H6'];
    private const MARKER = '/<!--csgs-seo-index-(\d+)-->/';
    private array $blocks = [];
    private array $links = [];

    public function nodes(string $url): array
    {
        $nodes = [];
        foreach ($this->links as $key => [$label, $link]) {
            $nodes[] = ['@type' => 'SiteNavigationElement', '@id' => $url . '#indice-' . $key,
                'name' => $label, 'url' => str_starts_with($link, '#') ? $url . $link : $link];
        }
        return $nodes;
    }

    private function remember(string $label, string $link): void
    {
        $label = trim(wp_strip_all_tags($label));
        if ($label !== '' && $link !== '' && $link !== '#') {
            $this->links[substr(hash('sha256', serialize([$label, $link])), 0, 16)] = [$label, $link];
        }
    }

    public function register(): void
    {
        register_block_type('csgs-seo/table-of-contents', [
            'title' => 'Índice de conteúdo', 'category' => 'text', 'api_version' => 3,
            'attributes' => ['title' => ['type' => 'string'], 'maxLevel' => ['type' => 'number'],
                'minLevel' => ['type' => 'number'], 'excludeLevels' => ['type' => 'array'],
                'overrides' => ['type' => 'array'], 'flat' => ['type' => 'boolean'],
                'excludedAnchors' => ['type' => 'array'], 'anchor' => ['type' => 'string'], 'legacyHtml' => ['type' => 'string'],
                'listStyle' => ['type' => 'string'], 'hideTitle' => ['type' => 'boolean']] + BlockSettings::attributes(),
            'uses_context' => ['postId'],
            'supports' => BlockSettings::supports(),
            'editor_script' => 'csgs-seo-schema-blocks',
            'render_callback' => [$this, 'placeholder'],
        ]);
        add_filter('the_content', [$this, 'render'], 30);
    }

    public function placeholder(array $attributes, string $content, WP_Block $block): string
    {
        if (!is_singular(Settings::types()) || (int) ($block->context['postId'] ?? 0) !== get_queried_object_id()) {
            return '';
        }
        if (!empty($attributes['legacyHtml'])) {
            $html = wp_kses_post($attributes['legacyHtml']);
            $processor = new WP_HTML_Tag_Processor($html);
            while ($processor->next_tag('a')) {
                $link = $processor->get_attribute('href');
                $label = '';
                while ($processor->next_token() && !($processor->get_tag() === 'A' && $processor->is_tag_closer())) {
                    if ($processor->get_token_type() === '#text') {
                        $label .= $processor->get_modifiable_text();
                    }
                }
                if (is_string($link)) {
                    $this->remember($label, str_starts_with($link, '#') ? SchemaBlocks::anchor($link) : Settings::url($link));
                }
            }
            return $html;
        }
        $defaults = BlockSettings::get()['toc'];
        $attributes += $defaults;
        $title = sanitize_text_field($attributes['title']);
        $overrides = [];
        foreach ($attributes['overrides'] ?? [] as $entry) {
            $anchor = SchemaBlocks::anchor($entry['anchor'] ?? '');
            if ($anchor !== '') {
                $overrides[$anchor] = $entry;
            }
        }
        $this->blocks[] = ['title' => $title ?: $defaults['title'], 'level' => min(6, max(1, (int) ($attributes['maxLevel'] ?? 3))),
            'minLevel' => min(6, max(1, (int) ($attributes['minLevel'] ?? 2))),
            'excludeLevels' => array_filter($attributes['excludeLevels'] ?? [], 'is_int'),
            'excludedAnchors' => array_filter($attributes['excludedAnchors'] ?? [], 'is_string'),
            'anchor' => SchemaBlocks::anchor($attributes['anchor'] ?? ''), 'hideTitle' => !empty($attributes['hideTitle']),
            'wrapper' => BlockSettings::wrapper($attributes), 'flat' => !empty($attributes['flat']),
            'titleTag' => BlockSettings::tag($attributes['titleWrapper'], 'strong'), 'overrides' => $overrides,
            'listClass' => BlockSettings::classes($attributes['listCssClasses'] ?? ''),
            'titleClass' => BlockSettings::classes($attributes['titleCssClasses'] ?? ''),
            'linkClass' => BlockSettings::classes($attributes['contentCssClasses'] ?? ''),
            'tag' => match ($attributes['listStyle']) { 'none' => 'div', 'unordered' => 'ul', default => 'ol' }];
        return '<!--csgs-seo-index-' . array_key_last($this->blocks) . '-->';
    }

    public function render(string $html): string
    {
        if (!$this->blocks || !preg_match_all(self::MARKER, $html, $matches)) {
            return $html;
        }
        $blocks = array_intersect_key($this->blocks, array_fill_keys($matches[1], true));
        if (!$blocks) {
            return $html;
        }
        $maxLevel = max(array_column($blocks, 'level'));
        $minLevel = min(array_column($blocks, 'minLevel'));
        $processor = new WP_HTML_Tag_Processor($html);
        $used = array_fill_keys(array_filter(array_column($blocks, 'anchor')), true);
        $headings = [];
        $open = null;
        $index = 0;
        while ($processor->next_token()) {
            $tag = $processor->get_tag();
            if (!$tag) {
                if ($open !== null && $processor->get_token_type() === '#text') {
                    $open['label'] .= $processor->get_modifiable_text();
                }
                continue;
            }
            if ($processor->is_tag_closer()) {
                if ($open !== null && $tag === $open['tag']) {
                    $open['label'] = trim(preg_replace('/\s+/u', ' ', $open['label']) ?? '');
                    if ($open['label'] !== '') {
                        $headings[$open['index']] = $open;
                    }
                    $open = null;
                }
                continue;
            }
            ++$index;
            $anchor = $processor->get_attribute('id');
            if (is_string($anchor) && $anchor !== '') {
                $used[$anchor] = true;
            }
            if (in_array($tag, self::HEADINGS, true) && (int) $tag[1] <= $maxLevel && (int) $tag[1] >= $minLevel) {
                $open = ['index' => $index, 'tag' => $tag, 'label' => '', 'anchor' => is_string($anchor) ? $anchor : ''];
            }
        }
        $changes = [];
        foreach ($headings as $index => &$heading) {
            if ($heading['anchor'] !== '') {
                continue;
            }
            $base = sanitize_title($heading['label']) ?: 'secao';
            $anchor = $base;
            for ($suffix = 2; isset($used[$anchor]); ++$suffix) {
                $anchor = $base . '-' . $suffix;
            }
            $used[$anchor] = true;
            $heading['anchor'] = $changes[$index] = $anchor;
        }
        unset($heading);
        if ($changes) {
            $processor = new WP_HTML_Tag_Processor($html);
            $index = 0;
            while ($processor->next_tag()) {
                if (isset($changes[++$index])) {
                    $processor->set_attribute('id', $changes[$index]);
                }
            }
            $html = $processor->get_updated_html();
        }
        return preg_replace_callback(self::MARKER, function (array $match) use ($blocks, $headings): string {
            if (!isset($blocks[$match[1]])) {
                return $match[0];
            }
            $block = $blocks[$match[1]];
            $items = [];
            foreach ($headings as $heading) {
                $level = (int) $heading['tag'][1];
                $entry = $block['overrides'][$heading['anchor']] ?? [];
                if ($level <= $block['level'] && $level >= $block['minLevel'] && !in_array($level, $block['excludeLevels'], true)
                    && empty($entry['hidden']) && !in_array($heading['anchor'], $block['excludedAnchors'], true)) {
                    $link = is_string($entry['link'] ?? null) ? trim($entry['link']) : '';
                    $link = str_starts_with($link, '#') ? SchemaBlocks::anchor($link) : Settings::url($link);
                    $items[] = [
                        'level' => $block['flat'] ? 1 : (in_array($entry['level'] ?? 0, range(1, 6), true) ? $entry['level'] : $level),
                        'label' => sanitize_text_field($entry['label'] ?? '') ?: $heading['label'],
                        'link' => $link ?: '#' . rawurlencode($heading['anchor']),
                    ];
                }
            }
            if (!$items) {
                return '';
            }
            foreach ($items as $item) {
                $this->remember($item['label'], $item['link']);
            }
            $title = esc_html($block['title']);
            $heading = $block['hideTitle'] ? '' : '<' . $block['titleTag'] . $block['titleClass'] . '>' . $title . '</' . $block['titleTag'] . '>';
            $index = 0;
            return '<nav ' . $block['wrapper'] . ' aria-label="' . esc_attr($block['title']) . '">'
                . $heading . self::outline($items, $block, $index, 0) . '</nav>';
        }, $html) ?? $html;
    }

    private static function outline(array $items, array $block, int &$index, int $parent): string
    {
        $tag = $block['tag'];
        $row = $tag === 'div' ? 'div' : 'li';
        $html = '<' . $tag . $block['listClass'] . '>';
        while (isset($items[$index]) && $items[$index]['level'] > $parent) {
            $item = $items[$index++];
            $html .= '<' . $row . '><a' . $block['linkClass'] . ' href="' . esc_url($item['link']) . '">' . esc_html($item['label']) . '</a>';
            if (($items[$index]['level'] ?? 0) > $item['level']) {
                $html .= self::outline($items, $block, $index, $item['level']);
            }
            $html .= '</' . $row . '>';
        }
        return $html . '</' . $tag . '>';
    }
}
