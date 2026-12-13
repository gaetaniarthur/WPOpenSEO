<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;
use WP_HTML_Tag_Processor;

final class VideoCatalog
{
    public const OPTION = 'csgs_seo_video';
    public const META = '_csgs_seo_videos';
    public const INFO = '_csgs_seo_video_info';
    public const PAGE = 'csgs-seo-video';

    public static function options(): array
    {
        return (!Modules::enabled('video')?['enabled'=>false]:[]) + (array) get_option(self::OPTION,[]) + ['enabled'=>false,'detect'=>true,'map'=>true,'hide'=>false,
            'types'=>['post','page'],'fields'=>[],'youtube'=>false,'providers'=>false,'thumbnails'=>false];
    }

    public static function active(WP_Post $post): bool
    {
        $o = self::options();
        return $o['enabled'] && in_array($post->post_type,$o['types'],true) && $post->post_status==='publish' && $post->post_password==='';
    }

    /** Normalize alternate watch and embed URLs to one provider key. */
    public static function identify(string $url,bool $manual=false): array
    {
        $url = Settings::url(html_entity_decode(trim($url),ENT_QUOTES | ENT_HTML5,'UTF-8'));
        if (!$url) {
            return [];
        }
        $p = wp_parse_url($url);
        $host = strtolower($p['host']);
        $path = trim($p['path'] ?? '','/');
        parse_str($p['query'] ?? '',$query);
        $host = preg_replace('/^(?:www|m)\./','',$host);
        if (in_array($host,['youtube.com','youtu.be','youtube-nocookie.com','music.youtube.com'],true)) {
            $id = $host==='youtu.be' ? explode('/',$path)[0] : ($query['v'] ?? '');
            if (preg_match('~^(?:embed|v|live|shorts)/([\w-]{11})(?:/|$)~D',$path,$m)) {
                $id = $m[1];
            }
            if (!is_string($id) || !preg_match('/^[\w-]{11}$/D',$id)) {
                return [];
            }
            $domain = $host==='youtube-nocookie.com'?$host:'www.youtube.com';
            return ['key'=>'youtube:'.$id,'embedUrl'=>"https://$domain/embed/$id",'thumbnailUrl'=>"https://i.ytimg.com/vi/$id/hqdefault.jpg"];
        }
        if (in_array($host,['vimeo.com','player.vimeo.com'],true) && preg_match('~^(?:video/)?(\d+)(?:/([a-z0-9]+))?$~iD',$path,$m)) {
            $hash = $m[2] ?? $query['h'] ?? '';
            $extra = is_string($hash) && ctype_alnum($hash)?'?h='.$hash:'';
            return ['key'=>'vimeo:'.$m[1],'embedUrl'=>'https://player.vimeo.com/video/'.$m[1].$extra];
        }
        if (in_array($host,['dailymotion.com','dai.ly','geo.dailymotion.com'],true)) {
            $id = $host==='dai.ly'?$path:($query['video'] ?? '');
            if (preg_match('~^(?:embed/)?video/([a-z0-9]+)~i',$path,$m)) {
                $id = $m[1];
            }
            if (is_string($id) && ctype_alnum($id)) {
                return ['key'=>'dailymotion:'.$id,'embedUrl'=>'https://www.dailymotion.com/embed/video/'.$id];
            }
        }
        if (in_array($host,['ted.com','embed.ted.com'],true) && preg_match('~^talks/(?:lang/\w+/)?([\w-]+)$~D',$path,$m)) {
            return ['key'=>'ted:'.$m[1],'embedUrl'=>'https://embed.ted.com/talks/'.$m[1]];
        }
        if (in_array($host,['videopress.com','video.wordpress.com'],true) && preg_match('~^(?:v|embed)/([\w-]+)$~D',$path,$m)) {
            return ['key'=>'videopress:'.$m[1],'embedUrl'=>'https://videopress.com/embed/'.$m[1]];
        }
        if (in_array(strtolower(pathinfo($path,PATHINFO_EXTENSION)),[...wp_get_video_extensions(),'m4v','ogv','mov','m3u8'],true)) {
            return ['key'=>'file:'.hash('sha256',$url),'contentUrl'=>$url];
        }
        return $manual ? ['key'=>'player:'.hash('sha256',$url),'embedUrl'=>$url] : [];
    }

