# Геометрия

Решено 2026-12-21. Стандарт — SQL/MM Part 3 Spatial (ISO/IEC 13249-3), он же OGC Simple Features: фигуры
`POINT`, `LINESTRING`, `POLYGON`, `MULTI…`, `GEOMETRYCOLLECTION` и функции `ST_…`. MySQL 8 его реализует;
PostgreSQL — через расширение **PostGIS** (ставится отдельно, как `citext`: `CREATE EXTENSION postgis`).
Родные фигуры PostgreSQL — отдельные типы (Т2, docs/ddl.md), в MySQL повторены: `point` — `point()`, `polygon` —
цельный полигон `solidPolygon()`, `path` — ломаная `path()`, `lseg` — отрезок `segment()`, `box` — прямоугольник
`box()`, `circle` — круг `circle()`, `line` — бесконечная прямая `line()`.

## 1. Колонка и значение

```php
'at' => Column::geometry('Point', 4326),     // точки на Земле
'shape' => Column::geometry(),               // любая фигура в любой системе координат
new CreateIndex('places_at', $places, [$places->at], spatial: true);

new InsertQuery($places, new Values(['at' => Geometry::point(37.6, 55.75, 4326)]));
$q->where($places->at->equals('SRID=4326;POINT(37.6 55.75)'));
```
```sql
CREATE TABLE places (at geometry(Point, 4326) NOT NULL, shape geometry NULL)
```

| | PostgreSQL (PostGIS) | MySQL |
|---|---|---|
| `geometry('Point', 4326)` | `geometry(Point, 4326)` + CHECK границ Земли | `POINT SRID 4326` |
| `point()`, строкой `point` | `point` — без PostGIS | `POINT SRID 0` |
| `solidPolygon()`, строкой `polygon` | `polygon` | `POLYGON SRID 0` + CHECK `ST_NumInteriorRings = 0` |
| `path()`, строкой `path` | `path` | `GEOMETRY SRID 0` + CHECK: `LINESTRING`, замкнутая — одна замкнутая линия в `MULTILINESTRING` |
| `segment()`, строкой `lseg` | `lseg` | `LINESTRING SRID 0` + CHECK двух точек |
| `box()`, строкой `box` | `box` | `POLYGON SRID 0` + CHECK `box = ST_Envelope(box)` |
| `circle()`, строкой `circle` | `circle` | `LINESTRING(x y, r 0)` SRID 0 + CHECK: числа точные |
| `line()`, строкой `line` | `line` | `LINESTRING(a b, c 0)` SRID 0 + CHECK |
| `geometry()` | `geometry` | `GEOMETRY` |
| индекс `spatial: true` | `USING gist (col)` | `SPATIAL`, колонка `NOT NULL` (иначе E15) |
| значение туда | `ST_GeomFromWKB(…, srid)` | `ST_GeomFromWKB(…, srid, 'axis-order=long-lat')` |
| значение оттуда | EWKB | SRID + WKB |

- **Фигура** — `Geometry`: `type`, `coordinates` (точка `[x, y]`, линия — список точек, полигон — список
  колец, внешнее первым), `srid`, у коллекции `parts`. `Geometry::of('POINT(1 2)')` — из WKT (и
  `SRID=4326;…`), `(string)` — обратно; `Geometry::point()`, `lineString()`, `polygon()`… Высота и мера — ниже. Кольцо замкнуто, линия — из двух точек и больше.
- **Порядок осей.** Всегда x, потом y; на Земле — долгота, потом широта. MySQL в WKT для 4326 пишет широту
  первой, PostGIS — долготу; библиотека передаёт WKB с `axis-order=long-lat`, и одна и та же `Geometry`
  — одно и то же место в обеих базах.
- **Границы Земли** (SRID 4326): долгота в ±180, широта в ±90. MySQL проверяет сам; в PostgreSQL у нашей
  колонки — CHECK; `Geometry` проверяет при создании.
- **`=`** — та же фигура: точка в точку, в том же порядке, в той же системе координат (в обеих базах).
- **SRID 0** у колонки PostGIS держит CHECK `ST_SRID(…) = 0`: сам PostGIS пускает в `geometry(…, 0)` любой SRID.
- **Порядка у фигур нет**: PostGIS сортирует по рамкам, MySQL по байтам — `ORDER BY` фигуры — E15.
  Сортируйте по мере: координате, площади, расстоянию (функции — следующий шаг).
- Строкой — `geometry(Point, 4326)`, запись PostGIS; точка на плоскости — `point`.
- Из схемы читаются фигура, SRID и индекс; колонка `geography` PostGIS читается как фигура (в запросах —
  `geometry`).

