<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class RobotsInspector
{
    public static function document(): array
    {
        $physical=ABSPATH.'robots.txt';
        if (is_file($physical)) {
            return ['source'=>'Arquivo físico no diretório do WordPress','text'=>is_readable($physical)?(string)file_get_contents($physical,false,null,0,512000):''];
        }
        $folder=(string)wp_parse_url(site_url(),PHP_URL_PATH);
        $text="User-agent: *\nDisallow: $folder/wp-admin/\nAllow: $folder/wp-admin/admin-ajax.php\n";
        return ['source'=>'Filtro virtual do WordPress','text'=>(string)apply_filters('robots_txt',$text,(bool)get_option('blog_public'))];
    }

    public static function inspect(string $text,string $agent,string $path): array
    {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,64}$/D',$agent) || !str_starts_with($path,'/') || strlen($path)>2048 || strlen($text)>512000)
            throw new \InvalidArgumentException('Confira agente, caminho e tamanho do arquivo.');
        $groups=[];$agents=[];$rules=[];
        foreach (preg_split('/\r\n?|\n/',preg_replace('/^\xEF\xBB\xBF/','',$text)) as $i=>$line) {
            $line=trim(explode('#',$line,2)[0]);
            if (!str_contains($line,':')) continue;
            [$key,$value]=array_map('trim',explode(':',$line,2));
            $key=strtolower($key);
            if ($key==='user-agent') {
                if ($rules) { $groups[]=[$agents,$rules];$agents=$rules=[]; }
                $agents[]=strtolower($value);
            } elseif ($agents && in_array($key,['allow','disallow'],true)) {
                $rules[]=[$key,$value,$i+1];
            }
        }
        $groups[]=[$agents,$rules];
        $specific=[];$any=[];
        foreach ($groups as [$agents,$rules]) {
            if (in_array(strtolower($agent),$agents,true)) array_push($specific,...$rules);
            elseif (in_array('*',$agents,true)) array_push($any,...$rules);
        }
        $result=['allowed'=>true,'line'=>0,'rule'=>'Sem regra correspondente','size'=>-1];
        $path=explode('#',$path,2)[0];
        foreach ($specific?:$any as [$key,$value,$line]) {
            if (!$value || strlen($value)>4096) continue;
            $end=str_ends_with($value,'$');
            $prefix=$end?substr($value,0,-1):$value;
            $size=strlen(str_replace('*','',$prefix));
            $expr='~(*LIMIT_MATCH=20000)^'.str_replace('\*','.*',preg_quote($prefix,'~')).($end?'$':'').'~D';
            if ($size<$result['size'] || preg_match($expr,$path)!==1 || ($size===$result['size'] && $key!=='allow')) continue;
            $result=['allowed'=>$key==='allow','line'=>$line,'rule'=>$value,'size'=>$size];
        }
        return $result;
    }
}
