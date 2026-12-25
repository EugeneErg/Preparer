# MERGE: свести строки одной таблицы в другую

```sql
MERGE INTO stock s USING delivery d ON d.id = s.id
WHEN MATCHED AND d.amount = 0 THEN DELETE
WHEN MATCHED THEN UPDATE SET amount = s.amount + d.amount
WHEN NOT MATCHED THEN INSERT (id, amount) VALUES (d.id, d.amount)
```
```php
$db->execute((new MergeQuery($stock, $delivery, $delivery->id->equals($stock->id)))
    ->whenMatchedDelete($delivery->amount->equals(0))
    ->whenMatchedUpdate(['amount' => $stock->amount->plus($delivery->amount)])
    ->whenNotMatchedInsert(['id' => $delivery->id, 'amount' => $delivery->amount]));
```

- `WHEN` проверяются сверху вниз, для строки выполняется первый подходящий и больше ни одного. NULL в условии — не подходит.
- `USING` — любой источник: таблица, `(VALUES (…)) v (…)`, `(FROM orders GROUP BY user_id) x`.
- `WHEN MATCHED` — `UPDATE SET`, `DELETE`, `DO NOTHING`; `WHEN NOT MATCHED` — `INSERT`, `DO NOTHING`, значения только из `USING`.
- Если строке подошли несколько строк `USING` и по ним её надо изменить дважды, это ошибка, как в стандарте.
- `execute()` возвращает, сколько строк вставлено, изменено и удалено.

Когда нужен только «вставить или обновить» по ключу, короче `INSERT … ON CONFLICT` (docs/queries.md, §4): он ещё и не споткнётся о такую же вставку рядом.

## В базах

PostgreSQL — родное, с версии 15. В MySQL `MERGE` нет, и `Connection` делает то же несколькими запросами одной транзакции:

1. для каждого `WHEN MATCHED` находит ключи его строк и запирает их;
2. вставляет строки, которым не нашлось пары;
3. изменяет и удаляет найденные — по ключам.

Кому какой `WHEN`, решается до первого изменения, поэтому порядок шагов на это не влияет. Таблице нужен первичный или уникальный ключ, который `MERGE` не меняет; он может быть из нескольких колонок, все — `NOT NULL`. `compile()` в MySQL даёт E19: одного текста нет.

Чего в MySQL нет (ничего не меняется): источник или условие, которые каждый раз другие, — `RANDOM()`, `LIMIT` без полного порядка: их читают несколько запросов, и каждый увидел бы своё; таблица, сводимая сама в себя, с несколькими действиями; два `INSERT` с разными колонками или с `DEFAULT`.

Нигде пока нет: `WHEN NOT MATCHED BY SOURCE` (в стандарте его тоже нет) — это `DELETE FROM stock s WHERE NOT EXISTS (FROM delivery d WHERE d.id = s.id)`; `RETURNING`.
