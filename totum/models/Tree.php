<?php
/**
 * Created by PhpStorm.
 * User: tatiana
 * Date: 11.10.16
 * Time: 11:26
 */

namespace totum\models;

use totum\common\Model;
use totum\common\User;
use totum\config\Conf;

class Tree extends Model
{

    /**
     * @var mixed|string|Model
     */
    private $treeVModel;

    public function insertPrepared($vars, $returning = 'idFieldName', $ignore = false, $cacheIt = true)
    {
        $id = parent::insertPrepared($vars, $returning, $ignore, $cacheIt);
        if ($id) {
            $this->update(['title' => $vars['title']], ['id' => $id]);
        }
        return $id;
    }


    public function update($params, $where, $oldRow = null): int
    {
        $r = $params ? parent::update($params, $where, $oldRow) : 0;
        if (array_key_exists('parent_id', $params) || empty($oldRow['top']['v'])) {
            $treeVModel = $this->treeVModel ?? $this->treeVModel = (new Model(
                    $this->Sql,
                    Conf::getTableNameByModel(TreeV::class),
                    $this->Lang,
                    null,
                    true
                ));

            foreach ($this->getColumn('id') as $id) {
                $params = [];
                $where = ['id' => $id];
                $treeVRow = $treeVModel->executePrepared(true, $where, 'top')->fetch();
                $params['top'] = json_encode(['v' => $treeVRow['top'] ? (string)$treeVRow['top'] : null],
                    JSON_UNESCAPED_UNICODE);
                parent::update($params, $where, null);
            }
        }
        return $r;
    }

    public function getBranchesByTables($branchId = null, ?array $tables = null, ?array $roles = null, $onlyBranch = false)
    {
        if (empty($roles)){
            return [];
        }
        if (empty($tables)) {
            $tables = [0];
        }

        $quotedTables = implode(
            ',',
            $this->Sql->quote($tables)
        );

            foreach ($roles as &$role) {
                $role = $this->Sql->quote(strval($role));
            }
            unset($role);
            $roles = implode(',', $roles);
            $rolesSql = <<<SQL
 UNION 
    SELECT parent_id, id, title, ord, top, default_table, type, icon, link
    FROM tree__v
    WHERE is_del = false AND type='link' AND (ARRAY(SELECT * FROM   jsonb_array_elements_text(roles::jsonb) elem ) && ARRAY[{$roles}] OR roles='[]')
SQL;
        $anchorsSql = <<<SQL
 UNION 
    SELECT parent_id, id, title, ord, top, default_table, type, icon, link
    FROM tree__v
    WHERE is_del = false AND type='anchor' AND (ARRAY(SELECT * FROM   jsonb_array_elements_text(roles::jsonb) elem ) && ARRAY[{$roles}] OR roles='[]') AND default_table IN (
       select id from tables where (ARRAY(SELECT * FROM   jsonb_array_elements_text(edit_roles->'v') ) && ARRAY[{$roles}]::text[]) OR (ARRAY(SELECT * FROM   jsonb_array_elements_text(read_roles->'v') ) && ARRAY[{$roles}]::text[])
    ) 
SQL;

        $parent = '(parent_id is null ' . ($branchId ? ' OR top=' . $branchId : '') . ')';
        if($branchId && $onlyBranch){
            $parent = '(top=' . $branchId.')';
        }

        $r = $this->Sql->getAll($q = 'WITH RECURSIVE r AS (
    SELECT parent_id, id, title, ord, top, default_table, type, icon, link
    FROM tree__v
    WHERE is_del = false AND id IN (select (tree_node_id->>\'v\')::integer from tables where type->>\'v\'!=\'calcs\' AND id in (' . $quotedTables . '))
   ' . $rolesSql . '
   ' . $anchorsSql . '
    UNION 
    SELECT tree__v.parent_id, tree__v.id, tree__v.title, tree__v.ord, tree__v.top, tree__v.default_table, tree__v.type, tree__v.icon, tree__v.link
    FROM tree__v JOIN r ON tree__v.id = r.parent_id
    )
    select * FROM r where top!=0 AND '.$parent.' order by ord');
        return $r;
    }

    /**
     * Shortcuts (tree rows of the anchor type) which are available to the user.
     * In users.favorite and tree.default_table a shortcut is stored as the negative id of its tree row
     *
     * @param array $ids stored values; those that are not shortcuts are skipped
     * @return array [tree id => row]
     */
    public function getAnchorsByStoredIds(array $ids, User $User): array
    {
        $anchorIds = [];
        foreach ($ids as $id) {
            if (is_numeric($id) && (int)$id < 0) {
                $anchorIds[] = -(int)$id;
            }
        }
        if (!$anchorIds) {
            return [];
        }

        $anchors = [];
        foreach ($this->Sql->getAll('SELECT id, title, icon, ord, top, default_table, roles FROM tree__v
    WHERE is_del = false AND type=\'anchor\' AND id IN (' . implode(',', array_unique($anchorIds)) . ') order by ord') as $row) {
            if (!$row['default_table'] || !$User->isTableInAccess($row['default_table'])) {
                continue;
            }
            $roles = json_decode($row['roles'] ?? '[]', true) ?: [];
            if ($roles && !$User->isCreator() && !array_intersect($roles, $User->getRoles())) {
                continue;
            }
            $anchors[(int)$row['id']] = $row;
        }
        return $anchors;
    }

    public function getBranchesForCreator($branchId = null, $onlyBranch = false)
    {

        $parent = '(parent_id is null ' . ($branchId ? ' OR top=' . $branchId : '') . ')';
        if($branchId && $onlyBranch){
            $parent = '(top=' . $branchId.')';
        }
        return $this->Sql->getAll('WITH RECURSIVE r AS (
    SELECT parent_id, id, title, ord, top,default_table, type, icon,link
    FROM tree__v
    UNION 
    SELECT parent_id, id, title, ord, top, default_table, type, icon,link
    FROM tree__v
    WHERE type=\'link\'
    UNION 
    SELECT tree__v.parent_id, tree__v.id, tree__v.title, tree__v.ord, tree__v.top,tree__v.default_table, tree__v.type, tree__v.icon, tree__v.link
    FROM tree__v JOIN r ON tree__v.id = r.parent_id 
    
    )
    select * FROM r where top!=0 AND '.$parent.' order by ord');
    }

}