    public static function seconds(string $value): int
    {
        if (ctype_digit($value)) {
            return (int) $value;
        }
        if (!preg_match('/^P(?:(\d{1,4})D)?T(?:(\d{1,5})H)?(?:(\d{1,6})M)?(?:(\d{1,7})S)?$/D',$value,$v)) {
            return 0;
        }
        return (int) ($v[1] ?? 0)*86400+(int) ($v[2] ?? 0)*3600+(int) ($v[3] ?? 0)*60+(int) ($v[4] ?? 0);
    }

    public static function detect(WP_Post $post): array
    {
        $o = self::options();
        if (!$o['detect']) {
            return [];
        }
        $found = [];
        $add = static function ($url,$poster='',$title='') use (&$found,$post) {
            if (!is_string($url) || !$url || count($found)>=100) {
                return;
            }
            if (str_starts_with($url,'/')) {
                $url = LinkExtractor::absoluteUrl($url,(string) get_permalink($post));
            }
            $item = self::identify($url);
            if ($item) {
                $key = $item['key'];
                $extras = array_filter(['thumbnailUrl'=>Settings::url($poster),'name'=>is_string($title)?sanitize_text_field($title):'']);
                $found[$key] = $extras + ($found[$key] ?? []) + $item;
            }
        };
        $html = $post->post_content;
        foreach ($o['fields'] as $field) {
            if (is_protected_meta($field,'post')) {
                continue;
            }
            $value = get_post_meta($post->ID,$field,true);
            if (is_string($value)) {
                $html .= "\n".$value;
            }
        }
        $processor = new WP_HTML_Tag_Processor($html);
        $poster = $title = '';
        $inside = false;
        while ($processor->next_tag(['tag_closers'=>'visit'])) {
            $tag = $processor->get_tag();
            if ($tag==='VIDEO') {
                $inside = !$processor->is_tag_closer();
                $poster = $processor->get_attribute('poster') ?: '';
                if (is_string($poster) && str_starts_with($poster,'/')) {
                    $poster = LinkExtractor::absoluteUrl($poster,(string) get_permalink($post));
                }
                $title = $processor->get_attribute('title') ?: '';
            }
            if (!$processor->is_tag_closer() && (in_array($tag,['VIDEO','IFRAME','EMBED'],true) || ($inside && $tag==='SOURCE'))) {
                $url = $processor->get_attribute('src') ?: $processor->get_attribute('data-src');
                $add($url,$inside?$poster:'',$inside?$title:$processor->get_attribute('title'));
            }
        }
        // Standalone oEmbed URLs, Gutenberg embed wrappers and WordPress shortcodes.
        preg_match_all('~(?:^|\n|<p[^>]*>|\[embed[^\]]*\])\s*(https?://[^\s<\[\]"]+)\s*(?=$|\n|</(?:p|div)>|\[/embed\])~im',$html,$matches);
        foreach ($matches[1] as $url) {
            $add($url);
        }
        preg_match_all('~\[(?:video|youtube|embedyt)\b([^\]]*)\]([^\[<\s]*)~i',$html,$shorts,PREG_SET_ORDER);
        foreach ($shorts as $short) {
            $args = shortcode_parse_atts($short[1]);
            foreach (['src','mp4','webm','ogv','url'] as $field) {
                $add($args[$field] ?? '',$args['poster'] ?? '');
            }
            $add(ltrim(trim($short[1]),'= '));
            $add($short[2]);
        }
        $raw = get_post_meta($post->ID,'_elementor_data',true);
        if ($raw) {
            $walk = static function ($elements) use (&$walk,$add) {
                foreach ((array) $elements as $element) {
                    if (!is_array($element)) {
                        continue;
                    }
                    $s = $element['settings'] ?? [];
                    if (in_array($element['widgetType'] ?? '',['video','video-playlist'],true)) {
                        foreach (['youtube_url','vimeo_url','dailymotion_url','videopress_url','external_url','hosted_url'] as $k) {
                            $add(is_array($s[$k] ?? null)?($s[$k]['url'] ?? ''):($s[$k] ?? ''),$s['image_overlay']['url'] ?? '');
                        }
                    }
                    $walk($element['elements'] ?? []);
                }
            };
            $walk(is_string($raw)?json_decode($raw,true,64):$raw);
        }
        foreach ($found as &$item) {
            if (isset($item['contentUrl']) && wp_parse_url($item['contentUrl'],PHP_URL_HOST)===wp_parse_url(home_url(),PHP_URL_HOST)
                && ($id = attachment_url_to_postid($item['contentUrl']))) {
                $meta = wp_get_attachment_metadata($id);
                $item += array_filter(['name'=>get_the_title($id),'thumbnailUrl'=>get_the_post_thumbnail_url($id,'full'),
                    'duration'=>!empty($meta['length'])?'PT'.(int) $meta['length'].'S':'','width'=>$meta['width'] ?? 0,
                    'height'=>$meta['height'] ?? 0,'uploadDate'=>get_post_time(DATE_W3C,true,$id)]);
            }
        }
        unset($item);
        return $found;
    }

