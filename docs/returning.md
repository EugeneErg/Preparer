# RETURNING: строки, которые изменились

```sql
INSERT INTO orders (user_id, total) VALUES (1, 5), (2, 7) RETURNING id
UPDATE orders SET total = total + 1 WHERE user_id = 1 RETURNING id, total
DELETE FROM orders WHERE user_id = 1 RETURNING id, total
```
```php
$rows = $db->fetchAll($insert->returning(['id' => $o->id]));
$id = $db->fetchValue($insert);              // одна строка, одно значение
```

- `INSERT` и `UPDATE` возвращают новые значения, `DELETE` — то, что было.
- Можно выражение: `RETURNING id, total * 2 AS twice`; в `UPDATE` и `DELETE` — и значения из присоединённого: `CORRELATE users u ON … RETURNING o.id, u.name`.
- `execute()` с `RETURNING` возвращает, как всегда, число строк.

## В MySQL

В PostgreSQL `RETURNING` родной. В MySQL его нет, и `Connection` делает то же несколькими запросами одной транзакции (внутри вашей — под точкой сохранения):

| | шаги |
|---|---|
| `INSERT`, номер даёт база | вставить; номера идут подряд от `LAST_INSERT_ID()`; прочитать строки |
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
