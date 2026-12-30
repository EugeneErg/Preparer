# Functions and aggregates

Every function means the same in PostgreSQL and in MySQL. Where a database spells it differently or
behaves differently, the compiler writes what keeps the meaning; where nothing keeps it, the function is
refused (E15) or not offered at all. Each is checked on both databases (tests/Integration/*FunctionsTest).

Objects and the string syntax give the same SQL. The string syntax has one spelling per operation — the
standard's, else PostgreSQL's, else ours (docs/syntax.md, C5):

```php
$q = (new Rows())->from($orders);
new SelectQuery([
    'status' => $orders->status,
    'items'  => $q->stringAgg($orders->code, ', ', [[$orders->id, true]]),
    'big'    => $q->count(filter: $orders->total->greater(100)),
], $q->groupBy($orders->status));

Sql::select("SELECT status, LISTAGG(code, ', ') WITHIN GROUP (ORDER BY id DESC) AS items,
    count(*) FILTER (WHERE total > 100) AS big FROM orders GROUP BY status");
```

## Numbers

| Object | String | Note |
|---|---|---|
| `->round()`, `->round(2)` | `round(x)`, `round(x, 2)` | halves away from zero in both (PostgreSQL rounds a double to even: it is rounded as numeric) |
| `->floor(2)`, `->ceil(2)`, `->truncate(2)` | `floor(x, 2)`, `ceil(x, 2)`, `trunc(x, 2)` | down, up, towards zero: of −2.567 it is −2.57, −2.56, −2.56; −2 is to hundreds; without digits — whole. A double is taken as the decimal it is written as |
| `->abs()`, `->sign()`, `->sqrt()` | `abs`, `sign`, `sqrt` | |
| `->root(3)` | `root(x, 3)` (ours) | of −8 it is −2; an even one of a negative number fails. A whole root is whole |
| `->exp()`, `->ln()`, `->log(10)` | `exp(x)`, `ln(x)`, `log(10, x)` | `log(x)` alone is refused: of 10 in PostgreSQL, of e in MySQL |
| `->mod(3)`, `->power(2)` | `mod(x, 3)`, `power(x, 2)` | the remainder has the sign of x |
| `->widthBucket(0, 100, 5)` | `WIDTH_BUCKET(x, 0, 100, 5)` | into which of 5 equal parts from 0 to 100 it falls: 45 is in the 3rd. Below them 0, from 100 on 6 |
| `->gcd($b)`, `->lcm($b)` | `GCD(a, b)`, `LCM(a, b)` | of whole numbers: of 12 and 18 they are 6 and 36 |
| `->factorial()` | `FACTORIAL(n)` | in MySQL up to 50, further fails |
| `Sql::pi()` | `PI()` | |
| `->toHex()` | `TO_HEX(n)` | 255 is `ff` |
| `->toInteger()`, `->toString()` | `CAST(x AS integer)`, `CAST(x AS text)` | a fraction is rounded, halves away from zero |

`$a->divide($b)`, `a / b` is exact, never a whole division: MySQL's own keeps 4 digits, so `round(2 / 3, 6)` was 0.666700 there — it is
written so that it keeps 30, and `avg()` too. By zero it fails in both, and so does `mod()`; where NULL is wanted, say so:
`$a->divide($b->nullIf(0))`, `a / nullif(b, 0)`. The last digits differ, 20 in PostgreSQL and 30 in MySQL: round what is shown or compared.

What there is no answer for — `ln(0)`, `sqrt(-1)`, `asin(2)` — fails in both; MySQL's own gives NULL.

### Bits

| Object | String | |
|---|---|---|
| `->bitAnd(4)`, `->bitOr(4)`, `->bitXor(4)` | `flags & 4`, `flags \| 4`, `flags # 4` | the standard has no such operators, so they are PostgreSQL's |
| `->bitNot()` | `~flags` | of 5 it is −6 |
| `->bitCount()` | `BIT_COUNT(flags)` | how many are set: of 22 it is 3 |
| `->shiftLeft(2)`, `->shiftRight(2)` | `flags << 2`, `flags >> 2` | from 0 to 63 bits, further fails; −8 >> 1 is −4 |
| `$q->bitAnd($t->flags)`, `bitOr()`, `bitXor()` | `BIT_AND(flags)`, `BIT_OR(flags)`, `BIT_XOR(flags)` | of the rows of a group; NULLs skipped, NULL over no rows. `BIT_XOR` is in PostgreSQL from 14 |

```php
$q->where($t->flags->bitAnd(4)->notEquals(0));   // the flag is set
```

A number has 64 bits, the first is its sign, in both databases: MySQL's own are unsigned, `~5` is 18446744073709551610 there, and
PostgreSQL's `integer` loses what a shift moves past 32. Whole numbers only: of a sum or a decimal say `->toInteger()` first.

In a string `^` is refused: it is XOR in MySQL and a power in PostgreSQL. So are different operators side by side, `a | 1 & 2`, and
`~a + b`: the databases read them in another order, brackets say which one is meant.

### Angles

A number has no `sin()`: say first what it is, so that degrees are not taken for radians.

| Object | String |
|---|---|
| `$t->lat->degrees()->sin()`, `->cos()`, `->tan()` | `sin(radians(lat))` |
| `$t->phi->radians()->sin()` | `sin(phi)`: radians, as in the standard |
| `$x->asin()->toDegrees()`, `->toRadians()`; `->acos()`, `->atan()` | `degrees(asin(x))`, `asin(x)` |
| `$y->atan2($x)->toDegrees()` | `degrees(atan2(y, x))`: the direction to a point, from −180 to 180 |
| `$t->lat->degrees()->toRadians()` | `radians(lat)` |

They are doubles, so `sin(radians(30))` is 0.49999999999999994: round what is shown.

## Strings

| Object | String | Note |
|---|---|---|
| `->ilike('%a%')` | `s ILIKE '%a%'` | without regard to case in both; MySQL gets `LOWER(s) LIKE LOWER(…)` |
| `->substring(2, 3)` | `SUBSTRING(s FROM 2 FOR 3)` | 1-based |
| `->trim()`, `->trimLeft()`, `->trimRight()` | `TRIM(s)`, `TRIM(LEADING FROM s)`, `TRIM(TRAILING FROM s)` | spaces |
| `->replace('a', 'b')` | `replace(s, 'a', 'b')` | every occurrence |
| `->position('c')` | `position('c' IN s)` | 0 when absent |
| `->left(3)`, `->right(3)`, `->padLeft(5, '0')`, `->padRight(5)`, `->reverse()` | `left`, `right`, `lpad`, `rpad`, `reverse` | |
| `->repeat(3)` | `REPEAT(s, 3)` | none for 0 and less |
| `->splitPart('@', 2)` | `SPLIT_PART(s, '@', 2)` | from 1, from the end from -1; a part that is not there is `''` |
| `->split(',')` | `STRING_TO_ARRAY(s, ',')` | an array of strings; of `''` it is empty |
| `$array->toString(', ')`, `->toString(', ', '-')` | `ARRAY_TO_STRING(a, ', ')`, `…, '-')` | NULLs are left out, or written so |
| `Sql::concatWs(' ', $a, $b)` | `CONCAT_WS(' ', a, b)` | NULLs are left out; `->concat()` is NULL for one of them |
| `->overlay('***', 5, 3)` | `OVERLAY(s PLACING '***' FROM 5 FOR 3)` | without the last one, over as many as are written |
| `->translate('ab', 'xy')` | `TRANSLATE(s, 'ab', 'xy')` | letters one for one, all at once; one with no pair is left out |
| `->initcap()` | `INITCAP(s)` | each word with a capital, the rest of it small |
| `->encode(Encoding::Hex)`, `->decode(Encoding::Base64)` | `ENCODE(b, 'hex')`, `DECODE(s, 'base64')` | bytes, or a text in UTF-8, as a text and back; base64 in lines of 76. A text that is not of it fails |
| `->octetLength()` | `OCTET_LENGTH(s)` | bytes; a text in UTF-8 |
| `->ascii()`, `Sql::chr(1046)` | `ASCII(s)`, `CHR(1046)` | the code of the first character in Unicode, and the character of a code: `Ж`. MySQL's own `ASCII` is of the first byte |
| `->toInteger()`, `->toNumeric()`, `->toDateTime()` | `CAST(s AS …)` | a text that is not one fails: see Conversions |

| `->md5()`, `->sha2(256)` | `MD5(s)`, `SHA2(s, 256)` | in hex digits; of a text in UTF-8 or of bytes; 224, 256, 384 or 512 bits. PostgreSQL: `ENCODE(SHA256(…), 'hex')` |
| `->sha1()` | `SHA1(s)` | MySQL only: PostgreSQL has it in an extension, E15 |

An index can be made of a hash: `new CreateIndex('pages_text_hash', $pages, [$pages->text->sha2()], unique: true)`. None
of them is for passwords: those are for `password_hash()` of PHP.

Computed text — a number as text, a member of JSON, an element of an array — has no rules of its own: beside a column it
is compared by the rules of the column, and by its index; beside a string or other computed text case counts, in both
databases. In an order it goes by the codes of its letters in MySQL, `B` before `a`; by a language — `->collate(Language::English)`.
A column of `UNNEST` compares as our text columns do: beside a column of a MySQL table made with other rules
(`utf8mb4_0900_ai_ci`) say them, `->collate()`.

Plain `LIKE` and `=` on strings follow the column's collation in MySQL (often case-insensitive) and are
case-sensitive in PostgreSQL. That is the schema's choice, not emulated; use `ilike()` to ignore case
in both.

## Uuids

| Object | String | Note |
|---|---|---|
| `Sql::randomUuid()` | `GEN_RANDOM_UUID()` | version 4: random numbers |
| `Sql::uuidV7()` | `UUIDV7()` | version 7: the time in milliseconds, then random numbers. Later ones are greater, so a key of them grows at its end |

New for each row and each call. In a query of its own or as a default of the database:

```php
new Table('orders', columns: ['id' => Column::uuid()->primaryKey()->default(Sql::uuidV7()), …]);
```

MySQL's own `UUID()` is of version 1 and tells the time and the server's address, so both are made of `RANDOM_BYTES` there;
PostgreSQL has `uuidv7()` from version 18, and before it the same is made of `gen_random_uuid()`. Uuids made within one
millisecond are in no order among themselves. To cut or to change one as a text, in PostgreSQL say so first:
`REPLACE(CAST(GEN_RANDOM_UUID() AS text), '-', '')`.

## Fractions

A fraction of PHP is a decimal in both databases: `total > 5.5`, `total * 1.5`, `GREATEST(total, 7.5)` count exactly,
whether `total` is a whole number or not. It is written with its type — `CAST($1 AS numeric)`, `CAST(? AS DECIMAL(2, 1))`:
without it PostgreSQL reads the parameter as the column's type and refuses `5.5` next to an integer, and MySQL reads a text —
`GREATEST(10, '7.5')` is `7.5` there, and a product with it is a float.

**All the digits.** PHP has no decimal type and its float keeps some 15 digits, so a long number is given as text, as databases return it: `$o->total->greater('12345678901234567.02')`, `->plus('0.01')`, `->in('1.50', '2.50')`. In a string `12345678901234567.02` and `'12345678901234567.02'` beside a number are the same number. A text that is no number is refused: MySQL would compare with 0.

## Parts of a date

`->extract(DatePart::Week)`, in a string `EXTRACT(WEEK FROM at)`: a whole number, the same in both databases.

| Part | Is |
|---|---|
| `YEAR`, `MONTH`, `DAY`, `HOUR`, `MINUTE`, `SECOND` | the second without its fraction |
| `MICROSECOND` | the fraction: 0 to 999999 (`MICROSECONDS` of PostgreSQL counts the seconds too) |
| `QUARTER` | 1 to 4 |
| `WEEK` | of ISO, 1 to 53: from Monday, the first is the one with 4 January. MySQL's own `WEEK()` counts otherwise |
| `ISOYEAR` | the year the week is of: 2027-01-01 is in week 53 of 2026. A week is grouped by both |
| `DOY` | the day of the year, 1 to 366 |
| `ISODOW` | the day of the week, 1 for Monday, `->dayOfWeek()` |
| `EPOCH` | seconds from 1970-01-01, of a moment (`timestamptz`, `NOW()`) from that of UTC; of a time on some clock from midnight on the same one. MySQL has to know which it is (E14) |

## Joining texts

`->concat($b, …)`, in a string `a || b` or `CONCAT(a, b)`: the standard's `||`, NULL if any part is NULL. PostgreSQL's own
`CONCAT` skips NULLs; here a query means the same in both databases, and to skip one is said: `COALESCE(a, '') || b`.
A number, a boolean, a date in a string is joined by its text, the one `CAST(x AS text)` gives; of objects say `->toString()`.

## Rules of a language

How strings are compared depends on the language: *Ärger* stands beside *Apfel* in German and after *Zorn* in Swedish.

| Objects | String |
|---|---|
| `->orderBy($u->name->collate(Language::Swedish))` | `ORDER BY name COLLATE sv` |
| `$u->name->collate('my_rules')->less('x')` | `name COLLATE "my_rules" < 'x'` |

- It is said of a string, not of a sorting: `<`, `=`, `LIKE`, `GROUP BY`, `DISTINCT`, `MIN` and `MAX` follow it as well. Case and accents count.
- `Language` has those that PostgreSQL (its ICU rules) and MySQL (`utf8mb4_…_0900_as_cs`) order the same way, letter by letter. A bare word in a string is such a language, an unknown one is refused.
- A name is for the rest, and for rules of your own: it goes to the database as it is, quoted, and means what it means there.
- MySQL has the rules of Bosnian, Bulgarian, Galician, Mongolian, Norwegian and Serbian in Latin letters from 8.0.30, of Chinese from 8.0.16; before that they are refused (E15).
- PostgreSQL holds two strings equal when they are the same bytes, whatever the rules.
- An index serves a query by the same rules only.

**Rules of your own** are those of a language with something changed. PostgreSQL only: in MySQL they are files of the server (E15).

```php
$db->execute(new CreateCollation('natural', Language::English, numeric: true));
$q->orderBy($files->name->collate('natural')); // a2, a10
```

`numeric`, `ignoreCase`, `ignoreAccents`, `upperFirst`. In a string: `CREATE COLLATION natural (provider = icu, locale = 'en-u-kn-true')`; `ks-level2` ignores case, `ks-level1` accents too, `ks-level1-kc-true` accents alone, `kf-upper` puts capitals first, and what ignores says `deterministic = false`. `DROP COLLATION natural`. PostgreSQL before 18 has no `LIKE` by rules that ignore.

## Conversions

`->to(Column::…)` is `CAST(x AS type)`: `$t->price->to(Column::decimal(10, 2))`, `CAST(price AS numeric(10, 2))`.
`toInteger()`, `toNumeric()`, `toString()`, `toBoolean()`, `toDateTime()` are short for the usual ones. Saying what a column *is* —
`$t->column('x', Column::integer())` (docs/ddl.md) — sends nothing to the database; `to()` makes another value, and a plain
index on `x` does not serve it.

**Of a known type** the result is the same in both databases, and what is no value of the new type fails (MySQL's own `CAST`
makes 12 of `'12abc'`, 0 of `''`, NULL of `'2026-02-30'` and the nearest number of one that does not fit):

| From → to | integer, bigInt | decimal, double | text | boolean | date, timestamp |
|---|---|---|---|---|---|
| text, enum | a whole number | a number | varchar(n): cut | true/false, yes/no, on/off, 1/0 | `Y-m-d[ H:i[:s[.u]]]`, no offset |
| number | rounded (halves of a double — to even); out of range fails | rounded; out of range fails | ✓ | not 0 | error |
| boolean | 1 / 0 | 1 / 0 | `'true'` / `'false'` | ✓ | error |
| date, timestamp | error | error | `Y-m-d H:i:s` | error | ✓ |
| time | error | error | `H:i:s` | error | error |
| JSON | a JSON number | a JSON number | its JSON | a JSON boolean | error |

Text and a timestamp also become a time of day (`H:i[:s[.u]]`). Text also becomes JSON and an address, an address text, an array an array of other elements. "Error" is one of PHP,
before the database; so are figures, sets, ranges, unsigned integers and a moment (`timestampTz`: whose clock was it?).
A whole number of unknown size (`getInteger('x')`, `count()`) into `integer` is not checked in MySQL.

**Of an unknown type** (`$t->x` of a table that is not described) it is the database's own `CAST`, by its own rules: numbers,
text, dates, JSON. Into a boolean it is the same in both databases: by the value's text, 5 and 0.5 are true, 0 false, `'yes'`
true, `'abc'` and a date fail (MySQL's own `x <> 0` makes `'true'` false; PostgreSQL's `CAST` refuses 0.5); NULL stays NULL. Into
an address, an array the query itself depends on what the column is, so its type is asked for (E14):
`$t->column('x', Column::text())->to(Column::inet())`.

## Any type

| Object | String | Note |
|---|---|---|
| `->nullIf('a')` | `nullif(x, 'a')` | |
| `Sql::greatest($a, $b)`, `Sql::least(…)` | `greatest(a, b)`, `least(…)` | NULLs are skipped (NULL only when all are), as in PostgreSQL; MySQL would give NULL for any NULL, so it gets COALESCE around each |
| `Sql::currentUser()` | `CURRENT_USER` | whose rights count: `anna` in PostgreSQL, `anna@localhost` in MySQL, where the host is a part of the name. In a view or a function with its owner's rights it is the owner (MySQL's views; PostgreSQL's `SECURITY DEFINER`) |
| `$bool->toString()` | `CAST(b AS text)` | `'true'` / `'false'` in both (MySQL would say 1 / 0) |
| `$t->x->same($y)`, `->same(null)` | — | equal with NULL as a value: never unknown. `IS NOT DISTINCT FROM` / `<=>`; in PostgreSQL it does not use a plain index, so `equals()` stays the default |

## Every row, some row

```php
$b = new Table('books');
$books = (new Rows())->from($b)->where($b->category->equals('book'));

$books->every($t->price->less($b->price))   // cheaper than every book
$books->some($t->price->equals($b->price))  // costs as much as some book
```

```sql
WHERE (FROM books b WHERE b.category = 'book').every(t.price < b.price)
  AND {$books}.some(t.price = price)
```

The condition is any condition over the query's rows and the outer ones, as `each()` / `some()` in
EugeneErg/Assert. The answer is TRUE or FALSE, never unknown: a row where the condition is unknown (a NULL
in it) fails `every()` and is no match for `some()`. Over no rows `every()` is TRUE and `some()` FALSE.
`NOT every(c)` is `some(NOT c)`, always.

SQL's `x < ALL (…)` / `= ANY (…)` are not offered: with a NULL among the values they give unknown, and the
row disappears without a word. The string syntax names them and points here.

`x IN (1, 2)` stays as in SQL; `x NOT IN o.col` asks the rows attached by CORRELATE, where a NULL is no match.
The object form of it is `$rows->some($o->col->equals($x))`, and `->not()` of that.

## Dates

| Object | String | Note |
|---|---|---|
| `Sql::currentDate()` | `CURRENT_DATE` | |
| `->truncate(TimeUnit::Month)` | `date_trunc('month', d)` | second … year; weeks start on Monday |
| `->plus(1, TimeUnit::Month)`, `->minus(2, TimeUnit::Day)`, `->plus($interval)` | `d + INTERVAL '1' MONTH`, `d - INTERVAL '2' DAY` (and ours: `WEEK`, `QUARTER`, `INTERVAL (n) DAY`) | months keep the day, as the standard: a day the month lacks (January 31 + 1 month) **fails** — so minus() of the same always gives the date back |
| `->since($other)` | `d - other` | a duration, exact: `$other->plus($d->since($other))` is `$d` |
| `->intervalSince($other)` | `date_interval(other, d)` (ours) | months and time: whole months, then the time left; `$other->plus($d->intervalSince($other))` is `$d` |
| `->diff($other, TimeUnit::Month)` | `date_diff('month', other, d)` | whole units passed; for months: the most months that keep the day and do not pass d (docs/intervals.md); any unit |
| `->calendarDiff($other, TimeUnit::Day)` | `date_diff('day', date_trunc('day', other), date_trunc('day', d))` | unit boundaries crossed: for reports by period |
| `->dayOfWeek()` | `extract(isodow from d)` | 1 Monday … 7 Sunday |
| `->toString()` | `CAST(d AS text)` | `Y-m-d H:i:s` |
| `->lastDay()` | `LAST_DAY(d)` | the last day of its month, 00:00 |
| `->dateBin(new DateInterval('PT15M'), $from)` | `DATE_BIN(INTERVAL '15' MINUTE, d, TIMESTAMP '2001-01-01 00:00:00')` | the beginning of its period: 10:38 is 10:30. Counted from Monday, January 1, 2001, unless said; a day is 24 hours, months are `truncate()` |
| `Sql::makeDate(2026, 2, 28)`, `Sql::makeTimestamp(2026, 2, 28, 9, 30, 1.5)` | `MAKE_DATE(2026, 2, 28)`, `MAKE_TIMESTAMP(…)` | a day the month lacks fails |
| `$t->seconds->toTimestamp()` | `TO_TIMESTAMP(seconds)` | the moment so many seconds after 1970, UTC; the other way it is `EXTRACT(EPOCH FROM d)`. MySQL: from 1970 on |
| `Sql::localTimestamp()` | `LOCALTIMESTAMP` | the clocks of the session, no zone; `Sql::now()` is a moment |

`diff()` counts whole months as they are added: a month counts when the date it lands on exists and is not past
d. January 31 → March 30 is 0 months (February 31 and March 31 do not exist or are past), → March 31 is 2;
February 29, 2024 → February 28, 2025 is 11. Backwards, the same with a minus. So `plus()` of what it counts
always works.

`calendarDiff()` counts boundaries: January 31 → February 1 is 1 month, 23:59 → 00:01 is 1 day.

A date of PHP has a zone; what it means depends on what it meets:

| It meets | It is | `new DateTimeImmutable('2026-01-02 03:00+03:00')` |
|---|---|---|
| a column with a time zone (`timestamptz`, MySQL's `TIMESTAMP`), an element of an array of them: written, compared, searched | a **moment**, sent with its offset | 2026-01-02 00:00 UTC, in a session of any zone |
| a column without one (`timestamp`, `DATETIME`) | its **time on its own clock**; the zone is not used | 03:00 |
| nothing that says (a value alone, a function's argument) | its time on its own clock, as before | 03:00 |

Neither is guessed: a time without a zone is never shifted to the session's zone, and a moment never loses its
offset. PostgreSQL itself takes a time with an offset so; MySQL shifts any to the session's zone, so the offset
is sent only where a moment is meant (`CAST(? AS DATETIME(6))` there — MySQL 8.0.19+ reads it).
Parameters of string syntax (`:at`) are bound as they come: the column is not known there.

### Times of day

A column `Column::time()`, `$t->getTime('opens')`, `$at->time()` is a time by the clock, 00:00:00 to 24:00:00. In PHP it is a text,
`'10:30'` or `'10:30:00.5'`; a date given to it is the time on its own clock.

```php
$rows->where($shops->opens->lessOrEquals('10:00'))
$rows->where($shops->closes->greater(Sql::currentTime()))
```
```sql
WHERE opens <= TIME '10:00' AND closes > CURRENT_TIME
```

| Object | String | |
|---|---|---|
| `Sql::currentTime()` | `CURRENT_TIME` | by the clock of the session, no offset (PostgreSQL's own has one) |
| `$at->time()` | `CAST(at AS time)` | |
| `->hour()`, `->minute()`, `->second()`, `->extract(DatePart::Microsecond)` | `EXTRACT(HOUR FROM opens)` | |
| `->plus(1, TimeUnit::Hour)`, `->minus($interval)` | `opens + INTERVAL '1' HOUR` | on around the clock: 23:30 and an hour is 00:30 in both databases (MySQL alone makes 24:30) |
| `$closes->since($opens)` | `closes - opens` | a duration within one day; less than nothing when it is earlier |
| `->format('H:i')`, `->toString()` | `CAST(opens AS text FORMAT 'HH24:MI')`, `CAST(opens AS text)` | the second is `H:i:s` |

A text of a column becomes a time by `->to(Column::time())`; what is no time fails.

### Time zones

```php
$o->created_at->atTimeZone('Europe/Moscow')->truncate(TimeUnit::Day)   // the day in Moscow
$o->created_at->atTimeZone($u->zone)                                   // of a column
```
```sql
date_trunc('day', created_at AT TIME ZONE 'Europe/Moscow')
```

- Of a **moment** — `timestamptz`, MySQL's `TIMESTAMP`, `CURRENT_TIMESTAMP` — it is the time on the clocks there. Of a time without a
  zone it is the other way: the moment when the clocks there show it. Of a value of which it is not known, an error (E14).
- A zone is a name, `Europe/Berlin`, or an offset, `+03:00` or `INTERVAL '+03:00' HOUR TO MINUTE`: always east of Greenwich
  (PostgreSQL's own `AT TIME ZONE '+03:00'` is three hours west). `MSK` and the like are refused.
- A time the clocks jump over in spring fails. Of the hour they go through twice in autumn it is the second.
- **MySQL**: names need the server's tables of zones, `mysql_tzinfo_to_sql` (the image of Docker has them); without them it is an
  error that says so, not NULL. It knows zones from 1970 to 2037: another year fails.

### Dates as text

| Object | String | |
|---|---|---|
| `->format('d.m.Y H:i')` | `CAST(at AS text FORMAT 'DD.MM.YYYY HH24:MI')` | `01.07.2026 12:05` |
| `->toDateTime('d.m.Y')` | `CAST(s AS date FORMAT 'DD.MM.YYYY')`, `CAST(s AS timestamp FORMAT '…')` | the other way: `25.12.2026` is a date |

A text is read exactly by its format: `25/12-2026`, `5.1.2026` by `d.m.Y`, February 30 fail in both databases, where `TO_DATE` of PostgreSQL
would read the first and `STR_TO_DATE` of MySQL give NULL. A year is needed; without a month or a day it is the first. Of `y`, 70–99 are
of the last century. Weeks are not read.

An object takes the letters of PHP's `DateTime::format()`: `d j m n Y y H G h g i s v u A W o`, a letter after `\` is itself. A string takes the
standard's: `YYYY YY MM DD HH24 HH12 MI SS FF3 FF6 AM`, and `FMDD` without a zero, `IYYY`, `IW` of PostgreSQL; a text stands in
`"double quotes"`. Names of months and days are of a language: they are refused, write them in PHP. A moment is written by the clocks of the
session: say whose it should be, `->atTimeZone('Europe/Moscow')->format('H:i')`.

## Intervals

Three types (the math: docs/intervals.md). Months (`Column::months()`, INTERVAL YEAR TO MONTH) and durations
(`Column::duration()`, INTERVAL DAY TO SECOND, a day of 24 hours, to the microsecond) are the two families of the
SQL standard; a mixed interval (`Column::interval()`, `IntervalType`) holds both — the sum of months and a
duration. In PHP all are `DateInterval`: of years and months, of days and time, or of both. In queries they
are numbers in both databases — months, microseconds, months · 10²⁰ + microseconds — so the same arithmetic
gives the same answer.

| Object | String | Note |
|---|---|---|
| `Sql::months(14)`, `new DateInterval('P1Y2M')` | `INTERVAL '14' MONTH`, `INTERVAL '1-2' YEAR TO MONTH` | |
| `Sql::seconds(90.5)`, `new DateInterval('PT1M30S')` | `INTERVAL '90.5' SECOND`, `INTERVAL '3 04:05:06.5' DAY TO SECOND`, `INTERVAL '2' DAY` | |
| `->plus($b)`, `->minus($b)`, `->negate()` | `a + b`, `a - b`, `-a` | of the same family; months and a duration make a mixed interval |
| `->times(3)`, `->divide(2)` | `a * 3`, `a / 2` | months by whole numbers, and divided only when it comes out whole; durations by any number, to the microsecond |
| `->divide($other)` | `a / b` | how many times $other fits: a number |
| `->greater($b)`, `->equals($b)`… | `a > b`, `a = b` | within a family |
| `->toMonths()`, `->toSeconds()` | | the number |
| `$date->plus($interval)`, `$date->minus(…)`, `$a->since($b)` | `d + a`, `d - a`, `d1 - d2` | a day the month lacks fails; a duration is exact; both give the date back when taken away |

A mixed interval (`IntervalType`):

| Object | String | Note |
|---|---|---|
| `Sql::months(1)->plus(Sql::seconds(86400))`, `new DateInterval('P1M1D')` | `INTERVAL '1' MONTH + INTERVAL '1' DAY` | |
| `->plus($b)`, `->minus($b)`, `->negate()`, `->times(2)` | `a + b`, `a - b`, `-a`, `a * 2` | by parts; multiplied by whole numbers; not divided (half of 1 month 1 day has no answer) |
| `->months()`, `->time()` | | its parts: months, a duration |
| `->equals($b)` | `a = b` | when both parts are equal |
| `->greater($b)`, `->less($b)`… | `a > b`, `a < b`… | TRUE when so after any date, FALSE when after none, **NULL** when it depends on the date: 1 month > 30 days is NULL, 1 month > 27 days is TRUE |
| `$date->plus($interval)`, `$date->minus(…)` | `d + a`, `d - a` | months first going forward, time first going back — so minus() of the same always gives the date back |
| `$d->intervalSince($other)` | `date_interval(other, d)` | whole months (as `diff()` counts them), then the time left: January 31 → March 30 is 0 months 58 days |

Stored as `interval year to month` / `interval day to second(6)` / `interval` in PostgreSQL; MySQL has no
interval type — INT months / BIGINT microseconds with a CHECK of ours (`<table>_<column>_type`), and a mixed one
as text `'<months> <seconds.micro>'` (VARCHAR(48) with a CHECK of its form), read back as the interval.
PostgreSQL's `interval` keeps days apart from time; ours does not (a day is 24 hours, as in DAY TO SECOND), so a
value written by others with days and hours is read as time.

## Arrays

The standard's arrays (docs/arrays.md): `Column::array(Column::varchar(20), max: 5)` — `varchar(20)[]` in
PostgreSQL, a JSON array with a CHECK of its elements in MySQL; a PHP list both ways. Elements count from 1;
reading outside the array fails (the standard's array element error), as does trimming more than there is.
For now the elements are integers, decimals, floats, booleans and strings.

| Object | String | Note |
|---|---|---|
| `Sql::array(1, 2)`, `[1, 2]` as a value | `ARRAY[1, 2]` | |
| `$own->arrayAgg($o->x)->coalesce([])` | `o.array_agg(o.x)` alone is NULL when there are no rows | an empty array when there are no rows |
| `->at($i)` | `a[i]` | from 1; outside 1…count() fails |
| `->count()`, `->maxCount()` | `CARDINALITY(a)`, `ARRAY_MAX_CARDINALITY(a)` | maxCount: the type's limit, NULL without one |
| `->trim($n)` | `TRIM_ARRAY(a, n)` | without the last n |
| `->concat($b)` | `a \|\| b` | NULL with NULL, as any operation (PostgreSQL would give the other array) |
| `->cast(ColumnType::text())` | `CAST(a AS text ARRAY)` | element by element |
| `->equals($b)` | `a = b` | the standard's: [1, NULL] = [1, NULL] is NULL (PostgreSQL and MySQL say TRUE); same() takes NULL as a value |
| `->has($x)` | `x = ANY (a)`, `x <> ALL (a)` | as IN: NULL when x is in none but one is NULL |
| `->contains($b)`, `->overlaps($b)` | `a @> b`, `a && b` | every / some element of b, each as has() |
| `$query->arrayAgg($x, [$order])` | `ARRAY_AGG(x ORDER BY …)` | NULLs among the elements; NULL over no rows |
| `Unnest::of($a, $b)` in FROM: `->value()`, `->value(1)`, `->ordinality()` | `UNNEST(a, b) WITH ORDINALITY AS u(x, y, n)` | a row per element; the shorter array runs on with NULL; reads the sources before it |
| `$rows->update($t, ['a' => $t->a->with($i, $x)])` | `UPDATE … SET a[i] = x` | past the end the array grows, NULLs between; a NULL array or i < 1 fails |
| `->less($b)`, `->greater($b)`… | `a < b`, `a >= b`… | by the first elements that differ, NULL where a NULL decides, the shorter first; not for strings (collations differ) |
| `->orderBy($t->a)` | `ORDER BY a` | the same order, a NULL element greatest; in MySQL a float array cannot be sorted (E15) |

An array of arrays — `Column::array(Column::array(Column::integer(), max: 2))`, `integer ARRAY[2] ARRAY` — is
the standard's: inner arrays of their own lengths, empty or NULL; jsonb in PostgreSQL (its `integer[][]` is a
rectangle). `->at(1)->at(2)` / `a[1][2]`, `count()`, `trim()`, `concat()`, `with()` / `SET a[i] = ARRAY[…]`,
`equals()` down to the leaves, UNNEST and ARRAY_AGG work on it; the other operations are not there yet (E15).

PostgreSQL's other spellings — `integer[]`, `array_length`, `array_append`, `array_cat`… — are refused with the
one to write (docs/syntax.md, C5). A hand-made `text[]` is read as an array; one holding a matrix fails rather
than counting all its cells.

## Aggregates

Every aggregate takes `filter:`, `FILTER (WHERE …)` in the string. PostgreSQL writes FILTER; MySQL gets
`CASE WHEN filter THEN value END` inside the aggregate (`1` for `COUNT(*)`), which skips the same rows.

| Object | String | Note |
|---|---|---|
| `count()`, `sum()`, `avg()`, `min()`, `max()` | the same | |
| `stringAgg($s, ', ', [[$t->id, true]], distinct: …)` | `LISTAGG(s, ', ') WITHIN GROUP (ORDER BY id DESC)` | NULLs skipped, NULL over no rows. MySQL's 1024-byte cut of GROUP_CONCAT is lifted for the statement (`SET_VAR` hint), so nothing is cut silently |
| `boolAnd()`, `boolOr()` | `EVERY(b)`, `SOME(b)` | MySQL: MIN / MAX of the booleans |
| `median($x)`, `percentileCont($x, 0.9)`, `percentileDisc($x, 0.9)` | `PERCENTILE_CONT(0.9) WITHIN GROUP (ORDER BY x)`, `PERCENTILE_DISC(…)`; of a source's rows — `o.median(o.total)`, `o.percentile_cont(o.total, 0.9)` | NULLs skipped, NULL over no rows. CONT: a number, between two values where it falls so (10, 20 → 15). DISC: one of the values, so also a date or a text. The fraction is a constant from 0 to 1. MySQL has neither: the ordered values are joined by GROUP_CONCAT and the one at its place is taken; more than `max_allowed_packet` holds is an error, not another value. DISC there needs the type of the value (E14) |
| `mode($x)` | `MODE() WITHIN GROUP (ORDER BY x)`; `o.mode(o.city)` | the most frequent value, NULLs skipped; of several as frequent — the first by the order. In MySQL as PERCENTILE_DISC: through GROUP_CONCAT, by a known type (E14) |
| `corr($x, $y)`, `covariance($x, $y)` | `CORR(x, y)`, `COVAR_SAMP(x, y)`, `COVAR_POP(x, y)`; `o.corr(o.x, o.y)` | how two values go together, over the rows that have both: CORR from −1 to 1, NULL where one never changes. MySQL has none: counted by exact sums of whole and decimal numbers, of others — by variances, so the last digits of doubles may differ |
| `stdDev($x)`, `variance($x)` | `STDDEV_SAMP`, `VAR_SAMP` | the rows are a sample: divided by n − 1, NULL over fewer than two |
| `stdDev($x, population: true)`, `variance(…)`, `covariance($x, $y, population: true)` | `STDDEV_POP`, `VAR_POP`, `COVAR_POP` | the rows are all there is: divided by n |
| `regression($y, $x)->slope()`, `intercept()`, `r2()`, `count()`, `averageX()`, `averageY()`, `sxx()`, `syy()`, `sxy()` | `REGR_SLOPE(y, x)`, `REGR_INTERCEPT`, `REGR_R2`, `REGR_COUNT`, `REGR_AVGX`, `REGR_AVGY`, `REGR_SXX`, `REGR_SYY`, `REGR_SXY` | the line y = slope · x + intercept through the rows that have both; what depends goes first. Where x never changes there is no line: NULL. MySQL has none: counted as CORR |
| `count([$a, $b], distinct: true)` | `COUNT(DISTINCT a, b)` | different pairs. A pair with a NULL is not counted, as in any COUNT of a value; `COUNT(DISTINCT (a, b))` of PostgreSQL would count it |
| `anyValue($x)` | `ANY_VALUE(x)` | one of the values that are not NULL, whichever: for what is the same in the whole group. MySQL's own takes any row, a NULL too, so it is MIN there; of a figure — refused (E15) |

## Grouping

```php
$q->groupByRollup($t->region, $t->city);          // GROUP BY ROLLUP (region, city)
$q->groupByCube($t->region, $t->city);            // every combination of them
$q->groupingSets([$t->region, $t->city], [$t->region], []);
$q->groupBy($t->year)->groupByRollup($t->region); // GROUP BY year, ROLLUP (region): subtotals inside each year
$q->groupByRollup([$t->region, $t->city], $t->shop);  // ROLLUP ((region, city), shop): a list is one step
$q->grouping($t->city);                           // 1 in the subtotal rows: tells a rolled-up NULL from a NULL value
```

The string syntax takes `GROUP BY ROLLUP (…)`, `GROUP BY … WITH ROLLUP` (the same thing),
`CUBE (…)` and `GROUPING SETS ((a, b), a, ())`. Several of them in one GROUP BY, and plain values beside them, are
multiplied, as the standard says: each grouping of one with each of the others. They are written as GROUPING SETS.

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
| `->matches('^a\\d', ignoreCase: false)` | `s LIKE_REGEX '^a\d' [FLAG 'i']`, `NOT s LIKE_REGEX …` | the case by the flag in both (MySQL would follow the collation) |
| `->replaceMatches('a(\\d)', '<$1>')` | `TRANSLATE_REGEX(p FLAG 'i' IN s WITH '<$1>')` | every match (PostgreSQL alone would replace the first); `$1` a group, `$0` the match, `\$` and `\\` themselves |
| `->firstMatch('o(r)der')` | `SUBSTRING_REGEX(p IN s)` | the whole first match (PostgreSQL's SUBSTRING … FROM would give the group); NULL when none |

The engines differ: PostgreSQL has its own, MySQL 8 has ICU. The common part works alike — classes
`[a-z]`, `\d \w \s`, anchors, groups, alternation, quantifiers. Look-behind, possessive quantifiers,
Unicode properties and back-references inside a pattern differ; they are passed as written.

## JSON

A column of `Column::json()` is a `JsonType`; text becomes one by `->json()` (`CAST(x AS jsonb)`), a column
of an undescribed table is read as JSON when used as JSON. Whatever the storage — jsonb, json, JSON, text —
it is read as JSON, so the operation is right for any of them; text that is not JSON fails in the database.

**JSON numbers.** PostgreSQL keeps a number of jsonb as written; MySQL reads one with a fraction or an
exponent as a double (`1.50` is `1.5`, `3.141592653589793238462643` is `3.141592653589793`) and an integer
past 64 bits too. A JSON text the query writes — `Sql::json(…)`, `CAST('…' AS jsonb)`, a string into a JSON
column — keeps its numbers in MySQL as well: they are put back as DECIMAL after MySQL reads the text
(`JSON_SET(CAST(? AS JSON), '$.a', CAST('1.50' AS DECIMAL(3, 2)))`), as PostgreSQL would keep them (`1e3` is
`1000`). One MySQL cannot keep exactly — more than 65 digits, more than 30 after the point — fails (E15).
What is already in a MySQL database, or text made JSON while the query runs (`CAST(t.text AS jsonb)`), MySQL
reads as it does: the library cannot give back digits it dropped. `->number()` is read without zeros after
the point in both databases (docs/ranges.md, «Десятичные без точности»).

**JSON made of values**, by the standard's functions:

| Object | String | Result |
|---|---|---|
| `Sql::jsonObject(['id' => $o->id])` | `JSON_OBJECT('id' VALUE o.id, …)` | an object; NULL is `null`, left out with `absent: true` / `ABSENT ON NULL` |
| `Sql::jsonArray([$o->id, 'a'])` | `JSON_ARRAY(o.id, 'a')` | an array; NULL is left out, `null` with `nulls: true` / `NULL ON NULL` |
| `$q->jsonArrayAgg($x, [[$o->id, true]])` | `JSON_ARRAYAGG(x ORDER BY o.id DESC)`, `o.json_arrayagg(x)` | the rows as an array, NULLs left out in the same way; NULL over no rows — `COALESCE(…, JSON_ARRAY())` |
| `$q->jsonObjectAgg($k, $x)` | `JSON_OBJECTAGG(k VALUE x)`, `o.json_objectagg(k, x)` | the rows as an object |

What is inside is the same from both databases: numbers with their digits, `true` and `false`, dates as
`2026-01-02` and `2026-01-02T10:20:30.5`, a moment with its offset, arrays and JSON as they are. MySQL knows no
booleans and writes dates otherwise, so for that the table is described; the columns of an undescribed one go in as
MySQL has them (`1`, `2026-01-02 10:20:30.000000`). A set, a range, a figure and a mixed interval are refused (E15).
The order of keys is the database's.

Two families of reading, each meaning what it means at its source:

**PostgreSQL's operators.**

| Object | String | Result |
|---|---|---|
| `->get('user', 0)` | `doc -> 'user' -> 0` | JSON; NULL when there is no such member or element (an index of what is not an array too) |
| `->get($u->lang)`, `->get('list', $o->n->minus(1))` | `doc -> u.lang`, `doc -> 'list' -> (o.n - 1)` | the key or the index is counted; NULL or below 0 — NULL |
| `->number()` | `CAST(doc -> 'age' AS numeric)`, `AS integer`, `AS double precision` | a JSON number; another kind of value — JSON null too — fails: "cannot cast jsonb string to type numeric" |
| `->bool()` | `CAST(doc -> 'ok' AS boolean)` | `true` / `false`; another kind fails |
| `->kind()` | `jsonb_typeof(doc)` | `'object'`, `'array'`, `'string'`, `'number'`, `'boolean'`, `'null'` |
| `->equals($json)`, `->in(…)`, `->same(…)` | `doc -> 'tags' = CAST('["a"]' AS jsonb)` | as JSON: `1` = `1.0`, the order of keys does not matter, `"1"` is not `1` |
| `->remove('to', 'zip')`, `->remove('tags', 0)` | `JSON_REMOVE(doc, '$.to.zip')`, `'$.tags[0]'` | without that member or element; what is not there changes nothing. The way is that of `->get()`, it may be counted |
| `->length()` | `JSON_ARRAY_LENGTH(doc -> 'tags')` | how many elements the list has |
| `->keys()` | `JSON_KEYS(doc)` | the names of the members, an array: the shorter first, then by the codes of the letters |
| `->stripNulls()` | `JSON_STRIP_NULLS(doc)` | without members that are null, at any depth; a null of a list stays. In MySQL, of objects in lists: more than some 200 KB fails, and so does a number with zeros at its end, `1.50`, that would be `1.5` |
| `->contains(['vip' => true])` | `doc @> CAST('{"vip": true}' AS json)`, `doc @> JSON_OBJECT('city' VALUE u.city)` | all of this is in it, whatever else is: below |
| `Sql::json($phpValue)` | `CAST('…' AS jsonb)` | `'a'` is the string `"a"`, `['a' => 1]` an object, `null` JSON null |

`->` binds tighter than any operator: `doc -> 'a' + 1` is `(doc -> 'a') + 1`, a key that is counted stands in brackets,
`doc -> ('price_' || u.lang)`. In PostgreSQL's own SQL it is the other way about, `doc -> ('a' + 1)`.

**What JSON holds** is described as columns are, and its members are then values of their types:

```php
$o = new Table('orders', columns: [
    'id' => Column::integer(),
    'data' => Column::json([
        'client' => Column::json(['name' => Column::text()]),
        'items' => Column::array(Column::json(['name' => Column::text(), 'price' => Column::decimal(10, 2)])),
    ]),
]);
$o->data->client->name;                 // a StringType
$item = Unnest::of($o->data->items);    // the list as rows
(new Rows())->from($o)->from($item)->select(['name' => $item->value()->name, 'price' => $item->value()->price]);
```

In strings the members are written by a dot, and the list is unnested into rows whose columns are the members:

```sql
SELECT o.data.client.name, o.data.items[1].price
FROM {$o} o
WHERE o.data.client.name = 'Ann'
```
```sql
SELECT o.id, i.name, i.price
FROM {$o} o, UNNEST(o.data.items) AS i
WHERE i.price > 5
```

- The first element is `[1]`, as of any array: `->at(1)`. In paths, `'$.items[0]'`, and after `->` it is 0.
- Past the end of the list is NULL, as a member that is not there; `[0]` is an error. (Of a column of arrays past the end is an error.)
- Any key: `o.data."a.b"`, `o.data."*"`.
- `UNNEST(o.data.items) AS u (item)` names the element itself: `item`, `item.name`. `WITH ORDINALITY` adds `i.ordinality`.
- `data.id` that may be the column `id` of a source `data` and the member `id` of a column `data` is refused: name the source otherwise.
- `SET data.client = 'Bob'` sets a member: below.
- JSON that is not described is read by JSON_VALUE, JSON_QUERY and JSON_TABLE, below.

- Not described: said where it is read, as `$table->column()` does, `$o->data->column('name', Column::text())`, `->column($u->lang, Column::text())`; of a list that is the JSON itself, `$json->asArray(Column::json([…]))`.
- A member that is not there or is JSON null is NULL. One of another kind fails, `"5"` for a number too, as in `asArray()`: `path()->value()` converts.
- Any type an array can hold: numbers, texts, booleans, dates `"2026-01-02"`, times, moments with their offset, uuids, intervals, enums, arrays, JSON.
- It says how JSON is read. What is written is not checked, and the database knows nothing of it: the column is created as any JSON one.
- An array of JSON is read, by `at()`, `count()`, `trim()` and `Unnest`; a column of such arrays is `Column::json()` itself.

**The members as rows**, when the names are not known beforehand, prices by goods:

```php
$m = Unnest::members($o->prices);       // {"tea": 5, "milk": 2.5}
(new Rows())->from($o)->from($m)->select(['good' => $m->key(), 'price' => $m->value()->number()]);
```
```sql
SELECT m.key AS good, CAST(m.value AS numeric) AS price FROM orders o, JSON_EACH(o.prices) AS m
```

The columns are `key`, `value` and `ordinality`, or as named: `JSON_EACH(…) WITH ORDINALITY AS m (good, price, n)`. The value of a member that
is JSON null is NULL, as an element of an array of JSON is.

`length()` of what is no list, `keys()` and `members()` of what is no object, `remove()` from a number or a text fail in both databases.

**Set**: `->merge([…])` is the same JSON with what the array names changed, and all the rest as it was; in a string each is set by its path.

```php
$rows->update($o, ['data' => $o->data->merge([
    'client' => 'x',
    'to' => ['zip' => '5'],
    'items' => [1 => ['price' => 10]],
])]);
```
```sql
UPDATE orders SET data.client = 'x', data.to.zip = '5', data.items[1].price = 10
```

- An array goes inside. Whole: `'to' => Sql::json(['zip' => '5'])` leaves the zip alone there; a PHP list, `'tags' => ['a', 'b']`, is a list written whole.
- `[1 => …]` is the first element. Which element or which name may be an expression: `'items' => ["{$o->n}" => ['price' => 10]]`, `data.items[o.n].price = 10`.
- A member that is not there is added; an object that is not there, or is NULL, is made. An element that is not there fails: "there is no element 3 of 2". So do a member of what is not an object and a number or a name that is NULL.
- What is described is checked: a name that is not described and a value of another kind are refused. `null` writes JSON null, it does not take the member away.
- Values read the row as it was. Two expressions may point at one element: the later is written after the earlier.
- JSON that is not described takes any names in `merge([…])`; in a string it is `data || CAST('{"a": 1}' AS json)`.

**Contains**: `->contains(['to' => ['city' => 'Haifa'], 'tags' => ['new']])`, `doc @> …`.

- An object has these members, a list these elements, in any order; what else is there does not matter.
- A list is not its element: `['tags' => 'new']` is not in `{"tags": ["new"]}`, `['tags' => ['new']]` is. Only of the JSON itself, a list, one element is asked, `$o->data->get('tags')->contains('new')`.
- What is described is checked, and dates and decimals are looked for as they are written.
- NULL gives NULL; a member that is not there — FALSE.
- MySQL's `JSON_CONTAINS` answers otherwise where there are lists, so it is not used: the kinds are looked at step by step. For that what is looked for is said in the query, with values of columns in it; whole JSON of another column is refused there (E15).

**Joined**: `->merge(Sql::json(['a' => 1]))`, `->merge($json)`, `doc || CAST('{"a": 1}' AS json)`. Of two objects — one with the members of both, the
second's instead of the first's (a member that is an object is taken whole); else one array of the elements of both,
what is not an array as one element: `[1] || 2` is `[1, 2]`. JSON `||` a text is refused: `CAST(doc AS text) || 'x'`.

**SQL/JSON of the standard.**

| Object | String |
|---|---|
| `->path('user', 'age')->value(SqlType::Integer)` | `JSON_VALUE(doc, '$.user.age' RETURNING integer ERROR ON ERROR)` |
| `->path('user', 'age')->value(SqlType::Integer, nullOnError: true)` | `… NULL ON ERROR` |
| `->path('user', 'age')->strict()->value(…)` | `JSON_VALUE(doc, 'strict $.user.age' …)` |
| `->path('user', 'tags')->exists()` | `JSON_EXISTS(doc, '$.user.tags')` (FALSE ON ERROR) |
| `->path('user')->query()` | `JSON_QUERY(doc, '$.user' ERROR ON ERROR)` — the one item: object, array, scalar, JSON null |
| `->path('list', 'n')->query(JsonWrapper::Unconditional)` | `JSON_QUERY(doc, '$.list.n' WITH WRAPPER ERROR ON ERROR)` — all the items in an array |
| `->path('a')->query(JsonWrapper::Conditional)` | `… WITH CONDITIONAL WRAPPER …` — one object or array as it is, else in an array |
| `->path('a')->query(nullOnError: true)` | `… NULL ON ERROR` |
| `->path('list', JsonStep::Each, 'n')->query(JsonWrapper::Unconditional)` | `JSON_QUERY(doc, '$.list[*].n' WITH WRAPPER ERROR ON ERROR)` — `[*]`, each element |
| `$t->text->isJson(JsonShape::Object)` | `text IS JSON OBJECT` (`VALUE`, `ARRAY`, `SCALAR`) |

**JSON_TABLE** of the standard: JSON as rows, read like any source.

```sql
SELECT o.id, t.n, t.name, t.price, t.tag
FROM orders o
JOIN JSON_TABLE(o.doc, '$.items[*]' COLUMNS (
    n FOR ORDINALITY,
    name text,                          -- no PATH: the member of this name, '$.name'
    price numeric(10, 2) PATH '$.price',
    at date PATH '$.sent.at',
    sizes json PATH '$.sizes',          -- a part of JSON; WITH WRAPPER, as in JSON_QUERY
    free boolean EXISTS PATH '$.free',
    NESTED PATH '$.tags[*]' COLUMNS (tag text PATH '$')
) ERROR ON ERROR) AS t ON t.price > 10
```

- The items its path finds are rows; a column is JSON_VALUE (of `json` — JSON_QUERY, with EXISTS — JSON_EXISTS) of the item, by their rules.
- An error is said to be an error or NULL: for the whole table, `COLUMNS (…) ERROR ON ERROR)`, or for a column, `price numeric PATH '$.price' NULL ON ERROR`; without either it is refused, as in JSON_VALUE.
- An item with nothing at the NESTED path is a row still, with NULLs; several NESTED beside one another give their rows one after another, as the standard has it, not each with each.
- `DEFAULT x ON EMPTY` is `COALESCE(t.price, 0)` where the column is read.
- In objects the same is `Unnest`: of described JSON `Unnest::of($o->doc->items)`, else `Unnest::of($o->doc->get('items')->asArray(Column::json()))` with `$item->value()->path('price')->value(…)`.

JSON_QUERY gives a part of JSON as JSON: nothing at the path is NULL (the standard's NULL ON EMPTY, the only
one supported), more than one item without a wrapper fails — "JSON_QUERY: 2 items, one expected" — or is NULL
with NULL ON ERROR (written in the string, as for JSON_VALUE). A lax path through an array finds an item in
each element, so `$.list.n` of `{"list": [{"n": 1}, {"n": 2}]}` is two items: WITH WRAPPER gives `[1, 2]`.
OMIT QUOTES (a string's text) is JSON_VALUE's job, and refused; so are EMPTY ARRAY / EMPTY OBJECT ON EMPTY.
PostgreSQL before 17 has no JSON_QUERY: both databases get it from their path functions.

JSON_VALUE converts as the standard casts: a string of digits is a number (`"18"` → 18), `"true"` a boolean,
a number has a text (`1.50` → `'1.5'`: zeros after the point dropped, as both databases agree only on that);
an integer rounds halves away from zero. No value at the path is NULL, JSON null is NULL. More than one item,
an object or array, a value that does not convert fails — "JSON_VALUE: an array is not a scalar" — or is NULL
with NULL ON ERROR. ON ERROR is written in the string: the standard's default, NULL, would hide what is wrong.
Numbers are read to 30 digits after the point and below 10^35 in absolute value — what MySQL's DECIMAL holds.

In objects a path is its steps — keys and indexes, as in `->get()`; the string `'$.user.age'` is the standard's
path language and lives only in the string syntax. There: `$` (the value itself), members `.name` and
`."any name"`, elements `[0]`, each element `[*]`; `lax` (the default) or `strict`. In a lax path
a member of an array is the member of each of its elements, `[0]` of what is not an array is that value,
what is missing is no value. Strict paths are PostgreSQL's (E15 in MySQL: it cannot tell their errors apart).
`.*`, filters, `last` and item methods are refused.

Refused with a hint: `->>` (the text of any value — the databases write numbers differently: use JSON_VALUE),
`#>`, `#>>`, `->'$.a'` (a key in PostgreSQL, a path in MySQL), MySQL's `JSON_EXTRACT`, `JSON_UNQUOTE`,
`JSON_CONTAINS`. JSON values have no order (`between()`, `greater()` are not offered).

A JSON value comes back to PHP as its text: keys sorted, `", "` and `": "` in both; numbers as each database
keeps them (PostgreSQL `1.50`, MySQL `1.5`).
