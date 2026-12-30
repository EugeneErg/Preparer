# Строковый синтаксис

Статус: **реализовано** (2026-12-18): `EugeneErg\Preparer\Sql`, `src/Syntax`, правило PHPStan `src/PHPStan`. Спецификация — `tests/Syntax/SyntaxTest.php`: каждый случай записан строкой и объектами и даёт тот же SQL.

## 1. Идея

Это обычный SQL, но:

1. **в строке стоят наши объекты** — таблицы, подзапросы, значения. Альясы писать не нужно: на источник ссылаются им самим;
2. **всё, что умеет объектный API, работает и здесь**: подъём значений из подзапросов, корреляция, LATERAL, агрегаты по контексту, юнионы, проверки E1–E13. Строка разбирается в то же дерево объектов (`Rows`, `SelectQuery`, `UpdateQuery`…) и компилируется теми же компиляторами под PostgreSQL / MySQL.

Строка — только ещё один способ построить дерево. Можно смешивать: часть запроса объектами, часть строкой.

## 2. Как объект попадает в строку

Так было и в SQLPreprocessor (2019, `spl_object_hash` → реестр), и в старом Preparer (`ToStringAsHash`, токен `:<32 hex>` → `Hasher`): объект при подстановке в строку превращается в токен, парсер находит по токену объект.

```php
$users  = new Table('users');
$orders = new Table('orders');

$q = Sql::select("
    SELECT {$users}.name, {$orders}.total
    FROM {$users}
    JOIN {$orders} ON {$orders}.user_id = {$users}.id
    WHERE {$orders}.status = 'paid'
");
```

`{$users}` — обычная интерполяция PHP: `Table::__toString()` отдаёт токен вида `⟦t:9f3a61c2:17⟧`, а реестр по токену возвращает объект. Реестр держит объекты слабо (`WeakMap` / `WeakReference`), чтобы не было утечки, как у `static $hashes` в 2019, — и сильно последние 4096: объект, созданный прямо в строке (`{$t->getString('x')}`, `{$q($v)}`), иначе исчез бы до разбора. Строку надо разбирать сразу после того, как она построена.

Типизированный доступ тоже работает, потому что PHP интерполирует вызовы методов: `{$orders->getNumeric('total')}`.

## 3. Что добавлено к SQL

**`SELECT` — только у всего запроса.** Вложенные запросы стоят там, где источники: в `FROM`, `JOIN`, `CORRELATE` и `WITH`, — и списка у них нет: `(FROM orders o WHERE …) x`. Вложенный `SELECT` — ошибка с подсказкой, что написать:

| Вместо | Пишется |
|---|---|
| `(… MAX(total) …)` как значение | `CORRELATE orders o ON o.user_id = u.id`, потом `o.max(o.total)` |
| `id IN (… user_id …)` | `CORRELATE orders o`, потом `u.id IN o.user_id` |
| `EXISTS (… 1 …)` | `EXISTS (FROM orders o WHERE …)` или `EXISTS o` |
| `total > ALL (…)`, `= ANY (…)` | `o.every(u.total > o.total)`, `o.some(…)` |
| массив из запроса | `o.array_agg(o.id ORDER BY o.id)`; нет строк — NULL, а не пустой массив (пустой — `$own->arrayAgg($o->id)->coalesce([])`) |
| список и вычисления внутри | вычисление снаружи, с именем: `x.total * 2 AS d … WHERE d > 10` |
| `DISTINCT user_id` внутри | `(FROM orders o GROUP BY o.user_id) x`, потом `x.user_id` |
| `DISTINCT ON`, окно внутри и условие снаружи | `(FROM orders o) x WHERE x.row_number() OVER (PARTITION BY x.user_id ORDER BY x.id) = 1` |
| строка значений | `(VALUES (1, 2)) x (a, b)` |
| среднее по итогам групп | `CORRELATE (FROM (FROM orders GROUP BY user_id) z) x`, потом `x.avg(z.sum(z.total))` |

Со списком остаются части `UNION`, `INTERSECT`, `EXCEPT` и рекурсивного `WITH` (их столбцы сходятся по местам) и главный запрос `INSERT … SELECT`, `CREATE VIEW … AS`, `CREATE TABLE … AS`. Представления и CHECK, прочитанные из базы, разбираются как написаны: их текст пишет она.