    public static function key(array $row): string
    {
        foreach (['embedUrl','contentUrl'] as $field) {
            $url = Settings::url($row[$field] ?? '');
            if ($url && ($match = self::identify($url,true))) {
                return $match['key'];
            }
        }
        return '';
    }

    /** Priority: post overrides, assigned models, API metadata, extracted fields, post fallbacks. */
    public static function records(WP_Post $post,array $models=[]): array
    {
        if (!self::active($post)) {
            return [];
        }
        $meta = (array) get_post_meta($post->ID,self::META,true);
        $api = (array) get_post_meta($post->ID,self::INFO,true);
        $detected = self::detect($post);
        $videos = [];
        foreach ([...($meta['items'] ?? []),...$models] as $row) {
            $key = self::key($row);
            if (!$key) {
                continue;
            }
            $videos[$key] = ($videos[$key] ?? []) + array_filter($row,static fn($v)=>$v!=='' && $v!==null);
        }
        foreach ($videos as $key=>$row) {
            if (!empty($row['embedUrl']) && !empty($row['contentUrl'])) {
                $fileKey = self::key(['contentUrl'=>$row['contentUrl']]);
                if ($fileKey!=='' && $fileKey!==$key) {
                    $videos[$key] += ($videos[$fileKey] ?? []) + ($detected[$fileKey] ?? []);
                    unset($videos[$fileKey],$detected[$fileKey]);
                }
            }
        }
        foreach ($detected as $key=>$item) {
            $videos[$key] ??= [];
        }
        if (!$videos) {
            return [];
        }
        $url = (string) get_permalink($post);
        $description = trim(wp_strip_all_tags(strip_shortcodes($post->post_excerpt ?: $post->post_content)));
        $description = trim(preg_replace('~https?://\S+~','',$description));
        $fallback = ['name'=>wp_strip_all_tags(get_the_title($post)),'description'=>wp_trim_words($description,55,'…'),
            'thumbnailUrl'=>get_the_post_thumbnail_url($post,'full') ?: '','uploadDate'=>get_post_time(DATE_W3C,true,$post)];
        foreach ($videos as $key=>&$row) {
            $row += ($api[$key] ?? []) + ($detected[$key] ?? []);
            $link = Settings::url($row['embedUrl'] ?? '') ?: Settings::url($row['contentUrl'] ?? '');
            $provider = self::identify($link,true);
            if (str_starts_with($key,'player:') && empty($row['embedUrl'])) {
                unset($provider['embedUrl']);
            }
            if (isset($provider['embedUrl']) && !str_starts_with($key,'player:')) {
                $row['embedUrl'] = $provider['embedUrl'];
                if (($row['contentUrl'] ?? '')===$link) {
                    unset($row['contentUrl']);
                }
            }
            $row += $provider + $fallback;
            $row += ['@type'=>'VideoObject','@id'=>$url.'#video-'.substr(hash('sha256',$key),0,16),'mainEntityOfPage'=>['@id'=>$url.'#webpage']];
            if (!empty($meta['exclude'])) {
                $row['hidden'] = true;
            }
            unset($row['key']);
        }
        unset($row);
        return $videos;
    }

