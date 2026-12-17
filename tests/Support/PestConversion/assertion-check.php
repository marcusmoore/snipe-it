<?php

/**
 * Pair every assertion in a PHPUnit test file with its converted Pest counterpart and report mismatches.
 *
 * Usage (from the repo root): php tests/Support/PestConversion/assertion-check.php <file> [ref=HEAD | path to the original file]
 *
 * Both versions are parsed with nikic/php-parser and rewritten to one neutral form (`test()->x` is `$this->x`,
 * `self::FOO` is `FOO`, `$this->helper()` is `helper()`, dataset parameters go by their dataset key). Tests are
 * paired by name, hooks and helpers likewise, data providers by the test that uses them. Each pair is then
 * compared statement by statement, in order, so a changed fixture, request or guard shows up too.
 *
 * Reports:
 *   MATCHER    a different assertion, e.g. assertSame -> toEqual
 *   NOT        a lost or added negation
 *   EXPECTED   the expected value changed
 *   ACTUAL     the value under test changed
 *   MESSAGE    the assertion message was lost, added, changed, or sits after `->not` where Pest garbles it
 *   INVERTED   a literal, constant or expected value inside expect(), with the produced value in the matcher
 *   CONTEXT    the assertion moved into or out of an if, loop, try or closure
 *   MISSING    in the original only
 *   EXTRA      in the converted file only
 *   REORDERED  in both, at a different place
 *   STATEMENT  a statement that isn't an assertion changed
 *   MOCK       a mock expectation changed
 *   DATASET    the case names, or the order of the keys in the cases, changed
 *   UNKNOWN    something this script can't pair or doesn't recognize; check it by hand
 *   SWAPPED    (information only) an equality assertion whose arguments were swapped
 *
 * Exit code 0 when nothing but SWAPPED is reported, 1 otherwise, 2 when a file can't be read or parsed.
 */

require dirname(__DIR__, 3).'/vendor/autoload.php';

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter;

/** PHPUnit assertion => [Pest matcher, negated]. Read from Pest\Mixins\Expectation, which calls these methods. */
const MATCHERS = [
    'assertSame' => ['toBe', false],
    'assertNotSame' => ['toBe', true],
    'assertEquals' => ['toEqual', false],
    'assertNotEquals' => ['toEqual', true],
    'assertEqualsCanonicalizing' => ['toEqualCanonicalizing', false],
    'assertNotEqualsCanonicalizing' => ['toEqualCanonicalizing', true],
    'assertEqualsWithDelta' => ['toEqualWithDelta', false],
    'assertNotEqualsWithDelta' => ['toEqualWithDelta', true],
    'assertTrue' => ['toBeTrue', false],
    'assertNotTrue' => ['toBeTrue', true],
    'assertFalse' => ['toBeFalse', false],
    'assertNotFalse' => ['toBeFalse', true],
    'assertNull' => ['toBeNull', false],
    'assertNotNull' => ['toBeNull', true],
    'assertEmpty' => ['toBeEmpty', false],
    'assertNotEmpty' => ['toBeEmpty', true],
    'assertCount' => ['toHaveCount', false],
    'assertNotCount' => ['toHaveCount', true],
    'assertSameSize' => ['toHaveSameSize', false],
    'assertNotSameSize' => ['toHaveSameSize', true],
    'assertContains' => ['toContain', false],
    'assertNotContains' => ['toContain', true],
    'assertStringContainsString' => ['toContain', false],
    'assertStringNotContainsString' => ['toContain', true],
    'assertContainsEquals' => ['toContainEqual', false],
    'assertNotContainsEquals' => ['toContainEqual', true],
    'assertContainsOnlyInstancesOf' => ['toContainOnlyInstancesOf', false],
    'assertArrayHasKey' => ['toHaveKey', false],
    'assertArrayNotHasKey' => ['toHaveKey', true],
    'assertObjectHasProperty' => ['toHaveProperty', false],
    'assertObjectNotHasProperty' => ['toHaveProperty', true],
    'assertInstanceOf' => ['toBeInstanceOf', false],
    'assertNotInstanceOf' => ['toBeInstanceOf', true],
    'assertGreaterThan' => ['toBeGreaterThan', false],
    'assertGreaterThanOrEqual' => ['toBeGreaterThanOrEqual', false],
    'assertLessThan' => ['toBeLessThan', false],
    'assertLessThanOrEqual' => ['toBeLessThanOrEqual', false],
    'assertMatchesRegularExpression' => ['toMatch', false],
    'assertDoesNotMatchRegularExpression' => ['toMatch', true],
    'assertStringStartsWith' => ['toStartWith', false],
    'assertStringStartsNotWith' => ['toStartWith', true],
    'assertStringEndsWith' => ['toEndWith', false],
    'assertStringEndsNotWith' => ['toEndWith', true],
    'assertIsArray' => ['toBeArray', false],
    'assertIsNotArray' => ['toBeArray', true],
    'assertIsList' => ['toBeList', false],
    'assertIsBool' => ['toBeBool', false],
    'assertIsNotBool' => ['toBeBool', true],
    'assertIsCallable' => ['toBeCallable', false],
    'assertIsNotCallable' => ['toBeCallable', true],
    'assertIsFloat' => ['toBeFloat', false],
    'assertIsNotFloat' => ['toBeFloat', true],
    'assertIsInt' => ['toBeInt', false],
    'assertIsNotInt' => ['toBeInt', true],
    'assertIsIterable' => ['toBeIterable', false],
    'assertIsNotIterable' => ['toBeIterable', true],
    'assertIsNumeric' => ['toBeNumeric', false],
    'assertIsNotNumeric' => ['toBeNumeric', true],
    'assertIsObject' => ['toBeObject', false],
    'assertIsNotObject' => ['toBeObject', true],
    'assertIsResource' => ['toBeResource', false],
    'assertIsNotResource' => ['toBeResource', true],
    'assertIsScalar' => ['toBeScalar', false],
    'assertIsNotScalar' => ['toBeScalar', true],
    'assertIsString' => ['toBeString', false],
    'assertIsNotString' => ['toBeString', true],
    'assertInfinite' => ['toBeInfinite', false],
    'assertNan' => ['toBeNan', false],
    'assertDirectoryExists' => ['toBeDirectory', false],
    'assertDirectoryDoesNotExist' => ['toBeDirectory', true],
    'assertDirectoryIsReadable' => ['toBeReadableDirectory', false],
    'assertDirectoryIsWritable' => ['toBeWritableDirectory', false],
    'assertFileExists' => ['toBeFile', false],
    'assertFileDoesNotExist' => ['toBeFile', true],
    'assertFileIsReadable' => ['toBeReadableFile', false],
    'assertFileIsWritable' => ['toBeWritableFile', false],
];

/** Matchers where expected and actual can trade places without changing the result. */
const SYMMETRIC = ['toBe', 'toEqual', 'toEqualCanonicalizing', 'toEqualWithDelta', 'toHaveSameSize'];

/** Method names that make a call chain a mock expectation. */
const MOCK_CALLS = [
    'expects', 'allows', 'shouldreceive', 'shouldnotreceive', 'shouldhavereceived', 'shouldnothavereceived',
    'shouldhavebeencalled', 'shouldnothavebeencalled', 'shouldreceiveonce',
];

/** Assertion-like calls on the test case itself. */
const TEST_CASE_CALL = '~^(assert|expect(Exception|Output|NotToPerform|Deprecation|UserDeprecation)|fail$|markTest|markIncomplete)~i';

/** Functions whose result is an expected value when their arguments are literals. */
const EXPECTED_VALUE_FUNCTIONS = ['trans', '__', 'trans_choice', 'route', 'url'];

const HOOKS = [
    'setup' => 'beforeEach',
    'teardown' => 'afterEach',
    'setupbeforeclass' => 'beforeAll',
    'teardownafterclass' => 'afterAll',
];

[$script, $file, $ref] = $argv + [null, null, 'HEAD'];
if ($file === null) {
    fwrite(STDERR, "usage: assertion-check.php <file> [ref | original-file]\n");
    exit(2);
}

$old = is_file($ref) ? file_get_contents($ref) : shell_exec('git show '.escapeshellarg($ref.':'.$file).' 2>/dev/null');
$new = @file_get_contents($file);
if (! $old || ! $new) {
    fwrite(STDERR, "could not read $file at $ref or in the working tree\n");
    exit(2);
}

$problems = [];
$swaps = [];
$pairedAssertions = 0;

