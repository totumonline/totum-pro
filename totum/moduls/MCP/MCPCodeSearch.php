<?php

namespace totum\moduls\MCP;

use totum\common\DryRun;
use totum\common\errorException;
use totum\common\Totum;
use totum\models\NonProjectCalcs;

/**
 * search_codes (creator view): search through all the codes of the schema like a grep —
 * fields (code settings of data_src of tables_fields: code, codeAction, codeSelect, format…), tables (codes of the rows of tables:
 * default_action, row_format, table_format, on_duplicate) and data (text fields with the totum code in rows / params of not tmp tables:
 * crons, notification_codes, ttm__custom_functions…). Matches by lines with the line numbers, in the order of the tables and fields.
 * Codes inside cycles (the same text fields of calcs tables: every cycle has its own values) may be a big read, so they are searched only
 * with cycles_table; the usual search tells where they are.
 */
class MCPCodeSearch
{
    public const DEFAULT_LIMIT = 30;
    public const MAX_LIMIT = 200;
    public const MAX_CONTEXT = 5;
    public const IN = ['fields', 'tables', 'data'];
    protected const LINES_PER_CODE = 20;
    protected const LINE_LENGTH = 300;
    protected const CATEGORY_ORDER = ['param' => 0, 'filter' => 1, 'column' => 2, 'footer' => 3];
    protected const ACTION_TRIGGERS = ['add' => 'CodeActionOnAdd', 'change' => 'CodeActionOnChange', 'delete' => 'CodeActionOnDelete', 'click' => 'CodeActionOnClick'];
    /* cycles read by one query: tbl of a calcs table is one json for a cycle */
    protected const CYCLES_BATCH = 100;
    /* places (cycle, row) shown for the same code */
    protected const SAME_CODE_PLACES = 10;
    /* data of the structure tables — scope tables / fields; tmp tables keep no rows of their own, calcs — cycles_table, globcalcs — globcalcsCodes */
    protected const DATA_SKIP = ['tables', 'tables_fields'];
    protected const DATA_TABLE_TYPES = ['simple', 'cycles'];
    /* the title of a row of data when the table has no main field */
    protected const ROW_TITLE_FIELDS = ['name', 'function_name', 'title', 'path_code', 'table_name'];

    protected ?string $regex = null;
    protected bool $external = false;
    protected int $context = 0;
    /** @var array id => row of tables */
    protected array $tables = [];
    /** @var string[] PCRE that the whole code must match too (role_usage: a check of roles and the number of the role) */
    protected array $require = [];
    protected string $cyclesNote = '';

    protected ?array $fieldRows = null;

    public function __construct(protected Totum $Totum, protected MCPFieldSettings $Settings)
    {
    }

    public function search(array $args): string
    {
        $q = is_string($args['q'] ?? null) ? $args['q'] : '';
        $this->external = !empty($args['external']);
        if (trim($q) === '' && !$this->external) {
            throw new errorException('Pass q (a text to find in codes) and/or external: true (codes with external calls)');
        }
        if (trim($q) !== '') {
            $this->regex = $this->pattern($q, !empty($args['regex']), !empty($args['word']));
        }
        $in = $args['in'] ?? static::IN;
        $in = is_array($in) ? $in : [$in];
        if (!$in || ($unknown = array_diff($in, static::IN))) {
            throw new errorException('in: ' . implode(', ', $unknown ?? []) . ' — the scopes are ' . implode(', ', static::IN));
        }
        $settings = $args['settings'] ?? [];
        $settings = is_array($settings) ? $settings : [$settings];
        if ($unknown = array_diff($settings, array_keys($this->Settings->codeSettings()), Totum::TABLE_CODE_PARAMS)) {
            throw new errorException('settings: ' . implode(', ', $unknown) . ' are not codes. Codes of fields: ' . implode(', ', array_keys($this->Settings->codeSettings()))
                . '; codes of tables: ' . implode(', ', Totum::TABLE_CODE_PARAMS));
        }
        $this->context = min(max((int)($args['context'] ?? 0), 0), static::MAX_CONTEXT);
        $limit = min(max((int)($args['limit'] ?? 0) ?: static::DEFAULT_LIMIT, 1), static::MAX_LIMIT);
        $offset = max((int)($args['offset'] ?? 0), 0);

        $this->loadTables();
        $only = null;
        if (isset($args['table']) && $args['table'] !== '') {
            $tableRow = $this->Totum->getTableRow(ctype_digit((string)$args['table']) ? (int)$args['table'] : (string)$args['table'])
                ?: throw new errorException('Table ' . $args['table'] . ' is not found');
            $only = (int)$tableRow['id'];
        }
        if (($args['cycles_table'] ?? '') !== '') {
            return $this->searchCycles($args, $q, $in, $settings, $only, $offset, $limit);
        }
        if (!empty($args['cycle'])) {
            throw new errorException('cycle works with cycles_table: the cycles table whose cycles are searched');
        }
        [$found, $off] = $this->collect($in, $settings, $only, !empty($args['off']));
        if (in_array('data', $in) && !$settings) {
            $this->cyclesNote = $this->cyclesNote($only, array_intersect_key($args, array_flip(['q', 'regex', 'word', 'external', 'context'])));
        }

        return $this->answer($q, $in, $settings, $only, $found, $off, $offset, $limit);
    }

