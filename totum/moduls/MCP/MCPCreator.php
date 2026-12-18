<?php

namespace totum\moduls\MCP;

use totum\common\DryRun;
use totum\common\errorException;
use totum\common\FormatParamsForSelectFromTable;
use totum\common\Totum;
use totum\models\Table;
use totum\tableTypes\aTable;

/**
 * Creator view (admin layer): the structure of Totum is the data of the system tables tree / tables / tables_fields,
 * changed with the usual tools like the panels of web. Here: get_field_settings, data_src of fields as {"setting": value},
 * checks of the system tables the core does not do, the creator section of get_table_schema
 */
class MCPCreator
{
    public const INSTRUCTIONS = <<<TXT
CREATOR VIEW (admin layer). The structure of Totum is data of system tables, changed with the same tools (insert_row + add_row, edit, edit_panel, delete_rows) like the panels of web:
- tree — the navigation tree: a row is a branch (type empty — folder, link, anchor), parent_id — the parent branch (empty — the top level), ord — order. Add a branch: insert_row {"table":"tree","data":{"title":…,"parent_id":<tree id>}} + add_row with insert_hash.
- tables — a row is a table, id of the row = id of the table: insert_row {"table":"tables","data":{"title":…,"type":"simple","tree_node_id":<tree id>}} + add_row. name is made from title (^[a-z][a-z0-9_]{2,30}$) and is not changed later. Types: simple, cycles (every row is a cycle), calcs (a table inside the cycles of a cycles table: tree_node_id = id of that cycles table — required), globcalcs (calculated, in the tree), tmp (temporary).
  The type is fixed after creation; a calcs table is not moved to another cycles table (only copied by the button of the panel of its name: get_cell of field name). Other settings of the table — edit of its row.
- tables_fields — a row is a field: table_id, category (simple/cycles: param, filter, column; tmp: param, column, footer; calcs/globcalcs: all four), title, name (made from title with the prefix of the category, fixed), ord, data_src — the settings of the field (the field panel of web; every type has its own settings).
  get_field_settings shows the settings of a type (with a field — its values); write data_src as {"setting": value} — only the changed settings, the others are kept (a new field takes the defaults of the panel); null switches a setting off.
  Add a field: insert_row {"table":"tables_fields","data":{"table_id":<table id>,"category":"column","title":…,"data_src":{"type":"number", …}}} + add_row with insert_hash.
- get_table_schema shows "## Creator view": the row of the table in tables and the rows (ids) of its fields in tables_fields.
- search_codes — grep through all the codes: fields (code, codeAction, codeSelect, format…), tables (default_action, row_format…), data (crons, notification_codes, ttm__custom_functions…):
  codes inside cycles (text fields with the totum code of calcs tables — a value in every cycle) are not read by the usual search: its answer says «NOT searched — codes inside cycles» with the ready calls —
  search_codes with cycles_table (+ table, cycle); without them nothing found is not a proof that a name is not used;
  who uses a table — q "'orders'", a field — q "status" + word: true, a user function — q "specName" (they are rows of ttm__custom_functions: read_docs {"ref": "user-functions"};
  in their code all the parameters always exist — not passed = null, so var(default:) does not work for them: check on empty, if(condition: $#p = ""; then: <default>; else: $#p)), all external calls — external: true. Before changing or testing a code find who calls it and what it changes.
- search_settings — the settings of the structure without reading tables / tables_fields: scope tables — the columns of the rows of tables (rights *_roles, type, actual, pagination, cycles_access_type…),
  scope fields — the settings of data_src (webRoles, editRoles, hidden, pressableOnOnlyRead…) with the states on / off / hidden; op = != contains not_contains like on off empty not_empty;
  filters table, category, table_type, field_type, field_category; show — settings next to the found rows. E.g. buttons not pressable on read: {"scope":"fields","field_type":"button","setting":"pressableOnOnlyRead","op":"off"}.
  Where a role is used — role_usage {"role": 12} (role settings of tables and fields, the row in roles, tree, users, codes with $#nr / userInRoles).
  Several fields at once — get_field_settings {"table": …, "fields": "*", "settings": ["webRoles", …]} or {"ids": […]}. A result of exec_code longer than 5000 chars goes to a file (result_file: true — always).
- Testing a system you do not know: 1) get_table_schema (codes of the fields), search_codes — the entry points (actions on add/change/delete, buttons, crons, default_action) and who else writes the table;
  2) search_codes external: true — what leaves the system (mail, http…), mocks for them; 3) reproduce the action of the user with the same tool + debug (rolled back), read the log and "Errors in the log";
  4) check the results in the same run (exec_code: the action, then selects — after the rollback nothing is left); a new code — exec_code with its text before saving it. Details: CREATOR.md "Testing an unknown system".