/** @param  array{0: ?int, 1: ?int}  $lines */
function report(string $type, string $where, array $lines, string $was = '', string $now = '', string $why = ''): void
{
    global $problems, $swaps;
    $entry = compact('type', 'where', 'lines', 'was', 'now', 'why');
    $type === 'SWAPPED' ? $swaps[] = $entry : $problems[] = $entry;
}

/* ---------------------------------------------------------------- parsing */

/** @return list<Node> */
function parse(string $source, string $label): array
{
    try {
        $ast = (new ParserFactory)->createForNewestSupportedVersion()->parse($source);
    } catch (PhpParser\Error $e) {
        fwrite(STDERR, "parse error in $label: {$e->getMessage()}\n");
        exit(2);
    }

    return (new NodeTraverser(new NameResolver))->traverse($ast);
}

/** @return list<Stmt> */
function topLevel(array $ast): array
{
    $out = [];
    foreach ($ast as $stmt) {
        if ($stmt instanceof Stmt\Namespace_) {
            array_push($out, ...$stmt->stmts);
        } else {
            $out[] = $stmt;
        }
    }

    return $out;
}

function isThis(?Node $n): bool
{
    return $n instanceof Expr\Variable && $n->name === 'this';
}

function callName(?Node $n): ?string
{
    if ($n instanceof Expr\FuncCall && $n->name instanceof Node\Name) {
        return $n->name->toString();
    }
    if (($n instanceof Expr\MethodCall || $n instanceof Expr\NullsafeMethodCall || $n instanceof Expr\StaticCall
        || $n instanceof Expr\PropertyFetch) && $n->name instanceof Node\Identifier) {
        return $n->name->toString();
    }

    return null;
}

/** Whether `function () use ($a) { return …; }` means the same as `fn () => …`: no reference, nothing missing or spare in use(). */
function capturesExactlyWhatItUses(Expr\Closure $closure): bool
{
    $finder = new PhpParser\NodeFinder;
    $names = fn (array $variables) => array_unique(array_filter(array_map(fn ($v) => $v->name, $variables), 'is_string'));
    $captured = $names(array_map(fn ($use) => $use->var, $closure->uses));
    $parameters = $names(array_map(fn ($p) => $p->var, [...$closure->params, ...$finder->findInstanceOf($closure->stmts, Node\Param::class)]));
    $used = array_diff($names($finder->findInstanceOf($closure->stmts, Expr\Variable::class)), $parameters, ['this']);

    return array_filter($closure->uses, fn ($use) => $use->byRef) === []
        && array_diff($captured, $used) === [] && array_diff($used, $captured) === [];
}

/** Test name as letters and digits only, so `test_foo_bar`, `testFooBar` and 'foo bar' are the same key. */
function testKey(string $name): string
{
    return preg_replace('~[^a-z0-9]+~', '', strtolower($name));
}

/**
 * Rewrites what a conversion is allowed to change into one neutral form. Applied to both versions.
 *
 * @param  list<Node>  $nodes
 * @param  array<string, string>  $helpers  lower-case name => neutral name
 * @return list<Node>
 */
function neutralize(array $nodes, array $helpers, ?string $class): array
{
    return (new NodeTraverser(new class($helpers, $class) extends NodeVisitorAbstract
    {
        public function __construct(private array $helpers, private ?string $class) {}

        private function isTestClass(Node $n): bool
        {
            return $n instanceof Node\Name && in_array(strtolower($n->toString()),
                array_filter(['self', 'static', strtolower((string) $this->class), 'phpunit\framework\assert', 'tests\testcase']), true);
        }

        public function leaveNode(Node $n)
        {
            $at = $n->getAttributes();
            if ($n instanceof Expr\FuncCall && $n->name instanceof Node\Name) {
                $name = $n->name->toString();
                if ($name === 'test' && $n->args === []) {
                    return new Expr\Variable('this', $at);
                }

                return new Expr\FuncCall(new Node\Name($this->helpers[strtolower($name)] ?? $name), $n->args, $at);
            }
            if ($n instanceof Expr\StaticCall && $n->name instanceof Node\Identifier && $this->isTestClass($n->class)) {
                $n = new Expr\MethodCall(new Expr\Variable('this', $at), $n->name, $n->args, $at);
            }
            if ($n instanceof Expr\MethodCall && isThis($n->var) && $n->name instanceof Node\Identifier
                && isset($this->helpers[$n->name->toLowerString()])) {
                return new Expr\FuncCall(new Node\Name($this->helpers[$n->name->toLowerString()]), $n->args, $at);
            }
            if ($n instanceof Expr\StaticPropertyFetch && $n->name instanceof Node\VarLikeIdentifier && $this->isTestClass($n->class)) {
                return new Expr\PropertyFetch(new Expr\Variable('this', $at), $n->name->toString(), $at);
            }
            if ($n instanceof Expr\PropertyFetch && isThis($n->var) && callName($n) === 'app') {
                return new Expr\FuncCall(new Node\Name('app'), [], $at);
            }
            if ($n instanceof Expr\ClassConstFetch && $n->name instanceof Node\Identifier && $n->name->toLowerString() !== 'class' && $this->isTestClass($n->class)) {
                return new Expr\ConstFetch(new Node\Name($n->name->toString()), $at);
            }
            if ($n instanceof Expr\ConstFetch) {
                $name = $n->name->getLast();

                return new Expr\ConstFetch(new Node\Name(in_array(strtolower($name), ['true', 'false', 'null'], true) ? strtolower($name) : $name), $at);
            }
            if ($n instanceof Expr\Closure && count($n->stmts) === 1 && $n->stmts[0] instanceof Stmt\Return_ && $n->stmts[0]->expr
                && capturesExactlyWhatItUses($n)) {
                return new Expr\ArrowFunction([
                    'static' => $n->static, 'byRef' => $n->byRef, 'params' => $n->params, 'returnType' => $n->returnType, 'expr' => $n->stmts[0]->expr,
                ], $at);
            }

            return $n;
        }
    }))->traverse($nodes);
}

/**
 * @param  list<Node>  $nodes
 * @param  Closure(Node): ?Node  $replace
 * @return list<Node>
 */
function replaceNodes(array $nodes, Closure $replace): array
{
    return (new NodeTraverser(new class($replace) extends NodeVisitorAbstract
    {
        public function __construct(private Closure $replace) {}

        public function leaveNode(Node $n)
        {
            return ($this->replace)($n);
        }
    }))->traverse($nodes);
}

/* ---------------------------------------------------------------- what kind of call is this? */

/**
 * The calls and property reads of a fluent chain, innermost first, plus what it starts from.
 *
 * @return array{0: Node, 1: list<Node>}
 */
function chain(Node $n): array
{
    $links = [];
    while ($n instanceof Expr\MethodCall || $n instanceof Expr\NullsafeMethodCall || $n instanceof Expr\PropertyFetch) {
        array_unshift($links, $n);
        $n = $n->var;
    }

    return [$n, $links];
}

/** @return 'expect'|'mock'|'testcase'|'static'|'fluent'|null */
function kindOf(Node $n): ?string
{
    if (! $n instanceof Expr) {
        return null;
    }
    [$base, $links] = chain($n);
    if ($base instanceof Expr\FuncCall && callName($base) === 'expect') {
        return 'expect';
    }
    if ($n instanceof Expr\MethodCall || $n instanceof Expr\StaticCall) {
        foreach ([$base instanceof Expr\StaticCall ? $base : null, ...$links] as $link) {
            if (! $link instanceof Expr\PropertyFetch && in_array(strtolower((string) callName($link)), MOCK_CALLS, true)) {
                return 'mock';
            }
        }
    }
    $name = (string) callName($n);
    if ($n instanceof Expr\MethodCall && isThis($n->var) && preg_match(TEST_CASE_CALL, $name)) {
        return 'testcase';
    }
    if ($n instanceof Expr\StaticCall && stripos($name, 'assert') === 0) {
        return 'static';
    }
    if (($n instanceof Expr\MethodCall || $n instanceof Expr\NullsafeMethodCall) && stripos($name, 'assert') === 0) {
        return 'fluent';
    }

    return null;
}

/* ---------------------------------------------------------------- printing */

