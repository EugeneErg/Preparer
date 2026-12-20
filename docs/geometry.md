# Геометрия

Решено 2026-12-21. Стандарт — SQL/MM Part 3 Spatial (ISO/IEC 13249-3), он же OGC Simple Features: фигуры
`POINT`, `LINESTRING`, `POLYGON`, `MULTI…`, `GEOMETRYCOLLECTION` и функции `ST_…`. MySQL 8 его реализует;
PostgreSQL — через расширение **PostGIS** (ставится отдельно, как `citext`: `CREATE EXTENSION postgis`).
Свои типы ядра PostgreSQL (`point`, `box`, `circle`, `polygon`, `path`, `lseg`, `line`) — отдельный шаг (Т1).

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
| `geometry()` | `geometry` | `GEOMETRY` |
| индекс `spatial: true` | `USING gist (col)` | `SPATIAL`, колонка `NOT NULL` (иначе E15) |
| значение туда | `ST_GeomFromWKB(…, srid)` | `ST_GeomFromWKB(…, srid, 'axis-order=long-lat')` |
| значение оттуда | EWKB | SRID + WKB |

- **Фигура** — `Geometry`: `type`, `coordinates` (точка `[x, y]`, линия — список точек, полигон — список
  колец, внешнее первым), `srid`, у коллекции `parts`. `Geometry::of('POINT(1 2)')` — из WKT (и
  `SRID=4326;…`), `(string)` — обратно; `Geometry::point()`, `lineString()`, `polygon()`… Только x и y: фигура
  с Z или M — ошибка. Кольцо замкнуто, линия — из двух точек и больше.
- **Порядок осей.** Всегда x, потом y; на Земле — долгота, потом широта. MySQL в WKT для 4326 пишет широту
  первой, PostGIS — долготу; библиотека передаёт WKB с `axis-order=long-lat`, и одна и та же `Geometry`
  — одно и то же место в обеих базах.
- **Границы Земли** (SRID 4326): долгота в ±180, широта в ±90. MySQL проверяет сам; в PostgreSQL у нашей
  колонки — CHECK; `Geometry` проверяет при создании.
- **`=`** — та же фигура: точка в точку, в том же порядке, в той же системе координат (в обеих базах).
- **Порядка у фигур нет**: PostGIS сортирует по рамкам, MySQL по байтам — `ORDER BY` фигуры — E15.
  Сортируйте по мере: координате, площади, расстоянию (функции — следующий шаг).
- Строкой — `geometry(Point, 4326)`, запись PostGIS. `point`, `polygon` строкой — это типы ядра PostgreSQL,
  не наши фигуры.
- Из схемы читаются фигура, SRID и индекс; колонка `geography` PostGIS читается как фигура (в запросах —
  `geometry`).

## 2. Расстояния на Земле (следующий шаг)

Плоскость считается одинаково. Земля — нет (Москва — Питер):

| | PostGIS | MySQL |
|---|---|---|
| по эллипсоиду | 636 254.79 м | 636 255.16 м |
| по шару, один радиус | 634 669.986219 | 634 669.986217 |

Решено: `distance()` — по эллипсоиду (расхождение формул ~0.00006%, описано), `sphereDistance()` — по шару
с одним радиусом, одинаково до миллиметра. `geometry` в SRID 4326 у PostGIS считает в градусах — мы на
Земле всегда в метрах (через `geography`).
