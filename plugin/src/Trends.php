<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

final class Trends
{
    public const OPTION='csgs_seo_trends';
    public const SAVED='csgs_seo_trends_saved';
    public const PERIODS=['today 3-m'=>'Últimos 90 dias','today 12-m'=>'Últimos 12 meses','today 5-y'=>'Últimos 5 anos','all'=>'Desde 2004'];

    public static function config(): array
    {
        return get_option(self::OPTION,[])+['enabled'=>false,'automatic'=>false,'refresh'=>false,'provider'=>'adapter','hours'=>12,'daily'=>100];
    }

    public static function configure(array $values): void
    {
        Access::reports();
        $provider=($values['provider']??'')==='serpapi'?'serpapi':'adapter';
        $enabled=isset($values['enabled']);
        $automatic=isset($values['automatic']);
        $hours=max(1,min(168,(int)($values['hours']??12)));
        $daily=max(1,min(5000,(int)($values['daily']??100)));
        if ($enabled && !self::connected($provider)) {
            throw new RuntimeException('Configure um provedor autorizado no servidor antes de ativar as consultas.');
        }
        $refresh=!empty($values['refresh']);
        update_option(self::OPTION,compact('enabled','automatic','refresh','provider','hours','daily'),false);
        ServiceStore::schedule();
    }

    public static function connected(string $provider): bool
    {
        return $provider==='serpapi'?(defined('SEO_MAXXING_SERPAPI_KEY') && (string)SEO_MAXXING_SERPAPI_KEY!==''):
            (bool)has_filter('seo_maxxing/trends_query');
    }

    public static function enqueue(): void
    {
        wp_enqueue_script('sx-trends',plugins_url('assets/trends.js',SEO_MAXXING_ENTRY),[],
            (string)filemtime(dirname(SEO_MAXXING_ENTRY).'/assets/trends.js'),true);
    }

    public static function attributes(\WP_Post $post): string
    {
        $c=self::config();
        $enabled=$c['enabled'] && self::connected($c['provider']);
        return sprintf(' data-trends-id="%d" data-url="%s" data-token="%s" data-enabled="%d" data-auto="%d" data-start="%d"',
            $post->ID,esc_url(admin_url('admin-ajax.php')),esc_attr(wp_create_nonce('sx-trends-'.$post->ID)),$enabled,
            $enabled && $c['automatic'] && $post->post_status==='publish' && $post->post_password==='',
            $c['provider']==='serpapi' || apply_filters('seo_maxxing/trends_since_2004',false));
    }

    public static function panel(\WP_Post $post): void
    {
        $fields=(new Settings())->post($post->ID);
        echo '<details class="sx-trends-box"'.self::attributes($post).'><summary>Comparar termos no Google Trends</summary>';
        printf('<p><label>Até cinco termos <input type="text" class="large-text" data-words value="%s"></label></p>',
            esc_attr($fields['focus_keyword']??''));
        echo '<label>Região <input class="small-text" type="text" data-region maxlength="7" value="BR"></label>
            <label>Período <select data-period>';
        foreach (self::PERIODS as $key=>$text) {
            printf('<option value="%s"%s>%s</option>',esc_attr($key),selected($key,'today 12-m',false),esc_html($text));
        }
        echo '</select></label><p><a data-open target="_blank" rel="noopener noreferrer">Abrir no Google Trends ↗</a></p>
            <div data-controls></div><div data-chart aria-live="polite"></div></details>';
    }

    private static function check(int $id): \WP_Post
    {
        $post=get_post($id);
        if (!$post || $id<1 || !current_user_can('edit_post',$id) || !in_array($post->post_type,Settings::types(),true)) {
            throw new RuntimeException('Documento sem permissão para edição.',403);
        }
        return $post;
    }

    private static function request(array $input): array
    {
        $values=$input['terms']??[];
        if (!is_array($values) || count($values)>5) {
            throw new RuntimeException('Use de um a cinco termos.');
        }
        $terms=[];
        foreach ($values as $term) {
            if (!is_string($term) || mb_strlen($term)>100 || str_contains($term,',')) {
                throw new RuntimeException('Confira os termos. Limite de 100 caracteres por termo.');
            }
            $term=trim(preg_replace('/\s+/u',' ',sanitize_text_field($term)));
            if ($term!=='') {
                $terms[mb_strtolower($term)]??=$term;
            }
        }
        $terms=array_values($terms);
        $region=strtoupper($input['region']??'BR');
        $period=$input['period']??'today 12-m';
        $granularity=$input['granularity']??'auto';
        $category=filter_var($input['category']??0,FILTER_VALIDATE_INT);
        if (!$terms || !preg_match('/^(?:[A-Z]{2}(?:-[A-Z0-9]{1,4})?)?$/D',$region) || !isset(self::PERIODS[$period])
            || $category===false || $category<0 || $category>99999 || !in_array($granularity,['auto','day','week','month'],true)) {
            throw new RuntimeException('Confira os termos, a região, a categoria e o período.');
        }
        return compact('terms','region','period','granularity','category');
    }

