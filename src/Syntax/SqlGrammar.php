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
        . '|with|for|over';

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
                    Peg::seq(Peg::optional(Peg::ref('with')), Peg::choice(Peg::ref('insert'), Peg::ref('update'), Peg::ref('delete'))),
                    Peg::ref('query'),
                ),
                self::ws(),
                Peg::optional(self::sym(';')),
                self::ws(),
                Peg::end(),
            ),
            'fragment' => Peg::seq(Peg::ref('expr'), self::ws(), Peg::end()),

            // [WITH …] SELECT … [UNION|INTERSECT|EXCEPT [ALL] SELECT …]
            'query' => Peg::node(
                'query',
                Peg::optional(Peg::ref('with')),
                Peg::ref('select'),
                Peg::many(Peg::node(
                    'union',
                    Peg::choice(
                        Peg::token('op', self::kw('union')),
                        Peg::token('op', self::kw('intersect')),
                        Peg::token('op', self::kw('except')),
                    ),
                    Peg::optional(Peg::token('all', self::kw('all'))),
                    Peg::ref('select'),
                )),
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
                Peg::ref('query'),
                self::sym(')'),
            ),
            'select' => Peg::node(
                'select',
                self::kw('select'),
                Peg::optional(Peg::token('distinct', self::kw('distinct'))),
                Peg::optional(Peg::ref('items')),
                Peg::optional(self::kw('from'), Peg::ref('source'), Peg::many(Peg::ref('join'))),
                Peg::optional(Peg::node('where', self::kw('where'), Peg::ref('expr'))),
                Peg::optional(Peg::node('group', self::kw('group'), self::kw('by'), Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr')))),
                Peg::optional(Peg::node('having', self::kw('having'), Peg::ref('expr'))),
                Peg::optional(Peg::node('order', self::kw('order'), self::kw('by'), Peg::ref('orderItem'), Peg::many(self::sym(','), Peg::ref('orderItem')))),
                Peg::optional(self::kw('limit'), self::ws(Peg::token('limit', Peg::pattern('\d+')))),
                Peg::optional(self::kw('offset'), self::ws(Peg::token('offset', Peg::pattern('\d+')))),
                Peg::optional(Peg::ref('lock')),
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
            'item' => Peg::node('item', Peg::ref('expr'), Peg::optional(Peg::ref('alias'))),
            'alias' => Peg::seq(Peg::optional(self::kw('as')), Peg::ref('name')),
            'orderItem' => Peg::node('orderItem', Peg::ref('expr'), Peg::optional(self::ws(Peg::token('direction', Peg::pattern('(?:asc|desc)\b', 'i'))))),
            'source' => Peg::node(
                'source',
                Peg::choice(Peg::ref('object'), Peg::node('subquery', self::sym('('), Peg::ref('query'), self::sym(')')), Peg::ref('name')),
                Peg::optional(Peg::ref('alias')),
            ),
            'join' => Peg::node(
                'join',
                Peg::choice(
                    Peg::token('type', self::sym(','), 'cross'),
                    Peg::seq(
                        Peg::optional(self::ws(Peg::token('type', Peg::pattern('(?:inner|left|right|full|cross|correlate)\b', 'i')))),
                        Peg::optional(self::kw('outer')),
                        self::kw('join'),
                    ),
                ),
                Peg::ref('source'),
                Peg::optional(self::kw('on'), Peg::node('on', Peg::ref('expr'))),
            ),

            // INSERT / UPDATE / DELETE
            'insert' => Peg::node(
                'insert',
                self::kw('insert'),
                self::kw('into'),
                Peg::ref('target'),
                self::sym('('),
                Peg::ref('name'),
                Peg::many(self::sym(','), Peg::ref('name')),
                self::sym(')'),
                Peg::choice(
                    Peg::node('values', self::kw('values'), self::sym('('), Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr')), self::sym(')')),
                    Peg::ref('query'),
                ),
                Peg::optional(Peg::ref('conflict')),
                Peg::optional(Peg::ref('returning')),
            ),
            // ON CONFLICT [(key)] DO NOTHING | ON CONFLICT (key) DO UPDATE SET … [WHERE …]; the new row is excluded.col
            'conflict' => Peg::node(
                'conflict',
                self::kw('on'),
                self::kw('conflict'),
                Peg::optional(Peg::node('key', self::sym('('), Peg::ref('name'), Peg::many(self::sym(','), Peg::ref('name')), self::sym(')'))),
                self::kw('do'),
                Peg::choice(
                    Peg::token('nothing', self::kw('nothing')),
                    Peg::node(
                        'doUpdate',
                        self::kw('update'),
                        self::kw('set'),
                        Peg::ref('assign'),
                        Peg::many(self::sym(','), Peg::ref('assign')),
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
                Peg::ref('assign'),
                Peg::many(self::sym(','), Peg::ref('assign')),
                Peg::optional(self::kw('from'), Peg::node('using', Peg::ref('source'), Peg::many(Peg::ref('join')))),
                Peg::optional(Peg::node('where', self::kw('where'), Peg::ref('expr'))),
                Peg::optional(Peg::ref('returning')),
            ),
            'delete' => Peg::node(
                'delete',
                self::kw('delete'),
                self::kw('from'),
                Peg::ref('target'),
                Peg::many(Peg::ref('join')),
                Peg::optional(self::kw('using'), Peg::node('using', Peg::ref('source'), Peg::many(Peg::ref('join')))),
                Peg::optional(Peg::node('where', self::kw('where'), Peg::ref('expr'))),
                Peg::optional(Peg::ref('returning')),
            ),
            'target' => Peg::node('target', Peg::choice(Peg::ref('object'), Peg::ref('name')), Peg::optional(Peg::ref('alias'))),
            'assign' => Peg::node('assign', Peg::ref('column'), self::sym('='), Peg::ref('expr')),
            'returning' => Peg::node('returning', self::kw('returning'), Peg::ref('items')),

            // Expressions, loosest first
            'expr' => Peg::node('or', Peg::ref('and'), Peg::many(self::kw('or'), Peg::ref('and'))),
            'and' => Peg::node('and', Peg::ref('not'), Peg::many(self::kw('and'), Peg::ref('not'))),
            'not' => Peg::node('not', Peg::many(Peg::token('negate', self::kw('not'))), Peg::ref('compare')),
            'compare' => Peg::node(
                'compare',
                Peg::ref('sum'),
                Peg::optional(Peg::choice(
                    Peg::seq(self::ws(Peg::token('op', Peg::pattern('<>|!=|<=|>=|=|<|>'))), Peg::ref('sum')),
                    Peg::seq(self::kw('is'), Peg::optional(Peg::token('isNot', self::kw('not'))), Peg::token('isNull', self::kw('null'))),
                    Peg::seq(
                        Peg::optional(Peg::token('notOp', self::kw('not'))),
                        Peg::choice(
                            Peg::node('in', self::kw('in'), Peg::choice(
                                Peg::ref('object'),
                                Peg::seq(self::sym('('), Peg::ref('query'), self::sym(')')),
                                Peg::seq(self::sym('('), Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr')), self::sym(')')),
                            )),
                            Peg::node('like', self::kw('like'), Peg::ref('sum')),
                            Peg::node('between', self::kw('between'), Peg::ref('sum'), self::kw('and'), Peg::ref('sum')),
                        ),
                    ),
                )),
            ),
            'sum' => Peg::node('sum', Peg::ref('product'), Peg::many(self::ws(Peg::token('op', Peg::pattern('\|\||[+-]'))), Peg::ref('product'))),
            'product' => Peg::node('product', Peg::ref('unary'), Peg::many(self::ws(Peg::token('op', Peg::pattern('[*\/]'))), Peg::ref('unary'))),
            'unary' => Peg::node('unary', Peg::optional(Peg::token('minus', self::sym('-'))), Peg::ref('primary')),
            'primary' => Peg::choice(
                Peg::ref('window'),
                Peg::node('exists', self::kw('exists'), Peg::choice(Peg::ref('object'), Peg::node('subquery', self::sym('('), Peg::ref('query'), self::sym(')')))),
                Peg::node(
                    'call',
                    self::ws(Peg::token('function', Peg::pattern('(?:count|sum|avg|min|max)(?=\s*\()', 'i'))),
                    self::sym('('),
                    Peg::choice(
                        Peg::token('star', self::sym('*')),
                        Peg::seq(Peg::optional(Peg::token('distinct', self::kw('distinct'))), Peg::ref('expr')),
                    ),
                    self::sym(')'),
                ),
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
                    self::ws(Peg::token('part', Peg::pattern('(?:year|month|day|hour|minute|second)\b', 'i'))),
                    self::kw('from'),
                    Peg::ref('expr'),
                    self::sym(')'),
                ),
                Peg::node(
                    'function',
                    self::ws(Peg::token('function', Peg::pattern('(?:coalesce|lower|upper|length|char_length|concat|now|random|rand)(?=\s*\()', 'i'))),
                    self::sym('('),
                    Peg::optional(Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr'))),
                    self::sym(')'),
                ),
                Peg::node('function', self::ws(Peg::token('function', Peg::pattern('current_timestamp\b', 'i')))),
                Peg::node('reference', Peg::ref('object'), Peg::many(Peg::ref('member'))),
                Peg::node('param', self::ws(Peg::token('param', Peg::pattern(':(?<name>[A-Za-z_]\w*)')))),
                Peg::node('number', self::ws(Peg::token('number', Peg::pattern('\d+(?:\.\d+)?')))),
                Peg::node('string', self::ws(Peg::token('string', Peg::pattern("'(?<value>(?:[^']|'')*+)'")))),
                Peg::node('constant', self::ws(Peg::token('constant', Peg::pattern('(?:true|false|null)\b', 'i')))),
                Peg::node('paren', self::sym('('), Peg::ref('expr'), self::sym(')')),
                Peg::ref('column'),
            ),
            // name(…) OVER ([PARTITION BY …] [ORDER BY …] [ROWS|RANGE …]): over the rows of the query it is in
            'window' => Peg::node(
                'window',
                self::ws(Peg::token('function', Peg::pattern(
                    '(?:row_number|rank|dense_rank|percent_rank|cume_dist|ntile|lag|lead|first_value|last_value|nth_value|count|sum|avg|min|max)(?=\s*\()',
                    'i',
                ))),
                self::sym('('),
                Peg::optional(Peg::choice(Peg::token('star', self::sym('*')), Peg::seq(Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr'))))),
                self::sym(')'),
                self::kw('over'),
                self::sym('('),
                Peg::optional(Peg::node('partition', self::kw('partition'), self::kw('by'), Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr')))),
                Peg::optional(Peg::node('order', self::kw('order'), self::kw('by'), Peg::ref('orderItem'), Peg::many(self::sym(','), Peg::ref('orderItem')))),
                Peg::optional(Peg::ref('frame')),
                self::sym(')'),
            ),
            'frame' => Peg::node(
                'frame',
                self::ws(Peg::token('unit', Peg::pattern('(?:rows|range)\b', 'i'))),
                Peg::choice(Peg::seq(self::kw('between'), Peg::ref('bound'), self::kw('and'), Peg::ref('bound')), Peg::ref('bound')),
            ),
            'bound' => Peg::node('bound', self::ws(Peg::token('bound', Peg::pattern(
                '(?:unbounded\s+(?:preceding|following)|current\s+row|\d+\s+(?:preceding|following))\b',
                'i',
            )))),
            'member' => Peg::choice(
                Peg::node('method', self::sym('.'), Peg::ref('member name'), self::sym('('), Peg::optional(Peg::ref('expr'), Peg::many(self::sym(','), Peg::ref('expr'))), self::sym(')')),
                Peg::node('property', self::sym('.'), Peg::ref('member name')),
            ),
            'column' => Peg::node('column', Peg::ref('name'), Peg::optional(self::sym('.'), Peg::ref('member name'))),
            // after a dot any word is a name: {$t}.order, {$q}.count()
            'member name' => self::ws(Peg::token('name', Peg::pattern('[A-Za-z_]\w*|"(?:[^"]|"")+"|`(?:[^`]|``)+`'))),
            'object' => self::ws(Peg::token('object', Peg::expected('an object', Peg::pattern(Registry::PATTERN)))),
            'name' => Peg::expected('a name', self::ws(Peg::token('name', Peg::choice(
                Peg::pattern('(?!(?:' . self::KEYWORDS . ')\b)[A-Za-z_]\w*', 'i'),
                Peg::pattern('"(?:[^"]|"")+"|`(?:[^`]|``)+`'),
            )))),
        ];
    }

    private static function ws(Expression|string ...$expressions): Expression
    {
        return Peg::seq(Peg::pattern('(?:\s++|--[^\n]*+)*+'), ...$expressions);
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
