# ARCHITECTURE.md — architectural patterns of Totum codes

Patterns that a creator (a person or an agent) must follow when writing Totum codes and building tables.
Read it before development, together with the sections of the functions you use (`read_docs {"function": …}`).
The language of the codes is described in the documentation ([DOCS.md](DOCS.md), page `syntax`); this file is about how to write them well.

> **AGENT: read this file whole and make notes of it in your own internal memory BEFORE you start the work** (the memory that your client keeps between sessions;
> no such memory — a notes file of the project). Write down the rules in short with the anchors of the sections, then check every code you write or change against the notes.
> In a new session read the notes first; open the file again when a rule is not clear or the file was changed.

- Repo: `docs/ARCHITECTURE.md`. Server: `https://<host>/docs/ARCHITECTURE.md`. MCP: `read_docs {"ref": "ARCHITECTURE"}` (several pages — go on with the `offset` of the answer), a pattern — `{"ref": "ARCHITECTURE#<anchor>"}`.
- A new pattern — a heading `## <a name="<anchor>"></a> …` (the anchor is unique in the file).
- **Priority.** Examples of the documentation, the training course and the how-to may be written in other ways (they are left as they are).
  When they differ from this file, **the patterns of this file have priority** — write new codes by them.
- One pattern — one section: the rule, why, an example, the traps. Examples use abstract names (`some_table`, `some_field`).
- This file is about writing codes. How a system is put together from tables, fields, settings and codes (tabs of cycles, tree anchors, stored fields and their recalculation,
  process variables, background calculations, autofill, `exec` of a field) — the section `patterns` of the docs with the examples of the B2M platform:
  `docs/ru/patterns/patterns.md`, MCP: `read_docs {"ref": "patterns/patterns"}`.

## <a name="code-layout"></a> Layout of a code — from the result to the sources
**Required for all Totum codes**: `code`, `codeAction`, `codeSelect`, formats, codes of tables and codes in rows of tables — when a new code is written and when an existing one is changed.
A Totum code is read **from the result to its sources**, not "first the definitions, then the result" like in imperative languages.

```totum
a1=: if(condition: $#nfv = 4; condition: $marker != ""; condition: $marked_count = 0; then: $add_receipt)

	~marker: $marked[0][marker_code]
		~marked: listFilter(list: $payments; key: "type" = "receipt")
			~payments: selectRowList(table: 'payments'; field: 'id'; field: 'type'; field: 'marker_code'; field: 'is_sent'; where: 'order_id' = #id)

	marked_count: listCount(list: $sent)
		~sent: listFilter(list: $payments; key: "is_sent" = true)

	add_receipt: insert(table: 'receipts'; field: 'order_id' = #id; field: 'marker' = $marker)
```

**Order of the lines**
- The first line is `=:` (or `a1=:`, `f1=:` …).
- Under it, one tab deeper, go the lines it calls, in the order it names them, with an empty line between the branches.
- Under every line, one tab deeper, go the lines that it uses, in the order it names them too.
- A line never stands above the line that uses it: selects are not "prepared" in advance.
- A source needed by one line stands right under that line.
- A source needed by several branches but not named by the first line (`~payments` above) stands under the first line that names it; the other branches refer to it upwards.

**A shared source inside a branch** — named both by the line of the branch and by lines deep inside it:
- usually it stands right under the line of the branch, before its other children: an empty line before and after, an indent **one tab more** than these children have;
- more rarely — after the whole branch, after an empty line.

```totum
=: $total

	total: if(condition: $payments = $#lc; then: 0; else: $paid_sum)

			~payments: selectRowList(table: 'payments'; field: 'amount'; field: 'is_paid'; where: 'order_id' = #id)

		paid_sum: listSum(list: $paid[[amount]])
			~paid: listFilter(list: $payments; key: "is_paid" = true)
```

**Indents and the zero column**
- The indents show the tree of dependencies, also when it is deep.
- A big subtree can be taken out of the depth into a separate block below — with the indent of the level it belongs to, not in the zero column.
- Only these lines stand in the zero column:
  - the lines of the sections (`=:`, `a1=:` …);
  - common helpers of the whole code, as separate blocks at the end: lines called like functions with `{var: …}` and the main select used by many blocks;
  - `catch:` — the very last.

