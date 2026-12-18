<?php

namespace totum\moduls\MCP;

use totum\common\errorException;
use totum\common\Totum;

/**
 * Settings of the structure without reading the database (creator view, read-only):
 * - search_settings — a search through the settings: scope tables — the columns of the rows of tables (rights edit_roles / read_roles…, type, actual,
 *   pagination, cycles_access_type, order_field…), scope fields — the settings of data_src of tables_fields with their states like get_field_settings
 *   (on — works, off — switched off, hidden — its parent is off);
 * - role_usage — where a role is used: role settings of tables and fields, branches of the tree, users, codes with $#nr / userInRoles;
 * - get_field_settings with ids / fields — the settings of several fields in one table.
 */
class MCPSettingsSearch
{
    public const SCOPES = ['tables', 'fields'];
    public const OPS = ['=', '!=', 'contains', 'not_contains', 'like', 'on', 'off', 'empty', 'not_empty'];
    public const FIELD_CATEGORIES = ['param', 'filter', 'column', 'footer'];
    public const DEFAULT_LIMIT = 100;
    public const MAX_LIMIT = 1000;
    public const FIELDS_DEFAULT_LIMIT = 100;
    public const FIELDS_MAX_LIMIT = 500;
    protected const NO_VALUE_OPS = ['on', 'off', 'empty', 'not_empty'];
    protected const CATEGORY_ORDER = ['param' => 0, 'filter' => 1, 'column' => 2, 'footer' => 3];
    protected const LIST_ITEMS = 8;
    protected const VALUE_LENGTH = 100;
    protected const CELL_LENGTH = 1500;
    protected const ROLE_SECTION_LIMIT = 300;
    protected const ROLE_CODE_LINES = 3;

    /** @var array name => field of the table tables: its columns (not buttons) */
    protected array $columns = [];
    /** @var array id => {id, name, title, type, category, …} the values of the columns of the row of tables */
    protected array $tables = [];
    /** @var array name of a calcs table => its default version */
    protected array $defaultVersions = [];
    /** @var array key => title of the categories of the filter */
    protected array $categoryTitles = [];
    /* fields of not default versions of calcs tables left out by the last fieldRows */
    protected int $otherVersions = 0;

    public function __construct(protected Totum $Totum, protected MCPFieldSettings $Settings)
    {
    }

    /* ======================== search_settings ======================== */

    public function search(array $args): string
    {
        $this->load();
        $fieldFilters = array_filter(['field_type', 'field_category', 'field'], fn($k) => !empty($args[$k]));
        $scopes = $this->listArg($args, 'scope') ?: ($fieldFilters ? ['fields'] : static::SCOPES);
        if ($unknown = array_diff($scopes, static::SCOPES)) {
            throw new errorException('scope: ' . implode(', ', $unknown) . ' — the scopes are tables (the rows of tables), fields (data_src of tables_fields)');
        }
        $settings = $this->listArg($args, 'setting');
        if (!$settings) {
            throw new errorException('setting is required: a name, a list of names or "*" (all), e.g. {"setting": "webRoles", "op": "contains", "value": "12"}');
        }
        $all = in_array('*', $settings, true);
        $hasValue = key_exists('value', $args) && $args['value'] !== null;
        $op = (string)($args['op'] ?? ($hasValue ? '=' : 'on'));
        if (!in_array($op, static::OPS, true)) {
            throw new errorException('op: ' . $op . ' — the ops are ' . implode(', ', static::OPS));
        }
        if (!in_array($op, static::NO_VALUE_OPS) && !$hasValue) {
            throw new errorException('op ' . $op . ' needs value');
        }
        if ($op === 'like' && !is_scalar($args['value'])) {
            throw new errorException('op like needs a text value (% — any text; without % — a part of the value)');
        }
        $show = $this->listArg($args, 'show');
        if (in_array('*', $show, true)) {
            throw new errorException('show: names of settings, not *');
        }
        $this->checkNames($all ? [] : $settings, $scopes, 'setting');
        $this->checkNames($show, $scopes, 'show');

        $q = $this->query([
            'scopes' => $scopes,
            'settings' => $all ? null : $settings,
            'op' => $op,
            'value' => $hasValue ? $args['value'] : null,
            'off' => !empty($args['off']),
            'show' => $show,
            'versions' => !empty($args['versions']),
        ] + $this->filters($args));
        [$rows, $skipped] = $this->collect($q);

        $limit = min(max((int)($args['limit'] ?? 0) ?: static::DEFAULT_LIMIT, 1), static::MAX_LIMIT);
        $offset = max((int)($args['offset'] ?? 0), 0);
        return $this->answer($q, $rows, $skipped, $offset, $limit);
    }

