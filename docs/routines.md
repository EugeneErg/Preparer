# Функции базы

Функцию, которая есть в базе (своя или из расширения), описывают, как таблицу: параметры массивом и тип ответа. Описание
одно на всё — вызвать, создать, удалить.

```php
$discount = new DbFunction('discount', [
    'price'   => Column::decimal(12, 2),
    'percent' => Column::integer(),
], returns: Column::decimal(12, 2));          // третьим — схема: schema: 'app'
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
new CreateFunction($discount, fn ($price, $percent) => $price->minus($price->times($percent)->divide(100)));
```
```sql
CREATE FUNCTION discount (price numeric(12, 2), percent integer) RETURNS numeric(12, 2) RETURN price - price * percent / 100
CREATE FUNCTION spent (u integer) RETURNS bigint RETURN (SELECT SUM(o.total) FROM orders o WHERE o.user_id = u)
```

`RETURN выражение` — запись стандарта (SQL/PSM), в PostgreSQL с версии 14. В объектах тело — функция PHP: ей дают параметры, она возвращает
значение или запрос из одной колонки. В строке — обычный SQL: имя и типы в ней самой, объект для создания не нужен. Вызвать функцию потом
можно по описанию, своему или прочитанному: `$db->schema()->function('discount')`.

- `orReplace: true`, `CREATE OR REPLACE`: в MySQL такого для функций нет, старая удаляется и создаётся новая. PostgreSQL не даёт заменить имена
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
new CreateFunction($factorial, function (Body $b, NumericType $n) {
    $r = $b->variable(Column::bigInt(), 1);
    $b->while($n->greater(1), function () use ($b, $r, $n) {
        $b->set($r, $r->times($n));
        $b->set($n, $n->minus(1));
    });
    $b->return($r);
});
```

Первый параметр `Body` и отличает такое тело от функции, которая просто возвращает значение. PHP выполняется один раз, при создании:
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
| `RETURN …;` | `$b->return(…)` |

- Имя без источника — переменная или параметр. Колонку в запросе с таким же именем пишите с источником, `o.id`.
- Текст ошибки в MySQL — до 128 символов, длиннее обрезается.
- Переменные соединения (`@x` MySQL) сюда не относятся.

Чего здесь нет, пишется языком самой базы — всё, что стоит после `RETURNS тип`; для базы, текста которой нет, — E15:

```php
new CreateFunction($f, ['postgres' => 'LANGUAGE plpgsql AS $$ … $$', 'mysql' => 'DETERMINISTIC BEGIN … END']);
```

## Ещё не сделано

Изменение данных внутри функции, процедуры (`CALL`), триггеры, переменные соединения; перехват ошибок; функции, возвращающие таблицу; свои агрегаты.
