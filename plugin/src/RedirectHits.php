<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class RedirectHits
{
    private const STORAGE = 'csgs_seo_redirect_hits_storage';

    public static function prepare(): void
    {
        if (get_option(self::STORAGE) === '1') {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $table (
            rule_id char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            hits bigint unsigned NOT NULL DEFAULT 0,
            last_seen datetime NOT NULL,
            PRIMARY KEY  (rule_id)
        ) $charset;");
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table) {
            update_option(self::STORAGE, '1', true);
        }
    }

    public static function record(string $id): void
    {
        if (get_option(self::STORAGE) !== '1' || !wp_is_uuid($id)) {
            return;
        }
        global $wpdb;
        $previous = $wpdb->suppress_errors();
        try {
            $wpdb->query($wpdb->prepare(
                'INSERT INTO %i (rule_id, hits, last_seen) VALUES (%s, 1, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE hits = hits + 1, last_seen = GREATEST(last_seen, UTC_TIMESTAMP())',
                self::table(), $id,
            ));
        } finally {
            $wpdb->suppress_errors($previous);
        }
    }

    public static function totals(): array
    {
        if (get_option(self::STORAGE) !== '1') {
            return [];
        }
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare('SELECT rule_id, hits, last_seen FROM %i', self::table()), OBJECT_K) ?: [];
    }

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'csgs_seo_redirect_hits';
    }
}