    /**
     * role_usage: the codes that check the roles of the user ($#nr, userInRoles) and have the number of the role somewhere in the code
     * (a list of roles may be on another line than $#nr); switched-off codes too (marked OFF)
     * @return array codes {table, title, open, on, code, hits} in the order of search_codes
     */
    public function roleCodes(int $role): array
    {
        [$check, $number] = static::rolePatterns($role);
        $this->regex = "\x01(?:" . $check . ')|' . $number . "\x01iu";
        $this->require = ["\x01" . $check . "\x01i", "\x01" . $number . "\x01u"];
        $this->loadTables();
        return $this->collect(static::IN, [], null, true)[0];
    }

    /**
     * PCRE bodies (without delimiters) of role_usage: [a check of the roles of the user, the number of the role]
     */
    public static function rolePatterns(int $role): array
    {
        return ['\$#nr(?![a-z])|userInRoles', '(?<![\p{L}\p{N}_.])' . $role . '(?![\p{L}\p{N}_.])'];
    }

    protected function loadTables(): void
    {
        if (!$this->tables) {
            foreach ($this->Totum->getModel('tables')->getAll(['is_del' => false],
                'id, name, title, type, tree_node_id, main_field, header, ' . implode(', ', Totum::TABLE_CODE_PARAMS)) as $row) {
                $this->tables[(int)$row['id']] = $row;
            }
        }
    }

    /**
     * The codes of the scopes that match, sorted
     * @return array [codes {table, title, open, on, code, sort, hits}, count of the switched-off codes that match (not in the list without $withOff)]
     */
    protected function collect(array $in, array $settings, ?int $only, bool $withOff): array
    {
        $codes = [];
        if (in_array('tables', $in)) {
            $codes = array_merge($codes, $this->tableCodes($only, $settings));
        }
        $fieldRows = $this->fieldRows();
        if (in_array('fields', $in)) {
            $codes = array_merge($codes, $this->fieldCodes($fieldRows, $only, $settings ?: array_keys($this->Settings->codeSettings())));
        }
        if (in_array('data', $in) && !$settings) {
            $codes = array_merge($codes, $this->dataCodes($fieldRows, $only), $this->globcalcsCodes($fieldRows, $only));
        }

        $found = [];
        $off = 0;
        foreach ($codes as $code) {
            if (($hits = $this->matchLines($code['code'])) === null) {
                continue;
            }
            if (!$code['on'] && !$withOff) {
                $off++;
                continue;
            }
            $found[] = $code + ['hits' => $hits];
        }
        usort($found, fn($a, $b) => $a['sort'] <=> $b['sort']);
        return [$found, $off];
    }

    protected function fieldRows(): array
    {
        if ($this->fieldRows === null) {
            $this->fieldRows = $this->Totum->getModel('tables_fields')->getAll(['is_del' => false], 'id, table_id, name, title, category, ord, version, data_src');
            foreach ($this->fieldRows as &$fieldRow) {
                $fieldRow['data_src'] = json_decode((string)$fieldRow['data_src'], true) ?: [];
            }
            unset($fieldRow);
        }
        return $this->fieldRows;
    }

