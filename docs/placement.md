# Размещение выражений (placement)

Этот файл — внешняя память проекта. Алгоритм размещения сначала меняется здесь, потом в коде и тестах. Каждый случай из раздела 5 должен стать тестом «дерево объектов → ожидаемый SQL».

## 0. Принцип

1. Где поведение однозначно — делаем за пользователя: альясы, проброс значений между уровнями, LATERAL, порядок источников, HAVING, декорреляция.
2. Где есть неоднозначность — **не угадываем**, бросаем исключение с текстом: что именно неоднозначно и как это явно указать.

## 1. Термины

- **Источник** — `Table`, `Values`, `Union`, `Rows`. У всех один интерфейс (`QueryTypeInterface`).
- **Дерево** — источники, связанные через `from()`. Корень — запрос, который компилируем.
- **Тип подключения** — третий аргумент `from()`: `Inner` (по умолчанию), `Left`, `Right`, `Full`, `Correlate`.
  - `Inner/Left/Right/Full` — JOIN, размножает строки родителя. `Inner` без условия = `FROM a, b`, с условием = `FROM a, b WHERE cond`.
  - `Correlate` — подзапрос считается на каждую строку родителя и **не размножает** её. Снаружи из него берутся агрегаты (всегда) или поля (только при `limit: 1`).
- **Выражение** — поле источника или функция от выражений (`plus`, `equals`, `count`…).
- **Дом выражения** — самый глубокий запрос дерева, в котором видны все источники выражения.
- **Место использования** — запрос, в чьём `списке / where / having / orderBy / groupBy / on` стоит выражение.
- **Контекст агрегата** — запрос, у которого вызван агрегат: `$x->count()` считается по строкам `$x`.

## 2. Решения (2026-12-18)

| # | Решение | Отвергнуто |
|---|---|---|
| Р1 | Уровень агрегата задаёт запрос, у которого он вызван (`$ordersQ->count()`), как в Preparer | Угадывать уровень по таблице |
| Р2 | Ссылка на соседнюю ветку → автоматически LATERAL + порядок источников по зависимостям; цикл → ошибка | Ручная пометка `JoinTypeEnum::Correlate` (убрать) |
| Р3 | Один объект источника в двух местах дерева → ошибка; для self-join — `$t->copy()`. В строке `{$t} a JOIN {$t} b` места различают имена, и копию делает разбор; `{$t}.id`, когда непонятно, какое из двух, — ошибка (2026-12-25) | Автоклонирование в объектах: `$t->id` было бы неизвестно чьё |
| Р4 | Проброс значения через DISTINCT / GROUP BY разрешён, только если значение сгруппировано или агрегировано; иначе ошибка | Молча добавлять колонку |
| Р5 | Юнион: обращение ко всему юниону — в ветках без колонки `NULL` с типом; к части — колонка-ключ ветки (добавляется только при таком обращении) и `CASE WHEN k = n THEN x END` снаружи; колонки нет ни в одной ветке → ошибка | Отдельная колонка на каждую часть |
| Р6 | Автодобавление колонок в юнион — только для `UNION ALL`; у `UNION` (distinct) колонки задаются явно | Добавлять и в distinct-юнион |
| Р7 | Тип подключения по умолчанию — `Inner`: ведёт себя ровно как `FROM` в SQL. Остальные — явно. Enum: `Inner, Left, Right, Full, Correlate` | `Outer` (двусмысленно: не LEFT и не FROM); LEFT по умолчанию (удобнее, но расходится с SQL) |
| Р8 | Альясы детерминированные: одно и то же дерево → один и тот же SQL | Случайные/хэши |
| Р9 | «Без размножения» задаётся явно типом `Correlate` (как `join = correlate` в SQLPreprocessor 2019). LATERAL — отдельная вещь: механизм видимости соседей, ставится компилятором сам | Неподключённые подзапросы вне `from()`; убрать `Correlate` |
| Р10 | Поле `Correlate`-источника без `limit: 1` → скалярный подзапрос `(SELECT поле … WHERE связь)`; если строк больше одной, ошибку даёт база («more than one row»), библиотека не угадывает. С `limit: 1` — LATERAL, «первая по сортировке». `Correlate` можно ставить прямо на таблицу (C19, C20). Решено 2026-12-18 | Ошибка E10 при сборке (заставляла писать `limit: 1` и прятала ошибки в данных); брать первую строку |
| Р11 | Код — в Preparer, ветка master. Коллекции — `eugeneerg/collections` ^1.4 (неизменяемые, объекты как ключи вместо `spl_object_hash`, `Hashable` вместо ручных `equals()`); PHP ≥ 8.2 | Новый репозиторий; долгоживущая ветка `v2` |

