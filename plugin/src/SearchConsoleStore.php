<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

final class SearchConsoleStore
{
    public const LEGACY = 'rank-math';
    private const READY = 'csgs_gsc_tables_v1';

    public static function table(string $name): string
    {
        global $wpdb;
        return $wpdb->prefix . 'csgs_gsc_' . $name;
    }

    public static function ready(): bool
    {
        return (bool) get_option(self::READY);
    }

    public static function sql(string $query, mixed ...$args): int
    {
        global $wpdb;
        $result = $wpdb->query($args ? $wpdb->prepare($query, $args) : $query);
        if ($result === false) {
            throw new RuntimeException('Falha no armazenamento do Search Console.');
        }
        return (int) $result;
    }

    public static function install(): void
    {
        global $wpdb;
        if ((int) get_option(self::READY)>=2) {
            return;
        }
        $definitions = [
            'metrics' => 'scope varchar(64), fingerprint char(64), day date, page text, term text, country varchar(8),
                clicks bigint unsigned, impressions bigint unsigned, ranking double, device varchar(12) NOT NULL DEFAULT \'\',
                PRIMARY KEY(scope,fingerprint), KEY period (scope,day)',
            'inspections' => 'scope varchar(64), fingerprint char(64), page text, observed datetime, verdict varchar(50),
                coverage varchar(255), detail longtext, PRIMARY KEY(scope,fingerprint), KEY period (scope,observed)',
            'jobs' => 'scope varchar(64), fingerprint char(64), kind varchar(12), target text, attempts int default 0,
                due bigint, PRIMARY KEY(scope,fingerprint), KEY pending(scope,due)',
        ];
        foreach ($definitions as $name=>$ddl) {
            self::sql("CREATE TABLE IF NOT EXISTS %i ($ddl) ENGINE=InnoDB " . $wpdb->get_charset_collate(), self::table($name));
        }
        if (!$wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM %i LIKE 'device'",self::table('metrics')))) {
            self::sql("ALTER TABLE %i ADD device varchar(12) NOT NULL DEFAULT ''", self::table('metrics'));
        }
        update_option(self::READY, 2, false);
    }

    public static function day(string $value): bool
    {
        return preg_match('/^\d{4}-\d\d-\d\d$/D', $value) && checkdate((int) substr($value,5,2),(int) substr($value,8,2),(int) $value);
    }

    /** Rows are [day, page, query, country, clicks, impressions, position, optional device]. */
    public static function metrics(string $scope, array $rows): int
    {
        $count = 0;
        foreach (array_chunk($rows, 200) as $chunk) {
            $values = [];
            foreach ($chunk as $row) {
                [$day,$page,$term,$country,$clicks,$impressions,$position] = $row;
                $device = strtolower($row[7] ?? '');
                if (!in_array($device,['','desktop','mobile','tablet'],true)) {
                    throw new RuntimeException('Dispositivo inválido.');
                }
                if (!self::day($day) || !$page || !is_numeric($clicks) || !is_numeric($impressions)
                    || !is_numeric($position) || min($clicks,$impressions,$position)<0 || strlen($country)>8) {
                    throw new RuntimeException('Métrica inválida.');
                }
                $hash = hash('sha256', serialize([$day,$page,$term,$country]) . $device);
                array_push($values,$scope,$hash,$day,$page,$term,$country,$clicks,$impressions,$position,$device);
            }
            $slots = implode(',', array_fill(0, count($chunk), '(%s,%s,%s,%s,%s,%s,%d,%d,%.10f,%s)'));
            $count += self::sql("INSERT INTO %i VALUES $slots ON DUPLICATE KEY UPDATE fingerprint=fingerprint", self::table('metrics'), ...$values);
        }
        return $count;
    }