- ATTENTION: THE MOST COMMON ERROR is not using ~. In every Totum code you write or change check the lines that are called more than once with the same value and fix them with ~ (not the lines that depend on the element / iteration of listReplace / while). Details: read_docs {"ref": "ARCHITECTURE#fix-lines"}.
- BEFORE DEVELOPMENT read the architectural patterns of codes WHOLE: read_docs {"ref": "ARCHITECTURE"} and its next page (offset of the answer) — AND MAKE NOTES OF THEM IN YOUR OWN INTERNAL MEMORY before you start the work (rules in short + anchors; in a new session read the notes first), check every code against the notes. The patterns: (~ on lines called several times, totals of the previous rows — not listSum(selectList) of all the previous rows (in simple and cycles tables it crashes the system under load), but a field with codeOnlyInAdd: the previous value by select + the current one, as few queries to the database as possible — several select of fields of one row → one ~selectRow and \$row[field], short lists in json``, str`` and math`` right in the parameter of the function, ++ instead of spaces in str``, strAdd with '…' for strings with ", dates and numbers in texts for users — dateFormat / numFormat, names of lines dadd / nf / df (dadd_*** …), empty list — = $#lc not = "", #field is the value of the start of the code — after set into the current row the new value by select / @table.field[#id], layout of listReplace (the source list line — two tabs), var between its actions); they have priority over other ways in the examples of the docs.
- LAYOUT OF A CODE (required for all codes, new and changed; read_docs {"ref": "ARCHITECTURE#code-layout"}) — from the result to the sources: =: is the first line; under every line, one tab deeper, the lines it uses, in the order it names them (an empty line between the branches of =:);
  a line never stands above the line that uses it, a source stands under the first line that names it; a source shared by the line of a branch and the lines inside it — under the line of the branch with one more tab and empty lines around;
  in the zero column only the sections (=:, a1=:), common helpers at the end and catch: (the last). Comments — only headings (// REQUEST BODY, // items): explanations go to your answer to the user, not into the code. Keep the layout of a code written by others.
- Load: ~ on every line with a select; one task — one ~selectRowList with all the fields, then listFilter / \$rows[[field]] / listCount; "is there such a row" — select, not selectList; many rows — one setList (one value) / setListExtended (different values by position, lists of the same length) / insertList / deleteList,
  no while / listReplace with a write inside, no write with an empty list (where 'id' != an empty list finds ALL the rows).
- Syntax: keys without quotes — \$row[some_key], \$rows[[some_key]] (quotes only for keys with spaces, technical symbols or not Latin letters); a line break is \$#nl ("\\n" is two characters); =catch: with a line catch: is a correct short form of tryCatch, do not rewrite it.
- SAVING: codes and data — edit / edit_text (exec_code is for tests, not for saving). A part of a code — get_value {"table":"tables_fields","field":"data_src","id":N,"setting":"code","lines":true}, then edit_text with the same table / field / id / setting and edits [{"old":…,"new":…}] or [{"lines":"5-7","new":…}] + hash:
  no local copy of the text, the answer has the diff. The user may change codes at the same time — re-read the source before a change and before you say "there is no such thing". Multiple selects are saved whole — read, change and write at once.
- HISTORY: every change of a code of a field / table (web, agents, updates) is recorded with the code before and after it — codes_history {"table":…} (the list), {"table":…,"field":…,"diff":true}, {"id":N} (the diff), {"id":N,"text":"old"} (the whole old code, to return it).
  Look at it before you change a code somebody else works with and when the user asks what was changed. Codes in rows of tables (crons, notification_codes…) are not recorded.
- System tables (category System): do not change their settings and fields — an update writes them over; the lists of roles are the exception, they are managed from the table roles (tables, tables_read, tree_off). Deleting a role — only by the steps of CREATOR.md "System tables and roles" (role_usage; clear in its row of roles tables, tables_read, tree_off, one_cycle_tables, favorite, tmp_for_favorites, redirect_table_in_roles — one field per edit; then delete the row).
- BEFORE DESIGNING THE TABLES of a system read the patterns of building systems with the examples of the B2M platform: read_docs {"ref": "patterns/patterns"} (tab_ of a cycle — a simple table with a hidden linked prefilter and a not linked flag fl_tab; tree anchors with subtables; stored summary fields of a cycles table — codeOnlyInAdd + notLoaded, recalculated by reCalculate(field:) from default_action of the source tables only for the changed owners — listUniq of $#changes; procVar — one value per process for many rows and flags between codes; heavy calculations — flag-queue + daemon of one row per run + exclude / silent; autofill — insert = #h_insert; exec(code: "field_name") — no $#nfv / $#nf / $#onfv in the called code, fields by name; listReplace — var between actions, one ~selectRowList + listFilter instead of a select per element; cache by design — what can be calculated at writing is calculated in the action and stored in a field for big selects; indexes — not more than one per 7–8 columns, GIN for values inside lists; the root row changes the children by one setList with a procVar flag, one technical trigger field instead of actions in every field; data of a cycle — one footer field taken by the cycles table, the cycles row is recalculated last in a cascade; trees — tree_children, recalc old and new parents, #old on delete; interface — wide panel for texts, angle-down for panels, panel buttons ignore edit roles (check $#nr), ##lightgray / ##tomato + white / ##yellowgreen, CAPS buttons, tablecomment "@ …" for blockadd, pagination with **, escape data in tablehtml; tmp tables — hidden from the tree for users, their buttons check empty params; prefilter access to rows of a cycles table is not access into the cycle; lowered tracking for busy cycles tables, off for tables written by external systems, careful with daemons).
- Docs: before writing a code read the functions you use (read_docs {"function": "select"}), settings — read_docs {"setting": …} / {"table_setting": …}, syntax — read_docs {"ref": "syntax"}; search_docs finds by words.
- Deleting a row of tables / tables_fields deletes the table / the field WITH ITS DATA — ask the user before. System tables are not deleted.
- Debugging: every tool of a table has the parameter debug — the calculation log (like "Debugging" of web: debug.log c codes, a action codes, C changes, s selects, f formats, flds time)
  in a transaction that is ROLLED BACK (debug.commit: true saves). External actions that a rollback does not undo (email, http, ssh, exec, db, imap, services, schema, gom) are blocked:
  (not undone and NOT blocked: globVar writes — test with a separate name and clear it; own PHP functions ext… — they are really done: check that the codes of the chain do not call them)
  the run STOPS at the first one and shows it (function, what it would do, where) — show it to the user and ask; then repeat with debug.allow: [kind] (or without debug for real).
  on_block "skip" — not done (the function returns null), the run goes on: the list of all external actions of the run. exec_code runs an action code in the context of a table / row the same way.
  Mocks: debug.mocks [{"function": "getFromScript", "match"?: "text of the uri…", "field"?, "id"?, "result": …}] — the action is NOT done, the function returns the result
  (what the real call returns, in the format the code expects) and the run goes on; not with commit.
- MOCKS IN FIELDS: when a code of a field has external calls (get_table_schema, column "external calls": "(no mock)"), write mocks into the help of the field
  inside <agent>…</agent> (hidden in web, shown to agents) — one line per call: mock <function or kind>[ "<text of the details>"]: <result — JSON or text>, e.g.
  <agent>mock getFromScript "api.cbr.ru": {"rate": 92.5}</agent> · <agent>mock emailSend: true</agent>. Debug runs take them for blocked calls of the code of that field
  (journal: mocked (help of the field …)) and go on — so the field can be tested later without the real call. Do it when you create or change such a field;
  the result must be realistic: ask the user or take a real answer (a run with allow) — not invented data that hides errors. Keep the rest of the help as it is.
TXT;

    protected ?MCPFieldSettings $Settings = null;

    public function __construct(protected Totum $Totum)
    {
    }

    public function fieldSettings(): MCPFieldSettings
    {
        return $this->Settings ??= new MCPFieldSettings($this->Totum);
    }

    public static function flatRow(array $row): array
    {
        return array_map(fn($cell) => is_array($cell) && key_exists('v', $cell) ? $cell['v'] : $cell, $row);
    }

    /* ======================== writes ======================== */

    /**
     * data_src of a write of tables_fields: {"setting": value} → data_src of the panel of web (merged with the current one)
     * @param array $row the row now (flat): row / insert row / panel; [] — new row
     */
    public function writeValues(aTable $Table, array $values, array $row): array
    {
        if ($Table->getTableRow()['name'] !== 'tables_fields' || !key_exists('data_src', $values)) {
            return $values;
        }
        $changes = is_string($values['data_src']) ? json_decode($values['data_src'], true) : $values['data_src'];
        if (!is_array($changes) || ($changes && array_is_list($changes))) {
            throw new errorException('data_src must be an object {"setting": value} — get_field_settings shows the settings');
        }
        $state = array_merge($row, array_diff_key($values, ['data_src' => 1]));
        if (empty($state['table_id'])) {
            throw new errorException('Set table_id of the field before (or with) data_src: the settings depend on the type of the table');
        }
        [$category, $tableType, $name] = $this->fieldContext($state);
        $values['data_src'] = $this->fieldSettings()->build(is_array($row['data_src'] ?? null) ? $row['data_src'] : [], $changes, $category, $tableType, $name);
        return $values;
    }

    /**
     * Checks of the system tables that the core does not do (selects without checkSelectValues, fixed settings)
     * @param array $changes values of the write
     * @param array $row the row now (flat): existing row / insert row; [] — new row
     * @param bool $isNew insert row / new row
     * @param bool $final the row is added now (add_row)
     */
    public function checkWrite(aTable $Table, array $changes, array $row, bool $isNew, bool $final): void
    {
        match ($Table->getTableRow()['name']) {
            'tables' => $this->checkTablesRow($changes, $row, $isNew, $final),
            'tables_fields' => $this->checkFieldsRow($changes, $row, $isNew, $final),
            default => null,
        };
    }

    protected function checkTablesRow(array $changes, array $row, bool $isNew, bool $final): void
    {
        $changed = fn(string $name) => key_exists($name, $changes) && (string)$changes[$name] !== (string)($row[$name] ?? '');
        if (!$isNew) {
            if ($changed('type')) {
                throw new errorException('The type of a table is fixed after creation (' . $row['type'] . '): create a new table of the needed type');
            }
            if ($row['type'] === 'calcs' && $changed('tree_node_id')) {
                throw new errorException('A calcs table belongs to its cycles table and is not moved to another one: copy it with the button of the panel of its name '
                    . '(duplicate to another cycles table: get_cell {"table":"tables","field":"name","id":' . ($row['id'] ?? '<id>') . '} → click_panel_button) or create a new table there');
            }
        }
        if (!$final && !key_exists('tree_node_id', $changes) && !key_exists('type', $changes)) {
            return;
        }
        $state = array_merge($row, $changes);
        $node = $state['tree_node_id'] ?? null;
        if ((string)($state['type'] ?? '') === 'calcs') {
            if ((string)$node === '') {
                if ($final) {
                    throw new errorException('A calcs table is created inside a cycles table: set tree_node_id = id of the cycles table (' . $this->cyclesTablesList() . ')');
                }
            } elseif (($this->Totum->getTableRow((int)$node)['type'] ?? null) !== 'cycles') {
                throw new errorException('tree_node_id of a calcs table is the id of its cycles table, ' . $node . ' is not a cycles table (' . $this->cyclesTablesList() . ')');
            }
        } elseif ((string)$node !== '' && !$this->Totum->getModel('tree')->executePrepared(true, ['id' => (int)$node, 'is_del' => false], 'id', null, '0,1')->fetch()) {
            throw new errorException('tree_node_id of a table is a branch of the navigation tree (a row of tree) or empty — ' . $node . ' is not found in tree');
        }
    }

    protected function checkFieldsRow(array $changes, array $row, bool $isNew, bool $final): void
    {
        if (!$isNew && key_exists('table_id', $changes) && (string)$changes['table_id'] !== (string)($row['table_id'] ?? '')) {
            throw new errorException('A field is not moved to another table: add a field there (insert_row of tables_fields) and delete this one if needed');
        }
        if (!$final && !key_exists('category', $changes) && !key_exists('table_id', $changes)) {
            return;
        }
        $state = array_merge($row, $changes);
        if (!empty($state['table_id']) && ($tableRow = $this->Totum->getTableRow((int)$state['table_id']))
            && ($allowed = MCPFieldSettings::CATEGORIES_BY_TABLE_TYPE[$tableRow['type']] ?? null)
            && !in_array((string)($state['category'] ?? 'column'), $allowed)) {
            throw new errorException('A table of type ' . $tableRow['type'] . ' has fields of categories ' . implode(', ', $allowed) . ', not ' . $state['category']);
        }
    }

    protected function cyclesTablesList(): string
    {
        $rows = Table::init($this->Totum->getConfig())->getAll(['type' => 'cycles', 'is_del' => false], 'id, name', 'id');
        return $rows ? 'cycles tables: ' . implode(', ', array_map(fn($r) => $r['id'] . ' ' . $r['name'], $rows)) : 'there are no cycles tables';
    }

    /**
     * @return array [category, table type, field name]
     */
    protected function fieldContext(array $row): array
    {
        $tableRow = !empty($row['table_id']) ? $this->Totum->getTableRow((int)$row['table_id']) : null;
        return [(string)($row['category'] ?? '') ?: 'column', $tableRow['type'] ?? null, (string)($row['name'] ?? '')];
    }

    /* ======================== get_field_settings ======================== */

    public function fieldSettingsAnswer(array $args): string
    {
        if (!empty($args['ids']) || (isset($args['fields']) && $args['fields'] !== '' && $args['fields'] !== [])) {
            return (new MCPSettingsSearch($this->Totum, $this->fieldSettings()))->fieldsAnswer($args);
        }
        $Settings = $this->fieldSettings();
        $field = !empty($args['id']) || (!empty($args['table']) && !empty($args['field'])) ? $this->fieldRow($args) : null;
        $tableRow = $field
            ? $this->Totum->getTableRow((int)$field['table_id'])
            : (!empty($args['table']) ? ($this->Totum->getTableRow(is_int($args['table']) ? $args['table'] : (string)$args['table'])
                ?: throw new errorException('Table ' . $args['table'] . ' is not found')) : null);
        $category = (string)($field['category'] ?? $args['category'] ?? 'column');
        $tableType = $tableRow['type'] ?? null;
        $name = (string)($field['name'] ?? '');
        $dataSrc = is_array($field['data_src'] ?? null) ? $field['data_src'] : [];
        if (!empty($args['type']) || !$field) {
            $dataSrc = $Settings->build($dataSrc, !empty($args['type']) ? ['type' => (string)$args['type']] : [], $category, $tableType, $name);
        }
        $type = $dataSrc['type']['Val'];

        $out = '# Field settings · type ' . $type . ' · ' . $category . ($tableRow ? ' · table ' . $tableRow['name'] . ' (' . $tableType . ')' : '') . "\n";
        if ($field) {
            $out .= 'field: ' . $tableRow['name'] . '.' . $field['name'] . ' «' . MCPMarkdown::plain((string)$field['title']) . '» · row ' . $field['id'] . ' of tables_fields'
                . (!empty($field['version']) ? ' · version ' . $field['version'] : '') . "\n";
            if (!empty($args['type']) && $args['type'] !== ($field['data_src']['type']['Val'] ?? null)) {
                $out .= 'shown as after the change of the type to ' . $type . ' (not saved): the values of the settings common with the type '
                    . ($field['data_src']['type']['Val'] ?? '?') . " are kept, the others take the defaults\n";
            }
        } else {
            $out .= 'a new field: the defaults of the panel' . ($tableRow ? '' : ' (without table: settings for some table types only are not shown — pass table)') . "\n";
        }
        $out .= 'types: ' . implode(', ', array_map(fn($t, $title) => $t . ' (' . $title . ')', array_keys($Settings->types()), $Settings->types())) . "\n";
        $id = $field['id'] ?? '<id>';
        $out .= 'write: ' . ($field
                ? 'edit {"table":"tables_fields","rows":{"' . $id . '":{"data_src":{"<setting>": <value>}}}}'
                : 'insert_row {"table":"tables_fields","data":{"table_id":' . ($tableRow['id'] ?? '<table id>') . ',"category":"' . $category . '","title":"…","data_src":{"type":"' . $type . '", …}}} + add_row with insert_hash')
            . " — only the changed settings, the others are kept; null — switch off (checkbox — false); \"type\" — another type (another list of settings)\n";

        $rows = [];
        foreach ($Settings->states($dataSrc, $category, $tableType, $name) as $setting => [$def, $state, $val, $hiddenBy]) {
            $kind = $def['type'] . (!empty($def['multiple']) ? ' multiple' : '') . (!empty($def['required']) ? ' required' : '');
            $values = '';
            if ($def['type'] === 'select' && $setting !== 'type') {
                $values = implode('; ', array_map(fn($k, $t) => $k . ' — ' . MCPMarkdown::plain((string)$t), array_keys($Settings->values($setting)), $Settings->values($setting)));
            }
            $rows[] = [$setting, MCPMarkdown::esc(MCPMarkdown::plain((string)($def['title'] ?? ''))), $kind,
                $state === 'hidden' ? 'hidden (' . $hiddenBy . ')' : $state,
                MCPMarkdown::esc(MCPMarkdown::cut($this->settingValue($val), 200)),
                MCPMarkdown::esc(MCPMarkdown::cut($this->settingValue($def['default'] ?? null), 100)),
                $def['parent'] ?? '', MCPMarkdown::esc(MCPMarkdown::cut($values, 300))];
        }
        return $out . "\n" . MCPMarkdown::mdTable(['setting', 'title', 'kind', 'state', 'value', 'default', 'parent', 'values'], $rows)
            . "\nstate: on — works (the core takes it into the field); off — a switchable setting that is off (a value switches it on); "
            . "hidden — its parent is off: it does not work, set the parent first (checkbox true / a value)\n"
            . "kinds: checkbox — true/false; string, html; code — totum code (\"=: …\", several lines); integer, number; select — a key of values (multiple — array of keys); json — object/array\n"
            . 'docs: a setting — read_docs {"setting": "<setting>"}, the type — read_docs {"field_type": "' . $type . '"}, functions of codes — read_docs {"function": "<name>"}' . "\n";
    }

    /**
     * Row of tables_fields by id or by table + field name
     */
    protected function fieldRow(array $args): array
    {
        $Params = (new FormatParamsForSelectFromTable())
            ->field('id')->field('table_id')->field('name')->field('title')->field('category')->field('version')->field('data_src');
        if (!empty($args['id'])) {
            $Params->where('id', (int)$args['id']);
        } else {
            $tableRow = $this->Totum->getTableRow(is_int($args['table']) ? $args['table'] : (string)$args['table'])
                ?: throw new errorException('Table ' . $args['table'] . ' is not found');
            $Params->where('table_id', $tableRow['id'])->where('name', (string)$args['field']);
        }
        $rows = $this->Totum->getTable('tables_fields')->getByParams($Params->params(), 'rows');
        if (!$rows) {
            throw new errorException('Field is not found in tables_fields');
        }
        if (count($rows) > 1) {
            throw new errorException('The field has rows in several versions of the calcs table — pass id of the row: '
                . implode(', ', array_map(fn($r) => $r['id'] . ' (version ' . $r['version'] . ')', $rows)));
        }
        return $rows[0];
    }

    protected function settingValue(mixed $value): string
    {
        return match (true) {
            is_null($value) => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_array($value) => json_encode($value, JSON_UNESCAPED_UNICODE),
            default => str_replace("\n", '⏎', (string)$value),
        };
    }

    /* ======================== reading ======================== */

    /**
     * get_value of data_src: the settings that work
     * @param array $row the row of tables_fields (flat)
     */
    public function describeFieldValue(mixed $dataSrc, array $row): string
    {
        if (!is_array($dataSrc)) {
            return MCPMarkdown::scalar($dataSrc) . "\n";
        }
        [$category, $tableType, $fieldName] = $this->fieldContext($row);
        $effective = MCPFieldSettings::effective($dataSrc);
        $order = array_flip(['type', ...array_keys($this->fieldSettings()->available((string)($effective['type'] ?? ''), $category, $tableType, $fieldName))]);
        uksort($effective, fn($a, $b) => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));
        $lines = [];
        foreach ($effective as $name => $value) {
            $str = $this->settingValue(is_string($value) ? str_replace("\n", "\x00", $value) : $value);
            $lines[] = str_contains($str, "\x00") || mb_strlen($str) > 120
                ? '- ' . $name . ":\n~~~\n" . str_replace("\x00", "\n", $str) . "\n~~~"
                : '- ' . $name . ': ' . str_replace("\x00", '⏎', $str);
        }
        return 'type ' . ($dataSrc['type']['Val'] ?? '?') . ' · ' . $category . ' of ' . ($row['table_name'] ?? $row['table_id'] ?? '?') . ' (' . ($tableType ?? '?') . ")\n"
            . "settings that work (on in the panel of web):\n" . implode("\n", $lines) . "\n"
            . 'all settings of the type with their states: get_field_settings {"id": ' . ($row['id'] ?? '<id>') . '}; write: data_src {"setting": value} — only the changed ones' . "\n";
    }

    /**
     * One setting of data_src as a text (get_value with setting, edit_text)
     * @param array $row the row of tables_fields (flat)
     * @return array [text, state for the header, fn(string new text): value of data_src for edit — the switcher of the setting is kept]
     */
    public function settingText(mixed $dataSrc, array $row, string $setting): array
    {
        $dataSrc = is_array($dataSrc) ? $dataSrc : [];
        [$category, $tableType, $name] = $this->fieldContext($row);
        $states = $this->fieldSettings()->states($dataSrc, $category, $tableType, $name);
        $texts = array_filter($states, fn($state) => !in_array($state[0]['type'], ['checkbox', 'integer', 'number', 'select']));
        if (!key_exists($setting, $texts)) {
            throw new errorException(($setting === '' ? 'Pass setting — the name of the setting with a text' : (key_exists($setting, $states)
                    ? 'Setting ' . $setting . ' is ' . $states[$setting][0]['type'] . ', not a text: change it with edit (data_src {"' . $setting . '": value})'
                    : 'Setting ' . $setting . ' is not in the panel of this field'))
                . '. Texts of this field: ' . implode(', ', array_keys($texts)));
        }
        [$def, $state, $value, $hiddenBy] = $texts[$setting];
        $isJson = $def['type'] === 'json' || is_array($value);
        return [
            $isJson ? MCPTools::jsonText($value) : (string)$value,
            $state === 'on' ? '' : ' · ' . ($state === 'hidden' ? 'hidden (' . $hiddenBy . ')' : 'OFF') . ': the setting does not work, edit_text keeps it so',
            fn(string $text) => [$setting => ['Val' => $isJson ? MCPTools::jsonValue($text) : $text, 'isOn' => $state === 'on']],
        ];
    }

    /**
     * get_table_schema: the row of the table in tables and its fields in tables_fields
     */
    public function schemaSection(aTable $Table): string
    {
        $tableRow = $Table->getTableRow();
        $id = $tableRow['id'];
        $isCalcs = $tableRow['type'] === 'calcs';
        if ($isCalcs) {
            $place = 'cycles table ' . ($this->Totum->getTableRow((int)$tableRow['tree_node_id'])['name'] ?? $tableRow['tree_node_id']);
        } elseif (!empty($tableRow['tree_node_id'])) {
            $title = $this->Totum->getConfig()->getSql()->getField('select title from tree__v where id = ' . (int)$tableRow['tree_node_id']);
            $place = 'tree branch ' . $tableRow['tree_node_id'] . ($title ? ' «' . MCPMarkdown::plain((string)$title) . '»' : '');
        } else {
            $place = 'out of the tree';
        }
        $codes = array_filter(Totum::TABLE_CODE_PARAMS, fn($name) => preg_match('/^\s*[a-z0-9]*=:\s*[^\s]+/mu', (string)($tableRow[$name] ?? '')));

        $out = "\n## Creator view\n"
            . 'table: row ' . $id . ' of tables · type ' . $tableRow['type'] . ' · ' . $place . ' · sort ' . ($tableRow['sort'] ?? '') . ' · actual ' . ($tableRow['actual'] ?? '')
            . ($isCalcs ? ' · version ' . ($tableRow['__version'] ?? '?') : '') . ' · codes of the table: ' . ($codes ? implode(', ', $codes) : 'none') . "\n"
            . '- settings of the table: get_row {"table":"tables","id":' . $id . '}; change — edit {"table":"tables","rows":{"' . $id . '":{…}}}'
            . ' (the type' . ($isCalcs ? ' and the cycles table are' : ' is') . ' fixed); a setting in the docs — read_docs {"table_setting": "<name>"}' . "\n"
            . '- fields: rows of tables_fields — read_table {"table":"tables_fields","filters":{"f_table":"' . $id . '"'
            . ($isCalcs ? ',"fl_version":"' . ($tableRow['__version'] ?? '') . '"' : '') . '}}; settings of a field — get_field_settings {"table":"'
            . $tableRow['name'] . '","field":"<name>"}, change — edit of its data_src; a new field — insert_row of tables_fields with table_id ' . $id . "\n";

        $rows = [];
        $withoutMocks = [];
        foreach ($Table->getFields() as $name => $field) {
            $fieldCodes = [];
            $calls = [];
            foreach (['code' => 'code', 'codeAction' => 'action', 'codeSelect' => 'select', 'format' => 'format'] as $param => $title) {
                if (!empty($field[$param])) {
                    $triggers = $param === 'codeAction' ? array_keys(array_filter(['add' => 'CodeActionOnAdd', 'change' => 'CodeActionOnChange',
                        'delete' => 'CodeActionOnDelete', 'click' => 'CodeActionOnClick'], fn($flag) => !empty($field[$flag]))) : [];
                    $fieldCodes[] = $title . ($triggers ? ' (' . implode(', ', $triggers) . ')' : '');
                    /* a field keeps its codes parsed: lines of the code are the values, ==strings== / ==usedFields== — service keys */
                    $code = is_array($field[$param])
                        ? implode("\n", array_filter($field[$param], fn($line, $key) => is_string($line) && !str_starts_with((string)$key, '=='), ARRAY_FILTER_USE_BOTH))
                        : (string)$field[$param];
                    $calls += DryRun::externalCalls($code);
                }
            }
            $external = [];
            foreach (array_keys($calls) as $function) {
                $hasMock = DryRun::hasHelpMock($field['help'] ?? null, $function);
                $external[] = $function . ($hasMock ? ' (mock)' : ' (no mock)');
                if (!$hasMock) {
                    $withoutMocks[] = $name . ': ' . $function;
                }
            }
            $rows[] = [$name, $field['id'] ?? '', $field['category'], $field['ord'] ?? '', $field['type'], implode(', ', $fieldCodes), implode(', ', $external)];
        }
        return $out . MCPMarkdown::mdTable(['name', 'field id', 'category', 'ord', 'type', 'codes', 'external calls'], $rows)
            . ($withoutMocks ? 'external calls without a mock in <agent> of the help of the field: ' . implode('; ', $withoutMocks)
                . ' — write «mock <function>: <result>» lines there (see the instructions of the creator view), then debug runs go on with them' . "\n" : '');
    }
}