## 3. Правила

**П1. Где вычислять.** Каждое выражение вычисляется в своём доме. Составное выражение, части которого живут в разных ветках, разбивается: каждая часть — в своём доме, соединение — там, где они встречаются.

**П2. Дом ниже места использования.** Значение добавляется в SELECT каждого промежуточного подзапроса на пути наверх под автоальясом, снаружи используется альяс. Если на пути есть DISTINCT/GROUP BY — см. Р4.

**П3. Дом выше места использования (корреляция).** Прямая ссылка на внешний источник.
- Подзапрос в FROM ссылается на соседа по FROM родителя → это LATERAL (П4).
- Если все внешние ссылки подзапроса — равенства в условиях (`inner.col = outer.col`) и в подзапросе нет LIMIT/OFFSET/DISTINCT/оконных функций, компилятор **декоррелирует**: поднимает `inner.col` наверх и переносит равенство в `ON` джойна. Иначе — LATERAL.

**П4. Соседняя ветка.** Значение поднимается до общего предка; ветка, которая его использует, становится LATERAL и ставится после ветки-источника. Порядок источников во FROM — топологическая сортировка по зависимостям, при равенстве — порядок `from()` пользователя. Цикл → ошибка.

**П5. Агрегат своего запроса** (`$q->count()` внутри `$q`). Обычный SQL-агрегат в `$q`.
- В `where()` → автоматически в HAVING (другого смысла нет).
- Несгруппированное поле рядом с агрегатом → ошибка (не угадываем, по чему группировать).

**П6. Агрегат дочернего запроса** (`$x->count()`, используется выше `$x`). Считается внутри `$x` на каждую строку внешнего контекста `$x`:
- внешние ссылки `$x` — равенства → `GROUP BY` по внутренним ключам связи, JOIN по ним;
- иначе → LATERAL или скалярный подзапрос.

Значение на пустом наборе — как в SQL: `count` → 0 (добавляется `COALESCE(…, 0)`), остальные агрегаты (`sum`, `avg`, `min`, `max`) → NULL. `sum` всегда numeric (в PostgreSQL `sum(bigint)` — numeric), `avg` — numeric, `min/max` — тип значения.

Агрегат подзапроса, лежащего глубже прямого потомка, даёт одно значение на строку **его** родителя и поднимается от родителя наверх как обычное поле (C18). Агрегат от агрегата — обычная вложенность: `$ordersQ->sum($itemsQ->count())` (C17).

**П7. Агрегат внутри поддерева собственного контекста** (`$q->count()` используется в подзапросе `$q`) → ошибка: значение зависит само от себя.

**П8. Массив (`Values`).** PG и MySQL ≥ 8.0.19 → `VALUES` / `VALUES ROW(...)`; ниже → `SELECT … UNION ALL SELECT …`. Типы колонок известны из `getString/getNumeric…`, NULL пишется с типом.

**П9. Вычисление над значением подзапроса** (`x.total * 2`, регулярное выражение от `x.name`) остаётся там, где написано: поднимаются колонки, агрегаты и окна. Дорогое значение (регулярные выражения) считается один раз внутри, когда это заведомо не больше работы.

Сколько будет строк, знает только база. Но про каждый шаг известно, может ли он их потерять:

| Шаг | Строк становится | Может потерять |
|---|---|---|
| `WHERE`, `HAVING`, `LIMIT` | от 0 до 1 раза | да |
| `JOIN` | от 0 до ∞ | да |
| `LEFT JOIN` (левая сторона), `CORRELATE` | от 1 до ∞; ровно 1 | нет |

Переносим, только если между подзапросом и результатом ни один шаг не теряет строк: тогда снаружи значение посчиталось бы для каждой строки подзапроса хотя бы раз. Кроме того: значение читается дважды или его размножает `LEFT JOIN`; подзапрос база считает отдельно (`GROUP BY`, или `LIMIT` без `ORDER BY`) — остальные она раскрывает сама; чтения внутри `CASE` и `COALESCE` не в счёт, они бывают не для каждой строки.

100 000 строк, мс, было → стало:

| | PostgreSQL | MySQL |
|---|---|---|
| по `GROUP BY`, читается дважды | 6006 → 3566 | 2378 → 1133 |
| по `GROUP BY`, один раз, `LEFT JOIN` ×5 | 3037 → 823 | 569 → 233 |
| `LIMIT` без порядка, дважды | 4072 → 1834 | 648 → 345 |