    protected static function isCodeText(array $field): bool
    {
        return ($field['data_src']['type']['Val'] ?? null) === 'text' && ($field['data_src']['textType']['Val'] ?? null) === 'totum';
    }

    /**
     * PCRE of q: a text (case and ё/е insensitive) or a regex; word — not a part of a longer name
     */
    protected function pattern(string $q, bool $regex, bool $word): string
    {
        $body = $regex ? $q : str_replace(['е', 'ё', 'Е', 'Ё'], '[её]', preg_quote($q, "\x01"));
        if ($word) {
            $body = '(?<![\p{L}\p{N}_])(?:' . $body . ')(?![\p{L}\p{N}_])';
        }
        $pattern = "\x01" . $body . "\x01iu";
        if (@preg_match($pattern, '') === false) {
            throw new errorException('q is not a valid regex (PCRE, without delimiters): ' . preg_replace('/^preg_match\(\): /', '', error_get_last()['message'] ?? preg_last_error_msg()));
        }
        return $pattern;
    }

    /**
     * Indexes of the matching lines; null — the code does not match
     */
    protected function matchLines(string $code): ?array
    {
        /* an empty code «=:» / «= : » / «f1=:» */
        if (!preg_match('/^\s*[a-z0-9_]*\s*=\s*:\s*\S/mu', $code)) {
            return null;
        }
        foreach ($this->require as $pattern) {
            if (!preg_match($pattern, $code)) {
                return null;
            }
        }
        $lines = preg_split('/\R/u', $code);
        $pattern = $this->regex;
        if ($this->external) {
            if (!$calls = DryRun::externalCalls($code)) {
                return null;
            }
            $pattern ??= '/\b(' . implode('|', array_keys($calls)) . ')\s*\(/i';
        }
        $hits = array_keys(array_filter($lines, fn($line) => preg_match($pattern, $line)));
        return $hits ?: null;
    }

    /* ======================== codes of the scopes ======================== */

    protected function tableCodes(?int $only, array $settings): array
    {
        $codes = [];
        foreach ($this->tables as $id => $row) {
            if ($only && $id !== $only) {
                continue;
            }
            foreach (Totum::TABLE_CODE_PARAMS as $i => $name) {
                if ((!$settings || in_array($name, $settings)) && is_string($row[$name] ?? null)) {
                    $codes[] = [
                        'table' => $id, 'code' => $row[$name], 'on' => true,
                        'title' => $row['name'] . ' · table code ' . $name,
                        'open' => 'get_value {"table":"tables","field":"' . $name . '","id":' . $id . ',"lines":true}',
                        'sort' => [$row['name'], 0, 0, '', 0, 0, $i],
                    ];
                }
            }
        }
        return $codes;
    }

    /**
     * @return array name of a calcs table => its default version
     */
    protected function defaultVersions(): array
    {
        $defaults = [];
        foreach ($this->Totum->getModel('calcstable_versions')->getAll(['is_del' => false], 'table_name, version, is_default') as $v) {
            if (in_array($v['is_default'], ['true', true], true)) {
                $defaults[$v['table_name']] = $v['version'];
            }
        }
        return $defaults;
    }

