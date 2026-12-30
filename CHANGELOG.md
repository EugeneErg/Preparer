# Changelog

## Unreleased

## 0.169.1 — 2026-12-30

- **Fixed in MySQL: `EXISTS` and `IN` of an outer join.** `LEFT JOIN b ON b.id = a.n AND EXISTS (…)`, and an inner query with them before `RIGHT JOIN`, gave rows that do not meet the condition. The fault is of MySQL itself (8.0.46); it is written around.

## 0.169.0 — 2026-12-30

- `$query->also('key', $orders->id, $rows)`: the same list with one value more, of other rows; the arrays inside it stay. For those who read a query in portions.
- **An aggregate of groups is read by the queries beside them**: `EXISTS (FROM returns r WHERE r.total = x.max(o.total))`, also in the condition of `CORRELATE`; it was refused as not supported yet. A source inside a query of FROM is named in EXISTS by its own name.
- `FULL JOIN` in MySQL with the first rows of a join: ordered by the keys of all its tables they are always the same, and are not refused.
- **Fixed in MySQL: `INTERSECT` and `EXCEPT` with NULLs, or joined to other tables, gave rows they do not have.** The fault is of MySQL itself (8.0.46); it is written around.
- **Fixed in PostgreSQL: the place of NULL in ORDER BY of a window function** of a query joined by `LEFT JOIN`.

## 0.167.1 — 2026-12-30

- **A PHP date as a parameter**: `at > :since` with `['since' => new DateTimeImmutable('-1 day')]`, refused before; given with the string at once it lost its offset beside a column of moments.
- Fixed in MySQL: a PHP date with a time was equal to no day of a `date()` column; it is its day, as in PostgreSQL.
- **Fixed: `(NOT a) IS NULL` was written as `NOT a IS NULL`**, which is of the opposite meaning; `c = (NOT a)` was an error of PostgreSQL. NOT is in parentheses beside another operator.
- **Fixed: `ORDER BY name IS NULL` (and GROUP BY) lost `IS NULL`** when `name` was selected.
- **Fixed: constants with no column beside them.** `SUM(10)`, `COUNT(3)`, `3 IN (10, id)`, `'ab' IS NULL`, `ABS(-2)`, `ORDER BY FALSE`, a constant in GROUP BY were errors of PostgreSQL; `ROUND(0.25, 1)` was rounded there as a float.
- **Fixed: `MIN` and `MAX` of a boolean** in PostgreSQL, also in a window; the place of NULL in `ORDER BY a OR b` in MySQL.
- **Fixed: texts with no column beside them were compared in MySQL without case**: `'Ann' LIKE '%a%'`, `POSITION('A' IN 'ab')`. `NULLIF` of two times lost parts of a second there.

## 0.167.0 — 2026-12-30

- **Arrays and lists inside a row of the result** (docs/nested.md): `$q->select(['id' => $o->id, 'user' => ['id' => $u->id, 'name' => $u->name]])`; `$own->list(['id' => $o->id])` — the rows attached by `correlate()` as a list, each value of its type; in strings `ROW(u.id, u.name) AS "user"`, `o.list(o.id, o.total) AS orders`.

## 0.166.0 — 2026-12-30

- **A list for `IN` given when the query is run**: `IN (:ids)`, `->in(Sql::param('ids'))` with `['ids' => [1, 2]]`; an empty one finds nothing, and `NOT IN` of it everything.

## 0.165.1 — 2026-12-30

- Fixed in PostgreSQL: where `CASE`, `COALESCE`, `NULLIF` choose of constants only, `SUM(CASE WHEN … THEN 1 ELSE 0 END)`, they were texts: the query failed, or compared 10 and 9 as texts.
- Fixed: a PHP date with an offset inside `CASE` or `COALESCE`, written into a column of moments or compared with one, lost the offset: another moment.

## 0.165.0 — 2026-12-30

- **Enums of PHP** (docs/enums.md): `Column::enum(Status::class)`, `Column::integer()->cases(Level::class)`; `->equals(Status::Paid)`, `->in(…)`, `insert()`, `update()`, `['status' => Status::Paid]` of a parameter take a case, and rows come with cases.

## 0.164.1 — 2026-12-30

- `Values` takes rows with their keys in any order, and says which keys a row lacks.

## 0.164.0 — 2026-12-30

- In MySQL a `LEFT JOIN` of a described table by its whole key, from which nothing is read, is not written: the rows are the same, and the table is not looked into (PostgreSQL leaves it out by itself).

## 0.163.0 — 2026-12-30

- Fixed: `.5` and `5.` were not read in strings.
- Fixed: an aggregate of an aggregate of the same query, `$q->max($q->count())`, was sent as `MAX(COUNT(*))`, which no database takes; it is refused, with what to write.
- `NOT (a OR COUNT(*) > 4)`: the condition on `a` stands in `WHERE`, so fewer rows are grouped.

## 0.162.1 — 2026-12-30

- Fixed: a number with an exponent, `1e5`, was not read in strings.

## 0.162.0 — 2026-12-30

- **Who is connected**: `Sql::currentUser()`, in strings `CURRENT_USER`: `anna` in PostgreSQL, `anna@localhost` in MySQL.

## 0.161.0 — 2026-12-30

- **Times of day** are a type of their own, `TimeType`: `$shops->opens->less('10:00')`, `->hour()`, `->plus(1, TimeUnit::Hour)` on around the clock, `$closes->since($opens)`, `->format('H:i')`, `$at->time()`, `Sql::currentTime()`; in strings `TIME '10:00'`, `CURRENT_TIME`, `CAST(at AS time)`.
- Changed: a column of `time` is no more a text: `->like()` and others of texts are after `->toString()`. A fraction is read without zeros at its end, `10:00:00.5` in both databases.
- Fixed: a CHECK with `DATE '…'` read from MySQL could not be made anew.
- Fixed: `DEFAULT DATE '…'` of a column was refused by MySQL.

## 0.160.2 — 2026-12-27

- Fixed: in strings `ORDER BY name …`, `DISTINCT ON (name …)` with a selected column lost what stands after its name: `COLLATE`, `->`, `[i]`, `AT TIME ZONE`. The rows came in another order.
- Fixed: `FROM ONLY orders` was read as a table named ONLY; now it is refused.

## 0.160.1 — 2026-12-27

- Fixed: `LOCK TABLE` refused in MySQL at READ COMMITTED says how to set the connection; its former advice did not help.

## 0.160.0 — 2026-12-27

- **Messages between connections** (PostgreSQL): `new Notify('orders.paid', '5')`, `new Listen('orders.paid')`, `new Unlisten()`, `$body->notify(…)` in triggers; in strings `NOTIFY "orders.paid", '5'` (docs/notify.md).

## 0.159.0 — 2026-12-27

- **ANALYZE**: `new AnalyzeTable($orders)`, in strings `ANALYZE orders`; in MySQL what went wrong is an error and not a row of the answer (docs/explain.md).

## 0.158.0 — 2026-12-27

- **LOCK TABLE**: `new LockTable($orders)`, `new LockTable($orders, TableLock::Share, noWait: true)`, in strings `LOCK TABLE orders IN EXCLUSIVE MODE`; in MySQL by a locking read of the whole table (docs/locks.md).

## 0.157.0 — 2026-12-26

- **Locks of a name**: `$report = new NamedLock('report')`, `$report->take(wait: 5)`, `$report->release()`, in strings `GET_LOCK('report', 5)`, `RELEASE_LOCK('report')` (docs/locks.md).

## 0.156.0 — 2026-12-26

- **The plan of a query**: `new Explain($query)`, `new Explain($query, analyze: true)`, in strings `EXPLAIN [ANALYZE] SELECT …`; its answer is one text (docs/explain.md).

## 0.155.2 — 2026-12-26

- Fixed in PostgreSQL: a range of dates given as texts, `Range::of('2026-05-01', '2026-05-04')`, was refused when written into a column; its ends were taken for numbers. A text with an offset, `'2026-05-01 10:00:00+03:00'`, in a range of moments kept no offset.

## 0.155.1 — 2026-12-26

- Fixed in MySQL: a change of type with `using:` that has failed is undone, and `isAtomic()` tells so now; a migration stopped as interrupted.

## 0.155.0 — 2026-12-26

- **Rights on rows** (PostgreSQL): `new CreatePolicy('own', $orders, fn ($orders) => $orders->user_id->equals($user()))`, `DropPolicy`, `new AlterTable($orders, rowSecurity: RowSecurity::Forced)`; in strings `CREATE POLICY own ON orders USING (…)` (docs/policies.md).

## 0.154.0 — 2026-12-26

- **Triggers of a statement** (PostgreSQL): `new CreateTrigger('totals', $orders, after: [Change::Insert], forStatement: true, body: fn (Table $new, Table $old, TriggerBody $body) => …)`; in strings `REFERENCING NEW TABLE AS n FOR EACH STATEMENT` (docs/triggers.md).

## 0.153.0 — 2026-12-26

- **Partitions**: `$events->partitionByRange('at', ['y2026' => Range::of('2026-01-01', '2027-01-01')])`, `partitionByList()`, `partitionByHash()`; `new AlterTable($events, partitions: ['y2027' => Range::of(…), 'y2025' => Partition::drop(), 'y2024' => Partition::detach()])`; in strings `PARTITION BY RANGE (at) (PARTITION y2026 FOR VALUES FROM (…) TO (…))` (docs/partitions.md).
- Changed: `$db->schema()->tables()` in PostgreSQL gives no partitions, only the tables they are of.

## 0.152.0 — 2026-12-26