Где правило не пускает, перенос и правда вредит (200 000 строк): `ORDER BY` без индекса `LIMIT 5` в PostgreSQL — 0,02 с снаружи и 2,5 с внутри, условие снаружи, оставляющее 100 строк, — 0,02 и 3,9 с.

## 4. Ошибки

| Код | Когда | Текст подсказки |
|---|---|---|
| E1 | Объект источника встречается в дереве дважды | Используйте `$t->copy()` для второго вхождения |
| E2 | Выражение ссылается на источник, которого нет в дереве | Добавьте источник через `from()` |
| E3 | Цикл зависимостей между ветками | Указать какие ветки ссылаются друг на друга |
| E4 | Проброс несгруппированного значения через DISTINCT/GROUP BY | Сгруппируйте или агрегируйте значение |
| E5 | Несгруппированное поле рядом с агрегатом своего запроса | Добавьте в `groupBy()` или агрегируйте |
| E6 | Агрегат используется внутри поддерева своего контекста или внутри агрегата того же запроса, `MAX(COUNT(*))` | Группы — один запрос, счёт по ним — другой: `$q->max($g->count())` |
| E7 | Нужен LATERAL, а диалект его не умеет (MySQL < 8.0.14) или тип подключения RIGHT/FULL (LATERAL в PG бывает только INNER/LEFT) | Переписать запрос / сменить версию (см. В3) |
| E8 | Колонки нет ни в одной ветке юниона | — |
| E9 | Автодобавление колонки в `UNION` (distinct) | Задайте колонки юниона явно или используйте UNION ALL |
| E10 | Снята (Р10): уникальность проверяет база | — |
| E11 | Тип подключения, которого здесь нет: не Inner/Correlate в UPDATE/DELETE | — |
| E12 | Значение берётся из подзапроса, использованного только в `exists()` | Поставьте его в `from()` |
| E13 | RETURNING в MySQL одним запросом, или где строк потом не найти | выполнять через `Connection` (docs/returning.md) |
| E14 | Тип значения неизвестен там, где он нужен (колонка таблицы без схемы) | `$t->column('x', Column::…)`, `getString()`… или схема таблицы |
| E15 | Возможность, которой у диалекта нет и которую нельзя повторить без смены смысла (DDL: docs/ddl.md) | — |
| E16 | Параметр в DDL: база не принимает их в определениях | Литерал вместо параметра |
| E19 | MERGE в MySQL одним запросом | выполнять через `Connection` (docs/merge.md) |
| E18 | Источник запроса, у которого в досягаемости несколько копий, а самого запроса нет (docs/queries.md, §1) | `$copy->of($source)` |
| E17 | Оконная функция в WHERE, ON, GROUP BY или HAVING своего же запроса (docs/queries.md, §3) | Фильтровать в запросе, который читает этот |

## 5. Случаи

Точный формат SQL — в тестах (`tests/Placement`), он и есть спецификация. `tests/Integration` выполняет те же случаи на настоящем PostgreSQL и сверяет строки результата (нужна переменная `PREPARER_PG_DSN`).

Формат:
- источники — `"t1"`, `"t2"`… в порядке обхода `from()` в глубину;
- поднятые значения — `"c1"`, `"c2"`… в каждом подзапросе, в порядке первой потребности: select, from/on, where, group by, having, order by; если значение уже выбрано под пользовательским альясом, используется он;
- идентификаторы всегда в кавычках; значения пользователя — параметры `$1, $2…`, никогда не вставляются в текст;
- условие `on` первого источника запроса становится WHERE.

Соглашения в примерах ниже:
- `$users->id` — сокращение для типизированного доступа (`$users->getInteger('id')`, `getNumeric`, `getString`, `getBoolean`).
- `new SelectQuery([...], $rows)` — готовый запрос; `Rows` — строки без списка (docs/queries.md).
- Альясы в SQL читаемые; реальная схема — детерминированная (`t1, t2…` для источников по обходу дерева, `c1, c2…` для поднятых значений).
- SQL — для PostgreSQL.

### C1. Поле дочернего подзапроса в родителе (П2)

```php
$orders = new Table('orders');
$paid = (new Rows())->from($orders)->where($orders->status->equals('paid'));
$q = new SelectQuery(['id' => $orders->id], (new Rows())->from($paid));
```
```sql
SELECT p.c1 AS id
FROM (SELECT o.id AS c1 FROM orders o WHERE o.status = 'paid') p
```

