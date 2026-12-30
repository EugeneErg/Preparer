# Запросы: WITH, INTERSECT/EXCEPT, окна, upsert, блокировки, транзакции

Правило то же, что везде: одно API для PostgreSQL и MySQL 8.0; где диалект умеет иначе — повторяем тем, что у него есть, не меняя смысла; где нельзя — отказ с кодом (E15), а не тихая замена.

## 0. Источник и список

`Rows` — это строки: откуда, какие, в каком порядке. Списка колонок у него нет, он такой же источник, как `Table`, `Union` и `Values`.
Что из строк взять, говорит запрос, `SelectQuery`: сначала список, потом строки, как в самом SQL.

```php
$big = (new Rows())->from($orders)->where($orders->total->greater(100));

$db->fetchAll(new SelectQuery(['id' => $orders->id], $big));
$db->fetchAll(new SelectQuery(['n' => $big->count(), 'sum' => $big->sum($orders->total)], $big));
$db->fetchAll(new SelectQuery(['id' => $orders->id], $orders));   // всей таблицы; так же — объединения, Values
$db->fetchAll(new SelectQuery(['now' => Sql::now()]));            // ни из чего: одна строка

$q->from($big);                                                   // источник для другого запроса
$q->from(new SelectQuery(['id' => $orders->id], $big));           // нельзя: запрос — не источник, это видит PHPStan
```

| | Что это | Список |
|---|---|---|
| `Rows`, `Table`, `Union`, `Values`, `View`, `Recursive` | строки, их читают | нет |
| `SelectQuery`, `InsertQuery`, `UpdateQuery`, `DeleteQuery`, `MergeQuery` | запрос, его выполняют | есть |

В конце цепочки то же пишется короче: `$rows->select([…])`, `$rows->insert($t, […])`, `$rows->update($t, […])`, `$rows->delete($t)` — это те же `new SelectQuery([…], $rows)` и остальные.

Запрос не источник и не значение, внутрь другого он не попадает: его не берут ни `from()` и `correlate()`, ни `in()`, `equals()` и список, ни строка. Дают его только тому, кому нужен весь запрос, или где строки сходятся по колонкам:

| Где | |
|---|---|
| `new Union(false, new SelectQuery(…, $big), new SelectQuery(…, $old))`, `Recursive::of(…)` | части сходятся по колонкам; из одного `$big` можно взять и две части |
| `new InsertQuery($t, new SelectQuery(…))`, `new View('v', new SelectQuery(…))`, тело функции | это и есть весь запрос |

Что в SQL пишут вложенным `SELECT` в условии или в списке, спрашивают у самих строк:

| SQL | |
|---|---|
| `u.id IN (SELECT o.user_id FROM orders o)` | `$big->some($orders->user_id->equals($users->id))` |
| `total > (SELECT AVG(x.total) FROM orders x)` | `$all = $q->correlate($x)`, потом `$all->avg($x->total)` |
| `ARRAY(SELECT o.id FROM orders o)` | `$own->arrayAgg($orders->id)->coalesce([])` |

`$users->id->in($orders->user_id)` о присоединённых строках — ошибка: `in()` берёт значения.

Порядок, предел и блокировка — о строках, поэтому стоят у `Rows`.

Строкой то же: `Sql::select('SELECT …')` — запрос, `Sql::rows("FROM {$orders} o WHERE o.total > 100")` — источник.

### Вставить

```php
(new Rows())->insert($orders, ['user_id' => 5, 'total' => 100]);          // Rows ни из чего — одна строка
$old->insert($archive, ['id' => $orders->id, 'total' => $orders->total]); // по строке на каждую: INSERT … SELECT
new InsertQuery($orders, new Values(['user_id' => 5, 'total' => 1], ['user_id' => 6, 'total' => 2])); // колонки по именам
(new Rows())->insert($orders, []);                                        // DEFAULT VALUES
```

Порядок `orderBy()` — порядок вставки: по нему база даёт номера. С `limit` он говорит и какие строки вставить.

Источник — любой: `Rows`, `Table`, `Values`, `Union`, строки другого изменения (docs/returning.md).

Список и строки, откуда он, — везде один и тот же `SelectQuery`: сам `SELECT`, часть `Union`, что вставить, что записать. Короткие методы его и собирают:

