<?php

namespace totum\moduls\MCP;

use totum\common\errorException;
use totum\common\logs\CodesHistory;
use totum\common\Totum;

/**
 * codes_history (creator view): the history of the codes of fields and tables written by totum\common\logs\CodesHistory —
 * the list of changes, the diff of a change, the code before / after it
 */
class MCPCodesHistory
{
    public const DEFAULT_LIMIT = 30;
    public const DEFAULT_LIMIT_DIFF = 10;
    public const MAX_LIMIT = 200;

    public function __construct(protected Totum $Totum)
    {
    }

    public function answer(array $args): string
    {
        if (!CodesHistory::isTable($this->Totum)) {
            return "# History of codes\nno changes are recorded yet: the history begins with the first change of a code of a field / table\n";
        }
        return empty($args['id']) ? $this->changes($args) : $this->change((int)$args['id'], $args['text'] ?? null);
    }

    protected function changes(array $args): string
    {
        $Sql = $this->Totum->getConfig()->getSql();
        $where = $what = [];
        if (($args['table'] ?? '') !== '') {
            /* a deleted table is found by its name / id in the history */
            try {
                $row = $this->Totum->getTableRow(ctype_digit((string)$args['table']) ? (int)$args['table'] : (string)$args['table']);
            } catch (errorException) {
                $row = null;
            }
            $where[] = $row ? 'table_id = ' . (int)$row['id']
                : (ctype_digit((string)$args['table']) ? 'table_id = ' . (int)$args['table'] : 'table_name = ' . $Sql->quote((string)$args['table']));
            $what[] = 'table ' . ($row['name'] ?? $args['table']);
        }
        if (($args['field'] ?? '') !== '') {
            $where[] = ctype_digit((string)$args['field']) ? 'field_id = ' . (int)$args['field'] : 'field_name = ' . $Sql->quote((string)$args['field']);
            $what[] = 'field ' . $args['field'];
        }
        if ($settings = array_filter((array)($args['setting'] ?? []), fn($s) => $s !== '')) {
            if ($unknown = array_diff($settings, CodesHistory::FIELD_CODES, Totum::TABLE_CODE_PARAMS)) {
                throw new errorException('setting: ' . implode(', ', $unknown) . ' — the history has the codes of fields: ' . implode(', ', CodesHistory::FIELD_CODES)
                    . '; of tables: ' . implode(', ', Totum::TABLE_CODE_PARAMS));
            }
            $where[] = 'setting in (' . implode(', ', $Sql->quote(array_values($settings))) . ')';
            $what[] = implode(', ', $settings);
        }
        if (($args['user'] ?? '') !== '') {
            $where[] = ctype_digit((string)$args['user']) ? 'user_id = ' . (int)$args['user'] : 'user_login = ' . $Sql->quote((string)$args['user']);
            $what[] = 'user ' . $args['user'];
        }
        foreach (['from' => '>=', 'to' => '<='] as $name => $operator) {
            if (($args[$name] ?? '') !== '') {
                if (!preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', (string)$args[$name]) || !strtotime((string)$args[$name])) {
                    throw new errorException($name . ': a date "Y-m-d" or "Y-m-d H:i"');
                }
                /* «to» a date / a minute — with the whole of it */
                $date = $args[$name] . ($name === 'to' ? [10 => ' 23:59:59', 16 => ':59'][strlen($args[$name])] ?? '' : '');
                $where[] = 'dt ' . $operator . ' ' . $Sql->quote($date);
                $what[] = $name . ' ' . $args[$name];
            }
        }
        if (($args['q'] ?? '') !== '') {
            /* the number of the occurrences is changed: the text is added or removed, not only present in the code */
            $q = $Sql->quote(mb_strtolower((string)$args['q']));
            $cut = fn($f) => "length(lower(coalesce($f, ''))) - length(replace(lower(coalesce($f, '')), $q, ''))";
            $where[] = $cut('code_old') . ' != ' . $cut('code_new');
            $what[] = 'added or removed «' . $args['q'] . '»';
        }
        $where = $where ? ' where ' . implode(' and ', $where) : '';
        $withDiff = !empty($args['diff']);
        $limit = min(max((int)($args['limit'] ?? 0) ?: ($withDiff ? static::DEFAULT_LIMIT_DIFF : static::DEFAULT_LIMIT), 1), static::MAX_LIMIT);
        $offset = max((int)($args['offset'] ?? 0), 0);

        $total = (int)$Sql->getField('select count(*) from ' . CodesHistory::TABLE . $where);
        $out = '# History of codes' . ($what ? ' · ' . implode(' · ', $what) : '') . ' · ' . $total . " change(s), the newest first\n";
        if (!$total) {
            return $out . 'nothing is found; the history begins with ' . ($Sql->getField('select min(dt) from ' . CodesHistory::TABLE) ?: '—')
                . ", earlier changes are not recorded\n";
        }
        $rows = $Sql->getAll('select * from ' . CodesHistory::TABLE . $where . ' order by id desc limit ' . $limit . ' offset ' . $offset);
        $out .= "line: #id · time · user (source) · action · code · lines added / removed; the diff — {\"id\": N}, all the diffs of the page — diff: true\n";
        foreach ($rows as $row) {
            $diff = $this->diff($row, 2);
            $out .= ($withDiff ? "\n## " : '- ') . $this->title($row) . ' · ' . $this->counts($row, $diff) . "\n" . ($withDiff && $diff !== '' ? $this->fence($diff) : '');
        }
        if ($total > $offset + $limit) {
            $out .= "\nnext page: offset " . ($offset + $limit) . "\n";
        }
        return $out;
    }