| Синтаксис | Значит | Как в объектах |
|---|---|---|
| `{$t}.col` | колонка источника; альяс не нужен | `$t->get…('col')` |
| `FROM {$sub}` / `JOIN {$sub}` | подзапрос-объект как источник | `->from($sub)` |
| `JOIN (FROM orders o WHERE …) x` | подзапрос прямо в строке, без списка: что из него нужно, видно снаружи — `x.total`, `x.total * 2`, `x.count()` | вложенный `Rows` |
| `ROW(u.id, u.name) AS "user"`, `o.list(o.id, o.total) AS orders` | массив и список строк внутри строки ответа (docs/nested.md) | `'user' => ['id' => $u->id, …]`, `$o->list([…])` |
| `x.id`, `x.o.id`, `x.o.count()` | колонка подзапроса `x`. Если внутри несколько таблиц и колонка может быть не одной из них, — с именем источника внутри: `(FROM orders o JOIN users u ON …) x`, `x.o.id` | `$orders->id`; в повторном чтении — `$x->of($orders)->id` |
| `CORRELATE orders o ON o.user_id = u.id` | связанные строки: «заказы каждого `u`»; не фильтрует и не размножает. `o.count()`, `o.sum(o.total)`, `o.some(…)`, `o.every(…)`, `EXISTS o`, `x IN o.col`; `o.total` — значение, если строка одна (иначе ошибка базы). Без `ON` — все заказы у каждого `u`: `WHERE` отбирает уже `u`, а не заказы | `$o = $q->correlate($orders, …)`, `$o->count()`, `$o->exists()`, `$o->some(…)` |
| `CORRELATE (FROM orders o WHERE o.user_id = u.id ORDER BY o.id DESC FETCH FIRST 1 ROW ONLY)` | одна строка по порядку: последний заказ каждого; связь — внутри | `$q->correlate((new Rows(limit: 1))->from(…)->where(…)->orderBy(…))` |
| `EXISTS (FROM orders o WHERE …)`, `EXISTS o`, `EXISTS {$sub}` | есть ли строки | `->exists()` |
| `x IN o.col`, `x NOT IN o.col` | есть ли такое значение среди связанных строк; NULL — просто не совпадение, ловушки `NOT IN` нет | `$o->some($orders->col->equals($x))` |
| `(a, b) IN ((1, 10), (2, 5))`, `NOT IN` | несколько значений сравниваются как одно. Среди строк таблицы — `EXISTS (FROM orders o WHERE (o.x, o.y) = (a, b))` | `Sql::row($a, $b)->in([1, 10], [2, 5])` |
| `(a, b) = (x, y)`, `<>`, `<`, `<=`, `>`, `>=` | решает первая отличающаяся пара: «следующая страница» — `(o.total, o.id) > (:total, :id)`. В MySQL раскладывается, чтобы работал индекс | `Sql::row($a, $b)->greater([$total, $id])` |
| `MERGE INTO stock s USING delivery d ON d.id = s.id WHEN MATCHED THEN UPDATE SET … WHEN NOT MATCHED THEN INSERT (…) VALUES (…)` | свести строки одной таблицы в другую (docs/merge.md) | `$rows->merge($stock, $on)->whenMatchedUpdate([…])` |
| `… WHEN NOT MATCHED BY SOURCE THEN DELETE`, `UPDATE SET …`, `DO NOTHING` | строки таблицы, которых в источнике нет; PostgreSQL с 17, MySQL | `->whenNotMatchedBySourceDelete()` |
| `WITH d AS (DELETE FROM orders … RETURNING id) INSERT INTO archive (id) SELECT d.id FROM d` | строки изменения читает другой запрос: перенести, посчитать (docs/returning.md) | `$d = $delete->returning([…])->rows()` |
| `INSERT / UPDATE / DELETE / MERGE … RETURNING id, total * 2 AS twice` | строки, которые изменились; `old.total` — что было (docs/returning.md) | `$change->select(['id' => $t->id])`, `$t->old()->total` |
| `SELECT *`, `u.*`, `{$u}.*`, `RETURNING *` | все колонки описанной таблицы, представления, подзапроса. `*` — источники `FROM` и `JOIN`, без `CORRELATE`. Таблица не описана или два одинаковых имени — ошибка | `new SelectQuery($users->all(), $users)` |
| `SELECT total * 2 AS d, d + 1 AS e … WHERE d > 10` | имя из списка читают `WHERE` и столбцы после него: подзапрос ради имени не нужен. Как в стандарте, сначала это колонка; имя списка берётся, когда такой колонки точно нет, то есть таблицы описаны. `SUM(total) AS s … WHERE s > 10` уходит в `HAVING`. Окно в `WHERE` — `(FROM orders) x`, `x.row_number() OVER (…)`; `RANDOM()` по имени — ошибка: второй раз это другое число | переменная PHP: `$d = $o->total->times(2)` |
| `GROUP BY size`, `HAVING n > 1`, `ORDER BY size`, `GROUP BY 1` | имя (или номер) столбца из списка `SELECT`. В `ORDER BY` имя списка главнее, как в стандарте; в остальных местах имя, которое есть и у колонки источника, — ошибка. Колонки неописанной таблицы нам неизвестны: там берётся имя списка | то же выражение в `groupBy()`, `orderBy()` |
| `a IS [NOT] DISTINCT FROM b`, и `(a, b)` тоже | сравнение, где NULL — значение: NULL равен NULL. `<=>` — ошибка с подсказкой | `->same($b)`, `->same($b)->not()` |
| `x LIKE 'a!%' ESCAPE '!'` | символ перед `%` или `_`, чтобы искать их самих; без `ESCAPE` это обратная черта | `->like('a!%', '!')` |
| `VALUES (1, DEFAULT)`, `SET x = DEFAULT` | значение колонки по умолчанию | `Sql::default()` |
| `SELECT … UNION [ALL] SELECT … ORDER BY x LIMIT n` | и сам по себе, и в `FROM`, `JOIN`, `WITH`; порядок и предел — всего результата, одной части — в скобках (docs/queries.md, §2) | `new SelectQuery($union->all(), (new Rows(limit: n))->from($union)->orderBy(…))` |
| `SELECT DISTINCT ON (user_id) … ORDER BY user_id, total DESC` | первая строка каждого `user_id`, целиком: в скобках — на что одна строка, в `ORDER BY` дальше — какая из них первая (docs/queries.md, §9) | `$q->distinctOn($o->user_id)` |
| `ORDER BY total DESC FETCH FIRST 3 ROWS WITH TIES` | первые три и все, кто равен третьей по `ORDER BY` (docs/queries.md, §10) | `new Rows(limit: 3, ties: true)` |
| `LIMIT n [OFFSET m]` | то же, что `OFFSET m ROWS FETCH FIRST n ROWS ONLY`: единственное исключение из С5 | `new Rows(limit: n, offset: m)` |
| `{$sub}.count()`, `{$sub}.sum(…)`, `.min/.max/.avg` | агрегат **по строкам `$sub`**, где бы ни стоял (Р1); метод через точку — как `MethodTemplate` старого Preparer | `$sub->count()` |
| `MODE() WITHIN GROUP (ORDER BY city)` | самое частое значение | `$q->mode($o->city)` |
| `CORR(x, y)`, `COVAR_SAMP(x, y)`, `COVAR_POP(x, y)` | связь двух величин: от −1 до 1; ковариация | `$q->corr($x, $y)`, `$q->covariance($x, $y)`, `population: true` |
| `COUNT(DISTINCT a, b)` | сколько разных пар; пара с NULL не считается | `$q->count([$a, $b], distinct: true)` |
| `ANY_VALUE(x)` | любое значение группы, не NULL | `$q->anyValue($x)` |
| `VAR_POP(x)`, `STDDEV_POP(x)`; `VAR_SAMP`, `STDDEV_SAMP` | разброс: строки — всё, что есть; строки — выборка | `$q->variance($x, population: true)`, `$q->stdDev($x)` |
| `REGR_SLOPE(y, x)`, `REGR_INTERCEPT`, `REGR_R2`, … | прямая через точки: наклон, сдвиг, насколько точна | `$q->regression($y, $x)->slope()` |
| `GROUP BY a, ROLLUP (b)`, `ROLLUP ((a, b), c)` | итоги внутри каждого `a`; список — один шаг (docs/functions.md) | `$q->groupBy($a)->groupByRollup($b)` |
| `PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY total)`, `PERCENTILE_DISC(…)` | медиана и процентили (docs/functions.md); строк источника — `o.median(o.total)`, `o.percentile_cont(o.total, 0.9)` | `$q->median($o->total)`, `$q->percentileCont($o->total, 0.9)` |
| `JSON_ARRAYAGG(JSON_OBJECT('id' VALUE o.id) ORDER BY o.id)`, `JSON_ARRAY(…)`, `JSON_OBJECTAGG(k VALUE x)` | JSON из значений и строк (docs/functions.md, JSON); строк источника — `o.json_arrayagg(…)` | `Sql::jsonObject()`, `$q->jsonArrayAgg()` |
| `o.count(DISTINCT o.city)`, `o.sum(o.total) FILTER (WHERE …)`, `o.array_agg(o.id ORDER BY o.id)`, `o.listagg(o.name, ', ') WITHIN GROUP (ORDER BY o.id)` | то же, что у `COUNT`, `SUM`, `ARRAY_AGG`, `LISTAGG`, но по строкам источника `o` | `$o->count($x, distinct: true)`, `$o->arrayAgg($x, [$id])`, `$o->stringAgg(…)` |
| `COUNT(*)` и т. п. без объекта | агрегат текущего запроса | `$q->count()` |
| альясы `AS x` у источников | разрешены, но не нужны | — |
| `users u`, `u.name` | обычные имена таблиц и альясы, как в SQL; альяс, объявленный во вложенном подзапросе, виден и снаружи (значение поднимется само); одно имя в двух подзапросах — ошибка | `new Table('users')` |
| `FROM shop.users u`, `UPDATE shop.users …` | таблица в схеме (в MySQL — в базе); без псевдонима в запросе она `users`. Имя из `WITH` пишется без схемы | `new Table('users', 'shop')` |
| `CURRENT_USER` | `Sql::currentUser()`: под кем выполняется запрос |
| `TIME '10:30'`, `CURRENT_TIME`, `CAST(at AS time)`, `opens + INTERVAL '1' HOUR`, `closes - opens` | время суток, `TimeType` (docs/functions.md, Times of day); `LOCALTIME` — ошибка с подсказкой |
| `DATE '2026-01-02'`, `TIMESTAMP '2026-01-02 10:20:30.5'`, `TIMESTAMP '2026-01-02 10:20:30+02:00'` | дата, время по своим часам, момент — тип сказан самой записью, поэтому и колонку неописанной таблицы сравнивать можно. Несуществующий день — ошибка сразу | `Sql::value(new DateTimeImmutable(…))` |
| `JOIN orders o USING (id)` | как в стандарте: то же, что `ON u.id = o.id`; слева такая колонка должна быть ровно одна, иначе ошибка неоднозначности. Дальше `id` без источника — одна общая колонка (`LEFT` и `INNER` — левая, `RIGHT` — правая, `FULL` — `COALESCE` обеих), она же одна слева для следующего `USING (id)`; `u.id` и `o.id` по-прежнему доступны (§3а) | `->from($o, $u->id->equals($o->id))` |
| `JOIN` без `ON` и `USING` | как в стандарте, ошибка; каждая строка с каждой — `CROSS JOIN x` или `FROM a, b` (и у них `ON` быть не может). Без условия можно присоединить то, что само читает таблицы рядом: `JOIN (FROM orders o WHERE o.user_id = u.id) x`, `JOIN UNNEST(u.tags) t` | `->from($o)` |
| `name` без источника | можно, если понятно, чья это колонка: источник один, или она есть ровно у одного из описанных, или это общая из `USING`; иначе ошибка неоднозначности | — |