    protected function fieldCodes(array $fieldRows, ?int $only, array $settings): array
    {
        $defaults = $this->defaultVersions();
        $codes = [];
        foreach ($fieldRows as $field) {
            $tableId = (int)$field['table_id'];
            if (($only && $tableId !== $only) || !($table = $this->tables[$tableId] ?? null)) {
                continue;
            }
            $src = $field['data_src'];
            $version = (string)($field['version'] ?? '');
            $isDefault = $version === '' || ($defaults[$table['name']] ?? null) === $version;
            foreach ($settings as $i => $setting) {
                if (!is_string($src[$setting]['Val'] ?? null)) {
                    continue;
                }
                $on = !empty($src[$setting]['isOn']);
                $triggers = match (true) {
                    $setting !== 'codeAction' => [],
                    ($src['type']['Val'] ?? null) === 'button' => ['click'],
                    default => array_keys(array_filter(static::ACTION_TRIGGERS, fn($flag) => !empty($src[$flag]['isOn']) && !empty($src[$flag]['Val']))),
                };
                $external = '';
                if ($this->external && ($calls = DryRun::externalCalls($src[$setting]['Val']))) {
                    $help = !empty($src['help']['isOn']) ? (string)($src['help']['Val'] ?? '') : '';
                    $external = ' · external: ' . implode(', ', array_map(fn($f) => $f . (DryRun::hasHelpMock($help, $f) ? ' (mock)' : ' (no mock)'), array_keys($calls)));
                }
                $codes[] = [
                    'table' => $tableId, 'code' => $src[$setting]['Val'], 'on' => $on,
                    'title' => $table['name'] . '.' . $field['name'] . ' «' . MCPMarkdown::plain((string)$field['title']) . '» · ' . $field['category']
                        . ' ' . ($src['type']['Val'] ?? '?') . ' · field id ' . $field['id'] . ' · ' . $setting . ($triggers ? ' (' . implode(', ', $triggers) . ')' : '')
                        . ($version !== '' ? ' · version ' . $version . ($isDefault ? ' (default)' : '') : '')
                        . ($on ? '' : ' · OFF (the setting is switched off: the code does not work)') . $external,
                    'open' => 'get_value {"table":"tables_fields","field":"data_src","id":' . $field['id'] . ',"setting":"' . $setting . '","lines":true} · settings — get_field_settings {"id":' . $field['id'] . '}',
                    'sort' => [$table['name'], 1, $isDefault ? 0 : 1, $version, static::CATEGORY_ORDER[$field['category']] ?? 9, (float)$field['ord'], $i],
                ];
            }
        }
        return $codes;
    }

    /**
     * Text fields with the totum code (textType totum) of simple / cycles tables: the codes in their rows and params
     */
    protected function dataCodes(array $fieldRows, ?int $only): array
    {
        $codes = [];
        $columns = [];
        foreach ($fieldRows as $field) {
            if ($field['category'] === 'column') {
                $columns[(int)$field['table_id']][] = $field['name'];
            }
        }
        foreach ($fieldRows as $field) {
            $tableId = (int)$field['table_id'];
            $table = $this->tables[$tableId] ?? null;
            if (!$table || ($only && $tableId !== $only) || in_array($table['name'], static::DATA_SKIP) || !in_array($table['type'], static::DATA_TABLE_TYPES)
                || !static::isCodeText($field)) {
                continue;
            }
            $name = $field['name'];
            /* the same length as the sort of fields and table codes: arrays are compared by count first */
            $sort = fn($id) => [$table['name'], 2, 0, '', static::CATEGORY_ORDER[$field['category']] ?? 9, (float)$field['ord'], $id];
            if ($field['category'] === 'param') {
                $header = json_decode((string)$table['header'], true) ?: [];
                if (is_string($code = $header[$name]['v'] ?? null)) {
                    $codes[] = ['table' => $tableId, 'code' => $code, 'on' => true, 'title' => $table['name'] . ' · data: param ' . $name,
                        'open' => 'get_value {"table":"' . $table['name'] . '","field":"' . $name . '","lines":true}', 'sort' => $sort(0)];
                }
                continue;
            }
            if ($field['category'] !== 'column') {
                continue;
            }
            $main = current(array_diff(array_intersect(array_filter([(string)($table['main_field'] ?? ''), ...static::ROW_TITLE_FIELDS]), $columns[$tableId] ?? []), [$name])) ?: '';
            foreach ($this->Totum->getModel($table['name'])->getAll(['is_del' => false], 'id, ' . $name . ($main ? ', ' . $main : ''), 'id') as $row) {
                if (is_string($row[$name] ?? null)) {
                    $codes[] = ['table' => $tableId, 'code' => $row[$name], 'on' => true,
                        'title' => $table['name'] . ' row ' . $row['id'] . ($main && (string)$row[$main] !== '' ? ' «' . MCPMarkdown::cut(MCPMarkdown::plain((string)$row[$main]), 60) . '»' : '')
                            . ' · data: ' . $name,
                        'open' => 'get_value {"table":"' . $table['name'] . '","field":"' . $name . '","id":' . $row['id'] . ',"lines":true}', 'sort' => $sort((int)$row['id'])];
                }
            }
        }
        return $codes;
    }