/** Prints code without formatting or comments. Assertions inside it become `§`, because they are compared on their own. */
function render(Node|array|null $node, bool $keepRoot = false): string
{
    if ($node === null) {
        return '';
    }
    $nodes = (new NodeTraverser(new CloningVisitor))->traverse(is_array($node) ? $node : [$node]);
    // Every link of the root's own chain, so that only what is nested inside it gets replaced.
    $root = $keepRoot ? [$nodes[0], ...chain($nodes[0])[1], chain($nodes[0])[0]] : [];
    $nodes = (new NodeTraverser(new class($root) extends NodeVisitorAbstract
    {
        public function __construct(private array $root) {}

        public function enterNode(Node $n)
        {
            if (in_array($n, $this->root, true)) {
                return null;
            }
            $kind = kindOf($n);
            if ($kind === 'fluent') {
                while (kindOf($n) === 'fluent') {
                    $n = $n->var;
                }

                return $n;
            }
            if ($kind !== null) {
                $count = $kind === 'expect' ? max(1, count(expectEvents($n, []))) : 1;

                return new Expr\FuncCall(new Node\Name($kind === 'mock' ? '§mock' : '§'), [new Node\Arg(new Scalar\Int_($count))]);
            }

            return null;
        }

        public function leaveNode(Node $n)
        {
            $n->setAttributes([]);
            if ($n instanceof Stmt\Nop) {
                return NodeVisitor::REMOVE_NODE;
            }
            // `expect($a)->toBe(1)->and($b)->toBe(2);` stands for two statements.
            if ($n instanceof Stmt\Expression && callName($n->expr) === '§') {
                $count = $n->expr->args[0]->value->value;

                return array_map(fn () => new Stmt\Expression(new Expr\FuncCall(new Node\Name('§'))), range(1, $count));
            }

            return null;
        }
    }))->traverse($nodes);

    $printer = new PrettyPrinter\Standard(['shortArraySyntax' => true]);
    $text = $nodes === [] ? '' : ($nodes[0] instanceof Expr
        ? implode(', ', array_map(fn ($n) => $printer->prettyPrintExpr($n), $nodes))
        : $printer->prettyPrint($nodes));

    return rtrim($text, ';');
}

function renderArg(Node $arg): string
{
    return $arg instanceof Node\Arg
        ? ($arg->name ? $arg->name->toString().': ' : '').($arg->unpack ? '...' : '').render($arg->value)
        : '...';
}

/** @return list<string> */
function renderArgs(array $args): array
{
    return array_map('renderArg', $args);
}

/* ---------------------------------------------------------------- events: one per assertion, mock chain or statement */

/**
 * @param  list<string>  $context
 * @return array{type: string, style: string, op: string, not: bool, actual: ?string, expected: list<string>, message: ?string,
 *     context: string, line: int, show: string, actualNode: ?Node, expectedNode: ?Node, unknown: ?string, raw: string}
 */
function event(string $type, Node $at, array $context, array $with = []): array
{
    return $with + [
        'type' => $type, 'style' => '', 'op' => '', 'not' => false, 'actual' => null, 'expected' => [], 'message' => null,
        'context' => implode(' > ', $context), 'line' => $at->getStartLine(), 'show' => '', 'actualNode' => null,
        'expectedNode' => null, 'unknown' => null, 'raw' => '',
    ];
}

/**
 * Argument nodes by parameter name, or null when they can't be told apart (spread, unknown name).
 *
 * @return ?array<string, Node>
 */
function bindArguments(array $args, ReflectionMethod $method): ?array
{
    $parameters = array_map(fn ($p) => $p->getName(), $method->getParameters());
    $bound = [];
    foreach ($args as $i => $arg) {
        if (! $arg instanceof Node\Arg || $arg->unpack) {
            return null;
        }
        $name = $arg->name?->toString() ?? ($parameters[$i] ?? null);
        if ($name === null || ! in_array($name, $parameters, true)) {
            return null;
        }
        $bound[$name] = $arg->value;
    }

    return $bound;
}

function testCaseEvent(Expr\MethodCall $n, array $context): array
{
    static $canonical = null;
    $canonical ??= array_change_key_case(array_combine(array_keys(MATCHERS), array_keys(MATCHERS)));

    $raw = $n->name->toString();
    $show = '$this->'.$raw.'('.implode(', ', renderArgs($n->args)).')';
    $base = ['style' => 'testcase', 'raw' => strtolower($raw), 'show' => $show];
    $bound = method_exists(PHPUnit\Framework\Assert::class, $raw)
        ? bindArguments($n->args, new ReflectionMethod(PHPUnit\Framework\Assert::class, $raw))
        : null;

    if ($bound === null) {
        return event('assertion', $n, $context, $base + ['op' => strtolower($raw), 'expected' => renderArgs($n->args)]);
    }

    $message = isset($bound['message']) ? render($bound['message']) : null;
    unset($bound['message']);
    $values = array_values($bound);
    $name = $canonical[strtolower($raw)] ?? null;
    if ($name === null) {
        return event('assertion', $n, $context, $base + ['op' => strtolower($raw), 'expected' => array_map('render', $values), 'message' => $message]);
    }

    [$matcher, $not] = MATCHERS[$name];
    $actual = count($values) === 1 ? $values[0] : ($values[1] ?? null);
    $expected = count($values) === 1 ? [] : [$values[0], ...array_slice($values, 2)];

    return event('assertion', $n, $context, $base + [
        'op' => $matcher, 'not' => $not, 'actual' => render($actual), 'expected' => array_map('render', $expected),
        'message' => $message, 'actualNode' => $actual, 'expectedNode' => $expected[0] ?? null,
    ]);
}

/**
 * One event per matcher in an `expect()` chain.
 *
 * @return list<array>
 */
function expectEvents(Node $n, array $context): array
{
    [$base, $links] = chain($n);
    $subject = $base->args[0]->value ?? null;
    $not = false;
    $events = [];
    $unknown = function (Node $at, string $why) use (&$events, &$subject, $context, $n) {
        $events[] = event('assertion', $at, $context, [
            'style' => 'expect', 'op' => '?', 'actual' => render($subject), 'unknown' => $why, 'show' => snippet($n),
        ]);
    };

    foreach ($links as $link) {
        $name = (string) callName($link);
        if ($name === 'not') {
            $not = ! $not;

            continue;
        }
        if ($name === 'and' && $link instanceof Expr\MethodCall) {
            $subject = $link->args[0]->value ?? null;
            $not = false;

            continue;
        }
        if (! $link instanceof Expr\MethodCall || ! method_exists(Pest\Mixins\Expectation::class, $name)) {
            $unknown($link, "`->$name` is not a matcher this script knows");

            return $events;
        }

        $show = fn (array $args) => 'expect('.render($subject).')'.($not ? '->not' : '')."->$name(".implode(', ', $args).')';
        $make = fn (array $expected, ?string $message, array $args) => event('assertion', $link, $context, [
            'style' => 'expect', 'op' => $name, 'not' => $not, 'actual' => render($subject), 'expected' => array_map('render', $expected),
            'message' => $message, 'actualNode' => $subject, 'expectedNode' => $expected[0] ?? null, 'show' => $show($args), 'raw' => $name,
        ]);

        if (in_array($name, ['toContain', 'toContainEqual'], true)) {
            if ($not && count($link->args) > 1) {
                $unknown($link, "`->not->$name()` with several needles passes when any one of them is absent");
            } else {
                foreach ($link->args as $arg) {
                    $arg->unpack ? $unknown($link, 'spread argument') : $events[] = $make([$arg->value], null, [render($arg->value)]);
                }
            }
        } else {
            $bound = bindArguments($link->args, new ReflectionMethod(Pest\Mixins\Expectation::class, $name));
            if ($bound === null) {
                $unknown($link, 'arguments this script cannot match to parameters');
            } else {
                $message = isset($bound['message']) ? render($bound['message']) : null;
                unset($bound['message']);
                $events[] = $make(array_values($bound), $message, renderArgs($link->args));
            }
        }
        $not = false;
    }
    if ($events === []) {
        $unknown($n, 'expect() without a matcher asserts nothing');
    }

    return $events;
}

function snippet(Node $n): string
{
    return render($n, true);
}

