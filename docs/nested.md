# Вложенный результат

Строка ответа не обязана быть плоской.

## Массив в строке

```php
$q = (new Rows())->from($orders)->from($users, $users->id->equals($orders->user_id));

$db->fetchAll($q->select([
    'id' => $orders->id,
    'user' => ['id' => $users->id, 'name' => $users->name],
]));
// [['id' => 5, 'user' => ['id' => 1, 'name' => 'Ann']]]
```

Базе уходит обычный список колонок (`"user.id"`, `"user.name"`), массивы складывает библиотека. Вкладывать можно на любую глубину; обычный список (`'pair' => [$a, $b]`) тоже можно.

Если строки из `LEFT JOIN` нет, массив остаётся, а значения в нём — `null`.

## Список строк в строке

`list()` — у присоединённых строк, `correlate()`: свои у каждой строки запроса.

```php
$q = (new Rows())->from($users);
$own = $q->correlate((new Rows(limit: 3))->from($orders)->where($orders->user_id->equals($users->id))->orderBy($orders->id, desc: true));

$db->fetchAll($q->select([
    'name' => $users->name,
    'orders' => $own->list(['id' => $orders->id, 'total' => $orders->total]),
]));
// [['name' => 'Ann', 'orders' => [['id' => 9, 'total' => '12.50'], …]], ['name' => 'Eve', 'orders' => []]]
```

- Это один запрос, а не по запросу на каждого.
- Порядок — `orderBy()` этих строк, число — их `limit`. Нет строк — пустой список, а не `null`.
- Типы те же, что у колонок самих по себе: `'12.50'` остаётся `'12.50'`, дата — `DateTimeImmutable`, перечисление — `Status`.
- В списке могут быть массивы и свои списки: заказы, а в них товары.
- Рядом можно спросить и остальное: `$own->count()`, `$own->sum($orders->total)`.

**Как это в базах.** Строки собираются в JSON, где каждое значение — текст, каким база отвечает обычно: числа самого JSON потеряли бы ноль в `12.50`. PostgreSQL — `jsonb_agg`, MySQL — `JSON_ARRAYAGG` или то же с порядком.

**Запрос порциями.** Кто читает запрос по частям, добавляет в список свой ключ; остальное, с массивами, остаётся как было: `$query->also('key', $orders->id, $rows)`. Так работает `chunks()` из preparer-pdo.

## Строкой

```sql
SELECT o.id, ROW(u.id, u.name) AS "user" FROM orders o JOIN users u ON u.id = o.user_id

SELECT u.name, o.list(o.id, o.total) AS orders FROM users u CORRELATE orders o ON o.user_id = u.id
```

Имена внутри — как в обычном списке: имя колонки или `AS`. Источник внутри присоединённого запроса — `x.o.list(x.o.id)`.

## Где нельзя

Вложенность — для того, кто читает ответ. Часть `UNION`, представление, `INSERT … SELECT`, `CREATE TABLE … AS`, рекурсия состоят из колонок: там это ошибка. Из `list()` ничего не вычисляют, он только выбирается. Тип колонки внутри `list()` должен быть известен: таблица описана или `$t->column('id', Column::integer())`.