    /**
     * The defaults of a query of collect
     */
    protected function query(array $q): array
    {
        return $q + ['settings' => null, 'value' => null, 'off' => false, 'show' => [], 'versions' => false, 'tables' => [], 'categories' => [],
                'table_types' => [], 'field_types' => [], 'field_categories' => [], 'fields' => []];
    }

    /**
     * Filters of the tables (both scopes) and of the fields
     */
    protected function filters(array $args): array
    {
        $filters = ['tables' => $this->tableIds($args['table'] ?? null), 'categories' => [], 'table_types' => $this->listArg($args, 'table_type')];
        if ($categories = $this->listArg($args, 'category')) {
            $known = [];
            foreach ($this->Totum->getModel('table_categories')->getAll(['is_del' => false], 'id, title') as $row) {
                $known[(string)$row['id']] = (string)$row['title'];
            }
            foreach ($categories as $category) {
                $key = key_exists((string)$category, $known) ? (string)$category
                    : array_search(mb_strtolower((string)$category), array_map('mb_strtolower', $known), true);
                if ($key === false) {
                    throw new errorException('category: ' . $category . ' is not a category of tables: '
                        . implode(', ', array_map(fn($k, $t) => $k . ' ' . MCPMarkdown::plain($t), array_keys($known), $known)));
                }
                $filters['categories'][] = (string)$key;
                $this->categoryTitles[(string)$key] = MCPMarkdown::plain($known[$key]);
            }
        }
        if ($unknown = array_diff($filters['table_types'], array_keys(MCPFieldSettings::CATEGORIES_BY_TABLE_TYPE))) {
            throw new errorException('table_type: ' . implode(', ', $unknown) . ' — the types are ' . implode(', ', array_keys(MCPFieldSettings::CATEGORIES_BY_TABLE_TYPE)));
        }
        $filters['field_types'] = $this->listArg($args, 'field_type');
        if ($unknown = array_diff($filters['field_types'], array_keys($this->Settings->types()))) {
            throw new errorException('field_type: ' . implode(', ', $unknown) . ' — the types are ' . implode(', ', array_keys($this->Settings->types())));
        }
        $filters['field_categories'] = $this->listArg($args, 'field_category');
        if ($unknown = array_diff($filters['field_categories'], static::FIELD_CATEGORIES)) {
            throw new errorException('field_category: ' . implode(', ', $unknown) . ' — the categories are ' . implode(', ', static::FIELD_CATEGORIES));
        }
        $filters['fields'] = $this->listArg($args, 'field');
        return $filters;
    }

    /**
     * Rows that match: one per row of tables / tables_fields with all its matching settings
     * @return array [rows {scope, table, head, matches [[setting, state|null, value, kind]], show}, count of the matches in switched-off / hidden settings of fields not taken]
     */
    protected function collect(array $q): array
    {
        $rows = [];
        $skipped = 0;
        if (in_array('tables', $q['scopes'])) {
            foreach ($this->tables as $id => $table) {
                if (!$this->tableFits($table, $q)) {
                    continue;
                }
                $matches = [];
                foreach ($q['settings'] ?? array_keys($this->columns) as $name) {
                    if (!key_exists($name, $this->columns)) {
                        continue;
                    }
                    $val = $table[$name];
                    if ($this->matches($q, $val, !$this->isEmpty($val) && $val !== false)) {
                        $matches[] = [$name, null, $val, $this->columns[$name]['type']];
                    }
                }
                if ($matches) {
                    $rows[] = ['scope' => 'tables', 'table' => $table['name'], 'head' => $id . ' ' . $table['name'], 'matches' => $matches,
                        'show' => array_map(fn($name) => $name . ': ' . (key_exists($name, $this->columns) ? $this->valueText($table[$name]) : '—'), $q['show'])];
                }
            }
        }
        if (in_array('fields', $q['scopes'])) {
            foreach ($this->fieldRows($q['tables'], $q['versions']) as $field) {
                $table = $this->tables[(int)$field['table_id']];
                if (!$this->tableFits($table, $q) || !$this->fieldFits($field, $q)) {
                    continue;
                }
                $states = $this->fieldStates($field);
                $matches = [];
                foreach ($q['settings'] ?? array_keys($states) as $name) {
                    if (!($st = $states[$name] ?? null)) {
                        continue;
                    }
                    [$def, $state, $val] = $st;
                    $byValue = !in_array($q['op'], ['on', 'off']);
                    /* a setting that does not work and is not in data_src has only the default of the panel — not a value of the field */
                    if (($byValue && $state !== 'on' && !key_exists($name, $field['data_src']))
                        || !$this->matches($q, $val, $this->isEnabled($def, $state, $val))) {
                        continue;
                    }
                    if ($state !== 'on' && !$q['off'] && $byValue) {
                        $skipped++;
                        continue;
                    }
                    $matches[] = [$name, $state, $val, $def['type'] ?? ''];
                }
                if ($matches) {
                    $rows[] = ['scope' => 'fields', 'table' => $table['name'], 'head' => $this->fieldHead($field), 'matches' => $matches,
                        'show' => array_map(fn($name) => $name . ': ' . (($st = $states[$name] ?? null) ? $this->stateText(...$st) : '—'), $q['show'])];
                }
            }
        }
        return [$rows, $skipped];
    }