/** Collects assertion and mock events inside an expression, in source order. */
function collect(Node $n, array $context, array &$events): void
{
    $args = function (array $args) use ($context, &$events) {
        foreach ($args as $arg) {
            collect($arg, $context, $events);
        }
    };

    switch (kindOf($n)) {
        case 'expect':
            array_push($events, ...expectEvents($n, $context));
            [$base, $links] = chain($n);
            $args($base->args);
            foreach ($links as $link) {
                $args($link->args ?? []);
            }

            return;
        case 'testcase':
            $events[] = testCaseEvent($n, $context);
            $args($n->args);

            return;
        case 'static':
            $rendered = renderArgs($n->args);
            $name = render($n->class instanceof Node\Name ? new Expr\ConstFetch($n->class) : $n->class).'::'.callName($n);
            $events[] = event('assertion', $n, $context, ['style' => 'static', 'op' => strtolower($name), 'expected' => $rendered,
                'show' => $name.'('.implode(', ', $rendered).')', 'raw' => strtolower($name)]);
            $args($n->args);

            return;
        case 'fluent':
            collect($n->var, $context, $events);
            $root = $n->var;
            while (kindOf($root) === 'fluent') {
                $root = $root->var;
            }
            $rendered = renderArgs($n->args);
            // A request or other long expression is compared once, as the statement the chain hangs off.
            $subject = isSimple($root) ? render($root) : '…';
            $events[] = event('assertion', $n, $context, ['style' => 'fluent', 'op' => '->'.strtolower(callName($n)), 'actual' => $subject,
                'expected' => $rendered, 'show' => $subject.'->'.callName($n).'('.implode(', ', $rendered).')', 'raw' => strtolower(callName($n)),
                'line' => $n->name->getStartLine()]);
            $args($n->args);

            return;
        case 'mock':
            $events[] = event('mock', $n, $context, ['show' => render($n, true)]);
            [$base, $links] = chain($n);
            $args($base->args ?? []);
            foreach ($links as $link) {
                $args($link->args ?? []);
            }

            return;
    }

    if ($n instanceof Expr\Closure || $n instanceof Expr\ArrowFunction) {
        $context[] = 'closure';
    }
    foreach ($n->getSubNodeNames() as $name) {
        foreach (is_array($n->$name) ? $n->$name : [$n->$name] as $child) {
            if ($child instanceof Node) {
                collect($child, $context, $events);
            }
        }
    }
}

function isSimple(Node $n): bool
{
    return $n instanceof Expr\Variable || ($n instanceof Expr\PropertyFetch && isSimple($n->var));
}

/**
 * @param  list<Stmt>  $stmts
 * @param  list<string>  $context
 */
function walk(array $stmts, array $context, array &$events): void
{
    $block = function (Node $at, string $header, array $headerNodes, array $body) use ($context, &$events) {
        $events[] = event('statement', $at, $context, ['show' => $header]);
        foreach (array_filter($headerNodes) as $node) {
            collect($node, $context, $events);
        }
        walk($body, [...$context, $header], $events);
    };

    foreach ($stmts as $s) {
        if ($s instanceof Stmt\Nop) {
            continue;
        }
        if ($s instanceof Stmt\Block) {
            walk($s->stmts, $context, $events);
        } elseif ($s instanceof Stmt\If_) {
            $block($s, 'if ('.render($s->cond).')', [$s->cond], $s->stmts);
            foreach ($s->elseifs as $elseif) {
                $block($elseif, 'elseif ('.render($elseif->cond).')', [$elseif->cond], $elseif->stmts);
            }
            if ($s->else) {
                $block($s->else, 'else of if ('.render($s->cond).')', [], $s->else->stmts);
            }
        } elseif ($s instanceof Stmt\Foreach_) {
            $block($s, 'foreach ('.render($s->expr).' as '.($s->keyVar ? render($s->keyVar).' => ' : '').render($s->valueVar).')', [$s->expr], $s->stmts);
        } elseif ($s instanceof Stmt\For_) {
            $block($s, 'for ('.render($s->init).'; '.render($s->cond).'; '.render($s->loop).')', [], $s->stmts);
        } elseif ($s instanceof Stmt\While_ || $s instanceof Stmt\Do_) {
            $block($s, ($s instanceof Stmt\Do_ ? 'do while (' : 'while (').render($s->cond).')', [$s->cond], $s->stmts);
        } elseif ($s instanceof Stmt\TryCatch) {
            $block($s, 'try', [], $s->stmts);
            foreach ($s->catches as $catch) {
                $types = implode('|', array_map(fn ($type) => $type->toString(), $catch->types));
                $block($catch, "catch ($types ".render($catch->var).')', [], $catch->stmts);
            }
            if ($s->finally) {
                $block($s->finally, 'finally', [], $s->finally->stmts);
            }
        } elseif ($s instanceof Stmt\Switch_) {
            foreach ($s->cases as $case) {
                $block($case, 'switch ('.render($s->cond).') case '.($case->cond ? render($case->cond) : 'default'), [], $case->stmts);
            }
        } else {
            $kind = $s instanceof Stmt\Expression ? kindOf($s->expr) : null;
            $root = $s instanceof Stmt\Expression ? $s->expr : null;
            while ($root && kindOf($root) === 'fluent') {
                $root = $root->var;
            }
            if (in_array($kind, [null, 'fluent'], true) && ! ($kind === 'fluent' && (isSimple($root) || kindOf($root) !== null))) {
                $events[] = event('statement', $s, $context, ['show' => render($s)]);
            }
            collect($s, $context, $events);
        }
    }
}

/* ---------------------------------------------------------------- comparing */

function isLiteral(?Node $n, array $literalVariables = []): bool
{
    return match (true) {
        $n instanceof Scalar\InterpolatedString => false,
        $n instanceof Scalar, $n instanceof Expr\ConstFetch => true,
        $n instanceof Expr\ClassConstFetch => $n->class instanceof Node\Name,
        $n instanceof Expr\UnaryMinus, $n instanceof Expr\UnaryPlus => isLiteral($n->expr, $literalVariables),
        $n instanceof Expr\BinaryOp => isLiteral($n->left, $literalVariables) && isLiteral($n->right, $literalVariables),
        $n instanceof Expr\Array_ => array_filter($n->items, fn ($item) => ! $item || ! isLiteral($item->value, $literalVariables)) === [],
        $n instanceof Expr\Variable => is_string($n->name) && (isset($literalVariables[$n->name]) || preg_match('~^§?expected~i', $n->name)),
        $n instanceof Expr\FuncCall => in_array(callName($n), EXPECTED_VALUE_FUNCTIONS, true)
            && array_filter($n->args, fn ($arg) => ! $arg instanceof Node\Arg || ! isLiteral($arg->value, $literalVariables)) === [],
        default => false,
    };
}

/**
 * @return array{cost: float, problems: list<array{0: string, 1?: string}>, swapped: bool}
 */
function compareEvents(array $o, array $c, array $literals): array
{
    $result = fn (float $cost, array $problems = [], bool $swapped = false) => compact('cost', 'problems', 'swapped');
    if ($o['type'] !== $c['type']) {
        return $result(INF);
    }
    $problems = [];
    $cost = 0.0;
    $add = function (string $type, float $weight, string $why = '') use (&$problems, &$cost) {
        $problems[] = [$type, $why];
        $cost += $weight;
    };

    if ($o['type'] !== 'assertion') {
        if ($o['show'] !== $c['show']) {
            similar_text($o['show'], $c['show'], $percent);
            if ($percent < 60) {
                return $result(INF);
            }
            $add($o['type'] === 'mock' ? 'MOCK' : 'STATEMENT', 1 + (100 - $percent) / 40);
        }
        if ($o['context'] !== $c['context']) {
            $add('CONTEXT', 1, "was in: {$o['context']}; now in: {$c['context']}");
        }

        return $result($cost, $problems);
    }

    if ($c['unknown'] !== null) {
        return $result($o['actual'] === $c['actual'] ? 1 : 3, [['UNKNOWN', $c['unknown']]]);
    }

    // Two calls of the same style must use the same method; across styles the matcher has to be the mapped one.
    $sameMatcher = $o['style'] === $c['style'] ? $o['raw'] === $c['raw'] : $o['op'] === $c['op'];
    $sameOp = $o['op'] === $c['op'];
    if (! $sameMatcher) {
        $add('MATCHER', $sameOp ? 0.5 : 1.5);
    }
    if ($o['not'] !== $c['not']) {
        $add('NOT', 1, $o['not'] ? 'the negation is gone' : 'a negation was added');
    }

    $swapped = false;
    $sameExpected = $o['expected'] === $c['expected'];
    $sameActual = $o['actual'] === $c['actual'];
    if ((! $sameExpected || ! $sameActual) && in_array($o['op'], SYMMETRIC, true) && in_array($c['op'], SYMMETRIC, true)
        && $o['actual'] === ($c['expected'][0] ?? null) && $c['actual'] === ($o['expected'][0] ?? null)
        && array_slice($o['expected'], 1) === array_slice($c['expected'], 1)) {
        $swapped = $sameExpected = $sameActual = true;
        $cost += 0.1;
    }
    if (! $sameExpected) {
        $add('EXPECTED', 1.5);
    }
    if (! $sameActual) {
        $add('ACTUAL', 1.5);
    }
    if (! $sameOp && ! $sameExpected && ! $sameActual || (! $sameOp && $o['actual'] === null && $c['actual'] === null && (! $sameExpected || $o['expected'] === []))) {
        return $result(INF);
    }

    if ($o['message'] !== $c['message']) {
        $add('MESSAGE', 1, match (null) {
            $c['message'] => 'lost',
            $o['message'] => 'added',
            default => 'changed',
        });
    } elseif ($c['message'] !== null && $c['style'] === 'expect' && $c['not']) {
        $add('MESSAGE', 0.2, 'after `->not`, Pest truncates the message and prints it as an expected value');
    }
    if ($c['style'] === 'expect' && $c['expectedNode'] && in_array($c['op'], SYMMETRIC, true)
        && isLiteral($c['actualNode'], $literals) && ! isLiteral($c['expectedNode'], $literals)) {
        $add('INVERTED', 0.2, 'the produced value belongs in expect()');
    }
    if ($c['op'] === 'toHaveKey' && $c['style'] === 'expect' && $o['style'] !== 'expect'
        && $c['expectedNode'] instanceof Scalar\String_ && str_contains($c['expectedNode']->value, '.')) {
        $add('UNKNOWN', 0.1, 'toHaveKey also resolves a dotted key as a nested path; assertArrayHasKey does not');
    }
    if ($o['context'] !== $c['context']) {
        $add('CONTEXT', 1, "was in: {$o['context']}; now in: {$c['context']}");
    }

    return $result($cost, $problems, $swapped);
}