- **How old values become new ones** when a column changes its type: `Column::integer()->change(using: fn ($old) => $old->replace(' y', '')->toInteger())`, in strings `SET DATA TYPE integer USING …`; in MySQL too, by a column beside.
- Fixed: `ALTER TABLE` of a table not described with another type and a `CHECK` in one statement failed in PostgreSQL.

## 0.151.0 — 2026-12-26

- **A rule of a column**: `$email = Column::varchar(255)->check(fn ($v) => $v->like('%@%'))`, a type of your own for any number of tables; changed by `Column::keep()->check(…)`, taken away by `->withoutCheck()`.
- Changed: `CHECK (…)` of a column in strings is named after it, `orders_total_check`, not by a hash. `MODIFY COLUMN … CHECK (…)` lost its CHECK; it does not now.

## 0.150.0 — 2026-12-25

- **Ranges that may not overlap**: `$bookings->unique(['room'], withoutOverlaps: 'during', where: $bookings->cancelled->not())`, in strings `UNIQUE (room, during WITHOUT OVERLAPS) WHERE (…)`: a room is not booked twice for the same time. PostgreSQL's `EXCLUDE`; in MySQL triggers and a table of locks of our own (docs/ddl.md).

## 0.149.0 — 2026-12-25

- **Keys checked at COMMIT**: `->references($users->id)->deferrable()`, the same of `unique()` and `primaryKey()`, `$t->unique([…], deferrable: true)`, `new SetConstraints(deferred: true)`; in strings `DEFERRABLE INITIALLY DEFERRED`, `SET CONSTRAINTS ALL DEFERRED`. PostgreSQL's; MySQL has no such thing and refuses.

## 0.148.0 — 2026-12-25

- **Columns beside those of an index**: `Index::on('user_id')->include('total')`, `CREATE INDEX … (user_id) INCLUDE (total)`; in MySQL they stand last in the index.
- **An index of what is inside**: `Index::on('tags')->gin()`, `USING gin (tags)`, of arrays and JSON; in MySQL a multi-valued index of an array of whole numbers or strings (docs/ddl.md).
- Changed: in `WHERE` and `ON` the conditions `has()`, `contains()`, `overlaps()` of an array column are written by the database's own operators, so that an index is of use to them; no index was before.

## 0.147.0 — 2026-12-25

- **Temporary tables**: `new CreateTable($t, temporary: true)`, the same of `CreateTableAs` and `CreateTableLike`, `new DropTable([$t], temporary: true)`; in strings `CREATE TEMPORARY TABLE`, `DROP TEMPORARY TABLE`. Made and dropped inside a transaction in both databases. `onCommit: OnCommit::Drop` and `DeleteRows` are PostgreSQL's.

## 0.146.0 — 2026-12-25

- **Sequences**: `$numbers = new Sequence('doc_numbers', start: 100, step: 5)`, `new CreateSequence($numbers)`, `$numbers->next()`, `RestartSequence`, `DropSequence`, `$db->schema()->sequences()`; in strings `CREATE SEQUENCE … START WITH 100 INCREMENT BY 5`, `NEXT VALUE FOR doc_numbers`. In MySQL a table and a function of our own do it, by the same rules: no number twice, not after `ROLLBACK` either, and nobody waits (docs/sequences.md).

## 0.145.0 — 2026-12-25

- **Comments of tables and columns**: `$goods->comment('Goods')`, `Column::integer()->comment('With VAT')`, changed by `Column::keep()->comment('…')` and `new AlterTable($goods, comment: '…')`; in strings `COMMENT ON TABLE goods IS '…'`, `COMMENT ON COLUMN goods.price IS '…'`. Reading the schema gives them back.
- Changed: in PostgreSQL `->change()` of a column without `->comment()` takes its comment away, as MySQL does.

## 0.144.0 — 2026-12-25

- **More functions of numbers**: `->widthBucket(0, 100, 5)`, `->gcd($b)`, `->lcm($b)`, `->factorial()`, `->bitCount()`, `->toHex()`, `Sql::pi()`, and of characters `->ascii()`, `Sql::chr(1046)`; in strings `WIDTH_BUCKET`, `GCD`, `LCM`, `FACTORIAL`, `BIT_COUNT`, `TO_HEX`, `PI`, `ASCII`, `CHR`. MySQL, which has few of them, answers as PostgreSQL.

## 0.143.0 — 2026-12-25

- In MySQL `->initcap()`, `->stripNulls()` and `->translate()` by lists of columns work too; they were refused.

## 0.142.0 — 2026-12-25

- **More of JSON**: `->remove('to', 'zip')`, `->length()` of a list, `->keys()`, `->stripNulls()`, and the members as rows, `Unnest::members($o->prices)` with `->key()` and `->value()`; in strings `JSON_REMOVE(data, '$.to.zip')`, `JSON_ARRAY_LENGTH`, `JSON_KEYS`, `JSON_STRIP_NULLS`, `FROM JSON_EACH(o.prices) AS m`. JSON of another kind fails in both databases.

## 0.141.0 — 2026-12-25

- **More functions of dates**: a text read by a format, `->toDateTime('d.m.Y')`, `CAST(s AS date FORMAT 'DD.MM.YYYY')`, one that is not written so fails; `Sql::makeDate(2026, 2, 28)`, `Sql::makeTimestamp(…)`, `$t->seconds->toTimestamp()`, `->lastDay()`, `->dateBin(new DateInterval('PT15M'))`, `Sql::localTimestamp()`; in strings `MAKE_DATE`, `MAKE_TIMESTAMP`, `TO_TIMESTAMP`, `LAST_DAY`, `DATE_BIN`, `LOCALTIMESTAMP`.

## 0.140.0 — 2026-12-25

- **More functions of strings**: `->repeat(3)`, `->splitPart('@', 2)`, `->split(',')` into an array and `$array->toString(', ')` back, `Sql::concatWs(' ', $a, $b)`, `->overlay('***', 5, 3)`, `->translate('ab', 'xy')`, `->initcap()`, `->encode(Encoding::Hex)`, `->decode(Encoding::Base64)`, `->octetLength()`; in strings `REPEAT`, `SPLIT_PART`, `STRING_TO_ARRAY`, `ARRAY_TO_STRING`, `CONCAT_WS`, `OVERLAY`, `TRANSLATE`, `INITCAP`, `ENCODE`, `DECODE`, `OCTET_LENGTH`. The answers are PostgreSQL's in both databases.

## 0.139.0 — 2026-12-25

- **`MERGE` at the end of a chain**: `(new Rows())->from($delivery)->merge($stock, $delivery->id->equals($stock->id))->whenMatchedUpdate([…])->whenNotMatchedInsert([…])`; `new MergeQuery(…)` is the same.
- **What the source has not**: `->whenNotMatchedBySourceDelete()`, `…Update([…])`, `…Nothing()`, `WHEN NOT MATCHED BY SOURCE THEN DELETE`; and the rows a `MERGE` has changed, `$merge->select([…])`, `RETURNING …`. PostgreSQL has both from version 17; in MySQL they are made by `Connection`.
- `OVERRIDING SYSTEM VALUE` in the insert of a `MERGE`: `->whenNotMatchedInsert([…], overriding: Overriding::System)`.
- In MySQL a `MERGE` of one action for each case is three statements, nothing is read into PHP and no key of the table is needed.
- Changed: each `when…()` of `MergeQuery` returns another query, as everything else does; what it was called on stays as it was.
- Fixed in MySQL: a condition or a value of `MERGE` that reads the same table by a subquery saw it half changed; with several clauses it is refused now.

## 0.138.1 — 2026-12-25

- Fixed in MySQL: `MERGE` from rows that are others each time, `ORDER BY RANDOM() LIMIT 3` or a limit without an order, changed other rows than it inserted by, more than the three; so did a condition with `RANDOM()`. The rows are read there by several statements, and such a `MERGE` is refused.

## 0.138.0 — 2026-12-25

- **What a row was before its change**: `$raise->select(['was' => $orders->old()->total, 'now' => $orders->total])`, in strings `RETURNING old.total AS was, total`. PostgreSQL says it itself from version 18; before it, and in MySQL, the rows of an UPDATE are locked and read first. Of an upsert it is PostgreSQL 18 only.
- Changed: the row not inserted is asked of the table, `$products->excluded()->stock`, so an upsert is one chain; `$insert->excluded($products->stock)` is gone.

## 0.137.0 — 2026-12-25

- **NULLs that are equal in a unique key**: `Index::on('email')->unique(nullsEqual: true)`, the same of a column and of `$t->unique([…])`; in strings `NULLS NOT DISTINCT`. The second NULL is a duplicate then. PostgreSQL has it from version 15, MySQL has not.

## 0.136.1 — 2026-12-25

- Fixed: `timestamp(0) with time zone` and `time(3) with time zone` in strings; the size was taken only after the words, `timestamp with time zone(0)`, which is not SQL and is refused now.

## 0.136.0 — 2026-12-25

- **The key of an upsert** may be of expressions, `->onConflictUpdate([$users->email->lower()], […])`, `ON CONFLICT (LOWER(email))`, and of an index of some rows, `among: $users->deleted_at->isNull()`, `ON CONFLICT (email) WHERE deleted_at IS NULL`.
- In MySQL a key is taken for any table, described or not: MySQL finds the row by any unique key, so the row found is compared by the one asked for, and when it is another one the statement fails. It was refused when the table was not described or had more keys, and **was silent** about a unique key described in `indexes:` — the row of another person could be changed.
- Changed: `->onConflictDoNothing(['email'])` takes a list, as `onConflictUpdate()` does; it was `onConflictDoNothing('email')`.

