<?php

declare(strict_types=1);

namespace Csgs\Seo;

/** Network and object specific settings never cause remote image downloads. */
final class SocialOverlay
{
    public const FIELDS=['social_overlay','social_position','twitter_overlay','twitter_position'];
    private const POSITIONS=['top_left'=>'nw','top_center'=>'n','top_right'=>'ne','middle_left'=>'w','middle_center'=>'center',
        'middle_right'=>'e','bottom_left'=>'sw','bottom_center'=>'s','bottom_right'=>'se'];

    public static function slug(mixed $value): string
    {
        if (!is_string($value)) return '';
        $id=sanitize_title($value);
        return strlen($id)<=200?$id:'';
    }

    public static function library(mixed $rows): array
    {
        $out=[];
        if (is_string($rows)) {
            $rows=array_map(static function($line) {
                [$name,$url,$position]=array_pad(array_map('trim',explode('|',$line)),3,'');
                return ['name'=>$name,'image'=>$url,'position'=>$position];
            },preg_split('/\R/',substr($rows,0,65536))?:[]);
        }
        foreach (array_slice((array)$rows,0,50) as $item) {
            if (!is_array($item) || !is_string($item['name']??null)) continue;
            $name=mb_substr(str_replace('|','',sanitize_text_field($item['name'])),0,80);
            $slug=self::slug($name);
            $url=Settings::url($item['image']??'');
            if (!$name || !$slug || !$url || in_array($slug,['play','gif','off','logo'],true)) continue;
            $position=is_string($item['position']??null)?$item['position']:'center';
            $position=self::POSITIONS[$position]??$position;
            $out[$slug]=['image'=>$url,'name'=>$name,'position'=>$position && isset(SocialMetadata::POSITIONS[$position])?$position:'center'];
        }
        return $out;
    }

    public static function choices(array $sharing): array
    {
        $choices=['off'=>'Desativar','logo'=>'Marca do site','play'=>'Ícone de reprodução','gif'=>'Selo GIF'];
        foreach (($sharing['overlays']??[]) as $key=>$item) $choices[$key]=$item['name'];
        return $choices;
    }

    public static function options(array $sharing,array $fields,string $prefix): array
    {
        $custom=$fields[$prefix.'_overlay']??'';
        $id=$custom ?: ($sharing['default_overlay']??'');
        $pos=$fields[$prefix.'_position']??'';
        $out=$sharing;
        if ($id==='off' || $pos==='off') {
            $out['position']='';
            return $out;
        }
        if ($id==='play' || $id==='gif') {
            $out['badge']=$id;
            $out['position']='center';
        } elseif ($id!=='' && $id!=='logo') {
            $overlay=$sharing['overlays'][$id]??[];
            $out['logo']=$overlay['image']??'';
            $out['position']=$overlay['position']??'';
        } elseif ($id==='logo' && !$out['position']) $out['position']='center';
        if ($pos && isset(SocialMetadata::POSITIONS[$pos])) $out['position']=$pos;
        return $out;
    }

    public static function legacy(array $old): array
    {
        $fields=[];
        foreach (['facebook'=>'social','twitter'=>'twitter'] as $network=>$prefix) {
            if ($network==='twitter' && ($old['rank_math_twitter_use_facebook']??'')==='on') continue;
            $key='rank_math_'.$network.'_enable_image_overlay';
            if (!array_key_exists($key,$old)) continue;
            $active=in_array($old[$key],['on',true,'1',1],true);
            $fields[$prefix.'_overlay']=$active?(self::slug($old['rank_math_'.$network.'_image_overlay']??'')?:'play'):'off';
        }
        return $fields;
    }

    /** Render small original badges in memory. The uploaded image is left untouched. */
    public static function png(string $name): string
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) return '';
        $resource=imagecreatetruecolor(120,120);
        if (!$resource) return '';
        imagesavealpha($resource,true);
        imagealphablending($resource,false);
        imagefill($resource,0,0,imagecolorallocatealpha($resource,0,0,0,127));
        $ink=imagecolorallocatealpha($resource,22,26,30,18);
        $white=imagecolorallocate($resource,255,255,255);
        imagefilledellipse($resource,60,60,116,116,$ink);
        if ($name==='play') imagefilledpolygon($resource,[46,31,46,89,91,60],$white);
        else {
            foreach ([[23,41,44,46],[23,46,28,78],[23,74,44,79],[39,59,44,79],[34,58,44,63],
                [52,41,59,79],[68,41,74,79],[74,41,96,46],[74,57,92,62]] as [$x,$y,$x2,$y2])
                imagefilledrectangle($resource,$x,$y,$x2,$y2,$white);
        }
        $stream=fopen('php://temp','w+b');
        if (!$stream) return '';
        try {
            if (!imagepng($resource,$stream)) return '';
            rewind($stream);
            return (string)stream_get_contents($stream);
        } finally {fclose($stream);}
    }
}