    private static function provider(array $q,string $provider): array
    {
        if ($provider==='adapter') {
            $response=apply_filters('seo_maxxing/trends_query',null,$q);
            if (!is_array($response)) {
                throw new RuntimeException('Provedor de tendências indisponível.',502);
            }
            return $response;
        }
        $params=['engine'=>'google_trends','data_type'=>'TIMESERIES','q'=>implode(',',$q['terms']),
            'geo'=>$q['region'],'date'=>$q['period'],'cat'=>$q['category'],'tz'=>0,'api_key'=>SEO_MAXXING_SERPAPI_KEY];
        $http=wp_safe_remote_get('https://serpapi.com/search.json?'.http_build_query($params,'','&',PHP_QUERY_RFC3986),
            ['timeout'=>18,'redirection'=>0,'limit_response_size'=>2*MB_IN_BYTES]);
        $status=(int)wp_remote_retrieve_response_code($http);
        if ($status!==200 || is_wp_error($http)) {
            throw new RuntimeException(match($status) {
                401,403=>'Autorização de tendências recusada.',429=>'Cota de tendências esgotada.',
                default=>'Falha no provedor de tendências.',
            },$status);
        }
        $json=json_decode(wp_remote_retrieve_body($http),true,64);
        $points=[];
        foreach ($json['interest_over_time']['timeline_data']??[] as $item) {
            $time=(string)($item['timestamp']??'');
            if (!ctype_digit($time) || (int)$time<1072915200) {
                throw new RuntimeException('A série retornada não possui datas válidas.');
            }
            $values=[];
            foreach ($q['terms'] as $index=>$word) {
                $cell=$item['values'][$index]??[];
                if (isset($cell['query']) && mb_strtolower($cell['query'])!==mb_strtolower($word)) {
                    throw new RuntimeException('O provedor retornou termos em ordem incompatível.');
                }
                $v=$cell['extracted_value']??null;
                $values[]=($cell['value']??'')==='<1'?0.5:$v;
            }
            $points[]=['date'=>gmdate('Y-m-d',(int)$time),'values'=>$values];
        }
        $span=isset($points[1])?(strtotime($points[1]['date'])-strtotime($points[0]['date']))/DAY_IN_SECONDS:0;
        $granularity=$span<=1?'day':($span<=8?'week':'month');
        return ['points'=>$points,'granularity'=>$granularity,'scale'=>'relative-100','unit'=>'Interesse relativo de 0 a 100'];
    }

