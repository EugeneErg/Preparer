# План запроса

Почему запрос медленный и взял ли он индекс — рассказывает сама база:

```php
$db->fetchValue(new Explain($query));                  // как собирается выполнять; запрос не выполняется
$db->fetchValue(new Explain($query, analyze: true));   // выполнить и показать, сколько заняло на деле
```
```sql
EXPLAIN SELECT id FROM orders WHERE user_id = 5
EXPLAIN ANALYZE SELECT id FROM orders WHERE user_id = 5
```

Ответ — одна строка с одной колонкой `plan`, текст в том виде, в каком его пишет база:

```
Index Scan using orders_user_id_idx on orders t1  (cost=0.15..8.17 rows=1 width=4)     -- PostgreSQL
  Index Cond: (user_id = 5)

-> Index lookup on t1 using orders_user_id_idx (user_id=5)  (cost=0.35 rows=1)         -- MySQL
```

`t1`, `t2` — таблицы, как мы назвали их в запросе. К одному виду планы не приводятся: базы выполняют запрос по-разному.

- `SELECT`, `INSERT`, `UPDATE`, `DELETE`, `MERGE`. У DDL плана нет.
- **`analyze` с изменением в PostgreSQL меняет данные.** Не нужно — внутри транзакции, которую потом откатить. В плане есть и то, что прочитано
  из памяти и с диска (`BUFFERS`).
- Секретные значения (`Secret`) в плане — `***`.

**MySQL**:

- `analyze` — только для `SELECT`, для изменения — E15.
- План изменения — в JSON: другого подробного вида у него нет.
- `MERGE` и изменение с `RETURNING` — несколько запросов, у каждого свой план, поэтому E15.

## Статистика

База выбирает индекс по тому, что помнит о таблице: сколько строк, какие значения. Обновляет она это сама, но не сразу. После большой загрузки — попросить:

```php
$db->execute(new AnalyzeTable($orders));
$db->execute(new AnalyzeTable([$orders, $customers]));
```
```sql
ANALYZE orders, customers
```

- Признак, что пора: в плане `rows=` далеко от настоящего числа строк.
- `new AnalyzeTable($orders, ['user_id'])`, `ANALYZE orders (user_id)` — только этих колонок; только PostgreSQL.
- MySQL на этой команде завершает транзакцию, поэтому внутри неё — ошибка до запроса.
- Таблицы нет — ошибка в обеих базах (MySQL сам сообщает об этом строкой ответа, как об удаче).
