<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class LocalDirectory
{
    public static function register(LocalLocations $locations,SeoScore $score): void
    {
        add_action('init',static function () use ($locations,$score) {
            $aliases=['rank_math_contact_info'=>'address','rank_math_local'=>'address','wpseo_all_locations'=>'address',
                'wpseo_storelocator'=>'store-locator','wpseo_opening_hours'=>'opening-hours','wpseo_map'=>'map',
                'wpseo_address'=>'address','seo_maxxing_local'=>'address'];
            foreach ($aliases as $tag=>$type) {
                if (shortcode_exists($tag)) continue;
                add_shortcode($tag,static function ($attributes) use ($type,$locations) {
                    $attr=(array)$attributes;
                    $type=str_replace('_','-',sanitize_key($attr['type']??$type));
                    $selected=(string)($attr['locations']??$attr['location']??$attr['id']??$attr['unit']??'all');
                    if (preg_match('/^[0-9, ]+$/D',$selected)) $selected='legacy:'.implode(',',wp_parse_id_list($selected));
                    $params=['locationType'=>$type,'unit'=>$selected,'limit'=>absint($attr['limit']??0),'radius'=>absint($attr['search_radius']??10)];
                    foreach (['name'=>'company_name','address'=>'company_address','telephone'=>'telephone','email'=>'email',
                        'map'=>'map','hours'=>'opening_hours','website'=>'url','routes'=>'route_planner'] as $key=>$id) {
                        $v=$attr['show_'.$id]??null;
                        if ($v!==null) $params[$key]=filter_var($v,FILTER_VALIDATE_BOOLEAN);
                        elseif ($type==='map' || $type==='opening-hours') $params[$key]=in_array($key,$type==='map'?['map','routes']:['hours'],true);
                    }
                    return self::render($params,(int)get_the_ID(),$locations);
                });
            }
            foreach (['rank_math_seo_score','seo_maxxing_score'] as $tag) {
                if (!shortcode_exists($tag)) add_shortcode($tag,static function ($atts) use ($score) {
                    $post=get_post();
                    if (!$post || !is_post_publicly_viewable($post) || $post->post_password!=='') return '';
                    $current=get_post_meta($post->ID,SeoScore::CALCULATED,true);
                    $value=is_array($current) && $score->isCurrent($post,$current) ? ($current['score']??null)
                        : ((new Settings())->post($post->ID)['legacy_score']??null);
                    if (!is_numeric($value) || $value<0 || $value>100) return '';
                    return sprintf('<span class="seo-maxxing-score" aria-label="Nota de SEO %1$d de 100">%1$d/100</span>',(int)$value);
                });
            }
        },30);
    }

    public static function render(array $a,int $id,LocalLocations $locations): string
    {
        if (!Modules::enabled('schema')) return '';
        $entity=get_option(Schema::OPTION,[]);
        if (empty($entity['enabled']) || !in_array($entity['type']??'Organization',['Organization','LocalBusiness'],true)) return '';
        $selected=(string)($a['unit']??'');
        $locator=($a['locationType']??'')==='store-locator';
        if (LocalLocations::multiple($entity)) {
            $units=$locations->publicUnits();
            if (str_starts_with($selected,'legacy:')) {
                $ids=wp_parse_id_list(substr($selected,7));
                $units=array_filter($units,static fn($unit)=>in_array($unit['legacy_id']??0,$ids,true));
            } elseif ($selected==='') {
                if (!$locator) $units=array_filter($units,static fn($unit)=>$unit['page_id']===$id);
            } elseif ($selected!=='all') {
                $units=isset($units[$selected])?[$units[$selected]]:[];
            }
        } else {
            $units=$selected!=='' && $selected!=='all'?[]:[$entity+[
                'address'=>Schema::address($entity),'coordinates'=>Schema::coordinates($entity),'url'=>home_url('/')
            ]];
        }
        if (!$units) return '';
        $limit=min(100,max(1,(int)($a['limit']??0)?:100));
        if (!$locator) $units=array_slice($units,0,$limit,true);
        $out='';
        if ($locator) {
            $radius=min(500,max(1,(int)($a['radius']??10)));
            $out='<div class="sx-locator-tools" hidden><label>Local ou endereço <input type="search" data-sx-query></label> '.
                '<label>Raio em km <input type="number" min="1" max="500" data-sx-radius value="'.$radius.'"></label> '.
                '<button type="button" data-sx-geo>Usar minha localização</button> <button type="button" data-sx-clear>Limpar</button>'.
                '<p>O cálculo de distância é local. A rota e o mapa só abrem quando solicitados.</p><p role="status"></p></div>';
        }
        $out.='<div class="sx-unit-list">';
        foreach ($units as $unit) {
            $geo=$unit['coordinates']??[];
            $label=$unit['name']??'';
            $dest=$geo?implode(',',$geo):implode(', ',$unit['address']??[]);
            $out.='<div class="csgs-seo-location" data-lat="'.esc_attr((string)($geo['latitude']??'')).'" data-lng="'.esc_attr((string)($geo['longitude']??'')).'">';
            if ($a['name']??true) $out.='<h3>'.esc_html($label).'</h3>';
            $out.='<span class="sx-distance" aria-live="off"></span>';
            if (($a['address']??true) && !empty($unit['address'])) $out.='<address>'.esc_html(implode(', ',$unit['address'])).'</address>';
            foreach (['telephone'=>'tel:', 'email'=>'mailto:'] as $key=>$scheme) {
                if (($a[$key]??true) && !empty($unit[$key])) $out.='<p><a href="'.esc_url($scheme.$unit[$key]).'">'.esc_html($unit[$key]).'</a></p>';
            }
            if (($a['website']??false) && !empty($unit['url'])) $out.='<p><a href="'.esc_url($unit['url']).'">'.esc_html($unit['url']).'</a></p>';
            if (($a['hours']??true) && !empty($unit['opening_hours'])) $out.='<ul><li>'.implode('</li><li>',array_map('esc_html',(array)$unit['opening_hours'])).'</li></ul>';
            if ($a['map']??true) {
                $map=Settings::url($unit['has_map']??'') ?: ($dest?'https://www.google.com/maps/search/?api=1&query='.rawurlencode($dest):'');
                if ($map) $out.='<a href="'.esc_url($map).'" target="_blank" rel="noopener noreferrer">Abrir mapa</a> ';
                if ($geo) $out.='<button type="button" data-sx-map hidden aria-expanded="false">Exibir mapa do OpenStreetMap</button> ';
                if ($dest && ($a['routes']??true)) $out.='<a href="'.esc_url('https://www.google.com/maps/dir/?api=1&destination='.rawurlencode($dest)).'" target="_blank" rel="noopener noreferrer">Como chegar</a>';
            }
            $out.='</div>';
        }
        wp_enqueue_script('sx-local-directory',plugins_url('assets/local-directory.js',SEO_MAXXING_ENTRY),[],(string)filemtime(dirname(__DIR__).'/assets/local-directory.js'),true);
        return '<div class="sx-local-directory" data-limit="'.$limit.'">'.$out.'</div></div>';
    }
}
