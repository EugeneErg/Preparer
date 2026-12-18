# eugeneerg/preparer

Typed SQL query builder for PHP 8.2+. Sources (tables, arrays, unions, subqueries) and functions are objects; aliases, lifting values out of subqueries, correlation and LATERAL are computed by the compiler. Where a query is ambiguous, the compiler refuses instead of guessing.

Status: the object API is in place; the PostgreSQL compiler is being written test by test.

- Rules and cases: [docs/placement.md](docs/placement.md)
- Executable specification: `tests/Placement`
- Previous code: branch `legacy-2023`

```bash
composer install
vendor/bin/phpunit
```
