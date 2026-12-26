# Пользователи, роли, права

Правило то же, что везде: одно API для PostgreSQL и MySQL 8.0; где одинаковые слова значат в базах разное, сохраняется смысл API — другими командами, где можно, отказом (E15), где нельзя. Права — на объектах библиотеки (таблицы, представления, колонки из схемы), а не на строках с именами.

## 1. Пользователи и роли

```php
$bob = new User('bob');                         // может входить
$app = new Role('app');                         // не может: набор прав
$db->execute(new CreateUser($bob, Secret::of($password), ifNotExists: true, connectionLimit: 5));
$db->execute(new CreateRole($app));
$db->execute((new AlterUser($bob))->password(Secret::of($new))->canLogin(false));
$db->execute(new RenameUser($bob, 'robert'));
$db->execute(new DropUser([$bob, $app], ifExists: true));
```

| | PostgreSQL | MySQL |
|---|---|---|
| пользователь / роль | `CREATE ROLE … LOGIN` / `NOLOGIN` | `CREATE USER` / `CREATE ROLE` |
| `ifNotExists` | блок `DO` с проверкой `pg_roles` (своего IF NOT EXISTS нет) | `IF NOT EXISTS` |
| `connectionLimit` (от 1; null — без ограничения; 0 и меньше — ошибка: 0 в PostgreSQL запрещает вход, в MySQL снимает предел — запрет входа это `canLogin(false)`) | `CONNECTION LIMIT n` (`-1` — без ограничения; строкой у нас — не указывать в `CREATE`, `CONNECTION LIMIT NULL` в `ALTER`) | `MAX_USER_CONNECTIONS` (`0` — без ограничения) |
| `canLogin(false)` | `NOLOGIN` | `ACCOUNT LOCK` — в обоих права остаются, входить нельзя |
| `validUntil` | `VALID UNTIL` — после даты войти нельзя | E15: истечение пароля в MySQL всё равно пускает сменить его |
| `superuser` | `SUPERUSER` | E15 |

**Хост.** В MySQL учётная запись — `'имя'@'хост'`. Хост необязателен: `null` (и `'%'`) — с любого хоста, ровно та запись, которую MySQL создаёт без хоста. В PostgreSQL хоста в SQL нет (адреса ограничивает `pg_hba.conf`): другой хост — E15. `'bob'@'localhost'` и `'bob'@'%'` в MySQL — разные пользователи; команды затрагивают только названного, остальные не угадываются и не перебираются.

**Пароли — `Secret`.** Параметром пароль передать нельзя (база не принимает их здесь), он пишется в текст. `CompiledQuery::printable()` — текст с подставленными значениями, который можно выполнить снова, но секреты в нём `'***'`; его же показывает `QueryException`. `Secret` годится и в обычных запросах: `->equals(Sql::secret($token))` — значение уходит параметром, в печати `'***'`. Сам объект при выводе (`echo`, `var_dump`) — тоже `***`.

## 2. Права на таблицы и колонки

```php
$db->execute(new Grant([Privilege::Select, Privilege::Insert], $users, [$app]));
$db->execute(new Grant([Privilege::Update], [$users->email, $users->name], [$app]));   // колонки одной таблицы
$db->execute(new Revoke([Privilege::Insert], $users, [$app], ifGranted: true));
```

- Кому — список (`[$app]`) или `Grantees::of($app, $bob)`; в `$grant->to` и `$revoke->from` всегда `Grantees`. Пустой список отвергается сразу, при создании `Grant` / `Revoke`, а не при компиляции.
- Права: `Select`, `Insert`, `Update`, `Delete`, `Truncate`, `References`, `Trigger`; `Privilege::all()` — все права на строки, одинаковые в обеих базах. Это не SQL-ный `ALL`: он значит разное (в MySQL включает ALTER и DROP).
- На колонки — `Select`, `Insert`, `Update`, `References`; колонки из схемы таблицы, опечатка видна в PHP.
- `Truncate` в MySQL — E15: там очистку даёт только DROP, право удалить таблицу.
- `withGrantOption` (передавать права дальше) в MySQL — E15: там это право на всё, что у получателя есть на объекте, а не на названные права. По той же причине `Revoke(grantOptionOnly: true)` в MySQL — E15.
- `cascade` (забрать и у тех, кому получатель передал) — только PostgreSQL.
- `ifGranted`: забрать отсутствующее право — не ошибка. PostgreSQL и так лишь предупреждает; MySQL без этого падает, с этим — `REVOKE IF EXISTS` (с 8.0.30).
- `Everyone` (PUBLIC) — только PostgreSQL.

## 3. Все таблицы схемы

Базы понимают «все таблицы схемы» по-разному, поэтому смысл называется явно:

```php
new Grant([Privilege::Select], TablesOf::existing('shop'), [$app]);          // те, что есть сейчас
new Grant([Privilege::Select], TablesOf::always('shop', $deploy), [$app]);   // и будущие
```

| | PostgreSQL | MySQL |
|---|---|---|
| `existing()` | `ON ALL TABLES IN SCHEMA` | E15: `shop.*` берёт и будущие |
| `always()` | `ON ALL TABLES IN SCHEMA` + `ALTER DEFAULT PRIVILEGES FOR ROLE …` | `ON shop.*` |

PostgreSQL привязывает права на будущие таблицы к тому, кто их создаёт, поэтому в `always()` создателей надо назвать; без них — E15. В MySQL владельцев нет, создатели не нужны.

## 4. Выдача ролей

```php
$db->execute(new GrantRole([$app], [$bob]));                    // права роли действуют сразу
$db->execute(new GrantRole([$audit], [$bob], inherit: false));  // включает сам: SET ROLE
$db->execute(new RevokeRole([$app], [$bob]));
```

В PostgreSQL выданная роль действует сразу. В MySQL — выключена, пока не станет ролью по умолчанию, а `SET DEFAULT ROLE` заменяет весь список. Поэтому в MySQL к `GRANT` добавляются команды, которые строят список в самой базе (текущие роли по умолчанию из `mysql.default_roles` плюс новые) и выполняют `SET DEFAULT ROLE` по нему: роли, которые кто-то намеренно оставил выключенными, такими и остаются. Нужно право читать `mysql.default_roles`. При `RevokeRole` MySQL сам убирает роль из ролей по умолчанию.

`inherit: false`: в MySQL — просто `GRANT`; в PostgreSQL — `WITH INHERIT FALSE`, с 16-й версии (раньше — E15; версию сервера передаёт `Connection`).

`withAdminOption` (выдавать роль дальше) — в обеих. `RevokeRole(adminOptionOnly: true)` — только PostgreSQL.

Права на отдельные строки — docs/policies.md.

## 5. Владельцы

`new ChangeOwner($users, $deploy)`, `new ChangeOwner('shop', $deploy)` для схемы — PostgreSQL; в MySQL владельцев нет — E15.

## Выполнение

Команд бывает несколько (права на будущие таблицы в PostgreSQL, роли по умолчанию в MySQL): `compile()` отдаёт их списком (`CompiledQuery::statements()`), `Connection::execute()` выполняет по порядку. Проверено на настоящих PostgreSQL 16 и MySQL 8.0.46: что сделали команды, тест читает из каталогов самих баз.
