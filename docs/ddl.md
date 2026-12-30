# DDL: таблицы, представления, индексы, схемы

Одна схема на всё: таблица, описанная колонками, создаётся этой схемой (`CREATE TABLE`) и ею же типизирует запросы — `$users->email` это `StringType`, `$users->emial` — ошибка (во время выполнения и в PHPStan).

Правило то же, что в запросах: общее API для обеих баз; где диалект умеет иначе — повторяем тем, что у него есть; где повторить нельзя без смены смысла — отказ с кодом E15, а не тихая замена.

**Родной тип — всегда родной (Т1).** Решено 2026-12-20. Если у базы есть свой тип для того, что мы храним, —
библиотека создаёт колонку этим типом, а не эмуляцией: база может уже существовать, и её колонки этого типа должны
читаться и писаться без поломок. Поэтому каждый тип, который в базе родной, библиотека умеет и прочитать из
существующей схемы, и создать сама; эмуляция — только там, где родного типа у базы нет (`inet` в MySQL, диапазоны в
MySQL). Смысл в запросах при этом общий для обеих баз — родной тип в запросе приводится к нему, если ведёт себя иначе
(enum PostgreSQL сравнивается как текст, как `ENUM` MySQL). Отвергнуто: эмулировать и там, где родной тип есть
(`ENUM` PostgreSQL как `text` + CHECK) — ради одинакового хранения в обеих базах; существующие колонки родного типа
тогда не узнаются (`Raw`) и ломаются в запросах. Колонки, которые библиотека создавала эмуляцией до Т1, не
поддерживаются: библиотекой тогда ещё никто не пользовался.

**Один тип или разные (Т2).** Решено 2026-12-22. У базы есть тип, похожий на другой наш (`point` PostgreSQL и точка
PostGIS). Это **один** тип, только если один и тот же запрос понимают оба: без условий «если колонка такая, то…» и так,
что индекс колонки продолжает служить. Если нет — это **разные** типы, каждый с понятным именем; сведений друг в друга
они не прячут, а перевод — явный (`figure()`).

- Точки PostGIS с высотой, без неё и вперемешку в одной колонке — один тип: `ST_DWithin(at, …)` одинаков для всех и
  идёт по индексу (проверено).
- `point` PostgreSQL и точка PostGIS — разные: `ST_DWithin(point, …)` не существует, а приведение в запросе отключает
  родной индекс. Отсюда `Column::point()` и `Column::geometry('Point', …)`.
- `polygon` не хранит дыр, `path` бывает замкнутым, `lseg` — ровно две точки, `box` — вдоль осей, у `circle` и `line` фигур стандарта нет: отдельные
  `solidPolygon()`, `path()`, `segment()`, `box()`, `circle()`, `line()`.

Типа, которого у другой базы нет, это не отменяет: там его эмулируем (как диапазоны в MySQL). Поведение родного типа, где
оно мешает понимать «то же самое», дотягиваем: `=` у всех фигур — те же точки, хотя у `point` его нет, `path` сравнивает
число точек, а `box` — площади. Что не помещается в тип, — ошибка, а не тихая потеря.

