# CREATOR.md — creator view of MCP (admin layer)

Field settings, table settings and functions in detail — the documentation [docs/DOCS.md](docs/DOCS.md) (server: `https://<host>/docs/DOCS.md`):
field settings `fields#fields-settings-<name>`, field types `fields#type-<type>`, table settings `tables#table-settings-<name>`, functions `functions#fn-<name>`;
over MCP — `read_docs {"setting": …}` / `{"field_type": …}` / `{"table_setting": …}` / `{"function": …}`, `search_docs {"q": …}`.

The creator view gives the agent the admin layer of Totum: the navigation tree, tables and fields. The structure of Totum is the data of
the system tables `tree`, `tables`, `tables_fields` — the agent changes it with the usual tools (`insert_row` + `add_row`, `edit`,
`edit_panel`, `delete_rows`) like the creator does it with the panels of web. The creator view adds instructions, the tools
`get_field_settings`, `search_codes`, `search_settings`, `role_usage`, `codes_history`, `exec_code`, the section `## Creator view` of `get_table_schema` and the short form of the field settings (`data_src`).
The structure is read with these tools — the agent does not need to read the database.

## Before development — required reading
> **ATTENTION: the most common error is not using `~`.** Every time you write or change a Totum code, check the lines that are called
> more than once with the same value and fix them with `~` (except the lines that depend on the element / iteration of `listReplace` / `while`) —
> [docs/ARCHITECTURE.md#fix-lines](docs/ARCHITECTURE.md#fix-lines), MCP: `read_docs {"ref": "ARCHITECTURE#fix-lines"}`.

**Read ARCHITECTURE whole (over MCP — also the next page by the `offset` of the answer) and make notes of it in your own internal memory before you start** (the memory your client keeps between sessions, or a notes file of the project):
the rules in short with the anchors of the sections. Check every code you write or change against the notes; in a new session read the notes first.

Before building tables or writing codes read:
1. [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) (server: `https://<host>/docs/ARCHITECTURE.md`, MCP: `read_docs {"ref": "ARCHITECTURE"}`) — architectural patterns of Totum codes
   (the same line is in the instructions of the creator view, `MCPCreator::INSTRUCTIONS`). The main ones:
   - **Layout of a code — from the result to the sources** (`code-layout`, required for all codes): `=:` is the first, under every line, one tab deeper, the lines it uses in the order it names them;
     a source stands under the first line that names it, never above; a source shared by the line of a branch and the lines inside it — one more tab; in the zero column only the sections, common helpers and `catch:` (the last);
     comments — only headings, explanations go to the answer to the user. Keep the layout of the codes of other people.
   - **`~` on every line with a select and on every line called several times with the same value** — extra important for performance. In `listReplace` and `while` do not fix lines
     that depend on the current element / iteration: `~` keeps the first value for all the following ones.
   - **Totals of the previous rows** (`listSum` of `selectList` of all the previous rows of the client / date) in simple tables and cycles tables —
     a CRASH of the system UNDER LOAD: the query is slower with every new row. Make a field with `codeOnlyInAdd`: the previous value by one `select` + the current one.
   - **As few queries to the database as possible** (they are the most expensive): several `select` of different fields of the same row —
     one `~row: selectRow(…; field: …; field: …)` and `$row[field]`; several `selectList` with the same `where` — one `selectRowList`;
     one task — one select of a table, then `listFilter` / `$rows[[field]]` / `listCount`. "Is there such a row" — `select`, not `selectList` (`exists-check`).
   - **Many rows — one call** (`mass-writes`): `setList` (one value), `setListExtended` (different values by position, lists of the same length), `insertList`, `deleteList`; no `while` / `listReplace` with a write inside;
     no write with an empty list (`where: 'id' != $ids` with an empty list finds all the rows).
   - **Keys without quotes** — `$row[some_key]`, `$rows[[some_key]]` (Latin without spaces); a line break is `$#nl`, not `"\n"`; `=catch:` with a line `catch:` is a correct short form of `tryCatch`.
   - **Short lists — inline `` json`["short","lists"]` ``**, not a separate line with `listCreate`.
   - **Strings**: `` str`…` `` is written right in the parameter of the function, not in a separate line;
     in `` str`…` `` a space is added by `++`, not inside the quotes (`` str`"Счёт №" ++ #order_num + $#nl` ``);
     a string with `"` inside — `strAdd` with the parts in single quotes (`strAdd(str: 'Заказ "'; str: #order_num; str: '"')`).
   - **Simple math** (add, subtract, divide) — `` math`…` `` right in the parameter of the function (`` field: 'sum' = math`#price * #quantity - #discount` ``).
   - **Dates and numbers (money) in texts for users** (messages, notifications, comments) — formatted with `dateFormat` / `numFormat`.
   - **Names of lines**: `dateAdd` — `dadd` (also with a negative number), `numFormat` — `nf`, `dateFormat` — `df`; several in one code — `dadd_***`, `nf_***`, `df_***`.
   - **Empty list** — `$list = $#lc`, not `$list = ""` (it is `true` also for a list with one empty element).
   - **After `set` into the current row** `#field` keeps the value of the start of the code — the new value is read by `select` / `@table.field[#id]`.
   - Examples of the docs may be written in other ways — the patterns of ARCHITECTURE.md have priority.
   - **Layout of `listReplace`**: the line of the source `list` has an additional indent — two tabs (important!), the lines of `action` — one tab, nested ones deeper:
     ```totum
     =: listReplace(list: $rows; action: "total" = $total; value: "row")
     		~rows: selectRowList(table: 'order_items'; field: 'id'; field: 'price'; field: 'quantity')
     	total: $#row[price] * $#row[quantity]
     ```
   - **Several `action` of `listReplace` one after another**: the result of an `action` is passed to the next one through an intermediate `var`
     (`action_row: var(name: "action_row"; value: $var_action_row)`, `var_action_row: …`, the next `action` reads `$#action_row`).
2. The sections of the functions you use — `read_docs {"function": …}`, the settings — `read_docs {"setting": …}` / `{"table_setting": …}`, the syntax — `read_docs {"ref": "syntax"}`.
3. Before designing the tables of a system — the patterns of building systems `docs/ru/patterns/` (server: `https://<host>/docs/ru/patterns/patterns.md`, MCP: `read_docs {"ref": "patterns/patterns"}`;
   the same line is in `MCPCreator::INSTRUCTIONS`) — solutions of the working B2M platform with the real names of its tables and fields:
   - **Tab of a cycle** (`cycle-tabs`): data that cannot be a calcs table of the cycle — a simple table opened by a `tab_` button with a linked prefilter and a not linked flag `fl_tab` (creator only);
     its table format hides them (`fieldshide`), sets the title, blocks adding out of the tab.
   - **Tree anchors** (`tree-anchors`): an anchor opens the main table (it lies in a technical folder), the subtables have the branch of the anchor as their place in the tree.
   - **Stored fields** (`stored-fields`) and **recalculation of the changed rows** (`table-action-recalc`): summary fields of a cycles table row — `codeOnlyInAdd` + `notLoaded`, recalculated by
     `reCalculate(…; field: …; where: 'id' = $uniq)` from `default_action` of the source tables, `$uniq` — `listUniq` of the owners of `$#changes`; deleted rows — the action on delete with `#old`.
   - **Process variables** (`process-vars`): `procVar(name: …; default: …)` — one value for all the rows of a process (`default` is calculated only when the variable is not set); flags between codes.
   - **Background** (`background-daemons`): changes only set a flag-queue field, a daemon takes one row per run and drops the flag with `exclude`, the heavy calculation — the action of the flag on `false`.
   - **Autofill** (`insert-param`): `insert` = `#h_insert`, the list in the param `h_insert` — visible, given from outside, reset by `clear`, fixed after deleting rows.
   - **exec of a field** (`exec-field-code`): `exec(code: "field_name")` — in the called code no `$#nfv` / `$#nf` / `$#onfv` (they are of the caller), the fields by name.
   - **listReplace** (`listreplace-load`): `var` between actions, one `~selectRowList` + `listFilter` in the action instead of a query per element.
   - **Cache by design** (`cache-by-design`) and **indexes** (`indexes`): what can be calculated at writing — in the action into a field (big selects many times faster);
     indexes on the fields of `where` of big selects, not more than one per 7–8 columns, GIN for values inside lists (`ttm__custom_indexes`).
   - **Mass changes and triggers** (`action-triggers`): the root row changes the children by one `setList` with a `procVar` flag; one technical trigger field (`listCreate` of the watched fields) instead of actions in every field.
   - **Data of a cycle** (`cycles-data-flow`): one footer field → label / `select` in the cycles table; the cycles row is recalculated last in a cascade — trigger in the cycles table or data from the source.
   - **Trees** (`tree-view`): `treeViewCalc`, descendants in `tree_children`, ancestors by `where: 'tree_children' = id`, old and new parents, `#old` on delete, `roots` for big trees, no pagination for trees.
   - **Interface** (`interface-conventions`), **navigation and access** (`access-and-navigation`), **tracking and daemons** (`load-and-actuality`), **extending** (`extending`: `spec…`, `execSSH` + `stdin`, `ext…`).
4. Solved questions of users — `search_docs {"q": …, "section": "how-to"}` (pages `user-questions`, `knowledge-base`).

## Connection
- stdio: `php bin/totum mcp --user=<login|email> --creator=true` (`--creator` without value = true; `--creator=false` or no option — the usual view).
- HTTP: header `TTM-Creator: true` in every request (no `X-` prefix — RFC 6648; values `true/1/yes/on`):
  ```json
  {"mcpServers": {"totum-creator": {"type": "http", "url": "https://<host>/MCP/",
    "headers": {"Authorization": "Basic <base64(login:password)>", "TTM-Creator": "true"}}}}
  ```
- The flag gives no rights: the user (`interface = agent`) must have the role Creator (role 1, `User::isCreator()`), otherwise
  stdio exits with `ERROR: Creator view is available only for users with the role Creator`, HTTP answers 403; it is checked again
  in every `tools/call` (`MCPServer::callTool` → `MCPAuth::checkCreator`).
- Without the flag nothing changes: a creator agent works with the rights of the creator as before, but has no creator tools/instructions.
- `initialize` → `instructions` = the usual instructions + `MCPCreator::INSTRUCTIONS`; `tools/list` has `get_field_settings`, `exec_code`, `search_codes` (tools with `'creator' => true`,
  `MCPTools::isToolOff`). Calling them without the flag → `Unknown tool: get_field_settings (a tool of the creator view: …)`.

## Structure (system tables)
| table | a row is | main fields |
|---|---|---|
| `tree` (id 4) | a branch of the navigation tree | `title`, `type` (empty — folder, `link`, `anchor`), `parent_id` (tree, empty — the top level), `ord`, `roles`, `default_table` (for a top folder also a shortcut of this folder: the negative id of its `anchor` row, `-40`), `link`, `icon` |
| `tables` (id 1) | a table, id of the row = id of the table | `title`, `name` (`sysTranslit(title)`, `^[a-z][a-z0-9_]{2,30}$`, not editable), `type`, `tree_node_id`, `sort`, roles, codes `default_action` / `row_format` / `table_format` / `on_duplicate`, … |
| `tables_fields` (id 2) | a field | `table_id`, `category`, `title`, `name` (from title with the prefix of the category: `h_` param, `fl_` filter, `f_` footer; not editable), `ord`, `data_src` (settings, type `fieldParams`), `version` (calcs tables, set by its code), `data` (calculated from data_src) |

The core does the DDL itself: a row added to `tables` creates the table (`Table::createTableAfterPrepared`), a row of `tables_fields` adds the column
(`TablesFields::insertPrepared`), deleting a row of `tables` drops the table with its fields and data (`Table::delete`; system tables are not deleted),
deleting a field drops its column.

### Tree branch
```json
{"name": "insert_row", "arguments": {"table": "tree", "data": {"title": "Sales", "parent_id": "37"}}}
{"name": "add_row", "arguments": {"table": "tree", "insert_hash": "i-…"}}
```

### Table
Web: the plus of a branch opens the insert panel of `tables` with `tree_node_id` = the branch.
```json
{"name": "insert_row", "arguments": {"table": "tables", "data": {"title": "Orders", "name": "orders", "type": "simple", "tree_node_id": "38"}}}
{"name": "add_row", "arguments": {"table": "tables", "insert_hash": "i-…"}}
```
Types: `simple`, `cycles` (every row is a cycle), `calcs` (a table inside the cycles of a cycles table), `globcalcs` (calculated, in the tree), `tmp`.
A calcs table (web: the plus of a cycles table in the tree, `type` and `tree_node_id` locked): `tree_node_id` = id of the cycles table — required:
```json
{"name": "add_row", "arguments": {"table": "tables", "data": {"title": "Plan", "name": "plan", "type": "calcs", "tree_node_id": "63"}}}
```
Settings of a table — `edit` / `edit_panel` of its row of `tables`.

### Field
Web: "Insert after" of the field menu opens the insert panel of `tables_fields` (table_id, category, ord preset) with the field panel in `data_src`.
```json
{"name": "insert_row", "arguments": {"table": "tables_fields", "data": {"table_id": 67, "category": "column", "title": "Amount",
  "data_src": {"type": "number", "dectimalPlaces": 2, "unitType": "$", "before": true}}}}
{"name": "insert_row", "arguments": {"table": "tables_fields", "insert_hash": "i-…", "data": {"data_src": {"required": true, "code": "=: 100"}}}}
{"name": "add_row", "arguments": {"table": "tables_fields", "insert_hash": "i-…"}}
{"name": "add_row", "arguments": {"table": "tables_fields", "after_id": 752, "data": {"title": "Country", "data_src": {"type": "select", "codeSelect": "=: selectRowListForSelect(table: 'country'; field: 'country_name')"}}}}
```
`after_id` of `tables_fields` = the field (row of tables_fields) after which the new one goes, like "Insert after" of web: `table_id` / `category` of that field
(must be the same), `ord` = its ord + 10, the core moves the next fields of the category (`tableData.afterField` → `TablesFields::setAfterField`;
the core reads `tableData` in every add of tables_fields — `MCPTools::fieldsInsertAfter` always sends it).
Fields of a calcs table: `version` is set by the code of the field (the default version); `read_table` of tables_fields — filters `f_table`, `fl_version`.

### Restrictions (MCPCreator::checkWrite, before the rights)
The selects of the system tables have no `checkSelectValues`, the core takes any value — MCP checks:
| write | error |
|---|---|
| `type` of an existing table | the type is fixed after creation (the field is not editable anyway) |
| `tree_node_id` of an existing calcs table | a calcs table is not moved between cycles tables — copy: the panel button of `name` (duplicate to another cycles table) |
| a calcs table without `tree_node_id` (on add) or with a not cycles table | `tree_node_id` = id of a cycles table (the list of cycles tables in the error) |
| `tree_node_id` of other types that is not a row of `tree` | a branch of the tree or empty |
| `table_id` of an existing field | a field is not moved to another table |
| `category` not of the table type | simple/cycles: param, filter, column; tmp: param, column, footer; calcs/globcalcs: all four (like the select `category` of tables_fields) |
| `data_src` of a filter with type link/text/comments/file/password/chart/unic | not for filters (the core checks it only on save) |

Deleting rows of `tables` / `tables_fields` deletes the data — the instructions tell the agent to ask the user before.

## Field settings (data_src)
`data_src` = `{setting: {"Val": …, "isOn": bool}}`; the core takes only `isOn` settings (`fieldParamsResult::getDataFromDataSrc` → `data`).
The panel of web (`fieldParams` of `http/js/main.js`) is described by `jsonFields` of the field `tables_fields.data_src` (data_src of row 4):
`fieldListParams[type]` — settings of the type in the order of the panel, `fieldSettings[name]` — `type` (checkbox, string, integer, number, select, code, html, json),
`title`, `default`, `required`, `parent`, `values`/`valuesOrder`, `multiple`, `categories`, `tables` (table types), `names` (field names).
`MCPFieldSettings` repeats the panel:
- a setting is not in the panel when `categories` (except `codeAction` of a button) / `names` / `tables` do not match the field (`tables` without the table type — not shown, like web);
- a setting not in data_src: `isOn` false, `Val` = default (a checkbox without parent with default true — on; tree: own default of `codeSelect`);
- checkbox and `required` settings are on when shown (`isOn` = visible), other settings have a switcher (`isOn`);
- a setting whose `parent` is of the type is shown only when the parent is shown and on (checkbox checked / required / switcher on); a parent that is of the type
  but not in the panel of the field hides it (e.g. `sectionTitle` of a column — `tableBreakBefore` is not for columns); hidden settings are saved with `isOn` false (cascade like the changes in the panel);
- saved: `type` + the settings of the panel; settings of other types are dropped (like the save of web after a change of the type).
Validation of the builder: rebuilding every existing data_src without changes keeps the effective settings except legacy data that web drops on save too
(settings of other types/categories, missing new checkboxes).

### Writing (MCPCreator::writeValues, from MCPTools::writeValues of edit / insert_row / add_row / edit_panel)
`data_src` is `{"setting": value}`: only the changed settings, merged with the current data_src of the row / insert row / panel (`MCPActionsTrait::mcpItemRow`);
a new row — the defaults of the panel. `table_id` must be known (the row or the same call): the settings depend on the table type.
- value — sets `Val` and switches on: checkbox `true/false`, integer, number, select — a key of `values` (multiple — array; roles / `selectTable` / `chartType` are filled
  like web), string / code / html — text, json — object/array (or a JSON string);
- `null` — switch off (checkbox — false; required settings — error);
- `{"Val": …, "isOn": bool}` — raw state (e.g. `{"isOn": true}` switches on with the kept value);
- `"type": "<type>"` — another type, the list of settings is rebuilt (common settings keep their values).
- a part of a long code — `edit_text` with `setting` (see "Saving codes and data"), not the whole code by `edit`.
Errors (nothing is saved): unknown setting / not of the type / not for this category or table type; a setting set while its parent is off
(`prefix works only when currency is on — set currency too (true)`); wrong kind of a value / not one of the values.

### Saving codes and data
- Codes and data are saved with `edit` / `edit_text` (new rows — `insert_row` + `add_row`). **`exec_code` is for test runs, not for saving** with `commit: true`:
  it hides what exactly is written and goes around the usual way of a change (the checks, the diff, the answer with the changed rows).
- **A part of a code or of a long text — `edit_text`**: no need to copy the text to a local file, change it there and send the whole of it back. Read with numbers of lines, change by fragments or by numbers,
  look at the diff of the answer (the rules of `edits` and `hash` — [AGENTS.md](AGENTS.md) "Long texts by lines"):
  ```json
  {"name": "get_value", "arguments": {"table": "tables_fields", "field": "data_src", "id": 530, "setting": "codeAction", "lines": true}}
  {"name": "edit_text", "arguments": {"table": "tables_fields", "field": "data_src", "id": 530, "setting": "codeAction", "dry_run": true,
    "edits": [{"old": "\t~row: select(", "new": "\t~row: selectRow("}]}}
  {"name": "edit_text", "arguments": {"table": "tables", "field": "row_format", "id": 63, "hash": "8d9da72a", "edits": [{"lines": "3-4", "new": "\tblock: true"}, {"after": 7, "new": "f2=: …"}]}}
  ```
  `setting` — any text setting of the panel (codes, `help`, html, json). A switched-off setting stays off (the answer says so) — switch it on with `edit` `{"data_src": {"<setting>": {"isOn": true}}}`.
- A whole value by `edit` — read the current one, send the new one whole, keep the tabs and the indents.
- Multiple selects (e.g. the lists of tables of a role) are saved whole: read, change and write one right after another, from the value you have just read.
- **The user may change tables and codes at the same time.** Read the source again before a change and before you say "there is no such thing here".

### Reading
- `get_field_settings` (creator view): `{"table": …, "field": …}` or `{"id": <row of tables_fields>}` — the current settings; `{"table": …, "type": …, "category": …}` — the defaults of a new field;
  a field + `type` — the settings after the change of the type (not saved). Answer: types, how to write, table `| setting | title | kind | state | value | default | parent | values |`,
  state `on` / `off` / `hidden (<parent> off | not in the panel of this field)`.
- several fields in one table (`MCPSettingsSearch::fieldsAnswer`): `{"ids": [<rows of tables_fields>]}` (any tables and versions) or `{"table": …, "fields": "*" | [names]}`
  (filters `field_type`, `field_category`; calcs — the default version, `versions: true` — all; `offset` / `limit`, default 100, max 500):
  ```
  | id | field | category | type | webRoles | editRoles | hidden |
  | 279 | users.fl_hide_tehn «Скрыть…» | filter | listRow | ["1"] | hidden | — |
  | 282 | users.login «Логин» | column | unic | off: ["1"] | off: ["1"] | false |
  ```
  `settings` — a column per setting: the value when it works (checkbox — `true` / `false`), `off` (`: the kept value`), `hidden` (the parent is off), `—` (not in the panel of the field);
  without `settings` — one column of the settings that work: `width: 60; showInWeb; editable; webRoles: ["1"]; codeAction: (4 lines)` (checkbox — its name, a multi-line code — the number of lines).
- `get_value` of `data_src` — the settings that work in the order of the panel (multi-line codes in `~~~` blocks: totum codes contain ``` themselves).
- cells of `data_src` (insert row / panel cards) — `number · 25 settings on · codes: code` (`MCPFieldSettings::summary`); read_table rows show the text of web (`Settings field`).
- `get_table_schema` (creator view) — `## Creator view`: the row of the table in `tables` (type, branch / cycles table, sort, actual, version of calcs, codes of the table),
  how to read/change it and its fields, table `| name | field id | category | ord | type | codes |` (codes: code, action (add, change, delete, click), select, format).

## Debug: the log, the rollback and the dry run (parameter `debug`, tool `exec_code`)
Every tool with `table` (creator view, not `get_field_settings`) has `debug`; without the creator view — `ERROR: debug is a parameter of the creator view`.
```json
{"name": "edit", "arguments": {"table": "orders", "rows": {"12": {"status": "done"}}, "debug": true}}
{"name": "click_button", "arguments": {"table": "orders", "field": "send", "id": 12, "debug": {"log": ["a"], "on_block": "skip"}}}
{"name": "exec_code", "arguments": {"table": "orders", "id": 12, "code": "=: emailSend(to: #email; title: \"Order\"; body: #name)"}}
{"name": "exec_code", "arguments": {"table": "orders", "code": "=: listSum(list: $l)\n\t~l: selectList(table: 'orders'; field: 'sum'; where: 'client' = $#c)", "vars": {"c": 5}}}
```
`debug` = `true` (the defaults) or an object (`MCPLog`):
| key | default | meaning |
|---|---|---|
| `log` | `["c","a"]` | types of `CalculateLog` like the checkboxes of "Debugging" of web (cookie `pcTableLogs`): `c` codes, `a` action codes, `C` why the table is changed, `s` selects, `f` formats, `flds` calculation time of fields (only it), `all`; `[]` — no log |
| `commit` | `false` | `false` — the transaction is rolled back; `true` — saved if there is no error and no blocked external action is met |
| `block` | `"all"` | kinds of external actions that a rollback does not undo (`DryRun::KINDS`) that are not done |
| `allow` | `[]` | kinds done anyway (with `block: "all"`) |
| `on_block` | `"stop"` | `stop` — the run stops at the first blocked action (`DryRunStopException`), the answer shows it; `skip` — not done, the function returns `null`, the run goes on (not with `commit: true`) |
| `mocks` | `[]` | rules `[{"function" or "kind", "table"?, "field"?, "id"?, "match"?, "result"}]` or `{"<function or kind>": result}`: the action is NOT done, the function returns `result`, the run goes on. Any action (also not blocked), the first matching rule; `match` — a text in the details (uri, to, query…), case-insensitive. Not with `commit: true` |
| `help_mocks` | `true` | blocked actions take the `mock` lines of `<agent>` of the help of the field of the code (off with `commit: true`) |
| `log_limit` | 300 | lines of the log (max 2000) |

Kinds (the guard `Calculate::dryRunReplaced` in the functions, before the external part):
| kind | functions |
|---|---|
| `email` | `emailSend`, `notificationSend` (eml) |
| `http` | `getFromScript` (not `request: true`), `getFromSoap` |
| `ssh` | `execSSH` |
| `exec` | `exec(ssh: true/test)`, `notificationSend` custom codes in a separate process — `bin/totum exec` commits in its own transaction |
| `db` | `proDbExecQuery` (external databases) |
| `imap` | `proImapGetEmail` (marks the email as read) |
| `services` | `serviceRequests`: xlsx / docx / pdf generators, xlsx parser, openai |
| `schema` | `schemaGzStringUpload` (psql), `schemaUpdate` (restart of GOM on end) |
| `gom` | `checkGomDaemonds` |
Not guarded (undone by the rollback): DB writes, files of file fields and GOM `tableUpdates` (`Sql::addOnCommit`), indexes (`proIndexAdd`, trigram — DDL in the transaction).
**Not undone and not blocked:**
- sequences of ids (rolled back adds leave gaps);
- `globVar(name; value)` — writes outside the transaction, the value **stays** after the rollback. Test with a separate name and set it to `""` after;
- functions of the project `ext…` (own PHP, `read_docs {"ref": "function-extension"}`) — they are **really done** (files, requests) and are not in the journal of external actions.
  Before a test check that no code of the chain calls them (`search_codes {"q": "\\bext\\w+\\(", "regex": true}`); if they write files, keep copies.

Answer:
```
**DEBUG: rolled back — nothing is saved** (debug.commit: true saves)   — or: saved / stopped at a blocked external action / ERROR: … + rolled back
<the usual answer of the tool>                                       — none when stopped
## Debug
external actions blocked: … · on block: stop · log: c, a
error path: …                                                         — getPathMess of the error
### Stopped at                                                         — function (kind) · table · field · id, details, how to continue
### External actions                                                   — journal: # | status (done / skipped / stopped / after stop) | kind | function | where | details
### Errors in the log (N)                                               — the deepest place of every error message with its path in the tree
### Log (N lines)                                                       — getLogsForJsTree as an indented list; !ERR — error nodes
### Fields calculation time (N)                                         — flds: getFieldLogs sorted by time
```
Flow «stop and ask»: the run stops at e.g. `emailSend` → the agent shows to / title / body to the user → yes: repeat with `"debug": {"allow": ["email"]}`
(still rolled back, but the email IS sent) or for real — `"debug": {"commit": true, "allow": ["email"]}` / without `debug`.
To test further without doing it — a mock: `"debug": {"mocks": [{"function": "emailSend", "result": true}]}`.

### Mocks
The result of a mock is what the function returns (not the raw answer of the service): `getFromScript` — the body (a string, or `{"headers", "body"}` with `header: "json"`),
`emailSend` — `true`, `serviceAskOpenai` with `answer: "json"` — the decoded content, `proDbExecQuery` — the count of rows, … Order of `DryRun::check`:
a stop before → stop; a rule of `mocks` → mocked; not blocked → done; a mock of the help of the field → mocked; stop / skip. Journal: `mocked (mock #N)` / `mocked (help of the field …)`, column `returned`.

Mocks in fields — `<agent>` parts of the help (hidden in web: `Totum::filterAudienceText`), one per line (`DryRun::mocksFromHelp`):
```
<agent>mock getFromScript "api.cbr.ru": {"rate": 92.5}</agent>
<agent>mock emailSend: true</agent>
<agent>mock http: {
  "status": "ok"}</agent>
```
`mock <function or kind>[ "<match>"]: <result>` — JSON (an object / list goes on the next lines until it is valid) or a text; the help is html: tags are dropped, `<p>` / `<br>` are new lines.
The field of the code — `Calculate::$varName` (codes of the field, its action / select / format; `exec(code: 'other_field')` keeps the field of the caller); codes of the table
(`default_action`, `row_format`…) and `exec_code` have no field help — mocks of the call only.
`get_table_schema` (creator view): column `external calls` of the fields — `getFromScript (mock)` / `(no mock)` (`DryRun::externalCalls`: function names in the parsed codes,
case-insensitive, `exec` — with `ssh:` only) and the line `external calls without a mock …`. The instructions of the creator view tell the agent to write realistic mocks
there when it creates / changes such a field.

Implementation:
- core: `totum\common\DryRun` (kinds, `check` → done / skipped / stop, journal; after a stop everything is blocked — a stop swallowed by a code still ends the run),
  `DryRunStopException extends criticalErrorException` (catch sections of code lines rethrow it, `tryCatch` too), `Totum::setDryRun/getDryRun`, `Calculate::dryRunReplaced`.
  Without `setDryRun` (web, API, crons) the guards do nothing.
- MCP: `MCPLog` (options, `apply` — `setCalcsTypesLog` + `setDryRun` right after `new Totum`: types set after the first `getTable` do not log that table),
  `MCPTools::debugCall` (the answer is made before the rollback — `Sql::transactionRollBack` terminates the db connection; `isRolledBack` → `MCPServer` takes a clean config,
  `isFailed` → `isError`), `MCPActionsTrait::mcpFormat` — the formatting of the answers in the section views of the log (`SELECTS AND FORMATS`, like web),
  so `c` / `a` logs have no formatting of the answer.
- `exec_code`: `CalculateAction::execAction('exec_code', row, row, tbl, tbl, table, 'exec', vars)`, always with `debug` (default `true`); a row is loaded with `loadFilteredRows`.
- Windows / insert rows / panels opened in a rolled back call do not live (their hashes are rolled back too).
- The result of `exec_code`: up to 5000 chars — in the answer; longer or `result_file: true` — the whole result in a file (a list / object — pretty JSON `.json`, else `.txt`):
  stdio — `saved to <path>` in the folder of the agent (`MCPFiles::deliverContent`), HTTP — a curl link; the answer keeps the first 2000 chars. The link is a row of `_mcp_file_links`:
  it is made after the end of the transaction (`MCPTools::deferAnswer` / `afterTransaction`, after a rollback — with a clean config), otherwise the rollback of debug would drop it.

## Search in codes (search_codes)
A grep through all the codes of the schema (creator view, read-only, `MCPCodeSearch`): who uses a table / a field / a function, where the external calls are.
```json
{"name": "search_codes", "arguments": {"q": "'orders'"}}
{"name": "search_codes", "arguments": {"q": "status", "word": true, "table": "orders", "context": 2}}
{"name": "search_codes", "arguments": {"q": "(set|insert|delete)\\w*\\(table:\\s*'orders'", "regex": true, "settings": ["codeAction"]}}
{"name": "search_codes", "arguments": {"external": true}}
{"name": "search_codes", "arguments": {"q": "specMyFunc", "in": ["fields", "data"]}}
```
| arg | meaning |
|---|---|
| `q` | text, case and ё/е insensitive, matched by lines; `regex: true` — PCRE without delimiters; `word: true` — not a part of a longer name (`status` finds `#status`, `'status'`, not `status_id`) |
| `external` | only codes with external calls (`DryRun::externalCalls`: the functions of the kinds of debug, `exec` with `ssh:`); without `q` the lines of the calls are shown; fields have `external: <function> (mock / no mock)` — mocks in the help |
| `in` | scopes, default all: `fields` — code settings of data_src (the settings of kind `code` of the panel: `code`, `format`, `codeChart`, `codeAction`, `codeSelect`, `treeViewCode`, `selectTableAction`); `tables` — `Totum::TABLE_CODE_PARAMS` of the rows of `tables`; `data` — values of text fields with `textType` totum in rows (columns) and params of simple / cycles / globcalcs tables: `crons`, `notification_codes`, `ttm__custom_functions`, `ttm__remotes`, `ttm__daemons`, `ttm__openid`, `settings`… (not `tables` / `tables_fields` — they are the scopes above; tmp tables keep no rows of their own; calcs tables — only with `cycles_table`) |
| `table` | only the codes of this table: its fields, its table codes, its rows (data) |
| `cycles_table` | search **inside the cycles** of this cycles table (id or name) and only there: the values of the text fields with `textType` totum of its calcs tables, see below; `table` — only this calcs table |
| `cycle` | with `cycles_table`: only these cycles (id or a list) |
| `settings` | only these codes (fields and tables, no data) |
| `off` | also switched-off codes of fields (`isOn` false, kept in data_src, do not work); without it the answer counts them: `also in N switched-off code(s)` |
| `context` | lines around a matching line (0–5) |
| `offset` / `limit` | paging by codes (default 30, max 200) |

Empty codes (`=:`, `= : `, `f1=:` without an expression) are skipped. Answer:
```
# Code search: «'crons'» · in fields, tables, data · 1 code(s), 3 matching line(s)
by table: ttm__ldap_settings 1
lines: «N:» — a matching line, «N-» — a line around it (context); the whole code — the call of «open»

## ttm__ldap_settings «Настройки LDAP» · simple · id 43
### ttm__ldap_settings.h_generate_cron «Сгенерировать cron» · param button · field id 530 · codeAction (click)
open: get_value {"table":"tables_fields","field":"data_src","id":530,"setting":"codeAction","lines":true} · settings — get_field_settings {"id":530}
~~~
3: 	sel: select(table: 'crons'; field: 'id'; where: 'name' = "ttm__ldap_cron")
…
8: insert: insert(table: 'crons'; …)
~~~
```
- order: tables by name; inside a table — its table codes, fields (default version of calcs first, categories param → filter → column → footer, ord), data rows by id;
- a field: `table.field «title» · category type · field id N · setting (triggers of codeAction: add / change / delete / click; buttons — click)`, `version vN (default)` of calcs tables,
  `OFF` for switched-off codes; a table code: `table · table code default_action`; data: `crons row 5 «name» · data: code` (the title — main field or name / function_name / title / path_code / table_name);
- `open` — the tool call that shows the whole code; at most 20 matching lines per code, long lines (> 300) are cut around the match.
- **Codes inside cycles** — text fields with `textType` totum of calcs tables have their own value in every cycle; it may be a big read, so the usual search does not touch them. When the schema has such fields
  its answer says so (also when nothing is found): `NOT searched — codes inside cycles … → search_codes {…}` — the fields by cycles tables, the number of cycles and the ready call.
  **No results do not prove that a name is not used until these calls are made too**:
  ```json
  {"name": "search_codes", "arguments": {"q": "'orders'", "cycles_table": "projects"}}
  {"name": "search_codes", "arguments": {"q": "'orders'", "cycles_table": "projects", "table": "project_plan", "cycle": [12, 15]}}
  ```
  Only the values inside the cycles are searched then (no `settings`, `in` — nothing or `data`). The same code of a field in several cycles / rows is one code: `the same code in 37 more: cycle 13, …`.
  Globcalcs tables have one value — they are searched by the usual search.
- Static text search: a code built at run time (`exec(code: $var)`, `exec(code: 'other_field')`, `$#ntn` — the current table) is not found by the name of its target —
  search the names of the fields / variables too; a call `specName(…)` of a custom function hides its external calls — they are in the data of `ttm__custom_functions`.

## Search in settings (search_settings)
The settings of the structure without reading the database (creator view, read-only, `MCPSettingsSearch`): one tool for two scopes.
```json
{"name": "search_settings", "arguments": {"setting": "*", "op": "contains", "value": "12"}}
{"name": "search_settings", "arguments": {"scope": "fields", "field_type": "button", "setting": "pressableOnOnlyRead", "op": "off"}}
{"name": "search_settings", "arguments": {"scope": "tables", "setting": "cycles_access_type", "value": "4", "show": ["type"]}}
{"name": "search_settings", "arguments": {"scope": "tables", "setting": "pagination", "value": "0/0", "category": "B2M"}}
{"name": "search_settings", "arguments": {"setting": "webRoles", "op": "contains", "value": ["4", "12"], "table": "b2m___sku", "show": ["editRoles"]}}
```
| arg | meaning |
|---|---|
| `scope` | `tables` — the columns of the rows of `tables` (rights `edit_roles`, `read_roles`, `insert_roles`, `delete_roles`, `csv_roles`…, `type`, `actual`, `cycles_access_type`, `pagination`, `order_field`, codes…; not buttons); `fields` — the settings of `data_src` of `tables_fields` (+ `type`) with the states of `get_field_settings`; default both (with `field_type` / `field_category` / `field` — `fields`) |
| `setting` | a name, a list of names or `*` — all; a name of one scope is searched only there; unknown in all the scopes — error with the lists of the names |
| `op` | `=` / `!=` — lists: the same items in any order, texts: case-insensitive, numbers: by value; `contains` / `not_contains` — lists only: all the items of `value` (one or a list) are in it / none; `like` — texts (items of a list): `%` — any text, without `%` — a part; `on` / `off` — works or not (fields: state `on` and a checkbox checked; tables: not empty and not `false`); `empty` / `not_empty` — `null`, `""`, `[]`. Default `=` with `value`, `on` without |
| `value` | a string / number / `true` / `false` / a list; ids of roles — `"12"` or `12` |
| `off` | fields: also the settings that do not work — switched off (`off`) or hidden by their parent (`hidden`), kept in data_src; without it the answer counts them (`also N match(es)…`). A setting not in data_src (only the default of the panel) is not matched by value; `on` / `off` see all |
| `show` | settings / columns shown after `\|` of every found row (fields: the value when it works, `off: <kept value>`, `hidden`, `—` not in the panel) |
| `table`, `category`, `table_type` | only these tables (id / name / a list), categories (id or title of `table_categories`), types; both scopes |
| `field_type`, `field_category`, `field` | fields: only of these types, categories (`param`, `filter`, `column`, `footer`), names |
| `versions` | fields: also the not default versions of calcs tables (default — the default version; the answer counts the others) |
| `offset` / `limit` | paging by rows (default 100, max 1000) |

Answer — a line per row of `tables` / `tables_fields` with all its matching settings (order: tables by name; fields like `search_codes`):
```
# Settings search · * contains "12" · scope tables, fields · 3 row(s): tables 1, fields 2
also 40 match(es) in switched-off / hidden settings of fields (kept in data_src, do not work) — off: true shows them
lines: scope · id table[.field (category type)] · setting [state] · value …

tables · 170 b2m___payment_history · edit_roles · ["1","4","12"]
fields · 2747 b2m___sku.can_be_ordered (column checkbox) · webRoles on · ["1","4","5","12"]
fields · 2801 b2m___sku.do_order (column button) · pressableOnOnlyRead off
```
States of fields: `on` — works, `off` — switched off, `hidden` — its parent is off (does not work); a checkbox — `on` / `off` (its value), no value. Lists longer than 8 — `["1","4",…]`,
multi-line codes — the first line + `(N lines)`. `fields by table` — when more than 20 fields are found.

## Where a role is used (role_usage)
`role_usage {"role": 12}` (id or title) — a ready summary over `search_settings` + `search_codes`:
- `## Row of the role in roles` — its not empty settings: `tables` / `tables_read` (the tables of the role, the same as `edit_roles` / `read_roles` of the tables), `tree_off`, `one_cycle_tables`, `favorite`… (≤ 15 items — with names);
- `## Tables` — the columns `*_roles` of `tables` that contain the role;
- `## Fields` — `Totum::FIELD_ROLES_PARAMS` (`webRoles`, `editRoles`, `addRoles`, `logRoles`, `xmlRoles`, `xmlEditRoles`, `removeVersionsRoles`) that work and contain the role;
  the fields that have it only in switched-off / hidden settings are counted with the call that shows them (web keeps the values of switched-off settings — there are many);
- `## Branches of the tree` (`roles` of `tree`), `## Users` (`roles` of `users`, `(off)` — switched off);
- `## Codes` — codes of all the scopes of `search_codes` (switched-off too) that check the roles (`$#nr`, `userInRoles`) and have the number of the role anywhere
  (`MCPCodeSearch::roleCodes`: `require` — patterns of the whole code; a list of roles may be on another line), up to 3 lines per code: lines with the check and the number first.
  The number may be not the role; a list of roles in a variable / another field is not found — `search_codes {"q": "$#nr"}`.
Sections are cut at 300 lines with the call of the rest.

## History of codes (codes_history)
Every change of a code of a field (`code`, `codeSelect`, `codeAction`, `format`, `codeChart`, `treeViewCode`, `selectTableAction`) or of a table (`default_action`, `row_format`, `table_format`, `on_duplicate`)
is recorded with the code before and after it — whoever makes it: web, an agent, a code, an update of Totum.
```json
{"name": "codes_history", "arguments": {"table": "orders"}}
{"name": "codes_history", "arguments": {"table": "orders", "field": "status", "setting": "codeAction", "diff": true}}
{"name": "codes_history", "arguments": {"user": "agent", "from": "2026-12-16", "limit": 100}}
{"name": "codes_history", "arguments": {"q": "specOldFunc"}}
{"name": "codes_history", "arguments": {"id": 12}}
{"name": "codes_history", "arguments": {"id": 12, "text": "old"}}
```
- The list — a line per change, the newest first: `#12 · time · login (source) · add / change / delete · table.field · setting · field id · +3 −1 · switched off`; `diff: true` — with the diffs.
  Source: `web`, `agent` — the interface of the user, `update <name>` — an update of a schema. `q` — the changes that **added or removed** the text (a code that only has it is not found).
- `id` — the diff of one change and whether the code is the same now; with `text` — the whole code before (`old`) / after (`new`). A code is returned by the usual save (`edit` of `data_src`), it is a new record.
- Before you change a code that somebody else works with, look at its last changes; after your work show the user the list of your changes (`user`, `from`).
- Codes of deleted fields and tables stay in the history (`table` — the name or id of the deleted one).
- Not recorded: other settings of fields and tables, codes in rows of tables (`crons`, `notification_codes`, `ttm__custom_functions`…), changes of line ends only, empty codes (`=:`) and the switched-off defaults of a new field,
  the installation of a new schema, everything before the history appeared.

Implementation: `totum\common\logs\CodesHistory`, called by the models `TablesFields` and `Table` (`insertPrepared`, `update`, `delete`) and `TotumInstall::updateSysTablesRows` (writes past the model) in the transaction of the change:
a rollback (`debug` too) drops the records. The rows are in the db table `_codes_history` — not a table of Totum, codes have no access to it; it is created by the first record
(`to_regclass` — an error of a query would break the transaction; an advisory lock for two first records at the same time). It is in the backups, except the ones without logs (`--no-logs` of `schema-backup` / `schema-duplicate`, `schemaGzStringGet` without `withlog`): only the empty table is there; it is not cleaned. The answer of the tool — `MCPCodesHistory`, the diff — `MCPTextEdit::diff`.

People with the role Creator see the same history in the code editor: the eye beside "expand" and in the header of the code window compares the code with one of its last 20 versions (a double click on the eye, or Alt + double click on a cell of a text field — with the last saved code) (`getCodeVersions` of `Table\Actions`, `CodesHistory::versions`;
front — `App.codeHistory.js`). So after a change of a code you can tell the user to look at it there.
The other text fields with a code (totum, html, css, javascript, xml, markdown) have the same eye in any table, its versions are from the log of manual changes of the field (`getFieldVersions`, `ActionsLog::getVersions`):
it is seen by everybody who has the button "Log" of the field; a change by a code without `log:` is not there, only the saved value is shown on top.
While a text field of the type totum is open for editing, the editor asks with the period of `periodicity` (table `settings`) if the code is changed by somebody else (`checkFieldVersions`, for the codes in the table `tables` `checkCodeVersions`)
and shows your login and the time; by a click your code comes to the editor and is compared with what the user had there. So the user sees your change without reopening the field, if it is in the log.

The same watch works in the code windows of fields and tables and in the settings of a field. The settings (`data_src`) have no versions, so their change is seen by a hash (`checkCodeVersions` with `field_id` only). When the settings are saved from the web, only what was changed in the form is put over the settings that are in the database at that moment; if the type of the field was changed, the whole form is saved. The button "Take the settings" in the form appears when somebody else changed them and fills the form with the saved ones; under every changed setting there is its value in the database with its own button "Take" (a changed code has only its notice)

## System tables and roles
- **Do not change the settings of the tables of the category System** (pagination, indexes, their fields): an update of Totum writes them over (except the fields held by `h_held_fields`,
  `read_docs {"ref": "update#held-fields"}`). The rows of these tables are data, an update keeps them (e.g. the rows of `ttm__custom_indexes`).
- The exception is the lists of roles (`edit_roles`, `read_roles`, `tree_off_roles`…): an update does not touch them. They are managed **from the table `roles`** — the fields `tables`, `tables_read`, `tree_off`.
- Deleting a role (ask the user first):
  1. `role_usage {"role": N}` — the users with the role, the codes with `$#nr`, the lists of roles in the fields (`webRoles`, `editRoles`…); move or clear them.
  2. Clear the lists of tables in its row of `roles`: `tables`, `tables_read`, `tree_off`, `one_cycle_tables`, `favorite`, `tmp_for_favorites`, `redirect_table_in_roles` — **one field per one `edit`** (their action codes change other tables).
  3. Only then delete the row. Otherwise `id #deleted` stays in the settings of the tables.

## Testing an unknown system
The agent did not write the system and does not know what a change does. Order: map the codes with `search_codes` / `get_table_schema`, then reproduce with `debug` (rolled back),
then — only by the decision of the user — for real. Never test by real writes "to see what happens": actions change other tables, send mail, call services.

### 1. Map: what runs and what it touches
- `get_table_schema {"table": "orders"}` — the `## Creator view` table: the codes of every field (`code`, `action (add, change, delete, click)`, `select`, `format`),
  the codes of the table (`default_action` runs after every change of the table, `row_format`…), `external calls`.
- Entry points of the table — what runs on the actions of the user:
  | action of the user | what runs | test with |
  |---|---|---|
  | open / read | `code` of the fields (calculated), formats | `read_table` + `debug: {"log": ["c"]}` |
  | edit of a field | its `codeAction` (change), the `code` of the dependent fields, `default_action` | `edit` + `debug` |
  | add a row | `code` of the fields (`codeOnlyInAdd`), `codeAction` (add), `default_action` | `add_row` with `data` + `debug` (not `insert_row` + `add_row`: an insert row opened in a rolled back call does not live) |
  | delete | `codeAction` (delete), `default_action` | `delete_rows` + `debug` |
  | button | `codeAction` of the button | `click_button` + `debug` (windows of the answer — `submit_*` with `debug` too) |
  | schedule | rows of `crons` | `exec_code {"table": "crons", "id": <cron>, "code": "=: exec(code: #code)"}` — like the scheduler (`SchemaCron`: the code in the context of the row) |
  | API (`/Remotes/`) | rows of `ttm__remotes` | `exec_code {"table": "ttm__remotes", "id": <row>, "code": <the code of the row — get_value of code>, "vars": {"get": {…}, "post": {…}, "input": "…", "method": "POST", "path": …, "headers": {…}}}` — the vars of `RemotesController::action` |
- Who else writes / reads the table: `search_codes {"q": "'orders'"}` (codes of other tables, crons, notifications, custom functions),
  writes only — `{"q": "(set|setList|insert|delete|clear|recal)\\w*\\(table:\\s*'orders'", "regex": true}`. A `set` / `insert` into the table runs ITS action codes too (chains: log `C`).
- Who uses a field — `search_codes {"q": "status", "word": true}` (`#status`, `'status'`, `#old.status`…) before changing its name, type or values.
- Who calls a code / a function: a user function `spec<Name>` (docs: `read_docs {"ref": "user-functions"}`) — `search_codes {"q": "spec<Name>"}`; `exec(code: 'field')` — `{"q": "'field'"}`; a notification — the name of its code in `notification_codes`.
- Read the codes found whole (`open` of the answer), the unknown functions — `read_docs {"function": …}`.

### 2. External actions: what leaves the system
`search_codes {"external": true}` (or with `table`) — all the calls of mail, http, ssh, services… in fields, table codes and data.
- Fields `(no mock)` — before the test write a realistic mock into `<agent>` of the help of the field (ask the user for a real answer or take one from a run with `allow` agreed with the user), see "Mocks";
  table codes, crons, custom functions have no help — `debug.mocks` of the call.
- The default of `debug` is the stop at the first external action: the answer shows what would be sent (to, uri, body) — show it to the user. `on_block: "skip"` — the list of all of them in one run.

### 3. Dry run: reproduce the action of the user
The same tool the user would use, with `debug` — the whole chain runs (codes, actions of other tables, `default_action`), then the transaction is rolled back:
```json
{"name": "edit", "arguments": {"table": "orders", "rows": {"12": {"status": "paid"}}, "debug": {"log": ["a", "C"]}}}
{"name": "click_button", "arguments": {"table": "orders", "field": "send", "id": 12, "debug": {"on_block": "skip"}}}
{"name": "add_row", "arguments": {"table": "orders", "data": {"client": 5, "sum": 100}, "debug": {"mocks": [{"function": "getFromScript", "match": "api.cbr.ru", "result": "{\"rate\": 92.5}"}]}}}
```
- Read: the answer of the tool (changed rows, `other changed tables`, side effects, opened windows), `## Debug` — `### Stopped at` / `### External actions`, `### Errors in the log`
  (the deepest place of every error with its path), `### Log`. Logs: `a` — action codes (what the actions did), `c` — codes of the fields, `C` — why a table is recalculated
  (chains between tables), `s` — selects, `flds` — slow fields; start with `["a"]` (actions) or the default `["c", "a"]`, keep the log short with `log_limit`.
- Test data: rows added / changed in debug are rolled back — no cleanup. Several steps (add a row, then change it) — one `exec_code`: the next call does not see the rolled back data.
  Named lines run only when they are referenced — the steps are the sections `a1=:`, `a2=:`… of an action code (run in order, the result — the last one; read_docs `specific-codes#code-action`):
  ```
  a1=: insert(table: 'orders'; field: 'client' = 5; field: 'sum' = 100)
  a2=: set(table: 'orders'; field: 'status' = "paid"; where: 'client' = 5)
  a3=: selectRowList(table: 'orders'; field: 'id'; field: 'status'; field: 'sum'; where: 'client' = 5)
  ```
  The log `a` shows every section with its value (`a1=: …`, `RECALC`, `ACTIONS` of the changed tables).
  The `set` / `insert` of a code run the action codes of the table like the edit of web (change / add).
- Check the results in the same run: the answer is made before the rollback, after it nothing is left — the result of `exec_code` is the place for the selects of the state after the action
  (`selectRow` / `selectRowList` of the changed tables), `changed tables:` — what was touched.
- Calcs tables — with `cycle`; tmp tables — with the `sess_hash` of the answer (inside one call).

### 4. A new or changed code
- Before saving: `exec_code` with the new text in the context of the table / row (`id`) — `#field` of the row, `$#…` vars. An action code — as is;
  a calculated code (`code` of a field) — its value is the result (`exec_code` runs it as an action code: the functions of formats — `setFormat`… — are not there:
  a format is checked after the save with `read_table` + `styles: true` / `debug: {"log": ["f"]}`).
- Save it (`edit_text` / `edit` of `data_src` of tables_fields) — then repeat the dry run of step 3 with the real flow of the user. A save of structure with `debug` is rolled back too — the next calls do not see it.
- After a change: `search_codes` of the name of a changed field / table / variable — the other codes that use it.

### 5. For real
Only when the user agrees: `debug: {"commit": true}` (saved if nothing blocked was met; external actions still blocked unless `allow`), then `allow: [kind]` / without `debug`
for real external actions. Not undone by the rollback anyway: sequences of ids (gaps), `globVar`, `ext…` functions, see "Debug" — the guards and what is not guarded.

## Implementation
- `MCPAuth::CREATOR_HEADER`, `isFlagOn`, `checkCreator`; `MCPServe` option `--creator`; `MCPController` header → 403; `MCPServer(…, $creator)`; `MCPTools(…, $creator)`.
- `MCPCreator` — instructions, `fieldSettingsAnswer`, `writeValues`, `checkWrite`, `describeFieldValue`, `schemaSection`. Field settings are converted and the restrictions are
  checked in every mode (not only creator view): they keep the system tables consistent; the view adds only tools, instructions and the schema section.
- `MCPFieldSettings` — `available`, `build`, `states`, `effective`, `summary`, `values`, `codeSettings` (the settings of kind `code` of the panel).
- `MCPTextEdit` — the texts of `get_value` with `lines` and of `edit_text`: `numbered`, `hash`, `apply` (fragments / numbers of lines), `diff` (unified, by lines); `MCPCreator::settingText` — a text setting of data_src.
- `MCPCodeSearch` — `search_codes`: the rows of `tables` / `tables_fields` / `calcstable_versions` are read by models (all the schema, the creator has all rights), the data — `getModel(<table>)`
  for every column with `textType` totum, params — from `header` of the row of `tables`; matched by lines in PHP (`pattern`: `\x01` delimiters, ё/е, word — `(?<![\p{L}\p{N}_])`).
  `cycles_table` — `searchCycles` / `cyclesCodes`: the needed fields are cut out of the json `tbl` by SQL, 100 cycles in a query, not deleted cycles and rows; the fields — by the version of the table in the cycle
  (`calcstable_cycle_version`); only the matching codes are kept, one per field and text. `cyclesNote` — the note of the usual search and of `role_usage`.
  Sort keys of all the scopes have the same length (PHP compares arrays by count first). `get_field_settings` / `search_codes` are not blocked by `checkOneCycle` (structure, not the data of the cycle).
- `MCPSettingsSearch` — `search_settings`, `role_usage`, `get_field_settings` of several fields: the rows of `tables` (`*`, the values of `{"v": …}` of the columns of the field list of `tables`),
  `tables_fields` (data_src), `calcstable_versions`, `roles`, `tree`, `users` are read by models; the states of the fields — `MCPFieldSettings::states` (+ `type`), `all` — the names of all the settings.
  `MCPCodeSearch::collect` — the codes that match (search_codes and `roleCodes`). `search_settings` / `role_usage` are not blocked by `checkOneCycle`.
- `MCPActionsTrait::mcpItemRow` — the row of a write (row / insert row / panel / params); `mcpInitTableData` — a new calcs table has no data in a cycle until it is opened:
  `get_table_schema` calculates it like the opening of the page (before — `array_merge(): Argument #2 must be of type array`).
- `mcpResetSelectViewLists` — only `select` fields (tree has no cache of the view list; before — an error in insert rows of tables with tree fields, e.g. `tree`).

## Verification
- Lint: `for f in totum/moduls/MCP/*.php totum/commands/MCPServe.php; do php -l $f; done`
- `printf '{"jsonrpc":"2.0","id":1,"method":"tools/list"}\n' | php bin/totum mcp --user=agent --creator=true` — has `get_field_settings`; without the flag — not.
- Flow on test objects (delete them after): tree branch → table (insert_row + add_row) → calcs table in `tablica_ciklov` (63) → fields of several types
  (insert_row with data_src, add_row with after_id, a param button, a footer of the calcs table) → edit / edit_panel of data_src → errors (type, moving between cycles,
  tree_node_id, footer of a simple table, hidden setting) → `delete_rows` of tables / tree.
- Not creator user without changing roles: a harness with `MCPServer(…, creator: true)` and a user provider that clears `User::$roles` / `$isCreatorValue` by reflection.
- Debug, several calls in one stdio process (the config after a rollback): `edit` with `debug: true` → `read_table` (the value is not changed);
  `exec_code` with `emailSend` (stop, the details), with `on_block: "skip"` (journal skipped, the code goes on), `tryCatch` around `emailSend` (still stopped),
  an error (`select` of a not existing table: error path + the error in the log), `commit: true` with a read-only code (saved), `log: ["flds"]` (the table of times),
  wrong `block` / `skip` + `commit` (errors), without `--creator` (`exec_code` unknown, `debug` — error). Unit: `new DryRun("all", ["email"])` — `check` done / stopped / after stop.
  Do not test `allow` of real kinds (the action is done).
- Mocks: `exec_code` with `getFromScript` + `mocks` with `match` (mocked, the result in the code), `{"email": true}` + a not mocked `getFromScript` (mocked, then stopped),
  `mocks` + `commit` / a rule without function and kind (errors). Help mocks without changing the structure: a harness that sets `help` / `codeAction` of a field of
  `aTable::$fields` by reflection (in memory), `execAction('<field>', …)` with `DryRun` — matching uri → mocked, other uri / `help_mocks` off → stop;
  `MCPCreator::schemaSection` — `external calls`. Unit: `DryRun::mocksFromHelp` (multi-line JSON, match, kind), `externalCalls`, `hasHelpMock`.
- search_codes: `{"q": "'crons'"}` (a field code with 3 lines), `{"external": true}` (fields with `(no mock)`, `ttm__custom_functions` row in data, `getFromScript` in a `format`),
  `word` (`status` ≠ `status_id`), `regex` (`table:\\s*'crons'`; `"("` — error), `table` of a calcs table (`version v1 (default)`), `in: ["data"]` (rows titled by name / function_name),
  `settings` + `off` (the count of switched-off codes), `context`, `offset` beyond the end, errors of `in` / `settings` / without `q` and `external`; without `--creator` — unknown tool.
  Unit (reflection, `newInstanceWithoutConstructor`): `pattern` + `matchLines` (ё/е, word, empty codes `=:` / `f1=: `), `linesText` (context, `…` gaps, a line > 300 cut around the match).
- search_codes inside cycles (there are no such fields in the system: a harness in a transaction with a rollback — `textType` totum for a param and a column of a calcs table, codes in `tbl` of two cycles):
  the note of the usual search and of `role_usage`, `cycles_table` by name / id, the same code in two cycles, a deleted row, `cycle`, `table`, another version of the table in a cycle, a globcalcs table,
  errors (not a cycles table, a calcs table of another cycles table, an unknown cycle, `cycle` without `cycles_table`, `settings`), 5000 cycles of 100 rows (memory).
- search_settings: `{"setting":"*","op":"contains","value":"1"}` (tables with `edit_roles`, fields `webRoles on`, the count of switched-off), `off: true` + `show`
  (`off: ["1"]`, `hidden`), `{"field_type":"button","setting":"pressableOnOnlyRead","op":"off"}` (scope fields by the filter), `{"scope":"tables","setting":"pagination","value":"0/0"}`,
  `cycles_access_type` `not_empty`, `like` (a part / `%`), `category` by title, `table` as a list + `versions`, `offset` beyond the end; errors: an unknown setting (lists of names),
  `op` without `value`, `scope`, `category`, `show: "*"`, a setting of tables with `field_type`; without `--creator` — unknown tool.
- codes_history: a harness in a transaction with a rollback — a setting that is not a code (no record), a code, line ends only (no record), switching off, a table code, a title of a table (no record), a new table and field,
  deleting them (the codes are kept), `CodesHistory::setSource` install (no record) / update, `updateSysTablesRows`; the filters, `diff`, `id`, `text`, a deleted table by its name; after the rollback there is no `_codes_history`.
- role_usage: `{"role": 1}` / by title (all the sections, the fields that work + the count of the switched-off), an unknown role (the list of roles).
- get_field_settings: `{"table":"users","fields":"*","settings":[…],"limit":6}` (columns, paging), `{"ids":[…, 99999],"field_category":"column"}` (not found), without `settings`.
- exec_code: a short result inline, `selectRowList` of `tables_fields` (> 5000 chars: `.json` in the folder of the agent + the beginning), `result_file: true`;
  HTTP: a harness `MCPServer(…, 'https://example.test', true)` — the curl link, `MCPFiles::linkData` of its token after the rollback of debug returns the file.
- The testing flow of "Testing an unknown system": `add_row` with `data` + `debug` (rolled back, no row after), `exec_code` with `a1=:` / `a2=:` / `a3=:` (the state of the last section),
  `exec_code` of a cron row `=: exec(code: #code)`, `setFormat` in `exec_code` — error (formats are not in action codes).
