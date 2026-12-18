# Запросы: WITH, INTERSECT/EXCEPT, окна, upsert, блокировки, транзакции

Правило то же, что везде: одно API для PostgreSQL и MySQL 8.0; где диалект умеет иначе — повторяем тем, что у него есть, не меняя смысла; где нельзя — отказ с кодом (E15), а не тихая замена.

## 1. WITH

```php
$paid = Cte::of((new SelectQuery())->from($orders)->where($orders->status->equals('paid'))
    ->select(['user_id' => $orders->user_id, 'total' => $orders->total]));
$again = $paid->copy();                         // вторая встреча той же записи WITH
$q->from($users)
  ->from($paid, $paid->user_id->equals($users->id))
  ->from($again, $again->user_id->equals($users->id), JoinType::Left);
// WITH "w1" AS (SELECT …) SELECT … FROM "users" AS "t1" JOIN "w1" AS "t2" … LEFT JOIN "w1" AS "t3" …
```

- Колонки CTE — список `select()` его запроса, с их типами: `$paid->total`. Можно и `Cte::of($union)`.
- Один и тот же объект CTE дважды в запросе — E1, как с таблицей; вторая встреча — `copy()`.
- Тело — отдельный запрос: ссылка из него на запрос, который его читает, — E2. Значения изнутри тела доступны только через его колонки (как у представления).
- Имена `w1`, `w2`… в порядке первой встречи; своё — `Cte::of($q, 'name')`. Запись, которую читает другая, стоит в WITH раньше.

Рекурсивный:

```php
$tree = Cte::recursive(
    (new SelectQuery())->from($staff)->where($staff->boss_id->isNull())
        ->select(['id' => $staff->id, 'depth' => Sql::value(0)]),
    fn (Cte $tree) => (new SelectQuery())->from($s = new Table('staff'))
        ->from($tree, $s->boss_id->equals($tree->id))
        ->select(['depth' => $tree->depth->plus(1), 'id' => $s->id]),
    distinct: false,                              // UNION ALL; true — UNION, повтор строки отбрасывается (защита от циклов)
);
```

- Шаг выбирает те же колонки, что и якорь; порядок неважен — берутся по имени в порядке якоря. Разные наборы — ошибка при построении.
- Голое значение в частях (`Sql::value(0)`) приводится к своему типу (`CAST`): иначе PostgreSQL примет параметр за текст, и колонка получит не тот тип.
- В MySQL тип колонки рекурсивного CTE задаёт якорь: строка из шага длиннее строк якоря будет обрезана. Это поведение базы; при необходимости приведите значение в якоре.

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

В строковом синтаксисе: `SELECT … INTERSECT [ALL] SELECT …`, `… EXCEPT …`. Смешивать их с UNION в одном списке нельзя (в SQL INTERSECT связывает сильнее, мы не заставляем это помнить): вынесите одну часть в `FROM (…)`.

## 3. Оконные функции

Окно принадлежит запросу, над строками которого считается, — как агрегат (`$q->count()`):

```php
$ranked = (new SelectQuery())->from($orders)->select(['id' => $orders->id]);
$w = $ranked->window()->partitionBy($orders->user_id)->orderBy($orders->total, desc: true);

$top3 = (new SelectQuery())->from($ranked)
    ->where($w->rowNumber()->lessOrEquals(3))       // значение поднимается из $ranked, фильтр — снаружи
    ->select(['id' => $orders->id, 'prev' => $w->lag($orders->total, 1, 0)]);
```

- Функции: `rowNumber`, `rank`, `denseRank`, `percentRank`, `cumeDist`, `ntile(n)`, `lag/lead(значение, сдвиг, по умолчанию)`, `firstValue`, `lastValue`, `nthValue(значение, n)`, `count`, `sum`, `avg`, `min`, `max`. Тип результата — тип значения, для номеров — целое.
- Рамка: `rows(начало, конец)` / `range(…)` — смещения от текущей строки: отрицательное — раньше, 0 — она сама, положительное — позже, null — до края. `rows(-2, 0)` — две предыдущие и текущая; `rows(null, null)` — вся партиция.
- `lastValue` без рамки видит строки только до текущей (так в SQL): для последней строки партиции задайте `rows(null, null)`.
- Использованное в другом запросе, окно поднимается из своего как колонка (и через DISTINCT/GROUP BY по тем же правилам, что поле, E4).
- В WHERE, ON, GROUP BY и HAVING своего же запроса окна ещё не существует — E17. Отфильтровать по нему — в запросе, который читает этот, как в примере выше.