| `FROM (VALUES (1, 'a'), (2, 'b')) AS v (id, name)` | строки прямо в запросе; колонки назвать обязательно: без имён каждая база зовёт их по-своему. Тип колонки — по всем её значениям: `NULL` ничего не говорит, `1` и `1.5` — `numeric`, число и строка вместе — ошибка | `new Values(['id' => 1, 'name' => 'a'], …)` |
| `WITH x AS (…) … FROM x AS a JOIN x AS b` | имя, прочитанное дважды, — те же строки: первое чтение — сам запрос, следующие — `reuse()`; одна запись WITH (так же базы вычисляют WITH со ссылкой из двух мест); прочитанное один раз — обычный подзапрос. `b.col` — колонка этого чтения. Можно перед `INSERT/UPDATE/DELETE` и внутри подзапросов | `$q`, `$q->reuse()` |
| `WITH RECURSIVE t (a, b) AS (якорь UNION [ALL] шаг)` | рекурсия; колонки по списку, по позиции | `Recursive::of()` |
| `… AS (…) SEARCH DEPTH FIRST BY name SET ord CYCLE id SET looped USING path` | после рекурсивного запроса, оба или одно: `ord` — для `ORDER BY`, `looped` — строка уже была на пути к себе; `BREADTH` — по уровням; `path` не читается; `SET x TO v DEFAULT w` нет | `$tree->depthFirst('name')`, `->breadthFirst('name')`, `Recursive::of(…, cycle: ['id'])`, `$tree->looped()` |
| `f(…) OVER ([PARTITION BY …] [ORDER BY …] [ROWS/GROUPS/RANGE … [EXCLUDE …]])` | окно над строками запроса, в котором стоит; `row_number, rank, dense_rank, percent_rank, cume_dist, ntile, lag, lead, first_value, last_value, nth_value, count, sum, avg, min, max`; рамка `BETWEEN … AND …` или одна граница (`ROWS 2 PRECEDING`) | `$q->window()` |
| `LAG(x) IGNORE NULLS OVER (…)` | без пустых значений; для `LAG, LEAD, FIRST_VALUE, LAST_VALUE, NTH_VALUE` | `$w->lag($x, ignoreNulls: true)` |
| `x.row_number() OVER (PARTITION BY x.user_id ORDER BY x.id) = 1` в `WHERE` | окно над строками запроса `x` из `FROM (FROM orders o WHERE …) x`: первый заказ каждого без списка внутри | `$x->window()->…->rowNumber()` |
| `UPDATE t SET a = x.sum(x.total) FROM orders x WHERE x.user_id = t.id` | значения из строк каждого; у кого их нет, тот не меняется. `CORRELATE orders x ON …` вместо `FROM` меняет всех: `count` 0, `sum` NULL | `$x = $update->correlate($orders, …)` |
| `FROM (FROM users UNION ALL FROM archive) x` | без списков: берутся те колонки, которые читают. Без `ALL`, `INTERSECT`, `EXCEPT` — если таблицы описаны, иначе нужен список | — |
| `f(…) OVER w … WINDOW w AS (PARTITION BY …), v AS (w ORDER BY …)` | окно с именем: описано один раз, после `HAVING` и до `ORDER BY`. `OVER (w ORDER BY … ROWS …)` добавляет к нему порядок или рамку, которых у него нет; `PARTITION BY` — только у него самого. Окно может стоять на объявленном раньше | `$w = $q->window()->…` — просто переменная |
| `… FOR UPDATE / SHARE / NO KEY UPDATE / KEY SHARE [OF a, b] [NOWAIT / SKIP LOCKED]` | блокировка | `->lock()` |
| `DELETE FROM t … ORDER BY x LIMIT n`, `UPDATE t SET … ORDER BY x LIMIT n` | изменить порцию: первые `n` строк по порядку (docs/queries.md, §11) | `(new Rows(limit: n))->from($t)->orderBy($t->x)->delete($t)` |
| `(x > 1) IS [NOT] TRUE / FALSE / UNKNOWN` | да или нет, даже когда условие неизвестно | `->isTrue()`, `->isFalse()`, `->isNull()` |
| `x BETWEEN SYMMETRIC b AND a` | границы в любом порядке | `between(a, b)` или `between(b, a)` |
| `(a, b) OVERLAPS (c, d)` | два периода пересекаются; вместо конца можно `INTERVAL`; конец в период не входит | `Sql::overlaps(a, b, c, d)` |
| `o.data.client`, `o.data.items[1].price`, `UNNEST(o.data.items) AS i`, `i.price` | JSON, описанный в таблице: члены через точку, список строками (docs/functions.md) | `$o->data->client`, `->items->at(1)->price`, `Unnest::of($o->data->items)` |
| `SET data.client = 'x', data.to.zip = '5', data.items[o.n].price = 10` | поменять поля JSON, описанного в таблице, остальное не трогая (docs/functions.md) | `'data' => $o->data->merge(['client' => 'x', 'to' => ['zip' => '5'], 'items' => ["{$o->n}" => ['price' => 10]]])` |
| `JSON_TABLE(o.doc, '$.items[*]' COLUMNS (name text, price numeric(10, 2) PATH '$.price') ERROR ON ERROR) AS t` | JSON как строки (docs/functions.md) | `Unnest::of($o->doc->items)`, `$item->value()->price` |
| `GENERATE_SERIES(1, 10) AS g (i)`, `GENERATE_SERIES(a, b, INTERVAL '1' DAY) AS d (day)` | ряд чисел или дат (docs/queries.md, §12) | `Series::numbers(1, 10)`, `Series::dates($a, $b, $step)` |
| `(SELECT id, name FROM users UNION SELECT …) x (a, b)`, `WITH x (a, b) AS (…)` | имена колонок объединения по местам, вычисленным — тоже | — |
| `u LEFT JOIN (orders o JOIN items i ON …) ON …` | сначала соединить то, что в скобках; `o` и `i` видны снаружи | подзапрос без списка |
| `INSERT INTO t (id, name) FROM (…) x` | без списка — колонки `x` с этими именами, порядок не важен | — |
| `VALUES (1, 'a'), (2, 'b')` | строки сами по себе, запрос; колонки — `column1`, `column2` | `(new Rows())->from(new Values(…))` |
| `INSERT INTO t VALUES (…)`, `INSERT INTO t DEFAULT VALUES` | без имён — все колонки по порядку, если таблица описана; строка из одних значений по умолчанию | `(new Rows())->insert($t, [])` |
| `FROM orders o TABLESAMPLE BERNOULLI (10) REPEATABLE (5)`, `SYSTEM (10)` | случайная часть строк таблицы (docs/queries.md, §13) | `$some = $orders->sample(10, seed: 5)`, `pages: true` |
| `UPDATE orders o JOIN users u ON u.id = o.user_id SET o.status = 'paid', u.n = u.n + 1`, `DELETE o, u FROM orders o JOIN users u ON …` | несколько таблиц одним запросом (docs/queries.md, §11а); колонка без имени таблицы — первой | `$rows->update($orders, […])->update($users, […])`, `$rows->delete($orders, $users)` |
| `UPDATE t CORRELATE orders o ON o.user_id = t.id SET a = o.sum(o.total), b = o.count()` | значения из строк другой таблицы; несколько сразу — `SET (a, b) = (1, 2)` | `$o = $q->correlate($orders, …)`, `$q->update($t, ['a' => $o->sum($orders->total)])` |
| `INSERT INTO t (id, …) OVERRIDING SYSTEM VALUE VALUES …` | своё число в колонку `GENERATED ALWAYS AS IDENTITY`; `USER VALUE` — число базы, данное не берётся (в MySQL — E15) | `->overriding(Overriding::System)` |
| `INSERT … ON CONFLICT [(key) [WHERE …]] DO NOTHING` / `ON CONFLICT (key) [WHERE …] DO UPDATE SET … [WHERE …]` | upsert; ключ — колонки и выражения, `(LOWER(email))`, первый `WHERE` — условие индекса; `excluded.col` — строка, которая не вставилась, `$t->excluded()->col` | `onConflictDoNothing()`, `onConflictUpdate()` |
| `random()` | случайное число | `Sql::random()` |
| `X'00ff'` | байты (docs/bytes.md) | `Sql::bytes($s)` |
| `MD5(x)`, `SHA2(x, 256)`, `SHA1(x)` | хеш, шестнадцатеричными цифрами; `SHA1` — только MySQL | `$x->md5()`, `$x->sha2(256)`, `$x->sha1()` |
| `at AT TIME ZONE 'Europe/Moscow'`, `CAST(at AS text FORMAT 'DD.MM.YYYY')` | время в поясе, дата текстом (docs/functions.md); `TO_CHAR`, `DATE_FORMAT`, `CONVERT_TZ` — отказ с подсказкой | `->atTimeZone('Europe/Moscow')`, `->format('d.m.Y')` |
| `LN(x)`, `EXP(x)`, `LOG(10, x)`, `SIN(phi)`…, `DEGREES(x)`, `RADIANS(x)`, `TRUNC(x, 2)`; наши: `FLOOR(x, 2)`, `CEIL(x, 2)`, `ROOT(x, 3)` | математика (docs/functions.md); `LOG(x)`, `LOG10(x)` — отказ с подсказкой | `->ln()`, `->log(10)`, `->degrees()->sin()`, `->floor(2)`, `->root(3)` |
| `GEN_RANDOM_UUID()`, `UUIDV7()` | новый uuid версии 4 и версии 7 (docs/functions.md) | `Sql::randomUuid()`, `Sql::uuidV7()` |
| `to_tsvector('simple', body) @@ websearch_to_tsquery('simple', 'серый кот -собака')` | полнотекстовый поиск (docs/search.md); конфигурация обязательна: `'simple'` или язык PostgreSQL (`'russian'`) | `$t->body->search('…'[, 'russian'])` |
| `occurrences(body, 'кот')`; `ts_rank(to_tsvector('simple', body), websearch_to_tsquery('simple', 'кот'))` | сколько раз слова запроса в тексте (наше имя); ранг PostgreSQL | `occurrences()`, `searchRank()` |
| `ST_Distance(at, ST_GeomFromText('POINT(1 2)', 4326))`, `ST_Area`, `ST_Contains`, `ST_Z`, `ST_3DDistance`… | фигуры по стандарту SQL/MM (docs/geometry.md) | `distance()`, `area()`, `contains()`… |
| `x.col` как целый элемент списка | колонка называется `col`, как в SQL | — |

