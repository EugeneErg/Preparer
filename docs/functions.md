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
| `$t->price->less(Sql::all($q))`, `->equals(Sql::any($q))` | `price < ALL (SELECT …)`, `= ANY (…)` / `SOME` | the query has one column |

## Dates

| Object | String | Note |
|---|---|---|
| `Sql::currentDate()` | `current_date` | |
| `->truncate(TimeUnit::Month)` | `date_trunc('month', d)` | second … year; weeks start on Monday |
| `->plus(1, TimeUnit::Month)`, `->minus(2, TimeUnit::Day)` | `d + INTERVAL 1 MONTH`, `d - INTERVAL '2 days'` | a month after January 31 is the last day of February, in both |
| `->diff($other, TimeUnit::Day)` | `datediff(d, other)` | calendar days between the dates |
| `->diff($other, TimeUnit::Hour)` | `timestampdiff(hour, other, d)` | elapsed whole seconds, minutes, hours or weeks, cut toward zero |
| `->dayOfWeek()` | `extract(isodow from d)` | 1 Monday … 7 Sunday |
| `->toString()` | `CAST(d AS text)` | `Y-m-d H:i:s` |

`diff()` has no months or years: the databases count them differently (whole months passed versus
month boundaries crossed), and either choice would be a guess.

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

MySQL has only `… WITH ROLLUP`, which rolls up every column it groups by. So in MySQL CUBE and GROUPING
SETS are refused (E15), and so is ROLLUP in a subquery that a parent joins on keys — the keys would be
rolled up too.

## Not here

Regular expressions are left out: their flavours differ between the databases, and translating a pattern
would be guessing.
