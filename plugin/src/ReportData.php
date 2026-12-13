<?php

declare(strict_types=1);

namespace Csgs\Seo;

use DateTimeImmutable;
use RuntimeException;

/** Read completed local datasets only. Missing coverage always remains visible in a comparison. */
final class ReportData
{
    public static function windows(int $days,string $end=''): array
    {
        if (!in_array($days,[7,15,30],true)) {
            throw new RuntimeException('Janela de relatório inválida.');
        }
        $yesterday=(new DateTimeImmutable('yesterday',wp_timezone()))->format('Y-m-d');
        $end=$end?:$yesterday;
        if (!SearchConsoleStore::day($end) || $end>$yesterday) {
            throw new RuntimeException('Selecione o último dia completo ou uma data anterior.');
        }
        $start=(new DateTimeImmutable($end,wp_timezone()))->modify('-'.($days-1).' days')->format('Y-m-d');
        [$previous,$until]=Analytics::previous($start,$end);
        return ['current'=>[$start,$end],'previous'=>[$previous,$until],'days'=>$days];
    }

    private static function scope(array $c): string
    {
        $site=get_option(SearchConsole::SITE,'');
        return $c['source']==='legacy' ? SearchConsoleStore::LEGACY : ($site?hash('sha256',$site):'');
    }

    /** Convert a pair of local calendar days to an inclusive UTC range, including DST transitions. */
    private static function utc(array $dates): array
    {
        $first=new DateTimeImmutable($dates[0],wp_timezone());
        $last=(new DateTimeImmutable($dates[1],wp_timezone()))->modify('+1 day');
        return [gmdate('Y-m-d H:i:s',$first->getTimestamp()),gmdate('Y-m-d H:i:s',$last->getTimestamp()-1)];
    }

