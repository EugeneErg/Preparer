# eugeneerg/preparer

Typed SQL query builder for PHP 8.2+. Sources (tables, arrays, unions, subqueries) and functions are objects; aliases, lifting values out of subqueries, correlation and LATERAL are computed by the compiler. Where a query is ambiguous, the compiler refuses instead of guessing.

Status: the PostgreSQL compiler passes every case of the spec; the results are also checked on a real PostgreSQL 16.

- Rules and cases: [docs/placement.md](docs/placement.md)
- Executable specification: `tests/Placement`
- Previous code: tag `legacy-2023`

```bash
composer install
vendor/bin/phpunit
# also run the compiled SQL on a real database:
PREPARER_PG_DSN="pgsql:host=localhost;dbname=test;user=test;password=test" vendor/bin/phpunit
```
