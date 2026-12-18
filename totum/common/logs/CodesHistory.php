<?php

namespace totum\common\logs;

use totum\common\configs\ConfParent;
use totum\common\Totum;

/**
 * History of the codes of fields (code settings of data_src of tables_fields) and tables (default_action, row_format, table_format, on_duplicate).
 * Every change is a row of the technical db table _codes_history with the code before and after it. The table is not a table of Totum
 * (no access from codes; the code editor of web shows the versions of a code to creators — versions()); it is created by the first record. The rows are written by the models of tables and tables_fields
 * in the transaction of the change: web, agents, codes and updates of schemas, a rollback drops them too.
 */
class CodesHistory
{
    public const TABLE = '_codes_history';
    /* settings of data_src with type code in the panel of the field */
    public const FIELD_CODES = ['code', 'codeSelect', 'codeAction', 'format', 'codeChart', 'treeViewCode', 'selectTableAction'];
    /* source of the changes made by the installation of a new schema: they are not recorded */
    public const INSTALL = 'install';

    protected static ?\WeakMap $sources = null;

    public function __construct(protected Totum $Totum)
    {
    }

    /**
     * What makes the changes when it is not a user: «update <name of the schema>», INSTALL; null — back to the user
     */
    public static function setSource(ConfParent $Config, ?string $source): void
    {
        static::$sources ??= new \WeakMap();
        static::$sources[$Config] = $source;
    }

    public static function getSource(ConfParent $Config): ?string
    {
        return static::$sources[$Config] ?? null;
    }

    public static function isTable(Totum $Totum): bool
    {
        return (bool)$Totum->getConfig()->getSql()->getField("select to_regclass('" . static::TABLE . "') is not null");
    }

    /**
     * The last versions of a code for the web view, the newest first. A version is the code after a change; when all the changes of the code
     * are in the list, the last one is the code before the first of them (without dt). Nothing is recorded — the saved code only.
     *
     * @param int|null $fieldId null — a code of the table $tableId
     * @return array [[id, dt, user, source, on, code], …]
     */
    public function versions(?int $tableId, ?int $fieldId, string $setting, int $limit = 20): array
    {
        if (!in_array($setting, $fieldId ? static::FIELD_CODES : Totum::TABLE_CODE_PARAMS, true) || !($fieldId || $tableId)) {
            return [];
        }
        $Sql = $this->Totum->getConfig()->getSql();
        $rows = !static::isTable($this->Totum) ? [] : $Sql->getAll('select id, dt, user_id, user_login, source, action, code_old, code_new, on_old, on_new from ' . static::TABLE
            . ' where ' . ($fieldId ? 'field_id = ' . $fieldId : 'table_id = ' . $tableId . ' and field_id is null')
            . ' and setting = ' . $Sql->quote($setting) . ' order by id desc limit ' . ($limit + 1));
        $isAll = count($rows) <= $limit;
        $rows = array_slice($rows, 0, $limit);

        $versions = [];
        foreach ($rows as $row) {
            if ($row['action'] !== 'delete') {
                $versions[] = ['id' => (int)$row['id'], 'dt' => $row['dt'], 'user' => $row['user_login'] ?? $row['user_id'], 'source' => $row['source'],
                    'on' => (bool)$row['on_new'], 'code' => (string)$row['code_new']];
            }
        }
        $first = $rows ? $rows[array_key_last($rows)] : null;
        if ($isAll && $first && $first['action'] !== 'add') {
            $versions[] = ['id' => 0, 'dt' => null, 'user' => null, 'source' => null, 'on' => (bool)$first['on_old'], 'code' => (string)$first['code_old']];
        } elseif (!$rows) {
            if ($fieldId) {
                $src = $this->Totum->getModel('tables_fields')->getAll(['id' => $fieldId], 'data_src')[0]['data_src'] ?? null;
                $saved = $src === null ? null : (json_decode((string)$src, true)[$setting] ?? null);
                $code = is_string($saved['Val'] ?? null) ? $saved['Val'] : '';
                $on = !empty($saved['isOn']);
            } else {
                $code = (string)($this->Totum->getModel('tables')->getAll(['id' => $tableId], $setting)[0][$setting] ?? '');
                $on = true;
            }
            if ($code !== '') {
                $versions[] = ['id' => 0, 'dt' => null, 'user' => null, 'source' => null, 'on' => $on, 'code' => $code, 'saved' => true];
            }
        }
        return $versions;
    }

    /**
     * The id of the last change of a code of a table, null — nothing is recorded
     */
    public function lastTableVersionId(int $tableId, string $setting): ?int
    {
        $Sql = $this->Totum->getConfig()->getSql();
        $id = static::isTable($this->Totum) ? $Sql->getField('select id from ' . static::TABLE
            . ' where table_id = ' . $tableId . ' and field_id is null and setting = ' . $Sql->quote($setting) . ' order by id desc limit 1') : null;
        return $id ? (int)$id : null;
    }