### C2. Проброс через два уровня (П2)

```php
$inner = (new Rows())->from($orders);
$mid   = (new Rows())->from($inner);
$q     = new SelectQuery(['id' => $orders->id], (new Rows())->from($mid));
```
```sql
SELECT m.c1 AS id
FROM (SELECT i.c1 FROM (SELECT o.id AS c1 FROM orders o) i) m
```

### C3. Корреляция равенством → декорреляция (П3)

```php
$users  = new Table('users');
$orders = new Table('orders');
$ordersQ = (new Rows())->from($orders, $orders->user_id->equals($users->id));
$q = new SelectQuery(['name' => $users->name, 'total' => $orders->total], (new Rows())->from($users)->from($ordersQ));
```
```sql
SELECT u.name, o.c2 AS total
FROM users u
JOIN (SELECT o.user_id AS c1, o.total AS c2 FROM orders o) o ON o.c1 = u.id
```

### C4. Корреляция с LIMIT → LATERAL (П3)

```php
$last = (new Rows(limit: 1))
    ->from($orders, $orders->user_id->equals($users->id))
    ->orderBy($orders->created_at, desc: true);
$q = new SelectQuery(['name' => $users->name, 'last' => $orders->id], (new Rows())->from($users)->from($last));
```
```sql
SELECT u.name, o.c1 AS last
FROM users u
JOIN LATERAL (
    SELECT o.id AS c1 FROM orders o
    WHERE o.user_id = u.id
    ORDER BY o.created_at DESC LIMIT 1
) o ON true
```
Декорреляция здесь недопустима: LIMIT применился бы ко всей таблице, а не к каждому пользователю.

### C5. Ссылка на соседнюю ветку (П4)

```php
$oi = new Table('order_items');
$items = (new Rows())->from($oi, $oi->order_id->equals($orders->id)); // $orders живёт в $last
$q = new SelectQuery(['name' => $users->name, 'product' => $oi->product_id], (new Rows())->from($users)->from($items)->from($last));
```
```sql
SELECT u.name, i.c1 AS product
FROM users u
JOIN LATERAL (
    SELECT o.id AS c1 FROM orders o
    WHERE o.user_id = u.id ORDER BY o.created_at DESC LIMIT 1
) o ON true
JOIN (SELECT i.order_id AS c2, i.product_id AS c1 FROM order_items i) i ON i.c2 = o.c1
```
`$items` поставлен после `$last` по зависимости. Ссылка — равенство, поэтому `$items` декоррелирован в обычный JOIN.

### C6. Цикл → E3

`$a` ссылается на поле из `$b`, `$b` — на поле из `$a`, оба в одном `from` → ошибка E3.

### C7. Агрегат своего запроса + HAVING (П5)

```php
$q = (new Rows())->from($orders)->groupBy($orders->user_id);
new SelectQuery(['user' => $orders->user_id, 'cnt' => $q->count()], $q->where($q->count()->greater(5)));
```
```sql
SELECT o.user_id AS user, COUNT(*) AS cnt
FROM orders o
GROUP BY o.user_id
HAVING COUNT(*) > 5
```
Без `groupBy` и с `$orders->user_id` в select → E5.

### C8. Агрегаты двух дочерних запросов без размножения (П6, `Correlate`)

```php
$payments  = new Table('payments');
$ordersQ   = (new Rows())->from($orders,   $orders->user_id->equals($users->id));
$paymentsQ = (new Rows())->from($payments, $payments->user_id->equals($users->id));
$q = new SelectQuery([
        'name'     => $users->name,
        'orders'   => $ordersQ->count(),
        'payments' => $paymentsQ->count(),
    ], (new Rows())->from($users)
    ->from($ordersQ,   joinType: JoinTypeEnum::Correlate)
    ->from($paymentsQ, joinType: JoinTypeEnum::Correlate));
```
```sql
SELECT u.name, COALESCE(o.c2, 0) AS orders, COALESCE(p.c2, 0) AS payments
FROM users u
LEFT JOIN (SELECT o.user_id AS c1, COUNT(*) AS c2 FROM orders o   GROUP BY o.user_id) o ON o.c1 = u.id
LEFT JOIN (SELECT p.user_id AS c1, COUNT(*) AS c2 FROM payments p GROUP BY p.user_id) p ON p.c1 = u.id
```
3 заказа и 2 платежа → 3 и 2, а не 6 и 6. LEFT JOIN и COALESCE добавлены компилятором: `Correlate` не фильтрует и не размножает родителя.

