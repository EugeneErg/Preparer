# Перечисления PHP

Значения перечисления пишутся в запрос и приходят из базы такими, какие они есть в PHP.

```php
enum Status: string
{
    case New = 'new';
    case Paid = 'paid';
}

$orders = new Table('orders', columns: [
    'id' => Column::integer()->primaryKey(),
    'status' => Column::enum(Status::class)->default(Status::New),
]);

$q = (new Rows())->from($orders)->where($orders->status->equals(Status::Paid));
$db->fetchAll($q->select(['id' => $orders->id, 'status' => $orders->status]));
// [['id' => 5, 'status' => Status::Paid]]
```

- `Column::enum(Status::class)` — `ENUM` базы: значения и их порядок берутся из перечисления. Сортировка — в порядке `case`.
- `Column::integer()->cases(Level::class)`, `Column::varchar(20)->cases(Status::class)` — колонка обычная, а значения — перечисление. Для перечисления чисел — только так: `ENUM` базы хранит тексты. База при этом ничего не проверяет.
- Перечисление принимают все места, где ждут значение: `equals()`, `in()`, `coalesce()`, `CASE`, `insert()`, `update()`, `Values`, `DEFAULT`, `Sql::value()`, параметр: `$db->fetchAll("… status = :status", ['status' => Status::Paid])`, элемент массива, член JSON.
- Перечисление приходит и из того, что из колонки взято: `min()`, `max()`, `coalesce(Status::New)`, `CASE`, подзапрос, `UNION`, `UNNEST`, окно, массив (`list<Status>`), описанный член JSON.
- Рядом со своим текстом это уже текст: `$orders->status->coalesce('нет')` вернёт строку.

Что отвергается:

- значение другого перечисления: `$orders->status->equals(Level::Low)`;
- текст, которого в перечислении нет, при записи: `['status' => 'lost']`;
- такой текст, прочитанный из базы: исключение назовёт колонку и значение. Молча он ни во что не превращается.

Таблица, прочитанная из базы (`$db->schema()->table('orders')`), о перечислении PHP не знает: в ней те же значения текстами.