    /**
     * The ids of the last changes of the codes of a field: [setting => id]
     */
    public function lastFieldVersionIds(int $fieldId): array
    {
        $rows = static::isTable($this->Totum) ? $this->Totum->getConfig()->getSql()->getAll('select setting, max(id) as id from ' . static::TABLE
            . ' where field_id = ' . $fieldId . ' group by setting') : [];
        return array_map('intval', array_column($rows, 'id', 'setting'));
    }

    /**
     * @param array $field id, table_id, name, version
     * @param array|null $old data_src before the change, null — the field is added
     * @param array|null $new data_src after the change, null — the field is deleted
     */
    public function field(array $field, ?array $old, ?array $new): void
    {
        $codes = [];
        foreach (static::FIELD_CODES as $name) {
            $state = fn(?array $src) => [is_string($src[$name]['Val'] ?? null) ? $src[$name]['Val'] : '', !empty($src[$name]['isOn'])];
            $codes[$name] = [$state($old), $state($new)];
        }
        $this->save((int)$field['table_id'], $field, $codes, static::action($old, $new));
    }

    /**
     * @param array|null $old codes of the row of tables {name: code} before the change, null — the table is added
     * @param array|null $new only the changed ones; null — the table is deleted
     */
    public function table(int $id, string $tableName, ?array $old, ?array $new): void
    {
        $codes = [];
        foreach (Totum::TABLE_CODE_PARAMS as $name) {
            if ($new === null || key_exists($name, $new)) {
                $codes[$name] = [[(string)($old[$name] ?? ''), true], [(string)($new[$name] ?? ''), true]];
            }
        }
        $this->save($id, null, $codes, static::action($old, $new), $tableName);
    }

    protected static function action(?array $old, ?array $new): string
    {
        return $old === null ? 'add' : ($new === null ? 'delete' : 'change');
    }

    /**
     * @param array $codes name => [[code, is on] before, [code, is on] after]
     */
    protected function save(int $tableId, ?array $field, array $codes, string $action, ?string $tableName = null): void
    {
        $source = static::getSource($this->Totum->getConfig());
        if ($source === static::INSTALL) {
            return;
        }
        $rows = [];
        /* nothing or only «=:» */
        $isEmpty = fn($code) => preg_match('/^\s*([a-z0-9_]*\s*=\s*:)?\s*$/i', $code);
        foreach ($codes as $name => [[$old, $oldOn], [$new, $newOn]]) {
            $skip = match ($action) {
                /* the panel gives switched-off defaults to a new field */
                'add' => !$newOn || $isEmpty($new),
                'delete' => $isEmpty($old),
                /* the editors of web change only the line ends */
                default => str_replace("\r\n", "\n", $old) === str_replace("\r\n", "\n", $new) && ($oldOn === $newOn || trim($old) === ''),
            };
            if (!$skip) {
                $rows[] = [$name, $action === 'add' ? null : $old, $action === 'delete' ? null : $new, $action === 'add' ? null : $oldOn, $action === 'delete' ? null : $newOn];
            }
        }
        if (!$rows) {
            return;
        }

        $Sql = $this->Totum->getConfig()->getSql();
        if (!static::isTable($this->Totum)) {
            $this->createTable();
        }
        $User = $this->Totum->getUser();
        $tableName ??= $this->Totum->getTableRow($tableId)['name'] ?? '';
        $stmt = $Sql->getPrepared('insert into ' . static::TABLE
            . ' (dt, user_id, user_login, source, action, table_id, table_name, field_id, field_name, version, setting, code_old, code_new, on_old, on_new)'
            . ' values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($rows as [$name, $old, $new, $oldOn, $newOn]) {
            $Sql->executePrepared($stmt, [
                date('Y-m-d H:i:s'), $User?->getId(), $User?->allData['login'] ?? null, $source ?? ($User?->allData['interface'] ?? null), $action,
                $tableId, $tableName, $field['id'] ?? null, $field['name'] ?? null, $field['version'] ?? null, $name, $old, $new, $oldOn, $newOn
            ]);
        }
    }

    protected function createTable(): void
    {
        $Sql = $this->Totum->getConfig()->getSql();
        /* two first changes at the same time: the second one waits and finds the table */
        $Sql->exec("select pg_advisory_xact_lock(hashtext(current_schema() || '" . static::TABLE . "'))");
        $Sql->exec('create table if not exists ' . static::TABLE . ' (
    id bigserial primary key,
    dt timestamp not null,
    user_id integer,
    user_login text,
    source text,
    action text not null,
    table_id integer not null,
    table_name text,
    field_id integer,
    field_name text,
    version text,
    setting text not null,
    code_old text,
    code_new text,
    on_old boolean,
    on_new boolean
)');
        $Sql->exec('create index if not exists ' . static::TABLE . '_table_field on ' . static::TABLE . ' (table_id, field_id, id)');
    }
}