Одно имя для двух источников одного запроса — ошибка: различайте их через `AS`.

DDL и права пишутся строкой так же, как в SQL, и разбираются в те же объекты (docs/ddl.md, docs/access.md):

| Строкой | Объектами |
|---|---|
| `CREATE TABLE [IF NOT EXISTS] t (col тип NOT NULL / NULL (обязательно; не нужно у PRIMARY KEY и identity) [DEFAULT …] [PRIMARY KEY] [UNIQUE] [REFERENCES u (id) [ON DELETE …]] [CHECK (…)], …, [CONSTRAINT n] PRIMARY KEY / UNIQUE / FOREIGN KEY / CHECK …)`; `CREATE TABLE {$t}` | `new CreateTable(new Table('t', columns: …))` |
| `CREATE TABLE t [(a, b)] AS SELECT … [WITH NO DATA]` — `(a, b)`: имена колонок; `WITH NO DATA`: только колонки, без строк | `new CreateTableAs($t, $query, withData: false)` |
| `CREATE TABLE t (LIKE users INCLUDING ALL)` — пустая таблица, как `users`: колонки, ключи, проверки, индексы; без внешних ключей | `new CreateTableLike($t, $users)` |
| `NOTIFY "orders.paid", '5'`, `LISTEN "orders.paid"`, `UNLISTEN "orders.paid"` / `*` (PostgreSQL, docs/notify.md) | `new Notify('orders.paid', '5')`, `new Listen('orders.paid')`, `new Unlisten()`; в триггере `$body->notify('orders.paid', $new->number)` |
| `LOCK TABLE orders IN EXCLUSIVE MODE [NOWAIT]` (docs/locks.md) | `new LockTable($orders, TableLock::Exclusive)` |
| `GET_LOCK('report', 5)`, `RELEASE_LOCK('report')` (docs/locks.md) | `$report->take(wait: 5)`, `->release()` у `new NamedLock('report')` |
| `ANALYZE orders, customers` (docs/explain.md) | `new AnalyzeTable([$orders, $customers])` |
| `EXPLAIN [ANALYZE] SELECT …`, `INSERT`, `UPDATE`, `DELETE`, `MERGE` (docs/explain.md) | `new Explain($query, analyze: true)` |
| `CREATE [OR REPLACE] TRIGGER log AFTER INSERT OR UPDATE ON orders FOR EACH ROW [WHEN (…)] INSERT …` или `BEGIN … END`, `DROP TRIGGER [IF EXISTS] log ON orders` (docs/triggers.md) | `new CreateTrigger('log', $orders, …)`, `DropTrigger` |
| `CREATE TRIGGER … AFTER UPDATE ON orders REFERENCING NEW TABLE AS n OLD TABLE AS o FOR EACH STATEMENT …` (PostgreSQL, docs/triggers.md) | `new CreateTrigger(…, forStatement: true, body: fn (Table $new, Table $old, TriggerBody $body) => …)` |
| `SET {$user} = 5` — переменная соединения; читается `{$user}` (docs/routines.md) | `$user->set(5)`; `$user()` |
| `CREATE [OR REPLACE] PROCEDURE p (IN a integer, OUT b text) BEGIN … END`, `DROP PROCEDURE [IF EXISTS] p`; вызов — `CALL {$p}(5)` (docs/routines.md) | `new CreateProcedure($p)`, `DropProcedure`; `$p(5)` |
| `CREATE [OR REPLACE] FUNCTION f (a integer, …) RETURNS integer RETURN a + 1 / RETURN (SELECT …)` или `BEGIN … END`, `DROP FUNCTION [IF EXISTS] f`; вызов — `{$f}(o.total, 10)` (docs/routines.md) | `new CreateFunction($f)`, `DropFunction`; `$f($o->total, 10)` |
| `CREATE DATABASE app`, `DROP DATABASE [IF EXISTS] app` | `CreateDatabase`, `DropDatabase` |
| `ALTER TABLE t ADD [COLUMN] … [FIRST / AFTER c], DROP [COLUMN] c, RENAME [COLUMN] a TO b, MODIFY [COLUMN] c <всё определение> [FIRST / AFTER c], ADD CONSTRAINT …, DROP CONSTRAINT n, ADD [UNIQUE] INDEX n (a), DROP INDEX n, RENAME INDEX a TO b` — место колонки есть только в MySQL | `new AlterTable($t, ['c' => Column::…])` (docs/ddl.md) |
| `ALTER TABLE t ALTER [COLUMN] c SET DATA TYPE … / SET NOT NULL / DROP NOT NULL / SET DEFAULT … / DROP DEFAULT` — одно изменение, остальное у колонки остаётся; описывать таблицу не нужно (docs/ddl.md) | `'c' => Column::keep()->type(ColumnType::integer(8))`, `->notNull()`, `->nullable()`, `->default(5)`, `->withoutDefault()` |
| `CREATE TEMPORARY TABLE …` (все виды выше) `[ON COMMIT DROP / DELETE ROWS / PRESERVE ROWS]`, `DROP TEMPORARY TABLE [IF EXISTS] t` (docs/ddl.md) | `new CreateTable($t, temporary: true, onCommit: OnCommit::Drop)`, `new DropTable([$t], temporary: true)` |
| `CREATE SEQUENCE [IF NOT EXISTS] n [START WITH 100] [INCREMENT BY 5]`, `ALTER SEQUENCE n RESTART [WITH 1000]`, `DROP SEQUENCE [IF EXISTS] n [CASCADE]`; следующее число — `NEXT VALUE FOR n` (docs/sequences.md) | `new CreateSequence(new Sequence('n', start: 100, step: 5))`, `RestartSequence`, `DropSequence`; `$sequence->next()` |
| `… DEFERRABLE [INITIALLY DEFERRED / IMMEDIATE]` у ключа колонки и таблицы, `SET CONSTRAINTS ALL / a, b DEFERRED / IMMEDIATE` — PostgreSQL (docs/ddl.md) | `->references($u->id)->deferrable()`, `$t->unique([…], deferrable: true)`; `new SetConstraints(deferred: true)` |
| `UNIQUE (room, during WITHOUT OVERLAPS) [WHERE (…)]` у таблицы; `EXCLUDE USING gist (…)` — ошибка с подсказкой (docs/ddl.md) | `$t->unique(['room'], withoutOverlaps: 'during', where: …)` |
| `CREATE TABLE … PARTITION BY RANGE / LIST / HASH (c) (PARTITION a FOR VALUES FROM (…) TO (…) / IN (…) / DEFAULT, …)`, `PARTITIONS 4`; `ALTER TABLE t ADD PARTITION … / DROP PARTITION a / DETACH PARTITION a` (docs/partitions.md) | `$t->partitionByRange('c', ['a' => Range::of(…)])`, `partitionByList`, `partitionByHash`; `new AlterTable($t, partitions: ['a' => Partition::drop()])` |
| `CREATE [OR REPLACE] POLICY own ON orders [AS RESTRICTIVE] [FOR SELECT] [TO app] USING (user_id = {$user}) [WITH CHECK (…)]`, `DROP POLICY [IF EXISTS] own ON orders`, `ALTER TABLE orders ENABLE / DISABLE / FORCE / NO FORCE ROW LEVEL SECURITY` (PostgreSQL, docs/policies.md) | `new CreatePolicy('own', $orders, fn ($orders) => …)`, `DropPolicy`, `new AlterTable($orders, rowSecurity: RowSecurity::Forced)` |
| `COMMENT ON TABLE t IS 'x'`, `COMMENT ON COLUMN t.c IS 'x'`, `IS NULL` — убрать; `COMMENT 'x'` внутри определения (MySQL) — ошибка с подсказкой | `new AlterTable($t, ['c' => Column::keep()->comment('x')], comment: 'x')`; у новой таблицы — `$t->comment('x')`, `Column::…->comment('x')` (docs/ddl.md) |
| `ALTER TABLE t RENAME TO u`, `DROP TABLE [IF EXISTS] a, b [CASCADE]`, `TRUNCATE TABLE a, b [CONTINUE IDENTITY]` (по умолчанию счётчик сбрасывается, как в объектах) | `RenameTable`, `DropTable`, `TruncateTable` |
| `CREATE [UNIQUE] INDEX [CONCURRENTLY] n ON t (lower(email), created DESC, …) [INCLUDE (a, b)] [NULLS NOT DISTINCT] [WHERE …]`, `CREATE INDEX n ON t USING gin (tags)`, `DROP INDEX n ON t` | `CreateIndex` (WHERE — PostgreSQL; `CONCURRENTLY` — `concurrently: true`: в таблицу пишут, пока индекс строится), `DropIndex` |
| `CREATE INDEX n ON t USING gin (to_tsvector('simple', body))`; несколько колонок — `to_tsvector('simple', title, body)` | `CreateIndex(…, fulltext: true)` (docs/search.md) |
| `CREATE [OR REPLACE] [MATERIALIZED] VIEW v [(a, b)] AS SELECT … [WITH [LOCAL / CASCADED] CHECK OPTION]`, `DROP VIEW`, `REFRESH MATERIALIZED VIEW`, `CREATE / DROP SCHEMA` | `CreateView`… |
| `CREATE USER [IF NOT EXISTS] bob [WITH] PASSWORD :pw [CONNECTION LIMIT n]` (не указан — без ограничения); `'bob'@'host'`; `CREATE ROLE app` | `CreateUser`, `CreateRole`; пароль всегда `Secret` |
| `ALTER USER bob [WITH] PASSWORD … / CONNECTION LIMIT n / CONNECTION LIMIT NULL (снять предел) / LOGIN / NOLOGIN` (что не названо — не меняется); `DROP USER / ROLE`; `ALTER USER a RENAME TO b` | `AlterUser`, `DropUser`, `RenameUser` |
| `GRANT SELECT, UPDATE (a, b) ON [TABLE] t TO app [WITH GRANT OPTION]`; `ALL [PRIVILEGES]` | `Grant` |
| `… ON ALL TABLES IN SCHEMA s` (те, что есть) / `… ON s.* [FOR ROLE создатели]` (и будущие) | `TablesOf::existing()` / `always()` |
| `REVOKE [IF EXISTS] [GRANT OPTION FOR] … FROM … [CASCADE]` | `Revoke` |
| `GRANT app TO bob [WITH ADMIN OPTION] [, INHERIT FALSE]`, `REVOKE [ADMIN OPTION FOR] app FROM bob` | `GrantRole`, `RevokeRole` |
| `ALTER TABLE / VIEW / SCHEMA x OWNER TO r` | `ChangeOwner` |