### Высота и мера (Z и M)

Точка фигуры — это x и y, а в PostGIS ещё высота Z и своя мера M (время, расстояние по пути). Размерность — третий
аргумент колонки, `Dimension`; у фигуры она одна на все точки. MySQL хранит только x и y: остальное там — E15.

```php
'peak' => Column::geometry('Point', 4326, Dimension::XYZ),   // geometry(PointZ, 4326)
Geometry::point(86.925, 27.988, 4326, z: 8848.86);           // ->z(), ->m(); WKT: POINT Z (86.925 27.988 8848.86)
$t->peak->z();                                               // ST_Z(peak)
$t->column('shape', Column::geometry('Point', 0, Dimension::XYZ))->z();   // в колонке любые фигуры: сказать, какие тут
```

| | PostgreSQL |
|---|---|
| `geometry('Point', 4326)` — `Dimension::XY` | `geometry(Point, 4326)` |
| `XYZ`, `XYM`, `XYZM` | `geometry(PointZ, 4326)`, `PointM`, `PointZM` |
| `geometry()` — `Dimension::Any` | `geometry`: всё вперемешку, как у самого PostGIS |
| `geometry('Point', 4326, Dimension::Any)` | `geometry` + CHECK фигуры и SRID: такого типа у PostGIS нет |
| `geometry(null, null, Dimension::XY)` | `geometry` + CHECK `ST_CoordDim = 2` |

- **Тип один** (Т2, docs/ddl.md): расстояние, площадь, `contains()`, индекс — один и тот же запрос для любой
  размерности, и считают они по x и y. Длину на Земле PostGIS один считает с высотой — у нас и она без неё.
- **`z()`, `m()`, `distance3d()`** — только где высота (мера) известна: по описанию колонки, по значению или сказана
  в `column()` (docs/ddl.md). Иначе ошибка в PHP. Строка другой размерности, чем сказано, — ошибка базы: сам PostGIS дал бы NULL, а в
  `ST_3DDistance` счёл бы недостающую высоту любой.
- **`distance3d()`** (`ST_3DDistance`) — на плоскости; на Земле у PostGIS такого расстояния нет — ошибка.
- **`=`** сравнивает и высоту; фигуры заведомо разных размерностей не равны никогда — ошибка в PHP.
- **Запись** фигуры другой размерности в колонку — ошибка в PHP, где это известно, иначе — базы.

### Точка на плоскости

`point()` — `point` PostgreSQL: `x` и `y`, без системы координат и высоты. Точка стандарта — `geometry('Point', srid)`.

```php
'at' => Column::point()
Point::of(1, 2.5)                              // ->x, ->y
$t->at->withinDistance(Point::of(0, 0), 5);    // по индексу колонки, PostGIS не нужен
$t->at->figure();                              // она же точкой стандарта, SRID 0
```

В запросе это её точный текст `(1,2)`, поэтому работают `=`, `IN`, `GROUP BY`, `DISTINCT`, которых у `point` нет. С
другими точками меряется операторами ядра; `withinDistance()` — по GiST колонки (`at <@ circle(…)`, затем точное
расстояние: у круга допуск 0.000001). С другой фигурой (полигон содержит точку) — обе как фигуры стандарта, тут нужен PostGIS.

- Из фигуры стандарта записывается только точка в SRID 0 без высоты; другая фигура, SRID, высота, `POINT EMPTY` —
  ошибка: PostGIS отбросил бы их молча. Фигура из базы — только явно: `$t->shape->to(Column::point())`,
  `CAST(shape AS point)`; обратно — `figure()`, `CAST(at AS geometry)`.
- `NaN` и `Infinity` из существующих баз читаются.
- MySQL: `POINT SRID 0`. Прочитанная из схемы MySQL, такая колонка — `geometry('Point', 0)`: там это одно и то же.

### Цельный полигон

Один контур на плоскости, без дыр — `polygon` PostgreSQL. Полигон, у которого могут быть дыры, — `geometry('Polygon', 0)`.

```php
'zone' => Column::solidPolygon()
SolidPolygon::of([[0, 0], [4, 0], [4, 4]])      // вершины по одному разу, контур замыкается сам
$t->zone->equals($solid);                       // те же вершины в том же порядке; PostGIS не нужен
$t->zone->contains($point);                     // и within, intersects, distance, withinDistance, area
$t->zone->figure();                             // он же полигоном стандарта
```

