<?php

namespace Tablesome\Components\Table;

use Tablesome\Includes\Modules\Datatable\Datatable;

class Shortcode_Window
{
    /** Bind a read-only window to the published post that rendered the shortcode. */
    public function issue_token($source_id, $table_id, array $view)
    {
        $source = $this->published_source($source_id);
        if (!$source || !$this->published_table($table_id)) {
            return null;
        }

        $payload = base64_encode(wp_json_encode([
            'source' => (int) $source_id,
            'source_content' => hash('sha256', $source->post_content),
            'table' => (int) $table_id,
            'page_limit' => min(200, max(1, (int) ($view['page_limit'] ?? 25))),
            'exclude_column_ids' => $this->column_ids($view['exclude_column_ids'] ?? ''),
            'exclude_columns_from_search' => $this->column_ids($view['exclude_columns_from_search'] ?? ''),
        ] + (isset($view['sheet_schema']) ? ['sheet_schema' => $view['sheet_schema']] : [])));

        return $payload . '.' . $this->signature($payload);
    }

    public function read_token($token, $table_id)
    {
        if (!is_string($token) || strlen($token) > 4096 || substr_count($token, '.') !== 1) {
            return $this->unavailable();
        }

        [$payload, $signature] = explode('.', $token, 2);
        if (!hash_equals($this->signature($payload), $signature)) {
            return $this->unavailable();
        }

        $decoded = base64_decode($payload, true);
        $view = $decoded === false ? null : json_decode($decoded, true);
        if (!is_array($view) || $view['table'] !== (int) $table_id || !$this->published_table($table_id)) {
            return $this->unavailable();
        }

        $source = $this->published_source($view['source']);
        if (!$source || !hash_equals($view['source_content'], hash('sha256', $source->post_content))) {
            return $this->unavailable();
        }

        return [
            'table_id' => (int) $table_id,
            'pagination' => true,
            'page_limit' => $view['page_limit'],
            'exclude_column_ids' => $view['exclude_column_ids'],
            'exclude_columns_from_search' => $view['exclude_columns_from_search'],
        ] + (isset($view['sheet_schema']) ? ['sheet_schema' => $view['sheet_schema']] : []);
    }

    public function permissions($request)
    {
        $args = $this->read_token($request->get_query_params()['view'] ?? null, $request->get_url_params()['table_id']);
        return is_wp_error($args) ? $args : true;
    }

    public function get_page($request)
    {
        $args = $this->read_token($request->get_query_params()['view'] ?? null, $request->get_url_params()['table_id']);
        if (is_wp_error($args)) {
            return $args;
        }
        return $this->read_page($request, $args);
    }

    public function editor_permissions($request)
    {
        $id = (int) $request->get_url_params()['table_id'];
        return $this->can_edit_window($id) && wp_verify_nonce($request->get_header('X-WP-Nonce'), 'wp_rest')
            ? true : $this->unavailable();
    }

    public function get_editor_page($request)
    {
        $authorized = $this->editor_permissions($request);
        if (is_wp_error($authorized)) {
            return $authorized;
        }
        return $this->read_page($request, [
            'table_id' => (int) $request->get_url_params()['table_id'],
            'table_mode' => 'editor',
            'pagination' => true,
            'page_limit' => 10,
            'sheet_schema' => $request->get_param('sheet_schema'),
        ]);
    }

    private function read_page($request, array $args)
    {
        if (!Datatable::is_sheet_table($args['table_id'])) {
            return $this->read_published_page($request, $args);
        }

        return (new Datatable())->with_published_sheet($args['table_id'], function () use ($request, $args) {
            $data = get_tablesome_data($args['table_id']);
            if (($args['sheet_schema'] ?? null) !== Datatable::sheet_schema((array) ($data['columns'] ?? []))) {
                return Datatable::sheet_changed();
            }
            return $this->read_published_page($request, $args, $data['meta']['sheet_generation'] ?? '');
        });
    }