    private static function gsc(array $c,array $dates): array
    {
        global $wpdb;
        if (!SearchConsoleStore::ready()) {
            return [];
        }
        $scope=self::scope($c);
        if (!$scope) {
            return [];
        }
        [$start,$end]=$dates;
        $table=SearchConsoleStore::table('metrics');
        $args=[$table,$scope,$start,$end];
        $where='scope=%s AND day BETWEEN %s AND %s';
        foreach (['country','device','page'] as $key) {
            if (!empty($c[$key])) {
                $where.=$key==='page'?' AND page LIKE %s':" AND $key=%s";
                $args[]=$key==='page'?'%'.$wpdb->esc_like($c[$key]).'%':$c[$key];
            }
        }
        $r=WorkStore::rows("SELECT MIN(day) AS first,MAX(day) AS last,COUNT(DISTINCT day) AS days,
            SUM(clicks) AS clicks,SUM(impressions) AS impressions,
            SUM(IF(ranking>0,ranking*impressions,0)) AS weighted,SUM(IF(ranking>0,impressions,0)) AS weight
            FROM %i WHERE $where",...$args)[0];
        $result=['coverage'=>['first'=>$r['first'],'last'=>$r['last'],'days'=>(int)$r['days']],
            'search_collected'=>$scope===SearchConsoleStore::LEGACY?null:(get_option('csgs_gsc_status_'.$scope,[])['metrics']['success']??null),
            'clicks'=>$r['clicks']===null?null:(int)$r['clicks'],'impressions'=>$r['impressions']===null?null:(int)$r['impressions'],
            'ctr'=>$r['impressions']>0?100*$r['clicks']/$r['impressions']:null,
            'position'=>$r['weight']>0?$r['weighted']/$r['weight']:null];
        if (in_array('index',$c['sections'],true)) {
            $checks=WorkStore::rows("SELECT COUNT(*) AS n,SUM(verdict='PASS') AS ok FROM %i
                WHERE scope=%s AND observed BETWEEN %s AND %s",SearchConsoleStore::table('inspections'),$scope,...self::utc($dates))[0];
            $result['inspected']=$checks['n']?(int)$checks['n']:null;
            $result['indexed']=$checks['n']?(int)$checks['ok']:null;
        }
        if (get_option('csgs_rank_v1') && in_array('rank',$c['sections'],true)) {
            $table=RankTracker::table();
            $row=WorkStore::rows("SELECT COUNT(DISTINCT BINARY term) AS terms,
                SUM(IF(ranking>0,ranking*impressions,0))/NULLIF(SUM(IF(ranking>0,impressions,0)),0) AS average
                FROM %i m WHERE $where AND EXISTS (SELECT 1 FROM $table t WHERE t.active=1 AND t.digest=SHA2(LOWER(m.term),256))",...$args)[0];
            $result['tracked']=$r['days']>0?(int)$row['terms']:null;
            $result['tracked_position']=$row['average']===null?null:(float)$row['average'];
        }
        return $result;
    }

    private static function changes(array $c,array $dates,string $column): array
    {
        global $wpdb;
        if (!SearchConsoleStore::ready() || !in_array($column,['term','page'],true)) {
            return [];
        }
        $pivot=$dates['current'][0];
        $args=[$pivot,$pivot,SearchConsoleStore::table('metrics'),self::scope($c),$dates['previous'][0],$dates['current'][1]];
        $filter='';
        foreach (['country','device','page'] as $key) {
            if (!empty($c[$key])) {
                $filter.=$key==='page'?' AND page LIKE %s':" AND $key=%s";
                $args[]=$key==='page'?'%'.$wpdb->esc_like($c[$key]).'%':$c[$key];
            }
        }
        $changes=[];
        foreach (['up'=>'DESC','down'=>'ASC'] as $name=>$order) {
            $op=$name==='up'?'>':'<';
            $changes[$name]=WorkStore::rows("SELECT label,present,earlier,first_day,last_day,CAST(present AS SIGNED)-CAST(earlier AS SIGNED) AS delta FROM
                (SELECT BINARY $column AS label,MIN(day) AS first_day,MAX(day) AS last_day,
                SUM(IF(day>=%s,clicks,0)) AS present,SUM(IF(day<%s,clicks,0)) AS earlier
                FROM %i WHERE scope=%s AND day BETWEEN %s AND %s AND $column<>'' $filter GROUP BY BINARY $column) AS amounts
                WHERE present $op earlier ORDER BY delta $order,label LIMIT 5",...$args);
        }
        return $changes;
    }

    private static function ga4(array $config,array $dates): array
    {
        if (!AnalyticsStore::ready()) {
            return [];
        }
        $ga=get_option(Analytics::CONFIG,[]);
        $state=get_option('csgs_ga4_state_'.($ga['property']??'').'_'.($ga['stream']??''),[]);
        $batch=$state['daily']??[];
        $legacy=$config['source']==='legacy';
        if (!$legacy && !$batch && empty($state['manual']['path']) && empty($state['manual']['source'])) $batch=$state['manual']??[];
        if (!$legacy && (!$ga || empty($batch['completed']) || empty($batch['dataset']) || !empty($batch['path']) || !empty($batch['source']))) {
            return [];
        }
        $dataset=$legacy?AnalyticsStore::LEGACY:$batch['dataset'];
        if (!$legacy && !empty($ga['property']) && !empty($ga['stream'])) {
            $history=AnalyticsHistory::dataset($ga);
            $available=WorkStore::rows("SELECT COUNT(*) n FROM %i WHERE dataset=%s AND dimension='day'",AnalyticsStore::table(),$history);
            if ((int)($available[0]['n']??0)>0) $dataset=$history;
        }
        $dimensions=$legacy?"'legacy'":"'day','prevday'";
        $totals=WorkStore::rows("SELECT MIN(day) AS first,MAX(day) AS last,COUNT(DISTINCT day) AS days,SUM(views) AS views,
            SUM(sessions) AS sessions FROM %i WHERE dataset=%s AND dimension IN ($dimensions) AND day BETWEEN %s AND %s",
            AnalyticsStore::table(),$dataset,...$dates)[0];
        $organic=$legacy?null:WorkStore::rows("SELECT SUM(sessions) AS n FROM %i WHERE dataset=%s
            AND dimension IN ('organic','prevorganic') AND day BETWEEN %s AND %s",AnalyticsStore::table(),$dataset,...$dates)[0]['n'];
        return ['views'=>$totals['views']===null?null:(int)$totals['views'],'sessions'=>$totals['sessions']===null?null:(int)$totals['sessions'],
            'organic'=>$organic===null?null:(int)$organic,'collected'=>$legacy?null:($batch['completed']??null),
            'quality'=>$legacy?[]:array_keys(array_filter(array_intersect_key($batch,array_flip(['threshold','sampled','other'])))),
            'ga_coverage'=>['first'=>$totals['first'],'last'=>$totals['last'],'days'=>(int)$totals['days']]];
    }

    public static function read(array $c,string $end=''): array
    {
        $dates=self::windows($c['days'],$end);
        $legacy=$c['source']==='legacy';
        $search=(bool)array_intersect($c['sections'],['search','index','rank','opportunities']);
        $result=['dates'=>$dates,'scope'=>$legacy?'Histórico do Rank Math':'Fontes atuais',
            'site_zone'=>wp_timezone_string(),'ga_zone'=>$legacy?'':(get_option(Analytics::CONFIG,[])['timezone']??'')];
        foreach (['current','previous'] as $period) {
            $range=$dates[$period];
            $values=$search?self::gsc($c,$range):[];
            if (!$legacy && AdSense::canShare($c)) {
                $ads=AdSense::summary($range);
                if ($ads) {
                    $result['ad_currency']=$ads['currency'];
                    $values+=array_intersect_key($ads,array_flip(['ad_views','earnings','ad_days']));
                }
            }
            if (in_array('ga4',$c['sections'],true)) {
                $values+=self::ga4($c,$range);
            }
            if (in_array('speed',$c['sections'],true) && ServiceStore::ready()) {
                global $wpdb;
                foreach (WorkStore::rows("SELECT device,AVG(score) AS score FROM %i WHERE source=%s AND requested LIKE %s
                    AND measured_at BETWEEN %s AND %s GROUP BY device",ServiceStore::table('speed'),
                    $legacy?'Rank Math':'PageSpeed Insights',$wpdb->esc_like(home_url('/')).'%',...self::utc($range)) as $row) {
                    $values[$row['device']]=(float)$row['score'];
                }
            }
            if (!$legacy && in_array('analysis',$c['sections'],true)) {
                foreach (AnalyzerHistory::all() as $report) {
                    $day=wp_date('Y-m-d',(int)$report['date']);
                    if ($report['kind']==='site' && ($report['engine']??'')==='54.1'
                        && str_starts_with($report['url']??'',home_url('/')) && $day>=$range[0] && $day<=$range[1]) {
                        $values['analysis']=$report['score'];
                        break;
                    }
                }
            }
            $result[$period]=$values;
        }
        if (in_array('opportunities',$c['sections'],true) && !empty($result['current']['coverage']['days'])
            && !empty($result['previous']['coverage']['days'])) {
            foreach (['term','page'] as $column) {
                $result[$column]=self::changes($c,$dates,$column);
            }
        }
        return $result;
    }

    public static function format(int|float|null $value,string $suffix=''): string
    {
        if ($value===null) {
            return 'Sem dados';
        }
        return number_format_i18n($value,is_float($value)?2:0).$suffix;
    }

    public static function document(array $c,array $result): string
    {
        $dates=$result['dates'];
        $heading=$c['brand']?:get_bloginfo('name');
        $s='<div class="sx-report" style="max-width:700px;margin:auto;font:15px/1.6 Arial,sans-serif;color:#1d2327;background:#fff;padding:20px">';
        if ($c['logo']) {
            $s.='<img style="max-width:180px;max-height:80px" alt="" src="'.esc_url($c['logo']).'">';
        }
        $s.='<h1 style="font-size:22px">'.esc_html($heading).'</h1><p>'.nl2br(esc_html($c['intro'])).'</p><p><strong>'.
            esc_html(implode(' a ',$dates['current'])).'</strong> em comparação com '.esc_html(implode(' a ',$dates['previous'])).'</p>';
        $s.='<p>'.esc_html($result['scope'].' · Fuso do site '.$result['site_zone'].
            ($result['ga_zone']?' · GA4 '.$result['ga_zone']:'')).'</p>';
        $filters=array_filter([$c['country'],$c['device'],$c['page']]);
        if ($filters) {
            $s.='<p>Filtros da pesquisa · '.esc_html(implode(' · ',$filters)).'</p>';
        }
        $groups=[
            'search'=>['clicks'=>'Cliques','impressions'=>'Impressões','ctr'=>'CTR','position'=>'Posição ponderada'],
            'ga4'=>['views'=>'Visualizações','sessions'=>'Sessões','organic'=>'Sessões orgânicas'],
            'rank'=>['tracked'=>'Termos rastreados com dados','tracked_position'=>'Posição dos termos'],
            'index'=>['inspected'=>'Inspeções','indexed'=>'Inspeções aprovadas'],
            'speed'=>['mobile'=>'Média PageSpeed celular','desktop'=>'Média PageSpeed computador'],
            'analysis'=>['analysis'=>'Última auditoria técnica'],
        ];
        if (!empty($result['ad_currency'])) {
            $groups['adsense']=['earnings'=>'AdSense · receita estimada da conta ('.$result['ad_currency'].')','ad_views'=>'Visualizações no AdSense','ad_days'=>'Dias com dados do AdSense'];
            $c['sections'][]='adsense';
        }
        $cell=' style="text-align:right;padding:7px;border-bottom:1px solid #ddd"';
        $s.='<table style="width:100%;border-collapse:collapse"><thead><tr><th>Indicador</th><th>Atual</th><th>Anterior</th><th>Diferença</th></tr></thead><tbody>';
        foreach ($groups as $section=>$list) {
            if (!in_array($section,$c['sections'],true)) {
                continue;
            }
            foreach ($list as $k=>$label) {
                $a=$result['current'][$k]??null;
                $b=$result['previous'][$k]??null;
                $suffix=$k==='ctr'?'%':'';
                $diff=$a===null || $b===null?'—':(($a>$b?'+':'').self::format($a-$b,$suffix?' p.p.':''));
                $s.='<tr><td>'.esc_html($label).'</td><td'.$cell.'>'.esc_html(self::format($a,$suffix)).'</td><td'.$cell.'>'.
                    esc_html(self::format($b,$suffix)).'</td><td'.$cell.'>'.esc_html($diff).'</td></tr>';
            }
        }
        $s.='</tbody></table>';
        foreach (['search_collected'=>'Search Console','collected'=>'GA4'] as $field=>$source) {
            if (!empty($result['current'][$field])) {
                $s.='<p>'.esc_html($source.' · última coleta concluída em '.wp_date('d/m/Y H:i',(int)$result['current'][$field])).'</p>';
            }
        }
        if (!empty($result['current']['quality'])) {
            $s.='<p>O GA4 informou amostragem, limiar de privacidade ou dados agrupados nesta coleta.</p>';
        }
        foreach (['coverage'=>'Search Console','ga_coverage'=>'GA4'] as $key=>$label) {
            foreach (['current'=>'atual','previous'=>'anterior'] as $p=>$caption) {
                if (isset($result[$p][$key])) {
                    $r=$result[$p][$key];
                    $s.='<p>'.esc_html($label.' '.$caption.' · '.$r['days'].'/'.$dates['days'].' dias com dados'.
                        ($r['days']?' · '.$r['first'].' a '.$r['last']:'').($r['days']<$dates['days']?' · cobertura incompleta':'')).'</p>';
                }
            }
        }
        if (($c['layout']??'')==='summary') unset($result['term'],$result['page']);
        foreach (['term'=>'Consultas','page'=>'Páginas'] as $column=>$title) {
            foreach (['up'=>'em alta','down'=>'em queda'] as $key=>$label) {
                if (!empty($result[$column][$key])) {
                    $s.='<h3>'.$title.' '.$label.'</h3><ul>';
                    foreach ($result[$column][$key] as $entry) {
                        $note=match(true) {
                            $entry['first_day']>=$dates['current'][0]=>' · sem amostra anterior',
                            $entry['last_day']<$dates['current'][0]=>' · sem amostra atual',
                            (int)$entry['earlier']===0=>' · base anterior zero',default=>'',
                        };
                        $s.='<li>'.esc_html($entry['label'].' · '.($entry['delta']>0?'+':'').$entry['delta'].' cliques'.$note).'</li>';
                    }
                    $s.='</ul>';
                }
            }
        }
        if (!empty($c['action_url']) && !empty($c['action_text'])) {
            $s.='<p><a href="'.esc_url($c['action_url']).'">'.esc_html($c['action_text']).'</a></p>';
        }
        return $s.'<p><small>CTR = cliques / impressões. A posição usa as impressões com posição conhecida como peso. Uma posição menor é melhor. A cobertura indica dias com registros.</small></p><hr><p class="sx-report-footer">'.
            nl2br(esc_html($c['footer'])).'</p></div>';
    }
}