    public static function graph(WP_Post $post,array $nodes): array
    {
        if (!self::active($post)) {
            return $nodes;
        }
        $models = [];
        $other = [];
        foreach ($nodes as $node) {
            if (LegacySchema::hasType($node,'VideoObject') && self::key($node)) {
                $models[] = $node;
            } else {
                $other[] = $node;
            }
        }
        foreach (self::records($post,$models) as $item) {
            unset($item['hidden'],$item['rating'],$item['tags'],$item['uploader'],$item['metadata']);
            $other[] = array_filter($item,static fn($v)=>$v!=='' && $v!==null);
        }
        return $other;
    }

    public static function xmlFields(array $item,string $loc): array
    {
        $thumbnail = $item['thumbnailUrl'] ?? '';
        if (is_array($thumbnail)) {
            $thumbnail = $thumbnail['url'] ?? $thumbnail[0] ?? '';
        }
        $clean = static fn($v)=>is_string($v)?trim(wp_strip_all_tags(html_entity_decode($v,ENT_QUOTES | ENT_HTML5,'UTF-8'))):'';
        $video = ['thumbnail_loc'=>Settings::url($thumbnail),'title'=>$clean($item['name'] ?? ''),
            'description'=>mb_substr($clean($item['description'] ?? ''),0,2048)];
        foreach (['embedUrl'=>'player_loc','contentUrl'=>'content_loc'] as $field=>$tag) {
            $url = Settings::url($item[$field] ?? '');
            if ($url && untrailingslashit($url)!==untrailingslashit($loc)) {
                $video[$tag] = $url;
            }
        }
        if (!empty($item['hidden']) || !$video['thumbnail_loc'] || !$video['title'] || !$video['description']
            || empty($video['player_loc']) && empty($video['content_loc'])) {
            return [];
        }
        $duration = self::seconds($clean($item['duration'] ?? ''));
        if ($duration>=1 && $duration<=28800) {
            $video['duration'] = $duration;
        }
        $date = $clean($item['uploadDate'] ?? '');
        if ($date && strtotime($date)!==false) {
            $video['publication_date'] = gmdate(DATE_W3C,strtotime($date));
        }
        if (isset($item['isFamilyFriendly'])) {
            $video['family_friendly'] = in_array($item['isFamilyFriendly'],[true,'yes','true',1,'1'],true)?'yes':'no';
        }
        $rating = $item['rating'] ?? $item['metadata']['rating'] ?? null;
        if (is_numeric($rating) && $rating>=0 && $rating<=5) {
            $video['rating'] = (float) $rating;
        }
        if ($uploader = $clean($item['uploader'] ?? '')) {
            $video['uploader'] = $uploader;
        }
        $tags = $item['tags'] ?? $item['metadata']['tags'] ?? $item['keywords'] ?? [];
        $video['tag'] = array_slice(array_unique(array_filter(array_map($clean,is_array($tags)?$tags:explode(',',(string) $tags)))),0,32);
        return $video;
    }

    public static function render(array $videos): void
    {
        foreach ($videos as $video) {
            echo '<video:video>';
            foreach ($video as $tag=>$value) {
                foreach ((array) $value as $text) {
                    printf('<video:%1$s>%2$s</video:%1$s>',$tag,esc_xml((string) $text));
                }
            }
            echo '</video:video>';
        }
    }
}
