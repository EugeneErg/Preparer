# eugeneerg/preparer

Typed SQL query builder for PHP 8.2+. Sources (tables, arrays, unions, subqueries) and functions are objects; aliases, lifting values out of subqueries, correlation and LATERAL are computed by the compiler. Where a query is ambiguous, the compiler refuses instead of guessing.

Status: compiled for PostgreSQL and MySQL 8.0, and what one of them lacks is made of what it has or refused:

- SELECT with copies of a query and recursion, INTERSECT and EXCEPT, window functions, locks;
- INSERT with upsert, UPDATE, DELETE, MERGE, and the rows they changed (RETURNING);
- tables, views, indexes, partitions, sequences, triggers, functions and procedures;
- users, roles, rights, rights on rows.

Every case of the spec is also run on real PostgreSQL 16, 18 and MySQL 8.0, and queries made at random have to give the same rows in both.

```php
$query = Sql::select("
    SELECT u.name, o.count() AS orders
    FROM users u
    CORRELATE orders o ON o.user_id = u.id     -- the orders of each user: they neither filter nor multiply
    WHERE u.status = :status
", ['status' => $status]);

$compiled = (new PostgresCompiler())->compile($query);   // the SQL and its parameters

// run by eugeneerg/preparer-pdo
$db = new Connection($pdo);                // PostgreSQL or MySQL, version from the connection
$rows = $db->fetchAll($query);             // [['name' => 'Ann', 'orders' => 3], …] with PHP types
$db->execute($update);                     // affected rows
```

The package knows no driver. [eugeneerg/preparer-pdo](https://github.com/EugeneErg/preparer-pdo) runs it on PDO, with nested transactions and cursors; for another driver see [docs/plan.md](docs/plan.md).

Values come back by their column type, the same on every database: integer → `int`, numeric → `string` (no float rounding), boolean → `bool`, date-time → `DateTimeImmutable`.

- Rules and cases: [docs/placement.md](docs/placement.md)
- String syntax: [docs/syntax.md](docs/syntax.md); PHPStan rule against raw values in it: `extension.neon`
- DDL and the table schema that also types queries: [docs/ddl.md](docs/ddl.md)
- Sequences, numbers given out by the database: [docs/sequences.md](docs/sequences.md)
- Messages between connections: [docs/notify.md](docs/notify.md)
- Locks of a name and of a table: [docs/locks.md](docs/locks.md)
- What the database does with a query: [docs/explain.md](docs/explain.md)
- Tables in partitions: [docs/partitions.md](docs/partitions.md)
- Functions, aggregates, ROLLUP / CUBE: [docs/functions.md](docs/functions.md)
- Query copies and recursion, INTERSECT/EXCEPT, windows, upsert, locks: [docs/queries.md](docs/queries.md)
- MERGE: [docs/merge.md](docs/merge.md); rows a change returns: [docs/returning.md](docs/returning.md)
- Ranges: [docs/ranges.md](docs/ranges.md); intervals: [docs/intervals.md](docs/intervals.md); arrays: [docs/arrays.md](docs/arrays.md); addresses: [docs/inet.md](docs/inet.md); SET: [docs/set.md](docs/set.md); figures: [docs/geometry.md](docs/geometry.md)
- Search in texts: [docs/search.md](docs/search.md)
- How a statement is carried out, by any driver: [docs/plan.md](docs/plan.md)
- Arrays and lists of rows inside a row of the result: [docs/nested.md](docs/nested.md)
- Enums of PHP as values: [docs/enums.md](docs/enums.md)
- Bytes: [docs/bytes.md](docs/bytes.md)
- Functions and procedures of the database: [docs/routines.md](docs/routines.md); triggers: [docs/triggers.md](docs/triggers.md)
- Users, roles, rights; secrets in printed queries: [docs/access.md](docs/access.md); rights on rows: [docs/policies.md](docs/policies.md)
- Plan: [docs/roadmap.md](docs/roadmap.md)
- Executable specification: `tests/Placement`

```bash
composer install
vendor/bin/phpunit
# also run the compiled SQL on real databases (each is optional):
PREPARER_PG_DSN="pgsql:host=localhost;dbname=test;user=test;password=test" \
PREPARER_MYSQL_DSN="mysql:host=localhost;dbname=preparer_test;user=test;password=test" \
vendor/bin/phpunit
```

Some queries are made at random, the same ones every time, and both databases have to give the same rows. After a change in
how queries are written make many more of them:

```bash
RANDOM_SETS=100 vendor/bin/phpunit --filter Random tests/Integration
```

What changes is written under "Unreleased" of `CHANGELOG.md`; from time to time it is put under the versions it came out in:
`git fetch --tags && php scripts/changelog.php`.

`tests/Coverage/queries.txt` keeps a query for each thing the library can say, with its SQL of both databases. Add a line with
a query, or change how something is written, and let the file be written anew; what changed is then seen in its diff:

```bash
COVERAGE_WRITE=1 vendor/bin/phpunit tests/Coverage
```