- Меряется и встречается с другими фигурами как полигон стандарта: граница не внутри (у `@>` PostgreSQL — внутри).
  В PostgreSQL это PostGIS; индекс `spatial: true` — GiST по фигуре колонки. Родной индекс `gist (zone)` из
  существующей базы читается и создаётся как есть (`RawDdl`).
- Пишется и полигон стандарта без дыр, если он — значение PHP. Фигуру из базы (`SET zone = shape`) — нельзя: у неё могут
  быть дыры, а PostgreSQL отбросил бы их молча.
- Строкой: `polygon` — цельный, как в PostgreSQL; стандартный — `geometry(Polygon, 0)`. Колонка MySQL `POLYGON` из
  существующей базы — полигон стандарта, цельный узнаётся по CHECK.
- Из PostgreSQL читается и контур из одной-двух вершин; создать можно от трёх.

### Ломаная и отрезок

`path()` шире линии стандарта — она бывает замкнутой; `segment()` уже — ровно две точки. Поэтому это отдельные типы
(Т2), а линия стандарта — `geometry('LineString', 0)`.

```php
Path::open([[0, 0], [4, 0], [4, 3]])      // [(0,0),(4,0),(4,3)], длина 7
Path::closed([[0, 0], [4, 0], [4, 3]])    // ((0,0),(4,0),(4,3)), длина 12: последняя точка соединена с первой
Segment::of([0, 0], [3, 4])
$t->way->isClosed();
```

- Замкнутая ломаная — линия, а не площадь внутри неё: площадь — у `solidPolygon()`. Открытая, которая вернулась в
  начало, остаётся открытой: это разные значения.
- `=` — те же точки в том же порядке (и та же замкнутость). У PostgreSQL `path = path` сравнивает **число точек**.
- `figure()` замкнутой — линия, первая точка которой повторена в конце. PostGIS при переводе `path` замкнутость
  молча теряет; библиотека её сохраняет.
- MySQL: не JSON — он теряет последнюю цифру координаты (418 из 3000 случайных чисел), а `LINESTRING` точен.
- Функции и индекс — как у цельного полигона.

### Прямоугольник по осям

`box()` — `box` PostgreSQL: стороны вдоль осей, задаётся двумя противоположными углами в любом порядке.

```php
$box = Box::of([0, 0], [4, 5]);      // $box->min, $box->max
$t->area->equals($box);              // те же углы
$t->area->area()->equals(20);        // та же площадь
```

`=` — те же углы, как «та же фигура» у остальных. У PostgreSQL `box = box` сравнивает **площади** (и `(0,0)-(1,4)` «равен»
`(0,0)-(2,2)`): для этого `area()`. Прямоугольник стандарта вдоль осей записывается в `box`, повёрнутый — ошибка. Из
PostgreSQL читается и `box` нулевой ширины, создать такой нельзя: фигуры-площади из него нет.

### Круг

`circle()` — `circle` PostgreSQL: центр и радиус. Среди простых фигур стандарта круга нет, поэтому `figure()` — ошибка, а
функции у него свои, без PostGIS, с точками на плоскости (`point()`, `POINT(x y)` в SRID 0) и с кругами.

```php
$c = Circle::of([0, 0], 5);                  // ->center, ->radius
$t->zone->contains($t->at);                  // точка внутри; $t->at->within($t->zone)
$t->zone->distance(Point::of(6, 8));         // от края, внутри — 0
$t->zone->withinDistance($t->at, 100);       // PostgreSQL — по индексу колонки кругов
$t->zone->center(); $t->zone->radius(); $t->zone->area();
```
Строкой: `ST_Contains(zone, at)`, `ST_Distance`, `ST_DWithin`, `ST_Intersects`, `ST_Area`; `center(zone)`, `radius(zone)` — имена
PostgreSQL.

- **Точка на границе — не внутри**, как у всех наших фигур; `@>` PostgreSQL считает её внутренней (и с допуском
  0.000001) — он только для индекса, решают числа. Круг в круге может касаться края.
- **`=`** — те же центр и радиус; у PostgreSQL `circle = circle` сравнивает площади: для этого `area()`.
- Индекс `spatial: true` — GiST PostgreSQL; в MySQL колонка хранит числа, а не фигуру, — E15.

### Прямая

`line()` — `line` PostgreSQL: бесконечная прямая `ax + by + c = 0`. С двумя концами — `segment()`.

```php
Line::of(3, 4, 5); Line::through([0, 0], [1, 1]);
$t->road->distance($t->at);                  // до точки; withinDistance(); строкой ST_Distance(road, at)
```