| Коротко | То же |
|---|---|
| `$rows->select([…])` | `new SelectQuery([…], $rows)` |
| `$rows->insert($t, […])` | `new InsertQuery($t, new SelectQuery([…], $rows))` |
| `$rows->update($t, […])` | `new UpdateQuery($t, new SelectQuery([…], $rows))` |
| `$rows->delete($t)` | `new DeleteQuery($t, $rows)` |
| `$change->select([…])` | `new SelectQuery([…], $change)` — `RETURNING` (docs/returning.md) |

### Те же строки изменить или удалить

```php
$old = (new Rows())->from($orders)->where($orders->created_at->less($date));

$db->fetchAll($old->select(['id' => $orders->id]));              // показать
$db->execute($old->update($orders, ['archived' => true]));       // изменить
$db->execute($old->delete($orders));                             // удалить
$db->execute((new Rows())->from($orders)->update($orders, ['archived' => false])); // вся таблица
```

- Таблицу называют всегда: в запросе их бывает несколько. Каждая её строка меняется один раз, сколько бы строк ни дал `JOIN`.
- Изменённые строки читают как любые другие: `->select([…])` или `from($change)` (docs/returning.md). Строки берутся такими, какие они сейчас: что добавите в `$old` потом, сюда не попадёт.
- Какие строки менять, говорит только `Rows`: своих `where()`, `from()` и `correlate()` у изменения нет, значения даются сразу.
- Колонка в значении — то, что было до изменения, в каком порядке их ни пиши: `['a' => $t->b, 'b' => $t->a]` меняет их местами. MySQL присваивает по очереди, поэтому порядок мы ставим сами, а где его нет, сначала находим значения — таблице нужен ключ.
- `limit` считает строки таблицы. Условие на другие — через `correlate()`: `$q->where($q->correlate($users, …)->exists())`; с `from()` предел считал бы строки соединения, это ошибка.
- `limit` и `orderBy()` переходят. Чтобы удалились ровно показанные строки, порядок должен быть полным: добавьте в конец ключ.
- Где строка запроса — не одна строка таблицы, будет ошибка: `groupBy()`, агрегаты самого запроса, `distinct`, `offset`, `limit` вместе с `JOIN`, `LEFT JOIN` самой таблицы.

## 1. Запрос, прочитанный дважды, и рекурсия

WITH сам по себе не нужен: запросы — объекты, и вынести ли запрос в WITH, решает компилятор. Пользователь говорит только, что он имеет в виду.

**`copy()` — то же определение, вычисленное ещё раз** (как если бы запрос написали в SQL дважды). **`reuse()` — те же строки, прочитанные ещё раз** (вычислить один раз).

```php
$paid = (new Rows())->from($orders)->where($orders->status->equals('paid'));
$again = $paid->copy();
$o2 = $again->of($orders);                     // $orders внутри копии — типизированная Table

new SelectQuery([
      'paid' => $orders->total,                 // из самого запроса
      'again' => $o2->total,                    // из копии
      'status' => $o2->status,                  // любое поле копии поднимется, как у оригинала
      'n' => $again->count(),                   // агрегаты и окна копии — тоже
  ], $q->from($users)
  ->from($paid, $orders->user_id->equals($users->id))
  ->from($again, $o2->user_id->equals($users->id), JoinType::Left));
// WITH "w1" AS NOT MATERIALIZED (SELECT … "status" AS "c1" … ) SELECT … FROM "users" … JOIN "w1" AS "t2" … LEFT JOIN "w1" AS "t4" …
```

Копия полноправна: подъём значений, агрегаты, окна — как у оригинала. Она следует за изменениями оригинала и сама не меняется. Чей источник имеется в виду:
- `$o2 = $copy->of($orders)` — внутри этой копии, всегда однозначно;
- `$orders` напрямую — из самого запроса, если он есть в операторе; если его нет и копия одна — из неё;
- если самого запроса нет, а копий несколько — E18: не угадываем, укажите `of()`.

Как это пишется:

| | `copy()` | `reuse()` |
|---|---|---|
| запрос даёт одни и те же строки | одна запись WITH на все встречи (`NOT MATERIALIZED` в PostgreSQL: планировщик проталкивает условия внутрь, как с подзапросом) | так же |
| в запросе есть случайность | каждая встреча — свой подзапрос на месте: строки могут различаться, как и просили | одна запись WITH, `MATERIALIZED`: вычисляется один раз |
| запрос читает внешний (заказы *этого* пользователя) | на месте, у каждой встречи своя связь | на месте, если строки не могут различаться; иначе E15 — WITH не видит внешний запрос, а второе вычисление дало бы другие строки |

