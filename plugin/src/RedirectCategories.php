<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class RedirectCategories
{
    public const ACTION = 'csgs_seo_redirect_categories';
    private const OPTION = 'csgs_seo_redirect_groups';
    private const SEP = ' / ';

    public function __construct(private readonly Redirects $redirects)
    {
    }

    public static function labels(array $rule): array
    {
        return array_values(array_unique(array_filter([$rule['category'] ?? '', ...($rule['extra_categories'] ?? [])], 'strlen')));
    }

    public static function matches(array $rule, string $filter): bool
    {
        foreach (self::labels($rule) as $name) {
            if ($name === $filter || str_starts_with($name, $filter . self::SEP)) {
                return true;
            }
        }
        return $filter === '';
    }

    public static function catalog(array $rules): array
    {
        $names = (array) get_option(self::OPTION, []);
        foreach ($rules as $rule) {
            foreach (self::labels($rule) as $label) {
                $names[] = $label;
            }
        }
        foreach (array_unique($names) as $name) {
            while (($pos = strrpos($name, self::SEP)) !== false) {
                $name = substr($name, 0, $pos);
                $names[] = $name;
            }
        }
        $names = array_values(array_unique($names));
        natcasesort($names);
        return array_values($names);
    }

    public static function editor(array $catalog, array $rule): void
    {
        if (!$catalog) {
            return;
        }
        echo '<tr><th>Categorias adicionais</th><td><details><summary>Selecionar categorias</summary>';
        foreach ($catalog as $label) {
            printf('<label><input type="checkbox" name="redirect[extra_categories][]" value="%s"%s> %s</label><br>',
                esc_attr($label), checked(in_array($label, $rule['extra_categories'] ?? [], true), true, false), esc_html($label));
        }
        echo '</details></td></tr>';
    }

    public static function panel(array $catalog, array $rules): void
    {
        if (isset($_GET['groups_saved'])) {
            echo '<p role="status">Categorias atualizadas.</p>';
        }
        echo '<details><summary>Gerenciar categorias</summary>';
        self::form($rules);
        echo '<p><label>Categoria atual <select name="group"><option value="">Nova categoria</option>';
        self::options($catalog);
        echo '</select></label> <label>Novo nome ou caminho <input name="name" maxlength="128"></label></p>'
            . '<p class="description">Use Pai / Filha para criar uma hierarquia. Renomear move também as subcategorias. '
            . 'Excluir remove as associações de toda a categoria e suas filhas. As regras são preservadas.</p>'
            . '<button class="button" name="operation" value="save">Criar ou renomear</button> '
            . '<button class="button" name="operation" value="delete">Excluir categoria e filhas</button></form></details>';
    }

    public static function bulk(array $catalog, array $rules): void
    {
        self::form($rules, 'redirect-bulk-groups');
        echo '<p><label>Nas regras marcadas <select name="operation"><option value="add">Adicionar categoria</option>'
            . '<option value="remove">Remover categoria</option><option value="set">Substituir categorias</option></select></label> '
            . '<label>Categoria <select name="group" required><option value="">Escolha</option>';
        self::options($catalog);
        echo '</select></label> <button class="button">Aplicar em lote</button></p></form>';
    }

    private static function options(array $catalog): void
    {
        foreach ($catalog as $label) {
            printf('<option value="%s">%s</option>', esc_attr($label), esc_html($label));
        }
    }

    private static function form(array $rules, string $id = 'redirect-edit-groups'): void
    {
        printf('<form id="%s" method="post" action="%s"><input type="hidden" name="action" value="%s">',
            $id, esc_url(admin_url('admin-post.php')), self::ACTION);
        wp_nonce_field(self::ACTION . hash('sha256', serialize([$rules, self::catalog($rules)])), '_wpnonce', false);
    }

    public function save(): void
    {
        if (!current_user_can('seo_maxxing_redirects') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('Sem permissão.', '', ['response' => 403]);
        }
        $stored = get_option(Redirects::OPTION, null);
        $rules = $stored ?? [];
        $catalog = self::catalog($rules);
        check_admin_referer(self::ACTION . hash('sha256', serialize([$rules, $catalog])));
        $input = static fn ($key) => is_string($_POST[$key] ?? null) ? sanitize_text_field(wp_unslash($_POST[$key])) : '';
        $op = $input('operation');
        $group = $input('group');
        $name = $input('name');
        $ids = array_filter((array) ($_POST['rules'] ?? []), 'is_string');
        $bulk = in_array($op, ['add', 'remove', 'set'], true);
        if (($group !== '' && !in_array($group, $catalog, true)) || ($group === '' && $op !== 'save')
            || ($bulk && (!$ids || array_diff($ids, array_keys($rules))))
            || (!$bulk && !in_array($op, ['save', 'delete'], true))
            || ($op === 'save' && ($name === '' || strlen($name) > 128 || in_array($name, $catalog, true)
                || ($group !== '' && str_starts_with($name, $group . self::SEP))))) {
            wp_die('Confira a categoria, o nome e a seleção de regras.', '', ['response' => 400, 'back_link' => true]);
        }
        $rename = static function (string $label) use ($group, $name, $op): string {
            if ($group === '' || ($group !== $label && !str_starts_with($label, $group . self::SEP))) {
                return $label;
            }
            $updated = $op === 'delete' ? '' : $name . substr($label, strlen($group));
            if (strlen($updated) > 128) {
                wp_die('O caminho da subcategoria excede 128 bytes.', '', ['response' => 400]);
            }
            return $updated;
        };
        if (!$bulk) {
            $catalog = array_values(array_filter(array_map($rename, $catalog), 'strlen'));
            if ($op === 'save') {
                $catalog[] = $name;
            }
        }
        foreach ($rules as $id => &$rule) {
            if ($bulk ? !in_array((string) $id, $ids, true) : ($group === '' || !self::matches($rule, $group))) {
                continue;
            }
            $labels = self::labels($rule);
            $labels = match ($op) {
                'add' => [...$labels, $group],
                'set' => [$group],
                'remove' => array_diff($labels, [$group]),
                default => array_map($rename, $labels),
            };
            $labels = array_unique(array_filter($labels, 'strlen'));
            if (count($labels) > 51) {
                wp_die('Limite de 51 categorias por regra.', '', ['response' => 400]);
            }
            $rule['category'] = array_shift($labels) ?? '';
            unset($rule['extra_categories']);
            if ($labels) {
                $rule['extra_categories'] = array_values($labels);
            }
        }
        unset($rule);
        if ($rules !== ($stored ?? []) && !$this->redirects->store($stored, $rules)) {
            wp_die('A lista mudou. Recarregue as regras.', '', ['response' => 409]);
        }
        update_option(self::OPTION, array_values(array_unique($catalog)), false);
        wp_safe_redirect(add_query_arg(['page' => Admin::REDIRECTS, 'groups_saved' => 1], admin_url('admin.php')), 303);
        exit;
    }
}
