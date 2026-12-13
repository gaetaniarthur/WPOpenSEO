<?php

declare(strict_types=1);

namespace Csgs\Seo;

/** Preserve legacy observations even where the indexed link no longer exists. */
final class LinkCheckArchive
{
    private const READY = 'csgs_seo_check_archive';
    private const GROUPS = ['2xx','3xx','4xx','5xx','blocked','timeout','error'];

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'csgs_seo_check_archive';
    }

    public static function install(): void
    {
        WorkStore::query("CREATE TABLE IF NOT EXISTS %i (legacy_id bigint unsigned PRIMARY KEY, link_id bigint unsigned NOT NULL,
            url_hash char(32) NOT NULL, http_code smallint unsigned NOT NULL, category varchar(10) NOT NULL,
            blocked tinyint NOT NULL, safe tinyint NOT NULL, checked_at datetime NULL, last_error_message longtext NULL, KEY checked (checked_at)) ENGINE=InnoDB",self::table());
        if (!WorkStore::rows("SHOW COLUMNS FROM %i LIKE %s",self::table(),'last_error_message')) {
            WorkStore::query("ALTER TABLE %i ADD COLUMN last_error_message longtext NULL",self::table());
        }
        update_option(self::READY,'2',false);
    }

    public static function import(array $args, array $flags): void
    {
        global $wpdb;
        if (isset($flags['file'])) {
            $path = realpath($flags['file']);
            if (!$path || !is_file($path) || filesize($path) > 8 * MB_IN_BYTES) {
                \WP_CLI::error('Informe um arquivo JSON local de até 8 MiB.');
            }
            $rows = json_decode((string) file_get_contents($path), true);
        } else {
            $rows = $wpdb->get_results($wpdb->prepare('SELECT id,link_id,url_hash,http_status_code,status_category,robots_blocked,
                is_marked_safe,last_checked_at,last_error_message FROM %i ORDER BY id LIMIT 50001', $wpdb->prefix . 'rank_math_link_genius_audit'), ARRAY_N);
        }
        if (!is_array($rows) || !$rows || count($rows) > 50000) {
            \WP_CLI::error('Confira a origem. O lote aceita de 1 a 50.000 observações.');
        }
        $data = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !array_is_list($row) || !in_array(count($row),[8,9],true) || array_filter($row, 'is_array')) {
                \WP_CLI::error('Linha inválida.');
            }
            [$id,$link,$hash,$code,$group,$blocked,$safe,$date] = $row;
            $message = $row[8] ?? null;
            if ($message !== null && (!is_string($message) || !preg_match('//u',$message))) {
                \WP_CLI::error('Mensagem de auditoria inválida.');
            }
            $date = $date === 'NULL' ? null : $date;
            if (!ctype_digit((string) $id) || !ctype_digit((string) $link) || isset($data[$id])
                || !preg_match('/^[a-f0-9]{32}$/iD', (string) $hash) || !in_array($group, self::GROUPS, true)
                || !in_array((string) $blocked, ['0','1'], true) || !in_array((string) $safe, ['0','1'], true)
                || !ctype_digit((string) ($code ?? 0)) || (int) $code > 599
                || ($date !== null && !wp_checkdate((int) substr($date,5,2), (int) substr($date,8,2), (int) substr($date,0,4), $date))
                || ($date !== null && !preg_match('/^\d{4}-\d\d-\d\d (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/D', $date))) {
                \WP_CLI::error('Dados de auditoria inválidos.');
            }
            $data[$id] = [(int) $id,(int) $link,$hash,(int) $code,$group,(int) $blocked,(int) $safe,$date ?? '',$message ?? ''];
        }
        \WP_CLI::line(count($data) . ' verificações válidas.');
        if (!isset($flags['apply'])) {
            return;
        }
        $table = self::table();
        try {
            self::install();
            $result=ChangeJournal::capture('legacy-link-checks',['archive'],static function () use ($table,$data):array {
                $inserted = 0;
                foreach (array_chunk($data, 200) as $chunk) {
                    $values = implode(',', array_fill(0, count($chunk), "(%d,%d,%s,%d,%s,%d,%d,NULLIF(%s,''),NULLIF(%s,''))"));
                    $inserted += WorkStore::query("INSERT INTO %i (legacy_id,link_id,url_hash,http_code,category,blocked,safe,checked_at,last_error_message) VALUES $values ON DUPLICATE KEY UPDATE legacy_id=legacy_id",
                        $table,...array_merge(...$chunk));
                }
                // Backfill observations imported by earlier versions without rewriting unrelated IDs.
                foreach ($data as $row) {
                    if ($row[8] === '') continue;
                    $inserted += WorkStore::query("UPDATE %i SET last_error_message=%s WHERE legacy_id=%d AND link_id=%d
                        AND url_hash=%s AND checked_at <=> NULLIF(%s,'') AND last_error_message IS NULL",
                        $table,$row[8],$row[0],$row[1],$row[2],$row[7]);
                }
                return compact('inserted');
            });
            \WP_CLI::success($result['inserted'].' registros inseridos ou complementados. '.($result['journal']??''));
        } catch (\Throwable $error) {
            \WP_CLI::error('Importação cancelada. Verifique o armazenamento.');
        }
    }

    public static function panel(): void
    {
        if (!get_option(self::READY)) {
            return;
        }
        global $wpdb;
        $table = self::table();
        $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
        $group = in_array($_GET['archive'] ?? '', self::GROUPS, true) ? $_GET['archive'] : '';
        $page = max(1, min(50000, (int) ($_GET['archive_page'] ?? 1)));
        $url = admin_url('admin.php?page=' . LinkAudit::PAGE);
        echo '<details' . (isset($_GET['archive']) ? ' open' : '') . '><summary>Histórico do Rank Math · ' . $total . ' verificações</summary><p>';
        foreach (['', ...self::GROUPS] as $key) {
            printf('<a class="button" href="%s">%s</a> ', esc_url(add_query_arg('archive',$key,$url)), $key ?: 'Todas');
        }
        $items = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE (%s='' OR category=%s)
            ORDER BY checked_at DESC, legacy_id DESC LIMIT 41 OFFSET %d", $table,$group,$group,($page-1)*40));
        echo '</p><table class="widefat striped"><thead><tr><th>Data original</th><th>ID do link</th><th>HTTP</th><th>Estado</th><th>Erro original</th></tr></thead><tbody>';
        foreach (array_slice($items,0,40) as $item) {
            printf('<tr><td>%s</td><td>%d</td><td>%s</td><td>%s</td><td>%s</td></tr>',esc_html($item->checked_at ?: '—'),$item->link_id,
                esc_html($item->http_code ?: '—'),esc_html($item->category . ($item->blocked ? ' · Bloqueado' : '') . ($item->safe ? ' · Seguro' : '')),esc_html($item->last_error_message ?? '—'));
        }
        echo '</tbody></table>';
        foreach ([-1=>'Anterior',1=>'Próxima'] as $step=>$label) {
            if ($step < 0 ? $page > 1 : count($items)>40) {
                printf('<a class="button" href="%s">%s</a>', esc_url(add_query_arg(['archive'=>$group,'archive_page'=>$page+$step],$url)), $label);
            }
        }
        echo '</details>';
    }
}
