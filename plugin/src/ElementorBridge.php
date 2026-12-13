<?php

declare(strict_types=1);

namespace Csgs\Seo;

/** Compatibility with stored Elementor widget names and values, including before the first re-save. */
final class ElementorBridge
{
    public static function register(): void
    {
        add_action('elementor/widgets/register',static function($manager) {
            if (!class_exists('\Elementor\Widget_Base') || $manager->get_widget_types('breadcrumbs')) return;
            $manager->register(new class extends \Elementor\Widget_Base {
                public function get_name(): string { return 'breadcrumbs'; }
                public function get_title(): string { return 'Breadcrumbs · SEO Maxxing'; }
                public function get_icon(): string { return 'eicon-navigation-horizontal'; }
                public function get_categories(): array { return ['general']; }
                public function get_keywords(): array { return ['breadcrumbs','trilha','navegação','seo']; }
                protected function register_controls(): void
                {
                    $this->start_controls_section('section_breadcrumbs_content',['label'=>'Trilha de navegação']);
                    $this->add_responsive_control('align',[
                        'type'=>'choose','label'=>'Alinhamento',
                        'options'=>['left'=>['title'=>'Esquerda','icon'=>'eicon-text-align-left'],
                            'center'=>['title'=>'Centro','icon'=>'eicon-text-align-center'],
                            'right'=>['title'=>'Direita','icon'=>'eicon-text-align-right']],
                        'selectors'=>['{{WRAPPER}}'=>'text-align: {{VALUE}};'],
                    ]);
                    $this->add_control('html_tag',['type'=>'select','label'=>'Elemento HTML','default'=>'',
                        'options'=>[''=>'Padrão','p'=>'p','div'=>'div','span'=>'span','nav'=>'nav']]);
                    $this->end_controls_section();
                    $this->start_controls_section('sx_trail_style',['label'=>'Trilha de navegação','tab'=>'style']);
                    $this->add_group_control(\Elementor\Group_Control_Typography::get_type(),['name'=>'typography','selector'=>'{{WRAPPER}}']);
                    foreach (['text_color'=>['Texto',''],'link_color'=>['Links',' a'],'link_hover_color'=>['Links ao passar o mouse',' a:hover']] as $key=>[$label,$css]) {
                        $this->add_control($key,['type'=>'color','label'=>$label,'selectors'=>['{{WRAPPER}}'.$css=>'color: {{VALUE}};']]);
                    }
                    $this->end_controls_section();
                }
                protected function render(): void
                {
                    $tag=$this->get_settings_for_display('html_tag');
                    $tag=in_array($tag,['div','span','p','nav'],true)?$tag:'p';
                    if (!shortcode_exists('rank_math_breadcrumb')) return;
                    $html=do_shortcode('[rank_math_breadcrumb]');
                    if (str_starts_with($html,'<nav ') && str_contains($html,'class="rank-math-breadcrumb"><p>')) {
                        $inner=$tag==='nav'?'span':$tag;
                        $html=str_replace(['><p>','</p></nav>'],['><'.$inner.'>','</'.$inner.'></nav>'],$html);
                    }
                    echo wp_kses_post($html);
                }
            });
        },20);
        foreach (['accordion/section_title','nested-accordion/section_items'] as $path) {
            add_action('elementor/element/'.$path.'/before_section_end',static function($widget) {
                $widget->add_control('rank_math_add_faq_schema',[
                    'label'=>'Adicionar FAQ ao Schema · SEO Maxxing','type'=>'switcher','return_value'=>'yes','default'=>'',
                    'description'=>'A marcação nativa do Elementor tem prioridade quando ativada.',
                ]);
            },99);
        }
    }

    public static function questions(\WP_Post $post): array
    {
        if ($post->post_password || get_post_meta($post->ID,'_elementor_edit_mode',true)!=='builder') return [];
        $raw=get_post_meta($post->ID,'_elementor_data',true);
        if (!is_string($raw)||strlen($raw)>8*MB_IN_BYTES||!str_contains($raw,'rank_math_add_faq_schema')) return [];
        $nodes=json_decode($raw,true,60);
        if (!is_array($nodes)) return [];
        $budget=5000;
        $pairs=[];
        self::walk($nodes,$pairs,$budget);
        return array_values($pairs);
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value)) return '';
        return trim(preg_replace('/\s+/u',' ',html_entity_decode(wp_strip_all_tags(strip_shortcodes($value)),ENT_QUOTES|ENT_HTML5,'UTF-8'))??'');
    }

    private static function nested(array $node,int &$budget): string
    {
        if (--$budget<0) return '';
        $parts=[];
        $s=$node['settings']??[];
        if (is_array($s)) {
            foreach (['editor','title','text','description','html','content'] as $key) {
                if ($text=self::text($s[$key]??null)) $parts[]=$text;
            }
        }
        foreach ((array)($node['elements']??[]) as $child) {
            if (is_array($child) && $budget>0) $parts[]=self::nested($child,$budget);
        }
        return trim(implode(' ',array_filter($parts,'strlen')));
    }

    private static function walk(array $nodes,array &$pairs,int &$budget): void
    {
        foreach ($nodes as $w) {
            if (--$budget<0 || count($pairs)>=100) return;
            if (!is_array($w)) continue;
            $s=$w['settings']??[];
            $kids=is_array($w['elements']??null)?$w['elements']:[];
            if (in_array($w['widgetType']??'',['accordion','nested-accordion'],true)
                && ($s['rank_math_add_faq_schema']??'')==='yes' && ($s['faq_schema']??'')!=='yes') {
                $nested=$w['widgetType']==='nested-accordion';
                foreach ((array)($s[$nested?'items':'tabs']??[]) as $n=>$tab) {
                    if (--$budget<0 || count($pairs)>=100) return;
                    if (!is_array($tab)) continue;
                    $question=self::text($tab[$nested?'item_title':'tab_title']??$tab['title']??null);
                    $answer=$nested && is_array($kids[$n]??null)?self::nested($kids[$n],$budget):self::text($tab['tab_content']??null);
                    if ($question!=='' && $answer!=='') $pairs[hash('sha256',$question."\0".$answer)]=compact('question','answer');
                }
            }
            if ($kids) self::walk($kids,$pairs,$budget);
        }
    }
}