Связь можно написать и в самом подключении: `->from($ordersQ, $orders->user_id->equals($users->id), JoinType::Correlate)` — это
то же условие внутри `$ordersQ`. Исключение — подзапрос с `limit` / `offset`: там связь ставится в его `where()`, иначе неясно, до
отбора строк она или после (E4); при `limit: 1` она проверяет ту единственную строку, что нашлась.

У подзапроса с `limit`, `offset` или `distinct` агрегат считается по отобранным строкам: «сумма последних трёх заказов» — это
`new Rows(limit: 3)` с сортировкой и `$ordersQ->sum(…)`. При обычном JOIN такой агрегат — E4.

Поле вместо агрегата (`'total' => $orders->total`) при таком подключении → скалярный подзапрос, при нескольких заказах база вернёт ошибку (Р10); с `new Rows(limit: 1)` — первая по сортировке, это C4.

### C9. Агрегат подзапроса, подключённого обычным JOIN (П6)

```php
$q = new SelectQuery(['name' => $users->name, 'total' => $orders->total, 'cnt' => $ordersQ->count()], (new Rows())->from($users)->from($ordersQ));
```
```sql
SELECT u.name, o.c2 AS total, a.c2 AS cnt
FROM users u
JOIN (SELECT o.user_id AS c1, o.total AS c2 FROM orders o) o ON o.c1 = u.id
JOIN (SELECT o.user_id AS c1, COUNT(*) AS c2 FROM orders o GROUP BY o.user_id) a ON a.c1 = u.id
```
Строка на каждый заказ, `cnt` — число заказов пользователя (3 в каждой из трёх строк).

### C10. Агрегат внутри своего же поддерева → E6

`$q->count()` в условии подзапроса, подключённого к `$q` → ошибка. Так же `$q->max($q->count())`: базы такого не умеют. Наибольшее из чисел заказов — два запроса:

```php
$g = (new Rows())->from($orders)->groupBy($orders->user_id);
$q = (new Rows())->from($g);
$q->select(['top' => $q->max($g->count())]);   // SELECT MAX(…) FROM (SELECT COUNT(*) … GROUP BY user_id)
```

### C11. Проброс через DISTINCT (Р4)

```php
$d = (new Rows(distinct: true))->from($orders);
$q = new SelectQuery(['total' => $orders->total], (new Rows())->from($d));   // → E4
```
Какие строки одинаковы, решал бы список, а у источника его нет. Разные значения — это `groupBy($orders->user_id)`. В представлении, прочитанном из базы, список внутри есть: то, что уже в DISTINCT, пробросить можно.

### C12. Массив как источник (П8)

```php
$v = new Values(['id' => 1, 'is_new' => false], ['id' => 2, 'is_new' => true]);
$q = new SelectQuery(['id' => $v->id], (new Rows())->from($v)->where($v->is_new));
```
```sql
SELECT v.id FROM (VALUES (1, false), (2, true)) v(id, is_new) WHERE v.is_new
```

Ключи у строк одни и те же, порядок любой. Чего в строке нет, библиотека не угадывает: ошибка назовёт ключ. Общее значение дописывает PHP: `new Values(...array_map(fn (array $r) => $r + ['is_new' => false], $rows))`.

### C13. Юнион целиком, колонки нет в части веток (Р5)

```php
$u = new Union(false, $clientsR, $partnersR);   // distinct: false = UNION ALL; email есть только у clients
$q = new SelectQuery(['name' => $u->name, 'email' => $u->email], (new Rows())->from($u));
```
```sql
SELECT u.c1 AS name, u.c2 AS email
FROM (
    SELECT c.name AS c1, c.email AS c2 FROM clients c
    UNION ALL
    SELECT p.name, CAST(NULL AS text) FROM partners p
) u
```

### C14. Обращение к части юниона (Р5)

```php
$q = new SelectQuery(['name' => $u->name, 'partner_inn' => $u->part(2)->inn], (new Rows())->from($u));
```
```sql
SELECT u.c1 AS name, CASE WHEN u.k = 2 THEN u.c2 END AS partner_inn
FROM (
    SELECT 1 AS k, c.name AS c1, CAST(NULL AS text) AS c2 FROM clients c
    UNION ALL
    SELECT 2, p.name, p.inn FROM partners p
) u
```
`CASE` нужен, если `inn` есть и у `clients`: снаружи берётся только значение части 2.
`new Union(true, …)` (distinct) с таким обращением → E9.

