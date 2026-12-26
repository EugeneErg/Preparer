# Права на строки

Какие строки таблицы кому видны, следит сама база: забытый `WHERE user_id = …` чужого не покажет. Только PostgreSQL; для MySQL — ниже.

```php
$user = new SessionVariable('app.user_id', Column::integer());

$db->execute(new CreatePolicy('own', $orders, fn ($orders) => $orders->user_id->equals($user())));

$db->execute($user->set(5));                          // в начале запроса к сайту
$db->fetchAll(Sql::select("SELECT id FROM $orders")); // только заказы пользователя 5
```
```sql
CREATE POLICY own ON orders USING (user_id = {$user})
```

## Владельца таблицы правила не касаются

Сайт часто ходит в базу тем же пользователем, который создавал таблицы. Для него правила **молча не действуют**. Либо дайте сайту своего пользователя (docs/access.md),
либо включите их и для владельца:

```php
new AlterTable($orders, rowSecurity: RowSecurity::Forced);
```
```sql
ALTER TABLE orders FORCE ROW LEVEL SECURITY
```

Суперпользователя (`postgres`) и пользователя с `BYPASSRLS` они не касаются никогда.

## Что можно

- `using:` — какие строки видно, можно менять и удалять. Чужие — как будто их нет, без ошибки.
- `check:` — какой строка может стать; иначе ошибка. Не сказано — как `using:`. Для `Privilege::Insert` — только `check:`.
- `for: Privilege::Select` (`Insert`, `Update`, `Delete`) — для одного действия; без него — для всех.
- `to: [$app]` — кому; без него — всем.
- Правил несколько — хватит одного из них. `restrictive: true` (`AS RESTRICTIVE`) — обязательно вместе с остальными.
- `orReplace: true` — вместо прежнего.
- Условие по другой таблице — через второе, что получает функция, строки этой таблицы:

```php
new CreatePolicy('shared', $orders, fn ($orders, Rows $rows) =>
    $rows->correlate($shares, $shares->order_id->equals($orders->id)->and($shares->user_id->equals($user())))->exists(),
    for: Privilege::Select);
```
```sql
CREATE POLICY shared ON orders FOR SELECT
USING (EXISTS (FROM shares s WHERE s.order_id = orders.id AND s.user_id = {$user}))
```

## Что важно знать

- `CreatePolicy` сразу включает проверку у таблицы (`ENABLE ROW LEVEL SECURITY`), и в строке тоже: без неё PostgreSQL хранит правило, но не применяет.
- Нет ни одного подходящего правила — не видно ничего. Поэтому `DropPolicy` последнего закрывает таблицу; выключить проверку — `RowSecurity::Off`.
- Переменная не задана — `NULL`, строк не видно.
- Соединение живёт дольше одного запроса к сайту — задавайте переменную каждый раз, иначе останется прежний пользователь.
- Это защита от забытого условия, а не от того, кто может послать в базу любой SQL: он поменяет и переменную.

## MySQL

Правил на строки там нет — E15. Взамен — представление с правами на него и без прав на таблицу. Переменную соединения в представление MySQL не пускает, её читает функция:

```php
$whose = new DbFunction('current_user_id', [], returns: Column::integer(), body: fn () => $user());
$db->execute(new CreateFunction($whose));

$rows = (new Rows())->from($orders)->where($orders->user_id->equals($whose()));
$db->execute(new CreateView(new View('my_orders', new SelectQuery(['id' => $orders->id, 'user_id' => $orders->user_id], $rows),
    checkOption: CheckOption::Cascaded)));           // чужую строку через него и не записать
```
