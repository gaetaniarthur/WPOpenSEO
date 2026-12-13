<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;

final class LinkAudit
{
    public const EVENT = 'csgs_seo_link_audit';
    public const PAGE = 'csgs-seo-links';
    public const PER_PAGE = 40;
    public const STATUSES = ['pending' => 'A verificar', 'ok' => 'Disponível', 'broken' => 'Quebrado', 'restricted' => 'Acesso restrito',
        'redirect' => 'Redirecionamento', 'unverified' => 'Sem confirmação', 'external' => 'Externo', 'safe'=>'Marcado como seguro'];
    private const STORAGE = 'csgs_seo_link_audit_storage';
    private const REQUEST = 'csgs_seo_link_audit_requested';
    private const SCAN = 'csgs_seo_link_audit_scan';

    public function __construct(private readonly LinkExtractor $extractor)
    {
    }

    public function register(): void
    {
        add_action(self::EVENT, [$this, 'run'], 10, 0);
        if (!$this->ready()) {
            return;
        }
        add_action('csgs_seo_link_content_changed', [$this, 'mark']);
        add_action('wp_after_insert_post', [$this, 'postSaved'], 10, 4);
        add_action('deleted_post', [$this, 'postRemoved'], 10, 2);
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
            add_action($hook, function (mixed $metaId, int $postId, string $key): void {
                if (in_array($key, ['_elementor_data', '_elementor_edit_mode'], true)) {
                    $post = get_post($postId);
                    if ($post instanceof WP_Post && $this->supported($post)) {
                        $this->mark($postId);
                    }
                }
            }, 10, 3);
        }
        add_action('csgs_seo_redirects_changed', [$this, 'requestScan']);
        foreach (['home', 'permalink_structure', 'page_on_front', 'show_on_front', 'page_for_posts'] as $option) {
            add_action('update_option_' . $option, [$this, 'requestScan']);
        }
        add_action('set_object_terms', function (int $id, mixed $terms, array $ids, string $taxonomy): void {
            if ($taxonomy === 'category' && str_contains((string) get_option('permalink_structure'), '%category%')) {
                $this->requestScan();
            }
        }, 10, 4);
        add_action('admin_init', [$this, 'ensureScheduled']);
    }

    public function ready(): bool
    {
        return get_option(self::STORAGE) === '1';
    }

    public function start(): bool
    {
        if (!class_exists(\DOMDocument::class)) {
            return false;
        }
        if (!$this->ready()) {
            global $wpdb;
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $charset = $wpdb->get_charset_collate();
            $documents = $this->documents();
            $links = $this->links();
            dbDelta("CREATE TABLE $documents (
                source_id bigint unsigned NOT NULL,
                token char(36) NOT NULL,
                pending tinyint unsigned NOT NULL DEFAULT 1,
                PRIMARY KEY  (source_id),
                KEY pending (pending,source_id)
            ) ENGINE=InnoDB $charset;");
            dbDelta("CREATE TABLE $links (
                source_id bigint unsigned NOT NULL,
                ordinal int unsigned NOT NULL,
                url text NOT NULL,
                url_hash char(64) NOT NULL,
                kind varchar(8) NOT NULL,
                target_id bigint unsigned NOT NULL DEFAULT 0,
                anchor text NOT NULL,
                rel varchar(150) NOT NULL,
                link_target varchar(40) NOT NULL,
                status varchar(12) NOT NULL,
                http_code smallint unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (source_id,ordinal),
                KEY target (target_id,source_id),
                KEY status (status,url_hash)
            ) ENGINE=InnoDB $charset;");
            foreach ([$documents, $links] as $table) {
                if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                    return false;
                }
            }
            update_option(self::STORAGE, '1', true);
        }
        $this->requestScan();
        return true;
    }

    public function ensureScheduled(): void
    {
        if (!wp_next_scheduled(self::EVENT)) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'hourly', self::EVENT);
        }
    }

    public static function unschedule(): void
    {
        wp_unschedule_hook(self::EVENT);
    }

    public function requestScan(): void
    {
        update_option(self::REQUEST, wp_generate_uuid4(), false);
        $this->ensureScheduled();
        $this->scheduleBatch();
    }

    private function scheduleBatch(): void
    {
        if (!wp_next_scheduled(self::EVENT, ['batch'])) {
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::EVENT, ['batch']);
        }
    }

    public function postSaved(int $id, WP_Post $post, bool $update, ?WP_Post $before): void
    {
        if ($post->post_type === 'wp_block') {
            $this->requestScan();
            return;
        }
        if (!$this->supported($post)) {
            if ($before && $this->supported($before)) {
                $this->mark($id);
                $this->requestScan();
            }
            return;
        }
        $this->mark($id);
        if (!$this->publicPost($post) && (!$before || !$this->publicPost($before))) {
            return;
        }
        foreach (['post_type', 'post_name', 'post_parent', 'post_status', 'post_password', 'post_author', 'post_date'] as $field) {
            if (!$update || !$before || $before->$field !== $post->$field) {
                $this->requestScan();
                break;
            }
        }
    }

    public function postRemoved(int $id, WP_Post $post): void
    {
        if ($post->post_type === 'wp_block') {
            $this->requestScan();
        } elseif ($this->supported($post)) {
            $this->mark($id);
            $this->requestScan();
        }
    }

    public function mark(int $id): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (source_id,token,pending) VALUES (%d,%s,1) ON DUPLICATE KEY UPDATE token=%s,pending=1',
            $this->documents(), $id, $token = wp_generate_uuid4(), $token,
        ));
        $this->scheduleBatch();
    }

    public function sourcesFor(string $url): array
    {
        if (!$this->ready()) {
            return [];
        }
        global $wpdb;
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT l.source_id FROM %i l JOIN %i d ON d.source_id=l.source_id
             WHERE l.url_hash=%s AND d.pending=0 ORDER BY l.source_id LIMIT 26',
            $this->links(), $this->documents(), hash('sha256', $url),
        )));
    }

    public function run(): void
    {
        if (!$this->ready()) {
            return;
        }
        global $wpdb;
        $lock = 'csgs_link_audit_' . md5(DB_NAME . '|' . $this->documents());
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== '1') {
            return;
        }
        try {
            $this->seedBatch();
            $queued = $wpdb->get_results($wpdb->prepare(
                'SELECT source_id,token FROM %i WHERE pending=1 ORDER BY source_id LIMIT 12', $this->documents(),
            ), ARRAY_A);
            foreach ($queued ?: [] as $row) {
                $post = get_post((int) $row['source_id']);
                $public = $post instanceof WP_Post && $this->supported($post) && $this->publicPost($post);
                $this->replace($row, $public ? $this->extractor->links($post) : [], $public);
            }
            $this->probeBatch();
            if (!$this->complete()) {
                $this->scheduleBatch();
            }
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private function seedBatch(): void
    {
        global $wpdb;
        $request = get_option(self::REQUEST, '');
        $scan = get_option(self::SCAN, []);
        $same = ($scan['token'] ?? null) === $request;
        if ($same && !empty($scan['done'])) {
            return;
        }
        $cursor = $same ? (int) ($scan['cursor'] ?? 0) : 0;
        $posts = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM %i WHERE ID>%d AND post_type IN ('post','page') AND post_status='publish'
             AND post_password='' ORDER BY ID LIMIT 48",
            $wpdb->posts, $cursor,
        ));
        if (!is_array($posts) || $wpdb->last_error !== '') {
            return;
        }
        foreach ($posts as $id) {
            $token = wp_generate_uuid4();
            $result = $wpdb->query($wpdb->prepare(
                'INSERT INTO %i (source_id,token,pending) VALUES (%d,%s,1) ON DUPLICATE KEY UPDATE token=%s,pending=1',
                $this->documents(), (int) $id, $token, $token,
            ));
            if ($result === false) {
                break;
            }
            $cursor = (int) $id;
        }
        $done = count($posts) < 48 && (!$posts || $cursor === (int) end($posts));
        update_option(self::SCAN, ['token' => $request, 'cursor' => $cursor, 'done' => $done], false);
    }

    private function replace(array $row, array $edges, bool $public): void
    {
        global $wpdb;
        $documents = $this->documents();
        $source = (int) $row['source_id'];
        if ($wpdb->query('START TRANSACTION') === false) {
            return;
        }
        $committed = false;
        try {
            $token = $wpdb->get_var($wpdb->prepare(
                'SELECT token FROM %i WHERE source_id=%d AND pending=1 FOR UPDATE', $documents, $source,
            ));
            if ($token !== $row['token'] || $wpdb->delete($this->links(), ['source_id' => $source], ['%d']) === false) {
                return;
            }
            foreach (array_chunk($edges, 50, true) as $chunk) {
                $values = [];
                foreach ($chunk as $ordinal => $edge) {
                    array_push($values, $source, $ordinal, $edge['url'], hash('sha256', $edge['url']), $edge['kind'],
                        $edge['target_id'], $edge['anchor'], $edge['rel'], $edge['target'], $edge['status']);
                }
                $placeholders = implode(',', array_fill(0, count($chunk), '(%d,%d,%s,%s,%s,%d,%s,%s,%s,%s)'));
                if ($wpdb->query($wpdb->prepare(
                    "INSERT INTO %i (source_id,ordinal,url,url_hash,kind,target_id,anchor,rel,link_target,status) VALUES $placeholders",
                    [$this->links(), ...$values],
                )) === false) {
                    return;
                }
            }
            $updated = $public ? $wpdb->update($documents, ['pending' => 0], ['source_id' => $source], ['%d'], ['%d'])
                : $wpdb->delete($documents, ['source_id' => $source], ['%d']);
            $committed = $updated !== false && $wpdb->query('COMMIT') !== false;
        } finally {
            if (!$committed) {
                $wpdb->query('ROLLBACK');
            }
        }
    }

    private function probeBatch(): void
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT url_hash, MIN(url) AS url FROM %i WHERE status='pending' GROUP BY url_hash LIMIT 6", $this->links(),
        ), ARRAY_A);
        $home = wp_parse_url(home_url('/'));
        foreach ($rows ?: [] as $row) {
            $address = wp_parse_url($row['url']);
            $code = 0;
            if (is_array($address) && is_array($home)
                && LinkExtractor::canProbe($address, $home, Redirects::requestPath($address['path'] ?? '/'))) {
                $response = wp_safe_remote_head($row['url'], [
                    'timeout' => 2, 'redirection' => 0, 'limit_response_size' => 1024,
                    'user-agent' => 'SEO Maxxing Link Audit',
                ]);
                $code = (int) wp_remote_retrieve_response_code($response);
            }
            $status = match (true) {
                in_array($code, [404, 410], true) => 'broken',
                in_array($code, [301, 302, 303, 307, 308], true) => 'redirect',
                $code >= 200 && $code < 300 => 'ok',
                default => 'unverified',
            };
            $wpdb->update($this->links(), ['status' => $status, 'http_code' => $code],
                ['url_hash' => $row['url_hash'], 'status' => 'pending'], ['%s', '%d'], ['%s', '%s']);
        }
    }

    public function extracted(): bool
    {
        if (!$this->ready()) {
            return false;
        }
        global $wpdb;
        $state = get_option(self::SCAN, []);
        if (empty($state['done']) || ($state['token'] ?? null) !== get_option(self::REQUEST, '')) {
            return false;
        }
        $pending = $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i WHERE pending=1 LIMIT 1', $this->documents()));
        if ($pending !== null || $wpdb->last_error !== '') {
            return false;
        }
        return true;
    }

    public function complete(): bool
    {
        if (!$this->extracted()) {
            return false;
        }
        global $wpdb;
        $probe = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE status='pending' LIMIT 1", $this->links()));
        return $probe === null && $wpdb->last_error === '';
    }

    /** Two queries for the entire listing. Health probes never change the editorial graph. */
    public function counts(array $ids): array
    {
        global $wpdb;
        $ids=array_values(array_filter(array_unique(array_map('absint',$ids))));
        if (!$ids || !$this->ready()) {
            return [];
        }
        $scan=get_option(self::SCAN,[]);
        $pending=empty($scan['done']) || ($scan['token']??'')!==get_option(self::REQUEST,'');
        $slots=implode(',',array_fill(0,count($ids),'%d'));
        $sources=$wpdb->get_results($wpdb->prepare(
            "SELECT d.source_id, d.pending, COUNT(CASE WHEN e.kind='internal' THEN 1 END) AS outgoing,
                COUNT(CASE WHEN e.kind='external' THEN 1 END) AS external,
                EXISTS(SELECT 1 FROM %i WHERE pending=1) AS queued
                FROM %i d LEFT JOIN %i e ON e.source_id=d.source_id
                WHERE d.source_id IN ($slots) GROUP BY d.source_id,d.pending",
            $this->documents(),$this->documents(),$this->links(),...$ids),ARRAY_A);
        if ($wpdb->last_error || !$sources) {
            return [];
        }
        $targets=$wpdb->get_results($wpdb->prepare(
            "SELECT target_id,COUNT(*) AS incoming FROM %i WHERE target_id IN ($slots) GROUP BY target_id",
            $this->links(),...$ids),ARRAY_A);
        if ($wpdb->last_error) {
            return [];
        }
        $totals=array_column($targets,'incoming','target_id');
        $counts=[];
        foreach ($sources as $row) {
            $id=(int)$row['source_id'];
            if (!$row['pending']) {
                $counts[$id]=['outgoing'=>(int)$row['outgoing'],'external'=>(int)$row['external'],
                    'incoming'=>(int)($totals[$id]??0),'pending'=>$pending || (bool)$row['queued']];
            }
        }
        return $counts;
    }

    public function contents(bool $orphans, int $page): array
    {
        if (!$this->ready() || ($orphans && !$this->extracted())) {
            return [];
        }
        global $wpdb;
        $documents = $this->documents();
        $links = $this->links();
        $incoming = "(SELECT COUNT(*) FROM $links e WHERE e.target_id=p.ID)";
        $filter = $orphans ? "AND $incoming=0" : '';
        return $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID,p.post_title,$incoming AS incoming,
                (SELECT COUNT(*) FROM %i e WHERE e.source_id=p.ID AND e.kind='internal') AS outgoing,
                (SELECT COUNT(*) FROM %i e WHERE e.source_id=p.ID AND e.kind='external') AS external
             FROM %i p JOIN %i d ON d.source_id=p.ID AND d.pending=0
             WHERE p.post_type IN ('post','page') AND p.post_status='publish' AND p.post_password=''
             $filter ORDER BY p.ID DESC LIMIT %d OFFSET %d",
            $links, $links, $wpdb->posts, $documents, self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE,
        ), ARRAY_A) ?: [];
    }

    public function rows(string $status, int $source, int $target, int $page, string $kind = '', ?array $after = null, int $pageSize=self::PER_PAGE): array
    {
        if (!$this->ready()) {
            return [];
        }
        global $wpdb;
        $where = ['d.pending=0', "p.post_type IN ('post','page')", "p.post_status='publish'", "p.post_password=''"];
        $params = [$this->links(), $this->documents(), $wpdb->posts];
        $external = ExternalLinkChecks::ready();
        $statusField = $external ? "IF(LEFT(x.status,5)='safe:','safe',COALESCE(x.status,e.status))" : 'e.status';
        $checked = $external ? ', ' . $statusField . ' AS status, COALESCE(x.http_code,e.http_code) AS http_code, x.checked_at' : '';
        $join = $external ? "LEFT JOIN %i x ON x.url_hash=e.url_hash AND e.kind='external'" : '';
        if ($external) {
            $params[] = ExternalLinkChecks::table();
        }
        if (isset(self::STATUSES[$status])) {
            $where[] = "$statusField=%s";
            $params[] = $status;
        }
        if (in_array($kind, ['internal', 'external'], true)) {
            $where[] = 'e.kind=%s';
            $params[] = $kind;
        }
        if ($source > 0) {
            $where[] = 'e.source_id=%d';
            $params[] = $source;
        }
        if ($target > 0) {
            $where[] = 'e.target_id=%d';
            $params[] = $target;
        }
        if ($after !== null) {
            $where[] = '(e.source_id<%d OR (e.source_id=%d AND e.ordinal>%d))';
            array_push($params, $after['source_id'], $after['source_id'], $after['ordinal']);
        }
        $conditions = implode(' AND ', $where);
        return $wpdb->get_results($wpdb->prepare(
            "SELECT e.*,p.post_title$checked FROM %i e JOIN %i d ON d.source_id=e.source_id JOIN %i p ON p.ID=e.source_id
             $join WHERE $conditions ORDER BY e.source_id DESC,e.ordinal LIMIT %d OFFSET %d",
            [...$params, $pageSize + 1, ($page - 1) * $pageSize],
        ), ARRAY_A) ?: [];
    }

    /** Traverse distinct public destinations without moving offsets when checks change the filter. */
    public function externalBatch(int $source, string $status, string $cursor, int $limit): array
    {
        if (!$this->ready()) {
            return [];
        }
        global $wpdb;
        $params = [$this->links(), $this->documents(), $wpdb->posts];
        $join = '';
        $where = '';
        if (ExternalLinkChecks::ready()) {
            $join='LEFT JOIN %i x ON x.url_hash=e.url_hash';
            $params[]=ExternalLinkChecks::table();
            $where=" AND (x.url_hash IS NULL OR LEFT(x.status,5)<>'safe:')";
        }
        if (isset(self::STATUSES[$status])) {
            $where .= $join ? ' AND COALESCE(x.status,e.status)=%s' : ' AND e.status=%s';
            $params[] = $status;
        }
        if ($source) {
            $where .= ' AND e.source_id=%d';
            $params[] = $source;
        }
        return $wpdb->get_results($wpdb->prepare(
            "SELECT e.url_hash, MIN(e.url) url FROM %i e JOIN %i d ON d.source_id=e.source_id JOIN %i p ON p.ID=e.source_id
             $join WHERE e.kind='external' AND d.pending=0 AND p.post_status='publish' AND p.post_password=''
             AND p.post_type IN ('post','page') $where AND e.url_hash > %s GROUP BY e.url_hash ORDER BY e.url_hash LIMIT %d",
            [...$params, $cursor, $limit],
        ), ARRAY_A) ?: [];
    }

    public function externalUrl(int $source, string $hash): ?string
    {
        if (!$this->ready() || !preg_match('/^[0-9a-f]{64}$/D', $hash)) {
            return null;
        }
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare(
            "SELECT e.url FROM %i e JOIN %i d ON d.source_id=e.source_id JOIN %i p ON p.ID=e.source_id
             WHERE e.source_id=%d AND e.url_hash=%s AND e.kind='external' AND d.pending=0
             AND p.post_status='publish' AND p.post_password='' AND p.post_type IN ('post','page') LIMIT 1",
            $this->links(), $this->documents(), $wpdb->posts, $source, $hash,
        ));
    }

    private function supported(WP_Post $post): bool
    {
        return in_array($post->post_type, Settings::TYPES, true);
    }

    private function publicPost(WP_Post $post): bool
    {
        return $post->post_status === 'publish' && $post->post_password === '';
    }

    public function documents(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'csgs_seo_link_documents';
    }

    public function links(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'csgs_seo_links';
    }
}