/** Variables assigned exactly once in these statements, from a literal. */
function literalVariables(array $stmts): array
{
    $found = [];
    foreach ((new PhpParser\NodeFinder)->findInstanceOf($stmts, Expr\Assign::class) as $assign) {
        if ($assign->var instanceof Expr\Variable && is_string($assign->var->name)) {
            $found[$assign->var->name][] = isLiteral($assign->expr);
        }
    }

    return array_filter($found, fn ($assignments) => $assignments === [true]);
}

/**
 * Aligns two event lists at the lowest total cost, then reports every difference.
 *
 * @param  list<array>  $old
 * @param  list<array>  $new
 */
function compareLists(string $where, array $old, array $new, array $literals = []): void
{
    global $pairedAssertions;
    $gap = 2.2;
    $n = count($old);
    $m = count($new);
    $pairs = [];
    $cost = [[0.0]];
    for ($i = 0; $i <= $n; $i++) {
        for ($j = 0; $j <= $m; $j++) {
            if ($i === 0 && $j === 0) {
                continue;
            }
            $best = INF;
            if ($i > 0 && $j > 0) {
                $pairs[$i][$j] = compareEvents($old[$i - 1], $new[$j - 1], $literals);
                $best = $cost[$i - 1][$j - 1] + $pairs[$i][$j]['cost'];
            }
            $cost[$i][$j] = min($best, $i > 0 ? $cost[$i - 1][$j] + $gap : INF, $j > 0 ? $cost[$i][$j - 1] + $gap : INF);
        }
    }

    $missing = [];
    $extra = [];
    $matched = [];
    for ($i = $n, $j = $m; $i > 0 || $j > 0;) {
        if ($i > 0 && $j > 0 && $cost[$i][$j] === $cost[$i - 1][$j - 1] + $pairs[$i][$j]['cost']) {
            $matched[] = [$old[--$i], $new[--$j], $pairs[$i + 1][$j + 1]];
        } elseif ($i > 0 && $cost[$i][$j] === $cost[$i - 1][$j] + $gap) {
            $missing[] = $old[--$i];
        } else {
            $extra[] = $new[--$j];
        }
    }

    foreach (array_reverse($matched) as [$o, $c, $comparison]) {
        $pairedAssertions += $o['type'] === 'assertion' ? 1 : 0;
        foreach ($comparison['problems'] as $problem) {
            report($problem[0], $where, [$o['line'], $c['line']], $o['show'], $c['show'], $problem[1] ?? '');
        }
        if ($comparison['swapped']) {
            report('SWAPPED', $where, [$o['line'], $c['line']], $o['show'], $c['show']);
        }
    }
    $extra = array_reverse($extra);
    foreach (array_reverse($missing) as $o) {
        foreach ($extra as $k => $c) {
            $comparison = compareEvents($o, $c, $literals);
            if ($comparison['cost'] <= 0.1 || ($comparison['cost'] < INF && array_diff(array_column($comparison['problems'], 0), ['CONTEXT', 'INVERTED']) === [])) {
                unset($extra[$k]);
                $pairedAssertions += $o['type'] === 'assertion' ? 1 : 0;
                report('REORDERED', $where, [$o['line'], $c['line']], $o['show'], $c['show']);
                foreach ($comparison['problems'] as $problem) {
                    report($problem[0], $where, [$o['line'], $c['line']], $o['show'], $c['show'], $problem[1] ?? '');
                }

                continue 2;
            }
        }
        report('MISSING', $where, [$o['line'], null], $o['show']);
    }
    foreach ($extra as $c) {
        $c['unknown'] !== null
            ? report('UNKNOWN', $where, [null, $c['line']], '', $c['show'], $c['unknown'])
            : report('EXTRA', $where, [null, $c['line']], '', $c['show']);
    }
}

/** @param  list<Stmt>  $old  @param  list<Stmt>  $new */
function compareBodies(string $where, array $old, array $new): void
{
    $oldEvents = [];
    $newEvents = [];
    walk($old, [], $oldEvents);
    walk($new, [], $newEvents);
    compareLists($where, $oldEvents, $newEvents, literalVariables($new));
}

/* ---------------------------------------------------------------- data providers and datasets */

/**
 * Cases of a provider or dataset, or null when they aren't written out one by one.
 *
 * @param  list<Stmt>  $stmts
 * @return ?array<string, Node> case name => value
 */
function casesOf(array $stmts): ?array
{
    $cases = [];
    $index = 0;
    $add = function (?Node $key, Node $value) use (&$cases, &$index) {
        $name = $key === null ? '#'.$index++ : ($key instanceof Scalar\String_ ? $key->value : render($key));
        if (isset($cases[$name])) {
            $name .= ' (duplicate '.count($cases).')';
        }
        $cases[$name] = $value;
    };
    foreach ($stmts as $s) {
        if ($s instanceof Stmt\Nop) {
            continue;
        }
        if ($s instanceof Stmt\Return_ && $s->expr instanceof Expr\Array_) {
            foreach ($s->expr->items as $item) {
                if ($item->unpack) {
                    return null;
                }
                $add($item->key, $item->value);
            }
        } elseif ($s instanceof Stmt\Expression && $s->expr instanceof Expr\Yield_ && $s->expr->value) {
            $add($s->expr->key, $s->expr->value);
        } else {
            return null;
        }
    }

    return $cases;
}

/**
 * What a case hands to its test.
 *
 * @return array{closure: bool, stmts: list<Stmt>, values: array<string|int, Node>, list: bool}
 */
function caseShape(Node $value): array
{
    if ($value instanceof Expr\Array_ && count($value->items) === 1 && ! $value->items[0]->key
        && ($value->items[0]->value instanceof Expr\Closure || $value->items[0]->value instanceof Expr\ArrowFunction)) {
        $value = $value->items[0]->value;
    }
    $closure = $value instanceof Expr\Closure || $value instanceof Expr\ArrowFunction;
    $stmts = [];
    if ($closure) {
        $stmts = $value instanceof Expr\ArrowFunction ? [] : $value->stmts;
        $last = $value instanceof Expr\ArrowFunction ? $value->expr : null;
        if ($last === null && end($stmts) instanceof Stmt\Return_) {
            $last = array_pop($stmts)->expr;
        }
        $value = $last;
    }
    $list = $value instanceof Expr\Array_;
    $values = [];
    if ($list) {
        foreach ($value->items as $i => $item) {
            $values[$item->key instanceof Scalar\String_ || $item->key instanceof Scalar\Int_ ? $item->key->value : ($item->key ? render($item->key) : $i)] = $item->value;
        }
    } elseif ($value) {
        $values = [$value];
    }

    return compact('closure', 'stmts', 'values', 'list');
}

/** @param  array<string, Node>  $old  @param  array<string, Node>  $new */
function compareCases(string $where, array $old, array $new): void
{
    foreach (array_diff_key($old, $new) as $name => $value) {
        report('DATASET', $where, [$value->getStartLine(), null], "case '$name'", '', 'case is gone');
    }
    foreach (array_diff_key($new, $old) as $name => $value) {
        report('DATASET', $where, [null, $value->getStartLine()], '', "case '$name'", 'case is new');
    }
    $order = null;
    foreach ($new as $name => $value) {
        $shape = caseShape($value);
        $keys = array_keys($shape['values']);
        $order ??= $keys;
        if ($keys !== $order) {
            report('DATASET', $where, [null, $value->getStartLine()], implode(', ', $order), implode(', ', $keys), "case '$name' lists its keys in a different order; Pest passes them by position");
        }
        if (! isset($old[$name])) {
            continue;
        }
        $events = [];
        foreach ([caseShape($old[$name]), $shape] as $side) {
            $list = [];
            walk($side['stmts'], [], $list);
            ksort($side['values']);
            foreach ($side['values'] as $key => $node) {
                $list[] = event('statement', $node, [], ['show' => "$key => ".render($node)]);
                collect($node, [], $list);
            }
            $events[] = $list;
        }
        compareLists("$where, case '$name'", $events[0], $events[1]);
    }
}

