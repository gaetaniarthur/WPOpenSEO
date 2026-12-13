<?php

declare(strict_types=1);

namespace Csgs\Seo;

use DOMDocument;
use DOMXPath;
use RuntimeException;

final class SeoAnalyzer
{
    public const GROUPS = ['basic'=>'Conteúdo','advanced'=>'Rastreamento e indexação','performance'=>'Desempenho',
        'security'=>'Publicação','wordpress'=>'WordPress','priority'=>'Prioridade'];
    public const STATES = ['fail'=>'Falha','warning'=>'Atenção','ok'=>'Aprovado','info'=>'Informativo'];
    public const LABELS = [
        'http'=>'Resposta HTTP','redirect'=>'Redirecionamentos','site_description'=>'Descrição do site',
        'blog_public'=>'Visibilidade nos buscadores','permalink_structure'=>'Links permanentes',
        'focus_keywords'=>'Palavras-chave de foco','post_titles'=>'Foco no título','search_console'=>'Search Console',
        'auto_update'=>'Atualizações automáticas','broken_links'=>'Links quebrados','common_keywords'=>'Termos frequentes',
        'description_length'=>'Meta description','h1_heading'=>'Título H1','h2_headings'=>'Subtítulos H2',
        'img_alt'=>'Textos alternativos','keywords_meta'=>'Termos nos metadados','links_ratio'=>'Links internos e externos',
        'title_length'=>'Título SEO','media_queries'=>'Adaptação a telas','homepage'=>'Página inicial','lang'=>'Idioma',
        'viewport'=>'Viewport móvel','serp_preview'=>'Prévia de busca','mobile_serp_preview'=>'Prévia móvel',
        'canonical'=>'URL canônica','noindex'=>'Diretiva de indexação','mobile_snapshot'=>'Captura móvel',
        'non_www'=>'Domínio preferencial','opengraph'=>'Open Graph','schema'=>'Dados estruturados',
        'sitemaps'=>'Sitemap XML','robots_txt'=>'Robots.txt','content_freshness'=>'Última alteração declarada',
        'page_size'=>'Tamanho do HTML','response_time'=>'Tempo de resposta','image_header'=>'Expiração do cache de imagens',
        'minify_css'=>'Minificação de CSS','page_objects'=>'Recursos referenciados','external_assets'=>'Recursos de terceiros','minify_js'=>'Minificação de JS',
        'active_theme'=>'Tema ativo','active_plugins'=>'Plugins ativos','directory_listing'=>'Listagem de diretórios',
        'ssl'=>'HTTPS','mobile_speed'=>'Velocidade móvel','mixed'=>'Recursos HTTP em página HTTPS',
        'dimensions'=>'Dimensões de imagens','hierarchy'=>'Hierarquia de títulos','twitter'=>'Cartão social',
    ];
    private const WEIGHTS = ['http'=>8,'homepage'=>8,'noindex'=>7,'canonical'=>5,'h1_heading'=>5,'h2_headings'=>2,'title_length'=>4,
        'description_length'=>4,'img_alt'=>4,'links_ratio'=>3,'ssl'=>7,'opengraph'=>2,'schema'=>3,'sitemaps'=>3,
        'robots_txt'=>3,'page_size'=>3,'response_time'=>3,'page_objects'=>2,'permalink_structure'=>7,
        'focus_keywords'=>3,'post_titles'=>4,'blog_public'=>7];
    private array $checks = [];

    private function check(string $id,string $group,string $status,string $detail,string $fix=''): void
    {
        $detail = mb_substr(sanitize_text_field($detail),0,350);
        $fix = in_array($status,['warning','fail'],true) ? $fix : '';
        $this->checks[$id] = compact('group','status','detail','fix')+['weight'=>self::WEIGHTS[$id]??1];
    }

    public function run(string $url,bool $own): array
    {
        [$page,$robots,$map] = (new AnalyzerSource())->collect($url,$own);
        return $this->evaluate($url,$own,$page,$robots,$map);
    }

