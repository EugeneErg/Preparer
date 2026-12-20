# Диапазоны

Решено 2026-12-20. В стандарте SQL диапазонов нет (периоды SQL:2011 — две колонки, не тип). Основа —
диапазоны PostgreSQL: их типы, их запись границ, их приведение. MySQL — эмуляция тем же смыслом в одной
JSON-колонке.

**Сделано** (шаг 1): типы, хранение, чтение схемы, PHP-значения, `@>`, `<@`, `&&`, концы, признаки, равенство,
сортировка — объектами и строкой. **Шаг 2**: `<<`, `>>`, `-|-`, `+`, `*`, `-` (разрыв — ошибка), возможно `&<`/`&>`.
Позже: мультидиапазоны, периоды SQL:2011 поверх диапазонов.

## 1. Типы

| Элемент | PostgreSQL | MySQL |
|---|---|---|
| целые до 4 байт | `int4range` | JSON + CHECK `JSON_SCHEMA_VALID` |
| `bigint` | `int8range` | то же |
| `decimal(p,s)` | `numrange` (концы `numeric(p,s)`) | то же |
| `date` | `daterange` | то же |
| `timestamp` | `tsrange` | то же |
| `timestamptz` | `tstzrange` | то же, концы — моменты в UTC, как в массивах |

Объекты: `Column::range(Column::integer())` (тип концов для PHPStan берётся из колонки: `$t->span->lower()` —
`NumericType`), `ColumnType::rangeOf(ColumnType::date())`. Строкой в `CREATE TABLE` — имена PostgreSQL:
`r int4range NULL`.

MySQL хранит `{"lower": 1, "upper": 4, "bounds": "[)"}` или `"empty"`; схема в CHECK несёт `$comment`
`range of <тип>`, по которому колонка читается обратно.

## 2. Значения

`Range::of($lower, $upper, Bounds::ClosedOpen)`, `Range::empty()`. Границы — enum `Bounds` с записью
PostgreSQL: `ClosedOpen` `[)`, `Closed` `[]`, `Open` `()`, `OpenClosed` `(]`. Бесконечный конец — `null`, он
всегда исключён. Пустой диапазон границ не имеет.

Дискретные диапазоны (целые, даты) приводятся к `[)`, как делает PostgreSQL: `[1,3]` → `[1,4)`, `[3,3)` →
пусто. Обе базы возвращают одно и то же. Нижний конец больше верхнего — ошибка базы.

Читается обратно как `Range`; концы — int, строка десятичного, `DateTimeImmutable`.

## 3. Операции

| Объект | Строка | Смысл |
|---|---|---|
| `RangeType::make($a, $b, Bounds)` | `int4range(a, b, '[]')`, `numrange`, `daterange`, `tsrange`, `tstzrange` | диапазон |
| `->contains($x)` | `r @> x` | содержит элемент или диапазон |
| `->within($r)` | `r <@ s` | лежит внутри |
| `->overlaps($r)` | `r && s` | пересекаются |
| `->equals($r)` | `r = s` | равны (после приведения) |
| `->lower()`, `->upper()` | `lower(r)`, `upper(r)` | концы; NULL у бесконечного и пустого |
| `->lowerIn()`, `->upperIn()` | `lower_inc`, `upper_inc` | конец включён |
| `->lowerEndless()`, `->upperEndless()` | `lower_inf`, `upper_inf` | конец бесконечен |
| `->isEmpty()` | `isempty(r)` | пуст |

Сортировка как в PostgreSQL: пустой первым, затем по нижнему концу (бесконечный — первым), затем по верхнему.

В строке `lower`/`upper` от строки — по-прежнему `LOWER`/`UPPER`; `<@` у массивов — ошибка с подсказкой
написать `b @> a`.