/**
 * Names every value a test takes from its dataset after the dataset key, whatever the test calls it,
 * and removes the statements that only unpack it.
 *
 * @param  list<Node\Param>  $params
 * @param  list<Stmt>  $stmts
 * @param  ?array<string, Node>  $cases
 * @return list<Stmt>
 */
function bindDataset(array $params, array $stmts, ?array $cases, bool $byPosition): array
{
    $names = array_map(fn ($p) => $p->var->name, $params);
    $shape = $cases ? caseShape(reset($cases)) : null;
    $keys = $shape ? array_map('strval', array_keys($shape['values'])) : array_map('strval', array_keys($names));
    $map = [];
    $whole = [];

    if (count($names) === 1 && $shape && $shape['closure']) {
        $whole[$names[0]] = true;
    } else {
        foreach ($names as $i => $name) {
            $map[$name] = ! $byPosition && in_array($name, $keys, true) ? $name : ($keys[$i] ?? (string) $i);
        }
    }

    $isWhole = function (?Node $n) use (&$whole): bool {
        if ($n instanceof Expr\FuncCall && $n->name instanceof Expr\Variable && $n->args === []) {
            $n = $n->name;
        }

        return $n instanceof Expr\Variable && is_string($n->name) && isset($whole[$n->name]);
    };
    $keyOf = fn (?Node $n) => $n instanceof Expr\ArrayDimFetch && $isWhole($n->var)
        && ($n->dim instanceof Scalar\String_ || $n->dim instanceof Scalar\Int_) ? (string) $n->dim->value : null;

    foreach ($whole === [] ? [] : $stmts as $i => $s) {
        if (! $s instanceof Stmt\Expression || ! $s->expr instanceof Expr\Assign) {
            continue;
        }
        ['var' => $target, 'expr' => $source] = ['var' => $s->expr->var, 'expr' => $s->expr->expr];
        if ($target instanceof Expr\Variable && $isWhole($source)) {
            $shape['list'] ? $whole[$target->name] = true : $map[$target->name] = '0';
            unset($stmts[$i]);
        } elseif ($target instanceof Expr\Variable && $keyOf($source) !== null) {
            $map[$target->name] = $keyOf($source);
            unset($stmts[$i]);
        } elseif (($target instanceof Expr\List_ || $target instanceof Expr\Array_) && $isWhole($source)) {
            foreach ($target->items as $position => $item) {
                if ($item && $item->value instanceof Expr\Variable) {
                    $map[$item->value->name] = $item->key instanceof Scalar\String_ ? $item->key->value : ($keys[$position] ?? (string) $position);
                }
            }
            unset($stmts[$i]);
        }
    }
    if ($shape && ! $shape['list']) {
        $map += array_fill_keys(array_keys($whole), '0');
    }

    return (new NodeTraverser(new class($map, $isWhole, $keyOf, $shape !== null && ! $shape['list']) extends NodeVisitorAbstract
    {
        public function __construct(private array $map, private Closure $isWhole, private Closure $keyOf, private bool $scalar) {}

        public function enterNode(Node $n)
        {
            if (($key = ($this->keyOf)($n)) !== null) {
                return new Expr\Variable('§'.$key, $n->getAttributes());
            }
            if ($this->scalar && $n instanceof Expr\FuncCall && ($this->isWhole)($n)) {
                return new Expr\Variable('§0', $n->getAttributes());
            }
            if ($n instanceof Expr\Variable && is_string($n->name) && isset($this->map[$n->name])) {
                return new Expr\Variable('§'.$this->map[$n->name], $n->getAttributes());
            }

            return null;
        }
    }))->traverse(array_values($stmts));
}

/* ---------------------------------------------------------------- reading the two files */

function routine(string $name, Node $at, array $params, array $stmts): array
{
    return ['name' => $name, 'line' => $at->getStartLine(), 'params' => $params, 'stmts' => $stmts];
}

/** @return list<Stmt\ClassMethod> */
function traitMethods(string $trait): array
{
    global $ref;
    if (! str_starts_with($trait, 'Tests\\')) {
        return [];
    }
    $path = 'tests/'.str_replace('\\', '/', substr($trait, 6)).'.php';
    $source = (is_file($ref) ? null : shell_exec('git show '.escapeshellarg("$ref:$path").' 2>/dev/null')) ?: @file_get_contents($path);
    if (! $source) {
        return [];
    }

    return (new PhpParser\NodeFinder)->findInstanceOf(parse($source, $path), Stmt\ClassMethod::class);
}

/** Strips `test` from a method name: test_foo_bar, testFooBar. */
function withoutTestPrefix(string $name): string
{
    return preg_replace('~^test(_|(?=[A-Z0-9]))~', '', $name);
}

/** @return array<string, mixed> */
function readOriginal(string $source, string $file): array
{
    $side = ['class' => null, 'tests' => [], 'hooks' => [], 'routines' => [], 'consts' => [], 'traits' => [], 'providers' => []];
    $statements = topLevel(parse($source, 'the original'));
    $classes = array_values(array_filter($statements, fn ($s) => $s instanceof Stmt\Class_));
    $main = null;
    foreach ($classes as $class) {
        if ($class->name->toString() === basename($file, '.php')) {
            $main = $class;
        }
    }
    $main ??= $classes[0] ?? null;
    if (! $main) {
        fwrite(STDERR, "the original has no test class; is it already converted?\n");
        exit(2);
    }
    $side['class'] = $main->namespacedName?->toString();

    if (! in_array($main->extends?->toString(), ['Tests\TestCase', 'PHPUnit\Framework\TestCase'], true)) {
        report('UNKNOWN', 'class '.$main->name, [$main->getStartLine(), null], 'extends '.$main->extends, '', 'tests and hooks inherited from this parent are not compared');
    }
    foreach ($statements as $s) {
        if ($s instanceof Stmt\Function_) {
            $side['routines'][strtolower($s->name)] = routine($s->name, $s, $s->params, $s->stmts);
        } elseif ($s instanceof Stmt\Const_) {
            foreach ($s->consts as $const) {
                $side['consts'][$const->name->toString()] = $const;
            }
        } elseif ($s !== $main && ! $s instanceof Stmt\Use_ && ! $s instanceof Stmt\GroupUse && ! $s instanceof Stmt\Nop && ! $s instanceof Stmt\Declare_) {
            report('UNKNOWN', 'file level', [$s->getStartLine(), null], $s instanceof Stmt\ClassLike ? 'class '.$s->name : render($s), '', 'not part of the test class; check by hand where it went');
        }
    }
    foreach ($main->attrGroups as $group) {
        foreach ($group->attrs as $attribute) {
            if ($attribute->name->getLast() !== 'Group') {
                report('UNKNOWN', 'class '.$main->name, [$attribute->getStartLine(), null], '#['.$attribute->name->getLast().']', '', 'class attribute');
            }
        }
    }

    $defaults = [];
    foreach ($main->stmts as $s) {
        if ($s instanceof Stmt\TraitUse) {
            foreach ($s->traits as $trait) {
                $side['traits'][] = $trait->toString();
            }
        } elseif ($s instanceof Stmt\ClassConst) {
            foreach ($s->consts as $const) {
                $side['consts'][$const->name->toString()] = $const;
            }
        } elseif ($s instanceof Stmt\Property) {
            foreach ($s->props as $property) {
                if ($property->default) {
                    $at = $property->getAttributes();
                    $defaults[] = new Stmt\Expression(new Expr\Assign(new Expr\PropertyFetch(new Expr\Variable('this', $at), $property->name->toString(), $at), $property->default, $at), $at);
                }
            }
        } elseif ($s instanceof Stmt\ClassMethod) {
            readMethod($s, $side);
        } elseif (! $s instanceof Stmt\Nop) {
            report('UNKNOWN', 'class '.$main->name, [$s->getStartLine(), null], get_class($s), '', 'class member');
        }
    }
    if ($defaults !== []) {
        $side['hooks']['beforeEach'] = [...$defaults, ...($side['hooks']['beforeEach'] ?? [])];
    }

    return $side;
}