    protected function answer(array $q, array $rows, int $skipped, int $offset, int $limit): string
    {
        $total = count($rows);
        $byScope = array_count_values(array_column($rows, 'scope'));
        $out = '# Settings search · ' . ($q['settings'] ? implode(', ', $q['settings']) : '*') . ' ' . $q['op']
            . (in_array($q['op'], static::NO_VALUE_OPS) ? '' : ' ' . json_encode($q['value'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
            . ' · scope ' . implode(', ', $q['scopes']) . ' · ' . $total . ' row(s)'
            . ($total ? ': ' . implode(', ', array_map(fn($s, $c) => $s . ' ' . $c, array_keys($byScope), $byScope)) : '') . "\n";
        $filters = [];
        foreach (['tables' => 'table', 'categories' => 'category', 'table_types' => 'table_type', 'field_types' => 'field_type',
                     'field_categories' => 'field_category', 'fields' => 'field'] as $key => $title) {
            if ($q[$key]) {
                $filters[] = $title . ' ' . implode(', ', match ($key) {
                        'tables' => array_map(fn($id) => $this->tables[$id]['name'] ?? $id, $q[$key]),
                        'categories' => array_map(fn($k) => $k . ' ' . ($this->categoryTitles[$k] ?? ''), $q[$key]),
                        default => $q[$key],
                    });
            }
        }
        $out .= $filters ? 'filters: ' . implode(' · ', $filters) . "\n" : '';
        if ($skipped) {
            $out .= 'also ' . $skipped . ' match(es) in switched-off / hidden settings of fields (kept in data_src, do not work) — off: true shows them' . "\n";
        }
        if ($this->otherVersions && in_array('fields', $q['scopes'])) {
            $out .= 'not searched: ' . $this->otherVersions . ' field(s) of not default versions of calcs tables — versions: true searches them too' . "\n";
        }
        if (!$rows) {
            return $out . 'nothing is found: check the name of the setting (get_field_settings shows the settings of a field, get_table_schema of tables — the columns), '
                . 'op (contains — for lists, like — for texts), off: true for switched-off settings, the filters' . "\n";
        }
        $fieldRows = array_filter($rows, fn($r) => $r['scope'] === 'fields');
        if (count($fieldRows) > 20) {
            $byTable = array_count_values(array_column($fieldRows, 'table'));
            $out .= 'fields by table: ' . implode(', ', array_map(fn($n, $c) => $n . ' ' . $c, array_keys(array_slice($byTable, 0, 40)), array_slice($byTable, 0, 40)))
                . (count($byTable) > 40 ? ', … (' . count($byTable) . ' tables)' : '') . "\n";
        }
        $out .= 'lines: scope · id table[.field (category type)] · setting [state] · value' . ($q['show'] ? ' | shown settings' : '')
            . '; states of fields: on — works, off — switched off, hidden — its parent is off (does not work). '
            . 'Open: a table — get_row {"table":"tables","id":<id>}, a field — get_field_settings {"id":<id>} (several — {"ids":[…]})' . "\n\n";

        $page = array_slice($rows, $offset, $limit);
        foreach ($page as $row) {
            $out .= $this->rowLine($row) . "\n";
        }
        if ($total > $offset + $limit) {
            $out .= "\nshown " . ($offset + 1) . '–' . ($offset + count($page)) . ' of ' . $total . ' — next page: offset ' . ($offset + $limit)
                . ' (or narrow: table, category, field_type, field_category, scope)' . "\n";
        } elseif (!$page) {
            $out .= "\nno rows at offset " . $offset . ' (' . $total . " found)\n";
        }
        return $out;
    }

    protected function rowLine(array $row): string
    {
        $matches = array_map(function ($m) {
            [$name, $state, $val, $kind] = $m;
            if ($state === null) {
                return $name . ' · ' . $this->valueText($val);
            }
            $enabled = $this->isEnabled(['type' => $kind], $state, $val);
            /* a checkbox: its state is its value */
            return $kind === 'checkbox' ? $name . ' ' . ($state === 'hidden' ? 'hidden' : ($enabled ? 'on' : 'off'))
                : $name . ' ' . $state . ' · ' . $this->valueText($val);
        }, $row['matches']);
        return $row['scope'] . ' · ' . $row['head'] . ' · ' . implode(' · ', $matches) . ($row['show'] ? ' | ' . implode(' | ', $row['show']) : '');
    }

    /* ======================== role_usage ======================== */

    public function roleUsage(array $args): string
    {
        $this->load();
        $roles = [];
        foreach ($this->Totum->getModel('roles')->getAll(['is_del' => false], 'id, title', 'id') as $row) {
            $roles[(int)$row['id']] = (string)$row['title'];
        }
        $arg = $args['role'] ?? null;
        if (!is_scalar($arg) || trim((string)$arg) === '') {
            throw new errorException('role is required: id or title of a role (' . $this->rolesList($roles) . ')');
        }
        $id = ctype_digit(trim((string)$arg)) ? (int)$arg
            : array_search(mb_strtolower(trim((string)$arg)), array_map(fn($t) => mb_strtolower(MCPMarkdown::plain($t)), $roles), true);
        if ($id === false || !key_exists($id, $roles)) {
            throw new errorException('Role ' . $arg . ' is not found: ' . $this->rolesList($roles));
        }
        $value = [(string)$id];
        $out = '# Role ' . $id . ' «' . MCPMarkdown::plain($roles[$id]) . '» — where it is used' . "\n"
            . 'the same as search_settings {"setting": "*", "op": "contains", "value": "' . $id . '"} (tables, fields with off: true) + branches of the tree, users and the codes' . "\n";

        $out .= $this->roleRow($id);

        $tableSettings = array_values(array_filter(array_keys($this->columns), fn($name) => str_ends_with($name, '_roles')));
        [$rows] = $this->collect($this->query(['scopes' => ['tables'], 'settings' => $tableSettings, 'op' => 'contains', 'value' => $value]));
        $out .= "\n## Tables — " . count($rows) . ' · role settings of tables: ' . implode(', ', $tableSettings) . "\n" . $this->sectionLines($rows,
                'search_settings {"scope":"tables","setting":"*","op":"contains","value":"' . $id . '","offset":' . static::ROLE_SECTION_LIMIT . '}');

        $fieldSettings = array_values(array_intersect(Totum::FIELD_ROLES_PARAMS, array_keys($this->Settings->all())));
        [$rows] = $this->collect($this->query(['scopes' => ['fields'], 'settings' => $fieldSettings, 'op' => 'contains', 'value' => $value, 'off' => true]));
        $working = [];
        foreach ($rows as $row) {
            $on = array_filter($row['matches'], fn($m) => $m[1] === 'on');
            if ($on) {
                $working[] = ['matches' => array_values($on)] + $row;
            }
        }
        $offOnly = count($rows) - count($working);
        $out .= "\n## Fields — " . count($working) . ' · role settings of fields that work: ' . implode(', ', $fieldSettings) . "\n"
            . ($offOnly ? 'and ' . $offOnly . ' field(s) have the role only in switched-off / hidden settings (kept in data_src, do not work): search_settings {"scope":"fields","setting":'
                . json_encode($fieldSettings) . ',"op":"contains","value":"' . $id . '","off":true}' . "\n" : '')
            . ($this->otherVersions ? 'not default versions of calcs tables are not searched (' . $this->otherVersions . ' fields): search_settings with versions: true' . "\n" : '')
            . $this->sectionLines($working, 'search_settings {"scope":"fields","setting":' . json_encode($fieldSettings) . ',"op":"contains","value":"' . $id
                . '","offset":' . static::ROLE_SECTION_LIMIT . '}');

        $branches = [];
        foreach ($this->Totum->getModel('tree')->getAll(['is_del' => false], 'id, title, roles', 'id') as $row) {
            if (in_array((string)$id, array_map('strval', json_decode((string)$row['roles'], true) ?: []), true)) {
                $branches[] = '- tree · ' . $row['id'] . ' «' . MCPMarkdown::plain((string)$row['title']) . '»';
            }
        }
        $out .= "\n## Branches of the tree — " . count($branches) . " · roles of tree (the branch is shown to the roles)\n" . ($branches ? implode("\n", $branches) . "\n" : '');

        $users = [];
        foreach ($this->Totum->getModel('users')->getAll(['is_del' => false], 'id, login, fio, on_off, roles', 'id') as $row) {
            if (in_array((string)$id, array_map('strval', json_decode((string)$row['roles'], true) ?: []), true)) {
                $users[] = $row['id'] . ' ' . $row['login'] . ((string)$row['fio'] !== '' && $row['fio'] !== $row['login'] ? ' «' . MCPMarkdown::plain((string)$row['fio']) . '»' : '')
                    . ($row['on_off'] === 'true' ? '' : ' (off)');
            }
        }
        $out .= "\n## Users — " . count($users) . "\n" . ($users ? MCPMarkdown::cut(implode(', ', $users), 3000) . "\n" : '');

        $CodeSearch = new MCPCodeSearch($this->Totum, $this->Settings);
        $codes = $CodeSearch->roleCodes($id);
        $out .= "\n## Codes — " . count($codes) . ' · codes that check the roles ($#nr, userInRoles) and have the number ' . $id
            . ' (the number may be not the role: check the lines; a list of roles in a variable / another field is not found — search_codes {"q": "$#nr"})' . "\n";
        [$check, $number] = MCPCodeSearch::rolePatterns($id);
        foreach (array_slice($codes, 0, static::ROLE_SECTION_LIMIT) as $code) {
            $lines = preg_split('/\R/u', $code['code']);
            /* lines with the check and the number first, then the checks, then the number */
            $rank = fn($i) => (preg_match('/' . $check . '/i', $lines[$i]) ? 0 : 2) + (preg_match('/' . $number . '/u', $lines[$i]) ? 0 : 1);
            $best = $code['hits'];
            usort($best, fn($a, $b) => [$rank($a), $a] <=> [$rank($b), $b]);
            $best = array_slice($best, 0, static::ROLE_CODE_LINES);
            sort($best);
            $hits = array_map(fn($i) => ($i + 1) . ': ' . MCPMarkdown::cut(trim($lines[$i]), 150), $best);
            $out .= '- ' . $code['title'] . "\n  " . implode("\n  ", $hits)
                . (count($code['hits']) > static::ROLE_CODE_LINES ? "\n  … " . (count($code['hits']) - static::ROLE_CODE_LINES) . ' more line(s)' : '') . "\n";
        }
        if (count($codes) > static::ROLE_SECTION_LIMIT) {
            $out .= '… ' . (count($codes) - static::ROLE_SECTION_LIMIT) . ' more code(s): search_codes {"q": "' . $id . '", "word": true} by tables' . "\n";
        }
        $out .= $CodeSearch->cyclesNote(null, ['q' => '$#nr']);
        return $out . "\nopen: a table — get_row {\"table\":\"tables\",\"id\":<id>}, a field — get_field_settings {\"id\":<id>}, a code — get_value of the «open» of search_codes\n";
    }

    /**
     * The row of the role in roles: its lists of tables (edit, read, hidden in the tree, one cycle, favorites…) and other settings
     */
    protected function roleRow(int $id): string
    {
        $row = $this->Totum->getModel('roles')->getAll(['id' => $id], '*')[0] ?? null;
        if (!$row) {
            return '';
        }
        $parts = [];
        foreach ($this->Totum->getTable('roles')->getFields() as $name => $field) {
            if ($field['category'] !== 'column' || in_array($name, ['title'], true) || !is_string($row[$name] ?? null)) {
                continue;
            }
            $val = json_decode($row[$name], true)['v'] ?? null;
            if ($this->isEmpty($val) || $val === false) {
                continue;
            }
            $tableName = fn($v) => ctype_digit((string)$v) && isset($this->tables[(int)$v]) ? $v . ' ' . $this->tables[(int)$v]['name'] : (string)$v;
            $parts[] = $name . ': ' . (is_array($val)
                    ? count($val) . (count($val) <= 15 ? ' (' . implode(', ', array_map($tableName, $val)) . ')' : '')
                    : $tableName($val));
        }
        return "\n## Row of the role in roles\n" . ($parts ? implode("\n", array_map(fn($p) => '- ' . $p, $parts)) : 'no settings') . "\n"
            . 'tables / tables_read — the tables of the role (edit / read): the same as edit_roles / read_roles of the tables below; get_row {"table":"roles","id":' . $id . '}' . "\n";
    }

    protected function sectionLines(array $rows, string $more): string
    {
        $out = '';
        foreach (array_slice($rows, 0, static::ROLE_SECTION_LIMIT) as $row) {
            $out .= '- ' . $this->rowLine($row) . "\n";
        }
        return $out . (count($rows) > static::ROLE_SECTION_LIMIT ? '… ' . (count($rows) - static::ROLE_SECTION_LIMIT) . ' more: ' . $more . "\n" : '');
    }

    protected function rolesList(array $roles): string
    {
        return 'roles: ' . MCPMarkdown::cut(implode(', ', array_map(fn($id, $t) => $id . ' ' . MCPMarkdown::plain($t), array_keys($roles), $roles)), 1500);
    }

    /* ======================== get_field_settings of several fields ======================== */

    /**
     * get_field_settings {"ids": [...]} / {"table": …, "fields": "*" | [names]}: one table, a row per field
     */
    public function fieldsAnswer(array $args): string
    {
        $this->load();
        $ids = array_map('intval', $this->listArg($args, 'ids'));
        $names = $this->listArg($args, 'fields');
        $tableIds = $this->tableIds($args['table'] ?? null);
        if (!$ids && !$tableIds) {
            throw new errorException('Several fields: ids (rows of tables_fields) or table + fields ("*" — all the fields of the table, or a list of names)');
        }
        $settings = $this->listArg($args, 'settings');
        if (in_array('*', $settings, true)) {
            $settings = [];
        }
        $this->checkNames($settings, ['fields'], 'settings');
        $q = $this->query(['field_types' => $this->listArg($args, 'field_type'), 'field_categories' => $this->listArg($args, 'field_category'),
            'fields' => in_array('*', $names, true) ? [] : $names]);

        $fields = [];
        foreach ($this->fieldRows($tableIds, $ids || !empty($args['versions'])) as $field) {
            if ((!$ids || in_array((int)$field['id'], $ids)) && $this->fieldFits($field, $q)) {
                $fields[] = $field;
            }
        }
        $limit = min(max((int)($args['limit'] ?? 0) ?: static::FIELDS_DEFAULT_LIMIT, 1), static::FIELDS_MAX_LIMIT);
        $offset = max((int)($args['offset'] ?? 0), 0);
        $total = count($fields);

        $out = '# Field settings · ' . $total . ' field(s)'
            . ($tableIds ? ' of ' . implode(', ', array_map(fn($id) => $this->tables[$id]['name'], $tableIds)) : '')
            . ' · ' . ($settings ? 'settings ' . implode(', ', $settings) : 'the settings that work') . "\n";
        if ($ids && ($missing = array_diff($ids, array_map(fn($f) => (int)$f['id'], $fields)))) {
            $out .= 'not found (or not of the filters): ' . implode(', ', $missing) . "\n";
        }
        if ($this->otherVersions) {
            $out .= 'fields of not default versions of calcs tables are not shown (' . $this->otherVersions . '): versions: true' . "\n";
        }
        $out .= ($settings
                ? 'cells: the value of a setting that works (checkbox — true / false); off — switched off (: the kept value); hidden — its parent is off; — not in the panel of the field'
                : 'settings that work (on in the panel of web): checkbox — its name, codes — the number of lines (get_value of data_src shows them)')
            . '; all the settings of one field with their states — get_field_settings {"id": <id>}' . "\n\n";

        $rows = [];
        foreach (array_slice($fields, $offset, $limit) as $field) {
            $states = $this->fieldStates($field);
            $head = [$field['id'], MCPMarkdown::esc($this->tables[(int)$field['table_id']]['name'] . '.' . $field['name'] . ' «' . MCPMarkdown::plain((string)$field['title']) . '»'
                . ($field['default'] ? '' : ' · version ' . $field['version'])), $field['category'], $states['type'][2]];
            if ($settings) {
                $rows[] = [...$head, ...array_map(fn($name) => MCPMarkdown::esc(($st = $states[$name] ?? null) ? $this->stateText(...$st) : '—'), $settings)];
                continue;
            }
            $on = [];
            foreach ($states as $name => [$def, $state, $val]) {
                if ($name === 'type' || !$this->isEnabled($def, $state, $val)) {
                    continue;
                }
                $on[] = match (true) {
                    ($def['type'] ?? '') === 'checkbox' => $name,
                    in_array($def['type'] ?? '', MCPFieldSettings::CODE_KINDS) && is_string($val) && str_contains($val, "\n")
                    => $name . ': (' . count(preg_split('/\R/u', trim($val))) . ' lines)',
                    default => $name . ': ' . $this->valueText($val),
                };
            }
            $rows[] = [...$head, MCPMarkdown::esc(MCPMarkdown::cut(implode('; ', $on), static::CELL_LENGTH))];
        }
        $out .= MCPMarkdown::mdTable(['id', 'field', 'category', 'type', ...($settings ?: ['settings that work'])], $rows);
        if ($total > $offset + $limit) {
            $out .= "\nshown " . ($offset + 1) . '–' . ($offset + count($rows)) . ' of ' . $total . ' — next page: offset ' . ($offset + $limit) . "\n";
        }
        return $out;
    }

    /* ======================== data ======================== */

    protected function load(): void
    {
        if ($this->tables) {
            return;
        }
        foreach ($this->Totum->getTable('tables')->getFields() as $name => $field) {
            if ($field['category'] === 'column' && $field['type'] !== 'button') {
                $this->columns[$name] = $field;
            }
        }
        foreach ($this->Totum->getModel('tables')->getAll(['is_del' => false], '*', 'id') as $row) {
            $table = ['id' => (int)$row['id']];
            foreach (array_keys($this->columns) as $name) {
                $table[$name] = is_string($row[$name] ?? null) ? (json_decode($row[$name], true)['v'] ?? null) : null;
            }
            $this->tables[$table['id']] = $table;
        }
        uasort($this->tables, fn($a, $b) => (string)$a['name'] <=> (string)$b['name']);
        foreach ($this->Totum->getModel('calcstable_versions')->getAll(['is_del' => false], 'table_name, version, is_default') as $v) {
            if (in_array($v['is_default'], ['true', true], true)) {
                $this->defaultVersions[$v['table_name']] = $v['version'];
            }
        }
    }

    /**
     * Rows of tables_fields with decoded data_src in the order of search_codes: tables by name, the default version first, param → filter → column → footer, ord
     * @param int[] $tableIds only these tables ([] — all)
     * @param bool $allVersions also the fields of not default versions of calcs tables (otherwise counted in $otherVersions)
     */
    protected function fieldRows(array $tableIds, bool $allVersions): array
    {
        $this->otherVersions = 0;
        $rows = [];
        foreach ($this->Totum->getModel('tables_fields')->getAll(['is_del' => false], 'id, table_id, name, title, category, ord, version, data_src') as $row) {
            $tableId = (int)$row['table_id'];
            if (!($table = $this->tables[$tableId] ?? null) || ($tableIds && !in_array($tableId, $tableIds))) {
                continue;
            }
            $version = (string)($row['version'] ?? '');
            $row['default'] = $version === '' || ($this->defaultVersions[$table['name']] ?? null) === $version;
            if (!$row['default'] && !$allVersions) {
                $this->otherVersions++;
                continue;
            }
            $row['data_src'] = json_decode((string)$row['data_src'], true) ?: [];
            $row['sort'] = [(string)$table['name'], $row['default'] ? 0 : 1, $version, static::CATEGORY_ORDER[$row['category']] ?? 9, (float)$row['ord'], (int)$row['id']];
            $rows[] = $row;
        }
        usort($rows, fn($a, $b) => $a['sort'] <=> $b['sort']);
        return $rows;
    }

    /**
     * States of the settings of the panel of the field (MCPFieldSettings::states) + its type
     * @return array [name => [setting, state on/off/hidden, value]]
     */
    protected function fieldStates(array $field): array
    {
        $type = (string)($field['data_src']['type']['Val'] ?? 'string');
        $states = ['type' => [['type' => 'select'], 'on', $type]];
        $tableType = $this->tables[(int)$field['table_id']]['type'] ?? null;
        foreach ($this->Settings->states($field['data_src'], (string)$field['category'], $tableType, (string)$field['name']) as $name => [$def, $state, $val]) {
            $states[$name] ??= [$def, $state, $val];
        }
        return $states;
    }

    protected function fieldHead(array $field): string
    {
        return $field['id'] . ' ' . $this->tables[(int)$field['table_id']]['name'] . '.' . $field['name']
            . ' (' . $field['category'] . ' ' . ($field['data_src']['type']['Val'] ?? '?') . ')'
            . ($field['default'] ? '' : ' · version ' . $field['version']);
    }

    protected function tableFits(array $table, array $q): bool
    {
        return (!$q['tables'] || in_array($table['id'], $q['tables']))
            && (!$q['categories'] || in_array((string)($table['category'] ?? ''), $q['categories'], true))
            && (!$q['table_types'] || in_array((string)$table['type'], $q['table_types'], true));
    }

    protected function fieldFits(array $field, array $q): bool
    {
        return (!$q['field_types'] || in_array((string)($field['data_src']['type']['Val'] ?? 'string'), $q['field_types'], true))
            && (!$q['field_categories'] || in_array((string)$field['category'], $q['field_categories'], true))
            && (!$q['fields'] || in_array((string)$field['name'], $q['fields'], true));
    }

    /**
     * The setting works: shown and on; a checkbox — also checked
     */
    protected function isEnabled(array $def, string $state, mixed $val): bool
    {
        return $state === 'on' && (($def['type'] ?? '') !== 'checkbox' || !empty($val));
    }

    /* ======================== matching ======================== */

    protected function matches(array $q, mixed $val, bool $enabled): bool
    {
        $value = $q['value'];
        return match ($q['op']) {
            'on' => $enabled,
            'off' => !$enabled,
            'empty' => $this->isEmpty($val),
            'not_empty' => !$this->isEmpty($val),
            '=' => $this->equals($val, $value),
            '!=' => !$this->equals($val, $value),
            'contains' => is_array($val) && !array_diff($this->strings($value), $this->strings($val)),
            'not_contains' => is_array($val) && !array_intersect($this->strings($value), $this->strings($val)),
            'like' => $this->like($val, (string)$value),
        };
    }

    protected function equals(mixed $val, mixed $value): bool
    {
        if (is_array($val) || is_array($value)) {
            $a = $this->strings($val);
            $b = $this->strings($value);
            sort($a);
            sort($b);
            return $a === $b;
        }
        $a = MCPMarkdown::scalar($val);
        $b = MCPMarkdown::scalar($value);
        if (is_numeric($a) && is_numeric($b)) {
            return (float)$a == (float)$b;
        }
        return mb_strtolower($a) === mb_strtolower($b);
    }

    /**
     * like: % — any text; without % — a part of the value; case-insensitive. A list — any of its items
     */
    protected function like(mixed $val, string $pattern): bool
    {
        $regex = str_contains($pattern, '%')
            ? '/^' . implode('.*', array_map(fn($p) => preg_quote($p, '/'), explode('%', $pattern))) . '$/isu'
            : '/' . preg_quote($pattern, '/') . '/iu';
        foreach ($this->strings($val) as $item) {
            if (preg_match($regex, $item)) {
                return true;
            }
        }
        return false;
    }

    protected function strings(mixed $value): array
    {
        return match (true) {
            is_null($value) => [],
            is_array($value) => array_values(array_map(fn($v) => MCPMarkdown::scalar($v), $value)),
            default => [MCPMarkdown::scalar($value)],
        };
    }

    protected function isEmpty(mixed $val): bool
    {
        return $val === null || $val === '' || $val === [];
    }

    /* ======================== texts ======================== */

    /**
     * A setting of a field in a cell / after |: the value when it works, off (: the kept value), hidden
     */
    protected function stateText(array $def, string $state, mixed $val): string
    {
        $isCheckbox = ($def['type'] ?? '') === 'checkbox';
        return match (true) {
            $state === 'hidden' => 'hidden',
            $isCheckbox => $state === 'on' && !empty($val) ? 'true' : 'false',
            $state === 'off' => 'off' . ($this->isEmpty($val) ? '' : ': ' . $this->valueText($val)),
            default => $this->valueText($val),
        };
    }

    protected function valueText(mixed $val): string
    {
        if (is_array($val)) {
            if (array_is_list($val) && count($val) > static::LIST_ITEMS) {
                return rtrim($this->json(array_slice($val, 0, static::LIST_ITEMS)), ']') . ',…]';
            }
            return MCPMarkdown::cut($this->json($val), static::VALUE_LENGTH * 2);
        }
        if ($val === null) {
            return '—';
        }
        $text = MCPMarkdown::scalar($val);
        if ($text === '') {
            return '""';
        }
        if (preg_match('/\R/u', trim($text))) {
            $lines = preg_split('/\R/u', trim($text));
            return MCPMarkdown::cut(trim($lines[0]), 60) . ' ⏎… (' . count($lines) . ' lines)';
        }
        return MCPMarkdown::cut($text, static::VALUE_LENGTH);
    }

    protected function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /* ======================== args ======================== */

    /**
     * An argument as a list: a string / number — one item, an array — its items
     */
    protected function listArg(array $args, string $key): array
    {
        $value = $args[$key] ?? null;
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        return array_values(array_map(fn($v) => is_scalar($v) ? (string)$v : throw new errorException($key . ': a name or a list of names'),
            is_array($value) ? $value : [$value]));
    }

    /**
     * @return int[] ids of the tables of the argument table (id / name / a list of them)
     */
    protected function tableIds(mixed $arg): array
    {
        $ids = [];
        foreach ($this->listArg(['table' => $arg], 'table') as $table) {
            $row = $this->Totum->getTableRow(ctype_digit($table) ? (int)$table : $table) ?: throw new errorException('Table ' . $table . ' is not found');
            $ids[] = (int)$row['id'];
        }
        return $ids;
    }

    /**
     * Every name is a column of tables (scope tables) or a setting of fields (scope fields)
     */
    protected function checkNames(array $names, array $scopes, string $arg): void
    {
        $fieldNames = ['type' => 1] + $this->Settings->all();
        $unknown = array_filter($names, fn($name) => !(in_array('tables', $scopes) && key_exists($name, $this->columns))
            && !(in_array('fields', $scopes) && key_exists($name, $fieldNames)));
        if ($unknown) {
            throw new errorException($arg . ': ' . implode(', ', $unknown) . ' — not ' . implode(' / ', array_map(fn($s) => $s === 'tables' ? 'a column of tables' : 'a setting of fields', $scopes))
                . (in_array('tables', $scopes) ? '. Columns of tables: ' . implode(', ', array_keys($this->columns)) : '')
                . (in_array('fields', $scopes) ? '. Settings of fields: ' . implode(', ', array_keys($fieldNames)) . ' (get_field_settings shows the settings of a type)' : ''));
        }
    }
}
