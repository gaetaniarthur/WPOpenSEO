<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

final class PageSpeed
{
    public const OPTION='csgs_seo_pagespeed';
    public const DEVICES=['mobile'=>'Celular','desktop'=>'Computador'];
    private const ENDPOINT='https://pagespeedonline.googleapis.com/pagespeedonline/v5/runPagespeed';
    private const QUOTA='csgs_seo_pagespeed_quota';
    private const CURSOR='csgs_seo_pagespeed_cursor';

    public static function config(): array
    {
        return get_option(self::OPTION,[])+['enabled'=>false,'types'=>['page','post'],'ids'=>[],'all'=>false,'home'=>false,
            'days'=>7,'daily'=>50,'devices'=>array_keys(self::DEVICES)];
    }

    public static function configure(array $input): void
    {
        Access::reports();
        $ids=array_values(array_filter(wp_parse_id_list($input['ids']??[])));
        $values=['enabled'=>!empty($input['enabled']),'home'=>!empty($input['home']),'all'=>!empty($input['all']),
            'types'=>array_values(array_intersect(Settings::types(),$input['types']??[])),'ids'=>$ids,
            'devices'=>array_values(array_intersect(array_keys(self::DEVICES),$input['devices']??[])),
            'days'=>max(1,min(90,(int)($input['days']??7))),'daily'=>max(1,min(5000,(int)($input['daily']??50)))];
        if ($values['enabled'] && (!$values['devices'] || (!$ids && !$values['all'] && !$values['home']))) {
            throw new RuntimeException('Selecione ao menos uma página e um dispositivo.');
        }
        ServiceStore::install();
        update_option(self::OPTION,$values,false);
        delete_option(self::CURSOR);
        ServiceStore::schedule();
    }

    private static function publicUrl(string $url): bool
    {
        $parts=PublicHttp::address($url);
        $host=strtolower($parts['host']??'');
        if (!$parts || isset($parts['query']) || preg_match('/(?:\.local|\.lan|\.internal|\.invalid|\.localhost|\.test|\.example)$/D',$host)
            || strtolower((string)wp_parse_url(home_url('/'),PHP_URL_HOST))!==$host
            || preg_match('~/(?:wp-admin|wp-login\.php|wp-json|wp-cron\.php)(?:/|$)~i',$parts['path']??'')) {
            return false;
        }
        return true;
    }

    public static function eligible(int $id,array $c): ?string
    {
        if (!$c['enabled'] || !get_option('blog_public')) {
            return null;
        }
        if ($id===0) {
            if (!$c['home']) {
                return null;
            }
            $front=get_option('show_on_front')==='page'?(int)get_option('page_on_front'):0;
            if (!$front) {
                $url=home_url('/');
                return self::publicUrl($url)?$url:null;
            }
            $id=$front;
        } elseif (!$c['all'] && !in_array($id,$c['ids'],true)) {
            return null;
        }
        $post=AutoLinks::publicPost($id);
        if (!$post || !in_array($post->post_type,$c['types'],true)) {
            return null;
        }
        $settings=new Settings();
        $fields=$settings->postFields($post,$settings->get(),$settings->titles(),$settings->readingPages());
        $url=Sitemap::indexablePostUrl($post,$fields);
        return $url && self::publicUrl($url)?$url:null;
    }

    public static function saved(int $id): void
    {
        $c=self::config();
        if (!$c['enabled'] || wp_is_post_autosave($id) || wp_is_post_revision($id) || ChangeJournal::active()
            || (defined('WP_IMPORTING') && WP_IMPORTING)) {
            return;
        }
        try {
            foreach ($c['devices'] as $strategy) {
                self::queue($id,$strategy);
            }
        } catch (\Throwable) {
            do_action('seo_maxxing/service_delayed',self::class);
        }
    }

    public static function queue(int $id,string $device,bool $force=false): bool
    {
        if (!Modules::enabled('reports')) return false;
        $c=self::config();
        if (!in_array($device,$c['devices'],true) || !isset(self::DEVICES[$device]) || !($url=self::eligible($id,$c))) {
            return false;
        }
        if ($force) {
            Access::reports();
        }
        ServiceStore::install();
        $key=self::key($url,$device);
        $previous=WorkStore::get('psi-job',$key);
        if ($previous) {
            if ($force && $previous['status']!=='queued' && $previous['status']!=='retry') {
                WorkStore::save($previous,compact('url','device','id')+['attempts'=>0,'message'=>'Atualização solicitada'],'queued',time());
                return true;
            }
            if ($previous['status']==='discarded') {
                WorkStore::save($previous,compact('url','device','id')+['attempts'=>0],'queued',time());
                return true;
            }
            return false;
        }
        $latest=$force?null:self::latest($url,$device);
        $due=$latest && $latest['measured_at']?max(time(),strtotime($latest['measured_at'].' UTC')+$c['days']*DAY_IN_SECONDS):time();
        return WorkStore::put('psi-job',$key,compact('url','device','id')+['attempts'=>0],'queued','',$due,null,true);
    }

