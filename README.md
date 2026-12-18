# eugeneerg/preparer

Typed SQL query builder for PHP 8.2+. Sources (tables, arrays, unions, subqueries) and functions are objects; aliases, lifting values out of subqueries, correlation and LATERAL are computed by the compiler. Where a query is ambiguous, the compiler refuses instead of guessing.

Status: SELECT, INSERT, UPDATE and DELETE compile for PostgreSQL and MySQL 8.0; every case of the spec is also run on real PostgreSQL 16 and MySQL 8.0.

```php
$ordersQ = Sql::select("SELECT FROM {$orders} WHERE {$orders}.user_id = {$users}.id");
$query = Sql::select("
    SELECT {$users}.name, {$ordersQ}.count() AS orders
    FROM {$users} CORRELATE JOIN {$ordersQ}
    WHERE {$users}.status = :status
", ['status' => $status]);

$compiled = (new PostgresCompiler())->compile($query);   // or new MySqlCompiler('8.0.36')
```

- Rules and cases: [docs/placement.md](docs/placement.md)
- String syntax: [docs/syntax.md](docs/syntax.md); PHPStan rule against raw values in it: `extension.neon`
- Executable specification: `tests/Placement`
- Previous code: tag `legacy-2023`

```bash
composer install
vendor/bin/phpunit
# also run the compiled SQL on real databases (each is optional):
PREPARER_PG_DSN="pgsql:host=localhost;dbname=test;user=test;password=test" \
PREPARER_MYSQL_DSN="mysql:host=localhost;dbname=preparer_test;user=test;password=test" \
vendor/bin/phpunit
```