Типы колонок — одно имя на тип (С5): `smallint`, `integer`, `bigint`, свои `tinyint` и `mediumint`, у целых `UNSIGNED`; `numeric(p, s)`, `real`, `double precision`, `varchar(n)`, `char(n)`, `text`, `tinytext`/`mediumtext` (предел в байтах), `boolean`, `date`, `time(f) [with time zone]`, `timestamp(f) [with time zone]`, `interval year to month`, `interval day to second`, `interval` (месяцы и время, PostgreSQL), `T ARRAY[n]` (массив; `T[]` PostgreSQL — ошибка с подсказкой), `T ARRAY[n] ARRAY` (массив массивов), `year`, `ENUM('a', 'b')`, `json`/`jsonb`, `uuid`, `bytea`, `binary(n)`/`varbinary(n)`, `bit(n)`, `money`, `macaddr`; `COLLATE …_as_ci` делает строку нечувствительной к регистру (`…_ai_ci` — и к ударениям); `GENERATED BY DEFAULT AS IDENTITY`. Синоним (`int`, `bool`, `timestamptz`, `datetime`, `longblob`, `AUTO_INCREMENT`…) — ошибка с подсказкой. Имя значит то же, что в PostgreSQL: `text` без предела, `timestamp` без пояса и с микросекундами, `json` — текст как написан (`jsonb` — нормализованный); без долей секунды — `timestamp(0)`. Незнакомое имя пишется как есть (`ColumnType::raw`). `FLOAT` — ошибка: в MySQL это одинарная точность, в PostgreSQL двойная.

