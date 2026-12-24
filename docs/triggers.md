# Триггеры

Что база делает сама с каждой строкой, которую меняют: ведёт журнал, правит значение, запрещает.

```php
new CreateTrigger('log', $orders,
    body: fn ($new, $old, $body) => $body->execute((new Rows())->insert($log, [
        'order_id' => $new->id, 'was' => $old->total, 'became' => $new->total, 'user_id' => $user(),
    ])),
    after: [Change::Update],
    when: fn ($new, $old) => $new->total->same($old->total)->not(),   // если нужно не всегда
);                                                                    // orReplace: true — заменить
new DropTrigger('log', $orders);
```
```sql
CREATE [OR REPLACE] TRIGGER log AFTER UPDATE ON orders FOR EACH ROW
WHEN (NEW.total IS DISTINCT FROM OLD.total)
INSERT INTO orders_log (order_id, was, became, user_id) VALUES (NEW.id, OLD.total, NEW.total, {$user})

DROP TRIGGER [IF EXISTS] log ON orders
```

Запись стандарта, `NEW` и `OLD` — как в обеих базах. `$user` — переменная соединения, docs/routines.md.

- **Когда:** `before: […]` или `after: […]`, внутри — `Change::Insert`, `Update`, `Delete`, можно несколько; в строке — через `OR`.
- **Тело** получает новую строку, старую и того, кто пишет, — `TriggerBody`. Он умеет всё, что тело функции (docs/routines.md): `variable()`, `if()`,
  `while()`, `forEach()`, `execute()`, `fail()`, — кроме `return()`. В строке — один оператор или `BEGIN … END`.
- **Какое изменение:** `$body->event()`, в строке `TG_OP` — `'INSERT'`, `'UPDATE'`, `'DELETE'`.
- Старой строки при вставке нет, новой при удалении — тоже. Если триггер только на вставку, `$old->total` — ошибка; если на несколько
  изменений — `NULL` там, где строки нет.
- **Поправить строку до записи** — только в `before`: `$body->set($new->note, $new->note->upper())`, `SET NEW.note = UPPER(NEW.note)`.
- **Запретить** — `$body->fail('…')`: изменение не состоится, в PHP придёт `QueryException`.
- Имя — своё у каждой таблицы, в базе оно `<таблица>_<имя>`. Таблицу переименовали — имя в базе прежнее: удалите триггер до этого и создайте после.

## Как это в базах

| | PostgreSQL | MySQL |
|---|---|---|
| из чего состоит | функция и триггер: создаются и удаляются вместе | по триггеру на каждое изменение: `orders_log_insert`, `orders_log_update` |
| ошибка при создании | не остаётся ничего | не остаётся ничего: созданные до неё удаляются |
| замена | в одной транзакции | новый сначала пробуется на пустой копии таблицы, потом под замком удаляется старый и создаётся новый: ни одно изменение не пройдёт мимо |

После `DROP TABLE` в PostgreSQL функция триггера остаётся; она никому не мешает, и новый триггер с тем же именем её заменит.

В MySQL — E15:

- `of: ['total']`, `UPDATE OF total`: MySQL не говорит, какие колонки задали. Спросите, другое ли значение: `when:`.
- Триггер после изменения, который читает свою же таблицу: MySQL показал бы её изменённой наполовину, PostgreSQL — целиком.
- Триггер, который меняет свою же таблицу: MySQL отказал бы при каждом изменении. Саму строку правят в `before`.

**Не сведено, база делает по-своему:**

- **Удаление каскадом** (`ON DELETE CASCADE`) в PostgreSQL запускает триггеры удалённых строк, в MySQL — нет. Нужны и там — удаляйте строки сами,
  триггером родителя:

  ```php
  new CreateTrigger('items', $orders, before: [Change::Delete], body: fn ($new, $old, $body) => $body->execute(
      (new Rows())->from($items)->where($items->order_id->equals($old->id))->delete($items),
  ));
  ```
- `NEW.id` до вставки, когда номер даёт база: в PostgreSQL он уже есть, в MySQL — 0. После вставки есть в обеих.
- Если триггеров несколько, PostgreSQL запускает их по алфавиту, MySQL — в порядке создания.

## Ещё не сделано

Триггер на весь оператор (`FOR EACH STATEMENT`), `INSTEAD OF` у представлений — они есть только в PostgreSQL.
