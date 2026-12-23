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
CREATE FUNCTION {$discount} RETURN price - price * percent / 100
CREATE FUNCTION discount (price numeric(12, 2), percent integer) RETURNS numeric(12, 2) RETURN price - price * percent / 100
CREATE FUNCTION spent (u integer) RETURNS bigint RETURN (SELECT SUM(o.total) FROM orders o WHERE o.user_id = u)
```

`RETURN выражение` — запись стандарта (SQL/PSM), в PostgreSQL с версии 14. В объектах тело — функция PHP: ей дают параметры, она возвращает
значение или запрос из одной колонки.

- `orReplace: true`, `CREATE OR REPLACE`: в MySQL такого для функций нет, старая удаляется и создаётся новая. PostgreSQL не даёт заменить имена
  параметров и тип ответа — удалите функцию сначала.
- `new DropFunction($discount)`, `DROP FUNCTION discount`. В PostgreSQL бывает несколько функций с одним именем и разными параметрами:
  по описанию удаляется именно эта.
- Прочитать: `$db->schema()->functions()`, `$db->schema()->function('discount')`.

**Что расходится у баз и сведено:**

| | PostgreSQL | MySQL | У нас |
|---|---|---|---|
| размер ответа, `numeric(12, 2)` | забывает | помнит | приводится в теле |
| параметр и колонка с одним именем | колонка | колонка | параметр пишется как `spent.id`, в MySQL — с именем `p_id` |
| обещания о функции | `IMMUTABLE`, `STABLE`, `VOLATILE` | без них обычно не создаст | выводятся из тела |

Случайная функция (`random()` внутри) описывается так: `new DbFunction(…, volatile: true)`. Тогда её значение не считается второй раз
там, где нужно одно и то же. Забыли — ошибка при создании.

## Тело с условиями и циклами

Языки у баз разные (PL/pgSQL и SQL/PSM), поэтому пока такое тело — текст каждой базы: всё, что стоит после `RETURNS тип`.

```php
new CreateFunction($factorial, [
    'postgres' => 'LANGUAGE plpgsql IMMUTABLE AS $$ DECLARE r bigint := 1; BEGIN … END $$',
    'mysql'    => 'DETERMINISTIC BEGIN DECLARE r BIGINT DEFAULT 1; WHILE … END WHILE; RETURN r; END',
]);
```

Для базы, текста которой нет, — E15.

## Ещё не сделано

Общая запись условий, циклов и переменных; процедуры (`CALL`); функции, возвращающие таблицу; свои агрегаты.
