<?php

declare(strict_types=1);

namespace Csgs\Seo;

use Csgs\Seo\SearchConsoleStore as Store;
use RuntimeException;

final class RankTracker
{
    public const AUTO = 'csgs_rank_focus';

    public static function register(): void
    {
        add_action('wp_after_insert_post',static function ($id,$post): void {
            $config = get_option(self::AUTO,[]);
            if ($post->post_status==='publish' && in_array($post->post_type,$config['types'] ?? [],true)) {
                self::focus($id,!empty($config['secondary']));
            }
        },100,2);
    }

    public static function focus(int $id,bool $secondary): int
    {
        $meta = get_post_meta($id,Settings::META,true);
        $terms = explode(',',(string) ($meta['focus_keyword'] ?? ''));
        $added = 0;
        foreach ($secondary ? $terms : [$terms[0]] as $term) {
            if (sanitize_text_field($term)!=='' && mb_strlen($term)<=255) {
                $added += self::add($term,'Foco');
            }
        }
        return $added;
    }

    public static function table(): string
    {
        global $wpdb;
        $name = $wpdb->prefix.'csgs_rank_terms';
        if (!get_option('csgs_rank_v1')) {
            Store::sql("CREATE TABLE IF NOT EXISTS %i (id bigint unsigned AUTO_INCREMENT PRIMARY KEY,
                term varchar(255) NOT NULL, collection varchar(100) NOT NULL, active tinyint NOT NULL,
                digest char(64) NOT NULL UNIQUE) ENGINE=InnoDB ".$wpdb->get_charset_collate(),$name);
            update_option('csgs_rank_v1',1,false);
        }
        return $name;
    }

