<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

final class RankMathMonitorImport
{
    private const WATERMARK = 'csgs_seo_rank_math_404_import';

    public function __construct(private readonly Monitor404 $monitor)
    {
    }

    public function process(array $flags): array
    {
        global $wpdb;
        $general = $this->source('rank-math-options-general');
        $modules = $this->source('rank_math_modules');
        $limit = filter_var($general['404_monitor_limit'] ?? 100, FILTER_VALIDATE_INT);
        if (($general['404_monitor_mode'] ?? 'simple') !== 'simple'
            || !in_array($general['404_monitor_ignore_query_parameters'] ?? null, ['on', '1', 1, true], true)
            || !$limit || $limit < 1 || $limit > Monitor404::MAX_ROWS) {
            throw new RuntimeException('O lote exige monitor simples, consulta ignorada e limite entre 1 e 10.000 registros.');
        }
        foreach ((array) ($general['404_monitor_exclude'] ?? []) as $exclude) {
            if (!empty($exclude['exclude'])) {
                throw new RuntimeException('Confira as exclusões do monitor na origem antes de migrar a política.');
            }
        }
        $table = $wpdb->prefix . 'rank_math_404_logs';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
            throw new RuntimeException('Tabela do monitor 404 do Rank Math indisponível.');
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT id, uri, times_accessed, accessed FROM %i ORDER BY id LIMIT %d',
            $table, Monitor404::MAX_ROWS + 1,
        ), ARRAY_A);
        if ($wpdb->last_error || !is_array($rows) || count($rows) > Monitor404::MAX_ROWS) {
            throw new RuntimeException('Confira o histórico de origem. O lote aceita até 10.000 registros.');
        }
        $stored = get_option(Monitor404::OPTION, null);
        $policy = $this->monitor->sanitize([
            'enabled' => in_array('404-monitor', $modules, true), 'limit' => $limit, 'retention' => 0,
            'ignore' => $this->monitor->options()['ignore'],
        ]);
        $change = $stored === null || $this->monitor->options() != $policy;
        $blocked = $change && $stored !== null && ($flags['replace-policy'] ?? '') !== '1';
        // Only retain counters and hashes for the current source window. Purged
        // or deleted local rows must not reappear on a second import.
        $before = get_option(self::WATERMARK, null);
        $ledger = [];
        $paths = [];
        $skipped = 0;
        foreach ($rows as $row) {
            $uri = preg_split('~[?#]~', (string) $row['uri'], 2)[0];
            $root = untrailingslashit(home_url('/'));
            $path = in_array($uri, [$root, $root . '/', '/'], true) ? '/' : Redirects::normalize($uri);
            $hits = filter_var($row['times_accessed'], FILTER_VALIDATE_INT);
            $time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $row['accessed'], wp_timezone());
            if (!$time || $time->format('Y-m-d H:i:s') !== $row['accessed'] || !$hits || $hits < 1
                || $path === '' || strlen($path) > Monitor404::MAX_PATH_LENGTH || wp_check_invalid_utf8($path) === ''
                || preg_match('~[\x00-\x20\x7f\\\\^$*]|%(?:0[0-9A-F]|1[0-9A-F]|7F)|^https?:~i', $path)) {
                ++$skipped;
                continue;
            }
            $date = gmdate('Y-m-d H:i:s', $time->getTimestamp());
            $key = hash('sha256', $row['id'] . ':' . $path);
            $count = (int) ($before[$key] ?? 0);
            $ledger[$key] = max($count, $hits);
            if ($hits <= $count) {
                continue;
            }
            $hash = hash('sha256', $path);
            $paths[$hash] ??= ['path' => $path, 'hits' => 0, 'first' => $date, 'last' => $date];
            $paths[$hash]['hits'] += $hits - $count;
            $paths[$hash]['first'] = min($paths[$hash]['first'], $date);
            $paths[$hash]['last'] = max($paths[$hash]['last'], $date);
        }
        $report = [
            'source_rows' => count($rows), 'paths' => count($paths), 'hits' => array_sum(array_column($paths, 'hits')),
            'skipped' => $skipped, 'enabled' => $policy['enabled'], 'limit' => $limit, 'retention' => 0,
            'policy_change' => $change, 'blocked' => $blocked,
            'note' => $blocked ? 'Há uma política local diferente. Autorize a substituição para prosseguir.'
                : 'Modo simples. Parâmetros ignorados. Retenção pelos registros mais recentes.',
            '_fingerprint' => hash('sha256', serialize([$stored, $before, $ledger, $paths, $policy])),
        ];
        if ($blocked || !isset($flags['apply']) || (!$paths && !$change)) {
            return $report;
        }
        $this->monitor->prepareStorage(true);
        if (!$this->monitor->ready()) {
            throw new RuntimeException('Armazenamento de 404 indisponível.');
        }
        return ChangeJournal::batch('monitor404',[$wpdb->options,$this->monitor->table()],
            function (ChangeJournal $journal) use ($wpdb,$stored,$before,$ledger,$change,$policy,$paths,$report): array {
            $window = ChangeJournal::window('errors');
            foreach ([self::WATERMARK => $before, Monitor404::OPTION => $stored] as $name => $previous) {
                ChangeJournal::watch(['option',$name], $previous===null ? [] : [$previous]);
                $current = $wpdb->get_var($wpdb->prepare(
                    'SELECT option_value FROM %i WHERE option_name=%s FOR UPDATE', $wpdb->options, $name,
                ));
                if ($wpdb->last_error || $current !== ($previous === null ? null : maybe_serialize($previous))) {
                    throw new RuntimeException('Os dados do monitor mudaram. Gere outra prévia.');
                }
            }
            foreach ($paths as $hash => $item) {
                if ($wpdb->query($wpdb->prepare(
                    'INSERT INTO %i (path_hash,path,hits,first_seen,last_seen) VALUES (%s,%s,%d,%s,%s)
                     ON DUPLICATE KEY UPDATE hits=hits+%d, first_seen=LEAST(first_seen,%s), last_seen=GREATEST(last_seen,%s)',
                    $this->monitor->table(), $hash, $item['path'], $item['hits'], $item['first'], $item['last'],
                    $item['hits'], $item['first'], $item['last'],
                )) === false) {
                    throw new RuntimeException('Não foi possível importar o histórico de erros.');
                }
            }
            if (($ledger !== $before && !update_option(self::WATERMARK, $ledger, false))
                || ($change && !update_option(Monitor404::OPTION, $policy))) {
                throw new RuntimeException('Não foi possível confirmar o lote de erros.');
            }
            // Retention is part of the reversible transaction, including evicted rows.
            $boundary=WorkStore::rows('SELECT last_seen,path_hash FROM %i ORDER BY last_seen DESC,path_hash DESC LIMIT 1 OFFSET %d',
                $this->monitor->table(),$policy['limit']-1)[0]??null;
            if ($boundary) {
                WorkStore::query('DELETE FROM %i WHERE last_seen<%s OR (last_seen=%s AND path_hash<%s)',
                    $this->monitor->table(),$boundary['last_seen'],$boundary['last_seen'],$boundary['path_hash']);
            }
            $journal->changes('errors',$window);
            return $report+['applied'=>true];
        });
    }

    private function source(string $name): array
    {
        global $wpdb;
        $raw = $wpdb->get_var($wpdb->prepare(
            'SELECT option_value FROM %i WHERE option_name=%s AND LENGTH(option_value)<=1048576', $wpdb->options, $name,
        ));
        $data = is_string($raw) && is_serialized($raw)
            ? @unserialize($raw, ['allowed_classes' => false, 'max_depth' => 8]) : null;
        if (!is_array($data)) {
            throw new RuntimeException('Não foi possível ler as configurações do monitor 404 do Rank Math.');
        }
        return $data;
    }
}