Всё остальное — как в SQL: `SELECT [DISTINCT] … FROM … [INNER|LEFT|RIGHT|FULL] JOIN … ON … WHERE … GROUP BY … HAVING … ORDER BY x [ASC|DESC] [NULLS FIRST|LAST] … [OFFSET n ROWS] [FETCH FIRST n ROWS ONLY]` или `LIMIT n [OFFSET m]` (без `NULLS` — как в PostgreSQL: NULL в конце при ASC, docs/queries.md §8), `UNION/INTERSECT/EXCEPT [ALL]`, `INSERT INTO … (…) VALUES (…)[, (…)…] | SELECT …` (несколько строк — вставка из `Values`), `UPDATE … SET … [FROM …] WHERE …`, `DELETE FROM … WHERE …`, операторы, `AND/OR/NOT`, `IS NULL`, скобки, строки и числа.

### 3а. `USING` и имена без источника

```sql
SELECT id, name, total          -- id общий, name только в users, total только в orders
FROM users u
JOIN orders o USING (id)
JOIN refunds r USING (id)       -- слева общий id: он один
```

| Запрос | Что будет |
|---|---|
| `… JOIN orders o ON o.user_id = u.id JOIN x USING (id)` | ошибка: слева `id` есть и у `u`, и у `o` |
| `SELECT total` при неописанных таблицах и двух источниках | ошибка: колонка может быть в любой из них — напишите `o.total` |
| `SELECT total` при описанных таблицах | работает, если `total` есть только у одной |
| `SELECT *` | общие колонки первыми и по одному разу, потом остальные; `u.*` — все колонки `u` |
| имя, которого нет в подзапросе | берётся из запроса вокруг, как в SQL (если таблицы подзапроса описаны) |

