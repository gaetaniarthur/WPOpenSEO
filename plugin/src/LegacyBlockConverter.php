<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Block_Parser;
use WP_Error;
use WP_HTML_Tag_Processor;

final class LegacyBlockConverter
{
    private const TYPES = [
        'rank-math/rich-snippet' => 'csgs-seo/schema',
        'rank-math/faq-block' => 'csgs-seo/faq',
        'rank-math/howto-block' => 'csgs-seo/howto',
        'rank-math/toc-block' => 'csgs-seo/table-of-contents',
        'rank-math/local-business' => 'csgs-seo/local-business',
        'yoast-seo-local/address' => 'csgs-seo/local-business',
        'yoast-seo-local/map' => 'csgs-seo/local-business',
        'yoast-seo-local/opening-hours' => 'csgs-seo/local-business',
        'yoast-seo-local/store-locator' => 'csgs-seo/local-business',
        'rank-math/related-posts' => 'csgs-seo/related-posts',
        'yoast/faq-block' => 'csgs-seo/faq',
        'yoast/how-to-block' => 'csgs-seo/howto',
        'yoast-seo/table-of-contents' => 'csgs-seo/table-of-contents',
        'aioseo/faq' => 'csgs-seo/faq',
        'aioseo/table-of-contents' => 'csgs-seo/table-of-contents',
    ];

    public function __construct(private readonly Schema $schema)
    {
    }

    public function plan(int $postId, string $source): array|WP_Error
    {
        $parser = new WP_Block_Parser();
        $parser->document = $source;
        $parser->offset = 0;
        $stack = [];
        $replacements = [];
        $report = [];
        while (true) {
            [$token, $name, $attrs, $start, $size] = $parser->next_token();
            if ($token === 'no-more-tokens') {
                break;
            }
            $end = $start + $size;
            $parser->offset = $end;
            if ($token !== 'block-closer' && count($stack)) {
                $stack[array_key_last($stack)]['nested'] = true;
            }
            if ($token === 'block-opener') {
                $stack[] = ['name' => $name, 'attrs' => $attrs, 'start' => $start, 'body' => $end, 'nested' => false];
                continue;
            }
            if ($token === 'block-closer') {
                $block = array_pop($stack);
                if (($block['name'] ?? null) !== $name) {
                    return new WP_Error('markup', 'Há delimitadores de blocos incompatíveis no conteúdo.');
                }
            } else {
                $block = ['attrs' => $attrs, 'start' => $start, 'body' => $start, 'nested' => false];
            }
            if (!isset(self::TYPES[$name]) || array_intersect(array_column($stack, 'name'), array_keys(self::TYPES))) {
                continue;
            }
            $html = substr($source, $block['body'], $start - $block['body']);
            $attrs = !is_array($block['attrs']) || ($block['nested'] && $name !== 'aioseo/faq')
                ? new WP_Error('nested', 'Estrutura interna não reconhecida.')
                : $this->attributes($name, $block['attrs'], $html, $postId);
            $report[] = [
                'from' => $name, 'to' => self::TYPES[$name], 'offset' => $block['start'],
                'error' => is_wp_error($attrs) ? $attrs->get_error_message() : '',
            ];
            if (!is_wp_error($attrs)) {
                $replacements[$block['start']] = [$end, serialize_block([
                    'blockName' => self::TYPES[$name], 'attrs' => $attrs, 'innerBlocks' => [], 'innerContent' => [],
                ])];
            }
        }
        if ($stack) {
            return new WP_Error('markup', 'Há blocos sem fechamento no conteúdo.');
        }
        $output = '';
        $offset = 0;
        ksort($replacements, SORT_NUMERIC);
        foreach ($replacements as $start => [$end, $content]) {
            $output .= substr($source, $offset, $start - $offset) . $content;
            $offset = $end;
        }
        return ['content' => $output . substr($source, $offset), 'report' => $report, 'count' => count($replacements)];
    }

