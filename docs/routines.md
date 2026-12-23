# Функции и процедуры базы

Функцию, которая есть в базе (своя или из расширения), описывают, как таблицу: параметры массивом и тип ответа. Описание
одно на всё — вызвать, создать, удалить.

```php
$discount = new DbFunction('discount', [
    'price'   => Column::decimal(12, 2),
    'percent' => Column::integer(),
], returns: Column::decimal(12, 2),
   body: fn ($a) => $a->price->minus($a->price->times($a->percent)->divide(100)),   // если создаём сами
);                                                                                 // schema: 'app' — схема
```

Функций, которые описывать не нужно, — docs/functions.md. Имя, которого нет ни там, ни в описании, — ошибка:
`SELECT cuont(id)` не доходит до базы.

## Вызов

| Объектами | Строкой |
|---|---|
| `$discount($orders->total, 10)` | `{$discount}(o.total, 10)` |

Ответ — значение описанного типа: `$discount(…)->greater(100)`, это знает и PHPStan. Число значений и их типы
проверяются в PHP. `10.5` в целый параметр — ошибка: PostgreSQL такой функции не нашёл бы, а MySQL молча взяла бы 11.
Число, дата и другое приводятся к типу параметра сами: `{$discount}(o.amount, 10)`, где `amount` целое, работает в обеих.

## Создание

```php
new CreateFunction($discount)          // orReplace: true — заменить
```
```sql
CREATE FUNCTION discount (price numeric(12, 2), percent integer) RETURNS numeric(12, 2) RETURN price - price * percent / 100
CREATE FUNCTION spent (u integer) RETURNS bigint RETURN (SELECT SUM(o.total) FROM orders o WHERE o.user_id = u)
```

`RETURN выражение` — запись стандарта (SQL/PSM), в PostgreSQL с версии 14. В строке — обычный SQL: имя и типы в ней самой. В объектах тело
лежит в самом описании, как колонки в `Table`, и создаёт функцию `new CreateFunction($discount)`; функции, которая в базе уже есть, тело не нужно.

Тело — функция PHP. Ей дают аргументы, `$a->price`, — как `$t->email` у таблицы; возвращает она значение или запрос из одной колонки.

- `$a->price` нужного типа; `$a->prise` — ошибка. То же с типом, который видит редактор: `$a->getNumeric('price')`, `getString`, `getBoolean`, `getDateTime`.
- `fn ($a) => …` — PHPStan знает имена и типы аргументов. С `fn (Arguments $a) => …` подсказывает редактор, но PHPStan не знает, какие они.

- `orReplace: true`, `CREATE OR REPLACE`: в MySQL такого для функций нет, старая удаляется и создаётся новая.
  Новую сначала создаём под временным именем, `<имя>_preparer`: если в ней ошибка, старая остаётся. На миг между удалением и созданием функции нет. PostgreSQL не даёт заменить имена
  параметров и тип ответа — удалите функцию сначала.
- `new DropFunction($discount)`, `DROP FUNCTION discount`. В PostgreSQL бывает несколько функций с одним именем и разными параметрами:
  по описанию удаляется именно эта.
- Прочитать: `$db->schema()->functions()`, `$db->schema()->function('discount')`.

**Что расходится у баз и сведено:**

| | PostgreSQL | MySQL | У нас |
|---|---|---|---|
| размер ответа, `numeric(12, 2)` | забывает | помнит | приводится в теле |
| параметр и колонка с одним именем | колонка | параметр | побеждает параметр: у наших колонок всегда назван источник |
| обещания о функции | `IMMUTABLE`, `STABLE`, `VOLATILE` | без них обычно не создаст | выводятся из тела |

Случайная функция (`random()` внутри) описывается так: `new DbFunction(…, volatile: true)`. Тогда её значение не считается второй раз
там, где нужно одно и то же. Забыли — ошибка при создании.

## Переменные, условия и циклы

Одна запись на обе базы: в строке — язык стандарта (SQL/PSM), в объектах — `Body`. В PostgreSQL это становится PL/pgSQL.

```sql
CREATE FUNCTION factorial_of (n integer) RETURNS bigint BEGIN
    DECLARE r bigint DEFAULT 1;
    WHILE n > 1 DO
        SET r = r * n;
        SET n = n - 1;
    END WHILE;
    RETURN r;
END
```
```php
$factorial = new DbFunction('factorial_of', ['n' => Column::integer()], returns: Column::bigInt(), body: function (Arguments $a, Body $b) {
    $r = $b->variable(Column::bigInt(), 1);
    $b->while($a->n->greater(1), function () use ($a, $b, $r) {
        $b->set($r, $r->times($a->n));
        $b->set($a->n, $a->n->minus(1));
    });
    $b->return($r);
});
```

Второй параметр, `$b`, и отличает такое тело от функции, которая просто возвращает значение. PHP выполняется один раз, при создании:
то, что стоит в `while()` и `if()`, записывается в базу, а не вычисляется в PHP.

| Строкой | Объектами |
|---|---|
| `DECLARE r bigint [DEFAULT 1];` | `$r = $b->variable(Column::bigInt(), 1)` |
| `SET r = r * n;`, `SET r = (SELECT …);` | `$b->set($r, $r->times($n))`, `$b->set($r, $query)` |
| `IF … THEN … ELSEIF … THEN … ELSE … END IF;` | `$b->if($условие, fn () => …, fn () => …)` |
| `WHILE … DO … END WHILE;` | `$b->while($условие, fn () => …)` |
| `FOR o AS SELECT id, total FROM … DO … o.total … END FOR;` | `$b->forEach($query, function ($id, $total) { … })` |
| `each: WHILE … LEAVE each; … ITERATE each; …` | `$b->break()`, `$b->continue()`; из двух сразу — `break(2)` |
| `SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '…';` | `$b->fail('…')` — в PHP придёт `QueryException` |
| `INSERT …;`, `UPDATE …;`, `DELETE …;` | `$b->execute($insert)` |
| `RETURN …;` | `$b->return(…)` |

