<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

/** One anonymous HTML sample plus the origin's robots.txt and sitemap. */
final class AnalyzerSource
{
    private const LIMIT = 2097152;
    private float $deadline;

    public function collect(string $url,bool $own): array
    {
        $this->deadline = microtime(true)+12;
        $home = home_url('/');
        $url = trim($url);
        if ($own) {
            $url = $url ?: $home;
            if (!str_starts_with($url,$home) || !Settings::url($url) || strpbrk($url,"?#\\")!==false) {
                throw new RuntimeException('Informe uma página pública deste site, sem parâmetros.');
            }
        } elseif (!ExternalLinkChecks::eligible($url)) {
            throw new RuntimeException('Informe uma URL pública externa sem parâmetros, credenciais ou fragmento.');
        }
        $page = $this->fetch($url);
        $parts = wp_parse_url($page['url']);
        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port'])?':'.$parts['port']:'');
        $robots = $this->optional($origin.'/robots.txt');
        $map = $origin.($own ? '/sitemap_index.xml' : '/sitemap.xml');
        if (($robots['status'] ?? 0)===200 && preg_match('/^\s*Sitemap:\s*(\S+)/im',$robots['body'],$m)
            && str_starts_with($m[1],$origin.'/') && !strpbrk($m[1],'?#')) {
            $map = $m[1];
        }
        return [$page,$robots,$this->optional($map)];
    }

    private function optional(string $url): ?array
    {
        try {
            return $this->fetch($url);
        } catch (RuntimeException) {
            return null;
        }
    }

    private function fetch(string $url): array
    {
        $seen = [];
        $host = static fn($u)=>preg_replace('/^www\./','',strtolower((string) wp_parse_url($u,PHP_URL_HOST)));
        $start = microtime(true);
        for ($i=0;$i<=3;$i++) {
            $timeout = min(4500,(int) (($this->deadline-microtime(true))*1000));
            if ($timeout<1 || isset($seen[$url])) {
                throw new RuntimeException('Tempo esgotado ou redirecionamento circular.');
            }
            $seen[$url] = true;
            $result = wp_get_environment_type()==='local' ? apply_filters('csgs_seo_analyzer_local_response',null,$url,$timeout) : null;
            $result ??= $this->request($url,$timeout);
            if (!is_array($result) || strlen($result['body'])>self::LIMIT) {
                throw new RuntimeException('Resposta indisponível ou maior que 2 MiB.');
            }
            if (!in_array($result['status'],[301,302,303,307,308],true)) {
                return ['url'=>$url,'hops'=>$i,'ms'=>(int) round(1000*(microtime(true)-$start))]+$result;
            }
            $next = $result['redirect'] ?? '';
            if (!PublicHttp::address($next) || $host($url)!==$host($next) || str_contains($next,'?')
                || (str_starts_with($url,'https:') && !str_starts_with($next,'https:'))) {
                throw new RuntimeException('Redirecionamento fora da origem permitida. Use a URL pública final.');
            }
            $url = $next;
        }
        throw new RuntimeException('Mais de três redirecionamentos.');
    }

    private function request(string $url,int $timeout): array
    {
        $handle = PublicHttp::connect($url,$timeout);
        if (is_wp_error($handle)) {
            throw new RuntimeException($handle->get_error_message());
        }
        $body = $robots = '';
        $large = false;
        $ok = curl_setopt_array($handle,[
            CURLOPT_USERAGENT=>'SEO Maxxing Analyzer',
            CURLOPT_ENCODING=>'',
            CURLOPT_HEADERFUNCTION=>static function ($h,$line) use (&$robots) {
                if (stripos($line,'X-Robots-Tag:')===0) {
                    $robots .= ' '.trim(substr($line,13));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION=>static function ($h,$data) use (&$body,&$large) {
                if (strlen($body)+strlen($data)>self::LIMIT) {
                    $large = true;
                    return 0;
                }
                $body .= $data;
                return strlen($data);
            },
        ]);
        if (!$ok || curl_exec($handle)===false) {
            throw new RuntimeException($large?'Resposta maior que 2 MiB.':'Falha ao consultar a página pública.');
        }
        return ['status'=>(int) curl_getinfo($handle,CURLINFO_RESPONSE_CODE),'body'=>$body,'robots'=>$robots,
            'type'=>(string) curl_getinfo($handle,CURLINFO_CONTENT_TYPE),'redirect'=>(string) curl_getinfo($handle,CURLINFO_REDIRECT_URL)];
    }
}