`NATURAL JOIN` — ошибка с подсказкой: условие в нём зависит от того, какие колонки есть в таблицах сегодня. `LATERAL` — тоже: подзапрос в `JOIN` и так видит таблицы перед ним.

## 4. Примеры: строка → то же, что объекты → SQL

### C8 — два агрегата без размножения

```php
$ordersQ   = Sql::rows("FROM {$orders} WHERE {$orders}.user_id = {$users}.id");
$paymentsQ = Sql::rows("FROM {$payments} WHERE {$payments}.user_id = {$users}.id");

$q = Sql::select("
    SELECT {$users}.name, {$ordersQ}.count() AS orders, {$paymentsQ}.count() AS payments
    FROM {$users}
    CORRELATE {$ordersQ}
    CORRELATE {$paymentsQ}
");
```

Даёт тот же SQL, что C8 в `tests/Placement/CasesTest.php`: `LEFT JOIN (… GROUP BY …)` и `COALESCE(…, 0)`, 3 и 2, а не 6 и 6.

`FROM …` без `SELECT` — запрос без списка: что из него выбрать, библиотека решит сама по тому, что используется снаружи.

### C5 — соседняя ветка

```php
$q = Sql::select("
    SELECT {$users}.name, {$oi}.product_id AS product
    FROM {$users}
    JOIN (FROM {$oi} WHERE {$oi}.order_id = {$orders}.id)
    JOIN (FROM {$orders} WHERE {$orders}.user_id = {$users}.id ORDER BY {$orders}.created_at DESC FETCH FIRST 1 ROWS ONLY)
");
```

Порядок джойнов неважен: библиотека сама поставит зависимый подзапрос после того, на который он ссылается, и сделает LATERAL.

### D4 — UPDATE со значением из другой таблицы

```php
$u = Sql::update("
    UPDATE {$orders} SET user_name = {$users}.name
    FROM {$users} WHERE {$users}.id = {$orders}.user_id
");
```

То же, что D4: скалярный подзапрос плюс EXISTS, а при нескольких кандидатах ошибку выдаёт база.

### Смешивание

```php
$q = new SelectQuery(['name' => $users->getString('name')], (new Rows())->from($users)->from($ordersQ, joinType: JoinType::Correlate)
    ->where(Sql::condition("{$ordersQ}.count() > 1 OR {$users}.name = 'Ann'")));
```

## 5. Как устроено

1. Лексер: токены объектов `⟦…⟧`, ключевые слова, идентификаторы, литералы, операторы.
2. Грамматика на `eugene-erg/peg-parser` (PEG: упорядоченный выбор, именованные узлы, ошибки со строкой и колонкой).
3. Дерево разбора → наши объекты: `Rows`, `Join`, функции (`Equals`, `Plus`, …), агрегаты. Дальше — обычная компиляция.

Ошибки — с местом: `There is no foo(…)… At line 1, column 32: …ame FROM users u WHERE ▸foo(1)`. После объекта в той же строке колонки нет: сколько букв занимает `{$users}` в коде, здесь неизвестно, — остаётся само место: `At line 1: … FROM {users} u WHERE ▸foo(1)`. Тексты в кавычках не показываются: там может быть пароль.

## 6. Решения, которые нужны

**С1. Значения пользователя.** Решено 2026-12-18: три способа, все дают параметры, а не текст.