Случайность компилятор определяет сам и осторожно (не уверен — считает случайным): `Sql::random()`, `Sql::randomUuid()`, `Sql::uuidV7()`; `limit`/`offset` без полного порядка (полный — включает уникальный ключ единственной таблицы запроса, по её схеме); оконная функция, зависящая от порядка строк, без полного порядка; `SKIP LOCKED`. `Sql::now()` — не случайность: в одном операторе это одно значение.

Что WITH со ссылкой из двух мест вычисляется один раз и при случайности, проверено на настоящих базах: PostgreSQL 16 (и по документации), MySQL 8.0.46. Для более ранних версий MySQL это не проверено: `reuse()` запроса со случайностью там — E15. Синтаксис `MATERIALIZED` требует PostgreSQL 12+.

Агрегат подзапроса, присоединённого обычным JOIN, считается по сгруппированной копии этого подзапроса, а условие `ON` становится её ключом. Если условие не вида «его значение = внешнее значение» — E4: перенесите условие внутрь. Если в подзапросе случайность — E15: копия посчитала бы другое вычисление.

**Рекурсия** — единственное, что без WITH не выразить, поэтому это отдельный объект:

```php
$s = new Table('staff');
$tree = Recursive::of(
    new SelectQuery(['id' => $staff->id, 'depth' => Sql::value(0)], (new Rows())->from($staff)->where($staff->boss_id->isNull())),
    fn (Recursive $tree) => new SelectQuery(
        ['depth' => $tree->getInteger('depth')->plus(1), 'id' => $s->id],
        (new Rows())->from($s)->from($tree, $s->boss_id->equals($tree->getInteger('id'))),
    ),
    distinct: false,                              // UNION ALL; true — UNION, повтор строки отбрасывается
);
```

- Читается только по своим колонкам (список якоря, с их типами): строки приходят из разных итераций, поднять «поле шага» однозначно нельзя.
- Шаг выбирает те же колонки, что и якорь; порядок неважен — берутся по имени в порядке якоря.
- Голое значение в частях (`Sql::value(0)`) приводится к своему типу (`CAST`): иначе PostgreSQL примет параметр за текст.
- Не может ссылаться на внешний запрос (E2).
- `$tree->reuse()` — ещё раз те же строки (та же запись WITH); `$tree->copy()` — то же, пока нет случайности; со случайностью — своя запись WITH и своё вычисление.
- В MySQL тип колонки рекурсивного запроса задаёт якорь: строка из шага длиннее строк якоря будет обрезана — это поведение базы.

**Круг в дереве.** Если `6 → 7 → 8 → 6`, рекурсия не кончится. Назовите, по чему узнаётся строка:

```php
$tree = Recursive::of($roots, $step, cycle: ['id']);
$rows->from($tree)->where($tree->looped()->not());
```

```sql
WITH RECURSIVE tree AS (…) CYCLE id SET looped USING path
SELECT tree.id FROM tree WHERE NOT looped
```

- Строка, которая уже была на пути к самой себе, берётся ещё раз с `looped() = true`, и дальше от неё не ищут. По ней видно, где круг; не нужна — `->not()`.
- «На пути» — не «во всём ответе»: строка, к которой ведут два пути, будет дважды, и обе без пометки.
- Колонок может быть несколько, `NULL` в них равен `NULL`.

**Порядок дерева:**

```php
$rows->orderBy($tree->depthFirst('name'));     // ветка за веткой: строка, потом всё, что под ней
$rows->orderBy($tree->breadthFirst('name'));   // уровень за уровнем
```

```sql
WITH RECURSIVE tree AS (…) SEARCH DEPTH FIRST BY name SET ord CYCLE id SET looped USING path
SELECT tree.id FROM tree ORDER BY ord
```

- Соседи — по названным колонкам. У тёзок ветки перемешаются, как и в стандарте: добавьте колонку, которая их различает, `depthFirst('name', 'id')`.
- Порядков у одного дерева может быть несколько. Это только порядок: выбрать его нельзя (E15), базы пишут его по-разному. `path` тоже не читается.
- С `distinct: true` порядок требует `cycle`: строки разных путей различаются, `UNION` их уже не отбросит, и запрос мог бы не кончиться.
- PostgreSQL с версии 14 умеет это сам. Для старых версий, для нескольких порядков и для MySQL путь и ключи собираются в колонках дерева; дерево тогда должно стоять в `from()` самого шага, не в подзапросе. В MySQL порядок по `float` — отказ (E15).
- В шаге `looped()` и порядок не читаются: они — о готовом дереве.

