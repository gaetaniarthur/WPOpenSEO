<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class Monitor404
{
    public const OPTION = 'csgs_seo_monitor_404';
    public const EVENT = 'csgs_seo_monitor_404_cleanup';
    public const MAX_PATH_LENGTH = 255;
    public const PER_PAGE = 40;
    public const MAX_ROWS = 10000;
    private const STORAGE = 'csgs_seo_404_storage';
    private const DETAILS_STORAGE = 'csgs_seo_404_details_storage';
    private const MAX_QUERY_LENGTH = 384;
    private const PRUNE_BATCH = 1000;

    public function register(): void
    {
        add_action('add_option_' . self::OPTION, [$this, 'prepareStorage'], 10, 0);
        add_action('update_option_' . self::OPTION, [$this, 'prepareStorage'], 10, 0);
        add_action('admin_init', [$this, 'prepareStorage']);
        add_action(self::EVENT, [$this, 'prune']);
    }

    public function registerFrontend(): void
    {
        if ($this->options()['enabled'] && $this->ready()) {
            add_action('wp', [$this, 'observe'], 0);
        }
    }

    public function options(): array
    {
        $stored = get_option(self::OPTION, []);
        $defaults = ['enabled' => false, 'retention' => 30, 'limit' => self::MAX_ROWS, 'ignore' => [], 'detailed' => false, 'query_keys' => []];
        return is_array($stored) ? array_replace($defaults, $stored) : $defaults;
    }

    public function sanitize(mixed $input): array
    {
        $input = is_array($input) ? $input : [];
        $days = filter_var($input['retention'] ?? null, FILTER_VALIDATE_INT);
        $limit = filter_var($input['limit'] ?? null, FILTER_VALIDATE_INT);
        $ignore = $input['ignore'] ?? '';
        $lines = is_array($ignore) ? array_filter($ignore, 'is_string')
            : (is_string($ignore) ? (preg_split('/\R/', $ignore, 101) ?: []) : []);
        $patterns = [];
        foreach (array_slice($lines, 0, 100) as $line) {
            $line = trim($line);
            if (!str_starts_with($line, '/') || strlen($line) > self::MAX_PATH_LENGTH + 1
                || preg_match('~[\x00-\x20\x7f?#\\\\^$]~', $line)) {
                continue;
            }
            $prefix = str_ends_with($line, '*');
            $path = $prefix ? substr($line, 1, -1) : substr($line, 1);
            if ($path === '' || $path[0] === '/' || str_contains($path, '*') || wp_check_invalid_utf8($path) === '') {
                continue;
            }
            $normalized = $prefix && str_ends_with($path, '/') ? Redirects::normalize($path) . '/' : Redirects::normalize($path);
            $patterns[] = '/' . $normalized . ($prefix ? '*' : '');
        }
        $detailed = in_array($input['detailed'] ?? false, ['1', true], true);
        $rawKeys = $input['query_keys'] ?? '';
        $keys = is_array($rawKeys) ? array_filter($rawKeys, 'is_string')
            : (is_string($rawKeys) ? (preg_split('/[\s,]+/', trim($rawKeys), 100) ?: []) : []);
        $keys = array_filter($keys, static fn (string $key): bool =>
            preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,39}$/D', $key) === 1
            && !preg_match('/(?:^|[_.-])(?:pass|password|pwd|token|nonce|secret|auth|cookie|key)(?:[_.-]|$)/i', $key));
        return [
            'enabled' => in_array($input['enabled'] ?? false, ['1', true], true),
            'retention' => $days === false ? 30 : max(0, min(365, $days)),
            'limit' => $limit === false ? self::MAX_ROWS : max(1, min(self::MAX_ROWS, $limit)),
            'ignore' => array_values(array_unique($patterns)),
            'detailed' => $detailed,
            'query_keys' => array_slice(array_values(array_unique($keys)), 0, 12),
        ];
    }

    public function prepareStorage(bool $forImport = false): void
    {
        $options = $this->options();
        if (($forImport || $options['enabled']) && (!$this->ready() || ($options['detailed'] && !$this->detailsReady()))) {
            global $wpdb;
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $table = $this->table();
            $charset = $wpdb->get_charset_collate();
            $details = $options['detailed'] ? "
                query_string varbinary(384) NOT NULL DEFAULT '',
                referer_origin varchar(255) NOT NULL DEFAULT '',
                user_agent varchar(255) NOT NULL DEFAULT ''," : '';
            dbDelta("CREATE TABLE $table (
                path_hash char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                path varbinary(255) NOT NULL,
                hits bigint unsigned NOT NULL DEFAULT 1,
                first_seen datetime NOT NULL,
                last_seen datetime NOT NULL,$details
                PRIMARY KEY  (path_hash),
                KEY last_seen (last_seen,path_hash),
                KEY hits (hits,last_seen,path_hash)
            ) $charset;");
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table) {
                update_option(self::STORAGE, '1', true);
                if ($options['detailed']) {
                    $columns = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $table));
                    if (!array_diff(['query_string', 'referer_origin', 'user_agent'], $columns)) {
                        update_option(self::DETAILS_STORAGE, '1', true);
                    }
                }
            }
        }
        if ($this->ready() && !wp_next_scheduled(self::EVENT)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::EVENT);
        }
    }

    public static function unschedule(): void
    {
        wp_unschedule_hook(self::EVENT);
    }

    public function ready(): bool
    {
        return get_option(self::STORAGE) === '1';
    }

    public function detailsReady(): bool
    {
        return $this->ready() && get_option(self::DETAILS_STORAGE) === '1';
    }

    public function observe(): void
    {
        if (is_preview() || !in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
            return;
        }
        add_action('shutdown', [$this, 'capture'], PHP_INT_MAX);
    }

    public function capture(): void
    {
        if (http_response_code() !== 404) {
            return;
        }
        $request = $_SERVER['REQUEST_URI'] ?? '';
        $path = Redirects::requestPath($request);
        if ($path === null || strlen($path) > self::MAX_PATH_LENGTH || Redirects::protectedPath($path)
            || preg_match('~[?#^$*]|%(?:0[0-9A-F]|1[0-9A-F]|7F)~i', $path)
            || wp_check_invalid_utf8($path) === '') {
            return;
        }
        $options = $this->options();
        foreach ($options['ignore'] as $pattern) {
            $match = substr($pattern, 1);
            if (str_ends_with($match, '*') ? str_starts_with($path, substr($match, 0, -1)) : $path === $match) {
                return;
            }
        }
        $details = $options['detailed'] && $this->detailsReady()
            ? [$this->queryString($request, $options['query_keys']), $this->refererOrigin(),
                sanitize_text_field(wp_check_invalid_utf8(substr(wp_unslash($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)))]
            : null;
        $this->record($path, $options['retention'], $details, $options['limit']);
    }

    public function rows(string $search, string $order, int $page, int $limit = self::PER_PAGE + 1, array $range = []): array
    {
        if (!$this->ready()) {
            return [];
        }
        global $wpdb;
        $sort = $order === 'hits' ? 'hits DESC, last_seen DESC, path_hash DESC' : 'last_seen DESC, path_hash DESC';
        $detailsReady = $this->detailsReady();
        $showDetails = $this->options()['detailed'] && $detailsReady;
        $columns = $showDetails ? ', query_string, referer_origin, user_agent' : '';
        $filter = 'last_seen >= %s';
        if ($detailsReady && !$showDetails) {
            $filter .= " AND query_string = ''";
        }
        $params = [$this->table(), $this->cutoff($this->options()['retention'])];
        $column = ($range['when'] ?? '') === 'first' ? 'first_seen' : 'last_seen';
        foreach (['date_from' => '>=', 'date_to' => '<'] as $key => $operator) {
            if (!empty($range[$key])) {
                $date = new \DateTimeImmutable($range[$key], wp_timezone());
                $filter .= " AND $column $operator %s";
                $params[] = gmdate('Y-m-d H:i:s', ($key === 'date_to' ? $date->modify('+1 day') : $date)->getTimestamp());
            }
        }
        if (!empty($range['min_hits'])) {
            $filter .= ' AND hits >= %d';
            $params[] = $range['min_hits'];
        }
        if ($search !== '') {
            $filter .= $showDetails ? " AND CONCAT(path, IF(query_string = '', '', CONCAT('?', query_string))) LIKE %s" : ' AND path LIKE %s';
            $params[] = '%' . $wpdb->esc_like($search) . '%';
        }
        return $wpdb->get_results($wpdb->prepare(
            "SELECT path_hash, path, hits, first_seen, last_seen$columns FROM %i
             WHERE $filter ORDER BY $sort LIMIT %d OFFSET %d",
            [...$params, min(self::MAX_ROWS, $limit), ($page - 1) * self::PER_PAGE],
        ), ARRAY_A) ?: [];
    }

    public function pathFor(string $hash): ?string
    {
        if (!$this->ready() || !preg_match('/^[0-9a-f]{64}$/D', $hash)) {
            return null;
        }
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare(
            'SELECT path FROM %i WHERE path_hash = %s AND last_seen >= %s',
            $this->table(), $hash, $this->cutoff($this->options()['retention']),
        ));
    }

    public function delete(string $hash): bool
    {
        if (!$this->ready() || !preg_match('/^[0-9a-f]{64}$/D', $hash)) {
            return false;
        }
        global $wpdb;
        return $wpdb->delete($this->table(), ['path_hash' => $hash]) === 1;
    }

    public function prune(): void
    {
        if (!$this->ready()) {
            return;
        }
        global $wpdb;
        $table = $this->table();
        $expired = $wpdb->query($wpdb->prepare(
            'DELETE FROM %i WHERE last_seen < %s ORDER BY last_seen, path_hash LIMIT %d',
            $table, $this->cutoff($this->options()['retention']), self::PRUNE_BATCH,
        ));
        $boundary = $wpdb->get_row($wpdb->prepare(
            'SELECT last_seen, path_hash FROM %i ORDER BY last_seen DESC, path_hash DESC LIMIT 1 OFFSET %d',
            $table, max(0, (int) $this->options()['limit'] - 1),
        ), ARRAY_A);
        $overflow = 0;
        if ($boundary) {
            $overflow = $wpdb->query($wpdb->prepare(
                'DELETE FROM %i WHERE last_seen < %s OR (last_seen = %s AND path_hash < %s)
                 ORDER BY last_seen, path_hash LIMIT %d',
                $table, $boundary['last_seen'], $boundary['last_seen'], $boundary['path_hash'], self::PRUNE_BATCH,
            ));
        }
        if (($expired === self::PRUNE_BATCH || $overflow === self::PRUNE_BATCH) && !wp_next_scheduled(self::EVENT, ['batch'])) {
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::EVENT, ['batch']);
        }
    }

    private function queryString(string $request, array $keys): string
    {
        $query = explode('?', $request, 2)[1] ?? '';
        if (!$keys || strlen($query) > 4096) {
            return '';
        }
        $values = [];
        foreach (explode('&', $query) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $key = urldecode($key);
            if (!in_array($key, $keys, true) || isset($values[$key])) {
                continue;
            }
            $value = urldecode($value);
            if (strlen($value) <= 80 && preg_match('//u', $value) && !preg_match('/[\x00-\x1f\x7f]/', $value)) {
                $values[$key] = $value;
            }
        }
        ksort($values, SORT_STRING);
        $encoded = [];
        $size = 0;
        foreach ($values as $key => $value) {
            $field = rawurlencode($key) . '=' . rawurlencode($value);
            $size += strlen($field) + (int) ($encoded !== []);
            if ($size > self::MAX_QUERY_LENGTH) {
                break;
            }
            $encoded[] = $field;
        }
        return implode('&', $encoded);
    }

    private function refererOrigin(): string
    {
        $parts = wp_parse_url(substr(wp_unslash($_SERVER['HTTP_REFERER'] ?? ''), 0, 4096));
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || !preg_match('/^[a-z0-9.:\[\]-]{1,230}$/iD', $parts['host'] ?? '')) {
            return '';
        }
        return $parts['scheme'] . '://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    private function record(string $path, int $retention, ?array $details, int $limit): void
    {
        global $wpdb;
        $now = gmdate('Y-m-d H:i:s');
        $cutoff = $this->cutoff($retention);
        $query = $details[0] ?? '';
        $key = hash('sha256', $query === '' ? $path : $path . '?' . $query);
        $columns = $details === null ? '' : ', query_string, referer_origin, user_agent';
        $placeholders = $details === null ? '' : ', %s, %s, %s';
        $detailUpdates = $details === null ? '' : ', referer_origin = IF(last_seen <= %s, %s, referer_origin),
            user_agent = IF(last_seen <= %s, %s, user_agent)';
        $params = [$this->table(), $key, $path, $now, $now, ...($details ?? []), $cutoff, $cutoff, $now, $now];
        if ($details !== null) {
            array_push($params, $now, $details[1], $now, $details[2]);
        }
        $params[] = $now;
        $previous = $wpdb->suppress_errors();
        try {
            $inserted = $wpdb->query($wpdb->prepare(
                "INSERT INTO %i (path_hash, path, hits, first_seen, last_seen$columns) VALUES (%s, %s, 1, %s, %s$placeholders)
                 ON DUPLICATE KEY UPDATE hits = IF(last_seen < %s, 1, hits + 1),
                 first_seen = IF(last_seen < %s, %s, LEAST(first_seen, %s))$detailUpdates, last_seen = GREATEST(last_seen, %s)",
                $params,
            ));
            if ($inserted && class_exists(ChangeJournal::class)) {
                ChangeJournal::after404($key,$now);
            }
            if ($inserted === 1 && $limit < self::MAX_ROWS) {
                $this->prune();
            }
        } finally {
            $wpdb->suppress_errors($previous);
        }
    }

    private function cutoff(int $retention): string
    {
        return $retention === 0 ? '1000-01-01 00:00:00' : gmdate('Y-m-d H:i:s', time() - $retention * DAY_IN_SECONDS);
    }

    public function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'csgs_seo_404';
    }
}