1. **Привязки вторым аргументом** — как в PDO: `Sql::select("… WHERE {$users}.name = :name", ['name' => $name])`.
2. **Обёртка прямо в строке**: `{$q($name)}` — `$q` вызываемый объект, `$q($name)` даёт объект-значение со своим токеном.
3. **Отложенные** — как `Assert::ref()` в eugene-erg/assert: правило строится один раз со ссылкой, данные приходят потом. Здесь `:name` без привязки (или `Sql::param('name')` в объектном API) остаётся именованным параметром; собранный один раз `CompiledQuery` получает значения перед выполнением: `$compiled->bind(['name' => $name])`. Можно кешировать SQL и выполнять много раз. Нет значения для параметра — ошибка со списком недостающих. В объектном API параметру можно дать тип — `Sql::param('min', SqlType::Integer)` — тогда он сравнивается как число (`$t->salary->greater(Sql::param('min', SqlType::Integer))`), а `bind()` не примет значение другого вида (`'5'` вместо `5`): не угадываем, а говорим. NULL подходит любому типу.

Способы 1 и 3 — один синтаксис `:name`: привязано при разборе — сразу параметр, нет — ждёт `bind()`. `::` (приведение типа в PG) не путается с `:name`.

Параметр — одно значение, а в `IN (:ids)` — список: и сразу, и отложенный.

```php
$q = Sql::select("SELECT o.id FROM {$orders} o WHERE o.id IN (:ids)");
$db->fetchAll($q, ['ids' => [1, 2]]);   // IN (?, ?)
$db->fetchAll($q, ['ids' => []]);       // FALSE: ни одной строки; NOT IN — все
```

Объектами так же: `$orders->id->in(...$ids)`, отложенный — `$orders->id->in(Sql::param('ids'))`. `NULL` в списке — ошибка: ему ничто не равно, и `NOT IN` не нашёл бы ничего.

Значением может быть и дата PHP: `$db->fetchAll($q, ['since' => new DateTimeImmutable('-1 day')])`. Рядом с колонкой моментов (`timestampTz()`) это тот же момент, в каком бы поясе ни была дата; рядом с `timestamp()` — время на её часах; рядом с `date()` — её день. Так же и перечисление (docs/enums.md).

**Комментарии** — `-- до конца строки` и `/* … */`, можно один в другом, как в стандарте и PostgreSQL; в запрос они не попадают. `/*! … */` и `/*+ … */` — команды самой базе, а не комментарии: ошибка.

Остаётся защита от случайного `{$name}` с обычной строкой: PHP не даёт отличить её от текста запроса в рантайме, и даже без кавычек `WHERE id = {$id}` с `$id = "1 OR 1=1"` разберётся как корректный SQL. Предложение: **правило PHPStan** (как расширение в assert): в строке для `Sql::*` интерполировать можно только наши объекты (источники, значения, `$q(...)`, параметры); любая другая подстановка — ошибка анализа. Тогда литералы, написанные программистом (`'paid'`), разрешены и безопасны.

**С2.** Решено: колонки без типа можно; где тип обязателен (NULL-заполнение юниона, приведение) — ошибка E14 с подсказкой написать `{$t->getString('x')}`.

**С3.** Решено: и целые запросы (`Sql::select/insert/update/delete/statement`), и фрагменты (`Sql::condition`, `Sql::expr`).

**С4.** Решено: `⟦t:слово:17⟧`, слово — своё у каждого процесса, чтобы текст пользователя не мог им оказаться.

**Проверка строк до запуска** — правило PHPStan `preparer.sql` (`extension.neon`): читает строку тем же разбором, что и `Sql::select()`, а вместо объектов ставит похожие: таблицу с теми же колонками, значение того же типа. Находит опечатки в словах, функциях, колонках и источниках, лишние привязки. О чём PHPStan знает мало (таблица без описания, `Rows`), о том не судит: проверяет только слова и функции. PHPStan не отличает целое от дробного и текст от байтов, поэтому ошибки, которые зависят от этого, видны при запуске.

**Защита от сырых подстановок** — правило PHPStan `preparer.rawInterpolation` / `preparer.sqlNotLiteral` (`extension.neon`, подключается само через phpstan/extension-installer): в строке для `Sql::*` можно интерполировать только источники, значения (`AbstractType`, в том числе `$q($v)`) и части юниона; SQL, собранный в другом месте, — ошибка анализа.

**С5. Чей это синтаксис.** Исключение (2026-12-22): `LIMIT n [OFFSET m]` принимается наравне с `FETCH FIRST` — так пишут почти все, смысл один. Решено 2026-12-19: свой, с одной записью на операцию. Основа — стандарт SQL; где в стандарте нет, — запись PostgreSQL; где нет и её, — наше имя. Запись значит то же, что в источнике: знакомая на вид запись с другим смыслом — ловушка, поэтому такая запись отклоняется с подсказкой (`->>` даёт текст любого значения — пишите `JSON_VALUE`). Отвергнуто: принимать записи обеих баз (`REGEXP` рядом с `~`) — две записи на одну операцию и пересечения (`->'$.a'` — ключ в PostgreSQL и путь в MySQL). Синонимы (2026-12-19): если у стандарта и у PostgreSQL разные записи одного смысла, остаётся стандартная — `LISTAGG`, не `string_agg`; `<>`, не `!=`; `CAST`, не `::`; `LIKE_REGEX`, не `~`; имена типов тоже по одному. Запись базы (`REGEXP`, `group_concat`, `INTERVAL 1 DAY`, обратные кавычки, `IDENTIFIED BY`…) — ошибка с подсказкой, что писать. Исключение — магические значения: их не берём и у PostgreSQL. Снять предел подключений — `ALTER USER … CONNECTION LIMIT NULL`, как `null` в объектах, а не `-1`; в `CREATE USER` предел просто не пишут (`NULL` там — второе написание того же, ошибка). Решено 2026-12-19. Текст, который написала сама база (определение представления, DEFAULT, CHECK), читается со всеми её записями: это не строка программы.


## Как устроен разбор

`SqlGrammar` разбирает строку в дерево, `Syntax\Builder` делает из дерева те же объекты, что и объектный API. Каждую часть синтаксиса читает свой класс: `QueryBuilder` — SELECT и UNION, `SourceBuilder` — FROM, `ExpressionBuilder` — выражения, дальше по темам (`ComparisonBuilder`, `CallBuilder`, `CastBuilder`, `JsonBuilder`, `IntervalBuilder`…), `DdlBuilder` и `AccessBuilder` — таблицы и права. Друг друга они находят через `Builder`; чтение самого дерева, привязанные значения и ошибки с местом в строке — в `Tree`. Новый синтаксис идёт в класс своей темы, а не в `Builder`.
