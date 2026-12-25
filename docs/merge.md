# MERGE: свести строки одной таблицы в другую

```sql
MERGE INTO stock s USING delivery d ON d.id = s.id
WHEN MATCHED AND d.amount = 0 THEN DELETE
WHEN MATCHED THEN UPDATE SET amount = s.amount + d.amount
WHEN NOT MATCHED THEN INSERT (id, amount) VALUES (d.id, d.amount)
```
```php
$db->execute((new Rows())->from($delivery)
    ->merge($stock, $delivery->id->equals($stock->id))
    ->whenMatchedDelete($delivery->amount->equals(0))
    ->whenMatchedUpdate(['amount' => $stock->amount->plus($delivery->amount)])
    ->whenNotMatchedInsert(['id' => $delivery->id, 'amount' => $delivery->amount]));
```

- `WHEN` проверяются сверху вниз, для строки выполняется первый подходящий и больше ни одного. NULL в условии — не подходит.
- `USING` — любой источник: таблица, `(VALUES (…)) v (…)`, `(FROM orders GROUP BY user_id) x`. Объектами — любые строки: с `where()`, `groupBy()`, соединениями.
- `WHEN MATCHED` — `UPDATE SET`, `DELETE`, `DO NOTHING`; `WHEN NOT MATCHED` — `INSERT`, `DO NOTHING`, значения только из `USING`.
- Своё число в колонку `GENERATED ALWAYS AS IDENTITY`: `INSERT (id) OVERRIDING SYSTEM VALUE VALUES (d.id)`, `whenNotMatchedInsert([…], overriding: Overriding::System)`. В MySQL оно берётся и так; `USER VALUE` там нет.
- Если строке подошли несколько строк `USING` и по ним её надо изменить дважды, это ошибка, как в стандарте.
- `execute()` возвращает, сколько строк вставлено, изменено и удалено.
- Каждый `when…()` возвращает новый запрос, прежний не меняется. `$rows->merge($stock, $on)` — то же, что `new MergeQuery($stock, $rows, $on)`.

Когда нужен только «вставить или обновить» по ключу, короче `INSERT … ON CONFLICT` (docs/queries.md, §4): он ещё и не споткнётся о такую же вставку рядом.

## Чего в источнике нет

Источник — полный список, лишнее в таблице надо убрать:

```sql
MERGE INTO stock s USING delivery d ON d.id = s.id
WHEN NOT MATCHED THEN INSERT (id, amount) VALUES (d.id, d.amount)
WHEN NOT MATCHED BY SOURCE THEN DELETE
```
```php
(new Rows())->from($delivery)->merge($stock, $delivery->id->equals($stock->id))
    ->whenNotMatchedInsert(['id' => $delivery->id, 'amount' => $delivery->amount])
    ->whenNotMatchedBySourceDelete();
```

- Ещё есть `whenNotMatchedBySourceUpdate([…])` и `whenNotMatchedBySourceNothing()`; условие — последним, как у остальных. Значения и условие — только самой таблицы.
- **Пустой источник удалит всю таблицу**, и условие в `ON` не спасает: `ON d.id = s.id AND s.shop = 1` удалит и чужие магазины — у них нет пары. Ограничивают в самом `WHEN`: `whenNotMatchedBySourceDelete($stock->shop->equals(1))`.
- `WHEN NOT MATCHED BY TARGET` — то же, что `WHEN NOT MATCHED`.

## Какие строки изменились

```php
$db->fetchAll($merge->select(['id' => $stock->id, 'amount' => $stock->amount]));
```

В строках — `RETURNING s.id, s.amount`. Вставленные и обновлённые — какими стали, удалённые — какими были; порядок любой. Что было до изменения — `$stock->old()->amount` (docs/returning.md).

## В базах

- PostgreSQL — родное: `MERGE` с версии 15, `BY SOURCE` и `RETURNING` с 17, `old` с 18. Раньше — E15.
- MySQL — `MERGE` в нём нет, и `Connection` делает то же несколькими запросами одной транзакции. `compile()` даёт E19: одного текста нет.

В MySQL, когда на каждый случай одно действие, запросов три, в память ничего не читается:

1. `DELETE` или `UPDATE` строк, которых в источнике нет;
2. `UPDATE` строк с парой;
3. `INSERT … SELECT` строк, которым пары нет.

`UPDATE` здесь считает только строки, где значение и правда другое, как всегда в MySQL.

Когда действий несколько, меняется колонка из `ON`, пары удаляются, источник читает саму таблицу или нужен `select()`, сначала решается, кому какой `WHEN`:

1. для каждого `WHEN` находит ключи его строк и запирает их;
2. удаляет по ключам строки, которых в источнике нет;
3. вставляет строки, которым не нашлось пары;
4. изменяет и удаляет остальные — по ключам.

Тут таблице нужен первичный или уникальный ключ, который `MERGE` не меняет; он может быть из нескольких колонок, все — `NOT NULL`.

Чего в MySQL нет (ничего не меняется):

- источник или условие, которые каждый раз другие, — `RANDOM()`, `LIMIT` без полного порядка: их читают несколько запросов, и каждый увидел бы своё;
- таблица, сводимая сама в себя, с несколькими действиями;
- два `INSERT` с разными колонками или с `DEFAULT`;
- в `select()` — значения источника, `old()`, та же таблица подзапросом; вставленные строки, если `INSERT` не даёт ключа: номер, который ставит сама таблица;
- `MERGE` внутри `WITH`.