WITH пишется перед всем оператором; в MySQL для INSERT — после `INSERT INTO t (…)`, как он требует.

## 2. INTERSECT и EXCEPT

```php
$both = Union::intersect(true, $a, $b);      // INTERSECT; false — INTERSECT ALL
$only = Union::except(true, $a, $b, $c);     // строки $a, которых нет ни в $b, ни в $c
```

Эти операции сравнивают строки целиком, поэтому, в отличие от UNION:
- все части выбирают одинаковые колонки (по имени, порядок любой) — иначе ошибка при построении;
- сравниваются всегда все колонки, а не только используемые снаружи;
- колонок отдельной части (`part(n)`) нет.

MySQL умеет их с 8.0.31. Раньше форма DISTINCT пишется через `[NOT] EXISTS` с NULL-безопасным сравнением (`<=>`), что значит то же самое; у формы ALL такого эквивалента нет — E15.

**Ошибки самого MySQL (8.0.46).** Внутри другого запроса он сравнивает `NULL` с тем, что стояло на этом месте в прошлой строке, и находит общие строки, которых нет; а если к результату что-то присоединяют, читает и вычеркнутые. Поэтому рядом с колонками, где бывает `NULL`, мы пишем `x IS NULL` и сравниваем и его, а результат сначала читаем целиком: `SELECT … FROM (… INTERSECT …) t LIMIT 18446744073709551615`. Цена — ещё одна временная таблица.

В строковом синтаксисе: `SELECT … INTERSECT [ALL] SELECT …`, `… EXCEPT …`. Вперемешку — как в стандарте: сначала `INTERSECT`, остальные слева направо, так что `a UNION b INTERSECT c` — это `a UNION (b INTERSECT c)`; то же с `UNION` и `UNION ALL` рядом. Другой порядок — скобками.

`UNION`, `INTERSECT` и `EXCEPT` в строке стоят сами по себе, в `FROM`, `JOIN`, `CORRELATE`, `EXISTS`, `WITH`, `INSERT … SELECT`, представлении.
- Столбцы идут по местам, имена — от первой части, как в стандарте; в остальных частях имена не нужны. Чего в части нет, пишется `NULL`. (В объектах `new Union(…)` столбцы сходятся по именам, недостающие — NULL.)
- `ORDER BY` и `LIMIT` после последней части — всего результата; одной части — в скобках: `(SELECT … LIMIT 1) UNION ALL SELECT …`.
- `UNION` без `ALL` убирает повторы целых строк, и по тем столбцам, которые снаружи не читают.

## 3. Оконные функции

Окно принадлежит запросу, над строками которого считается, — как агрегат (`$q->count()`):

```php
$ranked = (new Rows())->from($orders);
$w = $ranked->window()->partitionBy($orders->user_id)->orderBy($orders->total, desc: true);

$top3 = new SelectQuery(['id' => $orders->id, 'prev' => $w->lag($orders->total, 1, 0)], (new Rows())->from($ranked)
    ->where($w->rowNumber()->lessOrEquals(3)));
```

- Функции: `rowNumber`, `rank`, `denseRank`, `percentRank`, `cumeDist`, `ntile(n)`, `lag/lead(значение, сдвиг, по умолчанию)`, `firstValue`, `lastValue`, `nthValue(значение, n)`, `count`, `sum`, `avg`, `min`, `max`. Тип результата — тип значения, для номеров — целое.
- `count`, `sum`, `avg`, `min`, `max` считают и часть строк: `$w->count(filter: $o->total->greater(100))`, `COUNT(*) FILTER (WHERE total > 100) OVER (…)`.
- Рамка: `rows(начало, конец)` / `range(…)` — смещения от текущей строки: отрицательное — раньше, 0 — она сама, положительное — позже, null — до края. `rows(-2, 0)` — две предыдущие и текущая; `rows(null, null)` — вся партиция.

  | | шаг рамки | |
  |---|---|---|
  | `rows(-1, 0)` | строка | `ROWS BETWEEN 1 PRECEDING AND CURRENT ROW` |
  | `groups(-1, 0)` | все равные по порядку строки | `GROUPS BETWEEN 1 PRECEDING AND CURRENT ROW` |
  | `range(-100, 0)` | расстояние по значению | `RANGE BETWEEN 100 PRECEDING AND CURRENT ROW` |
  | `range(DateInterval::createFromDateString('-7 days'), 0)` | время | `RANGE BETWEEN INTERVAL '7' DAY PRECEDING AND CURRENT ROW` |

