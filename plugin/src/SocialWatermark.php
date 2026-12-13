<?php

declare(strict_types=1);

namespace Csgs\Seo;

/** Compose only published, local attachment files. Never fetch the URL supplied by the editor. */
final class SocialWatermark
{
    private static function attachment(string $url,string $folder): ?array
    {
        $id=attachment_url_to_postid($url);
        if (!$id || !wp_attachment_is_image($id) || get_post_status($id)!=='publish') return null;
        $parent=wp_get_post_parent_id($id);
        if ($parent && get_post_field('post_password',$parent)!=='') return null;
        $path=realpath((string)get_attached_file($id,true));
        if (!$path || !str_starts_with($path,$folder.DIRECTORY_SEPARATOR) || !is_file($path)
            || !is_readable($path) || filesize($path)>16*MB_IN_BYTES) return null;
        $size=wp_getimagesize($path);
        if (!$size || !$size[0] || !$size[1] || $size[0]*$size[1]>10000000 ||
            !in_array($size['mime'],['image/jpeg','image/png','image/webp'],true)) return null;
        return [$path,$size[0],$size[1],filemtime($path),filesize($path)];
    }

    public static function compose(string $url,array $options): string
    {
        $position=$options['position'];
        $badge=in_array($options['badge']??'',['play','gif'],true)?$options['badge']:'';
        if (!$url || !$position || (!$badge && !$options['logo']) || !isset(SocialMetadata::POSITIONS[$position])) return $url;
        $uploads=wp_get_upload_dir();
        $base=realpath((string)$uploads['basedir']);
        if (!$base || $uploads['error']) return $url;
        $source=self::attachment($url,$base);
        $mark=$badge?['badge-1-'.$badge,120,120]:self::attachment($options['logo'],$base);
        if (!$source || !$mark || $source[0]===$mark[0]) return $url;
        [$path,$w,$h]=$source;
        [$logo,$lw,$lh]=$mark;
        $scale=min($w*min(60,max(5,$options['size']))/(100*$lw),$h*0.7/$lh);
        $width=max(1,(int)floor($lw*$scale));
        $height=max(1,(int)floor($lh*$scale));
        $gap=(int)floor(min($w,$h)*.03);
        $x=match($position){'nw','w','sw'=>$gap,'ne','e','se'=>$w-$gap-$width,default=>intdiv($w-$width,2)};
        $y=match($position){'nw','n','ne'=>$gap,'sw','s','se'=>$h-$gap-$height,default=>intdiv($h-$height,2)};
        $key=hash('sha256',serialize([$source,$mark,$position,$width,$height]));
        $dir=$base.'/seo-maxxing-social';
        $name=$key.'.jpg';
        $target=$dir.'/'.$name;
        $public=trailingslashit($uploads['baseurl']).'seo-maxxing-social/'.$name;
        if (is_link($dir)|| !wp_mkdir_p($dir) || !is_writable($dir)) return $url;
        if (is_file($target) && filesize($target)) return $public;
        $tmp=$target.'.'.wp_generate_password(12,false).'.tmp';
        try {
            $blob=$badge?SocialOverlay::png($badge):'';
            if ($badge && !$blob) return $url;
            if (class_exists('\Imagick') && \Imagick::queryFormats('JPEG') && \Imagick::queryFormats('PNG')) {
                $bg=new \Imagick($path);
                $fg=new \Imagick();
                if ($badge) $fg->readImageBlob($blob); else $fg->readImage($logo);
                $fg->resizeImage($width,$height,\Imagick::FILTER_LANCZOS,1);
                $bg->compositeImage($fg,\Imagick::COMPOSITE_OVER,$x,$y);
                $bg->setImageFormat('jpeg');
                $bg->setImageCompressionQuality(89);
                $bg->stripImage();
                if (!$bg->writeImage($tmp)) return $url;
            } elseif (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
                $bg=imagecreatefromstring(file_get_contents($path));
                $fg=imagecreatefromstring($badge?$blob:file_get_contents($logo));
                if (!$bg || !$fg) return $url;
                imagealphablending($bg,true);
                if (!imagecopyresampled($bg,$fg,$x,$y,0,0,$width,$height,$lw,$lh) || !imagejpeg($bg,$tmp,89)) return $url;
            } else return $url;
            return is_file($tmp) && filesize($tmp)>0 && rename($tmp,$target)?$public:$url;
        } catch (\Throwable) {
            return $url;
        } finally {
            if (is_file($tmp)) wp_delete_file($tmp);
        }
    }
}