- Имя без источника — переменная или параметр. Колонку в запросе с таким же именем пишите с источником, `o.id`.
- Текст ошибки в MySQL — до 128 символов, длиннее обрезается.
- Функция, которая меняет данные, описывается так: `volatile: true`. Забыли — ошибка при создании. `RETURNING` внутри не нужен: строки некому отдать.

Чего здесь нет, пишется языком самой базы — всё, что стоит после `RETURNS тип`; для базы, текста которой нет, — E15:

```php
new DbFunction('f', […], returns: …, body: ['postgres' => 'LANGUAGE plpgsql AS $$ … $$', 'mysql' => 'DETERMINISTIC BEGIN … END']);
```

## Процедуры

Процедура — это действие: её вызывают отдельным запросом, а не внутри `SELECT`. Вернуть она может сразу несколько значений.

```php
$pay = new DbProcedure('pay',
    in:  ['id' => Column::integer(), 'amount' => Column::decimal(10, 2)],
    out: ['rest' => Column::decimal(10, 2)],
    body: function ($a, $b) use ($accounts) {
        $b->execute((new UpdateQuery($accounts))->set(['rest' => $accounts->rest->minus($a->amount)])->where($accounts->id->equals($a->id)));
        $b->set($a->rest, (new SelectQuery())->from($accounts)->where($accounts->id->equals($a->id))->select(['r' => $accounts->rest]));
        $b->if($a->rest->less(0), fn () => $b->fail('Не хватает денег'));
    },
);

$db->execute(new CreateProcedure($pay));     // orReplace: true — заменить
$db->fetchOne($pay(5, 100));                 // ['rest' => '20.00']
$db->execute(new DropProcedure($pay));
```
```sql
CREATE PROCEDURE pay (IN id integer, IN amount numeric(10, 2), OUT rest numeric(10, 2)) BEGIN
    UPDATE accounts SET rest = accounts.rest - amount WHERE accounts.id = id;
    SET rest = (SELECT a.rest FROM accounts a WHERE a.id = id);
END

CALL {$pay}(5, 100)
```

- При вызове дают только то, что процедура принимает. То, что она возвращает, — строка ответа. Возвращать нечего — строки нет, `fetchOne()` даёт `null`.
- Одно имя и в `in`, и в `out` — это `INOUT`: значение дают, процедура его меняет и возвращает.
- В теле `$a->rest` — такая же переменная, как остальные: `$b->set($a->rest, …)`. Пока её не задали, она `NULL`.
- Тело пишется теми же шагами, что у функции, только без `return()`.
- Порядок параметров в базе — сначала `in`, потом `out`. Если в готовой процедуре он другой: `order: ['rest', 'id', 'amount']`.
- Ошибка внутри отменяет всё, что процедура успела сделать, в обеих базах: в MySQL вызов для этого идёт в транзакции.
- Прочитать: `$db->schema()->procedures()`, `$db->schema()->procedure('pay')`.

| | PostgreSQL | MySQL |
|---|---|---|
| что уходит в базу | `CALL pay(5, 100, NULL)` — ответ сразу строкой | ``CALL pay(5, 100, @`preparer_rest`)``, потом ``SELECT @`preparer_rest` `` |
| запрос как значение, `$pay($query->value(), 100)` | E15: база этого не умеет, прочитайте значение заранее | работает |
| `OR REPLACE` | свой; менять набор и типы того, что возвращается, нельзя — удалите процедуру сначала | как у функций: новая сначала проверяется под временным именем |

`COMMIT` внутри процедуры нашими шагами не пишется. Готовую процедуру с `COMMIT` внутри вызывайте в MySQL сами, без библиотеки: он закончил бы
транзакцию, в которой идёт вызов. Параметры `OUT` есть в PostgreSQL с версии 14.

## Переменные соединения

Значение, которое задают один раз, а читает любой запрос этого соединения и функции, которые он вызывает: кто сейчас работает, язык, арендатор.

```php
$user = new SessionVariable('app.user_id', Column::integer());

$db->execute($user->set(5));                          // SET {$user} = 5
$query->where($orders->user_id->equals($user()));     // WHERE o.user_id = {$user}
```

- Имя из двух частей через точку, маленькими буквами: `app.user_id`. PostgreSQL принимает только такие.
- Тип — число, строка, да/нет, дата, дата и время без пояса. Значение не того типа — ошибка в PHP.
- Не задана — `NULL`. `$user->set(null)` — снова не задана. Пустая строка — тоже `NULL`: PostgreSQL их не различает.
- Живёт, пока открыто соединение. **Если соединение переходит к следующему запросу сайта, значение остаётся от предыдущего:** задавайте его в
  начале каждого.

| | PostgreSQL | MySQL |
|---|---|---|
| чем хранится | `set_config()`, `current_setting()` | ``@`app.user_id` `` |
| задана в транзакции, и та отменена | **возвращается прежнее значение** | остаётся новое |

Поэтому задавайте её до транзакции, а не внутри: тогда разницы нет.

## Ещё не сделано

`CALL` внутри функции, триггера или другой процедуры; процедуры, возвращающие строки запроса; перехват ошибок; функции, возвращающие таблицу; свои агрегаты.