- **`=`** — те же `a`, `b`, `c`: `{1,2,3}` и `{2,4,6}` — одна прямая, но разные значения (PostgreSQL сравнивает прямые с
  допуском).
- `a` и `b` не оба ноль; нулём PostgreSQL считает всё до 0.000001 — у нас так же и в MySQL.
- Индексов у прямых нет ни в одной базе. С другими фигурами не встречается — ошибка в PHP.

## 2. Функции

```php
$places->at->distance(Geometry::point(30.3, 59.94, 4326));   // 636 255 м
$places->at->sphereDistance(…);                               // 634 669.986 м, одинаково до мм
$zones->shape->contains($places->at);
```
```sql
SELECT ST_Distance(at, ST_GeomFromText('POINT(30.3 59.94)', 4326)) FROM places
```

| метод | строкой | на плоскости | на Земле (SRID 4326) |
|---|---|---|---|
| `distance()` | `ST_Distance` | в единицах плоскости | метры по эллипсоиду |
| `sphereDistance()` | `ST_DistanceSphere` (PostGIS) | E15 | метры по шару R = 6 371 008.7714 м, только точки (MySQL) |
| `area()`, `length()` | `ST_Area`, `ST_Length` | в единицах плоскости; 0, если площади (длины) нет; коллекция в MySQL — ошибка | м², м |
| `contains()`, `within()` | `ST_Contains`, `ST_Within` | | края — по Земле |
| `intersects()` | `ST_Intersects` | | края — по Земле |
| `withinDistance($p, 20000)` | `ST_DWithin(at, p, 20000)` (PostGIS) | в единицах плоскости | не дальше N метров; вторая фигура — точка (MySQL) |
| `x()`, `y()`, `srid()` | `ST_X`, `ST_Y`, `ST_SRID` | | x — долгота, y — широта |
| значение | `ST_GeomFromText('POINT(1 2)', 4326)` | | |

**Земля.** MySQL сам считает по SRID: в 4326 — метры, края фигур по Земле. PostGIS `geometry` в 4326
считает градусы на плоскости — мы переводим в `geography`: метры, края по Земле. Пример: полигон от (0, 0)
до (90, 60) и точка (45, 61) — внутри (край по Земле выгибается к северу до ~67°): так в MySQL и с
`geography`, а `geometry` PostGIS ответил бы «нет». `ST_Contains` у `geography` нет: «покрывает, и не одной
только границей» (`ST_Covers`, `ST_Boundary`) — граница не внутри, как в MySQL.

Где SRID известен до запроса (колонка с SRID, значение) — выбирается сразу (индекс работает); у колонки
любой системы — `CASE WHEN ST_SRID(x) = 4326 …` при выполнении. Фигуры двух разных известных SRID — ошибка.

**Точность на Земле** (Москва — Питер, 636 км):

| | PostGIS | MySQL |
|---|---|---|
| по эллипсоиду | 636 254.79 м | 636 255.16 м |
| по шару, один радиус | 634 669.986219 | 634 669.986217 |

По эллипсоиду формулы баз разные: ~0.00006% (37 см на 636 км), между фигурами (не точками) до ~0.001%.
По шару — одинаково, но шар отличается от Земли до 0.5%.

**Земля — это SRID 4326.** Другие географические системы (4258…) MySQL тоже считает по Земле, PostGIS
`geometry` — плоскостью: не используйте их (в PostgreSQL библиотека их не отличает).

**«Что рядом» по индексу** — `withinDistance()`: то же, что `distance() <= N`, но с индексом.
- PostgreSQL: `ST_DWithin`; на Земле — `geography`, и наш `spatial`-индекс колонки SRID 4326 строится на её
  `geography` (`USING gist ((CAST(at AS geography)))`), иначе `geometry` его не использует.
- MySQL: `ST_Distance` индекс не использует, поэтому сначала `ST_Intersects(at, ST_Buffer(p, N × 1.01))` —
  его индекс SPATIAL ищет (буфер — многоугольник в 32 стороны, вписанный в круг, потому шире на 1%), потом
  точная проверка `ST_Distance(at, p) <= N`.
- Проверено: те же точки, что `distance() <= N`, в обеих базах; EXPLAIN — индекс в обеих.
- Ближайшие N по порядку расстояния (`ORDER BY at <-> p` в PostGIS) — не сделано: у MySQL нет такого индекса.

**`x()`** в MySQL — `ST_X(ST_SRID(x, 0))`: в 4326 `ST_X` MySQL — широта, а с SRID 0 виден порядок хранения.