**Comments** — only headings, no explanations of what a line does and why: the agent explains in its answer to the user, not in the code.
- `// REQUEST BODY` (capitals) — a block: the indent of the line it is the heading of, an empty line before and after;
- `// items` (small letters, usually the name of the line) — a section inside a block, an empty line before it.

**Nested blocks of code** (`` ```name:totum ``, page `syntax`, section `sx-text-inclusion`)
- a block stands right after the line that calls it (e.g. a button of a panel and its variables);
- a block common for several buttons — after the last of them;
- a block called by `catch` — at the very end, after `catch`.

**Check before saving**: for every line with an indent the line it stands under (one tab less) must name it as `$name`.
Exceptions: a shared source of a branch (an additional tab or after the branch), the blocks taken out, the source of `listReplace` (two tabs, see [below](#listreplace-layout)).
When you change a code of somebody else, keep its layout and do not rearrange the lines you do not change.

## <a name="fix-lines"></a> Fix lines with `~` when they are called more than once with the same value
> **ATTENTION: the most common error is not using `~`.** Every time you write or change a Totum code, check the lines that are called
> more than once with the same value and fix them with `~` (except the lines that depend on the element / iteration, see the trap below).

A line of a code is calculated every time it is referenced. If a line is used several times and its value does not change between the calls
(a select, a split of a string, a list built once), fix it with `~` — it is calculated once on the first call and the value is reused.
**This is extra important for performance**: an unfixed select used in several places (or inside an iteration) hits the database every time.

```totum
=: rowListCreate(field: "value" = $list; field: "title" = $list)
	~list: strSplit(str: #some_string; separator: ", ")
```

**Put `~` on every line with a select and on every line that is called more than once.** A select called once today gets its second call with the next change of the code,
and the unfixed line is not noticed then. The exceptions are the trap below and a select that is called both before and after a write
([fresh-after-set](#fresh-after-set)).

Trap — **`listReplace` and `while`**: a line that depends on the current element (`$#value_name`, `$#key_name`, the iterator of `while`, a `var` changed in the iteration)
must NOT be fixed — `~` keeps the value of the first iteration for all the following ones. Fix only what is the same for every iteration:

```totum
=: listReplace(list: json`[1, 2, 3]`; action: $item; value: "v")
	item: $#v + $count
		~count: listCount(list: $some_list)
```

Result `[4, 5, 6]` (`some_list` has 3 elements). With `~item: $#v * 10` the result is `[10, 10, 10]` — the first value for all elements.

## <a name="running-totals"></a> Totals of the previous rows — take the previous value with `select` and add the current one (code only on add)
> **ATTENTION: in simple tables and cycles tables a code of a row that selects ALL the previous rows is equal to a CRASH of the system UNDER LOAD** —
> the query becomes SLOWER with every new added row:

```totum
=: listSum(list: $before_list)
	before_list: selectList(table: $#ntn; field: 'amount'; where: 'client' = #client; where: 'paid' = true; where: 'date' < #date)
```

Every row reads all the previous rows of the client: the more rows, the slower every new row, and a recalculation of the table
(a change of the code, `recalculate`) reads the table again for every row — for N rows ~N²/2 values. `~` does not help: the select depends on the row.

Such totals are made by a field that is calculated **from the previous row**: one `select` takes the total of the previous row and the current value is added.
The field has the setting **«Execute the code only on add»** (`codeOnlyInAdd`) — the value is calculated once when the row is added and then it is stored:

```totum
=: $prev + $current
	~prev: select(table: $#ntn; field: 'paid_total'; where: 'client' = #client; where: 'date' <= #date; where: 'id' != #id; order: 'date' desc; order: 'id' desc)
	current: if(condition: #paid = true; then: #amount; else: 0)
```

`paid_total` — the total of the paid amounts of the client including the current row (the first row of the client: `$prev` = null, the result = `$current`);
the total before the row (`before` of the example above) = `paid_total` − `current`.
- Trap: the stored totals of the following rows do not change by themselves. When a row is added with a past date, or `amount` / `paid` / `date` / `client`
  of a row is changed, or a row is deleted — recalculate `paid_total` of the following rows of the client (from that date, in the order of `date`, `id`)
  in the action code of the change: `recalculate` with `field: 'paid_total'` executes a code «only on add» again.

## <a name="fewer-queries"></a> As few queries to the database as possible — several fields of one row by one `selectRow` with `~`
**Queries to the database are the most expensive part of a code** — write codes so that they make as few of them as possible.
Several `select` to the same row that take different fields are several queries. Replace them with one `selectRow` with all the fields,
fix it with `~` and take the values from it by `$line[field]`:

```totum
=: str`$company[name] ++ "ИНН" ++ $company[inn] ++ "КПП" ++ $company[kpp]`
	~company: selectRow(table: 'companies'; field: 'name'; field: 'inn'; field: 'kpp'; where: 'id' = #company)
```

Not so — three queries to the same row:

```totum
=: str`$name ++ "ИНН" ++ $inn ++ "КПП" ++ $kpp`
	name: select(table: 'companies'; field: 'name'; where: 'id' = #company)
	inn: select(table: 'companies'; field: 'inn'; where: 'id' = #company)
	kpp: select(table: 'companies'; field: 'kpp'; where: 'id' = #company)
```

- Without `~` every `$company[…]` makes the query again — the gain is lost.
- The same for several rows: several `selectList` with the same `where` — one `selectRowList` with all the fields.
- **One task — one select of a table**: take all the rows and fields the code needs by one `~rows: selectRowList(…)` and work with the list:
  a part of the rows — `listFilter`, a column — `$rows[[field]]`, the number — `listCount`, a piece — `listCut`. Do not select the same rows again with another `where`.

## <a name="exists-check"></a> "Is there such a row" — `select`, not `selectList`
To check that a row exists take one value by `select`: it reads one row. `selectList` / `selectRowList` + `listCount` read **all** the found rows — there may be a million of them.

```totum
=: if(condition: $exists != ""; then: "is"; else: "none")
	~exists: select(table: 'some_table'; field: 'id'; where: 'client' = #client)
```

If the rows themselves are needed further in the code, one `~selectRowList` is enough: compare it with `$#lc` ([empty-list](#empty-list)).

## <a name="mass-writes"></a> Many rows are written by one call — `setList`, `setListExtended`, `insertList`, `deleteList`
`set`, `insert` and `delete` change **one** row. Every call of a write function starts the core separately: the table is loaded, recalculated and saved, its action codes run.

| task | function |
|---|---|
| one value into many rows | `setList` |
| different values into different rows | `setListExtended` |
| add many rows | `insertList` |
| delete many rows | `deleteList` |

- **No `while` / `listReplace` with a write inside**: every iteration is a separate call of the core. Collect the lists first, then call the `*List` function once.
- **Do not call a write with an empty list** — check the list in the condition of the action:

```totum
=: if(condition: $ids != $#lc; then: $set)

		~ids: selectList(table: 'orders'; field: 'id'; where: 'client' = #id; where: 'status' = "new")

	set: setList(table: 'orders'; field: 'status' = "cancelled"; where: 'id' = $ids; log: true)
```

Trap: `where: 'id' = $ids` with an empty list finds nothing, but `where: 'id' != $ids` with an empty list finds **all the rows** of the table.

**Different values into different rows** — the lists of `field` and `where` are matched by position:

```totum
=: setListExtended(table: 'some_table'; field: 'some_field' = $rows[[value]]; where: 'id' = $rows[[id]]; log: true)
```

- One value in `field` goes into all the rows. Lists of different length are an **error**, nothing is written.
- `field: 'some_field' = "*NONE*"` switches the field off, `where: 'some_field' = "*ALL*"` switches the condition off.
- Trap: **`setList` with a list in `field` does not distribute the values** — every row gets the whole list.

## <a name="short-lists"></a> Short lists — inline `` json`…` ``, not a separate line with `listCreate`
A short constant list or `row` is written right in the parameter with the JSON literal instead of a separate line `listCreate(item: …; item: …)`:

```totum
=: rowListCreate(field: "value" = json`["ph", "temp"]`; field: "title" = json`["pH", "Temperature"]`)
```

```totum
=: if(condition: #status = json`[1, 3, 5]`; then: true; else: false)
```

- Values of the code can be put in the place of values (not keys): `#field`, `$line`, `$#var`, simple math — `` json`[#main_unit, $#nu]` ``
  (page `syntax`, section `sx-json-values`).
- A function call cannot be written inside `` json`…` `` — calculate it in a separate line and put `$line`.
- `listCreate` stays for lists built from many calculated parts or for long lists.

## <a name="keys-no-quotes"></a> Keys in square brackets — without quotes
A key of Latin letters, digits and `_` without spaces is written **without quotes**: `$row[some_key]`, `#field[some_key]`, `$rows[[some_key]]`, `$rows[0][some_key]`.

```totum
=: $row[client_name]
	~row: selectRow(table: 'orders'; field: 'client_name'; where: 'id' = #order)
```

Not so: `$row["client_name"]`. Quotes are only for keys with spaces, technical symbols or not Latin letters: `$row["Представление"]`, `$row["date.settings"]`.
A key from a line or a variable — `$row[$key]`, `$row[$#key]`.

## <a name="line-breaks"></a> A line break — `$#nl`, not `"\n"`
`"\n"` in a string of a Totum code is two characters, a backslash and `n`. A line break is `$#nl`:

```totum
=: str`"Order" ++ #order_num + $#nl + #comment`
```

## <a name="catch-sugar"></a> `=catch:` — the short form of `tryCatch`
`=catch: …` with a line `catch:` is a correct code: it is `tryCatch`, the text of the error is in `$#exception`. Do not "fix" it to `=: tryCatch(…)`:

```totum
=catch: $send

	send: emailSend(to: #email; title: "Order"; body: #text)

catch: insert(table: 'error_messages'; field: 'message' = $#exception; log: true)
```

## <a name="str-concatenation"></a> Strings: `str` right in the parameter, `++` instead of spaces inside quotes, `strAdd` with `'…'` for strings with `"`
`` str`…` `` is written **right in the parameter of the function** — not in a separate line that is only passed to the parameter:

```totum
=: set(table: 'some_table'; field: 'some_field' = str`"Заказ №" ++ #order_num`; where: 'id' = #id)
```

Not so:

```totum
=: set(table: 'some_table'; field: 'some_field' = $text; where: 'id' = #id)
	text: str`"Заказ №" ++ #order_num`
```

A separate line is needed only when the string is used in several places (then fix it with `~`, see above).

In the `` str`…` `` sugar join the parts with a space by `++`, do not put the space inside the quoted text (`"Счёт № " + …`).
`+` joins without a space:

```totum
=: str`"Счёт №" ++ #order_num + $#nl`
```

Result for `order_num` = 15: `Счёт № 15` and a new line.

A string with double quotes `"` inside cannot be written in `` str`…` `` — use `strAdd` and wrap such parts in single quotes `'…'`:

```totum
=: strAdd(str: 'Заказ "'; str: #order_num; str: '"')
```

Result: `Заказ "15"`.

## <a name="math-inline"></a> Simple math — `` math`…` `` right in the parameter
Simple math (add, subtract, multiply, divide) is written with `` math`…` `` **right in the parameter of the function** — not in a separate line.
Without `math` the operations of a line are done from left to right (`10 + 10 / 2` = 10); `math` keeps the mathematical order and brackets:

```totum
=: set(table: 'some_table'; field: 'some_sum' = math`#price * #quantity - #discount`; where: 'id' = #id)
```

```totum
=: if(condition: math`#a + #b / 2` > 15; then: true; else: false)
```

- A function call cannot be written inside `` math`…` `` — calculate it in a separate line and put `$line`.

## <a name="user-formats"></a> Dates and numbers for users — `dateFormat` and `numFormat`
When a date or a number (money, amounts, quantities) is put into a text for a user — a message, a notification, a comment, an email, a text of a window —
format it with `dateFormat` / `numFormat`. Do not output the raw values `2026-11-24` / `1234567.5`:

```totum
=: str`"Счёт от" ++ $df ++ "на сумму" ++ $nf`
	df: dateFormat(date: #date; format: "d.m.Y")
	nf: numFormat(num: #sum; decimals: 2; decsep: ","; thousandssep: " "; unittype: " ₽")
```

Result: `Счёт от 24.11.2026 на сумму 1 234 567,50 ₽`.
- Only the text for a person is formatted. Values that are written into fields, compared or passed to other functions stay raw
  (a formatted date / number is a string and is not compared as a date / number).

## <a name="line-names"></a> Names of lines of common functions
Lines with these functions have historical names — use them:

| function | line | several in one code |
|---|---|---|
| `dateAdd` | `dadd` | `dadd_***` |
| `numFormat` | `nf` | `nf_***` |
| `dateFormat` | `df` | `df_***` |

`***` — what the line is about: `dadd_start`, `nf_sum`, `df_created`. `dateAdd` is always `dadd`, also when it subtracts (a negative number):

```totum
=: select(table: 'some_table'; field: 'some_field'; where: 'date' >= $dadd_start; where: 'date' <= $dadd_end)
	dadd_start: dateAdd(date: $#nd; days: -7; format: "Y-m-d")
	dadd_end: dateAdd(date: $#nd; days: 7; format: "Y-m-d")
```

## <a name="empty-list"></a> Check of an empty list — compare with `$#lc`, not with `""`
A list is checked on empty by the comparison with the empty list `$#lc`: `$list = $#lc` / `$list != $#lc`.
The comparison `$list = ""` is a check of the **entry of an empty value into the list** (lists are compared by intersection, page `comparisons`):
it is `true` also for a list that is not empty but has one empty element.

```totum
=: if(condition: $list = $#lc; then: 0; else: $sum)
	~list: selectList(table: 'some_table'; field: 'some_field'; where: 'some_param' = #id)
	sum: listSum(list: $list)
```

Trap: for `` json`[1, "", 2]` `` the condition `$list = ""` is `true`, `$list = $#lc` is `false`.

## <a name="fresh-after-set"></a> After `set` into the current row — the new value by `select` / `@table…`, not by `#field`
`#field` is taken **at the start of the execution of the code** and does not change until its end. When an action code changes the current row
(`set`, `setList`… into `$#ntn` with `where: 'id' = #id`) and the following lines of the chain must use the new value
(of the changed field or of the fields recalculated after the change), read it from the table by `select` or its short form `@table.field[#id]` —
`#field` gives the cached start value:

```totum
=: listCreate(item: $set; item: #status; item: $new_status; item: @some_table.status[#id])
	set: set(table: $#ntn; field: 'status' = "done"; where: 'id' = #id)
	~new_status: select(table: $#ntn; field: 'status'; where: 'id' = #id)
```

Result for `status` = `"new"`: `[null, "new", "done", "done"]` — `#status` is still the start value.
- Trap: do not fix with `~` a select line that is called both before and after the `set` — `~` keeps the value of the first call (the old one).

## <a name="listreplace-layout"></a> Layout of `listReplace`
The line that gives the source `list` has an **additional** indent — **two** tabs, the lines of `action` (and their nested lines) — one tab and deeper.
**This is important**: the reader sees at once what is iterated and what is done with every element. Do not write the source line with one tab like an `action`:

```totum
=: listReplace(list: $rows; action: "total" = $total; value: "row")
		~rows: selectRowList(table: 'order_items'; field: 'id'; field: 'price'; field: 'quantity')
	total: $#row[price] * $#row[quantity]
```

Result: every row of `rows` gets the key `total` = `price` × `quantity`.

## <a name="listreplace-var"></a> Passing the result of one `action` of `listReplace` to the next one — `var`
When `listReplace` has several `action` executed one after another and the next one needs the result of the previous one,
the previous `action` writes its result into a variable with `var` (the name of the variable = the name of the line), the next one reads it as `$#name`.
The value of `var` is calculated in its own line `var_<name>`:

```totum
=: listReplace(list: json`[1, 2, 3]`; action: $action_row; action: $next_step; value: "v")
	action_row: var(name: "action_row"; value: $var_action_row)
		var_action_row: $#v * 10
	next_step: $#action_row + 1
```

Result `[11, 21, 31]`: the result of `listReplace` is the value of the last `action`.
- Do not fix these lines with `~` (see the trap above) — they change on every element.
- The names of variables must be unique in the code and must not cross the variables of `listReplace` / `while` (`value`, `key`, `iterator`).