## 4. Upsert

```php
$insert = (new InsertQuery($users))->set(['email' => $email, 'visits' => 1]);
$insert->onConflictUpdate(
    ['email'],                                                    // ключ
    ['visits' => $users->visits->plus($insert->excluded($users->visits)), 'seen' => $users->visits],
    $users->visits->less(100),                                    // необязательное условие
);
$insert->onConflictDoNothing('email');                            // или без колонок — при любом ключе
```

- `$users->visits` — значение существующей строки, `excluded($users->visits)` — той, что не вставилась (того же типа).
- Все значения читаются из строки до изменения — в обеих базах. MySQL присваивает по очереди, и следующее значение видит уже изменённое; поэтому присваивания переставляются так, чтобы каждое прочитало старое (так же и в обычном UPDATE). Колонки, читающие друг друга (`a = b, b = a`), так не упорядочить — в MySQL это E15, в PostgreSQL работает.

| | PostgreSQL | MySQL |
|---|---|---|
| ключ | `ON CONFLICT (email)` | `ON DUPLICATE KEY UPDATE` срабатывает на **любом** уникальном ключе: колонки ключа принимаются, только если по схеме таблицы новая строка может нарушить лишь этот ключ (ключ с невставляемой identity-колонкой нарушить нельзя). Иначе, и без схемы, — E15 |
| новая строка | `EXCLUDED.col` | псевдоним строки `` `excluded` `` (с 8.0.19), раньше `VALUES(col)`; для INSERT … SELECT — производная таблица `` `excluded` `` |
| условие | `WHERE` | `CASE WHEN условие THEN значение ELSE колонка END` для каждой колонки |
| ничего не делать | `DO NOTHING` | обновление колонки самой собой — ничего не меняет и срабатывает только на дубликате ключа (`INSERT IGNORE` подавил бы и другие ошибки) |

Число затронутых строк базы считают по-разному: MySQL возвращает 2 за обновлённую строку, PostgreSQL — 1.

## 5. Блокировки

```php
$jobs = (new SelectQuery(limit: 10))->from($queue)->where($queue->state->equals('new'))
    ->lock(LockMode::Update, LockWait::SkipLocked, $queue);   // FOR UPDATE OF "t1" SKIP LOCKED
```

- Режимы: `Update`, `Share`; только PostgreSQL: `NoKeyUpdate`, `KeyShare` (в MySQL — E15).
- Ожидание: `Wait`, `NoWait`, `SkipLocked`.
- `OF` — источники из собственного `from()` этого запроса (иначе E2); без них блокируются строки всех.
- Что база не разрешает (FOR UPDATE с GROUP BY, на стороне LEFT JOIN, допускающей NULL), проверяет база.

## 6. Транзакции

```php
$db->transaction(function (Connection $db) {
    $db->execute($debit);
    $db->transaction(fn (Connection $db) => $db->execute($log));   // вложенная — точка сохранения
}, IsolationLevel::Serializable, attempts: 3);
```

- Возврат — commit, исключение — rollback и исключение дальше.
- Вложенная транзакция — SAVEPOINT: её ошибка откатывает только её изменения.
- `attempts`: при сбое сериализации или взаимной блокировке (SQLSTATE 40001, 40P01) вся транзакция выполняется заново, до указанного числа раз. Только для внешней: точку сохранения повторить отдельно нельзя, внешняя транзакция уже прервана.
- Уровень изоляции и `readOnly` — только для внешней (PostgreSQL ставит их первой командой внутри, MySQL — перед началом).
- `begin()`, `commit()`, `rollBack()` — то же вручную.

## Ещё не сделано

В строковом синтаксисе пока нет WITH, OVER, ON CONFLICT и FOR UPDATE — только объектами.
