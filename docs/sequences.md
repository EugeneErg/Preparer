# Последовательности

Номера, которые выдаёт база: для документов, для ключей, общих на несколько таблиц. Ключу одной таблицы хватает `identity()`.

```php
$numbers = new Sequence('doc_numbers', start: 100, step: 5);
$db->execute(new CreateSequence($numbers));

$db->execute((new Rows())->insert($invoices, ['number' => $numbers->next()]));   // 100, 105, 110…
```

В строке — запись стандарта:

```php
Sql::statement('CREATE SEQUENCE doc_numbers START WITH 100 INCREMENT BY 5');
Sql::statement("INSERT INTO {$invoices} (number) VALUES (NEXT VALUE FOR {$numbers})");   // или NEXT VALUE FOR doc_numbers
Sql::statement('ALTER SEQUENCE doc_numbers RESTART WITH 1000');
Sql::statement('DROP SEQUENCE IF EXISTS doc_numbers');
```

- `start` и `step` нужны только `CreateSequence`. Уже созданной хватает имени: `new Sequence('doc_numbers')`. Без них — с 1 по 1; вниз
  (`step: -1`) — с −1.
- `new RestartSequence($numbers)` — снова с начала; `with: 1000` — с этого числа, один раз.
- `$db->schema()->sequences()` — последовательности схемы, кроме тех, что принадлежат колонкам `identity()`.

**Что обещано в обеих базах:**

- Число, выданное один раз, больше не выдаётся, и после `ROLLBACK` тоже. Поэтому номера уникальны, но **с пропусками**: для номеров, где пропуск
  запрещён законом, последовательность не подходит.
- Транзакции не ждут друг друга.
- Каждый `next()` — новое число. Два в одной строке — два разных (как в PostgreSQL; по стандарту было бы одно).

## MySQL

Последовательностей там нет. `CreateSequence` делает таблицу `doc_numbers_sequence`, которая считает номера своим `AUTO_INCREMENT` и строк не хранит,
и функцию `doc_numbers_next()`, которая берёт следующий. В списках таблиц и функций схемы их не видно. `LAST_INSERT_ID()` вашей вставки остаётся вашим.

- Нужно право `CREATE ROUTINE`, а при включённом двоичном журнале ещё и `SUPER` либо настройка сервера `log_bin_trust_function_creators`.
- Создание, `RESTART` и удаление — DDL: внутри транзакции отказ.
- `Column::…->default($numbers->next())` — только PostgreSQL: MySQL не берёт функцию базы в `DEFAULT`. Пишите `next()` во вставке.
- `WIDTH_BUCKET(NEXT VALUE FOR …)` и немногие другие функции там записываются через своё значение несколько раз и взяли бы несколько номеров. Это
  отказ: сначала возьмите номер, потом считайте из него.