- Без части строк: `rows(-1, 1, Exclude::CurrentRow)` — соседи без самой строки (`EXCLUDE CURRENT ROW`), `Exclude::Group` — без неё и равных ей, `Exclude::Ties` — без равных, но с ней.
- В PostgreSQL всё это родное. В MySQL `GROUPS` — это `RANGE` по номеру группы (`DENSE_RANK()` во вложенном запросе), `EXCLUDE` — рамка по кускам вокруг исключённого, результаты сложены. E15 там: `EXCLUDE GROUP / TIES` из `ROWS`, `EXCLUDE` из `RANGE` по дробному числу, `NTH_VALUE` с `EXCLUDE`, `RANGE` от края до расстояния по колонке, где бывает NULL, — с `EXCLUDE` или в месяцах.
- Пропуская пустые: `$w->lastValue($p->price, ignoreNulls: true)` — `LAST_VALUE(price) IGNORE NULLS OVER (ORDER BY day)`, последнее известное значение. Так же `lag`, `lead`, `firstValue`, `nthValue`.

  | day | price | `LAST_VALUE(price)` | `… IGNORE NULLS` |
  |---|---|---|---|
  | 1 | 100 | 100 | 100 |
  | 2 | NULL | NULL | 100 |
  | 3 | 120 | 120 | 120 |

  Родное с PostgreSQL 19. До него и в MySQL значения нумеруются во вложенном запросе, и нужное берётся по номеру; вместе с `EXCLUDE` там E15.
- `lastValue` без рамки видит строки только до текущей (так в SQL): для последней строки партиции задайте `rows(null, null)`.
- Использованное в другом запросе, окно поднимается из своего как колонка (и через DISTINCT/GROUP BY по тем же правилам, что поле, E4).
- В WHERE, ON, GROUP BY и HAVING своего же запроса окна ещё не существует — E17. Отфильтровать по нему — в запросе, который читает этот, как в примере выше.

## 4. Upsert

```php
$insert = (new Rows())->insert($users, ['email' => $email, 'visits' => 1]);
$upsert = $insert->onConflictUpdate(                              // новый запрос, $insert не меняется
    ['email'],                                                    // ключ
    ['visits' => $users->visits->plus($users->excluded()->visits), 'seen' => $users->visits],
    $users->visits->less(100),                                    // необязательное условие
);
$skip = $insert->onConflictDoNothing(['email']);

// несколько строк — вставка из Values: INSERT … VALUES (…), (…); колонки по ключам
$rows = new Values(['email' => 'a@x', 'visits' => 1], ['email' => 'b@x', 'visits' => 1]);
(new InsertQuery($users, $rows))->onConflictDoNothing(['email']);
// или с отображением: (new Rows())->from($rows)->insert($users, ['email' => $rows->getString('mail')…]); выражение над строкой — INSERT … SELECT                            // или без колонок — при любом ключе
```

- `$users->visits` — значение существующей строки, `$users->excluded()->visits` — той, что не вставилась (того же типа).
- Все значения читаются из строки до изменения — в обеих базах. MySQL присваивает по очереди, и следующее значение видит уже изменённое; поэтому присваивания переставляются так, чтобы каждое прочитало старое (так же и в обычном UPDATE). Колонки, читающие друг друга (`a = b, b = a`), так не упорядочить — в MySQL это E15, в PostgreSQL работает.

| | PostgreSQL | MySQL |
|---|---|---|
| ключ | `ON CONFLICT (email)` | назвать нельзя: `ON DUPLICATE KEY UPDATE` находит строку по **любому** уникальному ключу. Найденная сверяется с названным ключом: `CASE WHEN email = excluded.email THEN … ` и ошибка, если это чужая строка |
| новая строка | `EXCLUDED.col` | псевдоним строки `` `excluded` `` (с 8.0.19), раньше `VALUES(col)`; для INSERT … SELECT — производная таблица `` `excluded` `` |
| условие | `WHERE` | `CASE WHEN условие THEN значение ELSE колонка END` для каждой колонки |
| ничего не делать | `DO NOTHING` | обновление колонки самой собой — ничего не меняет и срабатывает только на дубликате ключа (`INSERT IGNORE` подавил бы и другие ошибки) |