### C16–C18. Остальные агрегаты и вложенность

- C16: `$ordersQ->sum(...)`, `$ordersQ->max(...)` у `Correlate`-подзапроса — без COALESCE, у пользователя без заказов NULL.
- C17: `$ordersQ->sum($itemsQ->count())` — сумма по заказам числа позиций каждого заказа; внутренний подзапрос группируется по своему ключу, внешний — по своему.
- C18: `$itemsQ->count()` в корне, где `$itemsQ` лежит внутри `$ordersQ` — число позиций на каждую строку-заказ, поднятое через `$ordersQ`.

Точный SQL — в `tests/Placement/CasesTest.php`.

### C15. Self-join (Р3)

```php
$emp = new Table('employees');
$boss = $emp->copy();
$q = new SelectQuery(['name' => $emp->name, 'boss' => $boss->name], (new Rows())->from($emp)->from($boss, $boss->id->equals($emp->boss_id)));
```
```sql
SELECT e.name, b.name AS boss
FROM employees e
JOIN employees b ON b.id = e.boss_id
```
`->from($emp)` дважды вместо `copy()` → E1.

## 5a. Диалекты

Компиляция — два шага:

1. **`Compiler\Placement\Unwind` — один для всех баз.** Разматывает то, чего не знает ни одна база: доступ к вложенным подзапросам, `Correlate`, копии для агрегатов, имена, порядок источников, LATERAL. Диалекта у него нет, спросить «что ты умеешь» он не может. Что умеет хотя бы одна база (`DISTINCT ON`, `CUBE`, `INTERSECT`), он передаёт как есть. Части шага, каждая — свой класс, находят друг друга через `Unwinding`:

| часть | за что отвечает |
|---|---|
| `Tree` | дерево запросов: какой узел — этот объект отсюда |
| `Placing` | значение там, где оно написано: чьё оно и как туда попадает |
| `Lifting` | значения, которые запрос отдаёт наружу колонками |
| `Computing` | на каком уровне считать дорогое значение |
| `Attaching` | порядок в `FROM`; просто, по ключам или LATERAL |
| `Copies` | запрос, прочитанный ещё раз: сгруппированный ради агрегата |
| `Sharing`, `Entries` | что считать один раз, в `WITH` |
| `Queries`, `Changes` | сборка SELECT; INSERT, UPDATE, DELETE |

2. **`Compiler\Database` — база, один метод: `write(объект): CompiledQuery`** (текст и параметры). Объект — размотанный запрос, создание таблиц или права; разматывать в последних двух нечего. Внутри база отдаёт его своему писателю, снаружи об этом не знают:

| | общее, словами стандарта | своё |
|---|---|---|
| запросы | `Writing\Writer` | `PostgresWriter`, `MySqlWriter` |
| DDL | `Ddl\StandardDdl` раздаёт операторы: `TablesDdl`, `AlterDdl`, `ColumnsDdl`, `ConstraintsDdl`, `IndexesDdl`, `FunctionsDdl`, `TriggersDdl`, `ViewsDdl`, `SchemasDdl` | свои у большинства из них, `PostgresColumnsDdl`, `MySqlColumnsDdl`…; кто из чего собран — `PostgresDdl`, `MySqlDdl` |
| права | `Access\StandardAccess` | `PostgresAccess`, `MySqlAccess` |
| порядок запросов | `Planning\StandardPlanner` | `PostgresPlanner`, `MySqlPlanner` |

Где одного запроса мало, база отдаёт **план** (docs/plan.md): запросы один за другим, следующий — по ответу на предыдущий. В MySQL так сделаны `RETURNING`, `MERGE` и изменения в `WITH`, замена функции; в PostgreSQL — уборка за `CREATE INDEX CONCURRENTLY`, `BrokenIndex`. План сам ничего не отправляет и транзакций не открывает, только говорит, что ему нужно. Внутри это генератор PHP: `$answer = yield $query`. Чтение схемы, `SchemaSteps`, — такие же шаги.

Отправляет не библиотека: ни одного драйвера она не знает. На PDO это делает пакет eugeneerg/preparer-pdo, его `Connection` и есть `$db` в документах.

О вложенном доступе база не знает. Слова её — `protected`: «умеешь ли ты» никто не спрашивает. Чего нет, она заменяет запросом, который поймёт (`FullJoin`, `SpreadGrouping` — `FULL JOIN` и `CUBE` для MySQL), или отказывает (E15). Версия — проверка внутри писателя, а не ещё один класс. Общее для писателей одной базы — имя, версия, кавычки, литерал — в `Dialect\Spelling`. Обратный путь, ответы базы о её схеме, — отдельный интерфейс `Dialect\SchemaReading`.