## 0.135.0 — 2026-12-25

- **A tree that goes in a circle, and the order of a tree**: `Recursive::of($roots, $step, cycle: ['id'])` stops at a row that has been on the way to itself and marks it, `$tree->looped()`; `->orderBy($tree->depthFirst('name'))` is branch after branch, `breadthFirst('name')` level after level. In strings `CYCLE id SET looped USING path`, `SEARCH DEPTH FIRST BY name SET ord`. PostgreSQL has them from version 14; for older ones and for MySQL, which has none, they are made there.

## 0.134.0 — 2026-12-25

- **More aggregates**: different pairs, `->count([$o->city, $o->street], distinct: true)`, `COUNT(DISTINCT a, b)`; `->anyValue($x)`, `ANY_VALUE(x)`; `STDDEV_POP`, `VAR_POP`, `COVAR_POP` by `population: true`; the line through points, `->regression($y, $x)->slope()`, `REGR_SLOPE(y, x)` and the rest of them. The answers are the same in both databases.

## 0.133.0 — 2026-12-25

- **A sample of a table**, `TABLESAMPLE` of the standard: `$some = $orders->sample(10)` is about 10 percent of its rows by chance, `seed: 5` the same ones again, `pages: true` by whole pages; in strings `FROM orders o TABLESAMPLE BERNOULLI (10) REPEATABLE (5)`, `SYSTEM`. MySQL has none, it is made there. **Changed**: `tablesample` is a word of the language now, a column named so is written in quotes.

## 0.132.0 — 2026-12-25

- **Whether JSON has another in it**: `$o->data->contains(['vip' => true, 'to' => ['city' => 'Haifa']])`, in a string `data @> CAST('{"vip": true}' AS json)`. The answers are PostgreSQL's in both databases: MySQL's `JSON_CONTAINS` finds `1` in `[[1]]` and `{"a": 1}` in `{"a": [1]}`.

## 0.131.0 — 2026-12-25

- **A key and an index of JSON may be counted**: `$o->data->get($user->lang)`, `->get('items', $o->n->minus(1))`, `->column($user->lang, Column::text())`; in strings `data -> u.lang`, `data -> ('price_' || u.lang)`.
- Changed: `->` in strings binds tighter than operators, `doc -> 'a' || doc -> 'b'` joins two members; it took `'a' || doc` for the key, as PostgreSQL does, and refused it.
- Fixed in PostgreSQL: an index of a number or a text, `'4' -> 0`, gave the value itself; it is NULL, as in MySQL.

## 0.130.0 — 2026-12-25

- **One table twice in a string**: `FROM {$users} a JOIN {$users} b ON …`, in subqueries too, without `copy()`. `{$users}.id` there is the one without a name of its own, and an error when both have names.

## 0.129.0 — 2026-12-25

- **Several tables by one statement**: `$rows->update($orders, […])->update($users, […])`, `$rows->delete($orders, $users)`; in strings `UPDATE orders o JOIN users u ON … SET o.status = 'paid', u.n = u.n + 1`, `DELETE o, u FROM orders o JOIN users u ON …`. Each row is changed once, every value is what it was before the statement — in MySQL too, whose own `UPDATE a JOIN b` counts the second table's values after the first is changed.
- Fixed: `UPDATE a JOIN b … SET b.x = 1` set `x` of `a`.
- `UPDATE` and `DELETE` through a chain of tables, `UPDATE items i JOIN orders o ON … JOIN users u ON u.id = o.user_id SET n = o.n`, by a condition with a subquery over a joined table, and with values of the rows of a change in `from()`; it was refused, "A value is taken from a subquery used only in EXISTS".

## 0.128.0 — 2026-12-25

- **Members of JSON are set, the rest left as it was**: `$rows->update($o, ['data' => $o->data->merge(['client' => 'x', 'to' => ['zip' => '5'], 'items' => [1 => ['price' => 10]]])])`, in a string `SET data.client = 'x', data.to.zip = '5', data.items[1].price = 10`. Which element or name, may be an expression: `"{$o->n}" => …`, `data.items[o.n]`. By the description names and kinds of values are checked, dates and decimals are written as they are read.
- Changed: an array in `->merge([…])` goes inside, `['to' => ['zip' => '5']]` sets the zip alone; it wrote the whole of `to`. Whole is `Sql::json([…])`, and `||` in strings joins as before.
- Members of `$insert->excluded($t->data)` are read, `->client`.

## 0.127.1 — 2026-12-24

- Fixed in MySQL: computed text — a member of JSON, `JSON_VALUE`, an element of an array, a number as text — was compared by the rules of the connection: `'Ann'` was `'ANN'` in conditions, `GROUP BY` and `COUNT(DISTINCT …)`, and beside a column of our tables the query failed, "Illegal mix of collations". Now case counts, and beside a column its own rules and its index work.

## 0.127.0 — 2026-12-24

- **One list for every query**: `$rows->select([…])`, `$rows->insert($t, […])`, `$rows->update($t, […])`, `$rows->delete($t)`. In full, `new InsertQuery($t, new SelectQuery([…], $rows))`, `new UpdateQuery($t, new SelectQuery([…], $rows))`. `(new Rows())->insert($t, […])` is one row.
- **A change is a source of rows**: `$insert->select(['id' => $orders->id])` instead of `returning()`, `from($insert)` instead of `from($insert->returning([…])->rows())`; what other queries take of it, columns of its table, it returns.
- Fixed in MySQL: rows inserted by `orderBy()` are numbered in that order; it was lost.
- Removed: `set()`, `returning()` and `rows()` of changes; `from()`, `correlate()`, `where()`, `orderBy()` and `limit:` of `UpdateQuery` and `DeleteQuery`. `(new UpdateQuery($t))->set($v)->where($c)` is `(new Rows())->from($t)->where($c)->update($t, $v)`, `(new InsertQuery($t))->set($v)` is `(new Rows())->insert($t, $v)`.
- Changed: `onConflictUpdate()`, `onConflictDoNothing()` and `overriding()` return another insert and leave this one as it is.

## 0.126.0 — 2026-12-24

- **Members of described JSON by a dot in strings**: `o.data.client`, `o.data.items[1].price`, `WHERE data.client = 'Ann'`, `UNNEST(o.data.items) AS i` with `i.name`, `i.price`. Types are those of `Column::json([…])`; a name that may be both a column and a member is refused, not guessed.
- Changed: `->at(i)` past the end of a list read from JSON is NULL, as a member that is not there; it was an error. Of a column of arrays it is an error still, as the standard has it.
- `SET data.client = …` is refused with a hint; it set a column `client`.

## 0.125.0 — 2026-12-24

- `doc || CAST('{"a": 1}' AS json)`, in objects `->merge(['a' => 1])`: two of JSON joined, as PostgreSQL does it, in both databases. Fixed: in MySQL `||` of JSON gave their texts one after another. JSON `||` a text is refused.

## 0.124.0 — 2026-12-24

- `JSON_TABLE(json, '$.items[*]' COLUMNS (n FOR ORDINALITY, name text, price numeric(10, 2) PATH '$.price', NESTED PATH '$.tags[*]' COLUMNS (tag text PATH '$')) ERROR ON ERROR) AS t` of the standard, in both databases; in objects it is `Unnest`.
- `[*]` in JSON paths, each element: `JSON_QUERY(doc, '$.items[*].price' WITH WRAPPER ERROR ON ERROR)`, in objects `->path('items', JsonStep::Each, 'price')`.

## 0.123.1 — 2026-12-24

- Fixed in MySQL: a condition or an expression of `GROUP BY` and `ORDER BY` was lost when two were alike, `$d->path('x')->value(SqlType::Integer)->abs()->equals(1)->and($d->path('y')->…->abs()->equals(1))`, `$a->count()` of two arrays read from JSON. MySQL compares subqueries inside functions by the beginning of their text, with `?` for values; those that are not the same are now marked apart, `(/*2*/SELECT …`.

## 0.123.0 — 2026-12-24

- **What JSON holds is described as columns are**: `Column::json(['client' => Column::json(['name' => Column::text()]), 'items' => Column::array(Column::json(['price' => Column::decimal(10, 2)]))])`. Its members are values of their types, `$o->data->client->name`, for PHPStan too; a list of objects is unnested into rows, `Unnest::of($o->data->items)`, `$item->value()->price`. What is not described is said where it is read, `$o->data->column('name', Column::text())`. A member that is not there or is JSON null is NULL, one of another kind fails.
- `->asArray(Column::json([…]))`: an array of JSON values, read by `at()`, `count()`, `trim()` and `Unnest`.
- Changed: `Column::json()` takes the members first: `Column::json(verbatim: true)`, not `Column::json(true)`.
- Fixed: `Unnest::of($json->asArray(…))` failed in MySQL, "Unknown column".

## 0.122.0 — 2026-12-24

- **The number of rows may be a parameter**: `new Rows(limit: Sql::param('n'), offset: Sql::param('from'))`, `LIMIT :n OFFSET :from`, `FETCH FIRST :n ROWS WITH TIES`, `new DeleteQuery($t, limit: Sql::param('n'))`: one query for every page.

## 0.121.0 — 2026-12-24

- Fixed: a date and time written into a `DATE` in MySQL, `2026-12-31 23:59:59.9`, became the next day: MySQL rounds it. Its day is written, as in PostgreSQL.
- **More parts of a date**: `->extract(DatePart::Week)`, `Quarter`, `IsoYear`, `DayOfYear`, `Epoch`, `Microsecond`, in a string `EXTRACT(WEEK FROM at)`, `QUARTER`, `ISOYEAR`, `DOY`, `EPOCH`, `MICROSECOND`. Weeks are of ISO in both databases.

