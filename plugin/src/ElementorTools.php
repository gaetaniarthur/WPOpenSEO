<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;

require_once __DIR__ . '/ImportedSchemaEditor.php';

/** Controls used only in the Elementor editor. */
trait ElementorTools
{
    private function editorRedirect(WP_Post $post): ?array
    {
        if (!current_user_can('seo_maxxing_redirects') || $post->post_status !== 'publish') {
            return null;
        }
        $path = $this->redirects->permalinkPath(get_permalink($post));
        if (!$path) {
            return null;
        }
        $found = [];
        foreach ($this->redirects->rules() as $id => $rule) {
            if (empty($rule['trashed']) && $rule['match'] === 'exact' && $rule['source'] === $path) {
                if ($found || !empty($rule['automatic']) || !empty($rule['extra_sources']) || !empty($rule['starts']) || !empty($rule['ends']) || !empty($rule['ignore_case'])) {
                    return null; // Multi-source and scheduled rules belong to the full editor.
                }
                $found = [(string) $id, $rule];
            }
        }
        return [$path, ...($found ?: ['', []])];
    }

    private function redirectControl(WP_Post $post): void
    {
        $state = $this->editorRedirect($post);
        if (!$state) {
            return;
        }
        $rule = $state[2];
        printf('<section data-redirect data-token="%s"><label><input type="checkbox" role="switch" %s> Redirecionar</label>',
            esc_attr($this->contentSnapshot($state)), checked(!empty($rule['active']), true, false));
        echo '<div><label>Tipo de redirecionamento<select>';
        foreach (Redirects::CODES as $code => $label) {
            printf('<option value="%d" %s>%s</option>', $code, selected($rule['code'] ?? 301, $code, false), esc_html($label));
        }
        printf('</select></label><label>URL de destino<input type="text" value="%s" placeholder="/destino/"></label></div>',
            esc_attr($rule['destination'] ?? ''));
        echo '<button type="button" hidden class="csgs-seo-editor-primary">Salvar redirecionamento</button><p role="status"></p></section>';
    }

    public function saveEditorRedirect(): void
    {
        [$post] = $this->contentForm();
        $state = $this->editorRedirect($post);
        if (!$state) {
            wp_send_json_error(['message' => 'Regra indisponível neste editor.'], 403);
        }
        if (!is_string($_POST['token'] ?? null) || !hash_equals($this->contentSnapshot($state), $_POST['token'])) {
            wp_send_json_error(['message' => 'A URL ou a regra mudou. Reabra o editor.'], 409);
        }
        [$path, $id, $rule] = $state;
        $active = ($_POST['active'] ?? '') === '1';
        if ($active || $id !== '') {
            $result = $this->redirects->update($id, [
                'source' => '/' . $path, 'match' => 'exact', 'active' => $active ? '1' : '',
                'code' => $active ? ($_POST['code'] ?? '') : $rule['code'],
                'destination' => $active ? wp_unslash($_POST['destination'] ?? '') : $rule['destination'],
                'preserve_query' => empty($rule['preserve_query']) ? '' : '1',
                'category' => $rule['category'] ?? '', 'priority' => $rule['priority'] ?? 0,
                'extra_categories' => $rule['extra_categories'] ?? [],
            ]);
            if (is_wp_error($result)) {
                wp_send_json_error(['message' => $result->get_error_message()], 400);
            }
        }
        wp_send_json_success(['token' => $this->contentSnapshot($this->editorRedirect($post) ?? [])]);
    }

    private function editorModels(WP_Post $post, array $data): void
    {
        if (!current_user_can('seo_maxxing_schema')) {
            return;
        }
        $fields = [];
        foreach (SchemaPresets::LABELS as $type => $label) {
            $fields[$type] = SchemaPresets::fields($type);
            unset($fields[$type]['unpublish']);
        }
        $models = [];
        foreach ($this->schema->matching($post, inheritedOnly: true) as $id => $model) {
            if ($id > 0 && current_user_can('edit_post', $id)) {
                $models[$id] = $this->editorModelValues($model, $id);
            }
        }
        $local = array_map([$this, 'editorModelValues'], $data['local_models'] ?? []);
        $default = $this->settings->post($post->ID)['schema_default']
            ?? $this->settings->get()['types'][$post->post_type]['schema_default'] ?? '';
        $config = ['types' => Schema::TYPES, 'fields' => $fields, 'inherited' => $models,
            'suggestService' => $default === 'Service', 'postTitle' => $post->post_title];
        printf('<div data-editor-models="%s"><input type="hidden" name="csgs_seo_page_schema[editor_models]" value="%s"></div>',
            esc_attr((string) wp_json_encode($config, JSON_HEX_AMP)), esc_attr((string) wp_json_encode([
                'local' => $local, 'removed' => $data['removed_models'] ?? [],
            ], JSON_HEX_AMP)));
    }