    public static function inspection(string $scope, string $page, string $time, array $data): int
    {
        $index = $data['indexStatusResult'] ?? [];
        if (!$page || empty($index['verdict']) || !self::day(substr($time,0,10))) {
            throw new RuntimeException('Inspeção inválida.');
        }
        $hash = hash('sha256', $page . "\n" . $time);
        global $wpdb;
        if ($scope===self::LEGACY && isset($data['raw_api_response'])) {
            $table=self::table('inspections');
            $previous=$wpdb->get_var($wpdb->prepare('SELECT detail FROM %i WHERE scope=%s AND fingerprint=%s',$table,$scope,$hash));
            if ($previous!==null) {
                $saved=json_decode($previous,true,512,JSON_THROW_ON_ERROR);
                if (!empty($saved['raw_api_response'])) return 0;
                $saved['raw_api_response']=$data['raw_api_response'];
                return self::sql('UPDATE %i SET detail=%s WHERE scope=%s AND fingerprint=%s AND BINARY detail=%s',
                    $table,wp_json_encode($saved),$scope,$hash,$previous);
            }
        }
        return self::sql('INSERT INTO %i VALUES (%s,%s,%s,%s,%s,%s,%s) ON DUPLICATE KEY UPDATE fingerprint=fingerprint',
            self::table('inspections'),$scope,$hash,$page,$time,$index['verdict'],$index['coverageState'] ?? '',wp_json_encode($data));
    }