    /**
     * The same fields of globcalcs tables: one json of the table
     */
    protected function globcalcsCodes(array $fieldRows, ?int $only): array
    {
        $codes = [];
        $tbls = [];
        foreach ($fieldRows as $field) {
            $tableId = (int)$field['table_id'];
            $table = $this->tables[$tableId] ?? null;
            if (!$table || ($only && $tableId !== $only) || $table['type'] !== 'globcalcs' || $field['category'] === 'filter' || !static::isCodeText($field)) {
                continue;
            }
            $tbl = $tbls[$tableId] ??= json_decode((string)($this->Totum->getNamedModel(NonProjectCalcs::class)->getById($table['name'])['tbl'] ?? ''), true) ?: [];
            $name = $field['name'];
            $isColumn = $field['category'] === 'column';
            foreach ($isColumn ? ($tbl['rows'] ?? []) : [$tbl['params'] ?? []] as $row) {
                if (empty($row['is_del']) && is_string($code = $row[$name]['v'] ?? null)) {
                    $codes[] = ['table' => $tableId, 'code' => $code, 'on' => true,
                        'title' => $table['name'] . ($isColumn ? ' row ' . $row['id'] . ' · data: ' : ' · data: ' . $field['category'] . ' ') . $name,
                        'open' => 'get_value {"table":"' . $table['name'] . '","field":"' . $name . '"' . ($isColumn ? ',"id":' . $row['id'] : '') . ',"lines":true}',
                        'sort' => [$table['name'], 2, 0, '', static::CATEGORY_ORDER[$field['category']] ?? 9, (float)$field['ord'], $isColumn ? (int)$row['id'] : 0]];
                }
            }
        }
        return $codes;
    }

    /* ======================== codes inside cycles ======================== */

    /**
     * Text fields with the totum code of calcs tables
     * @return array id of the cycles table => id of the calcs table => fields (of all the versions)
     */
    protected function cyclesFields(): array
    {
        $fields = [];
        foreach ($this->fieldRows() as $field) {
            $table = $this->tables[(int)$field['table_id']] ?? null;
            if ($table && $table['type'] === 'calcs' && $field['category'] !== 'filter' && static::isCodeText($field)) {
                $fields[(int)$table['tree_node_id']][(int)$field['table_id']][] = $field;
            }
        }
        return array_intersect_key($fields, $this->tables);
    }