    public static function add(string $term,string $group='',bool $active=true): int
    {
        $term = sanitize_text_field($term);
        $group = sanitize_text_field($group);
        $group = $group==='' ? 'uncategorized' : $group;
        if ($term==='' || mb_strlen($term)>255 || mb_strlen($group)>100) {
            throw new RuntimeException('Termo ou coleção inválida.');
        }
        return Store::sql('INSERT INTO %i (term,collection,active,digest) VALUES (%s,%s,%d,%s)
            ON DUPLICATE KEY UPDATE id=id',self::table(),$term,$group,(int) $active,hash('sha256',mb_strtolower($term)));
    }

    public static function tracked(array $queries): array
    {
        global $wpdb;
        if (!$queries || !get_option('csgs_rank_v1')) {
            return [];
        }
        $keys = array_map(static fn($q)=>hash('sha256',mb_strtolower($q)),$queries);
        $slots = implode(',',array_fill(0,count($keys),'%s'));
        return array_column($wpdb->get_results($wpdb->prepare("SELECT digest,id FROM %i WHERE digest IN ($slots)",
            [self::table(),...$keys]),ARRAY_A),'id','digest');
    }

    public static function import(array $args,array $flags): void
    {
        global $wpdb;
        if (isset($flags['file'])) {
            $path = realpath($flags['file']);
            if (!$path || !is_file($path) || filesize($path)>8*MB_IN_BYTES) {
                \WP_CLI::error('Informe um arquivo local de até 8 MiB.');
            }
            $rows = json_decode((string) file_get_contents($path),true);
        } else {
            $rows = $wpdb->get_results($wpdb->prepare('SELECT keyword,collection,is_active FROM %i',
                $wpdb->prefix.'rank_math_analytics_keyword_manager'),ARRAY_N);
            if ($wpdb->last_error) {
                \WP_CLI::error('Tabela de origem indisponível.');
            }
        }
        if (!is_array($rows) || !array_is_list($rows)) {
            \WP_CLI::error('Lista inválida.');
        }
        foreach ($rows as $row) {
            if (!is_array($row) || !array_is_list($row) || count($row)!==3 || !is_string($row[0])
                || !is_string($row[1]) || !in_array($row[2],[0,1,'0','1'],true)
                || !strlen(sanitize_text_field($row[0])) || mb_strlen($row[0])>255 || mb_strlen($row[1])>100) {
                \WP_CLI::error('Registro inválido.');
            }
        }
        \WP_CLI::line(count($rows).' termos na origem.');
        if (!isset($flags['apply'])) {
            return;
        }
        self::table();
        try {
            $result=ChangeJournal::capture('legacy-terms',['terms'],static function () use ($rows):array {
                $added=0;
                foreach ($rows as [$term,$group,$active]) {
                    $added+=self::add($term,$group,(bool)$active);
                }
                return compact('added');
            });
            \WP_CLI::success($result['added'].' adicionados. '.($result['journal']??''));
        } catch (\Throwable $e) {
            \WP_CLI::error('Importação revertida.');
        }
    }

    public static function change(array $ids,string $action,string $group): int
    {
        $ids = array_filter(array_map('absint',$ids));
        if (!$ids) {
            return 0;
        }
        $where = ' WHERE id IN ('.implode(',',$ids).')';
        $table = self::table();
        return match ($action) {
            'remove'=>Store::sql('DELETE FROM %i'.$where,$table),
            'pause','activate'=>Store::sql('UPDATE %i SET active=%d'.$where,$table,(int) ($action==='activate')),
            'move'=>mb_strlen($group)<=100 ? Store::sql('UPDATE %i SET collection=%s'.$where,$table,$group===''?'uncategorized':$group) : 0,
            default=>0,
        };
    }

    private static function accumulate(array &$bucket,array $row): void
    {
        $bucket['clicks'] += (int) $row['clicks'];
        $bucket['impressions'] += (int) $row['impressions'];
        $bucket['weight'] += (float) $row['weight'];
        if ($bucket['impressions']) {
            $bucket['position'] = $bucket['weight']/$bucket['impressions'];
            $bucket['ctr'] = 100*$bucket['clicks']/$bucket['impressions'];
        }
    }

    public static function report(string $scope,array $filters): array
    {
        global $wpdb;
        $table = self::table();
        $empty = ['clicks'=>0,'impressions'=>0,'weight'=>0,'position'=>null,'ctr'=>null];
        $list = [];
        foreach ($wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY term',$table),ARRAY_A) as $term) {
            if ((!empty($filters['id']) && $term['id']!=$filters['id'])
                || (($filters['group'] ?? '')!=='' && $term['collection']!==$filters['group'])
                || (($filters['q'] ?? '')!=='' && mb_stripos($term['term'],$filters['q'])===false)
                || (($filters['active'] ?? '')!=='' && $term['active']!=$filters['active'])) {
                continue;
            }
            $list[$term['id']] = $term + $empty + ['days'=>[],'pages'=>[],'previous'=>$empty,'prior_days'=>[],'rates'=>0.0,'samples'=>0];
        }
        if ($list && Store::ready()) {
            Store::install();
            $start = $filters['start'] ?? '';
            $end = $filters['end'] ?? '';
            $from = $start;
            if ($start && $end) {
                $a = strtotime($start.' UTC');
                $from = gmdate('Y-m-d',2*$a-strtotime($end.' UTC')-DAY_IN_SECONDS);
            }
            $args = [Store::table('metrics'),$table,$scope];
            $where = 'g.scope=%s AND t.id IN ('.implode(',',array_map('intval',array_keys($list))).')';
            foreach (['from'=>'day>=','end'=>'day<=','country'=>'country=','device'=>'device=','url'=>'page LIKE '] as $key=>$clause) {
                $v = $key==='from' ? $from : ($filters[$key] ?? '');
                if ($v!=='') {
                    $where .= " AND g.$clause%s";
                    $args[] = $key==='url' ? '%'.$wpdb->esc_like($v).'%' : $v;
                }
            }
            $sql = "SELECT t.id,g.day,g.page,SUM(g.clicks) clicks,SUM(g.impressions) impressions,
                SUM(g.ranking*g.impressions) weight,
                SUM(IF(g.impressions>0,100*g.clicks/g.impressions,0)) rates, COUNT(*) samples FROM %i g JOIN %i t ON t.digest=SHA2(LOWER(g.term),256)
                WHERE $where GROUP BY t.id,g.day,g.page ORDER BY g.day,g.page";
            $rows = $wpdb->get_results($wpdb->prepare($sql,$args),ARRAY_A);
            if ($wpdb->last_error) {
                throw new RuntimeException('Falha ao consultar posições.');
            }
            foreach ($rows as $row) {
                $entry = &$list[$row['id']];
                if ($row['day']<$start) {
                    self::accumulate($entry['previous'],$row);
                    $entry['prior_days'][$row['day']] ??= $empty;
                    self::accumulate($entry['prior_days'][$row['day']],$row);
                    continue;
                }
                $entry['rates']+=(float)$row['rates'];
                $entry['samples']+=(int)$row['samples'];
                self::accumulate($entry,$row);
                $entry['days'][$row['day']] ??= $empty;
                $entry['pages'][$row['page']] ??= $empty;
                self::accumulate($entry['days'][$row['day']],$row);
                self::accumulate($entry['pages'][$row['page']],$row);
            }
            unset($entry);
        }
        foreach ($list as $id=>&$r) {
            $positions = array_values(array_filter(array_column($r['days'],'position'),'is_numeric'));
            $r['first'] = $positions[0] ?? null;
            $r['last'] = $positions ? end($positions) : null;
            $prior=array_filter(array_column($r['prior_days'],'position'),'is_numeric');
            $r['prior_last']=$prior ? end($prior) : null;
            $r['period_position']=$r['last']===null?null:round($r['last']);
            $r['period_delta']=$r['last']===null?null:round($r['last']-($r['prior_last']??100));
            $r['mean_ctr']=$r['samples']?round($r['rates']/$r['samples'],2):null;
            unset($r['prior_days'],$r['rates'],$r['samples']);
            $r['delta'] = count($positions)>1 ? round($r['first']-$r['last'],2) : null;
            $r['movement'] = !$positions ? 'none' : ($r['delta']===null ? 'single' :
                ($r['delta']>0 ? 'won' : ($r['delta']<0 ? 'lost' : 'stable')));
            if (!empty($filters['movement']) && $filters['movement']!==$r['movement']) {
                unset($list[$id]);
            }
        }
        unset($r);
        $sort = $filters['sort'] ?? 'impressions';
        if (in_array($sort,['impressions','clicks','delta','position','ctr','last','mean_ctr','period_delta'],true)) {
            $asc = in_array($sort,['position','last','period_delta'],true);
            uasort($list,static function ($x,$y) use ($sort,$asc) {
                $a = $x[$sort];
                $b = $y[$sort];
                if ($a===null || $b===null) {
                    return ($a===null)<=>($b===null);
                }
                return $asc ? $a<=>$b : $b<=>$a;
            });
        }
        return $list;
    }
}