## 0.120.0 — 2026-12-24

- **Strings compared by the rules of a language**: `$users->name->collate(Language::Swedish)`, in a string of SQL `name COLLATE sv`. 48 languages both databases order the same way; other rules go by the name the database has for them, `->collate('my_rules')`, `COLLATE "my_rules"`.
- **Rules of your own**, PostgreSQL only: `new CreateCollation('natural', Language::English, numeric: true)`, `CREATE COLLATION natural (provider = icu, locale = 'en-u-kn-true')`; also `ignoreCase`, `ignoreAccents`, `upperFirst`; `DropCollation`.

## 0.119.0 — 2026-12-24

- **PHPStan reads the strings of SQL**, rule `preparer.sql` of `extension.neon`: a mistyped word, a function that is not there, a wrong name of a column or of a source, a binding nobody uses are seen before the program runs, at the line of the string. What depends on objects PHPStan knows too little of, a `Table $users` without its columns, a query given as rows, is not judged. New errors may appear in a program that was clean.
- A column that a table has not, in a string, is a `SyntaxException` with its place, as other errors of a string; it was an `InvalidArgumentException`. `$e->reason` is the error without the place.

## 0.118.4 — 2026-12-24

- PhpStorm colours the SQL given to `Sql::select()`, `Sql::expr()` and the rest: their strings are said to be SQL.
- Fixed: the PHPStan rule that lets only objects of the library into a string of SQL did not look at `Sql::rows()` since it was renamed from `Sql::query()`.

## 0.118.3 — 2026-12-24

- An error in a string shows its place: `At line 1, column 32: …ame FROM users u WHERE ▸foo(1)`. After an object in the same line there is no column, `$e->column` is null: it was counted by what `{$users}` becomes and was wrong, as it was after letters that are not Latin. Texts in quotes are shown as `'…'`.

## 0.118.2 — 2026-12-24

- Fixed: `$q->sum($o->total)->coalesce(0)` over no rows was `'0'` in PostgreSQL and `'0.00'` in MySQL. It is `'0.00'` in both: a constant given in place of a decimal, in COALESCE, CASE, GREATEST and LEAST, has the digits of the column.

## 0.118.1 — 2026-12-24

- Fixed: what is no text joined by `||` or `CONCAT` in a string is made a text first, as `CAST(x AS text)` does. `active || ''` was `true` in PostgreSQL and `1` in MySQL, a time had `.000000` in one of them, and two numbers failed in PostgreSQL. `CONCAT(a, b)` is `a || b` of the standard as before: NULL if a part is NULL, in both databases.
- Fixed: `CAST(1.5 AS text)` was `1.500000000000000000000000000000` in MySQL.

## 0.118.0 — 2026-12-24

- **A number may be given as text where a number is wanted**: `->greater('12345678901234567.02')`, `less()`, `plus()`, `times()` and the rest, as `equals()` had it. PHP has no decimal type, and a float keeps some 15 digits. A text that is no number, `$o->id->equals('abc')`, is refused: MySQL took it for 0.
- Fixed: digits were lost on the way. `total > 12345678901234567.01` in a string of SQL was a float of PHP; `total + '0.01'` was counted by MySQL as a float; a float of PHP was sent with 14 digits, `precision` of php.ini, whatever it had.
- Fixed: a fraction in the second row of `VALUES (1), (2.5)` made texts of the whole column in MySQL, sorted as texts.

## 0.117.1 — 2026-12-24

- Fixed: something made of an expression in `GROUP BY`, `groupBy($k = $o->n->plus(1))` with `$k->times(2)` in the list, in `HAVING` or in the order, was refused by the databases: by MySQL always, by PostgreSQL when the expression has constants. It is counted in a query inside then, `SELECT k * 2 FROM (SELECT n + 1 AS k …) GROUP BY k`; other queries are written as before.

## 0.117.0 — 2026-12-24

- **Changed: rows and a query are two classes.** What was `SelectQuery` is `Source\Rows`: rows, a source as a table is, without a list. `SelectQuery` is the query to run, as `InsertQuery`, `UpdateQuery` and `DeleteQuery` are: `new SelectQuery(['id' => $orders->id], $rows)`; of a table, a union, `Values` as they are, `new SelectQuery(['id' => $orders->id], $orders)` (docs/queries.md, §0).

  | Was | Is |
  |---|---|
  | `(new SelectQuery(limit: 5))->from(…)` | `(new Rows(limit: 5))->from(…)` |
  | `Selection` | `SelectQuery` |
  | `Sql::query("FROM …")` | `Sql::rows("FROM …")` |
  | `new DeleteQuery($t, 1000)` | `new DeleteQuery($t, limit: 1000)` |

  `$rows->select([…])`, `->update($t, […])`, `->delete($t)` are as they were: the short of these classes at the end of a chain.
- Fixed: without `strict_types` a query or a table given for a value, `$u->id->equals($query)`, was made a string by PHP and compared in silence. It is an error.

## 0.116.0 — 2026-12-24

- **Changed: a list is never inside another query.** `->in($query->select([…]))`, `$query->select([…])->value()` and `->array()` are gone; a string refused a nested `SELECT` already. Instead: `$rows->some($o->user_id->equals($u->id))`, an aggregate of rows attached by `correlate()`, `$rows->arrayAgg($o->id)->coalesce([])` (docs/queries.md, §0).
- `->coalesce([])` of an array takes a list.
- `$u->id->in($o->user_id)` of attached rows is refused with what to write: it was `IN` of one value and failed where there were more.

## 0.115.0 — 2026-12-24

- **Bits**: `->bitAnd(4)`, `->bitOr()`, `->bitXor()`, `->bitNot()`, `->shiftLeft(2)`, `->shiftRight(2)`, in a string `flags & 4`, `|`, `#`, `~`, `<<`, `>>`; aggregates `BIT_AND`, `BIT_OR`, `BIT_XOR`. The same 64 bits with a sign in both databases (docs/functions.md, Bits).

## 0.114.0 — 2026-12-24

- **Changed: `->in(...[])` of an empty list is FALSE**, and `->not()` of it is TRUE; it was an exception.
- **Comments `/* … */`** in a string, one inside another too. Fixed: a comment before `TRUNCATE TABLE` made it refused.
- A list given for a `:name` is refused with what to write instead: `{$t->id->in(...$ids)}`.

## 0.113.0 — 2026-12-24

- **Time zones**: `$o->created_at->atTimeZone('Europe/Moscow')`, `created_at AT TIME ZONE 'Europe/Moscow'` — the same in both databases, in a session of any zone (docs/functions.md).
- **Dates as text**: `->format('d.m.Y H:i')` by the letters of PHP, `CAST(at AS text FORMAT 'DD.MM.YYYY HH24:MI')` of the standard in a string.

## 0.112.0 — 2026-12-23

- **Changed: division by zero fails in MySQL**, as in PostgreSQL, and `mod()` by zero; it was NULL. Where NULL is wanted: `$a->divide($b->nullIf(0))`.
- **Fixed: a quotient and `avg()` in MySQL had 4 digits after the point**, and what was counted of them was wrong: `ROUND(2 / 3, 6)` was 0.666700. They have 30.
- Changed: a quotient and an average are read without zeros at the end, `6 / 3` is `'2'` in both databases.
- Fixed: `CASE`, `COALESCE`, `GREATEST` and `LEAST` of a whole number first and a fraction after it were read as whole numbers: 0.5 was 0.

## 0.111.0 — 2026-12-23

- **Mathematics** (docs/functions.md): `->ln()`, `->exp()`, `->log(10)`, `->root(3)`; angles, `$t->lat->degrees()->sin()`, `$x->asin()->toDegrees()`; rounding to a side, `->floor(2)`, `->ceil(2)`, `->truncate(2)`. In a string `LN(x)`, `LOG(10, x)`, `SIN(RADIANS(lat))`, `FLOOR(x, 2)`, `TRUNC(x, 2)`, `ROOT(x, 3)`.
- **Changed:** `sqrt()` of a negative number fails in MySQL too; it was NULL.
- Fixed: `round()` of a double took a half to the even number, 2.5 to 2.

## 0.110.0 — 2026-12-23

- **A procedure called inside** a function, a trigger or another procedure: `$left = $body->call($pay($args->id, 100))`, then `$left->rest`; in a string `CALL {$pay}(id, 100, r)`, a variable where a value is given back (docs/routines.md).
- A query may be a value of a procedure as it is, `$pay($query, 100)`, without `value()`.

## 0.109.0 — 2026-12-23

- **Procedures**, one writing for both databases: `$pay = new DbProcedure('pay', in: […], out: […], body: function ($a, $b) { … })`, `new CreateProcedure($pay)`, `DropProcedure`; `$db->fetchOne($pay(5, 100))` is the row of what it gives back. In a string: `CREATE [OR REPLACE] PROCEDURE pay (IN id integer, OUT rest numeric(10, 2)) BEGIN … END`, `CALL {$pay}(5, 100)`. Read back: `$db->schema()->procedures()`, `procedure('pay')` (docs/routines.md).

## 0.108.0 — 2026-12-23

All that was added after 0.5.0; there are no tags for the versions between.