function readMethod(Stmt\ClassMethod $method, array &$side): void
{
    $name = $method->name->toString();
    $stmts = $method->stmts ?? [];
    if (isset(HOOKS[strtolower($name)])) {
        $isParentCall = fn ($s) => $s instanceof Stmt\Expression && $s->expr instanceof Expr\StaticCall && $s->expr->class instanceof Node\Name
            && $s->expr->class->toLowerString() === 'parent' && strcasecmp((string) callName($s->expr), $name) === 0;
        $code = array_values(array_filter($stmts, fn ($s) => ! $s instanceof Stmt\Nop));
        $position = array_search(true, array_map($isParentCall, $code), true);
        if (strcasecmp($name, 'setUp') === 0 && $position !== 0) {
            report('UNKNOWN', 'setUp', [$method->getStartLine(), null], 'parent::setUp() is '.($position === false ? 'not called' : 'not the first statement'), '', 'beforeEach always runs after it');
        }
        $side['hooks'][HOOKS[strtolower($name)]] = array_values(array_filter($code, fn ($s) => ! $isParentCall($s)));

        return;
    }

    $providers = [];
    $testWith = [];
    $isTest = (bool) preg_match('~^test~i', $name) || preg_match('~@test\b~', (string) $method->getDocComment());
    foreach ($method->attrGroups as $group) {
        foreach ($group->attrs as $attribute) {
            $argument = $attribute->args[0]->value ?? null;
            match (true) {
                $attribute->name->getLast() === 'Test' => $isTest = true,
                $attribute->name->getLast() === 'Group' => null,
                $attribute->name->getLast() === 'DataProvider' && $argument instanceof Scalar\String_ => $providers[] = strtolower($argument->value),
                $attribute->name->getLast() === 'TestWith' && $argument instanceof Expr\Array_ => $testWith[] = new Node\ArrayItem($argument, $attribute->args[1]->value ?? null),
                default => report('UNKNOWN', $name, [$attribute->getStartLine(), null], '#['.$attribute->name->getLast().']', '', 'method attribute'),
            };
        }
    }
    if (preg_match_all('~@dataProvider\s+(\w+)~', (string) $method->getDocComment(), $matches)) {
        array_push($providers, ...array_map('strtolower', $matches[1]));
    }

    $routine = routine($name, $method, $method->params, $stmts);
    if (! $isTest) {
        $side['routines'][strtolower($name)] = $routine;

        return;
    }
    $key = testKey(withoutTestPrefix($name));
    if (isset($side['tests'][$key])) {
        report('UNKNOWN', $name, [$method->getStartLine(), null], $name, '', 'two tests share this name once the prefix and case are dropped');
    }
    $side['tests'][$key] = $routine + ['providers' => $providers, 'testWith' => $testWith];
    array_push($side['providers'], ...$providers);
}

/** @return array<string, mixed> */
function readConverted(string $source): array
{
    $side = ['class' => null, 'tests' => [], 'hooks' => [], 'routines' => [], 'consts' => [], 'traits' => [], 'datasets' => []];
    foreach (topLevel(parse($source, 'the converted file')) as $s) {
        if ($s instanceof Stmt\Use_ || $s instanceof Stmt\GroupUse || $s instanceof Stmt\Nop || $s instanceof Stmt\Declare_) {
            continue;
        }
        if ($s instanceof Stmt\Function_) {
            $side['routines'][strtolower($s->name)] = routine($s->name, $s, $s->params, $s->stmts);

            continue;
        }
        if ($s instanceof Stmt\Const_) {
            foreach ($s->consts as $const) {
                $side['consts'][$const->name->toString()] = $const;
            }

            continue;
        }
        $unknown = fn (string $why) => report('UNKNOWN', 'file level', [null, $s->getStartLine()], '', $s instanceof Stmt\ClassLike ? 'class '.$s->name : render($s), $why);
        [$base, $links] = $s instanceof Stmt\Expression ? chain($s->expr) : [null, []];
        $function = callName($base);
        $argument = fn (int $i) => $base->args[$i]->value ?? null;

        if (in_array($function, ['test', 'it'], true)) {
            readTest($function, $argument(0), $argument(1), $links, $s, $side, $unknown);
        } elseif (in_array($function, HOOKS, true) && $links === [] && ($argument(0) instanceof Expr\Closure || $argument(0) instanceof Expr\ArrowFunction)) {
            $body = $argument(0) instanceof Expr\Closure ? $argument(0)->stmts : [new Stmt\Expression($argument(0)->expr, $argument(0)->getAttributes())];
            $side['hooks'][$function] = [...($side['hooks'][$function] ?? []), ...$body];
        } elseif ($function === 'dataset' && $links === [] && $argument(0) instanceof Scalar\String_) {
            $side['datasets'][$argument(0)->value] = $argument(1);
        } elseif (in_array($function, ['uses', 'pest'], true)
            && array_diff(array_map('callName', $links), ['use', 'uses', 'group', 'extend', 'extends']) === []) {
            foreach ([$base, ...$links] as $call) {
                foreach (in_array(callName($call), ['uses', 'use'], true) ? $call->args : [] as $arg) {
                    $side['traits'][] = $arg->value instanceof Expr\ClassConstFetch ? $arg->value->class->toString() : render($arg->value);
                }
            }
        } else {
            $unknown('file-level code this script does not recognize');
        }
    }

    return $side;
}

function readTest(string $function, ?Node $description, ?Node $closure, array $links, Stmt $s, array &$side, Closure $unknown): void
{
    if (! $description instanceof Scalar\String_ || ! ($closure instanceof Expr\Closure || $closure instanceof Expr\ArrowFunction)) {
        $unknown('a test needs a literal description and a closure');

        return;
    }
    $name = ($function === 'it' ? 'it ' : '').$description->value;
    $with = [];
    foreach ($links as $link) {
        if (callName($link) === 'with') {
            $with[] = $link->args;
        } elseif (callName($link) !== 'group') {
            report('UNKNOWN', "'$name'", [null, $link->name->getStartLine()], '', '->'.callName($link).'('.implode(', ', renderArgs($link->args ?? [])).')', 'test modifier that can change whether or how the test runs');
        }
    }
    $key = testKey($name);
    if (isset($side['tests'][$key])) {
        report('UNKNOWN', "'$name'", [null, $s->getStartLine()], '', $name, 'two tests share this name');
    }
    $side['tests'][$key] = routine($name, $s, $closure->params,
        $closure instanceof Expr\Closure ? $closure->stmts : [new Stmt\Expression($closure->expr, $closure->getAttributes())]) + ['with' => $with];
}

/** The body of a dataset() definition as statements. */
function datasetStatements(?Node $definition): array
{
    return match (true) {
        $definition instanceof Expr\Closure => $definition->stmts,
        $definition instanceof Expr\ArrowFunction => [new Stmt\Return_($definition->expr, $definition->getAttributes())],
        $definition !== null => [new Stmt\Return_($definition, $definition->getAttributes())],
        default => [],
    };
}

/** Looks a shared dataset up in tests/Datasets. */
function sharedDataset(string $name): ?Node
{
    if (! is_dir('tests/Datasets')) {
        return null;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator('tests/Datasets', FilesystemIterator::SKIP_DOTS)) as $path) {
        if ($path->getExtension() !== 'php') {
            continue;
        }
        foreach (topLevel(parse(file_get_contents($path), $path)) as $s) {
            if ($s instanceof Stmt\Expression && callName($s->expr) === 'dataset' && ($s->expr->args[0]->value->value ?? null) === $name) {
                return $s->expr->args[1]->value ?? null;
            }
        }
    }

    return null;
}

/* ---------------------------------------------------------------- pairing */

$original = readOriginal($old, $file);
$converted = readConverted($new);

// A helper that moved into a trait in tests/Support, and providers that come from a trait.
foreach (array_diff($converted['traits'], $original['traits']) as $trait) {
    foreach (traitMethods($trait) as $method) {
        $converted['routines'][$method->name->toLowerString()] ??= routine($method->name->toString(), $method, $method->params, $method->stmts ?? []) + ['trait' => $trait];
    }
}
$providerTraits = [];
foreach ($original['traits'] as $trait) {
    foreach (traitMethods($trait) as $method) {
        if (in_array($method->name->toLowerString(), $original['providers'], true)) {
            $original['routines'][$method->name->toLowerString()] ??= routine($method->name->toString(), $method, $method->params, $method->stmts ?? []);
            $providerTraits[] = $trait;
        }
    }
}
foreach (array_diff($original['traits'], $converted['traits'], $providerTraits) as $trait) {
    report('UNKNOWN', 'file level', [null, null], "use $trait;", '', 'the converted file has no uses() for this trait');
}