    public static function import(array $args, array $flags): void
    {
        global $wpdb;
        if (isset($flags['file'])) {
            $file = realpath($flags['file']);
            if (!$file || !is_file($file) || filesize($file)>32*MB_IN_BYTES) {
                \WP_CLI::error('Informe um arquivo local de até 32 MiB.');
            }
            $data = json_decode((string) file_get_contents($file), true);
        } else {
            $data = [];
            foreach (['gsc'=>'id,created,query,page,clicks,impressions,position,ctr',
                'inspections'=>'id,page,created,index_verdict,indexing_state,coverage_state,page_fetch_state,robots_txt_state,
                    rich_results_verdict,rich_results_items,last_crawl_time,crawled_as,google_canonical,user_canonical,sitemap,referring_urls,raw_api_response'] as $name=>$fields) {
                $data[$name] = $wpdb->get_results($wpdb->prepare("SELECT $fields FROM %i", $wpdb->prefix . 'rank_math_analytics_' . $name), ARRAY_N);
                if ($wpdb->last_error) {
                    \WP_CLI::error('Tabela de origem indisponível.');
                }
            }
        }
        if (!is_array($data['gsc'] ?? null) || !is_array($data['inspections'] ?? null)) {
            \WP_CLI::error('Formato de origem inválido.');
        }
        foreach ($data['inspections'] as $inspection) {
            if (!is_array($inspection) || !array_is_list($inspection) || !in_array(count($inspection),[16,17],true)) {
                \WP_CLI::error('Importação cancelada. Inspeção inválida.');
            }
            $raw=$inspection[16]??null;
            if ($raw!==null && $raw!=='') {
                if (!is_string($raw)) \WP_CLI::error('Importação cancelada. Resposta inválida.');
                json_decode($raw);
                if (json_last_error()!==JSON_ERROR_NONE) \WP_CLI::error('Importação cancelada. JSON de inspeção inválido.');
            }
        }
        \WP_CLI::line(count($data['gsc']) . ' métricas e ' . count($data['inspections']) . ' inspeções na origem.');
        if (!isset($flags['apply'])) {
            return;
        }
        try {
            self::install();
            $result=ChangeJournal::capture('legacy-gsc',['gsc','inspection'],static function () use ($data):array {
                $rows = [];
                foreach ($data['gsc'] as $r) {
                    if (!is_array($r) || count($r)!==8 || !array_is_list($r)) {
                        throw new RuntimeException('Linha inválida.');
                    }
                    $rows[] = [substr($r[1],0,10),$r[3],$r[2],'',$r[4],$r[5],$r[6]];
                }
                $added = self::metrics(self::LEGACY,$rows);
                $inspected = 0;
                $list = static function ($raw): array {
                    $items = json_decode((string) $raw, true);
                    return is_array($items) ? $items : [];
                };
                foreach ($data['inspections'] as $r) {
                    $raw=$r[16]??null;
                    $extra=is_string($raw) && $raw!=='' ? ['raw_api_response'=>$raw] : [];
                    $inspected += self::inspection(self::LEGACY,$r[1],$r[2],$extra+[
                        'indexStatusResult'=>['verdict'=>$r[3],'indexingState'=>$r[4],'coverageState'=>$r[5],
                            'pageFetchState'=>$r[6],'robotsTxtState'=>$r[7],'lastCrawlTime'=>$r[10],'crawledAs'=>$r[11],
                            'googleCanonical'=>$r[12],'userCanonical'=>$r[13],'sitemap'=>$list($r[14]),'referringUrls'=>$list($r[15])],
                        'richResultsResult'=>['verdict'=>$r[8],'detectedItems'=>$list($r[9])],
                    ]);
                }
                return compact('added','inspected');
            });
            \WP_CLI::success($result['added'].' métricas e '.$result['inspected'].' inspeções inseridas ou complementadas. '.($result['journal']??''));
        } catch (\Throwable $error) {
            \WP_CLI::error('Importação cancelada. Verifique o formato e o armazenamento.');
        }
    }

    public static function performance(string $scope, array $filters, string $dimension, int $offset = 0, int $limit = 30): array
    {
        global $wpdb;
        if (!self::ready()) {
            return [];
        }
        $column = in_array($dimension,['day','page','term','country'],true) ? $dimension : "''";
        $args = [self::table('metrics'),$scope];
        $where = 'scope=%s';
        foreach (['start'=>'day>=','end'=>'day<=','country'=>'country=','page'=>'page LIKE ','term'=>'term LIKE '] as $name=>$clause) {
            $v = $filters[$name] ?? '';
            if ($v === '') {
                continue;
            }
            $where .= " AND $clause%s";
            $args[] = str_contains($clause,'LIKE') ? '%' . $wpdb->esc_like($v) . '%' : $v;
        }
        $order = $dimension === 'day' ? 'label DESC' : 'clicks DESC, impressions DESC, label';
        $group = $column === "''" ? '' : "GROUP BY $column";
        return $wpdb->get_results($wpdb->prepare("SELECT $column AS label, COUNT(*) AS records, MAX(day) AS newest,
            SUM(clicks) AS clicks, SUM(impressions) AS impressions, 100*SUM(clicks)/NULLIF(SUM(impressions),0) AS ctr,
            SUM(ranking*impressions)/NULLIF(SUM(impressions),0) AS position_value
            FROM %i WHERE $where $group ORDER BY $order LIMIT %d OFFSET %d", [...$args,$limit,$offset]), ARRAY_A);
    }

    public static function inspections(string $scope, array $filters, int $offset, int $limit, bool $summary = false): array
    {
        global $wpdb;
        if (!self::ready()) {
            return [];
        }
        $table = self::table('inspections');
        $where = 'scope=%s';
        $args = [self::table('inspections'),$scope];
        if (empty($filters['history'])) {
            $where .= ' AND (BINARY page,observed) IN (SELECT BINARY page,MAX(observed) FROM %i WHERE scope=%s GROUP BY BINARY page)';
            array_push($args,$table,$scope);
        }
        foreach (['coverage'=>'coverage=','verdict'=>'verdict=','page'=>'page LIKE ','start'=>'observed>=','end'=>'observed<='] as $name=>$clause) {
            $value = $filters[$name] ?? '';
            if ($value !== '') {
                $where .= " AND $clause%s";
                $args[] = $name==='page' ? '%' . $wpdb->esc_like($value) . '%' : $value . ($name==='end' ? ' 23:59:59' : '');
            }
        }
        if ($summary) {
            return $wpdb->get_results($wpdb->prepare("SELECT verdict,coverage,COUNT(*) AS total,MAX(observed) AS newest
                FROM %i WHERE $where GROUP BY verdict,coverage ORDER BY total DESC",$args),ARRAY_A);
        }
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE $where ORDER BY observed DESC,fingerprint LIMIT %d OFFSET %d",
            [...$args,$limit,$offset]), ARRAY_A);
    }
}
