<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;

final class IndexNow
{
    public const OPTION = 'csgs_seo_indexnow';
    public const EVENT = 'csgs_seo_indexnow_send';
    public const LOG = 'csgs_seo_indexnow_history';
    public const ARCHIVE = 'csgs_seo_indexnow_archive';
    private const NEXT = 'csgs_seo_indexnow_next';
    private const ENDPOINT = 'https://api.indexnow.org/indexnow';
    private array $before = [];

    public function __construct(private Settings $settings)
    {
    }

    public function register(): void
    {
        add_action('init', [$this, 'serve'], 1);
        add_action('pre_post_update', [$this, 'remember']);
        // WordPress may suffix the slug before pre_post_update runs.
        add_action('wp_trash_post', [$this, 'remember']);
        add_action('wp_after_insert_post', [$this, 'changed'], 100, 2);
        add_action('before_delete_post', [$this, 'remember']);
        add_action('deleted_post', [$this, 'removed']);
        foreach (['added_post_meta','updated_post_meta','deleted_post_meta'] as $hook) {
            add_action($hook, function (mixed $meta, int $id, string $key): void {
                if ($key !== Settings::META || !$this->active() || array_key_exists($id, $this->before)) {
                    return;
                }
                $post = get_post($id);
                if ($post) {
                    $this->changed($id, $post);
                }
            }, 20, 3);
        }
        add_action(self::EVENT, [$this, 'process']);
        add_filter('cron_schedules', static function (array $schedules): array {
            $schedules['csgs_indexnow_minute'] = ['interval'=>60, 'display'=>'IndexNow · 1 minuto'];
            return $schedules;
        });
        add_action('init', [$this, 'schedule'], 100);
    }

    public function config(): array
    {
        return (array) get_option(self::OPTION, []) + ['enabled'=>false, 'key'=>'', 'types'=>['post','page']];
    }

    public function schedule(): void
    {
        if ($this->config()['enabled'] && !wp_next_scheduled(self::EVENT)) {
            wp_schedule_event(time() + 60, 'csgs_indexnow_minute', self::EVENT);
        }
    }

