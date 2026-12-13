<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class LinkEdit
{
    public const MODES = ['exact' => 'Exata', 'domain' => 'Domínio', 'partial' => 'Trecho', 'regex' => 'Expressão regular'];
    public array $examples = [];
    public int $count = 0;
    public string $base = '';
    private string $pattern = '';
    public int $seen = 0;
    private int $occurrence = 0;
    private string $anchor = '';
    private bool $follow = false;

    public static function fine(string $from,string $to,int $occurrence,string $anchor,bool $follow): self
    {
        if (!$occurrence || !$from || Settings::url($from)!==$from || ($to!=='' && Settings::url($to)!==$to)
            || str_contains($from,'#') || str_contains($to,'#') || mb_strlen($anchor)>500
            || preg_match('/[\x00-\x1F<>]/u',$anchor) || (!$follow && trim($anchor)==='')) {
            throw new \InvalidArgumentException('Confira a URL sem fragmento e a âncora de texto simples.');
        }
        $edit=new self('occurrence','exact',$from,$to,true);
        $edit->occurrence=$occurrence;
        $edit->anchor=trim($anchor);
        $edit->follow=$follow;
        return $edit;
    }

    private function selected(string $href): bool
    {
        return LinkExtractor::absoluteUrl($href,$this->base)===$this->from && ++$this->seen===$this->occurrence;
    }

    private function destination(string $href): string
    {
        if (!$this->to) return $href;
        return $this->to.(str_contains($href,'#')?'#'.explode('#',$href,2)[1]:'');
    }

    public function widget(object|array &$settings, string $key, object $control): void
    {
        if (!$this->selected($control->url)) return;
        $before=wp_json_encode($settings);
        if ($this->anchor!=='') {
            $label='';
            foreach (['text','title','button_text','link_text','item_text'] as $field) {
                $value=is_object($settings)?($settings->$field??null):($settings[$field]??null);
                if (is_string($value) && $value!=='' && $value===wp_strip_all_tags($value)) { $label=$field;break; }
            }
            if (!$label || !in_array($key,['link','button_link','title_link'],true))
                throw new \InvalidArgumentException('O controle não possui âncora textual simples. Use o editor do widget.');
            if (is_object($settings)) $settings->$label=$this->anchor;
            else $settings[$label]=$this->anchor;
        }
        $old=$control->url;
        $control->url=$this->destination($old);
        if ($this->follow && isset($control->nofollow)) $control->nofollow='';
        if ($before!==wp_json_encode($settings)) $this->record($old,$control->url,'Elementor · '.$this->anchor.($this->follow?' · retirar nofollow':''));
    }

    private function occurrence(\WP_HTML_Tag_Processor $html,array $link,string $context): void
    {
        $href=$link['href'];
        if (!$this->selected($href)) return;
        $new=$this->destination($href);
        $oldRel=$html->get_attribute('rel');
        $changed=false;
        if ($new!==$href) { $html->set_attribute('href',$new);$changed=true; }
        if ($this->follow && is_string($oldRel)) {
            $tokens=preg_split('/\s+/',trim($oldRel),-1,PREG_SPLIT_NO_EMPTY);
            $keep=array_filter($tokens,static fn($v)=>strcasecmp($v,'nofollow')!==0);
            if (count($keep)!==count($tokens)) {
                $keep?$html->set_attribute('rel',implode(' ',$keep)):$html->remove_attribute('rel');
                $changed=true;
            }
        }
        if ($this->anchor!=='' && $this->anchor!==$link['text']) {
            if (!$link['simple'] || !$html->next_token() || $html->get_token_type()!=='#text' || !$html->set_modifiable_text($this->anchor)) {
                throw new \InvalidArgumentException('A âncora contém imagem, marcação interna ou está vazia. Edite a âncora no conteúdo.');
            }
            $changed=true;
        }
        if ($changed) $this->record($href.' · '.$link['text'],$new.' · '.($this->anchor?:$link['text']).($this->follow?' · retirar nofollow':''),$context);
    }

    public function __construct(public readonly string $field, public readonly string $mode,
        private readonly string $from, private readonly string $to, private readonly bool $sensitive)
    {
        if ($field==='occurrence') return;
        if (!isset(self::MODES[$mode]) || !in_array($field, ['url', 'anchor'], true) || $from === '' || $to === ''
            || strlen($from) > 256 || strlen($to) > 1024 || $from === $to || preg_match('/[\x00-\x1f]/', $from . $to)) {
            throw new \InvalidArgumentException('Confira o tipo e os textos de pesquisa e substituição.');
        }
        if ($mode === 'domain' && ($field !== 'url' || !$this->host($from) || !$this->host($to))) {
            throw new \InvalidArgumentException('Use dois domínios válidos na troca de URL.');
        }
        if ($mode === 'regex') {
            $this->pattern = '~(*LIMIT_MATCH=25000)(*LIMIT_DEPTH=128)(?:' . $from . ')~u' . ($sensitive ? '' : 'i');
            if (str_contains($from, '~') || @preg_match($this->pattern, '') !== 0) {
                throw new \InvalidArgumentException('Use uma expressão válida sem delimitadores, que não capture texto vazio.');
            }
        }
    }

    private function host(string $value): string
    {
        $host = preg_replace('~^https?://~i', '', rtrim($value, '/'));
        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) && str_contains($host, '.') ? $host : '';
    }

    public function change(string $value): ?string
    {
        if ($value === '' || strlen($value) > 4096) {
            return null;
        }
        $new = $value;
        if ($this->mode === 'domain') {
            $host = (string) wp_parse_url($value, PHP_URL_HOST);
            if (strcasecmp($host, $this->host($this->from)) === 0) {
                $new = preg_replace('~^(https?://)' . preg_quote($host, '~') . '(?=[:/?]|$)~i', '$' . '{1}' . $this->host($this->to), $value);
            }
        } elseif ($this->mode === 'regex') {
            $new = @preg_replace($this->pattern, $this->to, $value);
        } elseif ($this->mode === 'exact') {
            $normalize = fn ($s) => $this->sensitive ? $s : mb_strtolower($s);
            if ($normalize($value) === $normalize($this->from)) {
                $new = $this->to;
            }
        } else {
            $new = preg_replace_callback('~' . preg_quote($this->from, '~') . '~u' . ($this->sensitive ? '' : 'i'), fn () => $this->to, $value);
            if ($new !== $value && $this->field === 'url' && preg_match('~^https?://~i', $this->to)) {
                $new = $this->to;
            }
        }
        if ($new === $value) {
            return null;
        }
        if (!is_string($new) || trim($new) === '' || strlen($new) > 2048
            || ($this->field === 'url' && (Settings::url($new) !== $new || preg_match('/[\s\\\\]/', $new)))) {
            throw new \InvalidArgumentException('Uma substituição gerou texto ou URL inválida. Revise a pesquisa.');
        }
        return $new;
    }

    public function record(string $old, string $new, string $context = ''): void
    {
        ++$this->count;
        if (count($this->examples) < 50) {
            $this->examples[] = [$context, $old, $new];
        }
    }

    public function __invoke(string $href, string $base = '', string $context = ''): ?string
    {
        if ($this->field !== 'url') {
            return null;
        }
        $url = LinkExtractor::absoluteUrl($href, $base ?: $this->base);
        $new = $this->change($url);
        if ($new === null) {
            return null;
        }
        $this->record($url, $new, $context);
        return $new . (str_contains($href, '#') ? '#' . explode('#', $href, 2)[1] : '');
    }

    public function html(string $html, string $base): string
    {
        $scan = new \WP_HTML_Tag_Processor($html);
        $links = [];
        $current = null;
        $previous = '';
        $last = null;
        while ($scan->next_token()) {
            if ($scan->get_tag() === 'A') {
                if ($scan->is_tag_closer()) {
                    $last = $current;
                    $current = null;
                } else {
                    $current = count($links);
                    $links[] = ['before' => $previous, 'text' => '', 'after' => '', 'simple' => true, 'href' => $scan->get_attribute('href')];
                    $last = null;
                }
            } elseif ($scan->get_token_type() === '#text') {
                $text = $scan->get_modifiable_text();
                if ($current !== null) {
                    $links[$current]['text'] .= $text;
                } else {
                    $previous = mb_substr($text, -90);
                    if ($last !== null) {
                        $links[$last]['after'] = mb_substr($text, 0, 90);
                        $last = null;
                    }
                }
            } elseif ($current !== null) {
                $links[$current]['simple'] = false;
            }
        }
        $processor = new \WP_HTML_Tag_Processor($html);
        foreach ($links as $link) {
            if (!$processor->next_tag('A') || !is_string($link['href']) || !LinkExtractor::absoluteUrl($link['href'], $base)) {
                continue;
            }
            $context = $link['before'] . '【' . mb_substr($link['text'], 0, 200) . '】' . $link['after'];
            if ($this->field==='occurrence') {
                $this->occurrence($processor,$link,$context);
            } elseif ($this->field === 'url') {
                $new = $this($link['href'], $base, $context);
                if ($new !== null) {
                    $processor->set_attribute('href', $new);
                }
            } elseif ($link['simple'] && ($new = $this->change($link['text'])) !== null && $processor->next_token()
                && $processor->get_token_type() === '#text' && $processor->set_modifiable_text($new)) {
                $this->record($link['text'], $new, $context);
            }
        }
        return $processor->get_updated_html();
    }
}
