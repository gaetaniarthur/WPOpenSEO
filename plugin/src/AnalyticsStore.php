<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

final class AnalyticsStore
{
    public const LEGACY = 'rank-math';
    private const READY = 'csgs_ga4_tables_v1';

    public static function ready(): bool
    {
        return (bool)get_option(self::READY);
    }

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'csgs_ga4_reports';
    }

    public static function install(): void
    {
        global $wpdb;
        if (get_option(self::READY)) {
            return;
        }
        self::execute("CREATE TABLE IF NOT EXISTS %i (
            dataset varchar(64) NOT NULL, dimension varchar(16) NOT NULL, fingerprint char(64) NOT NULL,
            day date NULL, page text NOT NULL, origin text NOT NULL, views bigint unsigned NOT NULL,
            sessions bigint unsigned NULL, users bigint unsigned NULL,
            PRIMARY KEY(dataset,dimension,fingerprint), KEY period(dataset,day)
        ) ENGINE=InnoDB " . $wpdb->get_charset_collate(),self::table());
        update_option(self::READY,1,false);
    }

    public static function execute(string $sql, mixed ...$args): int
    {
        global $wpdb;
        $count = $wpdb->query($args ? $wpdb->prepare($sql,$args) : $sql);
        if ($count===false) {
            throw new RuntimeException('Armazenamento do Analytics indisponível.',500);
        }
        return (int) $count;
    }

    public static function put(string $dataset, string $dimension, array $rows): int
    {
        $added = 0;
        foreach (array_chunk($rows,150) as $chunk) {
            $args = [];
            foreach ($chunk as [$key,$day,$page,$source,$views,$sessions,$users]) {
                if (($day!=='' && !SearchConsoleStore::day($day)) || !ctype_digit((string) $views) ||
                    ($sessions!==null && !ctype_digit((string) $sessions)) || ($users!==null && !ctype_digit((string) $users))) {
                    throw new RuntimeException('Métrica inválida.',422);
                }
                array_push($args,$dataset,$dimension,hash('sha256',(string) $key),$day,$page,$source,$views,
                    $sessions ?? '',$users ?? '');
            }
            $values = implode(',',array_fill(0,count($chunk),"(%s,%s,%s,NULLIF(%s,''),%s,%s,%d,NULLIF(%s,''),NULLIF(%s,''))"));
            $added += self::execute("INSERT INTO %i VALUES $values ON DUPLICATE KEY UPDATE fingerprint=fingerprint",self::table(),...$args);
        }
        return $added;
    }

    public static function import(array $args, array $flags): void
    {
        global $wpdb;
        if (isset($flags['file'])) {
            $path = realpath($flags['file']);
            if (!$path || !is_file($path) || filesize($path)>32*MB_IN_BYTES) {
                \WP_CLI::error('Use um arquivo JSON local de até 32 MiB.');
            }
            $data = json_decode((string) file_get_contents($path),true);
        } else {
            $data = $wpdb->get_results($wpdb->prepare(
                'SELECT id,page,created,pageviews,visitors,referrer FROM %i',$wpdb->prefix . 'rank_math_analytics_ga'),ARRAY_N);
        }
        if (!$data || !is_array($data) || !array_is_list($data)) {
            \WP_CLI::error('Histórico indisponível.');
        }
        $rows = [];
        foreach ($data as $row) {
            if (!is_array($row) || count($row)!==6 || !array_is_list($row) || array_filter($row,'is_array')
                || !ctype_digit((string) $row[0]) || isset($rows[$row[0]]) || !str_starts_with((string) $row[1],'/')
                || !SearchConsoleStore::day(substr((string) $row[2],0,10)) || !ctype_digit((string) $row[3])
                || !ctype_digit((string) $row[4])) {
                \WP_CLI::error('Linha inválida ou identificador duplicado.');
            }
            [$id,$page,$created,$views,$visitors,$source] = $row;
            $rows[$id] = [$id,substr($created,0,10),preg_replace('/[?#].*/','',$page),sanitize_text_field((string) $source),
                $views,null,(int) $visitors>0 ? $visitors : null];
        }
        \WP_CLI::line(count($rows) . ' registros válidos.');
        if (!isset($flags['apply'])) {
            return;
        }
        try {
            self::install();
            $result=ChangeJournal::capture('legacy-ga4',['ga4'],static fn()=>['added'=>self::put(self::LEGACY,'legacy',$rows)]);
            \WP_CLI::success($result['added'].' registros novos. '.($result['journal']??''));
        } catch (\Throwable $error) {
            \WP_CLI::error('O histórico não foi gravado.');
        }
    }

    public static function discard(string $dataset): void
    {
        if (get_option(self::READY) && preg_match('/^[a-f0-9]{32}$/D',$dataset)) {
            self::execute('DELETE FROM %i WHERE dataset=%s',self::table(),$dataset);
        }
    }

    public static function report(string $dataset, string $dimension, array $filters = [], int $limit = 26, int $offset = 0): array
    {
        global $wpdb;
        if (!get_option(self::READY) || !$dataset) {
            return [];
        }
        $base = str_starts_with($dimension,'prev') ? substr($dimension,4) : $dimension;
        $label = ['day'=>'day','page'=>'page','source'=>'origin','total'=>"''"][$base] ?? "''";
        $order = $base==='day' ? 'label DESC' : 'views DESC,label';
        if ($dataset!==self::LEGACY) {
            $field = $label==="''" ? $label : 'r.'.$label;
            return $wpdb->get_results($wpdb->prepare("SELECT $field AS label,r.views,r.sessions,r.users,p.views AS earlier
                FROM %i r LEFT JOIN %i p ON p.dataset=r.dataset AND p.dimension=%s AND p.fingerprint=r.fingerprint
                WHERE r.dataset=%s AND r.dimension=%s ORDER BY ".($base==='day'?'label DESC':'r.views DESC,label')." LIMIT %d OFFSET %d",
                self::table(),self::table(),'prev'.$dimension,$dataset,$dimension,$limit,$offset),ARRAY_A);
        }
        $args = [self::table(),$dataset];
        $where = 'dataset=%s';
        foreach (['start'=>'day>=','end'=>'day<=','path'=>'page LIKE ','source'=>'origin='] as $field=>$clause) {
            $value = $filters[$field] ?? '';
            if ($value!=='') {
                $where .= " AND $clause%s";
                $args[] = $field==='path' ? '%'.$wpdb->esc_like($value).'%' : ($field==='source' && $value==='(organic)' ? '' : $value);
            }
        }
        $group = $label==="''" ? '' : "GROUP BY $label";
        return $wpdb->get_results($wpdb->prepare("SELECT $label AS label,SUM(views) AS views, NULL AS sessions,
            NULL AS users,MAX(day) AS newest,MIN(day) AS oldest,COUNT(*) AS records FROM %i WHERE $where $group
            ORDER BY $order LIMIT %d OFFSET %d",[...$args,$limit,$offset]),ARRAY_A);
    }
}