Было решено иначе и отвергнуто: `geometry('Point', 0)` хранился в `point` (#56) — запрос приходилось выбирать по колонке.

Первое применение Т1 — `ENUM` в PostgreSQL. Тип колонки — `<таблица>_<колонка>` в схеме таблицы; создаётся до
`CREATE TABLE` / `ADD COLUMN`, удаляется после `DROP TABLE` / `DROP COLUMN`, переименовывается с таблицей и колонкой.
Новый список значений (`alterColumn`) — новый тип, колонка переводится на него по тексту значений, старый
удаляется: любые вставки и перестановки безопасны, а значение, которое есть в данных и пропало из списка, — ошибка
базы, данные не теряются. Свой enum базы (с любым именем) читается со своим именем и значениями. Регистронезависимый
`ENUM` остаётся `citext` + CHECK: родной enum PostgreSQL различает регистр.

Типы базы, которым нет нашего вида, но которые по сути целое или строка, читаются этим видом с опцией — именем
родного типа (`->native('oid')`): в запросах целое или строка, запись — приведением к нему, а таблица, прочитанная из
базы, создаётся снова с теми же типами. Сами такие колонки библиотека не создаёт: эти типы — для каталога базы, а не
для данных. Так читаются в PostgreSQL: `oid` (целое без знака, 4 байта), `"char"` (`char(1)`), `name`
(`varchar(63)`), `bpchar` (текст), `bit varying(n)` (строка из 0 и 1), `regclass` (имя таблицы), `pg_lsn`
(`16/B374D848`), `pg_snapshot`, `jsonpath`. Полнотекстовый поиск (`tsvector`/`tsquery`), геометрия и `xml` —
отдельно, у них свои операции.

## Колонки и ограничения

```php
$users = new Table('users', columns: [
    'id'         => Column::bigInt()->identity()->primaryKey(),
    'email'      => Column::varchar(255)->notNull()->unique(),
    'name'       => Column::text()->nullable(),       // NULL можно только так: колонки обязательны по умолчанию
    'balance'    => Column::decimal(12, 2)->notNull()->default(0),
    'active'     => Column::boolean()->notNull()->default(true),
    'created_at' => Column::timestamp()->notNull()->default(Sql::now()),
]);
$users->check($users->balance->greaterOrEquals(0));          // CHECK по колонкам этой таблицы
$users->unique(['name', 'email']);                            // составные ключи — на таблице
$orders = new Table('orders', 'shop', [
    'id'      => Column::bigInt()->identity()->primaryKey(),
    'user_id' => Column::bigInt()->notNull()->references($users->id, onDelete: ReferenceAction::Cascade),
]);
```

**Колонки обязательны (NOT NULL) по умолчанию**, как в построителях схем (Laravel и др.): NULL разрешает только `->nullable()`. В строковом синтаксисе SQL-привычка обратная, поэтому там `NULL` или `NOT NULL` надо написать явно (кроме `PRIMARY KEY` и identity) — иначе ошибка.

Таблица без `columns` — просто имя: её колонки неизвестного типа, значения приходят по ответу базы (см. «Чтение схемы»).
Выбирать и сравнивать их можно как есть, а то, чему нужен тип, без него — ошибка в PHP (E14), до запроса.
Тип называют там, где колонка читается или пишется, — тем же `Column`, которым колонки создают:

```php
$places = new Table('places');

$at = $places->column('at', Column::point());                   // PointType: x(), distance()…
$places->column('tags', Column::array(Column::text()))->at(1);
Sql::select("SELECT ST_X({$at}) AS x FROM {$places}");          // в строке — так же

(new Rows())->from($places)->update($places, [                  // при записи
    'at' => Column::point()->value(Point::of(1, 2)),
    'opts' => Column::set(['a', 'b'])->value(['b']),
]);
```

- Считается только тип: NOT NULL, ключи и DEFAULT тут ни на что не влияют.
- Верим на слово: если в базе колонка другого типа, скажет об этом база. Лишнего запроса ради проверки нет.
- У описанной таблицы тип уже известен; назвать другой — ошибка в PHP, кроме уточнения: в `geometry` лежит что угодно, и
  `$t->column('shape', Column::geometry('Point', 4326, Dimension::XYZ))` говорит, что именно тут.
- `value()` нужен, когда по значению PHP тип колонки не понять: точка — это `point` или `geometry` PostGIS,
  `['b']` — множество или массив, `Range::of(1, 5)` — `int4range` или `int8range`. Строки, числа, JSON
  пишутся и без него.
- **Дата PHP и колонка неизвестного типа — ошибка** (E14), и при записи, и в сравнении: колонке с часовым поясом нужен
  момент, без пояса — время на часах, и `00:00+03` тихо стало бы `00:00+00`. Скажите, какая она:
  `Column::timestampTz()->value($date)`, `$t->column('at', Column::timestamp())`; `getDateTime('at')` — без пояса.
  Дата текстом (`'2026-01-01 00:00'`) идёт как написана.
- `value()` стоит только в `set()` у INSERT и UPDATE.
- `getString('x')`, `getInteger('x')`… — короткая запись для простых типов.

Тип колонки — **вид и опции**. Вид — то, как значение ведёт себя в запросах; опции — уточнения. Опции,
меняющие поведение (регистр, ударения, знак, часовой пояс), делаются одинаковыми в обеих базах или дают
E15. Опции, которые только ограничивают (байты, длина, доли секунды), берут ближайший тип базы и, где он
шире, CHECK с именем `<таблица>_<колонка>_type` — при чтении схемы он снова становится опцией типа.

| Колонка | PostgreSQL | MySQL 8.0 | В запросах и PHP |
|---|---|---|---|
| `integer(bytes: 1\|2\|3\|4\|8, unsigned)`; `smallInt`, `bigInt` | smallint / integer / bigint (+ CHECK границ; беззнаковое 8 байт — numeric(20, 0)) | TINYINT … BIGINT [UNSIGNED] | `int` (беззнаковое 8 байт — строка) |
| `decimal(p, s)` | numeric(p, s) | DECIMAL(p, s) | строка |
| `float(bytes: 4\|8)`; `real`, `double` | real / double precision | FLOAT / DOUBLE | `float` |
| `string(n)`, `string(n, fixed: true)`, `string()`; `varchar`, `char`, `text` | varchar(n) / char(n) / text | VARCHAR(n) / CHAR(n) / LONGTEXT | строка |
| `string(bytes: 65535)` | text + CHECK octet_length | TINYTEXT / TEXT / MEDIUMTEXT (+ CHECK между размерами) | строка |
| `->caseInsensitive()`, `->accentInsensitive()` | citext (нужно расширение citext); без ударений — E15 | COLLATE …_as_ci / …_ai_ci | `'a' = 'A'` в обеих |
| `boolean` | boolean | BOOLEAN | `bool` |
| `date`, `dateTime(timeZone, fraction: 0…6)`; `timestamp`, `timestampTz` | date / timestamp[(f)] / timestamptz | DATE / DATETIME(f) / TIMESTAMP(f) | `DateTimeImmutable`, микросекунды по умолчанию |
| `time(fraction, timeZone)` | time / time with time zone | TIME; с поясом — E15 | строка `10:30:00`, дробь без нулей в конце (docs/functions.md, Times of day) |
| `year` | smallint + CHECK (0, 1901…2155) | YEAR | `int` |
| `enum(['low', 'mid', 'high'])`, `enum(Status::class)` (docs/enums.md) | свой тип `<таблица>_<колонка>` (`CREATE TYPE … AS ENUM`, Т1); регистронезависимый — citext + CHECK IN | ENUM(…) | строка; сортируется по списку, сравнивается как текст (как в MySQL): `= 'нет такого'` — ложь, не ошибка |
| `months()`, `duration()` | interval year to month / interval day to second(6) | INT месяцев / BIGINT микросекунд + CHECK | `DateInterval` (docs/functions.md, Intervals) |
| `array(Column::…, max: n)` | `T[]` + CHECK (одно измерение, ≤ n) | JSON + CHECK `JSON_SCHEMA_VALID` | PHP list (docs/arrays.md) |
| `multirange(Column::…)` | `int4multirange`/…/`tstzmultirange` | JSON + CHECK `JSON_SCHEMA_VALID` | `MultiRange` (docs/ranges.md) |
| `inet()`, `cidr()` | `inet`, `cidr` | VARBINARY(17) + CHECK | `Inet` (docs/inet.md) |
| `set(['a', 'b'])` | `<таблица>_<колонка>[]` (массив своего enum) | SET(…) | `list<string>` (docs/set.md) |
| `range(Column::…)` | `int4range`/`int8range`/`numrange`/`daterange`/`tsrange`/`tstzrange` | JSON + CHECK `JSON_SCHEMA_VALID` | `Range` (docs/ranges.md) |
| `array(Column::array(…))` | jsonb + CHECK (уровни, листья, длины, тип) | JSON + CHECK по вложенной схеме | список списков |
| `interval()` | interval | VARCHAR(48) `'<месяцы> <секунды.микро>'` + CHECK | `DateInterval` из месяцев и времени (docs/intervals.md) |
| `json([…члены])`, `json(verbatim: true)` | jsonb / json | JSON / LONGTEXT + CHECK JSON_VALID | строка; в запросах — JSON (docs/functions.md) |
| `uuid` | uuid | CHAR(36) …_as_ci | строка |
| `bytes(n)`, `bytes(n, fixed: true)`, `bytes()`; `binary` | bytea (+ CHECK длины) | VARBINARY(n) / BINARY(n) / LONGBLOB; 255, 65535, 16777215 — TINY/BLOB/MEDIUMBLOB | строка (docs/bytes.md) |
| `bits(n ≤ 64)` | bit(n), читается как bigint | BIT(n), читается как число | `int` |
| `money` | money, читается как numeric (текст money зависит от локали сервера) | DECIMAL(19, 2) | строка |
| `macaddr` | macaddr | CHAR(17) + CHECK; любая запись PostgreSQL приводится к 08:00:2b:01:02:03 | строка |
| `macaddr(8)` | macaddr8 | CHAR(23) + CHECK; адрес из 6 байт получает ff:fe в середине (EUI-64), как в PostgreSQL | строка |
| `textVector(язык, [колонки])` | tsvector (из колонок — `GENERATED ALWAYS AS … STORED`) | E15 | `TextVector` (docs/search.md) |
| `Column::of(ColumnType::raw('type', SqlType))` | как написано | как написано | по `SqlType` |

**Строки по умолчанию различают регистр и ударения в обеих базах**, как PHP (`===`) и PostgreSQL: MySQL
получает `COLLATE utf8mb4_0900_as_cs`. Другие умолчания — шаблоном, там, где описываются таблицы (а не в
подключении — тогда одна и та же `Table` создавала бы разные таблицы):

```php
$c = ColumnTemplate::default()->caseInsensitive();       // как MySQL по умолчанию
new Table('users', columns: ['email' => $c->string(255)->unique()]);
```

`identity()` — `GENERATED BY DEFAULT AS IDENTITY` / `AUTO_INCREMENT`. Значение по умолчанию — литерал (пишется в текст, экранируется диалектом) или выражение (`Sql::now()`); MySQL требует скобки вокруг выражений для TEXT/JSON/BLOB — они ставятся сами.

Имена ограничений, если не заданы, — по соглашению PostgreSQL, одинаково в обеих базах, чтобы `dropConstraint(Constraint::unique(['email']))` нашёл то же имя: `users_pkey`, `users_email_key`, `orders_user_id_fkey`, `users_email_check` у правила колонки, `users_<md5>_check` у условия таблицы.

## Правило колонки, свой тип

```php
$email = Column::varchar(255)->check(fn ($v) => $v->like('%@%'));

new Table('users', columns: ['email' => $email]);                 // CONSTRAINT users_email_check CHECK (email LIKE '%@%')
new Table('leads', columns: ['email' => $email->nullable()]);
```

Колонка в переменной — свой тип: сколько угодно таблиц, в обеих базах. Домена (`CREATE DOMAIN`) нет: в MySQL его не существует, а это то же самое.

- `NULL` правило пропускает, обязательность — `notNull()`. Два `->check()` — верны должны быть оба.
- Поменять: `Column::keep()->check(…)`, `Column::varchar(100)->check(…)->change()` — новое вместо старого. Убрать: `Column::keep()->withoutCheck()`.
  `change()` без `->check()` правило не трогает, как и ключи.
- Правило поменялось — его меняют в каждой таблице. Строки, которым оно не подходит, — ошибка базы.
- У таблицы без описания тип значения неизвестен: сравнить можно, а для `like()` и прочего — `$t->getString('email')->like(…)`.
- В строке — `CHECK (…)` у колонки, имя то же. Чтение схемы возвращает правило среди ограничений таблицы.
- Правило сразу для нескольких колонок — у таблицы: `$t->check($t->from->less($t->to))`.

## Проверка ключа в конце транзакции

```php
'user_id' => Column::bigInt()->references($users->id)->deferrable(),   // REFERENCES users (id) DEFERRABLE INITIALLY DEFERRED
'place'   => Column::integer()->unique()->deferrable(),
$orders->unique(['user_id', 'place'], deferrable: true);
$orders->addConstraint(Constraint::primaryKey(['id'])->deferrable());
```

Ключ проверяется при `COMMIT`: можно вставить заказ раньше его пользователя, поменять местами два уникальных значения одним `UPDATE`. Не сошлось — ошибка на `COMMIT`.

- `->deferrable(immediate: true)` — сразу, пока транзакция не скажет иначе: `new SetConstraints(deferred: true)`, `SET CONSTRAINTS ALL DEFERRED`
  (или по именам, `names: ['orders_user_id_fkey']`).
- У колонки несколько ключей — ошибка: какой из них, говорят у таблицы.
- Отложенный ключ не годится для `ON CONFLICT` и для ссылки на него из другой таблицы: так устроен PostgreSQL.
- **MySQL — отказ.** Он проверяет каждую строку сразу; если проверку выключить (`foreign_key_checks = 0`), он к этим строкам уже не вернётся, и битая ссылка останется.

## Запрет пересечений

Одну комнату нельзя занять дважды на то же время:

```php
$bookings = new Table('bookings', columns: ['room' => Column::integer(), 'during' => Column::range(Column::timestamp()), 'cancelled' => Column::boolean()]);
$bookings->unique(['room'], withoutOverlaps: 'during', where: $bookings->cancelled->not());
```
```sql
UNIQUE (room, during WITHOUT OVERLAPS) WHERE (NOT cancelled)
```

- `withoutOverlaps:` — колонка диапазона или нескольких диапазонов (docs/ranges.md). `unique([], withoutOverlaps: 'days')` — никаких двух строк.
- `where:` — только среди строк, для которых условие верно: отменённые брони не мешают. В стандарте такого нет, взято у `EXCLUDE` PostgreSQL.
- Соседние `[10, 12)` и `[12, 14)` не пересекаются. `NULL` и пустой диапазон не мешают никому.
- Это `Constraint::withoutOverlaps(['room'], 'during')`: добавить и убрать — `addConstraint()`, `dropConstraint()`, в строке — по имени. В таблице, где
  пересечения уже есть, — ошибка, и ничего не меняется.

**PostgreSQL** — `EXCLUDE USING gist`. Когда есть колонки, кроме диапазона, нужно расширение: `CREATE EXTENSION btree_gist`.

**MySQL** — четыре триггера и таблица замков `preparer_locks`, общая на схему; в списке таблиц её не видно.

- Кто пишет бронь комнаты, держит замок этой комнаты до конца своей транзакции, и другие с этой же комнатой ждут, даже если время другое: PostgreSQL ждёт только при
  настоящем пересечении. Поэтому транзакции с бронями — короткие.
- Одна транзакция пишет брони нескольких комнат, другая — тех же в другом порядке: возможна взаимная блокировка (ошибка 1213, SQLSTATE 40001). Повторите транзакцию
  или пишите комнаты в одном порядке.
- Ошибка — та же, что в PostgreSQL: SQLSTATE 23P01, в тексте имя ограничения.
- Сравнивается с бронями той же комнаты, по индексу: их тысячи — вставка медленнее. Без колонок — со всей таблицей.
- Нужны право `TRIGGER`, а при включённом двоичном журнале ещё и `SUPER` либо `log_bin_trust_function_creators`.
- Переименовать или удалить колонку из ограничения — отказ: уберите его, измените колонку, верните. `CreateTableLike` его не копирует. У временной таблицы — отказ.

## Временные таблицы

Видны только своему соединению и исчезают вместе с ним:

```php
$found = new Table('found', columns: ['id' => Column::integer()->primaryKey()]);
$db->execute(new CreateTable($found, temporary: true));
$db->execute(new DropTable([$found], temporary: true));     // только временную, общую с тем же именем не тронет
```

- `temporary: true` есть и у `CreateTableAs`, `CreateTableLike`. В строке: `CREATE TEMPORARY TABLE …`, `DROP TEMPORARY TABLE [IF EXISTS] …`.
- Временная таблица закрывает собой общую с тем же именем, пока жива.
- Создать и удалить её можно внутри транзакции в обеих базах. После `ROLLBACK` в PostgreSQL созданной таблицы нет, в MySQL она остаётся.
- `onCommit: OnCommit::Drop` (`ON COMMIT DROP`) — удалить в конце транзакции, `OnCommit::DeleteRows` — очищать. Только PostgreSQL; в MySQL отказ. Вне
  транзакции таблица с `ON COMMIT DROP` исчезает сразу после создания.
- `$db->schema()` их не показывает. Поэтому для `RETURNING` в MySQL опишите её колонки: прочесть ключ неоткуда.
- MySQL не читает временную таблицу дважды в одном запросе (`Can't reopen table`): соединить её саму с собой нельзя, и `MERGE` в неё со вставкой тоже.
- `AlterTable`, `TruncateTable`, индексы отдельной командой в MySQL завершают транзакцию и для временной таблицы: внутри неё — отказ.

## Чтение схемы

```php
$db->schema()->tables();          // таблицы текущей схемы
$db->schema()->schemas();         // схемы (базы MySQL)
$users = $db->schema()->table('users');   // Table — колонки, ключи, CHECK; null, если таблицы нет
```

```php
$db->schema()->indexes('users');  // CreateIndex — или RawDdl, где объекты индекс не держат
$db->schema()->views();           // имена представлений (и материализованных)
$db->schema()->view('active');    // View: типы колонок как в базе, запрос — наш или текст базы
```

Индексы — те, что не ключи и не ограничения (их читает `table()`). Части по колонкам и выражениям,
`DESC`, частичный индекс (`WHERE`, PostgreSQL), полнотекстовый (docs/search.md). `INCLUDE` и `gin()` тоже.
Остальные GIN/GiST, FULLTEXT/SPATIAL и префиксы объекты не держат: такой индекс читается как `RawDdl` — DDL этой базы как она его пишет; в той же базе он создаётся
снова как был, в другой — E15. Представление читается с колонками, типизированными по базе, и годится
источником запросов; его текст разбирается нашим синтаксисом (MySQL — без имени своей базы перед
таблицами), а не разобранный остаётся сырым SQL этой базы.

Что спросить у базы и как понять ответ — дело диалекта; собирает `Table` общий код. Таблица, созданная из
объектов, читается обратно в такую же (проверено на обеих базах). CHECK и DEFAULT становятся нашими
выражениями — и `'a'::character varying`, и `x = ANY (ARRAY[…])` PostgreSQL; то, что синтаксис не берёт,
остаётся сырым SQL этой базы (в другой — E15).

Значения колонок таблицы, которая не описана (`new Table('users')`), типизируются по тому, что база
говорит о колонках в своём ответе (`getColumnMeta`) — без отдельного запроса. Где ответ говорит мало
(BLOB, BIT в MySQL, массивы PostgreSQL), значение приходит как его отдал драйвер. Операции, которым нужен
тип (`plus(interval)` и т. п.), требуют объявить его: в описании таблицы или `$users->column('x', Column::…)`.

## Вычисляемые колонки

Значение считает база из других колонок строки — `GENERATED ALWAYS AS (…)` стандарта:

```php
'total' => Column::decimal(10, 2)->generated(fn (Table $t) => $t->getNumeric('price')->times($t->getNumeric('amount'))),
'full'  => Column::text()->generated(fn (Table $t) => …, stored: false),   // считать при чтении
```
```sql
total numeric(10, 2) GENERATED ALWAYS AS (price * amount) STORED NOT NULL
```

- **Хранить или считать при чтении** — опция: `stored: true` (по умолчанию, `STORED`) работает в обеих базах, `stored: false`
  (`VIRTUAL`) — в MySQL и в PostgreSQL с 18-й версии, в старых — E15. Строкой `STORED` или `VIRTUAL` пишется всегда:
  умолчания у баз разные.
- **Писать в неё нельзя**: `set()` у INSERT, UPDATE и upsert — ошибка в PHP. DEFAULT и identity с ней не сочетаются.
- **Из схемы** читается с выражением: таблица создаётся такой же. Выражение, которое мы не разбираем, остаётся
  сырым SQL этой базы (в другой — E15).
- **PostgreSQL** требует неизменяемого выражения: `now()` или текст в дату он не примет. Enum выбирается перебором
  значений: `text::enum` он тоже считает изменяемым.
- **ALTER**: добавить, сменить тип, сделать обычной — в обеих. Сделать обычную вычисляемой умеет только MySQL, сменить
  выражение — MySQL и PostgreSQL с 17-й версии; иначе E15: удалите колонку и добавьте заново.

## Операторы

| Класс | Что делает |
|---|---|
| `CreateTable($table, ifNotExists)` | колонки, ключи, FK, CHECK |
| `CreateTableAs($table, $query, ifNotExists)` | таблица из запроса; значения запроса пишутся в текст литералами |
| `AlterTable($table, $columns)` | колонки массивом (ниже); `addConstraint`, `dropConstraint` |
| `RenameTable`, `TruncateTable`, `DropTable` | `DropTable` берёт несколько таблиц сразу |
| `CreateIndex($name, $table, [$users->email->lower(), new Order($users->created->expression, true)], unique, where: …)`, `DropIndex` | индекс по колонкам и выражениям, `DESC`; частичный (`where`) — PostgreSQL; `fulltext: true` — полнотекстовый (docs/search.md) |
| `CreateView(new View('name', $query, materialized: …), orReplace)`, `DropView`, `RefreshMaterializedView`; `RawDdl` — DDL одной базы, прочитанный из неё | представление — источник: `from($view)`, `$view->email` |
| `CreateSchema`, `DropSchema` | схема PG / база MySQL |
| `CreateDatabase`, `DropDatabase` | база |
| `CreateTableLike` | пустая таблица, как другая |

Всё компилируется тем же `compile()` и выполняется `Connection::execute()`.

## Изменение таблицы

Колонки — массивом, как при создании: новая описывается так же, для остальных сказано, что с ними делать.

```php
new AlterTable($users, [
    'phone' => Column::varchar(20)->nullable(),       // новая
    'email' => Column::varchar(100)->change(),        // станет ровно такой: NOT NULL, без DEFAULT
    'total' => Column::keep()->notNull()->default(5), // меняется только названное, остальное остаётся
    'name'  => Column::rename('full_name'),           // можно и ->notNull() дальше
    'fax'   => Column::drop(),
    'note'  => Column::text()->after('email'),        // место: только MySQL
]);
```

- Удаление — `Column::drop()`, а не `null`: `null` в массиве легко получить случайно, а данные не вернуть.
- Старые значения сами не превращаются — `using:` говорит, как:

  ```php
  'age'   => Column::integer()->change(using: fn (StringType $old) => $old->replace(' лет', '')->toInteger()),
  'price' => Column::keep()->type(ColumnType::decimal(10, 2), using: fn (NumericType $old) => $old->divide(100)),
  ```

  В строке — `ALTER COLUMN age SET DATA TYPE integer USING …`. Значение не превратилось — ошибка, и ничего не изменилось. Индексы, ключи, правила, место и
  комментарий колонки остаются. В MySQL такого нет: рядом считается вторая колонка и встаёт на место первой, поэтому нужны `Connection` и время на копию таблицы. Записанное тем временем
  не теряется. Колонка с внешним ключом — отказ.
- `change()`, `keep()`, `rename()`, `drop()` возвращают не `Column`, поэтому в `new Table()` их не поставить.
- Переименовать колонку и сразу добавить новую с её старым именем — два `AlterTable`: ключ один.
- Переименование вместе с другим изменением той же колонки в MySQL — один оператор, `CHANGE COLUMN a b …`; два — только если просто
  собрать запрос (`compile()`) без базы и без описания таблицы.

**Комментарии.** Хранятся в базе рядом с таблицей и колонкой:

```php
$goods = (new Table('goods', columns: ['price' => Column::decimal(10, 2)->comment('С НДС')]))->comment('Товары');
new AlterTable($goods, ['price' => Column::keep()->comment('Без НДС')], comment: 'Товары магазина');
```

- Пустой текст убирает комментарий. Остальные изменения колонки его сохраняют; `change()` без `->comment()` убирает: колонка станет ровно такой.
- В строке: `COMMENT ON TABLE goods IS '…'`, `COMMENT ON COLUMN goods.price IS '…'` (`IS NULL` — убрать).
- Чтение схемы возвращает их: `$table->getComment()`, `$table->getColumns()['price']->comment`.
- MySQL хранит их в определении: у таблицы до 2048 знаков, у колонки до 1024. В PostgreSQL это отдельные операторы после `CREATE TABLE`; при
  `ifNotExists: true` они меняют комментарии и у таблицы, которая уже была.

**Место колонки.** `->after('email')`, `->first()`.

| | MySQL | PostgreSQL |
|---|---|---|
| `new Table()`, создание | по порядку | по порядку |
| `AlterTable` | `AFTER`, `FIRST` | отказ, E15 |

В PostgreSQL новая колонка всегда последняя, и передвинуть её нельзя: осталось бы создать таблицу заново и переписать все
строки, закрыв её на это время (миллион строк — около 2 с против 0,6 мс у добавления в конец), вместе с внешними ключами,
представлениями и правами. Молча так не делаем. На запросы место не влияет: колонки в них названы.

## Индексы

Массивом, вместе с таблицей или её изменением. Ключ — короткое имя, в базе индекс называется `<таблица>_<ключ>_idx`:

```php
$users = new Table('users', columns: […], indexes: [
    'phone'  => Index::on('phone', 'created'),                          // users_phone_idx
    'email'  => Index::on(fn (Table $t) => $t->email->lower())->unique(), // по выражению — функцией
    'last'   => Index::on(fn (Table $t) => new Order($t->created->expression, true)),
    'bio'    => Index::on('bio')->fulltext(),                           // docs/search.md; ->spatial() — docs/geometry.md
    'live'   => Index::on('email')->where(fn (Table $t) => $t->active), // PostgreSQL
    'ix_old' => Index::on('fax')->exact(),                              // имя как есть: ix_old
]);

new AlterTable($users, [], indexes: [
    'age'    => Index::on('age'),               // новый
    'phone'  => Index::on('age')->change(),     // другой под тем же именем
    'email'  => Index::rename('mail'),          // users_mail_idx
    'last'   => Index::drop(),
    'ix_old' => Index::rename('fax')->exact(),  // из своего имени в наше: users_fax_idx
]);
```

**Почему имя дописывается.** В PostgreSQL имя индекса одно на всю схему, вместе с таблицами: `phone` на `users` и на `orders` сразу быть не
может, а в MySQL может. С таблицей в имени это работает везде одинаково.

- `->exact()` — ключ и есть имя в базе: для индексов, которые уже есть и названы иначе. Подходит всем: `Index::on(…)`, `Index::rename(…)`,
  `Index::drop()`. Новое имя как есть — `Index::rename('fax', exact: true)`.
- `RenameTable` переименовывает индексы, описанные в таблице, вместе с ней; остальные сохраняют прежние имена.
- Имя длиннее 63 байт — ошибка: PostgreSQL молча обрезал бы его.

В строке: `CREATE TABLE t (…, INDEX n (a, b DESC), UNIQUE INDEX n (LOWER(a)))`, `ALTER TABLE t ADD [UNIQUE] INDEX n (a), DROP INDEX n, RENAME INDEX a TO b`. Это SQL: имена здесь — как написаны.

**Лишние колонки в индексе.** Запрос, которому хватает их и колонок индекса, не ходит за ними в таблицу:

```php
Index::on('user_id')->include('total', 'status')          // CREATE INDEX … (user_id) INCLUDE (total, status)
```

В MySQL они встают последними в самом индексе: работает так же, и читаются обратно как обычные его колонки. Для уникального — отказ: там они стали бы частью ключа.

**Поиск внутри массива и JSON.**

```php
Index::on('tags')->gin()                                  // CREATE INDEX … USING gin (tags)
```

- По нему находят условия `has()`, `contains()`, `overlaps()` массива (`'a' = ANY (tags)`, `tags @> ARRAY['a']`, `&&`) — в `WHERE` и `ON`, в том числе внутри `AND` и `OR`. Под `NOT` индекс не помогает.
- JSON — `contains()` (`data @> …`), PostgreSQL.
- Индекс делается по тому, как условия читают колонку: `varchar(20)[]` — как `text[]`, `integer[]` — как `bigint[]`. Если вы сделали его руками по самой такой колонке, условия его не возьмут; по `text[]` и `bigint[]` возьмут.
- MySQL: один массив целых или строк известной длины, `Column::array(Column::varchar(20))`; остальное и JSON целиком — отказ. Массив с `NULL` внутри или с целым числом
  вне типа такая колонка уже не примет.

**Равны ли `NULL`.** В уникальном ключе их может быть сколько угодно: каждый `NULL` считается другим. Чтобы второй был повтором:

```php
Index::on('email')->unique(nullsEqual: true)              // CREATE UNIQUE INDEX … (email) NULLS NOT DISTINCT
Column::integer()->nullable()->unique(nullsEqual: true)   // a integer NULL UNIQUE NULLS NOT DISTINCT
$t->unique(['a', 'b'], nullsEqual: true)                  // UNIQUE NULLS NOT DISTINCT (a, b)
```

PostgreSQL с версии 15; в старых и в MySQL этого нет — E15.

- Индексы видят колонки такими, какими они станут: новые и под новыми именами.
- В MySQL всё это один `CREATE TABLE` или `ALTER TABLE`; в PostgreSQL — несколько операторов, `Connection` выполняет их в одной транзакции.
  Не создался индекс — в обеих базах не появится и колонка из того же изменения.
- MySQL не переименует колонку, по которой есть индекс по выражению: ошибка базы, такой индекс сначала удаляют.
- Отдельным оператором индекс создаёт `CreateIndex` — он нужен для `CONCURRENTLY`.
- `$db->schema()->table()` индексы не читает, их даёт `$db->schema()->indexes('users')`.

## Транзакции и сбой посередине

```php
$db->isTransactional($statement)   // можно ли внутри транзакции, и отменит ли она его
$db->isAtomic($statement)          // после ошибки ничего не остаётся, можно повторить
$db->family()                      // 'postgres' или 'mysql'
```

| | PostgreSQL | MySQL |
|---|---|---|
| таблицы, индексы, права | отменяются с транзакцией | закрепляют открытую транзакцию |
| `CREATE INDEX CONCURRENTLY` | не в транзакции; остаток после сбоя убирает `Connection` | как любой индекс |
| `CREATE / DROP DATABASE` | не в транзакции | как всё остальное |
| оператор, который у нас пишется несколькими | `Connection` выполняет в транзакции | может остановиться на середине |

- MySQL при первом же DDL молча закрепляет всё, что было в транзакции до него, и откат уже ничего не отменит. Поэтому `execute()` внутри
  открытой транзакции в MySQL такой оператор не выполняет, а даёт ошибку.
- `CREATE INDEX CONCURRENTLY` при сбое оставляет негодный индекс (`pg_index.indisvalid = false`): запросам не служит, имя занимает.
  `Connection` его убирает: сразу после ошибки, а если оборвалась связь — перед следующей попыткой. Индекс, который в эту минуту строит кто-то
  другой, и годный с тем же именем не трогает. Поэтому миграцию можно просто запустить снова.
- `schema()->indexes()` негодных не показывает, имена даёт `schema()->brokenIndexes('orders')`; тот, что ещё строится, там тоже есть.

## Различия диалектов

Повторяется:
- PG не умеет `RENAME COLUMN` вместе с другими изменениями в одном `ALTER TABLE` — оператор режется на несколько; `CompiledQuery::statements()` отдаёт их списком, `Connection` выполняет в одной транзакции (DDL в PG транзакционный).
- `->change()` в PG — по частям (`TYPE`, `SET/DROP NOT NULL`, `SET/DROP DEFAULT`), в MySQL — `MODIFY COLUMN` целиком. В обоих случаях итог — колонка ровно как описана.
- Одно изменение колонки, `ALTER COLUMN c SET NOT NULL` (`Column::keep()->notNull()`). PG меняет его само. MySQL сама меняет только `DEFAULT`, остальное — переписыванием колонки целиком, и всё, что в нём не сказано, пропадает. Поэтому `Connection` сначала читает `SHOW CREATE TABLE` и повторяет колонку как есть — с комментарием, сравнением строк, `ON UPDATE`, — поменяв одно. Без базы, одним `compile()`, нужна описанная таблица, иначе E15.
- Смена типа забирает с собой то, что держало старый: проверку `<таблица>_<колонка>_type`, а в PG и тип-перечисление; таблицу, которая не описана, `Connection` для этого читает из базы.
- `TRUNCATE` нескольких таблиц: в PG один оператор, в MySQL по одному на таблицу. На таблицу, на которую ссылаются внешним ключом, MySQL ответит ошибкой, даже если ссылающаяся опустошается рядом.
- `CREATE TABLE … WITH NO DATA` в MySQL — `LIMIT 0`; `LIKE … INCLUDING ALL` — её `LIKE`. Просто `LIKE users` (без ключей и значений по умолчанию) у нас нет: в MySQL такой копии нет.
- `CREATE INDEX CONCURRENTLY` в MySQL — `LOCK = NONE`: таблицу не запирают, а если такой индекс (полнотекстовый, пространственный) так не построить, MySQL откажет. В PG — вне транзакции.
- `CREATE DATABASE` в MySQL то же, что `CREATE SCHEMA`; в PG — вне транзакции.
- `DROP INDEX` в MySQL требует таблицу, `DROP CONSTRAINT` для уникального ключа — `DROP INDEX`.
- `RENAME TO` в MySQL получает схему явно, иначе таблица переедет в текущую базу.

Отказ, E15 (MySQL):
- `CASCADE` у `DROP TABLE`/`DROP VIEW`; `DROP SCHEMA` без `cascade: true` — MySQL удаляет базу вместе со всем, а PG без CASCADE отказал бы;
- `TRUNCATE` без сброса счётчика — MySQL сбрасывает всегда;
- `DROP INDEX IF EXISTS`; частичные индексы (`WHERE`); материализованные представления; `CHECK` до 8.0.16; `DROP CONSTRAINT` по имени до 8.0.19; `ON DELETE SET DEFAULT`;
- ключ или индекс по TEXT/JSON/BLOB (в том числе выражение над ними) — MySQL требует длину префикса, а префикс меняет смысл уникальности.

E16 — параметр в DDL: базы не принимают параметры в определениях, значения пишутся литералами; пользовательский `:name` здесь — ошибка.

## Дальше

Запросы: WITH/рекурсивные, UPSERT, оконные функции, INTERSECT/EXCEPT, блокировки, транзакции. Права: роли, пользователи, GRANT/REVOKE.