    protected function change(int $id, ?string $text): string
    {
        $row = $this->Totum->getConfig()->getSql()->get('select * from ' . CodesHistory::TABLE . ' where id = ' . $id)
            ?: throw new errorException('Change ' . $id . ' is not found in the history of codes');
        $out = '# Change of a code ' . $this->title($row) . "\n";
        if ($text !== null) {
            if (!in_array($text, ['old', 'new'])) {
                throw new errorException('text: old — the code before the change, new — after it');
            }
            $code = $row['code_' . $text];
            return $out . ($text === 'old' ? 'before' : 'after') . ' the change' . ($code === null ? ': there was no code (' . $row['action'] . ")\n" : "\n" . $this->fence((string)$code));
        }
        $diff = $this->diff($row, 3);
        return $out . $this->counts($row, $diff) . "\n" . $this->now($row) . "\n" . ($diff !== '' ? $this->fence($diff) : '')
            . 'the whole code before / after — {"id": ' . $id . ', "text": "old"} / "new"; to return it — save the old code with edit (data_src {"' . $row['setting'] . '": …} / the column of tables)' . "\n";
    }

    protected function title(array $row): string
    {
        return '#' . $row['id'] . ' · ' . $row['dt'] . ' · ' . ($row['user_login'] ?? 'user ' . $row['user_id']) . ($row['source'] ? ' (' . $row['source'] . ')' : '')
            . ' · ' . $row['action'] . ' · ' . $row['table_name']
            . ($row['field_id'] ? '.' . $row['field_name'] . ' · ' . $row['setting'] . ' · field id ' . $row['field_id'] . ($row['version'] ? ' · version ' . $row['version'] : '')
                : ' · table code ' . $row['setting'] . ' · table id ' . $row['table_id']);
    }

    /**
     * No code before (add) / after (delete) — only the lines of the code, without the empty line of the missing one
     */
    protected function diff(array $row, int $context): string
    {
        $diff = MCPTextEdit::diff((string)$row['code_old'], (string)$row['code_new'], $context);
        return match (true) {
            (string)$row['code_old'] === '' => preg_replace('/^-\R/m', '', $diff),
            (string)$row['code_new'] === '' => preg_replace('/^\+(\R|\z)/m', '', $diff),
            default => $diff,
        };
    }

    protected function counts(array $row, string $diff): string
    {
        $out = '+' . preg_match_all('/^\+/m', $diff) . ' −' . preg_match_all('/^-/m', $diff);
        if ($row['action'] === 'change' && $row['on_old'] !== $row['on_new']) {
            $out .= $row['on_new'] ? ' · switched on' : ' · switched off';
        }
        return $out;
    }

    /**
     * Is the code now the same as after this change
     */
    protected function now(array $row): string
    {
        if ($row['field_id']) {
            $src = $this->Totum->getModel('tables_fields')->getAll(['id' => (int)$row['field_id']], 'data_src')[0]['data_src'] ?? null;
            $now = $src === null ? null : (json_decode((string)$src, true)[$row['setting']]['Val'] ?? '');
        } else {
            $tableRow = $this->Totum->getModel('tables')->getAll(['id' => (int)$row['table_id']], $row['setting'])[0] ?? null;
            $now = $tableRow === null ? null : (string)$tableRow[$row['setting']];
        }
        $lf = fn($text) => str_replace("\r\n", "\n", (string)$text);
        return 'now: ' . match (true) {
                $now === null => 'the ' . ($row['field_id'] ? 'field' : 'table') . ' is deleted',
                $lf($now) === $lf($row['code_new']) => 'the same code as after this change',
                $lf($now) === $lf($row['code_old']) => 'the code is as before this change',
                default => 'the code was changed later',
            };
    }

    protected function fence(string $text): string
    {
        return "~~~\n" . rtrim($text, "\n") . "\n~~~\n";
    }
}