    private function editorModelValues(array $model, int $id = 0): array
    {
        $type = $model['type'];
        if ($type === 'legacy_graph' && empty($model['insertions'])) {
            return ImportedSchemaEditor::fields($model, $id);
        }
        $values = $model['preset'] ?? array_intersect_key($model, array_flip(['name', 'service_type', 'description', 'area']));
        if ($type === 'legacy_graph' || $type === 'custom_graph') {
            $values = ['json' => wp_json_encode($model['graph'] ?? $values['graph'] ?? [], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)];
            $type = 'custom_graph';
        }
        if (!empty($model['faq'])) {
            foreach (['faqUrls' => 'url', 'faqImages' => 'image'] as $field => $property) {
                $values[$field] = implode("\n", array_map(static fn ($row) => $row[$property] ?? '', $model['faq']));
            }
            $values['questions'] = implode("\n", array_column($model['faq'], 'question'));
            $values['answersJson'] = wp_json_encode(array_column($model['faq'], 'answer'), JSON_UNESCAPED_UNICODE);
        }
        if (!empty($model['extra'])) {
            $values['extra'] = wp_json_encode([$model['extra']], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        }
        $data = ['type' => $type, 'values' => array_map('strval', $values)];
        if ($type === 'custom_graph' && isset($model['editor_origin'])) {
            $data['origin'] = $model['editor_origin'];
        }
        return $data;
    }

    private function editorModel(array $input, int $postId): array
    {
        $type = $input['type'] ?? '';
        $values = $input['values'] ?? null;
        if (!is_string($type) || !isset(Schema::TYPES[$type]) || !is_array($values) || array_filter($values, static fn ($value) => !is_string($value))) {
            throw new \InvalidArgumentException('Dados de Schema inválidos.');
        }
        unset($values['unpublish']);
        $answers = explode("\n", (string) ($values['answers'] ?? ''));
        if (in_array($type, ['FAQPage', 'combined'], true) && !empty($values['answersJson'])) {
            $answers = json_decode($values['answersJson'], true, 3, JSON_THROW_ON_ERROR);
            if (!is_array($answers) || !array_is_list($answers) || count($answers) > 100
                || array_filter($answers, static fn ($v) => !is_string($v) || strlen($v) > 5000)) {
                throw new \InvalidArgumentException('Confira o conteúdo das respostas da FAQ.');
            }
        }
        $model = $this->schema->modelData([
            'type' => $type, 'enabled' => '1', 'scope' => 'selected', 'include' => $postId,
            'answers' => $answers,
            'preset' => [$type => $values], 'extra' => $values['extra'] ?? '',
        ] + array_intersect_key($values, array_flip(['name', 'service_type', 'area', 'description', 'questions', 'answers', 'faqUrls', 'faqImages'])));
        if (in_array($type, ['FAQPage', 'combined'], true) && (!$model['faq']
            || count($model['faq']) !== count(explode("\n", trim((string) $values['questions'])))
            || count($model['faq']) !== count($answers))) {
            throw new \InvalidArgumentException('Informe uma resposta para cada pergunta, uma por linha.');
        }
        // Store only a validated native preset. Never merge editor state into the public graph.
        if (isset($input['origin'])) {
            $origin = $input['origin'];
            if ($type !== 'custom_graph' || !is_array($origin) || isset($origin['origin'])
                || in_array($origin['type'] ?? '', ['custom_graph', 'FAQPage', 'combined'], true)) {
                throw new \InvalidArgumentException('Origem de conversão inválida.');
            }
            $model['editor_origin'] = $this->editorModelValues($this->editorModel($origin, $postId));
        }
        return $model;
    }

    private function editorChanges(mixed $raw, int $id): array
    {
        if (!current_user_can('seo_maxxing_schema') || !is_string($raw) || strlen($raw) > LegacySchema::MAX_BYTES) {
            throw new \InvalidArgumentException('Alteração de Schema indisponível.');
        }
        $input = json_decode(wp_unslash($raw), true, 12, JSON_THROW_ON_ERROR);
        if (!is_array($input['local'] ?? null) || !is_array($input['removed'] ?? null)
            || count($input['local']) > 50 || count($input['removed']) > 100) {
            throw new \InvalidArgumentException('Lista de modelos inválida.');
        }
        foreach ($input['removed'] as $idToHide) {
            if (!is_int($idToHide) || $idToHide < 1) {
                throw new \InvalidArgumentException('Modelo removido inválido.');
            }
        }
        $models = [];
        foreach ($input['local'] as $key => $model) {
            if (!is_int($key) || $key >= 0 || $key < -2147483647 || !is_array($model)) {
                throw new \InvalidArgumentException('Identificador de modelo inválido.');
            }
            $models[$key] = isset($model['imported'])
                ? ImportedSchemaEditor::local($this->schema, $model, $id, $this->pageSchema->settings($id)['local_models'][$key] ?? null)
                : $this->editorModel($model, $id);
        }
        return ['local_models' => $models, 'removed_models' => wp_parse_id_list($input['removed'])];
    }

    public function editorLibrary(): void
    {
        [$post] = $this->contentForm();
        if (!current_user_can('seo_maxxing_schema')) {
            wp_send_json_error(['message' => 'Sem permissão para modelos.'], 403);
        }
        $action = $_POST['operation'] ?? '';
        if ($action === 'list') {
            $items = [];
            foreach ($this->schema->assignableModels(true) as $id => $model) {
                if (current_user_can('edit_post', $id) && empty($model['insert']) && empty($model['insertions'])) {
                    $items[] = ['name' => get_the_title($id), 'data' => $this->editorModelValues($model, $id)];
                }
            }
            wp_send_json_success($items);
        }
        if ($action === 'shared') {
            try {
                $raw = $_POST['draft'] ?? null;
                if (!is_string($raw) || strlen($raw) > LegacySchema::MAX_BYTES) {
                    throw new \InvalidArgumentException('Confira o tamanho do modelo.');
                }
                $input = json_decode(wp_unslash($raw), true, 8, JSON_THROW_ON_ERROR);
                wp_send_json_success(ImportedSchemaEditor::shared($this->schema, is_array($input) ? $input : []));
            } catch (\InvalidArgumentException | \JsonException $error) {
                wp_send_json_error(['message' => $error->getMessage()], 400);
            }
        }
        if (in_array($action, ['url', 'html', 'json'], true)) {
            $input = is_string($_POST['source'] ?? null) ? wp_unslash($_POST['source']) : '';
            $reader = new SchemaUrlImport();
            $result = $action === 'url' ? $reader->preview($input)
                : $reader->pasted($input, $action === 'html', get_permalink($post) ?: home_url('/'));
            if (is_wp_error($result)) {
                wp_send_json_error(['message' => $result->get_error_message()], 400);
            }
            wp_send_json_success($result);
        }
        if ($action !== 'save') {
            wp_send_json_error(['message' => 'Ação inválida.'], 400);
        }
        $title = is_string($_POST['title'] ?? null) ? sanitize_text_field(wp_unslash($_POST['title'])) : '';
        if ($title === '') {
            wp_send_json_error(['message' => 'Informe o nome do modelo.'], 400);
        }
        try {
            $changes = $this->editorChanges($_POST['draft'] ?? null, $post->ID);
            if (count($changes['local_models']) !== 1) {
                throw new \InvalidArgumentException('Escolha um modelo.');
            }
            $model = reset($changes['local_models']);
            $model['include'] = []; // Reusable, never auto-assigned to the source page.
            if (isset($model['editor_import'])) {
                unset($model['editor_import'], $model['editor_record']);
                $model['source_kind'] = 'template';
                $model['source_owner'] = 0;
            }
            $id = wp_insert_post(['post_type' => Schema::MODEL, 'post_title' => wp_slash($title),
                'post_status' => 'draft'], true);
            if (is_wp_error($id)) {
                wp_send_json_error(['message' => 'Falha ao criar o modelo.'], 500);
            }
            $this->schema->storeModel($id, $model);
            if ($this->schema->model($id) !== $model || is_wp_error(wp_update_post(['ID' => $id, 'post_status' => 'publish'], true))) {
                wp_delete_post($id, true);
                wp_send_json_error(['message' => 'Não foi possível salvar o modelo.'], 500);
            }
            wp_send_json_success(['id' => $id, 'name' => $title]);
        } catch (\InvalidArgumentException | \JsonException $error) {
            wp_send_json_error(['message' => $error->getMessage()], 400);
        }
    }

    public function previewEditorModel(): void
    {
        [$post] = $this->contentForm();
        if (!current_user_can('seo_maxxing_schema')) {
            wp_send_json_error(['message' => 'Sem permissão para modelos.'], 403);
        }
        try {
            $changes = $this->editorChanges($_POST['draft'] ?? null, $post->ID);
            $key = (int) ($_POST['key'] ?? 0);
            $model = $changes['local_models'][$key] ?? null;
            if (!$model) {
                throw new \InvalidArgumentException('Selecione um modelo.');
            }
            if (($_POST['convert'] ?? '') === '1') {
                wp_send_json_success(['nodes' => $this->schema->editorGraph($key, $model, $post)]);
            }
            wp_send_json_success($this->schema->preview($key, $model, $post, $changes));
        } catch (\InvalidArgumentException | \JsonException $error) {
            wp_send_json_error(['message' => $error->getMessage()], 400);
        }
    }
}