- **The rows of a query changed**: `$old->update($orders, ['archived' => true])`, `$old->delete($orders)` — the ones that `$old->select([…])` shows (docs/queries.md, §0).
- **Changed: a query has no list of its own.** `SelectQuery` is rows, a source as a table is; `select([…])` changes nothing in it and returns the query to run, a `Selection`. Two different lists may be taken of one query, and a list cannot get into `from()` (docs/queries.md, §0). Write `$db->fetchAll($q->select([…]))`; `orderBy()`, `lock()` and the rest go before `select()`; `value()` and `array()` are of a `Selection`; `Union`, `Recursive`, `View`, `in()`, `CreateTableAs`, `InsertQuery` take one.
- **`Sql::query("FROM …")`** — rows from a string, for other queries to read; `Sql::select()` needs its list.
- One query may give several parts of a `Union`, without `copy()`.
- Fixed: aggregates in `having()` and `where()` of a copy of a query were not seen as its own.
- Fixed: bytes written into `bytea` of PostgreSQL were cut at a NUL byte, and a text like `\x41` became one byte. A string next to a column of bytes is bytes now, in both databases (docs/bytes.md).
- **Bytes said by hand**: `X'00ff'`, `Sql::bytes($body)`. A value of `bytea` is read as a string, not as a stream; a default of bytes is written and read exactly.
- **Changed:** bytes inside JSON are refused (E15): the databases write them differently.
- **Hashes and uuids**: `MD5(x)`, `SHA2(x, 256)`, `SHA1(x)` (MySQL), `GEN_RANDOM_UUID()`, `UUIDV7()` — `$t->text->sha2()`, `Sql::uuidV7()`; as a default of a column too, and read back as one (docs/functions.md).
- **Triggers**, one writing for both databases: `new CreateTrigger('log', $orders, fn ($new, $old, $b) => $b->execute($insert), after: [Change::Update], when: …)`, `CREATE [OR REPLACE] TRIGGER … FOR EACH ROW …`, `DropTrigger` (docs/triggers.md).
- `Routine\Body` keeps what is of a function, the rest is of `Routine\Steps`, that triggers write by, too.
- **Variables of the connection**, typed: `$user = new SessionVariable('app.user_id', Column::integer())`, `$db->execute($user->set(5))`, `SET {$user} = 5`; read as `$user()` and `{$user}` by queries and by functions of the database (docs/routines.md).
- **Functions that change data**: `$b->execute($insert)`, and `INSERT`, `UPDATE`, `DELETE` between `BEGIN` and `END`; described with `volatile: true`.
- **Changed:** `isAtomic()` of `CREATE INDEX CONCURRENTLY` in PostgreSQL and of a function replaced in MySQL is true: after an error nothing is left of them, they can be run again.
- Inside: DDL is written by a class for each kind of it — tables, their changes, columns, constraints, indexes, functions, views (docs/placement.md, §5a). Its text is the same.
- **Changed: `Connection` is in a package of its own, [eugeneerg/preparer-pdo](https://github.com/EugeneErg/preparer-pdo)**, as `EugeneErg\PreparerPdo\Connection`, and `RowMapper` with it. This one builds queries and knows no driver. `$db->schema()` gives `EugeneErg\Preparer\Schema\SchemaReader`.
- **Plans** (docs/plan.md): `$compiler->plan($statement)` says how a statement is carried out — the queries one after another, and what they need of a transaction — and sends nothing itself: `$plan->run(fn (CompiledQuery $q): Answer => …)`. `RETURNING` and `MERGE` of MySQL work so without `Connection`, with any driver. Nothing but `Database` knows PDO now.
- Fixed: in MySQL a function replaced by one with a mistake was gone. The new one is tried under another name first, then both statements are sent as one.
- Fixed: in MySQL a full-text index that failed left the connection's setting of stop words changed, for the next ones too.
- **Changed:** `QueryException` is in `EugeneErg\Preparer\Exception`. Several statements of one change inside an open transaction are under a savepoint of their own in PostgreSQL. `Compiler` has `plan()`.
- A `CREATE INDEX CONCURRENTLY` that fails leaves nothing in PostgreSQL: `Connection` drops the broken index at once, or before the next try when the connection was lost (docs/ddl.md).
- **Indexes as an array**, with a table and with its change: `new Table('users', columns: […], indexes: ['phone' => Index::on('phone')])`, named `users_phone_idx` in the database, or as the key is with `->exact()`, `new AlterTable($users, […], indexes: ['age' => Index::on('age'), 'fax' => Index::drop()])`; `CREATE TABLE t (…, INDEX n (a))`, `ALTER TABLE t ADD INDEX n (a), DROP INDEX m` in strings. In MySQL it is one statement, done as a whole or not at all (docs/ddl.md).
- A type whose CHECK goes with it is changed by one statement.
- **Variables, conditions and loops in functions of the database**, one writing for both: `CREATE FUNCTION … BEGIN DECLARE … WHILE … DO … END WHILE; RETURN …; END` of the standard, `new DbFunction(…, body: function (Arguments $a, Body $b) { … })`; rows one by one, `FOR o AS SELECT … DO … END FOR`; errors, `SIGNAL` (docs/routines.md). `do` needs quotes to be a name, as in PostgreSQL.
- `Connection::isTransactional($statement)` and `isAtomic($statement)`: whether a transaction undoes it, whether it is done as a whole or not at all; `Connection::family()`: `'postgres'` or `'mysql'` (docs/ddl.md).
- `schema()->brokenIndexes('orders')`: what a failed `CREATE INDEX CONCURRENTLY` left. **Changed:** `indexes()` no longer gives them.
- **Changed:** in MySQL DDL and rights inside an open transaction are refused by `execute()`: they committed what was done before them, and a rollback undid nothing.
- A column renamed and changed at once is one statement in MySQL, `CHANGE COLUMN a b …`.
- **Functions of the database**, described as tables are: `$discount = new DbFunction('discount', ['price' => Column::decimal(12, 2), 'percent' => Column::integer()], returns: Column::decimal(12, 2))`, called as `$discount($orders->total, 10)` and `{$discount}(o.total, 10)`, typed. `new CreateFunction($discount)` of its `body: fn ($a) => …`, or `CREATE FUNCTION … RETURN …`, `DropFunction`, `$db->schema()->function('discount')` (docs/routines.md).
- A function nobody knows, `SELECT cuont(id)`, is told by its name and what to do.
- Fixed: in the string syntax a column given twice silently kept one of the two — `CREATE TABLE t (a integer NOT NULL, a text NULL)`, `INSERT INTO t (a, a) …`, `UPDATE t SET a = 1, a = 2`, the names of a view, WITH and a subquery. It is an error, as in the databases.
- Fixed: `SET a[1] = x, a[2] = y` changed the last element only; `ON CONFLICT … DO UPDATE SET a[1] = x` put the number of the element into the column.
- **One thing of a column changed, of a table that is not described**: `ALTER TABLE orders ALTER COLUMN total SET NOT NULL` (`DROP NOT NULL`, `SET DATA TYPE`, `SET DEFAULT`, `DROP DEFAULT`), `Column::keep()->notNull()` and others. In MySQL `Connection` reads the column first and writes it anew as it is — its comment, collation and ON UPDATE too (docs/ddl.md).
- **Changed: `AlterTable` takes its columns as an array**, as `Table` does: `new AlterTable($users, ['phone' => Column::varchar(20), 'email' => Column::varchar(100)->change(), 'total' => Column::keep()->notNull(), 'name' => Column::rename('full_name'), 'fax' => Column::drop()])`. `addColumn()`, `dropColumn()`, `renameColumn()`, `alterColumn()`, `setType()` and others are gone (docs/ddl.md).
- `Column::…->after('email')`, `->first()`: the columns of a new table are put in order; of a table that is there in MySQL only, `ADD COLUMN … AFTER c` in strings too (E15 in PostgreSQL).
- Tables from others: `CREATE TABLE t (a, b) AS …`, `… WITH NO DATA`, `CREATE TABLE t (LIKE users INCLUDING ALL)` (`CreateTableLike`); `CREATE VIEW v (a, b) AS … WITH CHECK OPTION`; `VALUES (1, 'a'), (2, 'b')` as a query; `TRUNCATE TABLE a, b`; `CREATE INDEX CONCURRENTLY`; `CREATE / DROP DATABASE`.
- `INSERT INTO t (id, name) SELECT 10, 'a' UNION ALL SELECT 11, 'b'` asks for no names; `INSERT INTO t (id, name) FROM (…) x` takes the columns by their names.
- **Changed:** `TruncateTable::$table` is `$tables`, a list; the constructor takes one table as before, or several.
- Fixed: numbers written in the parts of a UNION were texts in PostgreSQL, so `x.a + 1` over them, or an INSERT into an integer column, failed.
- Fixed: a column with a default could not become an ENUM in PostgreSQL.
- A regular expression over a column of a subquery with GROUP BY, or LIMIT without an order, is computed once inside it when no step around it may lose a row (docs/placement.md, П9): 2 to 3.5 times faster where it is read twice or multiplied by a LEFT JOIN.
- Inside: `Connection` no longer knows how each database carries a statement out. That is of `Database\Execution` — the standard's, PostgreSQL's, MySQL's; what is open on the connection is of `Database\Session` (docs/placement.md, §5a). Nothing changes outside.
- `INSERT … RETURNING id` of one row in MySQL is the INSERT alone, without a transaction and a reading after it, when the database numbers the row.
- **`MERGE`** of the standard: `MERGE INTO stock s USING delivery d ON … WHEN MATCHED AND … THEN DELETE WHEN MATCHED THEN UPDATE SET … WHEN NOT MATCHED THEN INSERT …`, `MergeQuery`. PostgreSQL's own from version 15; in MySQL by `Connection`, in one transaction (docs/merge.md).
- **Rows of a change read by another statement**: `WITH d AS (DELETE FROM orders … RETURNING id, total) INSERT INTO archive (id, total) SELECT d.id, d.total FROM d`, `$delete->returning([…])->rows()`. INSERT, UPDATE and DELETE, several of them; in MySQL by `Connection`, in one transaction (docs/returning.md).
- **Changed: SELECT is of the whole query only.** In the string syntax queries stand inside others in FROM, JOIN, CORRELATE and WITH, without a list: `(FROM orders o WHERE …) x`, then `x.total`, `x.count()`. A nested SELECT, a query as a value, in IN or in ARRAY(…) is an error that says what to write (docs/syntax.md, §3). Lists stay in the parts of UNION, INTERSECT, EXCEPT and a recursive WITH; what a database wrote is read as before.
- A name of the select list is read in WHERE and by the columns after it: `SELECT total * 2 AS d, d + 1 AS e FROM orders WHERE d > 10`. A column of that name comes first, as in SQL, so the tables have to be described.
- `o.array_agg(o.id ORDER BY o.id)`, `o.listagg(o.name, ', ') WITHIN GROUP (ORDER BY o.id)`, `o.count(DISTINCT o.x)`, `o.sum(o.total) FILTER (WHERE …)`: aggregates of a source take what those of the query do.
- `x.id` of a subquery of several tables when only one has it, `x.o.id` and `x.o.count()` of its source o; windows of a query of FROM in UPDATE and DELETE: `UPDATE orders SET n = r.row_number() OVER (ORDER BY r.total) FROM (FROM orders) r WHERE r.id = orders.id`.
- Fixed: `o.count()` of CORRELATE beside GROUP BY was refused by the databases; one name of two equal tables in two subqueries silently meant the first.
- Fixed: a deadlock in MySQL inside a nested `transaction()` came out as `SAVEPOINT preparer_1 does not exist`, so the outermost was not run again whatever its `attempts`; caught on the way, it let the queries after it be kept outside any transaction. The first error is thrown, and nothing more runs in a transaction that is no more.
- Fixed: `FROM users NATURAL JOIN orders` read NATURAL as another name of `users` and joined every row with every row. NATURAL JOIN is refused with a hint to write USING, `JOIN LATERAL (…)` with a hint that LATERAL is not needed; both words need quotes to be names, as in the databases.
- The typical queries of an application are a test on both databases (tests/Integration/TypicalQueriesResultsTestCase.php).
- **`JOIN … USING (a, b)` in the string syntax**, as the standard has it: the name alone is then the one column of both sides (COALESCE of both in a FULL JOIN), `SELECT *` gives it once. A column without its source is allowed wherever it can only be of one of the described tables; otherwise it is ambiguous, an error (docs/syntax.md, §3а).
- **Changed:** in the string syntax a `JOIN` says its condition, as the standard has it: without `ON` or `USING` it is an error, not each row with each — that is `CROSS JOIN` or a comma, which take no condition. A subquery that reads the tables beside it needs none (docs/syntax.md, §3).
- **Changed:** `Grant::$to` and `Revoke::$from` are `Grantees`, an immutable typed list of eugeneerg/collections that is never empty: a GRANT or REVOKE to no one fails when it is made, not when it is compiled. The constructors take a list as before, or `Grantees` (docs/access.md, §2).
- Fixed: a joined subquery tied to the table beside it only from inside an EXISTS, an IN or a scalar subquery of its own was written without LATERAL, and both databases refused it.
- **Frames of windows as the standard has them**: `RANGE BETWEEN INTERVAL '7' DAY PRECEDING AND CURRENT ROW` (`$w->range()` takes a `DateInterval`), `GROUPS` (`$w->groups(-1, 0)`), `EXCLUDE CURRENT ROW / GROUP / TIES` (`$w->rows(-1, 1, Exclude::CurrentRow)`), written in MySQL by what it has (docs/queries.md, §3).
- **`IGNORE NULLS`** of `LAG`, `LEAD`, `FIRST_VALUE`, `LAST_VALUE`, `NTH_VALUE`: `$w->lastValue($x, ignoreNulls: true)`. PostgreSQL 19 has its own; before it and in MySQL the values are numbered in a query inside.
- Fixed in MySQL: a window whose argument is an expression of GROUP BY was refused by the database.
- Fixed in MySQL: a RANGE with a distance ordered by a column that may be NULL, a window ordered by an expression of GROUP BY, and SELECT DISTINCT of a window ordered by it were refused by the database.
- `UPDATE t SET (a, b) = (1, 2)`; `INSERT … OVERRIDING SYSTEM VALUE`, `$insert->overriding(Overriding::System)`.
- Fixed in PostgreSQL: a number or a date alone in the list of a subquery taken as a value was read as a text.
- **Arrays of arrays** (docs/arrays.md), the standard's `T ARRAY ARRAY`: `Column::array(Column::array(Column::integer(), max: 2))`, inner arrays of their own lengths, empty or NULL; jsonb with a CHECK in PostgreSQL, nested JSON schema in MySQL; read back from both schemas. `->at(1)->at(2)` / `a[1][2]`, `count()`, `maxCount()`, `trim()`, `concat()`, `with()` / `SET a[i] = ARRAY[…]`, `equals()` down to the leaves (NULL where a NULL decides), `Unnest`, `arrayAgg()`, `ARRAY[ARRAY[…], …]`, `T ARRAY[n] ARRAY` in strings. Not yet: CAST, has / contains / overlaps, `<` / `>`, ORDER BY (E15).
- **Arrays, second step** (docs/arrays.md): `Unnest::of($a, $b)` / `UNNEST(a, b) WITH ORDINALITY AS u(x, y, n)` as a source; `->with($i, $x)` / `SET a[i] = x` growing the array with NULLs as the standard says; `->less()` / `->greater()` / `<` / `>` by the first elements that differ (NULL where a NULL decides); `ORDER BY` an array the same in MySQL as in PostgreSQL. MySQL's wrong semijoin over JSON_TABLE in EXISTS / IN is avoided.
- **Arrays of the standard** (docs/arrays.md): `Column::array(Column::varchar(20), max: 5)` — `T[]` in PostgreSQL, a JSON array with a CHECK in MySQL, a PHP list both ways; `Sql::array()`, `$query->array()` (ARRAY(SELECT …)), `->at($i)` from 1 (outside fails), `->count()`, `->maxCount()`, `->trim($n)`, `->concat()`, `->cast()`, `->equals()` (NULL where a NULL element decides, as the standard says), `->has()`, `->contains()`, `->overlaps()`, `$query->arrayAgg($x, [$order])`. In the string syntax `ARRAY[…]`, `a[i]`, `CARDINALITY`, `ARRAY_MAX_CARDINALITY`, `TRIM_ARRAY`, `||`, `= ANY (a)`, `@>`, `&&`, `CAST(a AS T ARRAY)`, `ARRAY_AGG`, `ARRAY(SELECT …)`, column type `T ARRAY[n]`; `integer[]`, `array_length` and other PostgreSQL spellings are refused with a hint. Decimals stay exact in MySQL's JSON. **Changed:** a hand-made PostgreSQL `text[]` column is read as an array, not as a raw type.
- **RETURNING in MySQL** (docs/returning.md): `$db->fetchAll()` of an INSERT, UPDATE or DELETE that returns runs it as a few statements of one transaction, the rows told by a key of the table — described, or asked of the database. `INSERT … RETURNING` takes expressions and subqueries too.
- **Mixed intervals** of months and time (docs/intervals.md): `Column::interval()`, `IntervalType`, a `DateInterval` with both; months plus a duration make one. Added to a date months first going forward and time first going back, so it can always be taken back; added and multiplied by parts; equal by parts; compared after any date — NULL when it depends on the date (1 month > 30 days). `$d->intervalSince($other)` / `date_interval(other, d)`: whole months, then the time left. Stored as PostgreSQL's `interval`, in MySQL as checked text.
- **Changed:** `diff()` by months, quarters and years counts the months that keep the day and do not pass the date: January 31 → February 28 is 0 months (was 1), so `plus()` of what it counts always works.
- `MODE() WITHIN GROUP (ORDER BY x)`, `CORR(x, y)`, `COVAR_SAMP`, `COVAR_POP`: `$q->mode($x)`, `$q->corr($x, $y)`, `$q->covariance($x, $y)`; in MySQL counted by what it has.
- `GROUP BY a, ROLLUP (b)`, several groupings in one GROUP BY, `ROLLUP ((a, b), c)`: `$q->groupBy($a)->groupByRollup($b)`.
- Fixed: an aggregate of a subquery used outside it could give the value of another one in its list over the same column — with another FILTER, fraction, order or separator (the 0.9 percentile gave the median).
- Fixed in PostgreSQL: ROLLUP of an expression with a constant, `GROUP BY ROLLUP (a + 1)`, was refused by the database.
- Nested queries without a list of columns: `x.row_number() OVER (…)` over the rows of a query of FROM, `(FROM users UNION ALL FROM archive) x`, a `WITH` without a list read twice. `UPDATE … SET a = x.sum(x.total) FROM orders x WHERE …`; `CORRELATE` stands after SET too.
- Fixed: `CORRELATE (FROM … LIMIT n) x ON condition` lost the condition in UPDATE and DELETE and failed in SELECT for more rows than one: the condition is asked of the rows counted off.
- **The median and percentiles**: `PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY x)` and `PERCENTILE_DISC` of the standard, `$q->median($x)`, `percentileCont()`, `percentileDisc()`, `o.median(o.total)`; in MySQL, which has none, too (docs/functions.md).
- **Series**: `GENERATE_SERIES(1, 10)`, `GENERATE_SERIES(a, b, INTERVAL '1' DAY) AS d (day)`, `Series::numbers()`, `Series::dates()`: a row for each number or date, also between values of each row (docs/queries.md, §12). MySQL has none: the elements of a JSON array as long as the series.
- **UPDATE and DELETE in portions**: `DELETE FROM logs ORDER BY created_at LIMIT 1000`, `new DeleteQuery($logs, limit: 1000)`; in PostgreSQL, which has no such LIMIT, the rows are found and locked first (docs/queries.md, §11).
- Fixed: UPDATE and DELETE whose subquery reads the table being changed (below its own average, duplicates) were refused by MySQL, error 1093. The rows are found first, by the key of a described table, or the subqueries read a copy; everything is seen as it was before the statement. `SET a = b, b = a` works in MySQL too for a table with a described key (docs/placement.md, §8).
- In the string syntax: tables in a schema, `FROM shop.users u`, in every statement; `DATE '2026-01-02'` and `TIMESTAMP '2026-01-02 10:20:30[+02:00]'` of the standard.
- More of the standard in the string syntax: `IS [NOT] TRUE / FALSE / UNKNOWN`, `BETWEEN SYMMETRIC`, `OVERLAPS`, `(SELECT …) x (a, b)`, joins in brackets, `INSERT INTO t VALUES (…)` of a described table, `INSERT INTO t DEFAULT VALUES` (`new InsertQuery($t)` failed in PostgreSQL). `default` as a name takes quotes now, as in the databases.
- **JSON made in the query**: `JSON_OBJECT('id' VALUE x)`, `JSON_ARRAY`, `JSON_ARRAYAGG(x ORDER BY …)`, `JSON_OBJECTAGG(k VALUE x)` of the standard, `Sql::jsonObject()`, `$q->jsonArrayAgg()`: the same JSON from both databases — booleans, dates, digits, the order of rows (docs/functions.md).
- `COUNT(*) FILTER (WHERE …) OVER (…)`, `$w->sum($x, filter: …)`: window aggregates of some of the rows. `UPDATE` and `DELETE` take a `LEFT JOIN`: `DELETE FROM orders o LEFT JOIN users u ON … WHERE u.id IS NULL` (docs/placement.md, §8).
- `UNION`, `INTERSECT` and `EXCEPT`, with ALL and without, stand in one list of the string syntax without brackets: INTERSECT first, the others from left to right, as the standard has it. `a % b` is refused with what to write, `MOD(a, b)`.
- **Intervals of the SQL standard**: `Column::months()` (YEAR TO MONTH) and `Column::duration()` (DAY TO SECOND, a day of 24 hours), `DateInterval` in PHP both ways; compared, added, multiplied and divided within a family (months stay whole); `Sql::months()`, `Sql::seconds()`; `$date->plus($interval)`, `$date->since($other)` (an exact duration). In the string syntax `INTERVAL '1-2' YEAR TO MONTH`, `INTERVAL '3 04:05:06' DAY TO SECOND`, `d1 - d2`, `interval * n`. Stored as PostgreSQL's intervals, in MySQL as numbers with a CHECK of ours: docs/functions.md.
- **Changed:** adding months keeps the day, as the standard does: a day the month lacks (January 31 + 1 month) fails instead of giving February 28, so taking the months away always gives the date back. `diff()` counts as before; its description no longer claims to be PHP's.
- **`(VALUES (1, 'a'), (2, 'b')) AS v (id, name)`** as a source in the string syntax.
- Fixed: a column of `Values` was typed by its first cell. After a NULL the numbers were text in PostgreSQL (10 sorted before 9), 1.5 after 2 failed there, and so did a number past 4 bytes. Now it is typed by all its cells; cells of different types are refused, and arrays are read back as lists. Text of `Values` can be compared with a column in MySQL ("Illegal mix of collations" before).
- **`FETCH FIRST n ROWS WITH TIES`** of the standard, `new SelectQuery(limit: 3, ties: true)`: the first rows and all that are equal to the last of them by the order. RANK() in MySQL and before PostgreSQL 13 (docs/queries.md, §10).
- **Named windows** in the string syntax: `RANK() OVER w … WINDOW w AS (PARTITION BY …), v AS (w ORDER BY …)`, `OVER (w ORDER BY … ROWS …)`, by the rules of the standard. `window` as a name takes quotes now, as in the databases.
- **NULLs sort the same in both databases**: greater than any value, as in PostgreSQL — last ascending, first descending (MySQL put them first); `NULLS FIRST / LAST` of the standard in `ORDER BY`, windows, `LISTAGG`, indexes, and `orderBy(…, nulls: Nulls::First)` in objects. MySQL gets `x IS NULL, x` where its own order differs; a key without NULLs (a NOT NULL column) is left as it is: docs/queries.md §8.
- Fixed: `connectionLimit(0)` meant no connections in PostgreSQL and no limit in MySQL. A limit is now at least 1 or null (none); 0 and negative numbers are refused — no connections at all is `canLogin(false)`. In the string syntax a limit is taken off by `ALTER USER … CONNECTION LIMIT NULL`, as null in objects (PostgreSQL's -1 is refused with a hint); a new user has none unless given one, so `CREATE USER … CONNECTION LIMIT NULL` is refused.
- **The string syntax has one spelling per operation** (docs/syntax.md, C5): the standard's, else PostgreSQL's, else ours. New: `OFFSET n ROWS FETCH FIRST n ROWS ONLY`, `LISTAGG(x, ', ') WITHIN GROUP (ORDER BY …)`, `EVERY` / `SOME`, `LIKE_REGEX … FLAG`, `SUBSTRING_REGEX`, `TRANSLATE_REGEX`, `TRIM(LEADING | TRAILING FROM x)`, `INTERVAL '1' DAY`, `date_diff('unit', from, to)`, `SET DATA TYPE`. Refused with the spelling to write: `LIMIT`, `!=`, `::`, `~`, `REGEXP`, `string_agg`, `group_concat`, `bool_and`, `length`, `substr`, `now()`, `rand()`, `datediff`, `timestampdiff`, `INTERVAL 1 DAY`, backticks, type synonyms (`int`, `bool`, `timestamptz`, `datetime`…), `AUTO_INCREMENT`, `IDENTIFIED BY`, `ACCOUNT LOCK`, `RENAME USER`. Text a database wrote (a view read back, a DEFAULT, a CHECK) keeps its own spellings.
- JSON paths of the standard in objects by steps, not a string: `->path('user', 'age')->value(SqlType::Integer)`, `->path(…)->exists()`, `->path(…)->strict()`; the string `'$.user.age'` stays in `JSON_VALUE(…)` of the string syntax.
- JSON by the SQL standard: `JSON_VALUE(… RETURNING integer ERROR ON ERROR)`, `JSON_EXISTS`, `->isJson()` / `IS JSON [OBJECT | ARRAY | SCALAR]`, lax and strict paths. In the string syntax PostgreSQL's `->`, `::numeric`, `::boolean`, `jsonb_typeof`; `->>`, `JSON_EXTRACT` and the like are refused with a hint. **Changed:** `->number()` and `->bool()` mean `::numeric` / `::boolean` of PostgreSQL (JSON null fails), `->string()` is gone (`->path()->value(SqlType::String)`). The string syntax is ours: the standard, then PostgreSQL, then our names (docs/syntax.md, C5).
- JSON: `Column::json()` is a `JsonType`, text becomes one by `->json()`: `->get('user', 'tags', 0)`, `->number()`, `->string()`, `->bool()` (a value of another kind fails in the database, with the reason), `->kind()`, comparison as JSON, `Sql::json($phpValue)`. Read as JSON whatever the storage: docs/functions.md. `CAST(x AS json)` in the string syntax is JSON.
- Typed parameters: `Sql::param('min', SqlType::Integer)` is a number in the object API (`$t->salary->greater(…)`), and `bind()` refuses a value of another kind (`'5'` for an integer) instead of converting it. Without a type the parameter stays as before.
- Streaming: `$db->cursor($q)` — rows one by one from one snapshot (PostgreSQL: a server cursor in a transaction; MySQL: unbuffered), `$db->chunks($q, by: $key)` — portions by a unique key with no long transaction. While a cursor is not read to its end, another query through the connection is an error, not lost rows: docs/queries.md.
- Several rows at once: an insert from `Values` is written as `INSERT … VALUES (…), (…)` (the columns by its keys when `set()` is not given), with upserts and RETURNING; `VALUES (…), (…)` in the string syntax. A cell of `Values` may be an expression that reads no source (`Sql::now()`). An expression over the row stays `INSERT … SELECT`.
- Reading indexes and views: `$db->schema()->indexes('users')` (CreateIndex, or RawDdl — the database's own DDL — for GIN, FULLTEXT, prefixes, INCLUDE), `views()`, `view('name')` (columns typed as the database has them; the query parsed, or the database's text kept): docs/ddl.md.
- `CreateIndex`: descending parts (`new Order(…, true)`, `DESC` in the string syntax) and partial indexes (`where:`, `WHERE …`; PostgreSQL, E15 in MySQL).
- Fixed: a MySQL unique index on an expression was read as a unique constraint without columns.
- Functions with one meaning in both databases: numbers (`round` halves away from zero, `mod`, `power`, casts), strings (`ilike`, `substring`, `trim`, `replace`, `position`, padding…), `nullIf`, `Sql::greatest/least` (NULLs skipped), dates (`truncate`, `plus/minus` by `TimeUnit`, `diff` in whole units as PHP counts them — the inverse of `plus` — and `calendarDiff` by boundaries, `dayOfWeek`, `Sql::currentDate()`); regular expressions (`matches`, `replaceMatches`, `firstMatch`); `same()` — equality with NULL as a value: docs/functions.md.
- `$query->every($condition)` / `some($condition)`: TRUE or FALSE, never unknown — instead of SQL's ANY / ALL, which the string syntax refuses with a hint.
- Aggregates: `filter:` on every one (FILTER, or CASE in MySQL), `stringAgg` with order and separator (MySQL's GROUP_CONCAT limit lifted for the statement), `boolAnd`, `boolOr`, `stdDev`, `variance`.
- GROUP BY `ROLLUP`, `CUBE`, `GROUPING SETS` and `grouping()`; in MySQL CUBE and GROUPING SETS are written by hand (each row once per set).
- `Sql::value()` is typed by its argument for PHPStan (a string gives StringType…).
- All of it in the string syntax: the function names, `CAST(x AS type)`, `ILIKE`, `~` / `REGEXP` and `regexp_*`, `INTERVAL`, `datediff` / `timestampdiff`, `extract(isodow …)`, `string_agg` / `group_concat`, `FILTER (WHERE …)`, `(SELECT …).every(…)` / `.some(…)`, the grouping forms.
- **Columns are NOT NULL by default**; `->nullable()` lets NULL in. In the string syntax a column says `NULL` or `NOT NULL` (a key and identity need not).
- String syntax: `WITH` (a name read twice is `reuse()`), `WITH RECURSIVE`, window functions with `OVER`, `FOR UPDATE / SHARE … [OF …] [NOWAIT | SKIP LOCKED]`, `ON CONFLICT … DO NOTHING / DO UPDATE` with `excluded.col`, `random()`; a select item `x.col` is named `col`; two sources of one name in a query are refused.
- A column reached through a source and through its handle from `of()` is one column of a shared WITH body.
- Fixed: the generated name of a CHECK constraint depended on object ids, so it changed from run to run and could not be found again to drop; it now depends on the condition only.
- Users, roles and rights in the string syntax: `CREATE / ALTER / DROP / RENAME USER`, `CREATE ROLE`, `GRANT` / `REVOKE` on tables, columns, `ALL TABLES IN SCHEMA s` (existing) and `s.* [FOR ROLE …]` (always), roles `WITH ADMIN OPTION, INHERIT FALSE`, `ALTER … OWNER TO`; a password is a Secret, written or bound (`:pw`); bindings may hold a Secret.
- DDL in the string syntax: `CREATE TABLE` (common type names of both databases, an unknown one kept as written), `… AS SELECT`, `ALTER TABLE` (`MODIFY COLUMN` replaces the column; `ALTER COLUMN … TYPE / SET / DROP` changes one thing, the rest taken from the table object's schema), `DROP`, `TRUNCATE` (restarts identity; `CONTINUE IDENTITY` keeps it), indexes, views, schemas.
- Column types are a kind and options: `integer(bytes, unsigned)`, `float(bytes)`, `string(length, fixed, bytes)`, `dateTime(timeZone, fraction)`, `bytes(length, fixed)`, `caseInsensitive()`, `accentInsensitive()`; new `year`, `enum`, `bits`, `money`, `macaddr`, `json(verbatim)`. Where PostgreSQL lacks a type, the nearest one plus a CHECK `<table>_<column>_type` keeps it: docs/ddl.md.
- **Strings compare case- and accent-sensitively in both databases by default** (MySQL tables get `utf8mb4_0900_as_cs`); `ColumnTemplate` gives other defaults. Date-times keep microseconds by default (MySQL `DATETIME(6)`).
- Reading the schema: `$db->schema()->table('users')`, `tables()`, `schemas()` — a Table that creates the same table; CHECK and DEFAULT become expressions. The dialect understands its database's answers.
- Values of columns of undescribed tables are typed by the database's own description of the result, with no extra query.
- String syntax: `x::type` and `= ANY (ARRAY[…])`, as PostgreSQL writes them back.

## 0.5.0 — 2026-12-18

- Users, roles and rights for PostgreSQL and MySQL 8.0: `CreateUser`, `CreateRole`, `AlterUser`, `RenameUser`, `DropUser`; `Grant` / `Revoke` on tables, views, columns and every table of a schema (`TablesOf::existing()` / `always()`); `GrantRole` / `RevokeRole`; `ChangeOwner`: docs/access.md.
- MySQL: a granted role works at once, as in PostgreSQL — it is added to the member's default roles by statements that build the list in the database; `inherit: false` for a role switched on by its member (PostgreSQL 16+).
- MySQL user hosts: `new User('bob', 'localhost')`; no host is '%'. A host in PostgreSQL is refused (E15).
- `Secret` and `Sql::secret()`: values bound or written in as they are, printed as '***'. `CompiledQuery::printable()`: the statement with its values written in, runnable again; `QueryException` shows it.
- `PostgresCompiler(version: …)`; `Connection` passes the server's version.

## 0.4.0 — 2026-12-18

- A query read more than once: `copy()` (evaluated again) and `reuse()` (the same rows), both full queries with `of($source)` for their sources; the compiler writes them through WITH where that keeps the meaning (`NOT MATERIALIZED` / `MATERIALIZED`), in place otherwise; several copies in reach without `of()` — E18: docs/queries.md.
- Recursive queries: `Recursive::of()` (WITH RECURSIVE), with `copy()` / `reuse()`.
- `Sql::random()`.
- INTERSECT and EXCEPT (DISTINCT and ALL): `Union::intersect()`, `Union::except()`, also in the string syntax; MySQL before 8.0.31 gets the DISTINCT forms as [NOT] EXISTS.
- Window functions over a query: `$q->window()->partitionBy()->orderBy()->rows()` with row_number, rank, dense_rank, percent_rank, cume_dist, ntile, lag, lead, first/last/nth_value and the aggregates; lifted out of their query like columns; E17 in their own query's filters.
- Upsert: `onConflictDoNothing()`, `onConflictUpdate()` with `excluded()` and a condition; MySQL ON DUPLICATE KEY UPDATE only where the schema shows the key is the only one a new row can break.
- MySQL UPDATE and upsert assignments are reordered so that every value reads the old row, as in PostgreSQL (before, `SET a = 0, b = a` gave b = 0 on MySQL); columns reading each other are refused (E15).
- Locking reads: `lock(LockMode, LockWait, …$of)`.
- Fixed: an aggregate of a subquery joined with ON counted the whole table and was joined wrongly; the ON is now the key of its grouped copy (E4 for other conditions), and an outer join gives COUNT 0, not NULL.
- Fixed: an aggregate of a subquery that groups by itself, used outside, was taken from a cross-joined copy; it is now that subquery's own column.
- `Connection::transaction()` with nested savepoints, isolation level, read-only and retries on serialization failures and deadlocks; `begin()`, `commit()`, `rollBack()`.

## 0.3.0 — 2026-12-18

- DDL for PostgreSQL and MySQL 8.0: CREATE TABLE (types, identity, defaults, primary/unique/foreign keys, CHECK), CREATE TABLE … AS query, ALTER TABLE (add/drop/rename/alter column, add/drop constraint), RENAME, TRUNCATE, DROP; indexes on columns and expressions; views and materialized views as sources; schemas: docs/ddl.md.
- One schema for DDL and queries: a table built with columns types `$table->column` (StringType, NumericType…), and an unknown column is an error.
- PHPStan extension: `$table->column` typed from the columns array, unknown columns reported.
- Dialect differences are emulated where the meaning stays the same (PG ALTER split around renames and run in one transaction; MySQL MODIFY COLUMN, DROP INDEX … ON) and refused otherwise: E15. Parameters in DDL: E16.
- `CompiledQuery::statements()`; `Connection::execute()` runs several statements in order.
- Float type for real/double columns.

## 0.2.0 — 2026-12-18

- `Database\Connection` over PDO: picks the compiler from the driver and server version; `fetchAll`, `fetchOne`, `fetchValue`, `execute`; values for :name parameters left open; `QueryException` with SQLSTATE and the SQL.
- Typed rows by the column types of the statement (`CompiledQuery::$columns`): int, numeric as string, bool, DateTimeImmutable.
- `RowMapper` interface for rows as objects.
- `PostgresCompiler(questionMarks: true)` for PDO placeholders.

## 0.1.0 — 2026-12-18

First release of the rewrite.

- Object API: tables, Values arrays, unions and queries share one source interface; fields and functions are typed objects.
- Placement: aliases, lifting values out of subqueries, correlation (decorrelated to JOIN … ON where possible, LATERAL otherwise), sibling branches in dependency order, aggregates by the query they are called on, Correlate sources (one value per row, checked by the database), unions with NULL fill and part keys. Ambiguities are refused with coded errors (E1–E14) instead of guessed: docs/placement.md.
- SELECT, INSERT (VALUES or SELECT), UPDATE and DELETE (filters as EXISTS, values as scalar subqueries), EXISTS and IN subqueries.
- Aggregates: count, sum, avg, min, max, nested and of deeper subqueries.
- Functions: IN, LIKE, BETWEEN, CASE, COALESCE, LOWER, UPPER, LENGTH, concatenation, NOW, date parts; a DateTime type.
- Dialects: PostgreSQL and MySQL 8.0 (version-aware: LATERAL from 8.0.14, VALUES ROW from 8.0.19).
- String syntax: SQL with objects interpolated into it, plain table names and aliases, three ways to bind values (bindings, `{$q($v)}`, deferred `CompiledQuery::bind()`): docs/syntax.md.
- PHPStan rule against raw values interpolated into the string syntax.
