<?php
/**
 * Created by PhpStorm.
 * User: tatiana
 * Date: 05.12.17
 * Time: 13:08
 */

namespace totum\common\logs;

use totum\common\Model;
use totum\common\Totum;

class ActionsLog
{
    protected const TABLE_NAME = '_log';
    /**
     * @var Totum
     */
    protected $Totum;
    /**
     * @var Model
     */
    private $model;

    public function __construct(Totum $Totum)
    {
        $this->model = $Totum->getModel(static::TABLE_NAME, true);
        $this->Totum = $Totum;
    }

    public function add($tableid, $cycleid, $rowid, array $fields)
    {
        $model = static::getModel();
        foreach ($fields as $k => $v) {
            $model->insertPrepared(
                [
                    'tableid' => $tableid,
                    'cycleid' => $cycleid ?? 0,
                    'rowid' => $rowid ?? 0,
                    'field' => $k,
                    'v' => static::getVar($v[0]),
                    'modify_text' => static::getVar($v[1]),
                    'action' => 1,
                    'userid' => $this->Totum->getUser()->getId()
                ],
                false
            );
        }
    }

    public function innerLog($tableid, $cycleid, $rowid, $fieldName, $fieldComment, $fieldValue)
    {
        $model = static::getModel();
        $model->insertPrepared(
            [
                'tableid' => $tableid,
                'cycleid' => $cycleid ?? 0,
                'rowid' => $rowid ?? 0,
                'field' => $fieldName,
                'v' => static::getVar($fieldValue),
                'modify_text' => $fieldComment,
                'action' => 6,
                'userid' => $this->Totum->getUser()->getId()
            ],
            false
        );
    }

    public function modify($tableid, $cycleid, $rowid, array $fields)
    {
        $model = static::getModel();
        foreach ($fields as $k => $v) {
            $model->insertPrepared(
                [
                    'tableid' => $tableid,
                    'cycleid' => $cycleid ?? 0,
                    'rowid' => $rowid ?? 0,
                    'field' => $k,
                    'v' => static::getVar($v[0]),
                    'modify_text' => static::getVar($v[1]),
                    'action' => 2,
                    'userid' => $this->Totum->getUser()->getId()
                ],
                false
            );
        }
    }

    public function clear($tableid, $cycleid, $rowid, array $fields)
    {
        $model = static::getModel();
        foreach ($fields as $k => $v) {
            $model->insertPrepared(
                [
                    'tableid' => $tableid,
                    'cycleid' => $cycleid ?? 0,
                    'rowid' => $rowid ?? 0,
                    'field' => $k,
                    'v' => static::getVar($v[0]),
                    'modify_text' => static::getVar($v[1]),
                    'action' => 3,
                    'userid' => $this->Totum->getUser()->getId()
                ],
                false
            );
        }
    }

    public function pin($tableid, $cycleid, $rowid, array $fields)
    {
        $model = static::getModel();
        foreach ($fields as $k => $v) {
            $model->insertPrepared(
                [
                    'tableid' => $tableid,
                    'cycleid' => $cycleid ?? 0,
                    'rowid' => $rowid ?? 0,
                    'field' => $k,
                    'v' => static::getVar($v[0]),
                    'modify_text' => static::getVar($v[1]),
                    'action' => 5,
                    'userid' => $this->Totum->getUser()->getId()
                ],
                false
            );
        }
    }

    public function delete($tableid, $cycleid, $rowid, $logText = null)
    {
        $model = static::getModel();
        $model->insertPrepared(
            [
                'tableid' => $tableid,
                'cycleid' => $cycleid ?? 0,
                'rowid' => $rowid ?? 0,
                'action' => 4,
                'userid' => $this->Totum->getUser()->getId(),
                'modify_text' => $logText
            ],
            false
        );
    }

    public function restore($tableid, $cycleid, $rowid)
    {
        $model = static::getModel();
        $model->insertPrepared(
            [
                'tableid' => $tableid,
                'cycleid' => $cycleid ?? 0,
                'rowid' => $rowid ?? 0,
                'action' => 7,
                'userid' => $this->Totum->getUser()->getId()
            ],
            false
        );
    }

    public function getLogs($tableid, $cycleid, $rowid, $field)
    {
        if (empty($cycleid)) {
            $cycleid = null;
        }

        return $this->getModel()->getAll(
            [
                'tableid' => $tableid,
                'cycleid' => $cycleid ?? 0,
                'rowid' => $rowid ?? 0,
                'field' => $field
            ],
            'v as value, modify_text, action, userid as user_modify, to_char(dt, \'DD.MM.YY HH24:MI\') as dt_modify',
            'dt'
        );
    }

    /**
     * The id (as in getVersions) of the last record of a field in the log, null — there are no records
     */
    public function getLastVersionId($tableid, $cycleid, $rowid, $field): ?string
    {
        return $this->getModel()->getAll(
            ['tableid' => $tableid, 'cycleid' => $cycleid ?: 0, 'rowid' => $rowid ?? 0, 'field' => $field],
            'dt',
            'dt desc',
            '0,1' /* offset, limit */
        )[0]['dt'] ?? null;
    }

    /**
     * The last different values of a text field, the newest first: [{id, dt, userid, v, comment}], comment — the log text of a code that changed the field.
     * The log keeps only the values after the changes
     */
    public function getVersions($tableid, $cycleid, $rowid, $field, int $limit = 20): array
    {
        $versions = [];
        /* a pin, a reset and a log record of a code can repeat the value: some more than the limit are taken */
        foreach ($this->getModel()->getAll(
            [
                'tableid' => $tableid,
                'cycleid' => $cycleid ?: 0,
                'rowid' => $rowid ?? 0,
                'field' => $field
            ],
            'v, modify_text, action, userid, dt',
            'dt desc, ctid desc', /* several changes in one transaction have the same time */
            '0,' . $limit * 2 /* offset, limit */
        ) as $log) {
            $value = (string)$log['v'];
            $comment = (string)$log['modify_text'];
            /* a change by a user has the entered value there */
            if ($comment === $value || mb_strlen($comment) > 100 || str_contains($comment, "\n")) {
                $comment = '';
            }
            $version = ['id' => $log['dt'], 'dt' => $log['dt'], 'userid' => $log['userid'], 'v' => $value, 'comment' => $comment];
            $last = array_key_last($versions);
            if ($last !== null && $versions[$last]['v'] === $value) {
                /* the moment the value appeared */
                $versions[$last] = $version;
            } elseif (count($versions) === $limit) {
                break;
            } else {
                $versions[] = $version;
            }
        }
        return $versions;
    }

    protected function getVar($v)
    {
        if (is_array($v)) {
            $s = json_encode($v, JSON_UNESCAPED_UNICODE);
            return $s;
        } elseif (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        return $v;
    }

    protected function getModel()
    {
        return $this->model;
    }
}