    private function read_published_page($request, array $args, $generation = null)
    {
        $model = (new Controller())->model; // Registers the same cell formatters as the shortcode.
        $collection = $this->prepare_view($model->get_collectionProps($args));
        if ($collection === null) {
            return $this->unavailable();
        }
        $columns = $model->get_columns($model->columns, $collection);
        $filters = $this->read_filters($columns, $request->get_param('filters'));
        if (is_wp_error($filters)) {
            return $filters;
        }
        $query = $this->view_query(
            $columns,
            $collection,
            $request->get_param('search'),
            $request->get_param('sort'),
            $request->get_param('order')
        );
        if ($filters !== []) {
            $query['view_filters'] = $filters;
            unset($query['rank_neighbors']);
        }
        $export_rows = $request->get_param('export_rows');
        if ($export_rows !== null) {
            if ($collection['mode'] !== 'editor' && empty($collection['display']['desktop-export'])
                && empty($collection['display']['mobile-export'])) {
                return $this->unavailable();
            }
            if (!is_scalar($export_rows) || !ctype_digit((string) $export_rows) || (int) $export_rows < 1) {
                return new \WP_Error('tablesome_invalid_export', __('Invalid export row limit.', 'tablesome'), ['status' => 400]);
            }
            $query['export_rows'] = min((int) TABLESOME_MAX_RECORDS_TO_READ, (int) $export_rows);
        }
        $page = $model->get_rows_window($collection, $request->get_param('page'), $query, $request->get_param('page_size'));
        if (is_wp_error($page)) {
            return $page;
        }

        $page['rows'] = self::compact_rows($page['rows']);
        if ($generation !== null) {
            $page['sheet_generation'] = $generation;
        }
        $response = rest_ensure_response($page);
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }

    public static function compact_rows(array $rows)
    {
        foreach ($rows as &$row) {
            foreach ($row['content'] as $id => &$cell) {
                if (isset($cell['column_id']) && $cell['column_id'] === (int) $id) {
                    unset($cell['column_id']);
                }
                if (isset($cell['column_format'], $cell['type']) && $cell['column_format'] === $cell['type']) {
                    unset($cell['column_format']);
                }
                if (isset($cell['html'], $cell['value']) && $cell['html'] === $cell['value']) {
                    unset($cell['html']);
                }
            }
            unset($cell);
        }
        unset($row);
        return $rows;
    }

    private function prepare_view(array $collection, ?array $workflow = null)
    {
        unset($collection['filter_table_action_meta']);
        $table_id = $collection['post_id'] ?? $collection['table_id'];
        if ($collection['mode'] === 'editor') {
            return $this->can_edit_window($table_id) ? $collection : null;
        }
        if ($collection['mode'] !== 'read-only' || empty($collection['pagination'])) {
            return null;
        }

        // An alternate post type is queried by its own model. A Sheets refresh
        // writes to the local table before the controller builds the initial view.
        $workflow = $workflow ?? Controller::get_workflow_load_actions($table_id);
        if ($workflow['other_cpt']) {
            return null;
        }
        if ($workflow['filter']) {
            $collection['filter_table_action_meta'] = $workflow['filter'];
        }
        return $collection;
    }

    public function get_initial_page(Model $model, array $collection, $source_id, ?array $workflow = null)
    {
        $collection = $this->prepare_view($collection, $workflow);
        if ($collection === null) {
            return null;
        }
        $display = $collection['display'];

        $columns = $model->get_columns($model->columns, $collection);
        $table_id = (int) ($collection['post_id'] ?? $collection['table_id']);
        $editor = $collection['mode'] === 'editor';
        $limit = $editor ? 10 : min(200, max(1, (int) $display['numOfRecordsPerPage']));
        $sheet_schema = Datatable::is_sheet_table($table_id) ? Datatable::sheet_schema($model->columns) : null;
        $token = $editor ? null : $this->issue_token($source_id, $table_id, [
            'page_limit' => $limit,
            'sheet_schema' => $sheet_schema,
        ] + $collection);
        if (!$editor && $token === null) {
            return null;
        }

        if (!$editor) {
            $collection['display']['numOfRecordsPerPage'] = (string) $limit;
        }
        $page = $model->get_rows_window($collection, 0, $this->view_query($columns, $collection));
        if (is_wp_error($page)) {
            // Keep the signed view available for a retry without loading legacy rows.
            $page = ['total' => null, 'rows' => []];
        }
        unset($collection['filter_table_action_meta']);

        $collection['shortcode_window'] = [
            'id' => wp_unique_id('tablesome-window-'),
            'url' => rest_url('tablesome/v1/tables/' . $table_id . ($editor ? '/editor-page' : '/records')),
            'view' => $token,
            'nonce' => is_user_logged_in() ? wp_create_nonce('wp_rest') : '',
            'total' => $page['total'],
            'pageSize' => $limit,
            'errorMessage' => __('Could not load this table page.', 'tablesome'),
            'saveErrorMessage' => __('Some edits still need to be saved. Retry to continue.', 'tablesome'),
            'schemaErrorMessage' => __('Save your column changes before changing the table view.', 'tablesome'),
            'rankErrorMessage' => __('Could not move this row between its neighbors.', 'tablesome'),
            'retryLabel' => __('Retry', 'tablesome'),
            'addRowLabel' => __('Add row', 'tablesome'),
        ];
        if ($editor) {
            $collection['shortcode_window']['tableTotal'] = $page['table_total'] ?? null;
        }
        if ($sheet_schema !== null) {
            $collection['shortcode_window']['sheetSchema'] = $sheet_schema;
            $collection['shortcode_window']['sheetGeneration'] = $model->table_meta['meta']['sheet_generation'] ?? '';
            $collection['shortcode_window']['reloadMessage'] = __('The Google Sheets table changed. Reload the page to see the latest data.', 'tablesome');
            $collection['shortcode_window']['reloadLabel'] = __('Reload page', 'tablesome');
        }
        if (($editor || !empty($collection['derived_permissions']['can_edit'])) && is_user_logged_in()) {
            $collection['shortcode_window']['saveUrl'] = rest_url('tablesome/v1/tables/' . $table_id . '/batch-update');
            $collection['shortcode_window']['serverTime'] = time();
        }
        $collection['shortcode_window']['rankNeighbors'] = $page['rank_neighbors'] ?? null;
        if (isset($page['calculations'])) {
            $collection['shortcode_window']['calculations'] = $page['calculations'];
        }

        return [
            'collection' => $collection,
            'items' => ['columns' => $columns, 'rows' => $page['rows']],
        ];
    }