**Ключ** называется тем, по чему он уникален; описание таблицы для этого не нужно:

```php
$insert->onConflictUpdate(['email'], ['visits' => 1]);                       // ON CONFLICT (email)
$insert->onConflictUpdate([$users->email->lower()], ['visits' => 1]);        // ON CONFLICT (LOWER(email))
$insert->onConflictUpdate(['email'], ['visits' => 1], among: $users->deleted_at->isNull());
                                                                             // ON CONFLICT (email) WHERE deleted_at IS NULL
$insert->onConflictDoNothing();                                              // любой ключ
```

- Индекс по этому списку PostgreSQL находит сам: порядок колонок не важен, но нужны все. Такого нет — ошибка базы.
- `among` — условие самого индекса, если он не для всех строк; без него PostgreSQL такой индекс не возьмёт. В MySQL таких индексов нет — E15.
- Обновление всегда по названному ключу: по любому можно было бы изменить чужую строку — почта новая, а телефон чей-то.
- Строка с новой почтой и чужим телефоном при ключе `email` — ошибка в обеих базах, ничего не меняется. Отличие одно: если и почта, и телефон заняты, но разными строками, PostgreSQL обновит строку с этой почтой, а MySQL — её же или ошибка, смотря какой ключ он проверит первым.

Число затронутых строк базы считают по-разному: MySQL возвращает 2 за обновлённую строку, PostgreSQL — 1.

## 5. Блокировки

```php
$jobs = (new Rows(limit: 10))->from($queue)->where($queue->state->equals('new'))
    ->lock(LockMode::Update, LockWait::SkipLocked, $queue);   // FOR UPDATE OF "t1" SKIP LOCKED
```

- Режимы: `Update`, `Share`; только PostgreSQL: `NoKeyUpdate`, `KeyShare` (в MySQL — E15).
- Ожидание: `Wait`, `NoWait`, `SkipLocked`.
- `OF` — источники из собственного `from()` этого запроса (иначе E2); без них блокируются строки всех.
- Что база не разрешает (FOR UPDATE с GROUP BY, на стороне LEFT JOIN, допускающей NULL), проверяет база.

## 6–7. Транзакции и потоковое чтение