Между ними — обычный запрос, `Compiler\Plain`. Его значения (`Plain\Value`) — не выражения пользователя (`Expression`), поэтому неразмотанное во второй шаг не попадёт: не позволят типы. Правила:

- колонка в `Plain` — всегда колонка соседа по `FROM` или запроса снаружи, никогда сквозь уровень;
- замена — «запрос → запрос», отдельным классом, а не условием внутри `Unwind` или писателя;
- незнакомое в писателе — ошибка, а не догадка.

В коде компилятора `f(...)` не ставится внутрь аргументов, где дальше может быть исключение: PHP 8.3.6 при этом портит память и падает. Вместо него — `fn ($v) => $this->f($v)`.

| | PostgreSQL | MySQL 8.0 |
|---|---|---|
| Идентификаторы, параметры | `"x"`, `$1…` | `` `x` ``, `?` |
| LATERAL | есть | с 8.0.14, ниже — E7 |
| Values | `VALUES (…)` | `VALUES ROW(…)` с 8.0.19, ниже — `SELECT … UNION ALL SELECT …` |
| FULL JOIN | есть | `LEFT JOIN … UNION ALL` строки второй стороны без пары (`NOT EXISTS`); обе стороны читаются дважды, поэтому строки, которые могли бы отличаться (`random()`, `limit` без полного порядка), и `FOR UPDATE` — E15 |
| OFFSET без LIMIT | есть | `LIMIT 18446744073709551615 OFFSET n` |
| Деление | `CAST(a AS numeric) / b` | `a / b` |

Одни и те же случаи выполняются на живых базах: `tests/Integration` (переменные `PREPARER_PG_DSN`, `PREPARER_MYSQL_DSN`, по желанию `PREPARER_MYSQL_VERSION`).

### Соединение, из которого ничего не читают

`LEFT JOIN` описанной таблицы по целому ключу (`primaryKey()`, `unique()`), из которой запрос ничего не берёт, строк не добавляет и не убирает. В MySQL он не пишется: иначе база заглянула бы в эту таблицу на каждую строку. PostgreSQL выбрасывает его сам. С `FOR UPDATE` он остаётся: строки той таблицы тоже блокируются.

## 6. Открытые вопросы

Закрыты 2026-12-18: подзапросы без размножения → Р9; тип по умолчанию → Р7.

**В3. MySQL без LATERAL (< 8.0.14).** Сейчас — ошибка E7. Переписывание в скалярные подзапросы — позже, если понадобится.

**В4.** Закрыт: `$q->exists()` → `EXISTS (…)` (S1); значение из такого подзапроса — E12.

**В5.** Закрыт: Р10.

## 7. Выражение в GROUP BY и то, что из него сделано

`groupBy($k = $o->n->plus(1))`, а в списке, HAVING или сортировке `$k->times(2)`. База узнаёт ключ по тексту: MySQL — только когда он стоит отдельно, PostgreSQL — не узнаёт, если в нём константа (каждая — свой параметр). Тогда ключ считается внутри:

```sql
SELECT t2.g1 * 2 FROM (SELECT t1.n + 1 AS g1 FROM o AS t1) AS t2 GROUP BY t2.g1
```

- Только когда иначе откажет база: ключ-колонка и ключ, стоящий сам по себе, пишутся как есть.
- MySQL вливает такой подзапрос обратно и теряет его колонку в HAVING, поэтому, когда HAVING читает ключ, внутри `LIMIT 9223372036854775807`: с ним не вливает.

## 8. INSERT / UPDATE / DELETE

- `(new Rows())->insert($table, [...])` → `INSERT … VALUES (…)`; `$rows->insert($table, [...])` → `INSERT … SELECT … FROM $source` по тем же правилам размещения (D1, D2).
- UPDATE / DELETE: цель — первый источник запроса, каждая её строка меняется не больше одного раза.
  - Inner-источник, значения которого пишутся в колонки или берутся из изменённых строк (`select()`), → скалярный подзапрос на строку `(SELECT … WHERE связь)` плюс `EXISTS` по нему же: строки без пары не трогаются, как при JOIN. Если кандидатов больше одного — ошибку даёт база («more than one row»), библиотека не угадывает (D4, D7).
  - Inner-источник только в условиях → один `EXISTS (…)` со всеми такими источниками и условиями (D5).
  - `Correlate` → скалярный подзапрос; агрегат — как обычно, `count` = 0 на пустом (D3, D6).
  - Left: значение — скалярный подзапрос, NULL без пары; только в условиях — в том же `EXISTS`, присоединён к строке `VALUES`, а `LEFT JOIN u … WHERE u.id IS NULL` («пары нет») — `NOT EXISTS`. Видно, что пары нет, если колонка сравнивается в ON или описана без NULL.
  - Right/Full → E11.