    public function configure(bool $enabled, array $types, bool $rotate = false): bool
    {
        global $wpdb;
        $config = $this->config();
        if (($enabled || $rotate) && !$config['key']) {
            $created = $wpdb->query($wpdb->prepare("CREATE TABLE IF NOT EXISTS %i (
                hash char(64) PRIMARY KEY, url text NOT NULL, token char(36) NOT NULL,
                object_id bigint unsigned NOT NULL, source varchar(16) NOT NULL,
                attempts tinyint unsigned NOT NULL, due bigint unsigned NOT NULL, KEY pending (due)
            ) ENGINE=InnoDB", $this->table()));
            if ($created === false) {
                return false;
            }
        }
        $key = $rotate || ($enabled && !$config['key']) ? bin2hex(random_bytes(16)) : $config['key'];
        $types = array_values(array_intersect(Settings::types(), $types));
        $next = compact('enabled', 'key', 'types');
        if ($next !== $config && !update_option(self::OPTION, $next, false)) {
            return false;
        }
        if (!$enabled) {
            wp_unschedule_hook(self::EVENT);
        } else {
            $this->schedule();
        }
        return true;
    }

    public function active(): bool
    {
        $config = $this->config();
        return $config['enabled'] && $config['key'] && !Settings::rankMathActive()
            && $this->settings->get()['enabled'] && get_option('blog_public');
    }

    public function keyUrl(): string
    {
        return home_url('/' . $this->config()['key'] . '.txt');
    }

    public function serve(): void
    {
        if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','HEAD'], true)
            || !preg_match('~/[a-f0-9]{32}\.txt$~D', $_SERVER['REQUEST_URI'] ?? '')
            || !$this->active() || wp_parse_url($this->keyUrl(), PHP_URL_PATH) !== $_SERVER['REQUEST_URI']) {
            return;
        }
        nocache_headers();
        status_header(200);
        header('Content-Type: text/plain; charset=UTF-8');
        header('X-Robots-Tag: noindex');
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            echo $this->config()['key'];
        }
        exit;
    }

    private function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'csgs_seo_indexnow';
    }

    public function count(): int
    {
        global $wpdb;
        return !$this->config()['key'] ? 0 : (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $this->table()));
    }

    public function cancel(): bool
    {
        global $wpdb;
        return !$this->config()['key'] || $wpdb->query($wpdb->prepare('DELETE FROM %i', $this->table())) !== false;
    }

    public function pending(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT url,source,attempts,due FROM %i ORDER BY due,hash LIMIT 100', $this->table()
        ));
        $next = (int) get_option(self::NEXT, 0);
        foreach ($rows as $entry) {
            $entry->due = max((int) $entry->due, $next);
        }
        return $rows;
    }

    public function url(string $url): ?string
    {
        $home = home_url('/');
        if (strlen($url) > 2048 || !str_starts_with($url, $home) || preg_match('~[\x00-\x20\\\\#]~', $url)
            || esc_url_raw($url, ['http','https']) !== $url) {
            return null;
        }
        $query = wp_parse_url($url, PHP_URL_QUERY);
        if ($query !== null && !preg_match('/^(?:p|page_id)=[1-9]\d*$/D', $query)) {
            return null;
        }
        $path = rawurldecode(substr($url, strlen($home)));
        if (preg_match('~^(?:/|wp-admin(?:/|$)|wp-login\.php|wp-json(?:/|$)|[a-f0-9]{32}\.txt)|(?:^|/)\.\.?(?:/|$)|[\x00-\x1f\\\\]~i', $path)) {
            return null;
        }
        return $url;
    }

    public function published(?WP_Post $post): ?string
    {
        if (!$post || $post->post_status !== 'publish' || $post->post_password !== ''
            || !in_array($post->post_type, Settings::types(), true)) {
            return null;
        }
        if ($post->post_type === 'product' && function_exists('wc_get_product')) {
            $product = wc_get_product($post->ID);
            if (!$product || !$product->is_visible()) {
                return null;
            }
        }
        $fields = $this->settings->postFields($post, $this->settings->get(), $this->settings->titles(), $this->settings->readingPages());
        return $this->url(Sitemap::indexablePostUrl($post, $fields) ?? '');
    }

    public function remember(int $id): void
    {
        if (array_key_exists($id, $this->before)) {
            return;
        }
        $post = get_post($id);
        if ($post && in_array($post->post_type, $this->config()['types'], true) && $this->active()) {
            $this->before[$id] = $this->published($post);
        }
    }

    public function removed(int $id): void
    {
        if (!empty($this->before[$id])) {
            $this->enqueue($this->before[$id], 'removed', $id);
        }
        unset($this->before[$id]);
    }

    public function changed(int $id, WP_Post $post): void
    {
        $previous = $this->before[$id] ?? null;
        unset($this->before[$id]);
        if (!in_array($post->post_type, $this->config()['types'], true) || !$this->active()
            || wp_is_post_autosave($id) || wp_is_post_revision($id) || (defined('WP_IMPORTING') && WP_IMPORTING)) {
            return;
        }
        $url = $this->published($post);
        if ($previous && $previous !== $url) {
            $this->enqueue($previous, 'removed', $id);
        }
        if ($url) {
            $this->enqueue($url, 'auto', $id);
        }
    }

    public function enqueue(string $url, string $source, int $id = 0): bool
    {
        global $wpdb;
        if (!$this->active() || !$this->url($url) || !in_array($source, ['auto','manual','removed'], true)) {
            return false;
        }
        $hash = hash('sha256', $url);
        $token = wp_generate_uuid4();
        // A newer edit must survive completion of an in-flight request.
        return $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (hash,url,token,object_id,source,attempts,due) VALUES (%s,%s,%s,%d,%s,0,%d)
             ON DUPLICATE KEY UPDATE token=%s,object_id=%d,source=%s,attempts=0,due=%d",
            $this->table(), $hash, $url, $token, $id, $source, time(), $token, $id, $source, time()
        )) !== false;
    }

    private function eligible(object $entry): bool
    {
        if (!$this->url($entry->url)) {
            return false;
        }
        $post = $entry->object_id ? get_post((int) $entry->object_id) : null;
        if ($entry->source !== 'manual' && $post && !in_array($post->post_type, $this->config()['types'], true)) {
            return false;
        }
        if ($entry->source === 'removed') {
            return true;
        }
        if (!$entry->object_id && $entry->source === 'manual') {
            $id = url_to_postid($entry->url);
            return !$id || $this->published(get_post($id)) === $entry->url;
        }
        return $this->published($post) === $entry->url;
    }

    public function process(): string
    {
        global $wpdb;
        if (!$this->active()) {
            return 'paused';
        }
        $lock = 'csgs_indexnow_' . md5(DB_NAME . $this->table());
        if (!(int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock))) {
            return 'busy';
        }
        try {
            if (time() < (int) get_option(self::NEXT, 0)) {
                return 'wait';
            }
            $table = $this->table();
            $batch = [];
            foreach ($wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE due<=%d ORDER BY due,hash LIMIT 100', $table, time())) as $row) {
                if ($this->eligible($row)) {
                    $batch[] = $row;
                } else {
                    $wpdb->delete($table, ['hash'=>$row->hash, 'token'=>$row->token]);
                }
            }
            if (!$batch) {
                return 'empty';
            }
            $payload = ['host'=>wp_parse_url(home_url('/'), PHP_URL_HOST), 'key'=>$this->config()['key'],
                'keyLocation'=>$this->keyUrl(), 'urlList'=>array_column($batch, 'url')];
            update_option(self::NEXT, time() + 5, false);
            $response = wp_remote_post(self::ENDPOINT, [
                'headers'=>['Content-Type'=>'application/json; charset=utf-8'], 'body'=>wp_json_encode($payload),
                'timeout'=>10, 'redirection'=>0, 'limit_response_size'=>4096,
            ]);
            $code = (int) wp_remote_retrieve_response_code($response);
            $retry = !$code || in_array($code, [408,429], true) || $code >= 500;
            $delay = (string) wp_remote_retrieve_header($response, 'retry-after');
            $seconds = ctype_digit($delay) ? (int) $delay : (int) strtotime($delay) - time();
            $cooldown = min(DAY_IN_SECONDS, max(60, $seconds));
            if ($retry) {
                update_option(self::NEXT, time() + $cooldown, false);
            }
            $log = get_option(self::LOG, []);
            $log[] = ['time'=>time(), 'status'=>$code, 'url'=>$batch[0]->url, 'count'=>count($batch),
                'source'=>implode(', ', array_unique(array_column($batch, 'source')))];
            update_option(self::LOG, array_slice($log, -100), false);
            $pending = false;
            foreach ($batch as $entry) {
                $where = ['hash'=>$entry->hash, 'token'=>$entry->token];
                if ($retry && $entry->attempts < 3) {
                    $pending = true;
                    $wpdb->update($table, ['attempts'=>$entry->attempts + 1,
                        'due'=>time() + max($cooldown, 60 * (2 ** $entry->attempts))], $where);
                } else {
                    $wpdb->delete($table, $where);
                }
            }
            return $pending ? 'retry' : (in_array($code, [200,202,204], true) ? 'received' : 'failed');
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    public static function import(array $rows, bool $apply): int
    {
        if ($apply && !ChangeJournal::active()) {
            global $wpdb;
            $result=ChangeJournal::batch('legacy-indexnow',[$wpdb->options],static function () use ($rows):array {
                ChangeJournal::watch(['option',self::ARCHIVE]);
                return ['count'=>self::import($rows,true)];
            });
            if (defined('WP_CLI') && WP_CLI && isset($result['journal'])) {
                \WP_CLI::line($result['journal']);
            }
            return $result['count'];
        }
        $archive = get_option(self::ARCHIVE, []);
        $before = count($archive);
        // The live submission log is a rolling window. Imported history is a separate, deduplicated archive.
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['url'] ?? null) || !is_numeric($row['time'] ?? null)
                || !is_numeric($row['status'] ?? null) || !isset($row['manual_submission'])) {
                continue;
            }
            preg_match('/ \[\+(\d+)\]$/', $row['url'], $extra);
            $url = preg_replace('/[?#].*| \[\+\d+\]$/', '', $row['url']);
            if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(wp_parse_url($url, PHP_URL_SCHEME), ['http','https'], true)
                || wp_parse_url($url, PHP_URL_USER) !== null || (int) $row['time'] <= 0) {
                continue;
            }
            $item = ['url'=>$url, 'time'=>(int) $row['time'], 'status'=>(int) $row['status'],
                'count'=>1 + (int) ($extra[1] ?? 0), 'source'=>$row['manual_submission'] ? 'manual' : 'auto'];
            $archive[hash('sha256', wp_json_encode($item))] = $item;
        }
        if ($apply && count($archive)>$before) {
            update_option(self::ARCHIVE, $archive, false);
            if (get_option(self::ARCHIVE)!==$archive) {
                throw new \RuntimeException('Falha ao confirmar o histórico de indexação.');
            }
        }
        return count($archive) - $before;
    }
}