Это уже выполнение, а не построение запроса: `$db->transaction()`, `cursor()` и `chunks()` — в пакете
[eugeneerg/preparer-pdo](https://github.com/EugeneErg/preparer-pdo). Что ядро говорит о транзакции — docs/plan.md.

## 8. Порядок NULL

Куда ставить NULL без `NULLS FIRST / LAST`, стандарт оставляет базе, и базы расходятся: PostgreSQL ставит их в конец при `ASC`, MySQL — в начало. У нас — как в PostgreSQL, в обеих: NULL больше любого значения, в конце при `ASC`, в начале при `DESC`. Иначе — явно:

```php
$q->orderBy($users->last_login, desc: true, nulls: Nulls::Last);
Sql::select("SELECT … ORDER BY {$users}.last_login DESC NULLS LAST");
```

То же в окнах (`$q->window()->orderBy(…, nulls: …)`), в `stringAgg` (`[$value, true, Nulls::First]`) и в индексах (`new Order(…, nulls: …)`, `CREATE INDEX … (x NULLS FIRST)`; в индексе это меняет план, не строки, и в MySQL — E15). MySQL не знает `NULLS FIRST / LAST`: где его порядок другой, компилятор пишет `x IS NULL, x`. Ключ без NULL (колонка NOT NULL, значение, `random()`, `COUNT`) остаётся как есть — индекс работает; у колонки неописанной таблицы NULL возможен, и `IS NULL` добавляется.

## 9. Первая строка каждого: DISTINCT ON

Самый дорогой заказ каждого пользователя, целиком:

```sql
SELECT DISTINCT ON (user_id) user_id, id, total
FROM orders
ORDER BY user_id, total DESC
```
```php
$q = new SelectQuery([…], (new Rows(limit: 10))->from($o)->distinctOn($o->user_id)
    ->orderBy($o->user_id)->orderBy($o->total, desc: true));   // предел — уже отобранных строк
```

- В скобках — на что одна строка; `ORDER BY` начинается с того же, а дальше говорит, какая из строк первая. Иначе — ошибка.
- Без `ORDER BY` берётся любая строка. Равные по всему порядку — тоже любая из них: добавьте ключ, `…, total DESC, id`.
- Другой порядок результата: `SELECT … FROM (FROM orders) x WHERE x.row_number() OVER (PARTITION BY x.user_id ORDER BY x.total DESC) = 1 ORDER BY x.total`.
- Запись PostgreSQL, туда и уходит как есть; в MySQL собирается через `ROW_NUMBER() OVER (PARTITION BY …) = 1`.
- Когда рядом есть сами пользователи, то же делает `CORRELATE (FROM orders o WHERE … ORDER BY … LIMIT 1)`, и пользователь без заказов остаётся.

## 10. Первые и все равные последней: WITH TIES

Три самых дорогих заказа и все, кто делит с третьим его место:

```sql
FROM orders o ORDER BY o.total DESC FETCH FIRST 3 ROWS WITH TIES
```

Число строк может быть параметром, тогда запрос один на все страницы: `new Rows(limit: Sql::param('n'), offset: Sql::param('from'))`, строкой `LIMIT :n OFFSET :from`; значения — при выполнении, `fetchAll($q, ['n' => 20, 'from' => 40])`. Так же у `DeleteQuery` и `UpdateQuery` и у `WITH TIES`.

```php
$q = (new Rows(limit: 3, ties: true))->from($o)->orderBy($o->total, desc: true);
```

| total | `ONLY` | `WITH TIES` |
|---|---|---|
| 50, 30, **20, 20**, 10 | 50, 30, 20 (какой из двух — неизвестно) | 50, 30, 20, 20 |

- Равные — по всему `ORDER BY`; без него — ошибка. `LIMIT n` так не умеет: это запись стандарта, `FETCH FIRST`.
- `FETCH FIRST 1 ROWS WITH TIES` — не одна строка, а все первые: компилятор это учитывает.
- PostgreSQL с 13 умеет сам. В MySQL и до 13 — `RANK() OVER (ORDER BY …) <= n`; там же `FOR UPDATE` вместе с ним — E15.

## 11. Порциями: UPDATE и DELETE с LIMIT

Удалить старое, не держа долгую транзакцию, — повторять, пока удаляется:

```sql
DELETE FROM logs WHERE created_at < '2026-01-01' ORDER BY created_at LIMIT 1000
```
```php
$q = (new Rows(limit: 1000))->from($logs)->where($logs->created_at->less($date))->orderBy($logs->created_at)->delete($logs);

while ($db->execute($q) > 0) {
}
```

- Запись MySQL, в стандарте такого нет. `ORDER BY` говорит, какие строки первые; без него — любые; без `LIMIT` он ничего не значит, и это ошибка.
- В MySQL — как есть. В PostgreSQL строки сначала находятся и блокируются: `WHERE (id) IN (WITH … SELECT id … LIMIT n FOR UPDATE …)`. Две таких порции одновременно берут разные строки, вторая ждёт первую. Нужно право `UPDATE`, и для `DELETE` тоже.
- У описанной таблицы строка находится по ключу, у неописанной — по её месту (`ctid`). По месту строку, которую в этот миг изменил другой, можно пропустить: порция выйдет меньше, следующая её возьмёт.

## 11а. Несколько таблиц сразу

Заказ оплачен, у клиента на один оплаченный больше:

```php
$rows = (new Rows())->from($orders)->from($users, $users->id->equals($orders->user_id))->where($orders->id->equals(5));

$db->execute($rows->update($orders, ['status' => 'paid'])->update($users, ['paid' => $users->paid->plus(1)]));
$db->execute($rows->delete($orders, $users));
```
```sql
UPDATE orders o JOIN users u ON u.id = o.user_id SET o.status = 'paid', u.paid = u.paid + 1 WHERE o.id = 5
```
```sql
DELETE o, u FROM orders o JOIN users u ON u.id = o.user_id WHERE o.id = 5
```

- У каждой таблицы меняются её строки из `$rows`, каждая один раз: клиент двух заказов получит `+ 1`, а не `+ 2`. По числу заказов — `->plus($own->count())`, где `$own` присоединены через `correlate()`.
- Все значения — какими были до изменения; порядок `update()` ничего не значит. Два заказа с разными значениями для одного клиента — ошибка базы, а не случайный из двух.
- Возвращается число изменённых строк всех таблиц вместе.
- PostgreSQL: `WITH "__c0" AS (UPDATE … RETURNING 1), "__c1" AS (…) SELECT` их числа. MySQL: строки и новые значения находит `UNION ALL` под `FOR UPDATE`, к нему присоединены таблицы. Своё `UPDATE a JOIN b SET a.n = b.n, b.n = a.n` в MySQL не годится: второе присваивание видит уже новое `a.n`.
- В MySQL у таблиц должен быть описан ключ. Удаляются сначала те, кто ссылается (`references()`, `foreignKey()`): MySQL проверяет ссылки построчно.
- Нет `LIMIT` и `RETURNING`: не сказано, какие строки одной таблицы идут с какими другой. Таблица дважды — ошибка. Изменить одну и удалить из другой — два запроса в транзакции. В теле функции — тоже по одной.

## 12. Ряд чисел или дат: GENERATE_SERIES

Заказы по дням, и дни без заказов тоже:

```sql
SELECT d.day, COUNT(o.id) n
FROM GENERATE_SERIES(DATE '2026-01-01', DATE '2026-01-31', INTERVAL '1' DAY) AS d (day)
LEFT JOIN orders o ON o.day = d.day
GROUP BY d.day
```
```php
$day = Series::dates($from, $to, new DateInterval('P1D'));
new SelectQuery(['day' => $day->value(), 'n' => $q->count($o->id)], $q->from($day)->from($o, $o->day->equals($day->value()), JoinType::Left)
    ->groupBy($day->value()));
```

- Числа: `GENERATE_SERIES(1, 10)`, `GENERATE_SERIES(10, 0, -2)`, `Series::numbers(10, 0, -2)`. Оба конца входят; если до второго не дойти или один из них NULL — строк нет.
- Без имени в скобках колонка зовётся как сам ряд: `SELECT g FROM GENERATE_SERIES(1, 3) g`.
- Концы могут быть из таблиц перед ним: `orders o JOIN GENERATE_SERIES(1, o.quantity) g` — свой ряд для каждой строки.
- Месяцы считаются от первой даты, и день, которого в месяце нет, — ошибка, как в `plus()`: ряд от 31 января по месяцу дойдёт только до него. PostgreSQL сам пошёл бы 31.01, 28.02, 28.03.
- В стандарте такого нет, запись — PostgreSQL. В MySQL ряд строится через `JSON_TABLE`, без предела рекурсии; длиннее, чем вмещает `max_allowed_packet` (по умолчанию 32 млн строк), — ошибка.

## 13. Случайная часть строк: TABLESAMPLE

Средний чек по десятой части заказов, а не по всем:

```php
$some = $orders->sample(10);                 // примерно 10 процентов
$rows = (new Rows())->from($some);
$rows->select(['average' => $rows->avg($some->total)]);
```
```sql
SELECT AVG(o.total) AS average FROM orders o TABLESAMPLE BERNOULLI (10)
```

- `$some` — своя таблица, как после `copy()`: колонки берут у неё, `$some->total`.
- «Примерно»: каждая строка попадает с вероятностью 10%. Ровно сто случайных — `orderBy(Sql::random())` и `limit: 100`, но так читается вся таблица и сортируется.
- `sample(10, seed: 5)`, `REPEATABLE (5)` — те же строки ещё раз, пока таблица не менялась. В другой базе — другие.
- `sample(10, pages: true)`, `SYSTEM (10)` — целыми страницами: быстрее, но строки, записанные рядом, попадают вместе.
- Процент и seed можно дать при запуске: `$orders->sample(Sql::param('p'))`, `BERNOULLI (:p)`.
- В одном запросе выборка вычисляется один раз; `reuse()` читает те же строки, `copy()` — другие.
- Меняют не выборку, а таблицу: `from($orders)->from($some, $some->id->equals($orders->id))->update($orders, […])`.
- MySQL: `(SELECT * FROM orders WHERE RAND() * 100 < 10 LIMIT 18446744073709551615)` — читается вся таблица, `pages` ничего не ускоряет, `FOR UPDATE` такой выборки — отказ (E15).

## Ещё не сделано

- Копия запроса, связанного с внешним через равенство, после развязки уже ни от чего не зависит и могла бы стоять в WITH; сейчас она пишется на месте (смысл тот же, текст длиннее).
