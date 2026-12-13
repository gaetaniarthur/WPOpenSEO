<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class Listing
{
    public const OPTIONS = ['canonical', 'adjacent', 'collection'];

    public static function context(): string
    {
        return match (true) {
            is_search() => 'search',
            is_home() => is_front_page() ? 'front' : 'blog',
            is_category() => 'category',
            is_tag() => 'post_tag',
            is_tax() => get_queried_object()->taxonomy ?? '',
            is_post_type_archive() => 'archive-' . (get_queried_object()->name ?? ''),
            is_author() => 'author',
            is_date() => 'date',
            default => '',
        };
    }

    public static function url(int $page, string $context, array $queryArgs = []): string
    {
        $url = get_pagenum_link($page, false);
        [$base, $query] = array_pad(explode('?', $url, 2), 2, '');
        parse_str($query, $args);
        $route = match (true) {
            $context === 'blog' => ['page_id'],
            $context === 'search' => ['s', 'post_type'],
            $context === 'category' => ['cat', 'category_name'],
            $context === 'post_tag' => ['tag', 'tag_id'],
            $context === 'author' => ['author', 'author_name'],
            $context === 'date' => ['m', 'year', 'monthnum', 'day'],
            str_starts_with($context, 'archive-') => ['post_type'],
            $context === 'front' => [],
            default => ['taxonomy', 'term', get_taxonomy($context)->query_var ?? ''],
        };
        $allowed = array_filter([...$route, ...$queryArgs], 'is_string');
        $args = array_intersect_key($args, array_fill_keys(['paged', ...$allowed], true));
        ksort($args, SORT_STRING);
        $query = http_build_query($args, '', '&', PHP_QUERY_RFC3986);
        return Settings::url($base . ($query !== '' ? '?' . $query : ''));
    }
}