    private function attributes(string $name, array $source, string $html, int $postId): array|WP_Error
    {
        $anchor = SchemaBlocks::anchor($source['anchor'] ?? '');
        $markup = trim(wp_kses_post($html));
        if ($markup !== '') {
            $scanner = new WP_HTML_Tag_Processor($markup);
            if ($scanner->next_tag()) {
                $anchor = $anchor ?: SchemaBlocks::anchor($scanner->get_attribute('id'));
                if (in_array($name, ['rank-math/faq-block', 'rank-math/howto-block'], true)
                    && $scanner->has_class('wp-block-' . str_replace('/', '-', $name))) {
                    // Rank Math's editor fallback omits the media, duration and anchors added when rendered.
                    $markup = '';
                }
            }
        }
        $base = array_filter(['anchor' => $anchor, 'className' => $this->text($source['className'] ?? '')]);
        foreach (['listCssClasses', 'titleCssClasses', 'contentCssClasses', 'textAlign', 'mainSizeSlug', 'sizeSlug', 'align',
            'backgroundColor', 'textColor', 'fontSize', 'gradient'] as $key) {
            if (!empty($source[$key]) && is_string($source[$key])) {
                $base[$key] = $this->text($source[$key]);
            }
        }
        if (is_array($source['style'] ?? null)) {
            $base['style'] = array_intersect_key($source['style'], array_flip(['color', 'spacing', 'typography', 'elements']));
        }
        if (self::TYPES[$name]==='csgs-seo/local-business') {
            $type=$name==='rank-math/local-business'?($source['type']??'address'):substr($name,16);
            if (!in_array($type,['address','map','opening-hours','store-locator','opening_hours','store_locator'],true))
                return new WP_Error('location','Formato de unidade desconhecido. Mantenha a referência original.');
            $raw=$source['locations']??$source['locationId']??$source['location_id']??$source['id']??'';
            if (is_array($raw)) $raw=implode(',',array_filter($raw,'is_scalar'));
            if (!is_scalar($raw) || ($raw!=='' && $raw!=='all' && !preg_match('/^[0-9, ]+$/D',(string)$raw)))
                return new WP_Error('locations','Confira os identificadores das unidades.');
            $type=str_replace('_','-',$type);
            $base['locationType']=$type;
            $base['unit']=$raw && $raw!=='all'?'legacy:'.implode(',',wp_parse_id_list($raw)):'all';
            $base['title']=$this->text($source['title']??'');
            foreach (['address'=>'company_address','telephone'=>'telephone','email'=>'email','hours'=>'opening_hours','map'=>'map','name'=>'company_name','website'=>'url'] as $key=>$suffix) {
                $value=$source['show_'.$suffix]??$source['show'.str_replace(' ','',ucwords(str_replace('_',' ',$suffix)))]??null;
                $base[$key]=$value!==null ? filter_var($value,FILTER_VALIDATE_BOOLEAN) : match($type){
                    'address'=>!in_array($key,['hours','map'],true),'map'=>$key==='map','opening-hours'=>$key==='hours',default=>true
                };
            }
            $base['limit']=min(100,max(0,(int)($source['limit']??0)));
            $base['radius']=min(500,max(1,(int)($source['search_radius']??10)));
            $base['routes']=filter_var($source['show_route_planner']??true,FILTER_VALIDATE_BOOLEAN);
            return $base;
        }
        $isIndex = self::TYPES[$name] === 'csgs-seo/table-of-contents';
        if ($name === 'rank-math/related-posts') {
            return $base + ['layout'=>str_contains($base['className'] ?? '', 'list-') ? 'list' : 'grid']
                + array_intersect_key($source, array_flip(['title','number','showImage','showExcerpt','showDate','showTerms','imageSize']));
        }
        $base['titleWrapper'] = BlockSettings::tag($source['titleWrapper'] ?? $source['tagName'] ?? '', $isIndex ? 'h2' : 'h3');
        if ($name === 'aioseo/faq') {
            $answer = $this->answer(parse_blocks($html));
            if (is_wp_error($answer)) {
                return $answer;
            }
            $question = wp_kses(is_string($source['question'] ?? null) ? $source['question'] : '', SchemaBlocks::INLINE);
            $answer = $answer ?: wp_kses_post(is_string($source['answer'] ?? null) ? $source['answer'] : '');
            if (trim($question) === '' || trim($answer) === '') {
                return new WP_Error('faq', 'A pergunta ou a resposta do AIOSEO está incompleta.');
            }
            return $base + ['dynamic' => true, 'hideTitle' => true, 'listStyle' => 'none', 'items' => [[
                'label' => $question, 'text' => $answer, 'hidden' => !empty($source['hidden']),
            ]]];
        }
        if (in_array($name, ['yoast/faq-block', 'yoast/how-to-block'], true)) {
            $faq = $name === 'yoast/faq-block';
            $rows = $source[$faq ? 'questions' : 'steps'] ?? null;
            if (!is_array($rows) || !array_is_list($rows) || !$rows) {
                return new WP_Error('list', 'Confira a lista do Yoast.');
            }
            $items = [];
            foreach ($rows as $row) {
                $label = $row[$faq ? 'jsonQuestion' : 'jsonName'] ?? null;
                $text = $row[$faq ? 'jsonAnswer' : 'jsonText'] ?? null;
                if (!is_string($label) || !is_string($text) || ($faq && trim($label) === '') || trim($text) === '') {
                    return new WP_Error('item', 'Há um item do Yoast incompleto ou incompatível.');
                }
                $items[] = ['label' => wp_kses($label, SchemaBlocks::INLINE), 'text' => wp_kses_post($text),
                    'anchor' => SchemaBlocks::anchor($row['id'] ?? ''), 'image' => $this->image($row, 'full')];
            }
            $result = $base + ['items' => $items, 'dynamic' => true, 'hideTitle' => true,
                'listStyle' => $faq ? 'none' : (!empty($source['unorderedList']) ? 'unordered' : 'ordered')];
            if (!$faq) {
                $result += ['title' => wp_strip_all_tags(get_the_title($postId)), 'duration' => $this->duration($source),
                    'durationLabel' => $this->text($source['durationText'] ?? ''),
                    'description' => wp_kses_post(is_string($source['jsonDescription'] ?? null) ? $source['jsonDescription'] : '')];
            }
            return $result;
        }
        if ($name === 'rank-math/rich-snippet') {
            $owner = isset($source['post_id']) ? LegacySchema::id($source['post_id']) : 0;
            $alias = $source['id'] ?? '';
            if ($owner === null || !is_string($alias) || !$this->schema->legacyBlockModels($alias, $owner ?: $postId)) {
                return new WP_Error('model', 'Importe e ative o modelo original ou resolva a referência ambígua antes de converter.');
            }
            return $base + array_filter(['legacyOwner' => $owner ?: $postId, 'legacyAlias' => $alias,
                'fields' => $this->text($source['fields'] ?? '')]);
        }
        $base += array_filter(['legacyHtml' => $markup]);
        if ($isIndex) {
            $exclude = [];
            foreach ((array) ($source['excludeHeadings'] ?? []) as $level) {
                if (is_string($level) && preg_match('/^h[1-6]$/Di', $level)) {
                    $exclude[] = (int) substr($level, 1);
                }
            }
            $overrides = [];
            $headings = (array) ($source['headings'] ?? []);
            if ($name === 'yoast-seo/table-of-contents') {
                $headings = [];
                $links = new WP_HTML_Tag_Processor($markup);
                while ($links->next_tag('a')) {
                    $link = $links->get_attribute('href');
                    $level = $links->get_attribute('data-level');
                    $label = '';
                    while ($links->next_token() && !($links->get_tag() === 'A' && $links->is_tag_closer())) {
                        if ($links->get_token_type() === '#text') {
                            $label .= $links->get_modifiable_text();
                        }
                    }
                    $headings[] = ['link' => $link, 'content' => $label, 'level' => $level];
                }
            }
            $headings = array_reverse($headings);
            while ($headings) {
                $entry = array_pop($headings);
                if (!is_array($entry)) {
                    return new WP_Error('toc', 'Confira os títulos do índice.');
                }
                $target = $entry['anchor'] ?? '';
                if (is_string($entry['link'] ?? null) && str_starts_with($entry['link'], '#')) {
                    $target = rawurldecode(substr($entry['link'], 1));
                }
                if ($target = SchemaBlocks::anchor($target)) {
                    $level = (int) (($entry['editedLevel'] ?? 0) ?: ($entry['level'] ?? 0));
                    $overrides[] = array_filter(['anchor' => $target, 'hidden' => !empty($entry['disable']) || !empty($entry['hidden']),
                        'label' => $this->text(($entry['editedContent'] ?? '') ?: ($entry['content'] ?? '')),
                        'level' => $level >= 1 && $level <= 6 ? $level : 0]);
                }
                if (!empty($entry['headings']) && is_array($entry['headings'])) {
                    array_push($headings, ...array_reverse(array_values($entry['headings'])));
                }
            }
            $title = $this->text($source['title'] ?? '');
            if ($title === '' && preg_match('~<h2\b[^>]*>(.*?)</h2>~is', $markup, $match)) {
                $title = $this->text(html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'));
            }
            return $base + ['anchor' => $name === 'rank-math/toc-block' ? 'rank-math-toc' : '', 'title' => $title,
                'hideTitle' => $title === '', 'minLevel' => 1, 'maxLevel' => min(6, max(1, (int) ($source['maxHeadingLevel'] ?? 6))),
                'excludeLevels' => array_values(array_unique($exclude)), 'overrides' => $overrides,
                'listStyle' => match ($source['listStyle'] ?? 'ul') { 'ol', 'ordered' => 'ordered', 'div', 'none' => 'none', default => 'unordered' }];
        }
        $faq = $name === 'rank-math/faq-block';
        $rows = $source[$faq ? 'questions' : 'steps'] ?? null;
        if (!is_array($rows) || !array_is_list($rows)) {
            return new WP_Error('items', 'Lista de itens inválida.');
        }
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['title'] ?? '') || !is_string($row['content'] ?? '')) {
                return new WP_Error('items', 'Um item está em formato não reconhecido.');
            }
            $items[] = [
                'label' => wp_kses($row['title'] ?? '', SchemaBlocks::INLINE), 'text' => wp_kses_post($row['content'] ?? ''),
                'anchor' => SchemaBlocks::anchor($row['id'] ?? '') ?: ($faq ? 'rm-faq-' . md5($row['title'] ?? '') : ''),
                'hidden' => empty($row['visible']),
                'image' => $this->image($row, $source['sizeSlug'] ?? 'full'),
                'imageID' => LegacySchema::id($row['imageID'] ?? 0) ?: 0,
                'imageAlt' => $this->text($row['imageAlt'] ?? ''),
            ];
        }
        $anchor = $faq ? 'rank-math-faq' : 'rank-math-howto';
        $destination = $base + ['anchor' => $anchor, 'items' => $items, 'dynamic' => true, 'hideTitle' => true, 'legacyFormat' => !$faq,
            'listStyle' => match ($source['listStyle'] ?? '') { 'unordered', 'ul' => 'unordered', 'numbered', 'ol' => 'ordered', default => 'none' }];
        if (!$faq) {
            $destination += ['title' => wp_strip_all_tags(get_the_title($postId)),
                'description' => wp_kses_post(is_string($source['description'] ?? null) ? $source['description'] : ''),
                'image' => $this->image($source, $source['mainSizeSlug'] ?? 'full'), 'duration' => $this->duration($source),
                'imageID' => LegacySchema::id($source['imageID'] ?? 0) ?: 0,
                'durationLabel' => $this->text($source['timeLabel'] ?? ''),
                'estimatedCost' => $this->text($source['estimatedCost'] ?? ''),
                'costCurrency' => $this->text($source['estimatedCostCurrency'] ?? ''),
                'supply' => sanitize_textarea_field($source['supply'] ?? ''),
                'tools' => sanitize_textarea_field($source['tools'] ?? ''),
                'material' => $this->text($source['material'] ?? '')];
        }
        return $destination;
    }

    private function staticAnswer(array $block): bool
    {
        if (!in_array($block['blockName'], ['core/paragraph', 'core/image', 'core/list', 'core/list-item', 'core/quote',
            'core/heading', 'core/group', 'core/html', 'core/code', 'core/preformatted', 'core/table'], true)) {
            return false;
        }
        foreach ($block['innerBlocks'] as $child) {
            if (!$this->staticAnswer($child)) {
                return false;
            }
        }
        return true;
    }

    private function answer(array $blocks): string|WP_Error
    {
        $parts = [];
        foreach ($blocks as $block) {
            if ($block['blockName'] === null) {
                continue;
            }
            if (!$this->staticAnswer($block)) {
                return new WP_Error('answer', 'A resposta contém um bloco dinâmico ou não reconhecido. O original será mantido.');
            }
            $parts[] = trim(render_block($block));
        }
        return trim(wp_kses_post(implode("\n", $parts)));
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? sanitize_text_field($value) : '';
    }

    private function image(array $row, mixed $size): string
    {
        $url = Settings::url($row['imageUrl'] ?? '');
        $id = LegacySchema::id($row['imageID'] ?? null);
        return $url !== '' || !$id ? $url : (wp_get_attachment_image_url($id, is_string($size) && $size !== '' ? $size : 'full') ?: '');
    }

    private function duration(array $source): string
    {
        if (empty($source['hasDuration'])) {
            return '';
        }
        $day = min(9999, absint($source['days'] ?? ''));
        $hour = min(9999, absint($source['hours'] ?? ''));
        $minute = min(9999, absint($source['minutes'] ?? ''));
        $time = ($hour ? $hour . 'H' : '') . ($minute ? $minute . 'M' : '');
        return $day || $time !== '' ? 'P' . ($day ? $day . 'D' : '') . ($time !== '' ? 'T' . $time : '') : '';
    }
}