    /**
     * What the usual search does not read: the fields with codes inside cycles and how to search in them
     * @param array $args the query to repeat in the hint
     */
    public function cyclesNote(?int $only = null, array $args = []): string
    {
        $this->loadTables();
        $out = '';
        foreach ($this->cyclesFields() as $cyclesId => $tables) {
            if ($only && $only !== $cyclesId) {
                $tables = array_intersect_key($tables, [$only => 1]);
            }
            if (!$tables) {
                continue;
            }
            $cycles = $this->tables[$cyclesId]['name'];
            $names = [];
            foreach ($tables as $id => $fields) {
                foreach ($fields as $field) {
                    $names[$this->tables[$id]['name'] . '.' . $field['name']] = 1;
                }
            }
            $count = $this->Totum->getModel($cycles)->getField('count(*)', ['is_del' => false]);
            $out .= '- ' . $cycles . ' (' . $count . ' cycle(s)): ' . MCPMarkdown::cut(implode(', ', array_keys($names)), 300) . ' → search_codes '
                . json_encode($args + ['cycles_table' => $cycles] + ($only && $only !== $cyclesId ? ['table' => $this->tables[$only]['name']] : []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        }
        return $out ? "NOT searched — codes inside cycles (text fields with the totum code of calcs tables, every cycle has its own values): a separate search by the cycles table\n" . $out : '';
    }

    /**
     * search_codes with cycles_table: the values of the text fields with the totum code in the cycles of this table.
     * The same code of a field in several cycles / rows is one code with the list of its places
     */
    protected function searchCycles(array $args, string $q, array $in, array $settings, ?int $only, int $offset, int $limit): string
    {
        $cyclesRow = $this->Totum->getTableRow(ctype_digit((string)$args['cycles_table']) ? (int)$args['cycles_table'] : (string)$args['cycles_table'])
            ?: throw new errorException('Table ' . $args['cycles_table'] . ' is not found');
        if ($cyclesRow['type'] !== 'cycles') {
            $parent = $cyclesRow['type'] === 'calcs' ? $this->tables[(int)$cyclesRow['tree_node_id']]['name'] ?? '' : '';
            throw new errorException('cycles_table: ' . $cyclesRow['name'] . ' is not a cycles table (type ' . $cyclesRow['type'] . ')'
                . ($parent ? ' — its cycles table is ' . $parent . ': pass "cycles_table": "' . $parent . '", "table": "' . $cyclesRow['name'] . '"' : ''));
        }
        if ($settings || !in_array('data', $in)) {
            throw new errorException('With cycles_table only the values inside the cycles are searched (data): no settings, in — data or nothing; '
                . 'the codes of the fields and tables — a search without cycles_table');
        }
        $tables = $this->cyclesFields()[(int)$cyclesRow['id']] ?? [];
        if ($only && $only !== (int)$cyclesRow['id']) {
            $table = $this->tables[$only] ?? null;
            if (!$table || $table['type'] !== 'calcs' || (int)$table['tree_node_id'] !== (int)$cyclesRow['id']) {
                throw new errorException('table: ' . ($table['name'] ?? $only) . ' is not a calcs table in the cycles of ' . $cyclesRow['name']);
            }
            $tables = array_intersect_key($tables, [$only => 1]);
        }
        if (!$tables) {
            return '# Code search inside the cycles of ' . $cyclesRow['name'] . "\n"
                . 'no text fields with the totum code in ' . ($only && $only !== (int)$cyclesRow['id'] ? $this->tables[$only]['name'] : 'its calcs tables')
                . ' — nothing to search in the cycles; the codes of the fields are found by the search without cycles_table' . "\n";
        }

        $main = (string)($this->tables[(int)$cyclesRow['id']]['main_field'] ?? '');
        $where = ['is_del' => false];
        if (!empty($args['cycle'])) {
            $where['id'] = array_map('intval', is_array($args['cycle']) ? $args['cycle'] : [$args['cycle']]);
        }
        $cycles = [];
        foreach ($this->Totum->getModel($cyclesRow['name'])->getAll($where, 'id' . ($main && $main !== 'id' ? ', ' . $main : ''), 'id') as $row) {
            $cycles[(int)$row['id']] = is_scalar($row[$main] ?? null) && $main !== 'id' ? MCPMarkdown::cut(MCPMarkdown::plain((string)$row[$main]), 60) : '';
        }
        if ($lost = array_diff($where['id'] ?? [], array_keys($cycles))) {
            throw new errorException('Cycles ' . implode(', ', $lost) . ' are not found in ' . $cyclesRow['name']);
        }

        $found = [];
        foreach ($tables as $tableId => $fields) {
            $found = array_merge($found, $this->cyclesCodes($this->tables[$tableId], $fields, $cycles));
        }
        usort($found, fn($a, $b) => $a['sort'] <=> $b['sort']);

        $names = [];
        foreach ($tables as $tableId => $fields) {
            $names[] = $this->tables[$tableId]['name'] . ' (' . implode(', ', array_unique(array_column($fields, 'name'))) . ')';
        }
        $this->cyclesNote = 'searched only the values inside ' . count($cycles) . ' cycle(s) of ' . $cyclesRow['name'] . ': ' . implode(', ', $names)
            . '; the same code in several cycles / rows is shown once, the codes of the fields — a search without cycles_table' . "\n";
        return $this->answer($q, ['cycles of ' . $cyclesRow['name']], [], $only, $found, 0, $offset, $limit);
    }

    /**
     * The matching codes of one calcs table; read by batches of cycles, only the needed fields are taken from the json
     * @param array $cycles id => title
     */
    protected function cyclesCodes(array $table, array $fields, array $cycles): array
    {
        $default = $this->defaultVersions()[$table['name']] ?? '';
        $versions = [];
        foreach ($this->Totum->getModel('calcstable_cycle_version')->getAll(['is_del' => false, 'table_name' => $table['name']], 'cycle, version') as $v) {
            $versions[(int)$v['cycle']] = (string)$v['version'];
        }
        /* a field of another version with the same name may be not a code */
        $byVersion = [];
        foreach ($fields as $field) {
            $byVersion[(string)$field['version']][$field['name']] = $field;
        }
        $Sql = $this->Totum->getConfig()->getSql();
        $params = $columns = [];
        foreach ($fields as $field) {
            $name = $Sql->quote($field['name']);
            if ($field['category'] === 'column') {
                $columns[$field['name']] = $name . ", r->" . $name . "->'v'";
            } else {
                $params[$field['name']] = $name . ", tbl->'params'->" . $name . "->'v'";
            }
        }
        $select = 'cycle_id, ' . ($params ? 'jsonb_build_object(' . implode(', ', $params) . ')' : 'null') . ' as params, '
            . ($columns ? "(select jsonb_agg(jsonb_build_object('id', r->'id', 'f', jsonb_build_object(" . implode(', ', $columns) . ")))"
                . " from jsonb_array_elements(case when jsonb_typeof(tbl->'rows') = 'array' then tbl->'rows' end) r where r->>'is_del' is distinct from 'true')" : 'null') . ' as rows';

        $codes = [];
        $hits = [];
        foreach (array_chunk(array_keys($cycles), static::CYCLES_BATCH) as $ids) {
            $batch = $Sql->getAll('select ' . $select . ' from "' . $table['name'] . '" where is_del = false and cycle_id in (' . implode(',', $ids) . ') order by cycle_id');
            foreach ($batch as $data) {
                $cycle = (int)$data['cycle_id'];
                $version = $versions[$cycle] ?? $default;
                $versionFields = $byVersion[$version] ?? [];
                $values = [[0, json_decode((string)$data['params'], true) ?: []]];
                foreach (json_decode((string)$data['rows'], true) ?: [] as $row) {
                    $values[] = [(int)$row['id'], $row['f']];
                }
                foreach ($values as [$rowId, $row]) {
                    foreach ($row as $name => $code) {
                        if (!is_string($code) || $code === '' || !($field = $versionFields[$name] ?? null)) {
                            continue;
                        }
                        $hash = md5($code);
                        if (!key_exists($hash, $hits)) {
                            $hits[$hash] = $this->matchLines($code);
                        }
                        if ($hits[$hash] === null) {
                            continue;
                        }
                        $codes[$version . '/' . $name . '/' . $hash] ??= ['table' => (int)$table['id'], 'code' => $code, 'on' => true, 'hits' => $hits[$hash],
                            'field' => $field, 'places' => [],
                            'sort' => [$table['name'], 2, $version === $default ? 0 : 1, $version, static::CATEGORY_ORDER[$field['category']] ?? 9, (float)$field['ord'], $cycle]];
                        $codes[$version . '/' . $name . '/' . $hash]['places'][] = [$cycle, $rowId];
                    }
                }
            }
        }
        foreach ($codes as &$code) {
            $place = fn($p) => 'cycle ' . $p[0] . ($cycles[$p[0]] !== '' ? ' «' . $cycles[$p[0]] . '»' : '') . ($p[1] ? ' row ' . $p[1] : '');
            [$cycle, $rowId] = $code['places'][0];
            $more = array_slice($code['places'], 1);
            $name = $code['field']['name'];
            $version = $code['sort'][3];
            $code['title'] = $table['name'] . ' · ' . $place($code['places'][0]) . ' · data: ' . $code['field']['category'] . ' ' . $name
                . ($version !== $default ? ' · version ' . $version : '')
                . ($more ? "\nthe same code in " . count($more) . ' more: ' . implode(', ', array_map($place, array_slice($more, 0, static::SAME_CODE_PLACES)))
                    . (count($more) > static::SAME_CODE_PLACES ? ', …' : '') : '');
            $code['open'] = 'get_value {"table":"' . $table['name'] . '","cycle":' . $cycle . ',"field":"' . $name . '"' . ($rowId ? ',"id":' . $rowId : '') . ',"lines":true}';
        }
        unset($code);
        return array_values($codes);
    }

    /* ======================== answer ======================== */

    protected function answer(string $q, array $in, array $settings, ?int $only, array $found, int $off, int $offset, int $limit): string
    {
        $total = count($found);
        $lines = array_sum(array_map(fn($c) => count($c['hits']), $found));
        $what = trim($q) !== '' ? '«' . $q . '»' : '';
        if ($this->external) {
            $what .= ($what ? ' + ' : '') . 'external calls';
        }
        $out = '# Code search: ' . $what . ' · in ' . implode(', ', $in) . ($settings ? ' · settings ' . implode(', ', $settings) : '')
            . ($only ? ' · table ' . $this->tables[$only]['name'] : '') . ' · ' . $total . ' code(s), ' . $lines . " matching line(s)\n";
        $offNote = $off ? 'also in ' . $off . ' switched-off code(s) of fields (do not work) — off: true shows them' . "\n" : '';
        if (!$found) {
            return $out . $offNote . $this->cyclesNote . 'nothing is found: try a part of the name, without word, other scopes (in), regex: true for alternatives ("emailSend|notificationSend")' . "\n";
        }
        $byTable = [];
        foreach ($found as $code) {
            $name = $this->tables[$code['table']]['name'];
            $byTable[$name] = ($byTable[$name] ?? 0) + 1;
        }
        $out .= 'by table: ' . implode(', ', array_map(fn($n, $c) => $n . ' ' . $c, array_keys(array_slice($byTable, 0, 40)), array_slice($byTable, 0, 40)))
            . (count($byTable) > 40 ? ', … (' . count($byTable) . ' tables)' : '') . "\n" . $offNote . $this->cyclesNote
            . 'lines: «N:» — a matching line, «N-» — a line around it (context); the whole code — the call of «open»' . "\n";

        $page = array_slice($found, $offset, $limit);
        $table = null;
        foreach ($page as $code) {
            if ($table !== $code['table']) {
                $table = $code['table'];
                $row = $this->tables[$table];
                $out .= "\n## " . $row['name'] . ' «' . MCPMarkdown::plain((string)$row['title']) . '» · ' . $row['type'] . ' · id ' . $table . "\n";
            }
            $out .= "\n### " . $code['title'] . "\nopen: " . $code['open'] . "\n~~~\n" . $this->linesText($code['code'], $code['hits']) . "~~~\n";
        }
        if ($total > $offset + $limit) {
            $out .= "\nshown " . ($offset + 1) . '–' . ($offset + count($page)) . ' of ' . $total . ' codes — next page: offset ' . ($offset + $limit)
                . ' (or narrow: table, settings, in, word)' . "\n";
        } elseif (!$page) {
            $out .= "\nno codes at offset " . $offset . ' (' . $total . " found)\n";
        }
        return $out;
    }

    protected function linesText(string $code, array $hits): string
    {
        $lines = preg_split('/\R/u', $code);
        $more = max(count($hits) - static::LINES_PER_CODE, 0);
        $hits = array_slice($hits, 0, static::LINES_PER_CODE);
        $show = [];
        foreach ($hits as $i) {
            for ($j = max(0, $i - $this->context); $j <= min(count($lines) - 1, $i + $this->context); $j++) {
                $show[$j] = $show[$j] ?? false;
            }
            $show[$i] = true;
        }
        ksort($show);
        $out = '';
        $prev = null;
        foreach ($show as $i => $isHit) {
            if ($prev !== null && $i > $prev + 1) {
                $out .= "…\n";
            }
            $out .= ($i + 1) . ($isHit ? ': ' : '- ') . $this->cutLine($lines[$i], $isHit) . "\n";
            $prev = $i;
        }
        return $out . ($more ? '… ' . $more . " more matching line(s) in this code\n" : '');
    }

    /**
     * A long line — the part around the first match
     */
    protected function cutLine(string $line, bool $isHit): string
    {
        if (mb_strlen($line) <= static::LINE_LENGTH) {
            return $line;
        }
        $start = 0;
        if ($isHit && $this->regex && preg_match($this->regex, $line, $m, PREG_OFFSET_CAPTURE)) {
            $start = max(0, mb_strlen(substr($line, 0, $m[0][1])) - 100);
        }
        return ($start ? '…' : '') . mb_substr($line, $start, static::LINE_LENGTH) . (mb_strlen($line) > $start + static::LINE_LENGTH ? '…' : '');
    }
}