    public function evaluate(string $url,bool $own,array $page,?array $robots=null,?array $map=null): array
    {
        $this->checks = [];
        $code = $page['status'];
        $ok = $code===200;
        $home = $own ? untrailingslashit($url ?: home_url('/'))===untrailingslashit(home_url('/'))
            : trim((string) wp_parse_url($page['url'],PHP_URL_PATH),'/')==='';
        $this->check($home?'homepage':'http','advanced',$ok?'ok':'fail',"HTTP $code",'Confira se a URL publicada responde com HTTP 200.');
        $this->check('redirect','advanced',$page['hops']?'warning':'ok',$page['hops'].' saltos','Use a URL final nos links internos.');
        $this->check('ssl','security',str_starts_with($page['url'],'https://')?'ok':'fail',
            strtoupper(wp_parse_url($page['url'],PHP_URL_SCHEME)),'Publique a versão HTTPS e atualize os links.');
        $this->check('response_time','performance',$page['ms']>1000?'warning':'ok',$page['ms'].' ms · uma requisição com redirecionamentos','Revise cache e tempo de geração do HTML.');
        if ($ok) {
            if (!preg_match('~^(text/html|application/xhtml\+xml)(?:;|$)~i',$page['type']) || trim($page['body'])==='') {
                throw new RuntimeException('A URL não retornou uma página HTML.');
            }
            $this->html($page);
            foreach ((new AnalyzerSignals())->examine($page,$own) as $key=>$signal) {
                $this->check($key,...$signal);
            }
        }
        $this->discovery($robots,$map);
        if ($own && $home) {
            $this->wordpress();
        }
        $total = $points = 0;
        foreach ($this->checks as $id=>$check) {
            if ($check['status']==='info') {
                continue;
            }
            $weight = self::WEIGHTS[$id] ?? 1;
            $total += $weight;
            $points += $check['status']==='ok' ? $weight : 0;
        }
        return ['kind'=>$own?'site':'competitor','date'=>time(),'url'=>$page['url'],'source'=>'SEO Maxxing','engine'=>'54.1',
            'score'=>$ok && $total ? (int) round(100*$points/$total) : 0,'checks'=>$this->checks];
    }

