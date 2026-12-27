# Сообщения между соединениями

Одно соединение говорит, другое сразу слышит — без опроса таблицы раз в секунду. Только PostgreSQL.

```php
$db->execute(new Listen('orders.paid'));              // кто слушает
$db->execute(new Notify('orders.paid', '5'));         // кто говорит; текст можно не давать
$db->execute(new Unlisten('orders.paid'));            // хватит; new Unlisten() — ничего больше не слушать
```
```sql
LISTEN "orders.paid"
NOTIFY "orders.paid", '5'
UNLISTEN "orders.paid"      -- UNLISTEN *
```

Из триггера — чтобы узнавать и о том, что записали мимо программы:

```php
new CreateTrigger('told', $orders, fn ($new, $old, $body) => $body->notify('orders.new', $new->number), after: [Change::Insert]);
```
```sql
CREATE TRIGGER told AFTER INSERT ON orders FOR EACH ROW BEGIN NOTIFY "orders.new", NEW.number; END
```

- Уходит после `COMMIT`; после `ROLLBACK` — не уходит.
- **Никто не слушает — сообщение пропало.** Это «загляни, там новое», а не очередь: важное храните в таблице, а сообщением только будите.
- Одинаковые сообщения одной транзакции приходят один раз.
- Текст — до 8000 байт: посылайте номер, а не сам заказ.
- Имя канала — как написано: `Orders` и `orders` — разные. До 63 байт.
- Получает сообщения драйвер, у PDO — `pgsqlGetNotify()`; в `preparer-pdo` — `$db->listen()`.

**MySQL** такого не умеет — E15. Взамен таблица, которую время от времени спрашивают.