    public static function compare(int $id,array $input,bool $manual): array
    {
        if (!Modules::enabled('reports')) throw new \RuntimeException('Tendências desativadas.');
        $post=self::check($id);
        $c=self::config();
        $provider=$c['provider'];
        if (!$c['enabled'] || !self::connected($provider)) {
            throw new RuntimeException('Configure e ative um provedor autorizado nas configurações de SEO.',403);
        }
        if (!$manual && (!$c['automatic'] || $post->post_status!=='publish' || $post->post_password!=='')) {
            throw new RuntimeException('Use o botão Consultar para enviar estes termos.',403);
        }
        $q=self::request($input);
        if ($provider==='adapter' && $q['period']==='all' && !apply_filters('seo_maxxing/trends_since_2004',false)) {
            throw new RuntimeException('O provedor selecionado não cobre o período desde 2004.');
        }
        WorkStore::install();
        $key=hash('sha256',WorkStore::json([$provider,$q,'scale-v1',wp_date('Y-m-d')]));
        return WorkStore::lock('trends:'.$key,static function () use ($c,$provider,$q,$key):array {
            $row=WorkStore::get('trends',$key);
            if ($row && $row['due']>time()) {
                return $row['body']+['cached'=>true];
            }
            WorkStore::lock('trends-quota',static function () use ($c):void {
                $quota=get_option('csgs_seo_trends_quota',[]);
                $day=gmdate('Y-m-d');
                $n=($quota['day']??'')===$day?(int)$quota['n']:0;
                if (++$n>$c['daily'] || !update_option('csgs_seo_trends_quota',compact('day','n'),false)) {
                    throw new RuntimeException('Cota diária de tendências atingida.',429);
                }
            },2);
            $result=self::provider($q,$provider);
            $scale=$result['scale']??'';
            $granularity=$result['granularity']??'';
            $points=$result['points']??null;
            if (!in_array($scale,['relative-100','consistent'],true) || !in_array($granularity,['day','week','month'],true)
                || ($q['granularity']!=='auto' && $granularity!==$q['granularity'])
                || !is_array($points) || !array_is_list($points) || count($points)<2 || count($points)>10000) {
                throw new RuntimeException('Sem série compatível com o período ou a granularidade selecionada.');
            }
            $last='';
            $safe=[];
            foreach ($points as $p) {
                $date=$p['date']??'';
                $values=$p['values']??null;
                if (!is_string($date) || !SearchConsoleStore::day($date) || $date<=$last || !is_array($values)
                    || !array_is_list($values) || count($values)!==count($q['terms'])) {
                    throw new RuntimeException('A série contém datas ou colunas inválidas.');
                }
                foreach ($values as $v) {
                    if ($v!==null && ((!is_int($v) && !is_float($v)) || !is_finite($v) || $v<0 || ($scale==='relative-100' && $v>100))) {
                        throw new RuntimeException('Valor fora da escala do provedor.');
                    }
                }
                $safe[]=compact('date','values');
                $last=$date;
            }
            $data=['query'=>$q,'points'=>$safe,'scale'=>$scale,'granularity'=>$granularity,'provider'=>$provider,
                'unit'=>mb_substr(sanitize_text_field($result['unit']??$scale),0,90),'time'=>time()];
            $due=time()+$c['hours']*HOUR_IN_SECONDS;
            if ($row) {
                WorkStore::save($row,$data,'cached',$due);
            } else {
                WorkStore::put('trends',$key,$data,'cached','',$due);
            }
            return $data+['cached'=>false];
        },1);
    }

    public static function scheduled(): bool
    {
        $c=self::config();
        return $c['enabled'] && $c['refresh'] && self::connected($c['provider']);
    }

    public static function tick(): void
    {
        if (!self::scheduled()) return;
        WorkStore::install();
        WorkStore::lock('trends-saved',static function() {
            $current=get_current_user_id();
            $state=(array)get_option('sx_trends_freshness',[]);
            $saved=(array)get_option(self::SAVED,[]);
            $state=array_intersect_key($state,$saved);
            $n=0;
            try {
                foreach ($saved as $key=>$row) {
                    if ($n>=2) break;
                    $id=(int)($row['post_id']??0);
                    $actor=absint($row['actor']??0);
                    if (!$actor || !$id || ($state[$key]['next']??0)>time() || !user_can($actor,'edit_post',$id)) continue;
                    $post=get_post($id);
                    if (!$post || $post->post_status!=='publish' || $post->post_password!=='' || !is_post_publicly_viewable($post)) continue;
                    wp_set_current_user($actor);
                    ++$n;
                    try {
                        $result=self::compare($id,$row['query'],true);
                        $state[$key]=['next'=>time()+DAY_IN_SECONDS,'success'=>$result['time'],'error'=>0];
                    } catch (\Throwable $e) {
                        $code=(int)$e->getCode()?:500;
                        $state[$key]=['next'=>time()+HOUR_IN_SECONDS,'error'=>$code]+($state[$key]??[]);
                        do_action('seo_maxxing/diagnostic','trends',$code);
                        if ($code===429) break;
                    }
                }
            } finally { wp_set_current_user($current); }
            update_option('sx_trends_freshness',$state,false);
        });
    }

    public static function ajax(): void
    {
        $id=absint($_POST['post_id']??0);
        check_ajax_referer('sx-trends-'.$id,'nonce');
        try {
            self::check($id);
            $action=$_POST['operation']??'compare';
            $input=wp_unslash($_POST);
            if ($action==='save') {
                $query=self::request($input);
                $saved=get_option(self::SAVED,[]);
                $saved[hash('sha256',WorkStore::json([$id,$query]))]=['post_id'=>$id,'actor'=>get_current_user_id(),'query'=>$query];
                update_option(self::SAVED,array_slice($saved,-250,null,true),false);
            }
            if (in_array($action,['save','list'],true)) {
                $items=array_filter(get_option(self::SAVED,[]),static fn($r)=>$r['post_id']===$id);
                wp_send_json_success(array_column($items,'query'));
            }
            wp_send_json_success(self::compare($id,$input,($input['manual']??'')==='1'));
        } catch (\Throwable $e) {
            wp_send_json_error($e instanceof RuntimeException?$e->getMessage():'Falha ao consultar a série.',
                in_array($e->getCode(),[403,429],true)?$e->getCode():422);
        }
    }
}