    public function view_query(array $columns, array $collection, $search = '', $field = null, $order = null)
    {
        $formats = [];
        $editor = ($collection['mode'] ?? '') === 'editor';
        $calculation_ids = [];
        $calculations = ['sum', 'average', 'count', 'non_empty_count', 'empty_count', 'min', 'max'];
        foreach ($columns as $column) {
            $id = (int) $column['id'];
            $formats['column_' . $id] = $column['format'];
            if ($column['format'] === 'number' && ($editor || in_array($column['calculate'] ?? '', $calculations, true))) {
                $calculation_ids[] = $id;
            }
        }
        $sort = $collection['sort'] ?? [];
        if ($field === null && isset($sort['index'], $columns[$sort['index']]['id'])) {
            $field = 'column_' . (int) $columns[$sort['index']]['id'];
        }
        $field = $field ?? ($sort['field'] ?? 'created_at');
        $order = $order ?? ($sort['order'] ?? 'desc');
        if ($order === 'none') {
            $field = 'rank_order';
            $order = 'asc';
        }
        if (!isset($formats[$field]) && !in_array($field, ['rank_order', 'created_at', 'updated_at', 'id'], true)) {
            $field = 'created_at';
        }
        $format = $formats[$field] ?? '';
        $query = [
            'orderby' => [$field],
            'order' => $order === 'asc' ? 'asc' : 'desc',
            'numeric_orderby' => $format === 'number' ? [$field] : [],
            'date_orderby' => in_array($format, ['date', 'datetime'], true) ? [$field] : [],
            'link_orderby' => in_array($format, ['url', 'button'], true) ? [$field] : [],
            'calculation_ids' => $calculation_ids,
        ];
        if (!empty($collection['filter_table_action_meta'])) {
            $query['saved_filter'] = $collection['filter_table_action_meta'];
        }
        if (is_string($search) && $search !== '') {
            $excluded = explode(',', $collection['exclude_columns_from_search'] ?? '');
            $query['view_search'] = [
                'text' => $search,
                'columns' => array_values(array_filter(array_keys($formats), static function ($column) use ($excluded) {
                    return !in_array(substr($column, strlen('column_')), $excluded, true);
                })),
                'link_columns' => array_keys(array_intersect($formats, ['url', 'button'])),
            ];
        }
        if ($editor && $field === 'rank_order' && !isset($query['view_search'])) {
            $query['rank_neighbors'] = true;
        }
        return $query;
    }

    private function can_edit_window($table_id)
    {
        $access = new \Tablesome\Components\TablesomeDB\Access_Controller();
        return $access->can_manage_table($table_id) && current_user_can('edit_post', $table_id);
    }

