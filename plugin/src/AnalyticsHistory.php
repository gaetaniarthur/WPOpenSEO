<?php

declare(strict_types=1);

namespace Csgs\Seo;

/** Historical slices are published inside the completed job's transaction. */
final class AnalyticsHistory
{
    public static function dataset(array $config): string
    {
        return hash('sha256','history|'.$config['property'].'|'.$config['stream']);
    }

    public static function retain(array $config, array $job): void
    {
        if ($job['path']!=='' || $job['source']!=='') return;
        $dataset=self::dataset($config);
        $table=AnalyticsStore::table();
        $dimensions=['day'=>'day'];
        if ($job['auto']) $dimensions+=['prevday'=>'day','organic'=>'organic','prevorganic'=>'organic'];
        if (!empty($job['detail'])) $dimensions['detail']='detail';
        foreach ($dimensions as $input=>$dimension) {
            $prev=str_starts_with($input,'prev');
            $start=$job[$prev?'prevStart':'start']; $end=$job[$prev?'prevEnd':'end'];
            AnalyticsStore::execute('DELETE FROM %i WHERE dataset=%s AND dimension=%s AND day BETWEEN %s AND %s',
                $table,$dataset,$dimension,$start,$end);
            AnalyticsStore::execute('INSERT INTO %i (dataset,dimension,fingerprint,day,page,origin,views,sessions,users)
                SELECT %s,%s,fingerprint,day,page,origin,views,sessions,users FROM %i
                WHERE dataset=%s AND dimension=%s AND day BETWEEN %s AND %s',
                $table,$dataset,$dimension,$table,$job['dataset'],$input,$start,$end);
        }
        $days=(int)($config['retention']??0);
        if ($days>=90) {
            $cut=(new \DateTimeImmutable('today',new \DateTimeZone($config['timezone']??'UTC')))->modify('-'.$days.' days');
            AnalyticsStore::execute('DELETE FROM %i WHERE dataset=%s AND day<%s',$table,$dataset,$cut->format('Y-m-d'));
        }
    }

    public static function rows(array $config, array $filters, int $offset=0, int $limit=100): array
    {
        if (empty($config['property']) || empty($config['stream']) || !AnalyticsStore::ready()) return [];
        global $wpdb;
        $path=trim($filters['path']??'');
        $source=trim($filters['source']??'');
        $mode=$filters['mode']??'day';
        $dimension=$path!=='' || $source!=='' || $mode==='detail' ? 'detail' : ($mode==='organic'?'organic':'day');
        $where='dataset=%s AND dimension=%s';
        $args=[AnalyticsStore::table(),self::dataset($config),$dimension];
        foreach (['start'=>'>=','end'=>'<='] as $key=>$op) {
            if (!empty($filters[$key])) {
                if (!SearchConsoleStore::day($filters[$key])) return [];
                $where.=" AND day$op%s";$args[]=$filters[$key];
            }
        }
        foreach (['page'=>$path,'origin'=>$source] as $key=>$value) {
            if ($value==='') continue;
            $where.=" AND $key LIKE %s";
            $args[]='%'.$wpdb->esc_like($value).'%';
        }
        return $wpdb->get_results($wpdb->prepare("SELECT day,page,origin,views,sessions,users FROM %i WHERE $where ORDER BY day DESC,views DESC,fingerprint LIMIT %d OFFSET %d",
            [...$args,min(1000,max(1,$limit)),max(0,$offset)]),ARRAY_A) ?: [];
    }
}
