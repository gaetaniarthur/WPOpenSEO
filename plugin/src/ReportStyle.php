<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class ReportStyle
{
    /** Supported email selectors are inlined, never emitted as a stylesheet in wp-admin. */
    public static function parse(string $css): array
    {
        $css=trim($css);
        if ($css==='') return [];
        if (strlen($css)>8192 || preg_match('/[<>()@\\\\"\'\x00]/',$css)) throw new \RuntimeException('Use apenas regras CSS locais, sem URLs, funções ou marcação.');
        $styles=[];
        while ($css!=='') {
            if (!preg_match('/^(\.report|h1|h2|h3|p|th|td|table|\.footer)\s*\{([^{}]+)\}/i',$css,$group))
                throw new \RuntimeException('Use os seletores de e-mail indicados e uma regra por grupo.');
            $selector=strtolower($group[1]);$css=trim(substr($css,strlen($group[0])));
            foreach (explode(';',$group[2]) as $decl) {
                if (trim($decl)==='') continue;
                [$key,$value]=array_map('trim',array_pad(explode(':',$decl,2),2,''));
                $ok=match ($key) {
                    'background-color','color','border-color'=>preg_match('/^#(?:[\da-f]{3}|[\da-f]{6})$/iD',$value),
                    'padding','margin','font-size','border-radius'=>preg_match('/^(?:0|\d{1,2}px)(?: (?:0|\d{1,2}px)){0,3}$/D',$value),
                    'font-weight'=>in_array($value,['normal','bold','400','500','600','700'],true),
                    'text-align'=>in_array($value,['left','center','right'],true),
                    'font-family'=>in_array($value,['Arial','Helvetica','Georgia','Verdana','Tahoma','sans-serif','serif'],true),
                    'line-height'=>preg_match('/^[1-3](?:\.\d)?$/D',$value),
                    default=>false,
                };
                if (!$ok) throw new \RuntimeException('Propriedade ou valor de CSS não permitido no relatório.');
                $styles[$selector][$key]=$value;
            }
        }
        return $styles;
    }

    public static function apply(string $html,array $config): string
    {
        $styles=self::parse((string)($config['css']??''));
        $styles['.report']['max-width']=max(480,min(960,(int)($config['width']??700))).'px';
        if (($config['layout']??'')==='compact') $styles['td']['padding']??='3px';
        $parser=new \WP_HTML_Tag_Processor($html);
        while ($parser->next_tag()) {
            $key=strtolower($parser->get_tag());
            $props=$styles[$key]??[];
            if ($parser->has_class('sx-report')) $props=($styles['.report']??[])+$props;
            if ($parser->has_class('sx-report-footer')) $props=($styles['.footer']??[])+$props;
            if (!$props) continue;
            $style=trim((string)$parser->get_attribute('style'),'; ');
            foreach ($props as $prop=>$value) $style.=';'.$prop.':'.$value;
            $parser->set_attribute('style',trim($style,';'));
        }
        return $parser->get_updated_html();
    }
}