    public static function key(string $url,string $device): string
    {
        return hash('sha256',$url."\n".$device);
    }

    public static function latest(string $url,string $device='mobile'): ?array
    {
        if (!ServiceStore::ready()) {
            return null;
        }
        return WorkStore::rows('SELECT * FROM %i WHERE url_hash=%s AND device=%s ORDER BY measured_at DESC,sample_id DESC LIMIT 1',
            ServiceStore::table('speed'),hash('sha256',$url),$device)[0]??null;
    }

    public static function history(int $limit=30): array
    {
        if (!ServiceStore::ready()) {
            return [];
        }
        return WorkStore::rows('SELECT * FROM %i ORDER BY measured_at DESC,sample_id DESC LIMIT %d',
            ServiceStore::table('speed'),max(1,min(500,$limit)));
    }

    private static function scan(array $c): void
    {
        global $wpdb;
        $cursor=(int)get_option(self::CURSOR,0);
        if ($c['all']) {
            $types=$c['types'];
            $slots=implode(',',array_fill(0,count($types),'%s'));
            $ids=$types?array_map('intval',array_column(WorkStore::rows(
                "SELECT ID FROM %i WHERE ID>%d AND post_status='publish' AND post_password='' AND post_type IN ($slots) ORDER BY ID LIMIT 30",
                $wpdb->posts,$cursor,...$types),'ID')):[];
        } else {
            $ids=array_values(array_filter($c['ids'],static fn($i)=>$i>$cursor));
            sort($ids);
            $ids=array_slice($ids,0,30);
        }
        $next=count($ids)===30?end($ids):0;
        if (!$cursor && $c['home']) {
            array_unshift($ids,0);
        }
        foreach ($ids as $id) {
            foreach ($c['devices'] as $device) {
                self::queue($id,$device);
            }
        }
        update_option(self::CURSOR,$next,false);
    }

