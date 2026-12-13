<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class SchemaBlockCard
{
    public static function review(array $node): string
    {
        $review = $node['review'] ?? [];
        $rating = $review['reviewRating'] ?? [];
        $author = $review['author']['name'] ?? '';
        if (!is_string($author) || !is_numeric($rating['ratingValue'] ?? null) || !is_numeric($rating['bestRating'] ?? null)) {
            return '';
        }
        $html = '<p><strong>' . esc_html($author) . '</strong> · ' . esc_html($rating['ratingValue'] . ' / ' . $rating['bestRating']) . '</p>';
        if (is_string($review['reviewBody'] ?? null)) {
            $html .= wpautop(esc_html($review['reviewBody']));
        }
        foreach (['positiveNotes' => 'Pontos positivos', 'negativeNotes' => 'Pontos negativos'] as $key => $heading) {
            $items = '';
            foreach ((array) ($review[$key]['itemListElement'] ?? []) as $item) {
                if (is_string($item['name'] ?? null)) {
                    $items .= '<li>' . esc_html($item['name']) . '</li>';
                }
            }
            if ($items !== '') {
                $html .= '<strong>' . $heading . '</strong><ul>' . $items . '</ul>';
            }
        }
        return '<section class="csgs-seo-review" aria-label="Avaliação">' . $html . '</section>';
    }

    public static function render(array $node): string
    {
        $title = $node['name'] ?? $node['headline'] ?? $node['title'] ?? '';
        $description = $node['description'] ?? '';
        $image = $node['image'] ?? $node['thumbnailUrl'] ?? '';
        if (is_array($image)) {
            $image = $image['url'] ?? $image['contentUrl'] ?? ($image[0] ?? '');
        }
        $source = Settings::url($image);
        $html = is_string($title) && $title !== '' ? '<h3>' . esc_html($title) . '</h3>' : '';
        if ($source !== '') {
            $html .= '<img loading="lazy" src="' . esc_url($source) . '" alt="">';
        }
        if (is_string($description) && $description !== '') {
            $html .= wpautop(wp_kses_post($description));
        }
        $types = array_map(static fn (string $type): string => str_replace(['https://schema.org/', 'http://schema.org/'], '', $type), (array) ($node['@type'] ?? []));
        $labels = ['datePublished' => 'Publicação', 'duration' => 'Duração', 'author' => 'Autor'];
        foreach ($types as $type) {
            $type = in_array($type, ['MusicGroup', 'MusicAlbum'], true) ? 'Music' : $type;
            foreach (SchemaPresets::fields($type) as $key => [$label]) {
                $labels[$key] = $label;
            }
        }
        $details = '';
        $offer = $node['offers'] ?? [];
        $values = $node + (is_array($offer) ? ['price' => $offer['price'] ?? null, 'currency' => $offer['priceCurrency'] ?? null] : []);
        foreach (array_diff_key($labels, array_fill_keys(['name', 'description', 'image', 'json'], true)) as $key => $label) {
            $value = $values[$key] ?? null;
            if (is_array($value)) {
                $value = $value['name'] ?? (array_is_list($value) && count(array_filter($value, 'is_string')) === count($value)
                    ? implode(', ', $value) : null);
            }
            if ((is_string($value) && $value !== '') || is_int($value) || is_float($value)) {
                $details .= '<dt>' . esc_html($label) . '</dt><dd>' . esc_html((string) $value) . '</dd>';
            }
        }
        if ($details !== '') {
            $html .= '<dl>' . $details . '</dl>';
        }
        $steps = $node['step'] ?? $node['recipeInstructions'] ?? [];
        if (is_string($steps) && $steps !== '') {
            $html .= wpautop(esc_html($steps));
        }
        if (is_array($steps) && array_is_list($steps)) {
            $items = '';
            foreach ($steps as $step) {
                $name = is_array($step) && is_string($step['name'] ?? null) ? $step['name'] : '';
                $text = is_array($step) ? ($step['text'] ?? '') : $step;
                if (is_string($text) && $text !== '') {
                    $items .= '<li>' . ($name === '' ? '' : '<strong>' . esc_html($name) . '</strong>')
                        . wpautop(wp_kses_post($text)) . '</li>';
                }
            }
            if ($items !== '') {
                $html .= '<ol>' . $items . '</ol>';
            }
        }
        $html .= self::review($node);
        return $html === '' ? '' : '<section class="csgs-seo-schema-card">' . $html . '</section>';
    }
}
