# RETURNING: строки, которые изменились

```sql
INSERT INTO orders (user_id, total) VALUES (1, 5), (2, 7) RETURNING id
UPDATE orders SET total = total + 1 WHERE user_id = 1 RETURNING id, total
DELETE FROM orders WHERE user_id = 1 RETURNING id, total
```
```php
$new = (new Rows())->insert($o, ['user_id' => 1, 'total' => 5]);
$id = $db->fetchValue($new->select(['id' => $o->id]));       // одна строка, одно значение
$rows = $db->fetchAll($raise->select(['id' => $o->id, 'total' => $o->total]));
```

Изменение — тоже строки: те, что оно изменило. Список берут от них, как от любых других, колонки — той же таблицы. Само изменение от этого не меняется.

- `INSERT` и `UPDATE` возвращают новые значения, `DELETE` — то, что было.
- Можно выражение: `RETURNING id, total * 2 AS twice`; в `UPDATE` и `DELETE` — и значения из присоединённого: `CORRELATE users u ON … RETURNING o.id, u.name`.
- `execute()` с `RETURNING` возвращает, как всегда, число строк.

## Что было до изменения

```sql
UPDATE orders SET total = total + 5 WHERE id = 1 RETURNING id, old.total AS was, total
```
```php
$raise = (new Rows())->from($o)->where($o->id->equals(1))->update($o, ['total' => $o->total->plus(5)]);
$db->fetchOne($raise->select(['id' => $o->id, 'was' => $o->old()->total, 'now' => $o->total]));
// ['id' => 1, 'was' => '10.00', 'now' => '15.00']
```

- `$o->old()` — та же строка до изменения, колонки те же. У вставленной все они `NULL`, у удалённой — то же, что `$o->total`.
- `new.total` нет: колонка и так означает то, что стало.
- Журнал одним запросом: `(new Rows())->from($raise)->insert($log, ['was' => $o->old()->total, 'now' => $o->total])`.
- «Вставить или обновить»: `$o->old()->id->isNull()` — строка вставлена, а не обновлена.

| | |
|---|---|
| PostgreSQL 18 | родное |
| PostgreSQL до 18 | `UPDATE`: строки сначала запираются и читаются, меняются по ключу; таблица описана с ключом, иначе E15. `ON CONFLICT DO UPDATE` — E15 |
| MySQL | `UPDATE`: старое читается, когда строки запираются. Нет (E13): одно значение из старого и нового, `total - old.total`; журнал одним запросом; `ON CONFLICT DO UPDATE` |

## Строки изменения в другом запросе

Перенести строки: удалить и сразу вставить в другую таблицу.

```sql
WITH d AS (DELETE FROM orders WHERE total < 10 RETURNING id, total)
INSERT INTO archive (id, total) SELECT d.id, d.total FROM d
```
```php
$small = (new Rows())->from($orders)->where($orders->total->less(10))->delete($orders);
$db->execute((new Rows())->from($small)->insert($archive, ['id' => $orders->id, 'total' => $orders->total]));

// заказ и сразу его строки: номер заказа даёт база
$new = (new Rows())->insert($orders, ['client' => 'Ann']);
$db->execute((new Rows())->from($new)->from($items)->insert($lines, ['order_id' => $orders->id, 'name' => $items->getString('name')]));
```

- Объектами `RETURNING` не пишут: возвращается то, что из изменения взяли. `$orders->id` в запросе с `from($new)` — колонка вставленной строки.
- Та же таблица рядом со своими изменёнными строками — ошибка: непонятно, чья колонка. Рядом читают `$orders->copy()`.

- В `WITH` может стоять `INSERT`, `UPDATE` или `DELETE` с `RETURNING`, несколько подряд, один читает другого. Читает их любой запрос: `SELECT`, `INSERT … SELECT`, `UPDATE … FROM d`, `DELETE … USING d`.
- Изменение делается один раз, сколько бы раз его ни читали, и вместе с запросом: или всё, или ничего.
- Изменение, которое никто не читает, — ошибка: его надо выполнить отдельно.
- Все части видят таблицы такими, какими они были до запроса.

В PostgreSQL это родное. В MySQL — одна транзакция: `INSERT` и `UPDATE` из `WITH` делаются по порядку; строки `DELETE` находятся и запираются, их читает сам запрос, а удаляются они последними. Через PHP строки не проходят, только их ключи.

Чего в MySQL нет (E13, и ничего не меняется): два изменения одной таблицы в одном запросе; таблица, которую `WITH` меняет или пополняет, а запрос рядом читает; больше 60 000 значений ключа за раз — переносите порциями, `DELETE … ORDER BY id LIMIT 10000`.

## В MySQL

В PostgreSQL `RETURNING` родной. В MySQL его нет, и `Connection` делает то же несколькими запросами одной транзакции (внутри вашей — под точкой сохранения):

| | шаги |
|---|---|
| `INSERT` одной строки, нужен только её номер | вставить: номер MySQL сообщает сразу, ни транзакции, ни чтения |
| `INSERT`, номер даёт база, нужно что-то ещё или строк несколько | вставить; номера идут подряд от `LAST_INSERT_ID()`; прочитать строки |
| `INSERT`, ключ задан | вставить; прочитать строки по ключу |
| `INSERT … SELECT` с ключом в списке | прочитать ключи (`FOR SHARE`); вставить; прочитать строки |
| `ON CONFLICT DO NOTHING` | прочитать, какие ключи уже есть; вставить; прочитать остальные |
| `UPDATE` | прочитать ключи строк (`FOR UPDATE`); изменить по ним; прочитать новые значения |
| `DELETE` | прочитать строки (`FOR UPDATE`); удалить их по ключам |

Строки находятся по первичному или уникальному ключу. Если таблица не описана, `Connection` один раз спрашивает её ключи у базы.

`compile()` в MySQL для таких запросов по-прежнему даёт E13: одного текста у них нет.

Чего так не узнать — E13, и ничего не меняется:

- у таблицы нет ключа, или `UPDATE` меняет сам ключ;
- `INSERT … SELECT`, где номера даёт база: они не обязаны идти подряд;
- `INSERT … SELECT` из подзапроса, `ON CONFLICT DO UPDATE … WHERE`;
- `UPDATE t CORRELATE t x … RETURNING x.sum(…)`, значение из той же таблицы: оно было бы уже по новым строкам;
- ключ записан не таким, каким дан (`1.234` в `decimal(8, 2)`).