    public static function tick(): void
    {
        $c=self::config();
        if (!$c['enabled']) {
            return;
        }
        ServiceStore::install();
        WorkStore::lock('psi-scan',static fn()=>self::scan($c));
        $start=time();
        foreach (WorkStore::rows("SELECT token FROM %i WHERE kind='psi-job' AND status IN ('queued','retry','waiting','failed')
            AND due<=%d ORDER BY due,token LIMIT 3",WorkStore::table(),time()) as $row) {
            self::run($row['token']);
            if (time()-$start>=20) {
                break;
            }
        }
    }

    private static function quota(int $daily): bool
    {
        return WorkStore::lock('psi-quota',static function () use ($daily):bool {
            $today=gmdate('Y-m-d');
            $q=get_option(self::QUOTA,[]);
            if (($q['day']??'')!==$today) {
                $q=['day'=>$today,'n'=>0];
            }
            if ($q['n']>=$daily || ($q['wait']??0)>time()) {
                return false;
            }
            $q['n']++;
            return update_option(self::QUOTA,$q,false);
        },2);
    }

    public static function run(string $key): string
    {
        return WorkStore::lock('psi:'.$key,static function () use ($key):string {
            $c=self::config();
            $row=WorkStore::get('psi-job',$key);
            if (!$row || !$c['enabled'] || $row['status']==='discarded' || $row['due']>time()) {
                return 'idle';
            }
            $d=$row['body'];
            if (!in_array($d['device'],$c['devices'],true) || self::eligible($d['id'],$c)!==$d['url']) {
                WorkStore::save($row,$d,'discarded');
                return 'discarded';
            }
            if (!self::quota($c['daily'])) {
                return 'quota';
            }
            $d['last']=time();
            ++$d['attempts'];
            try {
                $sample=self::measure($d['url'],$d['device']);
                if (self::eligible($d['id'],self::config())!==$d['url'] || WorkStore::get('psi-job',$key)['revision']!==$row['revision']) {
                    WorkStore::save($row,$d,'discarded');
                    return 'discarded';
                }
                $d['message']='Medição concluída';
                $d['attempts']=0;
                WorkStore::query('START TRANSACTION');
                try {
                    self::store($d['id'],$d['url'],$d['device'],$sample);
                    WorkStore::save($row,$d,'waiting',time()+$c['days']*DAY_IN_SECONDS);
                    WorkStore::query('COMMIT');
                } catch (\Throwable $error) {
                    WorkStore::query('ROLLBACK');
                    throw $error;
                }
                return 'ok';
            } catch (\Throwable $e) {
                $d['message']=match ($e->getCode()) {
                    429=>'Cota temporariamente esgotada',401,403=>'Autorização recusada',422=>'Resposta incompatível',
                    default=>'Falha na medição',
                };
                $retry=$d['attempts']<4 && !in_array($e->getCode(),[401,403,422],true);
                $delay=max($e->getCode()===429?600:60,60*(2**min(6,$d['attempts'])),(int)(get_option(self::QUOTA,[])['wait']??0)-time());
                if (!$retry) {
                    $d['attempts']=0;
                }
                WorkStore::save($row,$d,$retry?'retry':'failed',time()+($retry?$delay:$c['days']*DAY_IN_SECONDS));
                return $retry?'retry':'failed';
            }
        });
    }

    private static function measure(string $url,string $device): array
    {
        $key=defined('SEO_MAXXING_PSI_KEY')?(string)SEO_MAXXING_PSI_KEY:'';
        $endpoint=self::ENDPOINT.'?'.http_build_query(['url'=>$url,'strategy'=>$device,'category'=>'performance'],'','&',PHP_QUERY_RFC3986);
        $response=wp_safe_remote_get($endpoint,['headers'=>$key!==''?['X-Goog-Api-Key'=>$key]:[],
            'timeout'=>50,'redirection'=>0,'limit_response_size'=>8*MB_IN_BYTES]);
        $code=(int)wp_remote_retrieve_response_code($response);
        if ($code===429) {
            $raw=(string)wp_remote_retrieve_header($response,'retry-after');
            $delay=ctype_digit($raw)?(int)$raw:((int)strtotime($raw)-time());
            WorkStore::lock('psi-quota',static function () use ($delay):void {
                $q=get_option(self::QUOTA,[]);
                $q['wait']=max($q['wait']??0,time()+max(600,min(7*DAY_IN_SECONDS,$delay)));
                update_option(self::QUOTA,$q,false);
            },2);
        }
        if (is_wp_error($response) || $code!==200) {
            throw new RuntimeException('Serviço indisponível.',$code);
        }
        $result=json_decode(wp_remote_retrieve_body($response),true,100);
        $lh=$result['lighthouseResult']??[];
        $score=$lh['categories']['performance']['score']??null;
        $final=$lh['finalDisplayedUrl']??$lh['finalUrl']??'';
        $strategy=$lh['configSettings']['formFactor']??$lh['configSettings']['emulatedFormFactor']??'';
        if ((!is_float($score) && !is_int($score)) || $score<0 || $score>1 || $strategy!==$device
            || ($lh['requestedUrl']??'')!==$url || !self::publicUrl($final) || !empty($lh['runtimeError'])) {
            throw new RuntimeException('Resposta de desempenho inválida.',422);
        }
        $measurements=[];
        foreach (['largest-contentful-paint'=>'LCP','cumulative-layout-shift'=>'CLS','first-contentful-paint'=>'FCP',
            'total-blocking-time'=>'TBT','interactive'=>'TTI','speed-index'=>'SI'] as $field=>$label) {
            $metric=$lh['audits'][$field]['numericValue']??null;
            if (is_numeric($metric) && $metric>=0) {
                $measurements[$label]=['value'=>(float)$metric,'unit'=>$label==='CLS'?'score':'ms'];
            }
        }
        // Field percentiles and lab metrics have different populations. Keep them separate.
        foreach (['LARGEST_CONTENTFUL_PAINT_MS'=>'LCP','INTERACTION_TO_NEXT_PAINT'=>'INP','CUMULATIVE_LAYOUT_SHIFT_SCORE'=>'CLS','FIRST_CONTENTFUL_PAINT_MS'=>'FCP'] as $field=>$label) {
            $metric=$result['loadingExperience']['metrics'][$field]['percentile']??null;
            if (!is_numeric($metric) || !is_finite((float)$metric) || (float)$metric<0) continue;
            $measurements[$label.' campo p75']=['value'=>$label==='CLS'?(float)$metric/100:(float)$metric,'unit'=>$label==='CLS'?'score':'ms'];
        }
        $shot=$lh['audits']['final-screenshot']['details']['data']??'';
        if (!is_string($shot) || strlen($shot)>400000 || !preg_match('~^data:image/(png|jpeg);base64,([A-Za-z0-9+/]+=*)$~D',$shot,$m)
            || !($image=base64_decode($m[2],true)) || !($size=@getimagesizefromstring($image)) || $size['mime']!=='image/'.$m[1]
            || $size[0]*$size[1]>8000000) {
            $shot='';
        }
        $time=strtotime($lh['fetchTime']??$result['analysisUTCTimestamp']??'')?:time();
        return ['score'=>(int)round(100*$score),'time'=>gmdate('Y-m-d H:i:s',$time),'final'=>$final,
            'engine'=>substr(sanitize_text_field($lh['lighthouseVersion']??''),0,60),'metrics'=>$measurements,
            'shot'=>$shot,'source'=>'PageSpeed Insights'];
    }

    private static function store(int $id,string $url,string $device,array $sample): string
    {
        global $wpdb;
        $key=hash('sha256',WorkStore::json([$url,$device,$sample['time'],$sample['source'],$sample['score']]));
        $row=['sample_id'=>$key,'url_hash'=>hash('sha256',$url),'post_id'=>$id,'requested'=>$url,'final_url'=>$sample['final'],
            'device'=>$device,'measured_at'=>$sample['time'],'score'=>$sample['score'],'engine'=>$sample['engine'],
            'source'=>$sample['source'],'metrics'=>WorkStore::json($sample['metrics']),'date_shared'=>(int)($sample['shared']??0)];
        $table=ServiceStore::table('speed');
        if (!WorkStore::rows('SELECT sample_id FROM %i WHERE sample_id=%s',$table,$key) && !$wpdb->insert($table,$row)) {
            throw new RuntimeException('Falha ao salvar medição.');
        }
        if (!empty($sample['shot'])) {
            WorkStore::put('psi-shot',$key,['uri'=>$sample['shot']],'ready','',time()+30*DAY_IN_SECONDS,null,true);
        }
        return $key;
    }

    public static function shot(string $sample): string
    {
        if (!current_user_can('seo_maxxing_reports')) {
            return '';
        }
        $shot=WorkStore::get('psi-shot',$sample);
        return $shot && $shot['due']>time()?$shot['body']['uri']:'';
    }

    public static function importLegacy(bool $apply): array
    {
        global $wpdb;
        Access::reports();
        $table=$wpdb->prefix.'rank_math_analytics_objects';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)))!==$table) {
            return ['measurements'=>0];
        }
        $cols=array_column(WorkStore::rows('SHOW COLUMNS FROM %i',$table),'Field');
        $wanted=['object_id','pagespeed_refreshed','mobile_pagescore','desktop_pagescore','mobile_interactive','desktop_interactive'];
        if (array_diff($wanted,$cols)) {
            throw new RuntimeException('A tabela de medições de origem não possui as colunas esperadas.');
        }
        $samples=[];
        foreach (WorkStore::rows('SELECT '.implode(',',$wanted).' FROM %i WHERE pagespeed_refreshed IS NOT NULL',$table) as $item) {
            $post=AutoLinks::publicPost((int)$item['object_id']);
            if (!$post) {
                continue;
            }
            $url=get_permalink($post);
            foreach (array_keys(self::DEVICES) as $device) {
                $score=$item[$device.'_pagescore'];
                if (!is_numeric($score) || $score<0 || $score>100) {
                    continue;
                }
                $time=$item['pagespeed_refreshed'];
                $time=strtotime($time)>0?get_gmt_from_date($time):null;
                $tti=$item[$device.'_interactive'];
                $samples[]=[$post->ID,$url,$device,['time'=>$time,'score'=>(int)$score,'shared'=>1,'source'=>'Rank Math',
                    'engine'=>'','final'=>$url,'metrics'=>is_numeric($tti)?['TTI'=>['value'=>(float)$tti,'unit'=>'s']]:[]]];
            }
        }
        if (!$apply) {
            return ['measurements'=>count($samples)];
        }
        ServiceStore::install();
        return ChangeJournal::batch('legacy-speed',[ServiceStore::table('speed')],static function (ChangeJournal $j) use ($samples):array {
            $window=ChangeJournal::window('speed');
            foreach ($samples as $record) {
                self::store(...$record);
            }
            $j->changes('speed',$window);
            return ['measurements'=>count($samples)];
        });
    }
}