    private function html(array $page): void
    {
        $doc = new DOMDocument();
        if (!@$doc->loadHTML('<?xml encoding="utf-8" ?>'.$page['body'],LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) {
            throw new RuntimeException('Não foi possível interpretar o HTML.');
        }
        $xp = new DOMXPath($doc);
        $text = static fn($v)=>trim(preg_replace('/\s+/u',' ',$v) ?? '');
        $meta = [];
        foreach ($doc->getElementsByTagName('meta') as $node) {
            $key = strtolower(trim($node->getAttribute('name') ?: $node->getAttribute('property')));
            $meta[$key][] = trim($node->getAttribute('content'));
        }
        $title = $doc->getElementsByTagName('title');
        $desc = $meta['description'] ?? [];
        $heading = $doc->getElementsByTagName('h1');
        $h1 = $text($heading->item(0)?->textContent ?? '');
        $name = $text($title->item(0)?->textContent ?? '');
        $this->check('serp_preview','basic','info',mb_substr($name,0,60).' · '.mb_substr($desc[0] ?? '',0,160));
        $this->check('mobile_serp_preview','basic','info',mb_substr($name,0,50).' · '.mb_substr($desc[0] ?? '',0,120));
        $words = [];
        $length = 0;
        foreach ($xp->query('//body//text()[not(ancestor::script or ancestor::style or ancestor::noscript or ancestor::template)]') as $node) {
            $piece = mb_strtolower(mb_substr($node->nodeValue,0,30000));
            preg_match_all('/\p{L}{4,40}/u',$piece,$tokens);
            foreach ($tokens[0] as $word) {
                $words[$word] = ($words[$word] ?? 0)+1;
            }
            $length += strlen($piece);
            if ($length>=100000) {
                break;
            }
        }
        arsort($words);
        $top = array_slice(array_diff(array_keys($words),['para','como','mais','pela','pelo','você','comum','esse','essa','este','esta','seus','suas','sobre','from','with','this','that','your']),0,6);
        $this->check('common_keywords','basic','info',$top ? implode(', ',$top) : 'Sem termos suficientes');
        $hits = array_filter($top,static fn($word)=>mb_stripos($name.' '.($desc[0] ?? ''),$word)!==false);
        $this->check('keywords_meta','basic',!$top?'info':($hits?'ok':'warning'),
            count($hits).' dos termos frequentes no título ou descrição','Revise a relação dos metadados com o tema da página sem forçar repetições.');
        foreach (['title_length'=>[$title->length,$name,30,60],'description_length'=>[count($desc),$desc[0] ?? '',70,160]] as $id=>[$n,$value,$min,$max]) {
            $len = mb_strlen($value);
            $this->check($id,'basic',$n!==1 || !$len?'fail':($len<$min || $len>$max?'warning':'ok'),
                "Ocorrências · $n · Caracteres · $len · $value","Use uma ocorrência clara e exclusiva. Referência editorial de $min a $max caracteres.");
        }
        $this->check('h1_heading','basic',!$h1?'fail':($heading->length===1?'ok':'warning'),$heading->length.' H1 · '.$h1,'Defina um título principal claro.');
        $h2 = $doc->getElementsByTagName('h2')->length;
        $this->check('h2_headings','basic',$h2?'ok':'warning',"$h2 subtítulos H2",'Organize as seções principais com H2 quando aplicável.');
        $prev = $skips = 0;
        foreach ($xp->query('//h1|//h2|//h3|//h4|//h5|//h6') as $node) {
            $level = (int) substr($node->nodeName,1);
            $skips += (int) ($level>$prev+1);
            $prev = $level;
        }
        $this->check('hierarchy','basic',$skips?'warning':'ok',"$skips saltos de nível",'Evite avançar mais de um nível por vez.');
        $lang = $doc->documentElement->getAttribute('lang');
        $this->check('lang','basic',$lang?'ok':'warning',$lang ?: 'Ausente','Declare o idioma em html lang.');
        $viewport = $meta['viewport'][0] ?? '';
        $this->check('viewport','basic',stripos($viewport,'device-width')!==false?'ok':'warning',$viewport ?: 'Ausente','Declare width=device-width no viewport.');
        $missing = $sizes = $decorative = 0;
        $images = $doc->getElementsByTagName('img');
        $responsive = 0;
        foreach ($doc->getElementsByTagName('style') as $style) {
            $responsive += preg_match('/@media\b[^{}]*(?:width|orientation|aspect-ratio)/i',$style->textContent) ? 1 : 0;
        }
        $this->check('media_queries','basic',$responsive?'ok':'info',
            "$responsive blocos CSS internos com regras responsivas · folhas externas não avaliadas");
        foreach ($images as $img) {
            if (!$img->hasAttribute('alt')) {
                $missing++;
            } elseif (trim($img->getAttribute('alt'))==='') {
                $decorative++;
            }
            if (!$img->getAttribute('width') || !$img->getAttribute('height')) {
                $sizes++;
            }
        }
        $this->check('img_alt','basic',!$images->length?'info':($missing?'warning':'ok'),
            "$images->length imagens · $missing sem alt · $decorative com alt vazio",'Descreva imagens informativas e reserve alt vazio para as decorativas.');
        $this->check('dimensions','performance',!$images->length?'info':($sizes?'warning':'ok'),"$sizes sem largura ou altura",'Declare largura e altura ou reserve espaço no CSS.');
        $internal = $external = 0;
        $host = strtolower(wp_parse_url($page['url'],PHP_URL_HOST));
        foreach ($xp->query('//a[@href]') as $link) {
            $target = LinkExtractor::absoluteUrl($link->getAttribute('href'),$page['url']);
            if ($target!=='') {
                strtolower((string) wp_parse_url($target,PHP_URL_HOST))===$host ? $internal++ : $external++;
            }
        }
        $this->check('links_ratio','basic',$internal?'ok':'warning',"$internal internos · $external externos",'Inclua links contextuais para outras páginas do site.');
        $canon = [];
        foreach ($doc->getElementsByTagName('link') as $link) {
            if (preg_match('/\bcanonical\b/i',$link->getAttribute('rel'))) {
                $canon[] = trim($link->getAttribute('href'));
            }
        }
        $canonical = $canon[0] ?? '';
        $this->check('canonical','advanced',count($canon)!==1 || !Settings::url($canonical)?'fail':
            (untrailingslashit($canonical)===untrailingslashit($page['url'])?'ok':'warning'),
            'Ocorrências · '.count($canon).' · '.explode('?',$canonical)[0],'Use uma URL canônica absoluta e confira se o destino diferente é intencional.');
        $rules = implode(', ',[...($meta['robots'] ?? []),...($meta['googlebot'] ?? []),$page['robots'] ?? '']);
        $this->check('noindex','advanced',preg_match('/\b(noindex|none)\b/i',$rules)?'fail':'ok',trim($rules,', ') ?: 'Sem bloqueio explícito no HTML ou cabeçalho',
            'Revise robots, googlebot e X-Robots-Tag se a página deve ser indexada.');
        $absent = array_filter(['og:title','og:type','og:url','og:image','og:description'],static fn($key)=>empty($meta[$key][0]));
        $this->check('opengraph','advanced',$absent?'warning':'ok',$absent?'Ausentes · '.implode(', ',$absent):'Cinco propriedades presentes','Complete os metadados sociais.');
        $card = $meta['twitter:card'][0] ?? '';
        $this->check('twitter','advanced',$card?'ok':'warning',$card ?: 'Ausente','Defina o tipo de cartão social.');
        $this->check('content_freshness','advanced','info',$meta['article:modified_time'][0] ?? 'Sem article:modified_time');
        $bad = $valid = 0;
        foreach ($doc->getElementsByTagName('script') as $node) {
            if (strtolower(trim(explode(';',$node->getAttribute('type'))[0]))==='application/ld+json') {
                $json = json_decode($node->textContent,true,64);
                is_array($json) && self::typed($json) ? $valid++ : $bad++;
            }
        }
        $this->check('schema','advanced',$bad?'fail':($valid?'ok':'warning'),"$valid blocos JSON-LD com tipo · $bad inválidos ou sem tipo",
            'Confira a sintaxe JSON-LD e os tipos do grafo. A elegibilidade para resultados avançados exige validação adicional.');
        $urls = [];
        foreach ($xp->query('//img/@src|//script/@src|//iframe/@src|//link[@rel="stylesheet"]/@href|//video/@src|//source/@src') as $attr) {
            if (!str_starts_with($attr->nodeValue,'data:') && $attr->nodeValue!=='') {
                $urls[$attr->nodeValue] = true;
            }
        }
        $third=[];
        foreach (array_keys($urls) as $ref) {
            $parsed=wp_parse_url($ref,PHP_URL_HOST);
            if (!is_string($parsed) || $parsed==='' || strcasecmp($parsed,$host)===0) continue;
            $key=strtolower($parsed);
            $third[$key]=($third[$key]??0)+1;
        }
        arsort($third);
        $details=array_sum($third).' recursos externos · '.count($third).' domínios';
        foreach (array_slice($third,0,5,true) as $domain=>$count) $details.=' · '.$domain.' ('.$count.')';
        $this->check('external_assets','performance','info',$details,'Revise a necessidade de recursos externos no carregamento inicial.');
        $mixed = count(preg_grep('~^http://~i',array_keys($urls)));
        $this->check('mixed','security',!str_starts_with($page['url'],'https:')?'info':($mixed?'fail':'ok'),"$mixed recursos HTTP",'Carregue os recursos por HTTPS.');
        $this->check('page_objects','performance',count($urls)>50?'warning':'ok',count($urls).' URLs distintas no HTML','Revise recursos redundantes e adie os não essenciais.');
        $kb = round(strlen($page['body'])/1024,1);
        $this->check('page_size','performance',$kb>200?'warning':'ok',"$kb KiB de HTML descomprimido",'Reduza marcação e estilos embutidos repetidos.');
    }

    private static function typed(array $data): bool
    {
        $types = $data['@type'] ?? [];
        if ((is_string($types) && trim($types)!=='') || (is_array($types) && array_filter($types,static fn($v)=>is_string($v) && trim($v)!==''))) {
            return true;
        }
        foreach ((array) ($data['@graph'] ?? (array_is_list($data)?$data:[])) as $child) {
            if (is_array($child) && self::typed($child)) {
                return true;
            }
        }
        return false;
    }

    private function discovery(?array $robots,?array $map): void
    {
        $status = $robots['status'] ?? 0;
        $body = $robots['body'] ?? '';
        $wild = $rules = $blocked = false;
        foreach (preg_split('/\r\n?|\n/',$body) as $line) {
            $line = trim(explode('#',$line)[0]);
            if (preg_match('/^user-agent\s*:\s*(.+)$/i',$line,$m)) {
                $wild = (!$rules && $wild) || $m[1]==='*';
                $rules = false;
            } elseif (preg_match('/^(allow|disallow)\s*:\s*(.*)$/i',$line,$m)) {
                $rules = true;
                $blocked = $blocked || ($wild && strtolower($m[1])==='disallow' && $m[2]==='/');
            }
        }
        $read = $status===200 && preg_match('/^\s*(user-agent|sitemap)\s*:/im',$body);
        $this->check('robots_txt','advanced',!$status?'info':(!$read?'warning':($blocked?'fail':'ok')),
            !$status?'Sem leitura':"HTTP $status".($blocked?' · Disallow / para *':''),
            'Confira as regras gerais e exceções no robots.txt. A verificação identifica bloqueio global explícito.');
        $status = $map['status'] ?? 0;
        $xml = new DOMDocument();
        $ok = $status===200 && !empty($map['body']) && !str_contains($map['body'],'<!DOCTYPE')
            && @$xml->loadXML($map['body'],LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)
            && in_array($xml->documentElement->localName,['urlset','sitemapindex'],true) && $xml->getElementsByTagName('loc')->length;
        $this->check('sitemaps','advanced',!$status?'info':($ok?'ok':'fail'),
            !$status?'Sem leitura':"HTTP $status · ".$map['url'].' · '.$xml->getElementsByTagName('loc')->length.' endereços',
            'Publique um sitemap XML com URLs e declare o endereço no robots.txt.');
    }

    private function wordpress(): void
    {
        $tagline = trim((string) get_option('blogdescription'));
        $this->check('site_description','wordpress',!$tagline || in_array($tagline,['Just another WordPress site',__('Just another WordPress site')],true)?'warning':'ok',
            $tagline ?: 'Vazia','Escreva uma descrição específica em Configurações gerais.');
        $public = (bool) get_option('blog_public');
        $this->check('blog_public','wordpress',$public?'ok':'fail',$public?'Visibilidade habilitada':'Indexação desencorajada',
            'Confira Configurações → Leitura. Mantenha ambientes de teste fora do índice.');
        $structure = (string) get_option('permalink_structure');
        $this->check('permalink_structure','wordpress',str_contains($structure,'%postname%')?'ok':'fail',
            $structure ?: 'Formato simples','Avalie links com o nome do post. Planeje redirecionamentos antes de mudar URLs.');
        $console = new SearchConsole(new SearchConsoleClient());
        $this->check('search_console','wordpress',$console->property() && $console->client->connected()?'ok':'info',
            $console->property() && $console->client->connected()?'Propriedade conectada':'Sem propriedade conectada');
        $this->check('auto_update','wordpress','info',defined('AUTOMATIC_UPDATER_DISABLED') && AUTOMATIC_UPDATER_DISABLED
            ? 'Atualizador desativado por constante':'Sem bloqueio global pela constante AUTOMATIC_UPDATER_DISABLED');
        $posts = get_posts(['post_type'=>['post','page'],'post_status'=>'publish','has_password'=>false,
            'numberposts'=>100,'orderby'=>'ID','order'=>'DESC','update_post_term_cache'=>false]);
        $missing = $title = 0;
        $settings = new Settings();
        foreach ($posts as $post) {
            $focus = trim(explode(',',(string) ($settings->post($post->ID)['focus_keyword'] ?? ''))[0]);
            if ($focus==='') {
                $missing++;
            } elseif (mb_stripos($post->post_title,$focus)===false) {
                $title++;
            }
        }
        $n = count($posts);
        $this->check('focus_keywords','wordpress',!$n?'info':($missing?'warning':'ok'),"$missing sem foco em $n posts e páginas recentes",
            'Revise as palavras-chave principais em SEO por conteúdo.');
        $this->check('post_titles','wordpress',$n===$missing?'info':($title?'warning':'ok'),"$title títulos sem o foco entre ".($n-$missing).' conteúdos com foco',
            'Confira se o título comunica o assunto principal de forma natural.');
        $links = new LinkAudit(new LinkExtractor());
        $broken = count($links->rows('broken',0,0,1));
        $complete = $links->complete();
        $this->check('broken_links','wordpress',$broken?'fail':($complete?'ok':'info'),$broken?
            ($broken>LinkAudit::PER_PAGE?'Mais de '.LinkAudit::PER_PAGE:"$broken").' links quebrados no índice':
            ($complete?'Sem quebras no índice local':'Índice local pendente ou incompleto'),'Abra Auditoria de links para revisar os destinos.');
    }
}
