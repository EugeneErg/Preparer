# Партиции

Большая таблица лежит частями, каждая — своя. Запрос по колонке партиций читает только нужные, а старый год уходит сразу, без долгого `DELETE`. Для запросов это та же одна таблица.

```php
$events = new Table('events', columns: [
    'id' => Column::bigInt()->identity()->primaryKey(),
    'at' => Column::timestamp()->primaryKey(),        // колонка партиций — часть каждого ключа
]);

$events->partitionByRange('at', [
    'y2025' => Range::of('2025-01-01', '2026-01-01'),  // с нижней границей, без верхней
    'y2026' => Range::of('2026-01-01', '2027-01-01'),
]);
$events->partitionByList('country', ['cis' => ['ru', 'by'], 'us' => ['us']]);
$events->partitionByHash('id', 4);                    // поровну
$db->execute(new CreateTable($events));
```

Добавить и убрать:

```php
new AlterTable($events, partitions: [
    'y2027' => Range::of('2027-01-01', '2028-01-01'),
    'y2025' => Partition::drop(),                     // со всеми строками
    'y2024' => Partition::detach(),                   // станет отдельной таблицей events_y2024
]);
```

В строке — слова PostgreSQL, но все партиции сказаны вместе с таблицей:

```sql
CREATE TABLE events (…) PARTITION BY RANGE (at) (
    PARTITION y2025 FOR VALUES FROM ('2025-01-01') TO ('2026-01-01'),
    PARTITION y2026 FOR VALUES FROM ('2026-01-01') TO (MAXVALUE)
);
… PARTITION BY LIST (country) (PARTITION cis FOR VALUES IN ('ru', 'by'))
… PARTITION BY HASH (id) PARTITIONS 4
ALTER TABLE events ADD PARTITION y2027 FOR VALUES FROM ('2027-01-01') TO ('2028-01-01'), DROP PARTITION y2025, DETACH PARTITION y2024
```

- Без границы — `null`: `Range::of('2026-01-01', null)`.
- Строка, для которой партиции нет, — ошибка. `Partition::rest()` — партиция для остальных, только PostgreSQL.
- Каждый ключ и уникальный индекс включает колонку партиций, иначе отказ: базы проверяют уникальность только внутри партиции.
- `$db->schema()->table('events')->getPartitioning()` — чем и как разложена. Сами партиции в списке таблиц не видны. Разложенная иначе (по выражению, по
  нескольким колонкам) читается как обычная таблица.
- Обычную таблицу партициями не сделать: создайте новую и перелейте строки (`InsertQuery` из запроса).

**PostgreSQL**: партиция — таблица `events_y2025`.

**MySQL**:

- Внешних ключей у такой таблицы нет — отказ. Временной она не бывает.
- Партиция начинается там, где кончается предыдущая: при создании — по порядку и без пропусков, добавляется только следующая за последней.
- Строку раньше первой партиции MySQL положил бы в первую; при создании мы ставим `CHECK`, и её не примут. **После удаления самой старой партиции** он остаётся прежним: строка за
  удалённый год ляжет в следующую по порядку, а не будет отвергнута, как в PostgreSQL. Сменить `CHECK` — переписать всю таблицу, поэтому мы этого не делаем.
- По `timestampTz()` — отказ: только `timestamp()`, `date()`, целые, строки.
- `CreateTableLike` в MySQL копирует и партиции, в PostgreSQL — нет.
