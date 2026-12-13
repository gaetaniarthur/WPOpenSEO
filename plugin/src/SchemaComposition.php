<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class SchemaComposition
{
    public const CAROUSEL_TYPES = ['Course', 'Movie', 'Recipe', 'Restaurant'];

    public static function overlay(array $node, array $fields): array
    {
        foreach ($fields as $key => $value) {
            if (is_array($value) && !array_is_list($value) && is_array($node[$key] ?? null) && !array_is_list($node[$key])) {
                $node[$key] = self::overlay($node[$key], $value);
            } else {
                $node[$key] = $value;
            }
        }
        return $node;
    }

    public static function primary(array &$nodes, string $primaryId, string $pageId): void
    {
        $index = array_search($primaryId, array_map(static fn ($node) => $node['@id'] ?? '', $nodes), true);
        if ($index === false || $primaryId === $pageId) {
            return;
        }
        $primary = &$nodes[$index];
        $primary['mainEntityOfPage'] = ['@id' => $pageId];
        $canNest = !array_intersect((array) $primary['@type'], ['FAQPage', 'HowTo']);
        foreach ($nodes as $i => &$node) {
            if ($i === $index || ($node['@id'] ?? '') === $pageId) {
                continue;
            }
            if (($node['mainEntityOfPage']['@id'] ?? '') === $pageId || ($node['mainEntityOfPage'] ?? '') === $pageId) {
                unset($node['mainEntityOfPage']);
            }
            if ($canNest && (LegacySchema::hasType($node, 'FAQPage') || LegacySchema::hasType($node, 'HowTo'))) {
                $subjects = $primary['subjectOf'] ?? [];
                $subjects = is_array($subjects) && array_is_list($subjects) ? $subjects : [$subjects];
                $subjects[] = $node;
                $primary['subjectOf'] = $subjects;
                unset($nodes[$i]);
            }
        }
        unset($node, $primary);
        $nodes = array_values($nodes);
    }

    public static function insert(array &$nodes, array $insertions, string $pageId, string $authorId): void
    {
        foreach ($insertions as [$target, $children]) {
            $merge = !empty($target['merge']);
            $type = $target['type'];
            $preferred = $merge || !empty($target['placement']) ? match ($type) {
                'WebPage' => $pageId,
                'ProfilePage' => $authorId,
                default => '',
            } : '';
            $index = null;
            foreach ($nodes as $position => $node) {
                if ($preferred !== '' && ($node['@id'] ?? '') === $preferred) {
                    $index = $position;
                    break;
                }
                if ($index === null && LegacySchema::hasType($node, $type)) {
                    $index = $position;
                }
            }
            if ($index === null) {
                continue;
            }
            if (!$merge) {
                $nodes[$index][$target['property']] ??= count($children) === 1 ? $children[0] : $children;
                continue;
            }
            foreach ($children as $child) {
                foreach (array_diff_key($child, array_fill_keys(['@id', '@type', 'metadata', 'isPrimary', 'isCustom', 'isTemplate'], true)) as $key => $value) {
                    $nodes[$index][$key] ??= $value;
                }
            }
        }
    }

    public static function carousel(array $nodes, string $url, array $anchors): array
    {
        $eligible = [];
        $reserved = array_fill_keys(array_filter(array_column($nodes, '@id'), 'is_string'), true);
        foreach ($nodes as $index => $node) {
            foreach (self::CAROUSEL_TYPES as $type) {
                if (LegacySchema::hasType($node, $type)) {
                    $eligible[$index] = $node;
                    break;
                }
            }
        }
        if (count($eligible) < 2 || self::hasCarousel($nodes, $eligible)) {
            return $nodes;
        }
        $items = [];
        foreach ($eligible as $index => $node) {
            if (empty($node['@id'])) {
                $node['@id'] = self::availableId($url, 'carousel-item-' . count($items), $reserved);
            }
            $anchor = $anchors[$node['@id']] ?? '';
            $destination = Settings::url($node['url'] ?? '');
            $node['url'] = $anchor !== '' ? $url . '#' . rawurlencode($anchor) : ($destination ?: $url);
            $items[] = ['@type' => 'ListItem', 'position' => count($items) + 1, 'item' => $node];
            unset($nodes[$index]);
        }
        $nodes[] = ['@type' => 'ItemList', '@id' => self::availableId($url, 'carousel', $reserved), 'itemListElement' => $items];
        return array_values($nodes);
    }

    private static function availableId(string $url, string $fragment, array &$reserved): string
    {
        $base = $id = $url . '#' . $fragment;
        for ($i = 2; isset($reserved[$id]); ++$i) {
            $id = $base . '-' . $i;
        }
        $reserved[$id] = true;
        return $id;
    }

    private static function hasCarousel(array $nodes, array $eligible): bool
    {
        $ids = array_fill_keys(array_filter(array_column($eligible, '@id'), 'is_string'), true);
        foreach ($nodes as $node) {
            if (!LegacySchema::hasType($node, 'ItemList') || !is_array($node['itemListElement'] ?? null)) {
                continue;
            }
            $items = $node['itemListElement'];
            $matches = [];
            foreach (array_is_list($items) ? $items : [$items] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $id = $item['item']['@id'] ?? $item['url'] ?? '';
                if (is_string($id) && isset($ids[$id])) {
                    $matches[$id] = true;
                }
            }
            if (count($matches) >= count($eligible)) {
                return true;
            }
        }
        return false;
    }
}
