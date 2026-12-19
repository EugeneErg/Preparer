# Functions and aggregates

Every function means the same in PostgreSQL and in MySQL. Where a database spells it differently or
behaves differently, the compiler writes what keeps the meaning; where nothing keeps it, the function is
refused (E15) or not offered at all. Each is checked on both databases (tests/Integration/*FunctionsTest).

Objects and the string syntax give the same SQL:

```php
$q = (new SelectQuery())->from($orders);
$q->groupBy($orders->status)->select([
    'status' => $orders->status,
    'items'  => $q->stringAgg($orders->code, ', ', [[$orders->id, true]]),
    'big'    => $q->count(filter: $orders->total->greater(100)),
]);

Sql::select("SELECT status, string_agg(code, ', ' ORDER BY id DESC) AS items,
    count(*) FILTER (WHERE total > 100) AS big FROM orders GROUP BY status");
```

## Numbers

| Object | String | Note |
|---|---|---|
| `->round()`, `->round(2)` | `round(x)`, `round(x, 2)` | halves away from zero in both (PostgreSQL rounds a double to even: it is rounded as numeric) |
| `->abs()`, `->floor()`, `->ceil()`, `->sign()`, `->sqrt()` | `abs`, `floor`, `ceil` / `ceiling`, `sign`, `sqrt` | |
| `->mod(3)`, `->power(2)` | `mod(x, 3)`, `power(x, 2)` / `pow` | the remainder has the sign of x |
| `->toInteger()`, `->toString()` | `CAST(x AS integer)`, `CAST(x AS text)` | a fraction is rounded, halves away from zero |

## Strings

| Object | String | Note |
|---|---|---|
| `->ilike('%a%')` | `s ILIKE '%a%'` | without regard to case in both; MySQL gets `LOWER(s) LIKE LOWER(…)` |
| `->substring(2, 3)` | `substring(s FROM 2 FOR 3)`, `substring(s, 2, 3)`, `substr` | 1-based |
| `->trim()`, `->trimLeft()`, `->trimRight()` | `trim`, `ltrim`, `rtrim` | spaces |
| `->replace('a', 'b')` | `replace(s, 'a', 'b')` | every occurrence |
| `->position('c')` | `position('c' IN s)` | 0 when absent |
| `->left(3)`, `->right(3)`, `->padLeft(5, '0')`, `->padRight(5)`, `->reverse()` | `left`, `right`, `lpad`, `rpad`, `reverse` | |
| `->toInteger()`, `->toNumeric()`, `->toDateTime()` | `CAST(s AS …)` | |

Plain `LIKE` and `=` on strings follow the column's collation in MySQL (often case-insensitive) and are
case-sensitive in PostgreSQL. That is the schema's choice, not emulated; use `ilike()` to ignore case
in both.

## Any type

| Object | String | Note |
|---|---|---|
| `->nullIf('a')` | `nullif(x, 'a')` | |
| `Sql::greatest($a, $b)`, `Sql::least(…)` | `greatest(a, b)`, `least(…)` | NULLs are skipped (NULL only when all are), as in PostgreSQL; MySQL would give NULL for any NULL, so it gets COALESCE around each |
| `$bool->toString()` | `CAST(b AS text)` | `'true'` / `'false'` in both (MySQL would say 1 / 0) |
| `$t->x->same($y)`, `->same(null)` | — | equal with NULL as a value: never unknown. `IS NOT DISTINCT FROM` / `<=>`; in PostgreSQL it does not use a plain index, so `equals()` stays the default |

## Every row, some row

```php
$b = new Table('books');
$books = (new SelectQuery())->from($b)->where($b->category->equals('book'));

$books->every($t->price->less($b->price))   // cheaper than every book
$books->some($t->price->equals($b->price))  // costs as much as some book
```

```sql
WHERE (SELECT FROM books b WHERE b.category = 'book').every(t.price < b.price)
  AND {$books}.some(t.price = price)
```

The condition is any condition over the query's rows and the outer ones, as `each()` / `some()` in
EugeneErg/Assert. The answer is TRUE or FALSE, never unknown: a row where the condition is unknown (a NULL
in it) fails `every()` and is no match for `some()`. Over no rows `every()` is TRUE and `some()` FALSE.
`NOT every(c)` is `some(NOT c)`, always.

SQL's `x < ALL (…)` / `= ANY (…)` are not offered: with a NULL among the values they give unknown, and the
row disappears without a word. The string syntax names them and points here.

`IN` and `NOT IN` stay as in SQL. Mind `x NOT IN (SELECT …)` when the query can give NULL: then it is
never true. Columns are NOT NULL by default, which is where this trap usually ends.

## Dates

| Object | String | Note |
|---|---|---|
| `Sql::currentDate()` | `current_date` | |
| `->truncate(TimeUnit::Month)` | `date_trunc('month', d)` | second … year; weeks start on Monday |
| `->plus(1, TimeUnit::Month)`, `->minus(2, TimeUnit::Day)` | `d + INTERVAL 1 MONTH`, `d - INTERVAL '2 days'` | a month after January 31 is the last day of February, in both |
| `->diff($other, TimeUnit::Month)` | `timestampdiff(month, other, d)` | whole units passed, as PHP's `DateTime::diff` counts: the most n with `$other->plus(n, unit) ≤ d`; any unit |
| `->calendarDiff($other, TimeUnit::Day)` | `datediff(d, other)` (days) | unit boundaries crossed: for reports by period |
| `->dayOfWeek()` | `extract(isodow from d)` | 1 Monday … 7 Sunday |
| `->toString()` | `CAST(d AS text)` | `Y-m-d H:i:s` |

`diff()` is the inverse of `plus()`: a month after January 31 is February 28, so from January 31 to
February 28 is 1 month (both databases would say 0), to February 27 is 0. February 29, 2024 → February 28,
2025 is 1 year. Earlier dates give the same count with a minus. Seconds to weeks are elapsed time, cut
toward zero: 13:00 → 12:00 the next day is 0 days.

`calendarDiff()` counts boundaries: January 31 → February 1 is 1 month, 23:59 → 00:01 is 1 day.

## Aggregates

Every aggregate takes `filter:`, `FILTER (WHERE …)` in the string. PostgreSQL writes FILTER; MySQL gets
`CASE WHEN filter THEN value END` inside the aggregate (`1` for `COUNT(*)`), which skips the same rows.

| Object | String | Note |
|---|---|---|
| `count()`, `sum()`, `avg()`, `min()`, `max()` | the same | |
| `stringAgg($s, ', ', [[$t->id, true]], distinct: …)` | `string_agg(s, ', ' ORDER BY id DESC)`, `group_concat(s ORDER BY id SEPARATOR ', ')` | NULLs skipped, NULL over no rows. MySQL's 1024-byte cut of GROUP_CONCAT is lifted for the statement (`SET_VAR` hint), so nothing is cut silently |
| `boolAnd()`, `boolOr()` | `bool_and`, `every`, `bool_or` | MySQL: MIN / MAX of the booleans |
| `stdDev()`, `variance()` | `stddev`, `stddev_samp`, `variance`, `var_samp` | the sample forms |

## Grouping

```php
$q->groupByRollup($t->region, $t->city);          // GROUP BY ROLLUP (region, city)
$q->groupByCube($t->region, $t->city);            // PostgreSQL only
$q->groupingSets([$t->region, $t->city], [$t->region], []);  // PostgreSQL only
$q->grouping($t->city);                           // 1 in the subtotal rows: tells a rolled-up NULL from a NULL value
```

The string syntax takes `GROUP BY ROLLUP (…)`, `GROUP BY … WITH ROLLUP` (the same thing),
`CUBE (…)` and `GROUPING SETS ((a, b), a, ())`.

MySQL has only `… WITH ROLLUP`, which rolls up every column it groups by. CUBE, GROUPING SETS, and ROLLUP
in a subquery a parent joins on keys (the keys must not be rolled up) are written by hand there: every
row is read once per set and grouped by the set's number and the values, a value outside the set NULL.

```sql
SELECT CASE WHEN gs1.k IN (3, 4) THEN NULL ELSE t1.g END AS g, …, COUNT(*)
FROM f t1 CROSS JOIN (SELECT 1 AS k UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4) AS gs1
GROUP BY gs1.k, CASE WHEN gs1.k IN (3, 4) THEN NULL ELSE t1.g END, …
```

The rows are read once, so randomness or a LIMIT in them is the same for every set. Each row is
counted once per set it is in: k times the work, the same answer.

## Regular expressions

| Object | String | Note |
|---|---|---|
| `->matches('^a\\d', ignoreCase: false)` | `s ~ '^a\d'`, `s ~* …`, `s !~ …`, `s REGEXP …`, `regexp_like(s, p, 'i')` | the case by the flag in both (MySQL would follow the collation) |
| `->replaceMatches('a(\\d)', '<$1>')` | `regexp_replace(s, p, '<$1>', 'i')` | every match (PostgreSQL alone would replace the first); `$1` a group, `$0` the match, `\$` and `\\` themselves |
| `->firstMatch('o(r)der')` | `regexp_substr(s, p)` | the whole first match (PostgreSQL's SUBSTRING … FROM would give the group); NULL when none |

The engines differ: PostgreSQL has its own, MySQL 8 has ICU. The common part works alike — classes
`[a-z]`, `\d \w \s`, anchors, groups, alternation, quantifiers. Look-behind, possessive quantifiers,
Unicode properties and back-references inside a pattern differ; they are passed as written.

## JSON

A column of `Column::json()` is a `JsonType`; text with JSON in it (a `text` column, a column of an
undescribed table) becomes one by `->json()`. Whatever the storage — jsonb, json, JSON, text — it is
read as JSON, so the operation is right for any of them; text that is not JSON fails in the database.

```php
$docs->doc->get('user', 'age')->number()->greater(17)     // a path by keys and indexes (from 0)
$docs->raw->json('user', 'tags')->equals(['a', 'b'])      // text read as JSON, compared with a PHP value
(new Table('docs'))->data->json('user', 'name')->string()  // a column of unknown type
```

| Object | Result | Note |
|---|---|---|
| `->get('a', 0, …)` | JSON | NULL when there is no such member or element; an index of what is not an array is NULL in both |
| `->number()` | number | only of a JSON number; JSON null and a missing value are NULL |
| `->string()` | string, unquoted | only of a JSON string: a number has no one text (PostgreSQL keeps `1.50`, MySQL writes `1.5`) |
| `->bool()` | boolean | only of `true` / `false` |
| `->kind()` | `'object'`, `'array'`, `'string'`, `'number'`, `'boolean'`, `'null'` | MySQL's INTEGER, DOUBLE, DECIMAL are `'number'` |
| `->equals($json)`, `->in(…)`, `->same(…)` | boolean | as JSON: `1` = `1.0`, the order of keys does not matter, `"1"` is not `1` |
| `Sql::json($phpValue)` | JSON | `'a'` is the string `"a"`, `['a' => 1]` an object, `null` JSON null |

A value of another kind is not converted: `->number()` of `"18"` fails in the database with
"expected a JSON number, got string". A number kept as a string is read as one: `->string()->toNumeric()`.
JSON values have no order (`between()`, `greater()` are not offered): compare what is read out of them.
A JSON value comes back to PHP as its text, the same in both databases (keys sorted, `", "` and `": "`).