    public function read_filters(array $columns, $encoded)
    {
        if ($encoded === null || $encoded === '') {
            return [];
        }

        $input = is_string($encoded) && strlen($encoded) <= 8192 ? json_decode($encoded, true) : null;
        if (!is_array($input) || array_values($input) !== $input || count($input) > 50) {
            return $this->invalid_filters();
        }

        $columns_by_id = array_column($columns, null, 'id');
        $rules = [];
        foreach ($input as $filter) {
            $id = $filter['column'] ?? null;
            $operator = $filter['operator'] ?? null;
            $value = $filter['value'] ?? '';
            if (!is_int($id) || !isset($columns_by_id[$id]['format']) || !is_string($operator)
                || (!is_string($value) && !is_int($value) && !is_float($value))) {
                return $this->invalid_filters();
            }
            $column = $columns_by_id[$id];
            $format = $column['format'] === 'datetime' ? 'date' : $column['format'];
            $rule = ['column' => 'column_' . $id, 'format' => $format, 'operator' => $operator, 'value' => (string) $value];
            if (in_array($operator, ['empty', 'not_empty'], true)) {
                $rules[] = $rule;
                continue;
            }
            if ($format === 'dropdown' && $rule['value'] === '' && in_array($operator, ['is', 'is_not'], true)) {
                continue;
            }

            if ($rule['format'] === 'date') {
                $context = $filter['context'] ?? '';
                if ($context === '') {
                    continue;
                }
                if (!in_array($context, [
                    'today', 'yesterday', 'tomorrow', 'last_seven_days', 'last_thirty_days',
                    'current_month', 'current_year', 'today_and_after', 'today_and_before',
                    'month', 'year', 'exact_date',
                ], true)) {
                    return $this->invalid_filters();
                }
                if (in_array($context, ['month', 'year', 'exact_date'], true)) {
                    if ($value === '') {
                        continue;
                    }
                    if ($context === 'month' && $value === 'zero') {
                        $value = 0;
                    }
                    if ($context === 'exact_date') {
                        if (!preg_match('/^(?:[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}|-?[0-9]{1,15})$/D', (string) $value)) {
                            return $this->invalid_filters();
                        }
                    } else {
                        if (!is_numeric($value)) {
                            return $this->invalid_filters();
                        }
                        $rule['value'] = (string) ($context === 'month' ? (int) $value + 1 : (int) $value);
                    }
                }
                $rule['context'] = $context;
            }

            if (in_array($rule['format'], ['number', 'date'], true)) {
                if (!in_array($operator, ['=', '!=', '<', '>', '<=', '>='], true)) {
                    return $this->invalid_filters();
                }
                if ($format === 'number') {
                    $numeric_value = trim((string) $value);
                    if (!is_numeric($numeric_value) || !is_finite((float) $numeric_value)) {
                        continue;
                    }
                }
            } elseif (!in_array($operator, ['is', 'is_not', 'contains', 'does_not_contain', 'starts_with', 'ends_with'], true)) {
                return $this->invalid_filters();
            }
            $default_caption = $column['link_default_text'] ?? '';
            if (in_array($format, ['url', 'button'], true) && is_string($default_caption) && trim($default_caption) !== '') {
                $rule['link_default_text'] = $default_caption;
            }
            $rules[] = $rule;
        }
        return $rules;
    }

    private function invalid_filters()
    {
        return new \WP_Error('tablesome_invalid_filters', __('These table filters are invalid.', 'tablesome'), ['status' => 400]);
    }

    private function signature($payload)
    {
        $user_id = get_current_user_id();
        $session = $user_id > 0 ? wp_get_session_token() : '';
        $context = implode(':', ['tablesome-shortcode-window', get_current_blog_id(), $user_id, $session]);
        return hash_hmac('sha256', $context . ':' . $payload, wp_salt('auth'));
    }

    private function published_source($source_id)
    {
        $post = $source_id > 0 ? get_post($source_id) : null;
        if (!$post || $post->post_status !== 'publish' || $post->post_password !== ''
            || !is_post_type_viewable($post->post_type) || !has_shortcode($post->post_content, 'tablesome')) {
            return null;
        }
        return $post;
    }

    private function published_table($table_id)
    {
        $post = $table_id > 0 ? get_post($table_id) : null;
        return $post && $post->post_type === TABLESOME_CPT && $post->post_status === 'publish' && $post->post_password === '';
    }

    private function column_ids($value)
    {
        return implode(',', array_filter(array_map('absint', explode(',', (string) $value))));
    }

    private function unavailable()
    {
        return new \WP_Error('tablesome_view_unavailable', __('This table view is unavailable.', 'tablesome'), ['status' => 403]);
    }
}