// A renamed helper: the only unpaired function with the same body.
$helpers = [];
foreach ([...$converted['routines'], ...$original['routines']] as $name => $routine) {
    $helpers[$name] = $routine['name'];
}
$body = fn (array $routine) => render(neutralize((new NodeTraverser(new CloningVisitor))->traverse($routine['stmts']), $helpers, $original['class']));
$unpaired = array_diff_key($original['routines'], $converted['routines'], array_flip($original['providers']));
foreach ($unpaired as $name => $routine) {
    $sameBody = array_keys(array_filter(array_diff_key($converted['routines'], $original['routines']), fn ($candidate) => $body($candidate) === $body($routine)));
    if (count($sameBody) === 1) {
        $helpers[$sameBody[0]] = $routine['name'];
        $converted['routines'][$name] = $converted['routines'][$sameBody[0]];
        unset($converted['routines'][$sameBody[0]]);
    }
}

// The rule has a helper take `$this->settings` as a Settings argument, because test() can't reach the property.
$settingsArguments = [];
foreach ($converted['routines'] as $name => $routine) {
    foreach ($routine['params'] as $i => $param) {
        if ($param->type instanceof Node\Name && $param->type->toString() === 'Tests\Support\Settings'
            && isset($original['routines'][$name]) && count($original['routines'][$name]['params']) === count($routine['params']) - 1) {
            $settingsArguments[$helpers[$name]] = $i;
            unset($routine['params'][$i]);
            $converted['routines'][$name]['params'] = array_values($routine['params']);
            $converted['routines'][$name]['stmts'] = replaceNodes($routine['stmts'], fn (Node $n) => $n instanceof Expr\Variable && $n->name === $param->var->name
                ? new Expr\PropertyFetch(new Expr\Variable('this'), 'settings', $n->getAttributes())
                : null);
        }
    }
}

$neutral = fn (array $nodes) => replaceNodes(neutralize($nodes, $helpers, $original['class']), function (Node $n) use ($settingsArguments) {
    $i = $n instanceof Expr\FuncCall ? ($settingsArguments[callName($n)] ?? null) : null;
    if ($i !== null && isset($n->args[$i]) && renderArg($n->args[$i]) === '$this->settings') {
        $args = $n->args;
        unset($args[$i]);

        return new Expr\FuncCall($n->name, array_values($args), $n->getAttributes());
    }

    return null;
});

/* constants */
foreach ($original['consts'] as $name => $const) {
    if (! isset($converted['consts'][$name])) {
        report('UNKNOWN', "const $name", [$const->getStartLine(), null], "$name = ".render($const->value), '', 'constant not found in the converted file');
    } elseif (render($neutral([$const->value])) !== render($neutral([$converted['consts'][$name]->value]))) {
        report('EXPECTED', "const $name", [$const->getStartLine(), $converted['consts'][$name]->getStartLine()], render($const->value), render($converted['consts'][$name]->value), 'constant value changed');
    }
}
foreach (array_diff_key($converted['consts'], $original['consts']) as $name => $const) {
    report('UNKNOWN', "const $name", [null, $const->getStartLine()], '', "$name = ".render($const->value), 'constant is new');
}

/* hooks */
foreach (HOOKS as $hook) {
    compareBodies($hook, $neutral($original['hooks'][$hook] ?? []), $neutral($converted['hooks'][$hook] ?? []));
}

/* helpers */
$signature = fn (array $routine) => array_map(fn ($p) => ($p->variadic ? '...' : '').'$'.$p->var->name.($p->default ? ' = '.render($neutral([$p->default])) : ''), $routine['params']);
foreach ($original['routines'] as $name => $routine) {
    if (in_array($name, $original['providers'], true)) {
        continue;
    }
    $counterpart = $converted['routines'][$name] ?? null;
    if ($counterpart === null) {
        report('UNKNOWN', "helper {$routine['name']}", [$routine['line'], null], $routine['name'].'()', '', 'helper not found in the converted file');

        continue;
    }
    if ($signature($routine) !== $signature($counterpart)) {
        report('STATEMENT', "helper {$routine['name']}", [$routine['line'], $counterpart['line']], implode(', ', $signature($routine)), implode(', ', $signature($counterpart)), 'parameters changed');
    }
    compareBodies("helper {$routine['name']}", $neutral($routine['stmts']), $neutral($counterpart['stmts']));
}
foreach (array_diff_key($converted['routines'], $original['routines']) as $routine) {
    if (! isset($routine['trait'])) {
        report('UNKNOWN', "helper {$routine['name']}", [null, $routine['line']], '', $routine['name'].'()', 'function is new');
    }
}

/* tests */
$usedDatasets = [];
$comparedDatasets = [];
foreach ($original['tests'] as $key => $test) {
    $counterpart = $converted['tests'][$key] ?? null;
    if ($counterpart === null) {
        report('UNKNOWN', $test['name'], [$test['line'], null], $test['name'], '', 'no converted test with this name');

        continue;
    }
    $where = "'{$counterpart['name']}'";

    $oldData = $test['testWith'] === [] ? [] : [new Stmt\Return_(new Expr\Array_($test['testWith']))];
    foreach ($test['providers'] as $provider) {
        if (isset($original['routines'][$provider])) {
            array_push($oldData, ...$original['routines'][$provider]['stmts']);
        } else {
            report('UNKNOWN', $where, [$test['line'], null], "data provider $provider", '', 'provider not found');
        }
    }
    $newData = [];
    foreach ($counterpart['with'] as $args) {
        $argument = $args[0]->value ?? null;
        if (count($args) !== 1 || count($counterpart['with']) > 1) {
            report('UNKNOWN', $where, [null, $counterpart['line']], '', '->with('.implode(', ', renderArgs($args)).')', 'combined datasets');
        }
        if ($argument instanceof Scalar\String_) {
            $usedDatasets[] = $argument->value;
            $definition = $converted['datasets'][$argument->value] ?? sharedDataset($argument->value);
            if ($definition === null) {
                report('UNKNOWN', $where, [null, $counterpart['line']], '', "dataset '{$argument->value}'", 'dataset not found');
            }
            $argument = $definition;
        }
        array_push($newData, ...datasetStatements($argument));
    }
    $oldData = $neutral($oldData);
    $newData = $neutral($newData);
    $oldCases = $oldData === [] ? [] : casesOf($oldData);
    $newCases = $newData === [] ? [] : casesOf($newData);

    $pair = md5(render($oldData).'|'.render($newData));
    if (! isset($comparedDatasets[$pair])) {
        $comparedDatasets[$pair] = true;
        if ($oldCases === null || $newCases === null) {
            compareBodies("$where, dataset", $oldData, $newData);
        } else {
            compareCases("$where, dataset", $oldCases, $newCases);
        }
    }

    compareBodies($where,
        bindDataset($test['params'], $neutral($test['stmts']), $oldCases, false),
        bindDataset($counterpart['params'], $neutral($counterpart['stmts']), $newCases, true));
}
foreach (array_diff_key($converted['tests'], $original['tests']) as $test) {
    report('UNKNOWN', "'{$test['name']}'", [null, $test['line']], '', $test['name'], 'no original test with this name');
}
foreach (array_diff(array_keys($converted['datasets']), $usedDatasets) as $name) {
    report('UNKNOWN', "dataset '$name'", [null, null], '', $name, 'no test in this file uses it');
}

/* ---------------------------------------------------------------- output */

$short = fn (string $s) => mb_strimwidth(preg_replace('~\s+~', ' ', $s), 0, 220, '…');
foreach ([...$problems, ...$swaps] as $p) {
    [$from, $to] = $p['lines'];
    $at = trim(($from ? "original:$from" : '').($to ? " -> :$to" : ''));
    printf("%-10s %s  %s%s\n", $p['type'], $p['where'], $at, $p['why'] !== '' ? "  ({$short($p['why'])})" : '');
    foreach (['was' => $p['was'], 'now' => $p['now']] as $label => $text) {
        if ($text !== '') {
            echo "           $label: {$short($text)}\n";
        }
    }
}
$unknowns = count(array_filter($problems, fn ($p) => $p['type'] === 'UNKNOWN'));
printf("%s%d tests, %d assertions paired: %d problems, %d unknown, %d swapped\n", $problems || $swaps ? "\n" : '',
    count($original['tests']), $pairedAssertions, count($problems) - $unknowns, $unknowns, count($swaps));

exit($problems ? 1 : 0);