- Строки изменения: `$change->select([...])` — `RETURNING`, `from($change)` — `WITH w AS (… RETURNING …)`: возвращается то, что из них взяли, как из подзапроса. В PostgreSQL родное; в MySQL его выполняет `Connection` несколькими запросами (docs/returning.md).
- MySQL: `DELETE a FROM t AS a`; подзапрос по той же таблице, что меняется, MySQL не принимает (ошибка 1093), а по стандарту он видит её такой, какой она была до запроса. Поэтому:
  - ключ таблицы описан — строки и новые значения находятся сначала: `UPDATE t AS a INNER JOIN (SELECT a.id, … FROM t AS a WHERE … LIMIT всё) AS __rows ON … SET …`. Так же меняются местами две колонки (`SET a = b, b = a`): сам MySQL присваивает их по очереди;
  - ключ неизвестен — подзапросы читают копию нужных колонок (`WITH __before AS (SELECT … FROM t …)`), сделанную до первого изменения. Связанный подзапрос по копии идёт без индекса: на большой таблице опишите ключ.

## 9. Функции

Каждая функция — класс со своими аргументами и типом результата (`Expression\Function\*`); диалект только пишет её.

| Объекты | Строкой | PostgreSQL | MySQL |
|---|---|---|---|
| `->in(1, 2)`, `->in(…)->not()` | `x [NOT] IN (1, 2)` | `IN (…)` | `IN (…)` |
| `->in(...$ids)` пустого списка | `{$t->id->in(...$ids)}` | `FALSE`, а `->not()` — истина, и для NULL | `FALSE` |
| `->like('a%')` | `x [NOT] LIKE 'a%'` | `LIKE` (с учётом регистра) | `LIKE` (по collation) |
| `->between(a, b)` | `x [NOT] BETWEEN a AND b` | `BETWEEN` | `BETWEEN` |
| `Sql::case()->when(c, v)->else(e)` | `CASE WHEN … THEN … ELSE … END`, `CASE x WHEN v THEN …` | `CASE` | `CASE` |
| `->coalesce(…)` | `COALESCE(…)` | `COALESCE` | `COALESCE` |
| `->lower()`, `->upper()` | `LOWER()`, `UPPER()` | | |
| `->length()` — символы | `CHAR_LENGTH()` | `LENGTH` | `CHAR_LENGTH` (`LENGTH` в MySQL — байты) |
| `->concat(…)` — NULL, если любая часть NULL | `a \|\| b`; `CONCAT(a, b)` — то же самое (в стандарте есть только `\|\|`). Не текст становится текстом, как в `CAST(x AS text)` | `\|\|` | `CONCAT()` (в PG `CONCAT` пропускал бы NULL — другой смысл) |
| `Sql::now()` | `CURRENT_TIMESTAMP` | `NOW()` | `NOW()` |
| `->year()`…`->second()`, `->extract(DatePart)`: ещё `Quarter`, `Week`, `IsoYear`, `DayOfYear`, `Epoch`, `Microsecond` (docs/functions.md) — целое | `EXTRACT(YEAR FROM x)` | `CAST(FLOOR(EXTRACT(…)) AS integer)` | `EXTRACT(…)` |

Тип «дата-время»: `$t->getDateTime('at')`, PHP-даты (`DateTimeInterface`) уходят параметром `'Y-m-d H:i:s'`.

## 10. Идеи на потом (не в первой версии)

Черновик строкового синтаксиса — [docs/syntax.md](syntax.md).

**И1. Свой строковый синтаксис запросов.** Запрос можно описать строкой, которая разбирается в то же дерево объектов (те же правила размещения, та же типизация). Зачатки — в SQLPreprocessor (2019: блоки `from … endfrom`, `select`, `groupBy`, `if/switch` через `Structure`). Парсер — на `eugeneerg/peg-parser`. Начинать после того, как объектный API и компилятор PG пройдут все случаи раздела 5: строка — лишь ещё один способ построить дерево.
