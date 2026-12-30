<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\PegParser\Expressions\Expression;
use EugeneErg\PegParser\Grammar;
use EugeneErg\PegParser\Peg;

/**
 * SQL with objects in it (docs/syntax.md) as a PEG. Only the shape is checked here; names, objects
 * and meaning are resolved by Builder.
 *
 * @internal
 */
final class SqlGrammar
{
    private const KEYWORDS = 'select|distinct|from|join|inner|left|right|full|outer|cross|correlate|on|where|group|by'
        . '|having|order|asc|desc|limit|offset|union|intersect|except|all|insert|into|values|update|set|delete|using|returning'
        . '|and|or|not|is|null|true|false|exists|as|count|sum|avg|min|max|in|like|between|case|when|then|else|end|extract'
        . '|with|for|over|ilike|interval|filter|separator|regexp|rlike|array|like_regex|flag|fetch|natural|lateral|window|default|do|tablesample';

    private static ?Grammar $statement = null;

    private static ?Grammar $expression = null;

    public static function statement(): Grammar
    {
        return self::$statement ??= new Grammar(self::rules(), 'statement', memoize: true);
    }

    public static function expression(): Grammar
    {
        return self::$expression ??= new Grammar(self::rules(), 'fragment', memoize: true);
    }

    /** @return array<string, Expression> */
    private static function rules(): array
    {
        return [
            'statement' => Peg::seq(
                Peg::choice(
                    Peg::ref('createTable'),
                    Peg::ref('createIndex'),
                    Peg::ref('createView'),
                    Peg::ref('createSchema'),
                    Peg::ref('createCollation'),
                    Peg::ref('dropCollation'),
                    Peg::ref('createDatabase'),
                    Peg::ref('createFunction'),
                    Peg::ref('dropFunction'),
                    Peg::ref('createProcedure'),
                    Peg::ref('dropProcedure'),
                    Peg::ref('call'),
                    Peg::ref('createTrigger'),
                    Peg::ref('dropTrigger'),
                    Peg::ref('createPolicy'),
                    Peg::ref('dropPolicy'),
                    Peg::ref('dropDatabase'),
                    Peg::ref('createSequence'),
                    Peg::ref('restartSequence'),
                    Peg::ref('dropSequence'),
                    Peg::ref('alterTable'),
                    Peg::ref('commentOn'),
                    Peg::ref('setConstraints'),
                    Peg::ref('dropTable'),
                    Peg::ref('dropIndex'),
                    Peg::ref('dropView'),
                    Peg::ref('dropSchema'),
                    Peg::ref('truncate'),
                    Peg::ref('analyzeTable'),
                    Peg::ref('refresh'),
                    Peg::ref('createUser'),
                    Peg::ref('alterUser'),
                    Peg::ref('dropUser'),
                    Peg::ref('renameUser'),
                    Peg::ref('grant'),
                    Peg::ref('revoke'),
                    Peg::ref('changeOwner'),
                    Peg::ref('setVariable'),
                    Peg::ref('lockTable'),
                    Peg::ref('notify'),
                    Peg::ref('listen'),
                    Peg::seq(Peg::optional(Peg::ref('explain')), Peg::optional(Peg::ref('with')), Peg::choice(Peg::ref('insert'), Peg::ref('update'), Peg::ref('delete'), Peg::ref('merge'))),
                    Peg::seq(Peg::optional(Peg::ref('explain')), Peg::ref('query')),
                ),
                self::ws(),
                Peg::optional(self::sym(';')),
                self::ws(),
                Peg::end(),
            ),
            // docs/explain.md
            'explain' => Peg::node('explain', self::kw('explain'), Peg::optional(Peg::token('analyze', self::kw('analyze')))),
            'fragment' => Peg::seq(Peg::ref('expr'), self::ws(), Peg::end()),

            // DDL (docs/ddl.md): the same objects as CreateTable, AlterTable…
            'createTable' => Peg::node(
                'createTable',
                self::kw('create'),
                Peg::optional(Peg::token('temporary', self::kw('temporary'))),
                self::kw('table'),
                Peg::optional(Peg::token('ifNotExists', Peg::seq(self::kw('if'), self::kw('not'), self::kw('exists')))),
                Peg::ref('ddlTarget'),
                Peg::optional(Peg::choice(
                    Peg::seq(
                        Peg::node('like', self::sym('('), self::kw('like'), Peg::ref('ddlTarget'), Peg::optional(Peg::token('all', Peg::seq(self::kw('including'), self::kw('all')))), self::sym(')')),
                        Peg::optional(Peg::ref('onCommit')),
                    ),
                    // CREATE TABLE t (a, b) AS …: the columns named here
                    Peg::node(
                        'as',
                        Peg::optional(Peg::ref('nameList')),
                        Peg::optional(Peg::ref('onCommit')),
                        self::kw('as'),
                        Peg::ref('query'),
                        Peg::optional(self::ws(Peg::token('data', Peg::pattern('with\s+(?:no\s+)?data\b', 'i')))),
                    ),
                    Peg::seq(Peg::node('definition', self::sym('('), Peg::ref('tableElement'), Peg::many(self::sym(','), Peg::ref('tableElement')), self::sym(')')), Peg::optional(Peg::ref('partitionBy')), Peg::optional(Peg::ref('onCommit'))),
                    Peg::ref('onCommit'),
                )),
            ),
            // PostgreSQL's words, all the partitions said with the table, as MySQL has them (docs/partitions.md)
            'partitionBy' => Peg::node(
                'partitionBy',
                self::kw('partition'),
                self::kw('by'),
                self::ws(Peg::token('kind', Peg::pattern('(?:range|list|hash)\b', 'i'))),
                self::sym('('),
                Peg::ref('name'),
                self::sym(')'),
                Peg::choice(
                    Peg::seq(self::kw('partitions'), Peg::ref('whole')),
                    Peg::seq(self::sym('('), Peg::ref('partition'), Peg::many(self::sym(','), Peg::ref('partition')), self::sym(')')),
                ),
            ),
            'partition' => Peg::node('partition', self::kw('partition'), Peg::ref('name'), Peg::choice(
                Peg::token('rest', self::kw('default')),
                Peg::seq(
                    self::kw('for'),
                    self::kw('values'),
                    Peg::choice(
                        Peg::node('from', self::kw('from'), self::sym('('), Peg::choice(self::kw('minvalue'), Peg::ref('sum')), self::sym(')'), self::kw('to'), self::sym('('), Peg::choice(Peg::token('endless', self::kw('maxvalue')), Peg::ref('sum')), self::sym(')')),
                        Peg::node('in', self::kw('in'), self::sym('('), Peg::ref('sum'), Peg::many(self::sym(','), Peg::ref('sum')), self::sym(')')),
                    ),
                ),
            )),
            'onCommit' => Peg::node('onCommit', self::kw('on'), self::kw('commit'), self::ws(Peg::token('what', Peg::pattern('(?:drop|(?:delete|preserve)\s+rows)\b', 'i')))),
            'ddlTarget' => Peg::node('ddlTarget', Peg::choice(
                Peg::ref('object'),
                Peg::seq(Peg::ref('name'), Peg::optional(self::sym('.'), Peg::ref('member name'))),
            )),
            'tableElement' => Peg::choice(Peg::ref('tableConstraint'), Peg::ref('tableIndex'), Peg::ref('columnDef')),
            // MySQL's: in CREATE TABLE and after ADD; in PostgreSQL a statement after it
            'tableIndex' => Peg::node('tableIndex', Peg::optional(Peg::token('unique', self::kw('unique'))), self::kw('index'), Peg::ref('name'), Peg::ref('indexOf')),
            'nullsEqual' => Peg::token('nullsEqual', Peg::seq(self::kw('nulls'), self::kw('not'), self::kw('distinct'))),
            'indexOf' => Peg::seq(
                Peg::optional(Peg::token('gin', Peg::seq(self::kw('using'), self::kw('gin')))),
                self::sym('('),
                Peg::ref('indexPart'),
                Peg::many(self::sym(','), Peg::ref('indexPart')),
                self::sym(')'),
                Peg::optional(Peg::node('include', self::kw('include'), Peg::ref('nameList'))),
                Peg::optional(Peg::ref('nullsEqual')),
                Peg::optional(Peg::node('indexWhere', self::kw('where'), Peg::ref('expr'))),
            ),
            'columnDef' => Peg::node('columnDef', Peg::ref('name'), Peg::ref('type'), Peg::many(Peg::ref('columnOption'))),
            'type' => Peg::node(
                'type',
                Peg::choice(
                    // timestamp(0) with time zone: its size stands in the middle
                    Peg::seq(
                        self::ws(Peg::token('typeName', Peg::pattern('(?:timestamp|time)\b', 'i'))),
                        Peg::optional(self::sym('('), self::ws(Peg::token('size', Peg::pattern('\d+'))), self::sym(')')),
                        self::ws(Peg::token('zone', Peg::pattern('with(?:out)?\s+time\s+zone\b', 'i'))),
                    ),
                    Peg::seq(self::ws(Peg::token('typeName', Peg::pattern(
                        '(?:double\s+precision|character\s+varying'
                        . '|interval\s+year\s+to\s+month|interval\s+day\s+to\s+second|[A-Za-z_]\w*)',
                        'i',
                    ))),
                    Peg::optional(self::sym('('), Peg::choice(
                        Peg::seq(self::ws(Peg::token('size', Peg::pattern('\d+'))), Peg::optional(self::sym(','), self::ws(Peg::token('size', Peg::pattern('\d+'))))),
                        // geometry(Point, 4326): PostGIS's spelling (docs/geometry.md)
                        Peg::seq(self::ws(Peg::token('shape', Peg::pattern('[A-Za-z]\w*'))), Peg::optional(self::sym(','), self::ws(Peg::token('size', Peg::pattern('\d+'))))),
                        // ENUM('a', 'b')
                        Peg::seq(self::ws(Peg::token('value', Peg::pattern("'(?:[^']|'')*'"))), Peg::many(self::sym(','), self::ws(Peg::token('value', Peg::pattern("'(?:[^']|'')*'"))))),
                    ), self::sym(')'))),
                ),
                Peg::optional(Peg::token('unsigned', self::kw('unsigned'))),
                Peg::optional(self::kw('collate'), self::ws(Peg::token('collation', Peg::pattern('[A-Za-z_]\w*')))),
                // T ARRAY[n] of the standard; T[] is PostgreSQL's spelling of it
                Peg::many(Peg::node('arrayOf', self::kw('array'), Peg::optional(self::sym('['), self::ws(Peg::token('max', Peg::pattern('\d+'))), self::sym(']')))),
                Peg::optional(Peg::token('brackets', Peg::seq(self::sym('['), self::sym(']')))),
            ),
            'columnOption' => Peg::choice(
                Peg::token('notNull', Peg::seq(self::kw('not'), self::kw('null'))),
                Peg::token('nullable', self::kw('null')),
                Peg::token('commented', Peg::seq(self::kw('comment'), self::ws(Peg::pattern("'(?:[^']|'')*+'")))), // refused: a statement of its own
                Peg::node('default', self::kw('default'), Peg::ref('sum')),
                Peg::token('identity', Peg::choice(
                    Peg::seq(self::kw('generated'), self::kw('by'), self::kw('default'), self::kw('as'), self::kw('identity')),
                    self::kw('auto_increment'),
                )),
                Peg::token('always', Peg::seq(self::kw('generated'), self::kw('always'), self::kw('as'), self::kw('identity'))),
                Peg::node(
                    'generated',
                    self::kw('generated'),
                    self::kw('always'),
                    self::kw('as'),
                    self::sym('('),
                    Peg::ref('expr'),
                    self::sym(')'),
                    Peg::optional(self::ws(Peg::token('kept', Peg::pattern('(?:stored|virtual)\b', 'i')))),
                ),
                Peg::token('primaryKey', Peg::seq(self::kw('primary'), self::kw('key'))),
                Peg::node('uniqueNulls', self::kw('unique'), Peg::ref('nullsEqual')),
                Peg::token('unique', self::kw('unique')),
                Peg::node('references', self::kw('references'), Peg::ref('ddlTarget'), Peg::optional(self::sym('('), Peg::ref('name'), self::sym(')')), Peg::many(Peg::ref('refAction'))),
                Peg::node('check', self::kw('check'), self::sym('('), Peg::ref('expr'), self::sym(')')),
                Peg::ref('deferrable'),
            ),
            // alone it is INITIALLY IMMEDIATE, as in the standard
            'deferrable' => Peg::node('deferrable', self::kw('deferrable'), Peg::optional(self::kw('initially'), self::ws(Peg::token('initially', Peg::pattern('(?:deferred|immediate)\b', 'i'))))),
            'setConstraints' => Peg::node(
                'setConstraints',
                self::kw('set'),
                self::kw('constraints'),
                Peg::choice(self::kw('all'), Peg::seq(Peg::ref('ddlTarget'), Peg::many(self::sym(','), Peg::ref('ddlTarget')))),
                self::ws(Peg::token('mode', Peg::pattern('(?:deferred|immediate)\b', 'i'))),
            ),
            'refAction' => Peg::node(
                'refAction',
                self::kw('on'),
                self::ws(Peg::token('event', Peg::pattern('(?:delete|update)\b', 'i'))),
                self::ws(Peg::token('action', Peg::pattern('(?:no\s+action|restrict|cascade|set\s+null|set\s+default)\b', 'i'))),
            ),
            'tableConstraint' => Peg::node(
                'tableConstraint',
                Peg::optional(self::kw('constraint'), Peg::node('constraintName', Peg::ref('name'))),
                Peg::choice(
                    Peg::node('primaryKey', self::kw('primary'), self::kw('key'), Peg::ref('nameList')),
                    // UNIQUE (room, during WITHOUT OVERLAPS) of the standard; WHERE (…) — of the rows it holds for, as EXCLUDE has it
                    Peg::node(
                        'withoutOverlaps',
                        self::kw('unique'),
                        self::sym('('),
                        Peg::many(Peg::ref('name'), self::sym(',')),
                        Peg::ref('name'),
                        self::kw('without'),
                        self::kw('overlaps'),
                        self::sym(')'),
                        Peg::optional(self::kw('where'), self::sym('('), Peg::ref('expr'), self::sym(')')),
                    ),
                    Peg::node('exclude', self::kw('exclude'), Peg::pattern("(?:[^()']|'[^']*'|(\\((?:[^()']|'[^']*'|(?1))*\\)))*")), // refused: one spelling
                    Peg::node('unique', self::kw('unique'), Peg::optional(Peg::ref('nullsEqual')), Peg::ref('nameList')),
                    Peg::node(
                        'foreignKey',
                        self::kw('foreign'),
                        self::kw('key'),
                        Peg::ref('nameList'),
                        self::kw('references'),
                        Peg::ref('ddlTarget'),
                        Peg::ref('nameList'),
                        Peg::many(Peg::ref('refAction')),
                    ),
                    Peg::node('check', self::kw('check'), self::sym('('), Peg::ref('expr'), self::sym(')')),
                ),
                Peg::optional(Peg::ref('deferrable')),
            ),
            'nameList' => Peg::node('nameList', self::sym('('), Peg::ref('name'), Peg::many(self::sym(','), Peg::ref('name')), self::sym(')')),
            'alterTable' => Peg::node(
                'alterTable',
                self::kw('alter'),
                self::kw('table'),
                Peg::ref('ddlTarget'),
                Peg::choice(
                    Peg::node('renameTable', self::kw('rename'), self::kw('to'), Peg::ref('name')),
                    Peg::seq(Peg::ref('alteration'), Peg::many(self::sym(','), Peg::ref('alteration'))),
                ),
            ),
            // COMMENT ON TABLE t IS 'x', COMMENT ON COLUMN [s.]t.a IS 'x' of PostgreSQL; the standard has none
            'commentOn' => Peg::node(
                'commentOn',
                self::kw('comment'),
                self::kw('on'),
                Peg::choice(
                    Peg::seq(self::kw('table'), Peg::ref('ddlTarget')),
                    Peg::node('commentColumn', self::kw('column'), Peg::choice(Peg::ref('object'), Peg::ref('name')), self::sym('.'), Peg::ref('member name'), Peg::optional(self::sym('.'), Peg::ref('member name'))),
                ),
                self::kw('is'),
                Peg::choice(Peg::token('none', self::kw('null')), self::ws(Peg::token('text', Peg::pattern("'(?<value>(?:[^']|'')*+)'")))),
            ),
            // of MySQL: PostgreSQL has no places of columns
            'place' => Peg::node('place', Peg::choice(Peg::token('first', self::kw('first')), Peg::seq(self::kw('after'), Peg::ref('name')))),
            'alteration' => Peg::choice(
                Peg::node('rowSecurity', self::ws(Peg::token('word', Peg::pattern('(?:enable|disable|force|no\s+force)\b', 'i'))), self::kw('row'), self::kw('level'), self::kw('security')),
                Peg::node('addPartition', self::kw('add'), Peg::ref('partition')),
                Peg::node('dropPartition', self::kw('drop'), self::kw('partition'), Peg::ref('name')),
                Peg::node('detachPartition', self::kw('detach'), self::kw('partition'), Peg::ref('name')),
                Peg::node('addConstraint', self::kw('add'), Peg::ref('tableConstraint')),
                Peg::node('addIndex', self::kw('add'), Peg::ref('tableIndex')),
                Peg::node('dropIndexOf', self::kw('drop'), self::kw('index'), Peg::ref('name')),
                Peg::node('renameIndex', self::kw('rename'), self::kw('index'), Peg::ref('name'), self::kw('to'), Peg::ref('name')),
                Peg::node('addColumn', self::kw('add'), Peg::optional(self::kw('column')), Peg::ref('columnDef'), Peg::optional(Peg::ref('place'))),
                Peg::node('dropConstraint', self::kw('drop'), self::kw('constraint'), Peg::ref('name')),
                Peg::node('dropColumn', self::kw('drop'), Peg::optional(self::kw('column')), Peg::ref('name')),
                Peg::node('renameColumn', self::kw('rename'), Peg::optional(self::kw('column')), Peg::ref('name'), self::kw('to'), Peg::ref('name')),
                Peg::node('modifyColumn', self::kw('modify'), Peg::optional(self::kw('column')), Peg::ref('columnDef'), Peg::optional(Peg::ref('place'))),
                Peg::node('alterColumn', self::kw('alter'), Peg::optional(self::kw('column')), Peg::ref('name'), Peg::choice(
                    Peg::node('setType', Peg::optional(self::kw('set'), self::kw('data')), self::kw('type'), Peg::ref('type'), Peg::optional(Peg::node('using', self::kw('using'), Peg::ref('expr')))),
                    Peg::token('setNotNull', Peg::seq(self::kw('set'), self::kw('not'), self::kw('null'))),
                    Peg::token('dropNotNull', Peg::seq(self::kw('drop'), self::kw('not'), self::kw('null'))),
                    Peg::node('setDefault', self::kw('set'), self::kw('default'), Peg::ref('sum')),
                    Peg::token('dropDefault', Peg::seq(self::kw('drop'), self::kw('default'))),
                )),
            ),
            // docs/locks.md
            'notify' => Peg::node('notify', self::kw('notify'), Peg::ref('name'), Peg::optional(self::sym(','), Peg::ref('expr'))),
            'listen' => Peg::node('listen', Peg::choice(self::kw('listen'), Peg::token('no', self::kw('unlisten'))), Peg::choice(Peg::token('all', self::sym('*')), Peg::ref('name'))),
            'lockTable' => Peg::node(
                'lockTable',
                self::kw('lock'),
                Peg::optional(self::kw('table')),
                Peg::ref('ddlTarget'),
                Peg::many(self::sym(','), Peg::ref('ddlTarget')),
                Peg::optional(
                    self::kw('in'),
                    self::ws(Peg::token('mode', Peg::pattern('(?:access\s+(?:share|exclusive)|row\s+(?:share|exclusive)|share\s+(?:update|row)\s+exclusive|share|exclusive)\b', 'i'))),
                    self::kw('mode'),
                ),
                Peg::optional(Peg::token('noWait', self::kw('nowait'))),
            ),
            'dropTable' => Peg::node(
                'dropTable',
                self::kw('drop'),
                Peg::optional(Peg::token('temporary', self::kw('temporary'))),
                self::kw('table'),
                Peg::optional(Peg::token('ifExists', Peg::seq(self::kw('if'), self::kw('exists')))),
                Peg::ref('ddlTarget'),
                Peg::many(self::sym(','), Peg::ref('ddlTarget')),
                Peg::optional(Peg::token('cascade', self::kw('cascade'))),
            ),
            // docs/explain.md
            'analyzeTable' => Peg::node(
                'analyzeTable',
                self::kw('analyze'),
                Peg::optional(Peg::token('word', self::kw('table'))),
                Peg::ref('ddlTarget'),
                Peg::optional(self::sym('('), Peg::ref('name'), Peg::many(self::sym(','), Peg::ref('name')), self::sym(')')),
                Peg::many(self::sym(','), Peg::ref('ddlTarget')),
            ),
            'truncate' => Peg::node(
                'truncate',
                self::kw('truncate'),
                Peg::optional(self::kw('table')),
                Peg::ref('ddlTarget'),
                Peg::many(self::sym(','), Peg::ref('ddlTarget')),
                Peg::optional(self::ws(Peg::token('identity', Peg::pattern('(?:restart|continue)\s+identity\b', 'i')))),
                Peg::optional(Peg::token('cascade', self::kw('cascade'))),
            ),
            'createIndex' => Peg::node(
                'createIndex',
                self::kw('create'),
                Peg::optional(Peg::token('unique', self::kw('unique'))),
                self::kw('index'),
                Peg::optional(Peg::token('concurrently', self::kw('concurrently'))),
                Peg::optional(Peg::token('ifNotExists', Peg::seq(self::kw('if'), self::kw('not'), self::kw('exists')))),
                Peg::ref('name'),
                self::kw('on'),
                Peg::ref('ddlTarget'),
                Peg::ref('indexOf'),
            ),
            'indexPart' => Peg::node(
                'indexPart',
                Peg::ref('expr'),
                Peg::optional(self::ws(Peg::token('direction', Peg::pattern('(?:asc|desc)\\b', 'i')))),
                Peg::optional(self::ws(Peg::token('nulls', Peg::pattern('nulls\\s+(?:first|last)\\b', 'i')))),
            ),
            'dropIndex' => Peg::node(
                'dropIndex',
                self::kw('drop'),
                self::kw('index'),
                Peg::optional(Peg::token('ifExists', Peg::seq(self::kw('if'), self::kw('exists')))),
                Peg::ref('name'),
                self::kw('on'),
                Peg::ref('ddlTarget'),
            ),
            'createView' => Peg::node(
                'createView',
                self::kw('create'),
                Peg::optional(Peg::token('orReplace', Peg::seq(self::kw('or'), self::kw('replace')))),
                Peg::optional(Peg::token('materialized', self::kw('materialized'))),
                self::kw('view'),
                Peg::ref('ddlTarget'),
                Peg::optional(Peg::ref('nameList')),
                self::kw('as'),
                Peg::ref('query'),
                Peg::optional(self::ws(Peg::token('checkOption', Peg::pattern('with\s+(?:(?:local|cascaded)\s+)?check\s+option\b', 'i')))),
            ),
            'dropView' => Peg::node(
                'dropView',
                self::kw('drop'),
                Peg::optional(Peg::token('materialized', self::kw('materialized'))),
                self::kw('view'),
                Peg::optional(Peg::token('ifExists', Peg::seq(self::kw('if'), self::kw('exists')))),
                Peg::ref('ddlTarget'),
                Peg::optional(Peg::token('cascade', self::kw('cascade'))),
            ),
            'refresh' => Peg::node('refresh', self::kw('refresh'), self::kw('materialized'), self::kw('view'), Peg::ref('ddlTarget')),
            // CREATE FUNCTION f (a integer, …) RETURNS integer RETURN a + 1 | RETURN (SELECT …) | BEGIN … END
            'createFunction' => Peg::node(
                'createFunction',
                self::kw('create'),
                Peg::optional(Peg::token('orReplace', Peg::seq(self::kw('or'), self::kw('replace')))),
                self::kw('function'),
                Peg::ref('ddlTarget'),
                Peg::optional(Peg::node(
                    'signature',
                    self::sym('('),
                    Peg::optional(Peg::ref('parameter'), Peg::many(self::sym(','), Peg::ref('parameter'))),
                    self::sym(')'),
                    self::kw('returns'),
                    Peg::ref('type'),
                )),
                Peg::choice(
                    Peg::seq(self::kw('return'), Peg::ref('value')),
                    Peg::node('begin', self::kw('begin'), Peg::many(Peg::ref('routineStep')), self::kw('end')),
                ),
            ),
            'value' => Peg::node('value', Peg::choice(Peg::seq(self::sym('('), Peg::ref('query'), self::sym(')')), Peg::ref('expr'))),
            // the statements of SQL/PSM (docs/routines.md)
            // SET {$user} = 5: a variable of the connection (docs/routines.md)
            'setVariable' => Peg::node('setVariable', self::kw('set'), Peg::ref('object'), self::sym('='), Peg::ref('expr')),
            'routineStep' => Peg::seq(Peg::choice(
                Peg::ref('callStep'),
                Peg::node('change', Peg::optional(Peg::ref('with')), Peg::choice(Peg::ref('insert'), Peg::ref('update'), Peg::ref('delete'))),
                Peg::node('declare', self::kw('declare'), Peg::ref('name'), Peg::ref('type'), Peg::optional(self::kw('default'), Peg::ref('value'))),
                Peg::node('assignVariable', self::kw('set'), Peg::ref('name'), Peg::optional(Peg::ref('ofRow')), self::sym('='), Peg::ref('value')),
                Peg::node(
                    'if',
                    self::kw('if'),
                    Peg::ref('branch'),
                    Peg::many(self::kw('elseif'), Peg::ref('branch')),
                    Peg::optional(Peg::node('else', self::kw('else'), Peg::many(Peg::ref('routineStep')))),
                    self::kw('end'),
                    self::kw('if'),
                ),
                Peg::node('while', Peg::optional(Peg::ref('label')), self::kw('while'), Peg::ref('expr'), self::kw('do'), Peg::ref('loopSteps'), self::kw('end'), self::kw('while'), Peg::optional(Peg::node('labelAgain', Peg::ref('name')))),
                Peg::node('forRows', Peg::optional(Peg::ref('label')), self::kw('for'), Peg::ref('name'), self::kw('as'), Peg::ref('query'), self::kw('do'), Peg::ref('loopSteps'), self::kw('end'), self::kw('for'), Peg::optional(Peg::node('labelAgain', Peg::ref('name')))),
                Peg::node('leave', Peg::choice(self::kw('leave'), Peg::token('next', self::kw('iterate'))), Peg::ref('name')),
                Peg::ref('notify'),
                Peg::node('signal', self::kw('signal'), self::kw('sqlstate'), self::ws(Peg::token('state', Peg::pattern("'[^']*'"))), self::kw('set'), self::kw('message_text'), self::sym('='), Peg::ref('expr')),
                Peg::node('returnValue', self::kw('return'), Peg::ref('value')),
            ), self::sym(';')),
            // CALL {$pay}(id, 100, r): all the parameters, a variable for OUT
            'callStep' => Peg::node('callStep', self::kw('call'), Peg::ref('object'), self::sym('('), Peg::optional(Peg::ref('value'), Peg::many(self::sym(','), Peg::ref('value'))), self::sym(')')),
            'branch' => Peg::node('branch', Peg::ref('expr'), self::kw('then'), Peg::many(Peg::ref('routineStep'))),
            'loopSteps' => Peg::node('steps', Peg::many(Peg::ref('routineStep'))),
            'label' => Peg::node('label', Peg::ref('name'), self::sym(':')),
            'parameter' => Peg::node('parameter', Peg::ref('name'), Peg::ref('type')),
            'dropFunction' => Peg::node(
                'dropFunction',
                self::kw('drop'),
                self::kw('function'),
                Peg::optional(Peg::token('ifExists', Peg::seq(self::kw('if'), self::kw('exists')))),
                Peg::ref('ddlTarget'),
            ),
            // CREATE PROCEDURE p (IN a integer, OUT b text) BEGIN … END, or one statement without BEGIN
            'createProcedure' => Peg::node(
                'createProcedure',
                self::kw('create'),
                Peg::optional(Peg::token('orReplace', Peg::seq(self::kw('or'), self::kw('replace')))),
                self::kw('procedure'),
                Peg::ref('ddlTarget'),
                self::sym('('),
                Peg::optional(Peg::ref('procedureParameter'), Peg::many(self::sym(','), Peg::ref('procedureParameter'))),
                self::sym(')'),
                Peg::choice(
                    Peg::node('begin', self::kw('begin'), Peg::many(Peg::ref('routineStep')), self::kw('end')),
                    Peg::node('begin', Peg::choice(
                        Peg::node('change', Peg::optional(Peg::ref('with')), Peg::choice(Peg::ref('insert'), Peg::ref('update'), Peg::ref('delete'))),
                        Peg::node('assignVariable', self::kw('set'), Peg::ref('name'), self::sym('='), Peg::ref('value')),
                        Peg::ref('callStep'),
                    )),
                ),
            ),
            'procedureParameter' => Peg::node('parameter', Peg::optional(self::ws(Peg::token('mode', Peg::pattern('(?:inout|in|out)\b', 'i')))), Peg::ref('name'), Peg::ref('type')),
            'dropProcedure' => Peg::node(
                'dropProcedure',
                self::kw('drop'),
                self::kw('procedure'),
                Peg::optional(Peg::token('ifExists', Peg::seq(self::kw('if'), self::kw('exists')))),
                Peg::ref('ddlTarget'),
            ),
            // CALL {$pay}(5, 100): the values it takes, not those it gives back
            'call' => Peg::node('call', self::kw('call'), Peg::ref('object'), self::sym('('), Peg::optional(Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr'))), self::sym(')')),
            // of the standard, with NEW and OLD of both databases (docs/triggers.md)
            'createTrigger' => Peg::node(
                'createTrigger',
                self::kw('create'),
                Peg::optional(Peg::token('orReplace', Peg::seq(self::kw('or'), self::kw('replace')))),
                self::kw('trigger'),
                Peg::ref('name'),
                self::ws(Peg::token('time', Peg::pattern('(?:before|after)\b', 'i'))),
                Peg::ref('triggerChange'),
                Peg::many(self::kw('or'), Peg::ref('triggerChange')),
                self::kw('on'),
                Peg::ref('ddlTarget'),
                Peg::optional(self::kw('referencing'), Peg::ref('changedRows'), Peg::optional(Peg::ref('changedRows'))),
                self::kw('for'),
                self::kw('each'),
                Peg::choice(self::kw('row'), Peg::token('statement', self::kw('statement'))),
                Peg::optional(Peg::node('when', self::kw('when'), self::sym('('), Peg::ref('expr'), self::sym(')'))),
                Peg::choice(
                    Peg::node('begin', self::kw('begin'), Peg::many(Peg::ref('routineStep')), self::kw('end')),
                    // one statement without BEGIN
                    Peg::node('begin', Peg::choice(
                        Peg::node('change', Peg::optional(Peg::ref('with')), Peg::choice(Peg::ref('insert'), Peg::ref('update'), Peg::ref('delete'))),
                        Peg::node('assignVariable', self::kw('set'), Peg::ref('name'), Peg::ref('ofRow'), self::sym('='), Peg::ref('value')),
                        Peg::ref('callStep'),
                    )),
                ),
            ),
            'changedRows' => Peg::node('changedRows', self::ws(Peg::token('word', Peg::pattern('(?:new|old)\b', 'i'))), self::kw('table'), Peg::optional(self::kw('as')), Peg::ref('name')),
            'ofRow' => Peg::node('ofRow', self::sym('.'), Peg::ref('member name')),
            'triggerChange' => Peg::node('change', self::ws(Peg::token('word', Peg::pattern('(?:insert|update|delete)\b', 'i'))), Peg::optional(self::kw('of'), Peg::ref('name'), Peg::many(self::sym(','), Peg::ref('name')))),
            'dropTrigger' => Peg::node(
                'dropTrigger',
                self::kw('drop'),
                self::kw('trigger'),
                Peg::optional(Peg::token('ifExists', Peg::seq(self::kw('if'), self::kw('exists')))),
                Peg::ref('name'),
                self::kw('on'),
                Peg::ref('ddlTarget'),
            ),
            // of PostgreSQL (docs/policies.md)
            'createPolicy' => Peg::node(
                'createPolicy',
                self::kw('create'),
                Peg::optional(Peg::token('orReplace', Peg::seq(self::kw('or'), self::kw('replace')))),
                self::kw('policy'),
                Peg::ref('name'),
                self::kw('on'),
                Peg::ref('ddlTarget'),
                Peg::optional(self::kw('as'), Peg::choice(self::kw('permissive'), Peg::token('restrictive', self::kw('restrictive')))),
                Peg::optional(self::kw('for'), Peg::choice(self::kw('all'), self::ws(Peg::token('for', Peg::pattern('(?:select|insert|update|delete)\b', 'i'))))),
                Peg::optional(self::kw('to'), Peg::node('grantees', Peg::ref('account'), Peg::many(self::sym(','), Peg::ref('account')))),
                Peg::optional(Peg::node('using', self::kw('using'), self::sym('('), Peg::ref('expr'), self::sym(')'))),
                Peg::optional(Peg::node('withCheck', self::kw('with'), self::kw('check'), self::sym('('), Peg::ref('expr'), self::sym(')'))),
            ),
            'dropPolicy' => Peg::node(
                'dropPolicy',
                self::kw('drop'),
                self::kw('policy'),
                Peg::optional(Peg::token('ifExists', Peg::seq(self::kw('if'), self::kw('exists')))),
                Peg::ref('name'),
                self::kw('on'),
                Peg::ref('ddlTarget'),
            ),
            'createDatabase' => Peg::node('createDatabase', self::kw('create'), self::kw('database'), Peg::ref('name')),
            'dropDatabase' => Peg::node(
                'dropDatabase',
                self::kw('drop'),
                self::kw('database'),
                Peg::optional(Peg::token('ifExists', Peg::seq(self::kw('if'), self::kw('exists')))),
                Peg::ref('name'),
            ),
            // CREATE COLLATION natural (provider = icu, locale = 'en-u-kn-true')
            'createCollation' => Peg::node(
                'createCollation',
                self::kw('create'),
                self::kw('collation'),
                Peg::optional(Peg::token('ifNotExists', Peg::seq(self::kw('if'), self::kw('not'), self::kw('exists')))),
                Peg::ref('name'),
                self::sym('('),
                Peg::ref('collationOption'),
                Peg::many(self::sym(','), Peg::ref('collationOption')),
                self::sym(')'),
            ),
            'collationOption' => Peg::node(
                'collationOption',
                self::ws(Peg::token('option', Peg::pattern('[a-z_]+\b', 'i'))),
                self::sym('='),
                Peg::choice(self::ws(Peg::token('text', Peg::pattern("'[^']*'"))), self::ws(Peg::token('word', Peg::pattern('[a-z]+\b', 'i')))),
            ),
            'dropCollation' => Peg::node(
                'dropCollation',
                self::kw('drop'),
                self::kw('collation'),
                Peg::optional(Peg::token('ifExists', Peg::seq(self::kw('if'), self::kw('exists')))),
                Peg::ref('name'),
                Peg::optional(Peg::token('cascade', self::kw('cascade'))),
            ),
            'createSequence' => Peg::node(
                'createSequence',
                self::kw('create'),
                self::kw('sequence'),
                Peg::optional(Peg::token('ifNotExists', Peg::seq(self::kw('if'), self::kw('not'), self::kw('exists')))),
                Peg::ref('ddlTarget'),
                Peg::many(Peg::choice(
                    Peg::node('start', self::kw('start'), self::kw('with'), Peg::ref('whole')),
                    Peg::node('step', self::kw('increment'), self::kw('by'), Peg::ref('whole')),
                )),
            ),
            'restartSequence' => Peg::node(
                'restartSequence',
                self::kw('alter'),
                self::kw('sequence'),
                Peg::ref('ddlTarget'),
                self::kw('restart'),
                Peg::optional(self::kw('with'), Peg::ref('whole')),
            ),
            'dropSequence' => Peg::node(
                'dropSequence',
                self::kw('drop'),
                self::kw('sequence'),
                Peg::optional(Peg::token('ifExists', Peg::seq(self::kw('if'), self::kw('exists')))),
                Peg::ref('ddlTarget'),
                Peg::optional(Peg::token('cascade', self::kw('cascade'))),
            ),
            'whole' => self::ws(Peg::token('whole', Peg::pattern('-?\d+'))),
            'createSchema' => Peg::node(
                'createSchema',
                self::kw('create'),
                self::kw('schema'),
                Peg::optional(Peg::token('ifNotExists', Peg::seq(self::kw('if'), self::kw('not'), self::kw('exists')))),
                Peg::ref('name'),
            ),
            'dropSchema' => Peg::node(
                'dropSchema',
                self::kw('drop'),
                self::kw('schema'),
                Peg::optional(Peg::token('ifExists', Peg::seq(self::kw('if'), self::kw('exists')))),
                Peg::ref('name'),
                Peg::optional(Peg::token('cascade', self::kw('cascade'))),
            ),

            // Users, roles, rights (docs/access.md)
            'createUser' => Peg::node(
                'createUser',
                self::kw('create'),
                self::ws(Peg::token('kind', Peg::pattern('(?:user|role)\b', 'i'))),
                Peg::optional(Peg::token('ifNotExists', Peg::seq(self::kw('if'), self::kw('not'), self::kw('exists')))),
                Peg::ref('account'),
                Peg::optional(self::kw('with')),
                Peg::many(Peg::ref('userOption')),
            ),
            'alterUser' => Peg::node(
                'alterUser',
                self::kw('alter'),
                self::ws(Peg::token('kind', Peg::pattern('(?:user|role)\b', 'i'))),
                Peg::ref('account'),
                Peg::optional(self::kw('with')),
                Peg::some(Peg::ref('userOption')),
            ),
            'userOption' => Peg::choice(
                Peg::node('password', Peg::choice(self::kw('password'), Peg::seq(self::kw('identified'), self::kw('by'))), Peg::choice(Peg::ref('param'), Peg::ref('string'))),
                Peg::node('limit', Peg::choice(Peg::seq(self::kw('connection'), self::kw('limit')), self::kw('max_user_connections')), Peg::choice(Peg::token('noLimit', self::kw('null')), self::ws(Peg::token('number', Peg::pattern('-?\d+'))))),
                Peg::node('validUntil', self::kw('valid'), self::kw('until'), Peg::ref('string')),
                Peg::token('superuser', self::kw('superuser')),
                Peg::token('login', self::kw('login')),
                Peg::token('nologin', self::kw('nologin')),
                Peg::token('lock', Peg::seq(self::kw('account'), self::kw('lock'))),
                Peg::token('unlock', Peg::seq(self::kw('account'), self::kw('unlock'))),
            ),
            'param' => Peg::node('param', self::ws(Peg::token('param', Peg::pattern(':(?<name>[A-Za-z_]\w*)')))),
            'string' => Peg::node('string', self::ws(Peg::token('string', Peg::pattern("'(?<value>(?:[^']|'')*+)'")))),
            'dropUser' => Peg::node(
                'dropUser',
                self::kw('drop'),
                self::ws(Peg::token('kind', Peg::pattern('(?:user|role)\b', 'i'))),
                Peg::optional(Peg::token('ifExists', Peg::seq(self::kw('if'), self::kw('exists')))),
                Peg::ref('account'),
                Peg::many(self::sym(','), Peg::ref('account')),
            ),
            'renameUser' => Peg::node(
                'renameUser',
                Peg::choice(
                    Peg::seq(self::kw('rename'), self::ws(Peg::token('kind', Peg::pattern('user\b', 'i'))), Peg::ref('account'), self::kw('to')),
                    Peg::seq(self::kw('alter'), self::ws(Peg::token('kind', Peg::pattern('(?:user|role)\b', 'i'))), Peg::ref('account'), self::kw('rename'), self::kw('to')),
                ),
                Peg::ref('account'),
            ),
            // a user or role: name, 'name', name@host, 'name'@'host', an object, PUBLIC
            'account' => Peg::node('account', Peg::choice(
                Peg::ref('object'),
                Peg::token('public', self::kw('public')),
                Peg::seq(
                    Peg::choice(Peg::ref('string'), Peg::ref('name')),
                    Peg::optional(Peg::literal('@'), Peg::node('host', Peg::choice(Peg::ref('string'), Peg::ref('member name')))),
                ),
            )),
            'grant' => Peg::node(
                'grant',
                self::kw('grant'),
                Peg::choice(
                    Peg::seq(Peg::ref('privileges'), self::kw('on'), Peg::ref('grantTarget')),
                    Peg::node('roles', Peg::ref('account'), Peg::many(self::sym(','), Peg::ref('account'))),
                ),
                self::kw('to'),
                Peg::node('grantees', Peg::ref('account'), Peg::many(self::sym(','), Peg::ref('account'))),
                Peg::optional(self::kw('with'), Peg::node('withOptions', Peg::ref('grantWith'), Peg::many(self::sym(','), Peg::ref('grantWith')))),
            ),
            'grantWith' => Peg::choice(
                Peg::token('grantOption', Peg::seq(self::kw('grant'), self::kw('option'))),
                Peg::token('adminOption', Peg::seq(self::kw('admin'), Peg::choice(self::kw('option'), self::kw('true')))),
                Peg::token('inheritFalse', Peg::seq(self::kw('inherit'), self::kw('false'))),
                Peg::token('inheritTrue', Peg::seq(self::kw('inherit'), self::kw('true'))),
            ),
            'revoke' => Peg::node(
                'revoke',
                self::kw('revoke'),
                Peg::optional(Peg::token('ifGranted', Peg::seq(self::kw('if'), self::kw('exists')))),
                Peg::optional(Peg::token('optionOnly', Peg::seq(
                    Peg::choice(Peg::seq(self::kw('grant'), self::kw('option')), Peg::seq(self::kw('admin'), self::kw('option'))),
                    self::kw('for'),
                ))),
                Peg::choice(
                    Peg::seq(Peg::ref('privileges'), self::kw('on'), Peg::ref('grantTarget')),
                    Peg::node('roles', Peg::ref('account'), Peg::many(self::sym(','), Peg::ref('account'))),
                ),
                self::kw('from'),
                Peg::node('grantees', Peg::ref('account'), Peg::many(self::sym(','), Peg::ref('account'))),
                Peg::optional(Peg::token('cascade', self::kw('cascade'))),
            ),
            'privileges' => Peg::node('privileges', Peg::choice(
                Peg::token('all', Peg::seq(self::kw('all'), Peg::optional(self::kw('privileges')))),
                Peg::seq(Peg::ref('privilege'), Peg::many(self::sym(','), Peg::ref('privilege'))),
            )),
            'privilege' => Peg::node(
                'privilege',
                self::ws(Peg::token('right', Peg::pattern('(?:select|insert|update|delete|truncate|references|trigger)\b', 'i'))),
                Peg::optional(Peg::ref('nameList')),
            ),
            // TABLE t, {$t}, ALL TABLES IN SCHEMA s (as they are now), s.* [FOR ROLE creators] (now and later)
            'grantTarget' => Peg::choice(
                Peg::node('existing', self::kw('all'), self::kw('tables'), self::kw('in'), self::kw('schema'), Peg::ref('name')),
                Peg::node('always', Peg::ref('name'), self::sym('.'), self::sym('*'), Peg::optional(self::kw('for'), self::kw('role'), Peg::node('creators', Peg::ref('account'), Peg::many(self::sym(','), Peg::ref('account'))))),
                Peg::seq(Peg::optional(self::kw('table')), Peg::ref('ddlTarget')),
            ),
            'changeOwner' => Peg::node(
                'changeOwner',
                self::kw('alter'),
                self::ws(Peg::token('kind', Peg::pattern('(?:table|materialized\s+view|view|schema)\b', 'i'))),
                Peg::ref('ddlTarget'),
                self::kw('owner'),
                self::kw('to'),
                Peg::ref('account'),
            ),

            // [WITH …] SELECT … [UNION|INTERSECT|EXCEPT [ALL] SELECT …] [ORDER BY …] [LIMIT …]; a part may be in brackets.
            // After the last SELECT the order and the limit are read with it, though they are of the whole: QueryBuilder::setOf()
            'query' => Peg::node(
                'query',
                Peg::optional(Peg::ref('with')),
                Peg::ref('queryPart'),
                Peg::many(Peg::node(
                    'union',
                    Peg::choice(
                        Peg::token('op', self::kw('union')),
                        Peg::token('op', self::kw('intersect')),
                        Peg::token('op', self::kw('except')),
                    ),
                    Peg::optional(Peg::token('all', self::kw('all'))),
                    Peg::ref('queryPart'),
                )),
                Peg::node('tail', Peg::ref('ordering')),
            ),
            'queryPart' => Peg::choice(
                Peg::ref('select'),
                // VALUES (1, 2), (3, 4) as a query: its columns are column1, column2, as PostgreSQL names them
                Peg::node('valuesQuery', self::kw('values'), Peg::ref('sourceRow'), Peg::many(self::sym(','), Peg::ref('sourceRow'))),
                Peg::node('part', self::sym('('), Peg::ref('query'), self::sym(')')),
            ),
            // WITH [RECURSIVE] name [(columns)] AS (query), …: a name read twice is the same rows (reuse())
            'with' => Peg::node(
                'with',
                self::kw('with'),
                Peg::optional(Peg::token('recursive', self::kw('recursive'))),
                Peg::ref('cte'),
                Peg::many(self::sym(','), Peg::ref('cte')),
            ),
            'cte' => Peg::node(
                'cte',
                Peg::ref('name'),
                Peg::optional(Peg::node('columns', self::sym('('), Peg::ref('name'), Peg::many(self::sym(','), Peg::ref('name')), self::sym(')'))),
                self::kw('as'),
                self::sym('('),
                // d AS (DELETE … RETURNING …): the rows changed
                Peg::choice(Peg::ref('insert'), Peg::ref('update'), Peg::ref('delete'), Peg::ref('merge'), Peg::ref('query')),
                self::sym(')'),
                // of a recursive one, as the standard has them
                Peg::optional(Peg::node(
                    'search',
                    self::kw('search'),
                    Peg::choice(Peg::token('depth', self::kw('depth')), self::kw('breadth')),
                    self::kw('first'),
                    self::kw('by'),
                    Peg::node('by', Peg::ref('name'), Peg::many(self::sym(','), Peg::ref('name'))),
                    self::kw('set'),
                    Peg::ref('name'),
                )),
                Peg::optional(Peg::node(
                    'cycle',
                    self::kw('cycle'),
                    Peg::node('by', Peg::ref('name'), Peg::many(self::sym(','), Peg::ref('name'))),
                    self::kw('set'),
                    Peg::ref('name'),
                    self::kw('using'),
                    Peg::ref('name'),
                )),
            ),
            'select' => Peg::node(
                'select',
                // (FROM orders o WHERE …): a subquery needs no list, what is taken of it is seen outside
                Peg::choice(
                    Peg::seq(
                        Peg::token('selectWord', self::kw('select')),
                        Peg::optional(Peg::token('distinct', self::kw('distinct'))),
                        // DISTINCT ON (a) of PostgreSQL: the first row of each a, by ORDER BY
                        Peg::optional(Peg::node('distinctOn', self::kw('on'), self::sym('('), Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr')), self::sym(')'))),
                        Peg::optional(Peg::ref('items')),
                        Peg::optional(self::kw('from'), Peg::ref('source'), Peg::many(Peg::ref('join'))),
                    ),
                    Peg::seq(self::kw('from'), Peg::ref('source'), Peg::many(Peg::ref('join'))),
                ),
                Peg::optional(Peg::node('where', self::kw('where'), Peg::ref('expr'))),
                // GROUP BY a, ROLLUP (b, c), GROUPING SETS ((d), ()); GROUP BY a, b WITH ROLLUP
                Peg::optional(Peg::node(
                    'group',
                    self::kw('group'),
                    self::kw('by'),
                    Peg::ref('groupItem'),
                    Peg::many(self::sym(','), Peg::ref('groupItem')),
                    Peg::optional(Peg::token('withRollup', Peg::seq(self::kw('with'), self::kw('rollup')))),
                )),
                Peg::optional(Peg::node('having', self::kw('having'), Peg::ref('expr'))),
                Peg::optional(Peg::node('windows', self::kw('window'), Peg::ref('namedWindow'), Peg::many(self::sym(','), Peg::ref('namedWindow')))),
                Peg::ref('ordering'),
                Peg::optional(Peg::ref('lock')),
            ),
            'namedWindow' => Peg::node('namedWindow', Peg::ref('name'), self::kw('as'), Peg::ref('windowSpec')),
            // [ORDER BY …] [LIMIT n [OFFSET m] | OFFSET n ROWS FETCH FIRST n ROWS ONLY]: the latter of the standard
            'ordering' => Peg::seq(
                Peg::optional(Peg::node('order', self::kw('order'), self::kw('by'), Peg::ref('orderItem'), Peg::many(self::sym(','), Peg::ref('orderItem')))),
                Peg::optional(Peg::token('limitWord', self::kw('limit')), self::ws(Peg::token('limit', Peg::pattern(self::rowCount())))),
                Peg::optional(self::kw('offset'), self::ws(Peg::token('offset', Peg::pattern(self::rowCount()))), Peg::optional(self::ws(Peg::token('rows', Peg::pattern('rows?\b', 'i'))))),
                Peg::optional(
                    self::kw('fetch'),
                    self::ws(Peg::token('first', Peg::pattern('(?:first|next)\b', 'i'))),
                    Peg::choice(
                        self::ws(Peg::token('limit', Peg::pattern(self::rowCount()))),
                        // as PostgreSQL writes a view back
                        Peg::seq(Peg::token('bracket', self::sym('(')), self::ws(Peg::token('limit', Peg::pattern(self::rowCount()))), self::sym(')')),
                    ),
                    self::ws(Peg::token('rows', Peg::pattern('rows?\b', 'i'))),
                    Peg::choice(self::kw('only'), Peg::token('ties', Peg::seq(self::kw('with'), self::kw('ties')))),
                ),
            ),
            // FOR UPDATE | SHARE | NO KEY UPDATE | KEY SHARE [OF …] [NOWAIT | SKIP LOCKED]
            'lock' => Peg::node(
                'lock',
                self::kw('for'),
                self::ws(Peg::token('mode', Peg::pattern('(?:update|share|no\s+key\s+update|key\s+share)\b', 'i'))),
                Peg::optional(self::kw('of'), Peg::node('of', Peg::ref('lockTarget'), Peg::many(self::sym(','), Peg::ref('lockTarget')))),
                Peg::optional(self::ws(Peg::token('wait', Peg::pattern('(?:nowait|skip\s+locked)\b', 'i')))),
            ),
            'lockTarget' => Peg::choice(Peg::ref('object'), Peg::ref('name')),
            'items' => Peg::node('items', Peg::ref('item'), Peg::many(self::sym(','), Peg::ref('item'))),
            'item' => Peg::choice(
                // *, u.*, {$u}.*
                Peg::node('star', Peg::optional(Peg::choice(Peg::ref('object'), Peg::ref('name')), self::sym('.')), self::sym('*')),
                Peg::node('item', Peg::choice(Peg::ref('inside'), Peg::ref('expr')), Peg::optional(Peg::ref('alias'))),
            ),
            // ROW(u.id, u.name) AS user, o.list(o.id, o.total) AS orders: an array and a list of rows in a row (docs/nested.md)
            'inside' => Peg::choice(
                Peg::node('arrayOf', self::ws(Peg::token('rowWord', Peg::pattern('row(?=\s*\()', 'i'))), self::sym('('), Peg::ref('items'), self::sym(')')),
                Peg::node('listOf', Peg::choice(Peg::ref('object'), Peg::ref('name')), self::sym('.'), self::kw('list'), self::sym('('), Peg::ref('items'), self::sym(')')),
                // x.o.list(…): of o inside the query x
                Peg::node('listOf', Peg::ref('name'), self::sym('.'), Peg::ref('member name'), self::sym('.'), self::kw('list'), self::sym('('), Peg::ref('items'), self::sym(')')),
            ),
            'alias' => Peg::seq(Peg::optional(self::kw('as')), Peg::ref('name')),
            'groupItem' => Peg::choice(
                Peg::node('rollup', self::ws(Peg::token('mode', Peg::pattern('(?:rollup|cube)(?=\s*\()', 'i'))), self::sym('('), Peg::ref('groupingSet'), Peg::many(self::sym(','), Peg::ref('groupingSet')), self::sym(')')),
                Peg::node('sets', self::kw('grouping'), self::kw('sets'), self::sym('('), Peg::ref('groupingSet'), Peg::many(self::sym(','), Peg::ref('groupingSet')), self::sym(')')),
                Peg::ref('expr'),
            ),
            'groupingSet' => Peg::node('set', Peg::choice(
                Peg::seq(self::sym('('), Peg::optional(Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr'))), self::sym(')'), Peg::and(Peg::choice(self::sym(','), self::sym(')')))),
                Peg::ref('expr'),
            )),
            'orderItem' => Peg::node(
                'orderItem',
                Peg::ref('expr'),
                Peg::optional(self::ws(Peg::token('direction', Peg::pattern('(?:asc|desc)\b', 'i')))),
                Peg::optional(self::ws(Peg::token('nulls', Peg::pattern('nulls\s+(?:first|last)\b', 'i')))),
            ),
            'source' => Peg::node(
                'source',
                Peg::optional(self::ws(Peg::token('lateral', self::kw('lateral')))), // refused: every subquery is
                Peg::ref('onlyOf'),
                Peg::choice(
                    // UNNEST(a, b) [WITH ORDINALITY] AS u(x, y[, n]) of the standard
                    Peg::node(
                        'unnest',
                        self::kw('unnest'),
                        self::sym('('),
                        Peg::ref('expr'),
                        Peg::many(self::sym(','), Peg::ref('expr')),
                        self::sym(')'),
                        Peg::optional(Peg::token('ordinality', Peg::seq(self::kw('with'), self::kw('ordinality')))),
                        Peg::optional(self::kw('as')),
                        Peg::node('unnestAlias', Peg::ref('name')),
                        Peg::optional(self::sym('('), Peg::node('columns', Peg::ref('name'), Peg::many(self::sym(','), Peg::ref('name'))), self::sym(')')),
                    ),
                    Peg::ref('jsonTable'),
                    // JSON_EACH(json) [WITH ORDINALITY] AS m (key, value[, n]): the members of an object
                    Peg::node(
                        'jsonEach',
                        self::ws(Peg::token('function', Peg::pattern('json_each(?=\\s*\\()', 'i'))),
                        self::sym('('),
                        Peg::ref('expr'),
                        self::sym(')'),
                        Peg::optional(Peg::token('ordinality', Peg::seq(self::kw('with'), self::kw('ordinality')))),
                        Peg::optional(self::kw('as')),
                        Peg::node('unnestAlias', Peg::ref('name')),
                        Peg::optional(self::sym('('), Peg::node('columns', Peg::ref('name'), Peg::many(self::sym(','), Peg::ref('name'))), self::sym(')')),
                    ),
                    Peg::ref('object'),
                    // GENERATE_SERIES(1, 10[, 2]) AS n [(i)], GENERATE_SERIES(a, b, INTERVAL '1' DAY) AS d [(day)]
                    Peg::node(
                        'series',
                        self::ws(Peg::pattern('generate_series(?=\s*\()', 'i')),
                        self::sym('('),
                        Peg::ref('expr'),
                        self::sym(','),
                        Peg::ref('expr'),
                        Peg::optional(self::sym(','), Peg::choice(Peg::ref('interval'), Peg::ref('expr'))),
                        self::sym(')'),
                        Peg::node('rowsAlias', Peg::ref('alias')),
                        Peg::optional(self::sym('('), Peg::node('columns', Peg::ref('name')), self::sym(')')),
                    ),
                    // (VALUES (1, 'a'), (2, 'b')) AS v (id, name) of the standard
                    Peg::node(
                        'rows',
                        self::sym('('),
                        self::kw('values'),
                        Peg::ref('sourceRow'),
                        Peg::many(self::sym(','), Peg::ref('sourceRow')),
                        self::sym(')'),
                        Peg::optional(Peg::node('rowsAlias', Peg::ref('alias'))),
                        Peg::optional(self::sym('('), Peg::node('columns', Peg::ref('name'), Peg::many(self::sym(','), Peg::ref('name'))), self::sym(')')),
                    ),
                    // (SELECT …) x (a, b): its columns named here
                    Peg::node(
                        'subquery',
                        self::sym('('),
                        Peg::ref('query'),
                        self::sym(')'),
                        Peg::node('rowsAlias', Peg::ref('alias')),
                        self::sym('('),
                        Peg::node('columns', Peg::ref('name'), Peg::many(self::sym(','), Peg::ref('name'))),
                        self::sym(')'),
                    ),
                    Peg::node('subquery', self::sym('('), Peg::ref('query'), self::sym(')')),
                    // (orders o JOIN items i ON …): joined first
                    Peg::node('joined', self::sym('('), Peg::ref('source'), Peg::ref('join'), Peg::many(Peg::ref('join')), self::sym(')')),
                    Peg::ref('inSchema'),
                    Peg::ref('name'),
                ),
                Peg::optional(Peg::ref('alias')),
                // orders o TABLESAMPLE BERNOULLI (10) REPEATABLE (5) of the standard
                Peg::optional(Peg::node(
                    'sample',
                    self::kw('tablesample'),
                    self::ws(Peg::token('method', Peg::pattern('(?:bernoulli|system)\b', 'i'))),
                    self::sym('('),
                    Peg::ref('expr'),
                    self::sym(')'),
                    Peg::optional(self::kw('repeatable'), self::sym('('), Peg::ref('expr'), self::sym(')')),
                )),
            ),
            'join' => Peg::node(
                'join',
                Peg::optional(self::ws(Peg::token('natural', self::kw('natural')))), // refused with USING
                Peg::choice(
                    Peg::token('type', self::sym(','), 'cross'),
                    // CORRELATE orders o ON …: ours — the rows of each row (docs/syntax.md)
                    Peg::seq(self::ws(Peg::token('type', Peg::pattern('correlate\b', 'i'))), Peg::optional(Peg::token('correlateJoin', self::kw('join')))),
                    Peg::seq(
                        Peg::optional(self::ws(Peg::token('type', Peg::pattern('(?:inner|left|right|full|cross)\b', 'i')))),
                        Peg::optional(self::kw('outer')),
                        self::kw('join'),
                    ),
                ),
                Peg::ref('source'),
                Peg::optional(Peg::choice(
                    Peg::seq(self::kw('on'), Peg::node('on', Peg::ref('expr'))),
                    Peg::seq(self::kw('using'), Peg::node('common', self::sym('('), Peg::ref('name'), Peg::many(self::sym(','), Peg::ref('name')), self::sym(')'))),
                )),
            ),

            // INSERT / UPDATE / DELETE
            'insert' => Peg::node(
                'insert',
                self::kw('insert'),
                self::kw('into'),
                Peg::ref('target'),
                Peg::optional(self::sym('('), Peg::ref('name'), Peg::many(self::sym(','), Peg::ref('name')), self::sym(')')),
                Peg::optional(self::ws(Peg::token('overriding', Peg::pattern('overriding\s+(?<whose>system|user)\s+value\b', 'i')))),
                Peg::choice(
                    Peg::token('defaultValues', Peg::seq(self::kw('default'), self::kw('values'))),
                    // VALUES (…)[, (…)…]: several rows are an insert from Values
                    Peg::node('values', self::kw('values'), Peg::ref('valuesRow'), Peg::many(self::sym(','), Peg::ref('valuesRow'))),
                    Peg::ref('query'),
                ),
                Peg::optional(Peg::ref('conflict')),
                Peg::optional(Peg::ref('returning')),
            ),
            'valuesRow' => Peg::node('row', self::sym('('), Peg::ref('written'), Peg::many(self::sym(','), Peg::ref('written')), self::sym(')')),
            'sourceRow' => Peg::node('row', self::sym('('), Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr')), self::sym(')')),
            // a value put into a column
            'written' => Peg::choice(Peg::node('default', self::kw('default')), Peg::ref('expr')),
            // ON CONFLICT [(key) [WHERE …]] DO NOTHING | ON CONFLICT (key) [WHERE …] DO UPDATE SET … [WHERE …]; the new row is excluded.col
            'conflict' => Peg::node(
                'conflict',
                self::kw('on'),
                self::kw('conflict'),
                Peg::optional(
                    Peg::node('key', self::sym('('), Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr')), self::sym(')')),
                    Peg::optional(Peg::node('where', self::kw('where'), Peg::ref('expr'))),
                ),
                self::kw('do'),
                Peg::choice(
                    Peg::token('nothing', self::kw('nothing')),
                    Peg::node(
                        'doUpdate',
                        self::kw('update'),
                        self::kw('set'),
                        Peg::ref('assignment'),
                        Peg::many(self::sym(','), Peg::ref('assignment')),
                        Peg::optional(Peg::node('where', self::kw('where'), Peg::ref('expr'))),
                    ),
                ),
            ),
            'update' => Peg::node(
                'update',
                self::kw('update'),
                Peg::ref('target'),
                Peg::many(Peg::ref('join')),
                self::kw('set'),
                Peg::ref('assignment'),
                Peg::many(self::sym(','), Peg::ref('assignment')),
                Peg::many(Peg::ref('join')), // CORRELATE stands where FROM does, too
                Peg::optional(self::kw('from'), Peg::node('using', Peg::ref('source'), Peg::many(Peg::ref('join')))),
                Peg::optional(Peg::node('where', self::kw('where'), Peg::ref('expr'))),
                Peg::ref('firstRows'),
                Peg::optional(Peg::ref('returning')),
            ),
            'delete' => Peg::node(
                'delete',
                self::kw('delete'),
                // DELETE o, u FROM orders o JOIN users u ON …: of several tables, as MySQL writes it
                Peg::optional(Peg::node('targets', Peg::ref('targetName'), Peg::many(self::sym(','), Peg::ref('targetName')))),
                self::kw('from'),
                Peg::ref('target'),
                Peg::many(Peg::ref('join')),
                Peg::optional(self::kw('using'), Peg::node('using', Peg::ref('source'), Peg::many(Peg::ref('join')))),
                Peg::optional(Peg::node('where', self::kw('where'), Peg::ref('expr'))),
                Peg::ref('firstRows'),
                Peg::optional(Peg::ref('returning')),
            ),
            'targetName' => Peg::node('targetName', Peg::choice(Peg::ref('object'), Peg::ref('name'))),
            // MERGE of the standard (docs/merge.md)
            'merge' => Peg::node(
                'merge',
                self::kw('merge'),
                self::kw('into'),
                Peg::ref('target'),
                self::kw('using'),
                Peg::ref('source'),
                self::kw('on'),
                Peg::node('on', Peg::ref('expr')),
                Peg::some(Peg::ref('mergeWhen')),
                Peg::optional(Peg::ref('returning')),
            ),
            'mergeWhen' => Peg::node(
                'mergeWhen',
                self::kw('when'),
                Peg::optional(Peg::token('unmatched', self::kw('not'))),
                self::kw('matched'),
                Peg::optional(self::ws(Peg::token('by', Peg::pattern('by\s+(?:target|source)\b', 'i')))),
                Peg::optional(self::kw('and'), Peg::node('and also', Peg::ref('expr'))),
                self::kw('then'),
                Peg::choice(
                    Peg::seq(self::kw('update'), self::kw('set'), Peg::ref('assignment'), Peg::many(self::sym(','), Peg::ref('assignment'))),
                    Peg::token('delete', self::kw('delete')),
                    Peg::token('nothing', Peg::seq(self::kw('do'), self::kw('nothing'))),
                    Peg::node(
                        'mergeInsert',
                        self::kw('insert'),
                        Peg::optional(self::sym('('), Peg::ref('name'), Peg::many(self::sym(','), Peg::ref('name')), self::sym(')')),
                        Peg::optional(self::ws(Peg::token('overriding', Peg::pattern('overriding\s+(?<whose>system|user)\s+value\b', 'i')))),
                        Peg::choice(
                            Peg::token('defaultValues', Peg::seq(self::kw('default'), self::kw('values'))),
                            Peg::seq(self::kw('values'), Peg::ref('valuesRow')),
                        ),
                    ),
                ),
            ),
            // UPDATE … | DELETE … ORDER BY x LIMIT n of MySQL: the standard has none
            'firstRows' => Peg::seq(
                Peg::optional(Peg::node('order', self::kw('order'), self::kw('by'), Peg::ref('orderItem'), Peg::many(self::sym(','), Peg::ref('orderItem')))),
                Peg::optional(self::kw('limit'), self::ws(Peg::token('limit', Peg::pattern(self::rowCount())))),
            ),
            // JSON_TABLE(json, '$.items[*]' COLUMNS (n FOR ORDINALITY, name varchar(20) PATH '$.name', NESTED PATH '$.x[*]' COLUMNS (…)) ERROR ON ERROR)
            'jsonTable' => Peg::node(
                'jsonTable',
                self::ws(Peg::token('function', Peg::pattern('json_table(?=\\s*\\()', 'i'))),
                self::sym('('),
                Peg::ref('expr'),
                self::sym(','),
                self::jsonPath(),
                Peg::ref('jsonColumns'),
                Peg::optional(self::ws(Peg::token('onError', Peg::pattern('(?:error|empty(?:\\s+array)?)\\s+on\\s+error\\b', 'i')))),
                self::sym(')'),
            ),
            'jsonColumns' => Peg::node('jsonColumns', self::kw('columns'), self::sym('('), Peg::ref('jsonColumn'), Peg::many(self::sym(','), Peg::ref('jsonColumn')), self::sym(')')),
            'jsonColumn' => Peg::choice(
                Peg::node('jsonNested', self::kw('nested'), Peg::optional(self::kw('path')), self::jsonPath(), Peg::ref('jsonColumns')),
                Peg::node('jsonOrdinality', Peg::ref('name'), self::kw('for'), self::kw('ordinality')),
                Peg::node(
                    'jsonColumn',
                    Peg::ref('name'),
                    self::ws(Peg::token('type', Peg::pattern('(?:integer|int|bigint|smallint|numeric|decimal|text|varchar|char|string|timestamp|datetime|date|time|boolean|bool|float|real|double(?:\\s+precision)?|jsonb|json)\\b', 'i'))),
                    Peg::optional(Peg::token('sizes', Peg::pattern('\\(\\s*\\d+\\s*(?:,\\s*\\d+\\s*)?\\)\\s*'))),
                    Peg::optional(Peg::token('formatJson', Peg::seq(self::kw('format'), self::kw('json')))),
                    Peg::optional(Peg::token('exists', self::kw('exists'))),
                    Peg::optional(self::kw('path'), self::jsonPath()),
                    Peg::ref('jsonBehaviour'),
                ),
            ),
            'jsonBehaviour' => Peg::seq(
                Peg::optional(self::ws(Peg::token('wrapper', Peg::pattern('with(?:out)?\\s+(?:(?:conditional|unconditional)\\s+)?(?:array\\s+)?wrapper\\b', 'i')))),
                Peg::optional(self::ws(Peg::token('quotes', Peg::pattern('(?:keep|omit)\\s+quotes(?:\\s+on\\s+scalar\\s+string)?\\b', 'i')))),
                Peg::optional(self::ws(Peg::token('onEmpty', Peg::pattern('(?:null|error|empty\\s+(?:array|object)|default\\b.*?)\\s+on\\s+empty\\b', 'i')))),
                Peg::optional(self::ws(Peg::token('onError', Peg::pattern('(?:null|true|false|unknown|error|empty\\s+(?:array|object)|default\\b.*?)\\s+on\\s+error\\b', 'i')))),
            ),
            'jsonItem' => Peg::node('jsonItem', Peg::ref('expr'), Peg::optional(self::kw('value'), Peg::ref('expr'))),
            // shop.users: the table's name in a query is still users
            'inSchema' => Peg::node('inSchema', Peg::ref('name'), self::sym('.'), Peg::ref('member name')),
            // ONLY orders: refused; a table named so and no other after it is that table
            'onlyOf' => Peg::optional(Peg::token('only', self::kw('only')), Peg::and(Peg::choice(Peg::ref('object'), Peg::ref('name')))),
            'target' => Peg::node('target', Peg::ref('onlyOf'), Peg::choice(Peg::ref('object'), Peg::ref('inSchema'), Peg::ref('name')), Peg::optional(Peg::ref('alias'))),
            // SET a[i] = x: one element of an array (the standard's; past the end the array grows)
            // SET data.to.zip = x, data.items[1].price = y: members of described JSON
            // SET (a, b) = (1, o.sum(o.total)) of the standard; its (SELECT x, y …) is refused with what to write
            'assignment' => Peg::choice(
                Peg::node(
                    'assignRow',
                    Peg::node('columns', self::sym('('), Peg::ref('name'), Peg::many(self::sym(','), Peg::ref('name')), self::sym(')')),
                    self::sym('='),
                    Peg::choice(Peg::seq(self::sym('('), Peg::ref('query'), self::sym(')')), Peg::seq(Peg::optional(self::kw('row')), Peg::ref('valuesRow'))),
                ),
                Peg::ref('assign'),
            ),
            'assign' => Peg::node('assign', Peg::ref('column'), Peg::many(Peg::choice(
                Peg::node('subscript', self::sym('['), Peg::ref('expr'), self::sym(']')),
                Peg::node('property', self::sym('.'), Peg::ref('member name')),
            )), self::sym('='), Peg::ref('written')),
            'returning' => Peg::node('returning', self::kw('returning'), Peg::ref('items')),

            // Expressions, loosest first
            'expr' => Peg::node('or', Peg::ref('and'), Peg::many(self::kw('or'), Peg::ref('and'))),
            'and' => Peg::node('and', Peg::ref('not'), Peg::many(self::kw('and'), Peg::ref('not'))),
            'not' => Peg::node('not', Peg::many(Peg::token('negate', self::kw('not'))), Peg::ref('compare')),
            'compare' => Peg::node(
                'compare',
                Peg::ref('sum'),
                Peg::optional(Peg::choice(
                    Peg::seq(self::ws(Peg::token('op', Peg::pattern('<=>|@@|@>|<@|&&|<<=|>>=|<<|>>|-\|-|&<|&>|!~\*|!~|~\*|~|<>|!=|<=|>=|=|<|>'))), Peg::ref('sum')),
                    Peg::seq(self::kw('is'), Peg::optional(Peg::token('isNot', self::kw('not'))), Peg::token('isNull', self::kw('null'))),
                    Peg::seq(self::kw('is'), Peg::optional(Peg::token('isNot', self::kw('not'))), Peg::token('isDistinct', self::kw('distinct')), self::kw('from'), Peg::ref('sum')),
                    Peg::seq(self::kw('is'), Peg::optional(Peg::token('isNot', self::kw('not'))), self::ws(Peg::token('truth', Peg::pattern('(?:true|false|unknown)\b', 'i')))),
                    // (a, b) OVERLAPS (c, d): two periods, their ends or INTERVALs
                    Peg::node('overlaps', self::kw('overlaps'), Peg::ref('sum')),
                    // IS JSON [VALUE | OBJECT | ARRAY | SCALAR] of the standard
                    Peg::seq(
                        self::kw('is'),
                        Peg::optional(Peg::token('isNot', self::kw('not'))),
                        Peg::token('isJson', self::kw('json')),
                        Peg::optional(self::ws(Peg::token('shape', Peg::pattern('(?:value|object|array|scalar)\b', 'i')))),
                    ),
                    Peg::seq(
                        Peg::optional(Peg::token('notOp', self::kw('not'))),
                        Peg::choice(
                            Peg::node('in', self::kw('in'), Peg::choice(
                                Peg::ref('object'),
                                Peg::seq(self::sym('('), Peg::ref('query'), self::sym(')')),
                                Peg::seq(self::sym('('), Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr')), self::sym(')')),
                                // x IN o.user_id: some row of the correlated o has it
                                Peg::node('inRows', Peg::ref('column')),
                            )),
                            Peg::node('like', self::kw('like'), Peg::ref('sum'), Peg::optional(self::kw('escape'), Peg::ref('string'))),
                            Peg::node('ilike', self::kw('ilike'), Peg::ref('sum')),
                            Peg::node('regexp', self::ws(Peg::pattern('(?:regexp|rlike)\b', 'i')), Peg::ref('sum')),
                            Peg::node('likeRegex', self::kw('like_regex'), Peg::ref('sum'), Peg::optional(Peg::node('flag', self::kw('flag'), Peg::ref('sum')))),
                            Peg::node('between', self::kw('between'), Peg::optional(Peg::token('symmetric', self::kw('symmetric'))), Peg::ref('sum'), self::kw('and'), Peg::ref('sum')),
                        ),
                    ),
                )),
            ),
            // json -> 'key' -> 0: PostgreSQL's operator, looser than + and - as there; ->>, #>, #>> are refused with a hint
            // bits, looser than + and - as in PostgreSQL; << and >> are of ranges and addresses too: their types tell
            'sum' => Peg::node('bits', Peg::ref('bitsOf'), Peg::many(self::ws(Peg::token('op', Peg::pattern('&(?![&<>])|\|(?![|>&])|#(?!>)|<<(?![=|])|>>(?!=)|\^'))), Peg::ref('bitsOf'))),
            'bitsOf' => Peg::choice(Peg::node('bitNot', self::sym('~'), Peg::ref('bitsOf')), Peg::ref('added')),
            'added' => Peg::node('sum', Peg::ref('product'), Peg::many(self::ws(Peg::token('op', Peg::pattern('\|\||[+-]'))), Peg::ref('product'))),
            'product' => Peg::node('product', Peg::ref('unary'), Peg::many(self::ws(Peg::token('op', Peg::pattern('[*\/%]'))), Peg::ref('unary'))),
            'unary' => Peg::node(
                'unary',
                Peg::optional(Peg::token('minus', self::sym('-'))),
                Peg::ref('primary'),
                // a[i]: an element of an array, from 1; a[i].name, (x).name: a member of described JSON
                Peg::many(Peg::choice(
                    Peg::node('subscript', self::sym('['), Peg::ref('expr'), self::sym(']')),
                    Peg::node('dot', self::sym('.'), Peg::ref('member name')),
                    // json -> 'a' -> (b || 'c'): tighter than any operator, unlike PostgreSQL's, where a -> 'x' + 1 is a -> ('x' + 1)
                    Peg::node('arrow', self::ws(Peg::token('arrow', Peg::pattern('->>|->|#>>|#>'))), Peg::ref('arrowKey')),
                )),
                // x::type, PostgreSQL's cast — also how it writes back defaults and checks
                Peg::many(Peg::ref('pgCast')),
                // a language, COLLATE sv, or in quotes the name the database has
                Peg::many(Peg::node('collate', self::kw('collate'), self::ws(Peg::token('rules', Peg::pattern('[A-Za-z_]\w*|"(?:[^"]|"")+"|`(?:[^`]|``)+`'))))),
                Peg::many(Peg::node('atTimeZone', self::kw('at'), self::kw('time'), self::kw('zone'), Peg::ref('primary'))),
            ),
            'pgCast' => Peg::node('pgCast', self::sym('::'), self::ws(Peg::token('type', Peg::pattern(
                    '(?:character\\s+varying|double\\s+precision|(?:timestamp|time)(?:\\(\\d\\))?\\s+with(?:out)?\\s+time\\s+zone|[A-Za-z_]\\w*)'
                    . '(?:\\(\\d+(?:\\s*,\\s*\\d+)?\\))?(?:\\[\\])*',
                    'i',
                )))),
            'arrowKey' => Peg::node('unary', Peg::optional(Peg::token('minus', self::sym('-'))), Peg::ref('primary'), Peg::many(Peg::ref('pgCast'))),
            'primary' => Peg::choice(
                Peg::ref('window'),
                Peg::node('exists', self::kw('exists'), Peg::choice(Peg::ref('object'), Peg::node('subquery', self::sym('('), Peg::ref('query'), self::sym(')')), Peg::ref('name'))),
                Peg::node(
                    'call',
                    self::ws(Peg::token('function', Peg::pattern('(?:count|sum|avg|min|max|any_value|percentile_cont|percentile_disc|mode|median|corr|covar_pop|covar_samp|regr_[a-z0-9]+|listagg|string_agg|group_concat|array_agg|range_agg|bool_and|bool_or|every|some|stddev_pop|stddev_samp|stddev|var_pop|var_samp|variance|bit_and|bit_or|bit_xor)(?=\\s*\\()', 'i'))),
                    self::sym('('),
                    Peg::choice(
                        Peg::token('star', self::sym('*')),
                        Peg::and(self::sym(')')), // MODE() WITHIN GROUP (…)
                        Peg::seq(
                            Peg::optional(Peg::token('distinct', self::kw('distinct'))),
                            Peg::ref('expr'),
                            Peg::many(self::sym(','), Peg::node('separator', Peg::ref('expr'))), // of COUNT(DISTINCT a, b) — the other values
                            Peg::optional(Peg::node('order', self::kw('order'), self::kw('by'), Peg::ref('orderItem'), Peg::many(self::sym(','), Peg::ref('orderItem')))),
                            Peg::optional(Peg::token('separatorWord', self::kw('separator')), Peg::node('separator', Peg::ref('expr'))),
                        ),
                    ),
                    self::sym(')'),
                    // LISTAGG(x, ', ') WITHIN GROUP (ORDER BY …), PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY …)
                    Peg::optional(Peg::node(
                        'withinGroup',
                        self::kw('within'),
                        self::kw('group'),
                        self::sym('('),
                        Peg::node('order', self::kw('order'), self::kw('by'), Peg::ref('orderItem'), Peg::many(self::sym(','), Peg::ref('orderItem'))),
                        self::sym(')'),
                    )),
                    Peg::optional(Peg::node('filter', self::kw('filter'), self::sym('('), self::kw('where'), Peg::ref('expr'), self::sym(')'))),
                ),
                // JSON_VALUE(json, 'path' [RETURNING type] [NULL ON EMPTY] ERROR | NULL ON ERROR), JSON_EXISTS(json, 'path' [FALSE ON ERROR])
                // JSON_OBJECT('id' VALUE x, …), JSON_ARRAY(x, …), JSON_ARRAYAGG(x ORDER BY …), JSON_OBJECTAGG(k VALUE x)
                Peg::node(
                    'jsonBuild',
                    self::ws(Peg::token('function', Peg::pattern('json_(?:object|array)(?:agg)?(?=\\s*\\()', 'i'))),
                    self::sym('('),
                    Peg::optional(Peg::ref('jsonItem'), Peg::many(self::sym(','), Peg::ref('jsonItem'))),
                    Peg::optional(Peg::node('order', self::kw('order'), self::kw('by'), Peg::ref('orderItem'), Peg::many(self::sym(','), Peg::ref('orderItem')))),
                    Peg::optional(self::ws(Peg::token('onNull', Peg::pattern('(?:null|absent)\\s+on\\s+null\\b', 'i')))),
                    self::sym(')'),
                    Peg::optional(Peg::node('filter', self::kw('filter'), self::sym('('), self::kw('where'), Peg::ref('expr'), self::sym(')'))),
                ),
                Peg::node(
                    'jsonValue',
                    self::ws(Peg::token('function', Peg::pattern('json_value(?=\\s*\\()', 'i'))),
                    self::sym('('),
                    Peg::ref('expr'),
                    self::sym(','),
                    self::jsonPath(),
                    Peg::optional(self::kw('returning'), self::ws(Peg::token('type', Peg::pattern('(?:integer|int|bigint|smallint|numeric|decimal|text|varchar|double\\s+precision|float|real|boolean|bool)\\b', 'i')))),
                    Peg::optional(self::ws(Peg::token('onEmpty', Peg::pattern('(?:null|error|default\\b.*?)\\s+on\\s+empty\\b', 'i')))),
                    Peg::optional(self::ws(Peg::token('onError', Peg::pattern('(?:null|error|default\\b.*?)\\s+on\\s+error\\b', 'i')))),
                    self::sym(')'),
                ),
                // JSON_QUERY(json, 'path' [WITH [CONDITIONAL | UNCONDITIONAL] [ARRAY] WRAPPER | WITHOUT [ARRAY] WRAPPER]
                // [KEEP QUOTES] [NULL ON EMPTY] ERROR | NULL ON ERROR)
                Peg::node(
                    'jsonQuery',
                    self::ws(Peg::token('function', Peg::pattern('json_query(?=\\s*\\()', 'i'))),
                    self::sym('('),
                    Peg::ref('expr'),
                    self::sym(','),
                    self::jsonPath(),
                    Peg::optional(self::ws(Peg::token('wrapper', Peg::pattern('with(?:out)?\\s+(?:(?:conditional|unconditional)\\s+)?(?:array\\s+)?wrapper\\b', 'i')))),
                    Peg::optional(self::ws(Peg::token('quotes', Peg::pattern('(?:keep|omit)\\s+quotes(?:\\s+on\\s+scalar\\s+string)?\\b', 'i')))),
                    Peg::optional(self::ws(Peg::token('onEmpty', Peg::pattern('(?:null|error|empty\\s+(?:array|object)|default\\b.*?)\\s+on\\s+empty\\b', 'i')))),
                    Peg::optional(self::ws(Peg::token('onError', Peg::pattern('(?:null|error|empty\\s+(?:array|object)|default\\b.*?)\\s+on\\s+error\\b', 'i')))),
                    self::sym(')'),
                ),
                // JSON_REMOVE(json, '$.to.zip')
                Peg::node(
                    'jsonRemove',
                    self::ws(Peg::token('function', Peg::pattern('json_remove(?=\\s*\\()', 'i'))),
                    self::sym('('),
                    Peg::ref('expr'),
                    self::sym(','),
                    self::jsonPath(),
                    self::sym(')'),
                ),
                Peg::node(
                    'jsonExists',
                    self::ws(Peg::token('function', Peg::pattern('json_exists(?=\\s*\\()', 'i'))),
                    self::sym('('),
                    Peg::ref('expr'),
                    self::sym(','),
                    self::jsonPath(),
                    Peg::optional(self::ws(Peg::token('onError', Peg::pattern('(?:true|false|unknown|error)\\s+on\\s+error\\b', 'i')))),
                    self::sym(')'),
                ),
                // MySQL's and other spellings of JSON: refused with the standard's or PostgreSQL's
                Peg::node(
                    'jsonRefused',
                    self::ws(Peg::token('function', Peg::pattern('(?:json_extract|json_unquote|json_contains|jsonb?_extract_path(?:_text)?)(?=\\s*\\()', 'i'))),
                    self::sym('('),
                    Peg::optional(Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr'))),
                    self::sym(')'),
                ),
                // TRIM([LEADING | TRAILING | BOTH] FROM x): spaces, as TRIM(x)
                Peg::node(
                    'trimFrom',
                    self::ws(Peg::token('function', Peg::pattern('trim(?=\\s*\\()', 'i'))),
                    self::sym('('),
                    Peg::optional(self::ws(Peg::token('side', Peg::pattern('(?:leading|trailing|both)\\b', 'i')))),
                    self::kw('from'),
                    Peg::ref('expr'),
                    self::sym(')'),
                ),
                // SUBSTRING_REGEX(pattern [FLAG f] IN x), TRANSLATE_REGEX(pattern [FLAG f] IN x [WITH replacement]) of the standard
                Peg::node(
                    'regexFunction',
                    self::ws(Peg::token('function', Peg::pattern('(?:substring_regex|translate_regex)(?=\\s*\\()', 'i'))),
                    self::sym('('),
                    Peg::ref('sum'),
                    Peg::optional(Peg::node('flag', self::kw('flag'), Peg::ref('sum'))),
                    self::kw('in'),
                    Peg::ref('sum'),
                    Peg::optional(Peg::node('with', self::kw('with'), Peg::ref('sum'))),
                    self::sym(')'),
                ),
                // CAST(x AS type)
                Peg::node(
                    'cast',
                    self::ws(Peg::token('function', Peg::pattern('cast(?=\\s*\\()', 'i'))),
                    self::sym('('),
                    Peg::ref('expr'),
                    self::kw('as'),
                    self::ws(Peg::token('type', Peg::pattern('(?:integer|int|bigint|smallint|numeric|decimal|text|varchar|char|string|timestamp|datetime|date|time|boolean|bool|float|real|double(?:\\s+precision)?|jsonb|json|inet|cidr|point|geometry|signed|unsigned)\\b', 'i'))),
                    Peg::optional(Peg::token('sizes', Peg::pattern('\\(\\s*\\d+\\s*(?:,\\s*\\d+\\s*)?\\)\\s*'))),
                    Peg::optional(Peg::token('arrayOf', self::kw('array'))),
                    Peg::optional(Peg::node('format', self::kw('format'), self::ws(Peg::token('string', Peg::pattern("'(?<value>(?:[^']|'')*+)'"))))),
                    self::sym(')'),
                ),
                // POSITION(needle IN text), SUBSTRING(x FROM a [FOR b]) — the standard spellings
                Peg::node('position', self::ws(Peg::token('function', Peg::pattern('position(?=\\s*\\()', 'i'))), self::sym('('), Peg::ref('sum'), self::kw('in'), Peg::ref('expr'), self::sym(')')),
                Peg::node(
                    'substringFrom',
                    self::ws(Peg::token('function', Peg::pattern('substring(?=\\s*\\()', 'i'))),
                    self::sym('('),
                    Peg::ref('expr'),
                    self::kw('from'),
                    Peg::ref('expr'),
                    Peg::optional(self::kw('for'), Peg::ref('expr')),
                    self::sym(')'),
                ),
                // OVERLAY(x PLACING y FROM a [FOR b]) of the standard
                Peg::node(
                    'overlay',
                    self::ws(Peg::token('function', Peg::pattern('overlay(?=\\s*\\()', 'i'))),
                    self::sym('('),
                    Peg::ref('expr'),
                    self::kw('placing'),
                    Peg::ref('expr'),
                    self::kw('from'),
                    Peg::ref('expr'),
                    Peg::optional(self::kw('for'), Peg::ref('expr')),
                    self::sym(')'),
                ),
                // TIMESTAMPDIFF(unit, from, to), DATE_TRUNC('unit', x)
                Peg::node(
                    'timestampdiff',
                    self::ws(Peg::token('function', Peg::pattern('timestampdiff(?=\\s*\\()', 'i'))),
                    self::sym('('),
                    self::ws(Peg::token('unit', Peg::pattern('(?:second|minute|hour|day|week|month|quarter|year)\\b', 'i'))),
                    self::sym(','),
                    Peg::ref('expr'),
                    self::sym(','),
                    Peg::ref('expr'),
                    self::sym(')'),
                ),
                // INTERVAL n unit (MySQL) or INTERVAL 'n unit' (PostgreSQL): only next to + or -
                // DATE '2026-01-02', TIMESTAMP '2026-01-02 10:20:30[.5][+02:00]' of the standard
                self::ws(Peg::node('moment', Peg::token('text', Peg::pattern("(?<kind>date|timestamp|time)\\s*'(?<value>[^']*)'", 'i')))),
                // X'00ff' of the standard: bytes
                self::ws(Peg::node('bytes', Peg::token('text', Peg::pattern("x'(?<hex>[^']*)'", 'i')))),
                Peg::ref('interval'),
                // x = ANY (query), x > ALL (query)
                Peg::node(
                    'quantified',
                    self::ws(Peg::token('quantifier', Peg::pattern('(?:any|some|all)(?=\\s*[({])', 'i'))),
                    Peg::choice(Peg::ref('object'), Peg::seq(self::sym('('), Peg::ref('query'), self::sym(')')), Peg::seq(self::sym('('), Peg::ref('expr'), self::sym(')'))),
                ),
                // ARRAY(SELECT x … ORDER BY …), ARRAY[a, b] of the standard
                Peg::node('arrayQuery', self::kw('array'), self::sym('('), Peg::ref('query'), self::sym(')')),
                Peg::node('array', self::kw('array'), self::sym('['), Peg::optional(Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr'))), self::sym(']')),
                Peg::node(
                    'case',
                    self::kw('case'),
                    Peg::optional(Peg::node('subject', Peg::ref('expr'))),
                    Peg::some(Peg::node('when', self::kw('when'), Peg::ref('expr'), self::kw('then'), Peg::ref('expr'))),
                    Peg::optional(Peg::node('else', self::kw('else'), Peg::ref('expr'))),
                    self::kw('end'),
                ),
                Peg::node(
                    'extract',
                    self::kw('extract'),
                    self::sym('('),
                    self::ws(Peg::token('part', Peg::pattern('(?:year|quarter|month|week|day|hour|minute|second|microsecond|isodow|isoyear|doy|epoch)\b', 'i'))),
                    self::kw('from'),
                    Peg::ref('expr'),
                    self::sym(')'),
                ),
                Peg::node(
                    'function',
                    self::ws(Peg::token('function', Peg::pattern('(?:to_char|date_format|convert_tz|coalesce|lower|upper|length|char_length|concat|now|random|rand|round|abs|floor|ceil|ceiling|mod|power|pow|sqrt|sign|truncate|trunc|exp|ln|log10|log2|log|root|cbrt|sin|cos|tan|asin|acos|atan2|atan|degrees|radians'
                        . '|substring|substr|trim|ltrim|rtrim|replace|left|right|lpad|rpad|reverse|pi|gcd|lcm|factorial|width_bucket|bit_count|to_hex|ascii|chr|ord|repeat|split_part|string_to_array|array_to_string|concat_ws|translate|initcap|encode|decode|octet_length|hex|unhex|to_base64|from_base64|substring_index|bit_length|md5|sha1|sha2|sha|sha224|sha256|sha384|sha512|gen_random_uuid|uuidv7|uuid|nullif|greatest|least|grouping'
                        . '|date_trunc|datediff|current_date|current_time|current_user|localtimestamp|localtime|make_date|make_timestamp|to_timestamp|to_date|str_to_date|from_unixtime|unix_timestamp|last_day|date_bin|regexp_like|regexp_replace|regexp_substr|jsonb_typeof|json_typeof|json_array_length|json_keys|json_strip_nulls|jsonb_array_length|json_length|jsonb_object_keys|json_object_keys|jsonb_strip_nulls|json_set|jsonb_set|json_merge_patch|json_serialize|json_scalar|date_diff|date_interval'
                        . '|cardinality|array_max_cardinality|trim_array|array_length|array_upper|array_lower|array_ndims|array_append|array_prepend|array_cat|array_position'
                        . '|int4multirange|int8multirange|nummultirange|datemultirange|tsmultirange|tstzmultirange|multirange|range_merge|host|masklen|family|network|broadcast|netmask|hostmask|set_masklen'
                        . '|int4range|int8range|numrange|daterange|tsrange|tstzrange|isempty|lower_inc|upper_inc|lower_inf|upper_inf|to_tsvector|websearch_to_tsquery|ts_rank|occurrences|st_geomfromtext|st_distance|st_distancesphere|st_area|st_length|st_contains|st_within|st_intersects|st_dwithin|st_x|st_y|st_srid|st_z|st_m|st_3ddistance|center|radius)(?=\s*\()', 'i'))),
                    self::sym('('),
                    Peg::optional(Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr'))),
                    self::sym(')'),
                ),
                Peg::node('function', self::ws(Peg::token('function', Peg::pattern('(?:current_timestamp|current_date|current_time|current_user|localtimestamp|localtime)\b', 'i')))),
                // docs/locks.md
                Peg::node(
                    'namedLock',
                    self::ws(Peg::token('word', Peg::pattern('(?:get_lock|release_lock)(?=\s*\()', 'i'))),
                    self::sym('('),
                    Peg::choice(Peg::ref('object'), Peg::ref('string'), Peg::ref('param')),
                    Peg::optional(self::sym(','), self::ws(Peg::token('wait', Peg::pattern('-?\d+')))),
                    self::sym(')'),
                ),
                Peg::node('nextValue', self::kw('next'), self::kw('value'), self::kw('for'), Peg::ref('ddlTarget')),
                // {$discount}(o.total, 10): a function of the database, described (docs/routines.md)
                Peg::node('userCall', Peg::ref('object'), self::sym('('), Peg::optional(Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr'))), self::sym(')')),
                Peg::node('reference', Peg::ref('object'), Peg::many(Peg::ref('member'))),
                Peg::node('param', self::ws(Peg::token('param', Peg::pattern(':(?<name>[A-Za-z_]\w*)')))),
                Peg::node('number', self::ws(Peg::token('number', Peg::pattern('(?:\d+(?:\.\d+|\.(?=e[+-]?\d+\b|[^\w."]|$))?|\.\d+)(?:e[+-]?\d+\b)?', 'i')))),
                Peg::node('string', self::ws(Peg::token('string', Peg::pattern("'(?<value>(?:[^']|'')*+)'")))),
                Peg::node('constant', self::ws(Peg::token('constant', Peg::pattern('(?:true|false|null)\b', 'i')))),
                // (SELECT …).every(condition), (SELECT …).some(…): a query written in place, then its method
                Peg::node('subqueryCall', self::sym('('), Peg::ref('query'), self::sym(')'), Peg::some(Peg::ref('member'))),
                // (SELECT MAX(x) …): its one value
                Peg::node('subqueryValue', self::sym('('), Peg::ref('query'), self::sym(')')),
                // (a, b): compared as one; ROW(a, b) is how PostgreSQL writes it back
                Peg::node('row', Peg::optional(self::ws(Peg::token('rowWord', Peg::pattern('row(?=\s*\()', 'i')))), self::sym('('), Peg::ref('expr'), Peg::some(self::sym(','), Peg::ref('expr')), self::sym(')')),
                Peg::node('paren', self::sym('('), Peg::ref('expr'), self::sym(')')),
                Peg::ref('rowsCall'),
                Peg::node('unknownCall', Peg::ref('name'), self::sym('('), Peg::optional(Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr'))), self::sym(')')),
                Peg::ref('column'),
            ),
            // name(…) OVER ([PARTITION BY …] [ORDER BY …] [ROWS|RANGE|GROUPS …]): over the rows of the query it is in
            'window' => Peg::node(
                'window',
                // x.row_number() OVER (…): over the rows of a query x of FROM
                Peg::optional(Peg::node('rowsOf', Peg::ref('name'), self::sym('.'))),
                self::ws(Peg::token('function', Peg::pattern(
                    '(?:row_number|rank|dense_rank|percent_rank|cume_dist|ntile|lag|lead|first_value|last_value|nth_value|count|sum|avg|min|max)(?=\s*\()',
                    'i',
                ))),
                self::sym('('),
                Peg::optional(Peg::choice(Peg::token('star', self::sym('*')), Peg::seq(Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr'))))),
                self::sym(')'),
                Peg::optional(Peg::node('filter', self::kw('filter'), self::sym('('), self::kw('where'), Peg::ref('expr'), self::sym(')'))),
                Peg::optional(self::ws(Peg::token('nulls', Peg::pattern('(?:ignore|respect)\s+nulls\b', 'i')))),
                self::kw('over'),
                Peg::choice(Peg::ref('windowSpec'), Peg::node('windowName', Peg::ref('name'))),
            ),
            // (w PARTITION BY … ORDER BY … frame): of a named window, or of its own
            'windowSpec' => Peg::node(
                'windowSpec',
                self::sym('('),
                Peg::optional(self::ws(Peg::token('base', Peg::choice(
                    Peg::pattern('(?!(?:partition|rows|range|groups|' . self::KEYWORDS . ')\b)[A-Za-z_]\w*', 'i'),
                    Peg::pattern('"(?:[^"]|"")+"|`(?:[^`]|``)+`'),
                )))),
                Peg::optional(Peg::node('partition', self::kw('partition'), self::kw('by'), Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr')))),
                Peg::optional(Peg::node('order', self::kw('order'), self::kw('by'), Peg::ref('orderItem'), Peg::many(self::sym(','), Peg::ref('orderItem')))),
                Peg::optional(Peg::ref('frame')),
                self::sym(')'),
            ),
            'frame' => Peg::node(
                'frame',
                self::ws(Peg::token('unit', Peg::pattern('(?:rows|range|groups)\b', 'i'))),
                Peg::choice(Peg::seq(self::kw('between'), Peg::ref('bound'), self::kw('and'), Peg::ref('bound')), Peg::ref('bound')),
                Peg::optional(self::ws(Peg::token('exclude', Peg::pattern('exclude\s+(?<what>current\s+row|group|ties|no\s+others)\b', 'i')))),
            ),
            'interval' => Peg::node(
                'interval',
                self::kw('interval'),
                Peg::choice(
                    self::ws(Peg::token('text', Peg::pattern("'\\s*(?<amount>-?\\d+)\\s+(?<unit>second|minute|hour|day|week|month|quarter|year)s?\\s*'", 'i'))),
                    // INTERVAL '1-2' YEAR TO MONTH, INTERVAL '3 04:05:06' DAY TO SECOND of the standard
                    Peg::seq(
                        Peg::ref('unary'),
                        self::ws(Peg::token('unit', Peg::pattern('(?:second|minute|hour|day|week|month|quarter|year)s?\\b', 'i'))),
                        Peg::optional(self::kw('to'), self::ws(Peg::token('toUnit', Peg::pattern('(?:month|hour|minute|second)\\b', 'i')))),
                    ),
                ),
            ),
            'bound' => Peg::node('bound', Peg::choice(
                self::ws(Peg::token('bound', Peg::pattern('(?:unbounded\s+(?:preceding|following)|current\s+row|\d+(?:\.\d+)?\s+(?:preceding|following))\b', 'i'))),
                // INTERVAL '7' DAY PRECEDING
                Peg::seq(Peg::ref('interval'), self::ws(Peg::token('bound', Peg::pattern('(?:preceding|following)\b', 'i')))),
            )),
            'member' => Peg::choice(
                Peg::ref('method'),
                Peg::node('property', self::sym('.'), Peg::ref('member name')),
            ),
            // o.count(), o.sum(o.total), o.some(…): of the rows of a correlated source
            // o.count(); x.o.count(): of the rows attached to o inside x
            'rowsCall' => Peg::choice(
                Peg::node('rowsCall', Peg::ref('name'), self::sym('.'), Peg::ref('member name'), Peg::ref('method')),
                Peg::node('rowsCall', Peg::ref('name'), Peg::ref('method')),
            ),
            // o.count(DISTINCT o.x), o.array_agg(o.x ORDER BY o.id), o.listagg(o.x, ', ') WITHIN GROUP (ORDER BY o.id), … FILTER (WHERE …)
            'method' => Peg::node(
                'method',
                self::sym('.'),
                Peg::ref('member name'),
                self::sym('('),
                Peg::optional(
                    Peg::optional(Peg::token('distinct', self::kw('distinct'))),
                    Peg::ref('expr'),
                    Peg::many(self::sym(','), Peg::ref('expr')),
                    Peg::optional(Peg::node('order', self::kw('order'), self::kw('by'), Peg::ref('orderItem'), Peg::many(self::sym(','), Peg::ref('orderItem')))),
                ),
                self::sym(')'),
                Peg::optional(Peg::node('withinGroup', self::kw('within'), self::kw('group'), self::sym('('), Peg::node('order', self::kw('order'), self::kw('by'), Peg::ref('orderItem'), Peg::many(self::sym(','), Peg::ref('orderItem'))), self::sym(')'))),
                Peg::optional(Peg::node('filter', self::kw('filter'), self::sym('('), self::kw('where'), Peg::ref('expr'), self::sym(')'))),
            ),
            // id, o.id; x.o.id: of o inside the query x
            'column' => Peg::node('column', Peg::ref('name'), Peg::many(self::sym('.'), Peg::ref('member name'))),
            // after a dot any word is a name: {$t}.order, {$q}.count()
            'member name' => self::ws(Peg::token('name', Peg::pattern('[A-Za-z_]\w*|"(?:[^"]|"")+"|`(?:[^`]|``)+`'))),
            'object' => self::ws(Peg::token('object', Peg::expected('an object', Peg::pattern(Registry::pattern())))),
            'name' => Peg::expected('a name', self::ws(Peg::token('name', Peg::choice(
                Peg::pattern('(?!(?:' . self::KEYWORDS . ')\b)[A-Za-z_]\w*', 'i'),
                Peg::pattern('"(?:[^"]|"")+"|`(?:[^`]|``)+`'),
            )))),
        ];
    }

    private static function ws(Expression|string ...$expressions): Expression
    {
        return Peg::seq(Peg::pattern('\s*+'), ...$expressions);
    }

    /** 5, :n or {$n} of Sql::param() */
    private static function rowCount(): string
    {
        return '\d+|:[A-Za-z_]\w*|' . Registry::pattern();
    }

    /** The path of JSON_VALUE and the like: 'lax $.a[0]'. */
    private static function jsonPath(): Expression
    {
        return self::ws(Peg::token('path', Peg::pattern("'(?<value>(?:[^']|'')*+)'")));
    }

    private static function kw(string $word): Expression
    {
        return self::ws(Peg::expected(strtoupper($word), Peg::pattern($word . '\b', 'i')));
    }

    private static function sym(string $symbol): Expression
    {
        return self::ws(Peg::literal($symbol));
    }
}
