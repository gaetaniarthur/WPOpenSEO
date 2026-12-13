<?php

declare(strict_types=1);

namespace Csgs\Seo;

use DOMDocument;

/** Bounded checks of an administrator's own published markup and local configuration only. */
final class AnalyzerSignals
{
    public const OPTION='csgs_seo_diagnostics';
    private float $deadline;
    private const GROUPS=['mobile_snapshot'=>'advanced','mobile_speed'=>'performance','non_www'=>'advanced',
        'image_header'=>'performance','minify_css'=>'performance','minify_js'=>'performance','active_theme'=>'wordpress',
        'active_plugins'=>'wordpress','directory_listing'=>'security'];

    public function examine(array $page,bool $own): array
    {
        $out=[];
        foreach (self::GROUPS as $key=>$group) {
            $out[$key]=[$group,'info','Inconclusivo. Requer evidência da própria instalação.',''];
        }
        if (!$own || !current_user_can('seo_maxxing_analyzer') || !str_starts_with($page['url'],home_url('/')) ||
            !PublicHttp::address($page['url'])) {
            return $out;
        }
        $this->deadline=microtime(true)+7;
        $host=strtolower((string)wp_parse_url($page['url'],PHP_URL_HOST));
        $sample=PageSpeed::latest($page['url'],'mobile');
        $days=PageSpeed::config()['days'];
        if ($sample) {
            $age=!$sample['measured_at'] || (int)strtotime($sample['measured_at'].' UTC')<time()-$days*DAY_IN_SECONDS;
            $value=(int)$sample['score'];
            $time=($sample['measured_at']?:'Data desconhecida').($sample['date_shared']?' · data compartilhada':'');
            $out['mobile_speed']=['performance',$age?'info':($value>=90?'ok':($value>=50?'warning':'fail')),
                $age?'Medição vencida. Solicite a atualização no painel de desempenho.':"$value/100 · $time",
                'Priorize recursos necessários para exibir o conteúdo inicial.'];
            if (!$age && PageSpeed::shot($sample['sample_id'])) {
                $out['mobile_snapshot']=['advanced','ok','Captura de tela da medição móvel · '.$time,''];
            } else {
                $out['mobile_snapshot']=['advanced','info','Sem captura disponível na última medição válida.',''];
            }
        } else {
            $out['mobile_speed']=['performance','info','Sem medição móvel. Consulte o painel de desempenho.',''];
            $out['mobile_snapshot']=['advanced','info','O serviço não forneceu uma captura móvel.',''];
        }
        $doc=new DOMDocument();
        if (!@$doc->loadHTML('<?xml encoding="utf-8" ?>'.$page['body'],LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) {
            return $out;
        }
        $config=get_option(self::OPTION,[]);
        if (!empty($config['alias']) && $config['alias']===$host) {
            $out['non_www']=$this->alias($page,$doc);
        } else {
            $out['non_www']=['advanced','info','Confirme o controle dos dois nomes de domínio no painel de auditoria.',''];
        }
        $references=$this->assets($doc,$page['url']);
        $out['image_header']=$this->images($references['images']);
        $out['minify_css']=$this->scripts($references['css'],'css');
        $out['minify_js']=$this->scripts($references['js'],'js');
        $html=$page['body'];
        $themes=array_unique(array_filter([get_stylesheet(),get_template()]));
        $visible=0;
        foreach ($themes as $name) {
            if (str_contains($html,'/themes/'.rawurlencode($name).'/')) {
                ++$visible;
            }
        }
        $out['active_theme']=['wordpress',!$themes?'info':($visible?'warning':'ok'),
            $visible.' de '.count($themes).' temas ativos identificáveis no HTML entregue.',
            'Revise somente metadados públicos desnecessários.'];
        $plugins=array_unique(array_merge(get_option('active_plugins',[]),array_keys(get_site_option('active_sitewide_plugins',[]))));
        $visible=$audited=0;
        foreach ($plugins as $plugin) {
            $folder=dirname($plugin);
            if ($folder==='.') {
                continue;
            }
            ++$audited;
            if (str_contains($html,'/plugins/'.rawurlencode($folder).'/')) {
                ++$visible;
            }
        }
        $out['active_plugins']=['wordpress',!$audited?'info':($visible?'warning':'ok'),
            "$visible de $audited plugins locais com pasta própria aparecem no HTML.",'Revise os recursos públicos carregados pela página.'];
        $listing=apply_filters('seo_maxxing/directory_listing',defined('SEO_MAXXING_DIRECTORY_LISTING')?SEO_MAXXING_DIRECTORY_LISTING:null);
        if (is_bool($listing)) {
            $out['directory_listing']=['security',$listing?'fail':'ok',
                $listing?'Configuração administrativa indica listagem habilitada.':'Listagem desabilitada segundo a configuração administrativa.',
                'Desative a listagem de diretórios na configuração do servidor.'];
        }
        return $out;
    }

    private function fetch(string $url,bool $head=false): mixed
    {
        if (microtime(true)>$this->deadline || !PublicHttp::address($url)) {
            return null;
        }
        $params=['timeout'=>max(1,min(2,(int)ceil($this->deadline-microtime(true)))),'redirection'=>0,
            'limit_response_size'=>262145,'cookies'=>[],'user-agent'=>'SEO Maxxing site diagnostics'];
        $r=$head?wp_safe_remote_head($url,$params):wp_safe_remote_get($url,$params);
        return is_wp_error($r)?null:$r;
    }

    private function canonical(DOMDocument $doc,string $url): string
    {
        foreach ($doc->getElementsByTagName('link') as $tag) {
            if (strtolower(trim($tag->getAttribute('rel')))==='canonical') {
                return LinkExtractor::absoluteUrl($tag->getAttribute('href'),$url);
            }
        }
        return '';
    }

    private function alias(array $page,DOMDocument $doc): array
    {
        $url=$page['url'];
        $p=wp_parse_url($url);
        $h=strtolower($p['host']);
        $other=str_starts_with($h,'www.')?substr($h,4):'www.'.$h;
        $path=$p['path']??'/';
        $alias=$p['scheme'].'://'.$other.$path;
        $unavailable=['advanced','info','Não foi possível confirmar os dois domínios autorizados.',''];
        $fail=['advanced','fail','Os dois nomes não convergem para o mesmo destino e URL canônica.',
            'Use um redirecionamento permanente para o domínio canônico.'];
        $seen=[];
        for ($n=0;$n<=4;++$n) {
            $a=wp_parse_url($alias);
            if (!$a || !in_array(strtolower($a['host']??''),[$h,$other],true) || isset($a['query'])
                || untrailingslashit($a['path']??'/')!==untrailingslashit($path)) {
                return $fail;
            }
            if (isset($seen[$alias])) {
                return ['advanced','fail','Ciclo de redirecionamento entre os nomes autorizados.',$fail[3]];
            }
            $seen[$alias]=true;
            $r=$this->fetch($alias);
            if (!$r) {
                return $unavailable;
            }
            $status=wp_remote_retrieve_response_code($r);
            if (in_array($status,[301,302,303,307,308],true)) {
                $location=wp_remote_retrieve_header($r,'location');
                if (!is_string($location) || !$location) {
                    return $unavailable;
                }
                $alias=LinkExtractor::absoluteUrl($location,$alias);
                continue;
            }
            if ($status!==200) {
                return $unavailable;
            }
            if ($alias!==$url) {
                return $fail;
            }
            $alternate=new DOMDocument();
            if (!@$alternate->loadHTML(wp_remote_retrieve_body($r)?:' ',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) {
                return $unavailable;
            }
            $canonical=$this->canonical($doc,$url);
            $second=$this->canonical($alternate,$alias);
            if (!$canonical || !$second) {
                return $unavailable;
            }
            return $canonical===$url && $second===$url?['advanced','ok',"Os dois nomes convergem em $n salto(s) e usam a mesma canônica.",'']:$fail;
        }
        return $unavailable;
    }

    private function assets(DOMDocument $doc,string $base): array
    {
        $list=['images'=>[],'css'=>[],'js'=>[]];
        $origin=wp_parse_url($base);
        foreach (['img'=>['src','images','jpe?g|webp|avif|gif|png|svg'],'link'=>['href','css','css'],'script'=>['src','js','m?js']] as $tag=>[$attribute,$kind,$extensions]) {
            foreach ($doc->getElementsByTagName($tag) as $node) {
                if ($tag==='link' && !preg_match('/\bstylesheet\b/i',$node->getAttribute('rel'))) {
                    continue;
                }
                $asset=LinkExtractor::absoluteUrl($node->getAttribute($attribute),$base);
                $url=PublicHttp::address($asset);
                $path=$url['path']??'';
                if (!$url || $url['host']!==$origin['host'] || $url['scheme']!==$origin['scheme']
                    || str_contains(rawurldecode($path),'..') || preg_match('~/(wp-admin|wp-json|private)/~i',$path)
                    || !preg_match('~\.(?:'.$extensions.')$~iD',$path)
                    || (isset($url['query']) && !preg_match('/^(?:ver|v)=[a-z0-9._-]{1,60}$/iD',$url['query']))) {
                    continue;
                }
                $list[$kind][$asset]=$asset;
                if (count($list[$kind])===3) {
                    break;
                }
            }
        }
        return $list;
    }

    private function images(array $urls): array
    {
        $ok=$missing=$blocked=0;
        foreach ($urls as $url) {
            $r=$this->fetch($url,true);
            if (!$r || wp_remote_retrieve_response_code($r)!==200) {
                ++$missing;
                continue;
            }
            $control=strtolower((string)wp_remote_retrieve_header($r,'cache-control'));
            $expires=strtotime((string)wp_remote_retrieve_header($r,'expires'));
            $date=strtotime((string)wp_remote_retrieve_header($r,'date'))?:time();
            if (preg_match('/\b(no-store|no-cache|private)\b/',$control)) {
                ++$blocked;
            } elseif (preg_match('/\bmax-age\s*=\s*"?(\d+)/',$control,$match)) {
                $match[1]>0?++$ok:++$blocked;
            } elseif ($expires!==false) {
                $expires>$date?++$ok:++$blocked;
            } else {
                ++$missing;
            }
        }
        $status=$blocked?'warning':($ok && !$missing?'ok':'info');
        return ['performance',$status,"Imagens com expiração válida $ok · restrição explícita $blocked · inconclusivas $missing.",
            'Configure política de cache para as imagens públicas versionadas.'];
    }

    /** Whitespace between lexical tokens, outside strings and comments. Borderline samples stay inconclusive. */
    public static function compact(string $code,string $type): ?bool
    {
        if (strlen($code)<80 || strlen($code)>262144) {
            return null;
        }
        $clean=preg_replace('~"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|\x60(?:[^\x60\\\\]|\\\\.)*\x60|/\*.*?\*/~s','x',$code);
        if (!$clean) {
            return null;
        }
        if ($type==='js') {
            $clean=preg_replace('~//[^\n]*~','',$clean);
        }
        $tokens=preg_match_all('/[;{}=:,]/',$clean);
        if ($tokens<8 || substr_count($clean,'{')!==substr_count($clean,'}')) {
            return null;
        }
        $spaces=preg_match_all('/(?:[;{}=:,]\s+|\s+[;{}=:,])/',$clean);
        if ($spaces/$tokens>0.27 || preg_match_all('/\n[ \t]{2,}/',$clean)>3) {
            return false;
        }
        return $spaces/$tokens<0.08?true:null;
    }

    private function scripts(array $urls,string $type): array
    {
        $yes=$no=$missing=0;
        foreach ($urls as $url) {
            $r=$this->fetch($url);
            $content=(string)wp_remote_retrieve_header($r?:[],'content-type');
            $expected=$type==='css'?'~^text/css\b~i':'~^(?:application|text)/(?:x-)?(?:java|ecma)script\b~i';
            if (!$r || wp_remote_retrieve_response_code($r)!==200 || !preg_match($expected,$content)) {
                ++$missing;
                continue;
            }
            $test=self::compact(wp_remote_retrieve_body($r),$type);
            $test===true?++$yes:($test===false?++$no:++$missing);
        }
        return ['performance',$no?'warning':($yes && !$missing?'ok':'info'),
            strtoupper($type)." · amostras compactas $yes · sem minificação aparente $no · inconclusivas $missing.",
            'Confira o processo de minificação dos arquivos do site.'];
    }
}
