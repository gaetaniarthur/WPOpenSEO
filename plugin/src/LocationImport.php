<?php

declare(strict_types=1);

namespace Csgs\Seo;

/** Keep legacy post IDs as aliases. Only an explicit mapping can publish a unit. */
final class LocationImport
{
    public static function plan(int $after,array $pages): array
    {
        global $wpdb;
        $ref=['option',LocalLocations::OPTION];
        $before=LocalState::read($ref);
        $registry=$before[0]??['units'=>[],'modified'=>''];
        $items=$issues=[];
        $ids=$wpdb->get_col($wpdb->prepare("SELECT ID FROM %i WHERE post_type='rank_math_locations' AND post_status='publish' AND post_password='' AND ID>%d ORDER BY ID LIMIT 100",$wpdb->posts,$after));
        $settings=new Settings();
        $map=array_column($registry['units'],'legacy_id');
        foreach ($ids as $key) {
            $id=(int)$key;
            if (in_array($id,$map,true)) continue;
            if (count($registry['units'])>=100) { $issues[]='Cadastro com 100 unidades. Revise a capacidade.';break; }
            $post=get_post($id);
            if (!$post || !current_user_can('manage_options')) throw new \RuntimeException('Sem acesso ao cadastro.');
            $raw=$wpdb->get_var($wpdb->prepare("SELECT meta_value FROM %i WHERE post_id=%d AND meta_key LIKE %s ORDER BY meta_id LIMIT 1",
                $wpdb->postmeta,$id,$wpdb->esc_like('rank_math_schema_').'%'));
            try { $node=LegacySchema::decode((string)$raw); }
            catch (\InvalidArgumentException) { $issues[]="Unidade #$id sem dados de localização legíveis.";continue; }
            $address=$node['address']??$node['location']['address']??[];
            $geo=$node['geo']??$node['location']['geo']??[];
            $title=get_post_meta($id,'rank_math_title',true);
            $description=get_post_meta($id,'rank_math_description',true);
            $tokens=['%title%'=>$post->post_title,'%excerpt%'=>$post->post_excerpt,'%sitename%'=>get_bloginfo('name')];
            $tokens['%seo_title%']=is_string($title)&&$title!==''?strtr($title,$tokens):$post->post_title;
            $tokens['%seo_description%']=is_string($description)&&$description!==''?strtr($description,$tokens):$post->post_excerpt;
            $clean=static fn($v)=>is_scalar($v)?sanitize_text_field(mb_substr(strtr((string)$v,$tokens),0,500)):'';
            $pageId=(int)($pages[$id]??0);
            $page=$pageId?get_post($pageId):null;
            $enabled=false;
            if ($pageId) {
                if (!$page || $page->post_type!=='page' || $page->post_status!=='publish' || $page->post_password!==''
                    || !current_user_can('edit_post',$pageId) || !Sitemap::indexablePostUrl($page,$settings->postFields($page,$settings->get(),$settings->titles(),$settings->readingPages()))
                    || in_array($pageId,array_column($registry['units'],'page_id'),true)) {
                    throw new \RuntimeException("Página de destino da unidade #$id indisponível, não indexável ou já vinculada.");
                }
                $enabled=true;
            }
            $unit=['legacy_id'=>$id,'enabled'=>$enabled,'page_id'=>$pageId,
                'name'=>$clean($node['name']??'')?:$clean($post->post_title),
                'description'=>$clean($node['description']??$post->post_excerpt),
                'telephone'=>$clean($node['telephone']??''),'email'=>sanitize_email($clean($node['email']??'')),
                'has_map'=>Settings::url($node['hasMap']??''),'opening_hours'=>[],
                'latitude'=>Schema::coordinate($geo['latitude']??null,90),'longitude'=>Schema::coordinate($geo['longitude']??null,180),
                'modified'=>get_post_modified_time(DATE_W3C,true,$post)?:''];
            foreach (['street'=>'streetAddress','city'=>'addressLocality','region'=>'addressRegion','postal'=>'postalCode','country'=>'addressCountry'] as $k=>$prop) {
                $v=$address[$prop]??'';
                $unit[$k]=$clean(is_array($v)?($v['name']??''):$v);
            }
            if (!Schema::coordinates($unit)) $unit['latitude']=$unit['longitude']=null;
            if (!$unit['name'] || (!Schema::coordinates($unit) && !Schema::address($unit))) {
                $issues[]="Unidade #$id sem nome, endereço ou coordenadas válidas.";continue;
            }
            $periods=(array)($node['openingHours']??[]);
            $hours=$node['openingHoursSpecification']??[];
            if (isset($hours['dayOfWeek'])) $hours=[$hours];
            foreach ((array)$hours as $hour) {
                if (!is_array($hour)) continue;
                $days=array_map(static fn($d)=>substr(basename((string)$d),0,2),array_filter((array)($hour['dayOfWeek']??[]),'is_string'));
                $periods[]=implode(',',$days).' '.$clean($hour['opens']??'').'-'.$clean($hour['closes']??'');
            }
            foreach ($periods as $period) {
                if (is_string($period) && preg_match('/^(?:Mo|Tu|We|Th|Fr|Sa|Su)(?:[-,] ?(?:Mo|Tu|We|Th|Fr|Sa|Su))* (?:[01]\d|2[0-3]):[0-5]\d-(?:(?:[01]\d|2[0-3]):[0-5]\d|24:00)$/D',$period)) {
                    $unit['opening_hours'][]=$period;
                } else $issues[]="Revise os horários da unidade #$id.";
            }
            $hash=hash('sha256','seo-maxxing-location-'.$id);
            $uuid=substr($hash,0,8).'-'.substr($hash,8,4).'-4'.substr($hash,13,3).'-8'.substr($hash,17,3).'-'.substr($hash,20,12);
            if (isset($registry['units'][$uuid])) throw new \RuntimeException('Identificador de unidade em uso.');
            $registry['units'][$uuid]=$unit;
            if ($enabled) $registry['modified']=max($registry['modified']??'',$unit['modified']);
            $items[$id]=$enabled?"Página #$pageId":'Desativada até vincular uma página no cadastro';
        }
        return ['ops'=>$items?[[$ref,$before,[$registry]]]:[],'items'=>$items,'warnings'=>$issues,'next_after'=>count($ids)===100?(int)end($ids):null];
    }
}
