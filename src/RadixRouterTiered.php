<?php

declare(strict_types=1);

namespace Wilaak\Http;

require_once __DIR__ . '/RadixRouter.php';

/**
 * RadixRouter with a second tier for long-running PHP with opcache.jit=tracing.
 *
 * After WARMUP lookups, the routes without wildcards are compiled into flat integer tables
 * that answer matched requests. They read only the bytes that tell routes apart, then compare
 * each literal once. Everything the tables do not know (wildcards, backtracking, 404, 405,
 * paths to normalise) is answered by RadixRouter, as are all lookups before the warm-up ends,
 * so a process that serves one request does not pay for them.
 *
 * add() discards the tables. Assigning $tree or $static directly does not: call reset().
 */
class RadixRouterTiered extends RadixRouter
{
    /** Lookups before the tables are compiled. */
    private const WARMUP = 30;

    // Read by tables(). The arrays are untyped on purpose: with a type, the JIT counts
    // a reference up and down on every read of an element.
    private $methods = [];       // method => column, GET is 1 and unknown methods are 0
    private $staticLengths = []; // path length => true if a static route has it
    private $statics = [[]];     // column => path => result
    private int $start = 0;      // first word
    private $slots = [0];        // words and literals, see compile()
    private $classes = [];       // byte => position in a test row
    private $alternatives = [];  // word to go on with if a literal differs
    private $accept = [];        // row - 1 => last literal, row + column => RadixRouterTieredMatch

    private int $warmup = self::WARMUP;

    public function __clone()
    {
        $this->reset();
    }

    public function add(string|array $methods, string $pattern, mixed $handler): self
    {
        parent::add($methods, $pattern, $handler);
        $this->reset();
        return $this;
    }

    /** Forget the tables. They are compiled again after WARMUP lookups. */
    public function reset(): void
    {
        $this->warmup = self::WARMUP;
        $this->start = 0;
        $this->methods = $this->staticLengths = [];
        $this->statics = [[]];
    }

    public function lookup(string $method, string $path): array
    {
        // Keep this call. PHP 8.5's tracing JIT can write the integers tables() works
        // with over the caller's variables when it returns straight into code that
        // opcache has not cached, such as a script edited less than two seconds ago.
        return $this->tables($method, $path);
    }

    private function tables(string $method, string $path): array
    {
        if ($method === 'GET') {
            $column = 1;
        } elseif (isset($this->methods[$method])) {
            $column = (int) $this->methods[$method];
        } else {
            $column = 0;
        }
        $length = \strlen($path);
        if (isset($this->staticLengths[$length])) {
            $result = $this->statics[$column][$path] ?? null;
            if ($result !== null) {
                return $result;
            }
        }

        // One pass per literal and the parameter after it.
        $cursor = 0;
        $ends = 0;
        $word = $this->start;
        while (true) {
            // Byte tests: which literal can this be?
            while (($word & 3) === 1) {
                $at = $cursor + (($word >> 2) & 255);
                if ($at < $length) {
                    $at = (int) $this->classes[$path[$at]] + ($word >> 10);
                } else {
                    $at = $word >> 10;
                }
                $word = (int) $this->slots[$at];
            }
            if ($word === 0) {
                return $this->miss($method, $path);
            }
            $at = $cursor + (($word >> 3) & 255);
            if (($word & 4) !== 0) {
                // The literal that ends the path.
                $id = ($word >> 33) - 1;
                if ($at === $length && \str_ends_with($path, $this->accept[$id])) {
                    break;
                }
                $id = ($word >> 11) & 0xFFFF;
                $word = (int) $this->alternatives[$id];
                continue;
            }
            // A single byte after a parameter can only be the '/' that ended it.
            $id = ($word >> 33) - 1;
            if ($cursor === 0 ? !\str_starts_with($path, $this->slots[$id]) : ($at - $cursor !== 1 && \strpos($path, $this->slots[$id], $cursor) !== $cursor)) {
                $id = ($word >> 11) & 0xFFFF;
                $word = (int) $this->alternatives[$id];
                continue;
            }
            $cursor = \strpos($path, '/', $at);
            if ($cursor === false) {
                if ($at === $length) {
                    return $this->miss($method, $path);
                }
                $ends = ($ends << 10) | $length;
                $at = $word >> 33;
                $word = (int) $this->slots[$at];
                break;
            }
            if ($cursor === $at) {
                return $this->miss($method, $path);
            }
            $ends = ($ends << 10) | $cursor;
            // The next word depends on how much path is left.
            $at = $length - $cursor;
            $id = ($word >> 27) & 63;
            if ($at > $id) {
                $at = $id;
            }
            $at += $word >> 33;
            $word = (int) $this->slots[$at];
        }
        if ($word === 0 || $length > 1023) {
            return $this->miss($method, $path);
        }
        $at = ($word >> 33) + $column;
        $route = $this->accept[$at];
        if ($route === null) {
            return $this->miss($method, $path);
        }

        // Values are written into the stored result. Copy-on-write keeps a result
        // that the caller still holds as it was.
        $id = $route->gaps;
        $count = $id & 7;
        if ($count === 1) {
            $at = ($id >> 3) & 255;
            $route->result['params'][$route->name0] = \substr($path, $at, ($ends & 1023) - $at);
            return $route->result;
        }
        if ($count === 2) {
            $cursor = $ends >> 10;
            $at = $cursor + (($id >> 11) & 255);
            $route->result['params'][$route->name1] = \substr($path, $at, ($ends & 1023) - $at);
            $at = ($id >> 3) & 255;
            $route->result['params'][$route->name0] = \substr($path, $at, $cursor - $at);
            return $route->result;
        }
        if ($count === 3) {
            $cursor = ($ends >> 10) & 1023;
            $at = $cursor + (($id >> 19) & 255);
            $route->result['params'][$route->name2] = \substr($path, $at, ($ends & 1023) - $at);
            $ends >>= 20;
            $at = $ends + (($id >> 11) & 255);
            $route->result['params'][$route->name1] = \substr($path, $at, $cursor - $at);
            $at = ($id >> 3) & 255;
            $route->result['params'][$route->name0] = \substr($path, $at, $ends - $at);
            return $route->result;
        }
        return $this->fill($route, $path, $ends);
    }

    /** Four to six parameters. */
    private function fill(RadixRouterTieredMatch $route, string $path, int $ends): array
    {
        $gaps = $route->gaps;
        $shift = 10 * ($gaps & 7);
        $gaps >>= 3;
        $at = 0;
        foreach ($route->name0 as $name) {
            $at += $gaps & 255;
            $gaps >>= 8;
            $shift -= 10;
            $end = ($ends >> $shift) & 1023;
            $route->result['params'][$name] = \substr($path, $at, $end - $at);
            $at = $end;
        }
        return $route->result;
    }

    /** No answer from the tables. */
    private function miss(string $method, string $path): array
    {
        if ($this->warmup > 0 && --$this->warmup === 0) {
            $this->compile();
            return $this->tables($method, $path);
        }
        return parent::lookup($method, $path);
    }

    /**
     * The paths without a wildcard that a pattern stands for.
     *
     * @return list<array{list<string>, list<string>}> literals between the parameters, and the parameter names
     */
    private static function shapes(string $pattern): array
    {
        $shapes = $runs = $names = [];
        $text = '/';
        foreach (\explode('/', \substr(\rtrim($pattern, '/'), 1)) as $segment) {
            $isParameter = \str_starts_with($segment, ':');
            $modifier = $isParameter ? $segment[-1] : '';
            if ($modifier === '*' || $modifier === '+') {
                return $shapes;
            }
            if ($modifier === '?') {
                $shapes[] = [[...$runs, \substr($text, 0, -1)], $names];
            }
            if ($isParameter) {
                $runs[] = $text;
                $names[] = \trim($segment, ':?');
                $text = '/';
            } elseif ($segment !== '') {
                $text .= "{$segment}/";
            }
        }
        $shapes[] = [[...$runs, \substr($text, 0, -1)], $names];
        return $shapes;
    }

    private static function pick(array $bucket, string $method): ?int
    {
        return $bucket[$method] ?? ($method === 'HEAD' ? $bucket['GET'] ?? null : null) ?? $bucket['*'] ?? null;
    }

    // ---- Matched paths: integer tables ----
    //
    // A pattern is a list of literals, each running from the end of one parameter to
    // the start of the next: '/users/:id/posts' is ['/users/', '/posts'].
    //
    // Words in $slots:
    //   0     not known here, ask RadixRouter
    //   test  1 | offset << 2 | row << 10
    //         the next word is in slot row + class of the byte at cursor + offset
    //   run   3 | ends << 2 | length << 3 | alternative << 11 | cap << 27 | to << 33
    //         compare the literal. If it ends the path, it is $accept[to - 1] and the
    //         route is $accept[to + column]. Otherwise it is $slots[to - 1], and after
    //         the parameter the next word is in slot to + min(bytes left, cap).
    //
    // A literal sits right before what it leads to, so both come in one cache line.

    private array $memo = [];
    private int $edgeCount = 0;
    private int $width = 0;
    private int $budget = 0;

    private function compile(): void
    {
        $results = [];
        $patterns = [];
        $statics = [];
        $methods = \array_fill_keys($this->allowedMethods, true);
        foreach ($this->list() as ['method' => $method, 'pattern' => $pattern, 'handler' => $handler]) {
            $methods[$method] = true;
            foreach (self::shapes($pattern) as [$runs, $names]) {
                $result = ['code' => 200, 'handler' => $handler, 'params' => \array_fill_keys($names, ''), 'pattern' => $pattern];
                $id = \array_search($result, $results, true);
                if ($id === false) {
                    $id = \count($results);
                    $results[] = $result;
                }
                if (\count($runs) === 1) {
                    $statics[$runs[0] === '' ? '/' : $runs[0]][$method] = $id;
                } else {
                    $key = \implode("\0", $runs);
                    $patterns[$key] ??= [$runs, []];
                    $patterns[$key][1][$method] = $id;
                }
            }
        }
        $patterns = \array_values($patterns);

        unset($methods['*'], $methods['GET']);
        $this->methods = ['GET' => 1];
        foreach ($methods as $method => $_) {
            $this->methods[$method] = \count($this->methods) + 1;
        }

        // Filled in order, so that PHP keeps it as a packed list.
        $longest = \max([0, ...\array_map(fn($path) => \strlen((string) $path), \array_keys($statics))]);
        $this->staticLengths = \array_fill(0, $longest + 1, null);
        $this->statics = \array_fill(0, \count($this->methods) + 1, []);
        foreach ($statics as $path => $bucket) {
            $this->staticLengths[\strlen((string) $path)] = true;
            foreach ($this->methods as $method => $column) {
                $route = self::pick($bucket, (string) $method);
                if ($route !== null) {
                    $this->statics[$column][$path] = $results[$route];
                }
            }
        }

        $this->accept = [];
        $bytes = '';
        foreach ($patterns as $i => [$runs, $bucket]) {
            $bytes .= \implode('', $runs);
            $this->accept[] = $runs[\count($runs) - 1];
            $patterns[$i] = [$runs, \count($this->accept)];
            $this->accept[] = null;
            $gaps = \array_map(\strlen(...), \array_slice($runs, 0, -1));
            $fits = \count($gaps) <= 6 && \max($gaps) < 256;
            $matches = [];
            foreach ($this->methods as $method => $_) {
                $route = $fits ? self::pick($bucket, (string) $method) : null;
                $this->accept[] = $route === null ? null
                    : $matches[$route] ??= new RadixRouterTieredMatch($results[$route], $gaps);
            }
        }

        // Class 0: the path has ended, 1: a byte that is in no literal.
        $this->width = 2;
        $this->classes = [];
        for ($byte = 0; $byte < 256; $byte++) {
            $this->classes[\chr($byte)] = 1;
        }
        foreach (\count_chars($bytes, 1) as $byte => $_) {
            $this->classes[\chr($byte)] = $this->width++;
        }

        // Literals and parameters mixed at many depths multiply the tables. Past the
        // budget, RadixRouter takes over.
        $this->budget = 2000 + 50 * \count($patterns);
        $this->slots = [0];
        $this->alternatives = $this->memo = [];
        $this->start = $this->decide($this->edges($patterns, 0), 0, false);
        $this->memo = [];
    }

    /** Group patterns by their literal at a level. */
    private function edges(array $patterns, int $level): array
    {
        $edges = [];
        foreach ($patterns as $pattern) {
            [$runs, $accept] = $pattern;
            $ends = $level === \count($runs) - 1;
            // Like names, one string per literal.
            $text = $this->memo["={$runs[$level]}"] ??= $runs[$level];
            $edge = $edges[$text . ($ends ? '$' : '')] ??= new RadixRouterTieredEdge($this->edgeCount++, $text, $ends, $accept);
            $edge->patterns[] = $pattern;
        }
        return \array_values($edges);
    }

    /** The word for what does not fit the tables. */
    private function unknown(): int
    {
        return 0;
    }

    /** The word that tells these edges apart. */
    private function decide(array $edges, int $level, bool $tested): int
    {
        $count = \count($edges);
        $this->budget -= $count;
        if ($count === 0) {
            return 0;
        }
        if ($this->budget < 0) {
            return $this->unknown();
        }
        $key = $tested ? 'T' : 'F';
        foreach ($edges as $edge) {
            $key .= $edge->id . ',';
        }
        return $this->memo[$key] ??= $this->test($edges, $level, $tested) ?? $this->chain($edges, $level);
    }

    /** Test the byte that splits the edges best, or null if the literals have to be tried in turn. */
    private function test(array $edges, int $level, bool $tested): ?int
    {
        $count = \count($edges);
        $isChain = self::isChain($edges);
        if ($count === 1 || ($isChain && $tested)) {
            return null;
        }
        $longest = \max(\array_map(fn($edge) => $edge->length, $edges));
        $bestCost = \INF;
        $best = null;
        for ($offset = 0; $offset <= \min($longest, 255); $offset++) {
            [$open, $parts] = self::split($edges, $offset);
            if ($parts === [] || (\count($parts) === 1 && $open === [])) {
                continue;
            }
            $cost = self::cost($open);
            $largest = 0;
            foreach ($parts as $part) {
                $cost += self::cost($part, $open);
                $largest = \max($largest, \count($part) + \count($open));
            }
            if ($cost < $bestCost && ($isChain || $largest < $count)) {
                [$bestCost, $best] = [$cost, $offset];
            }
        }
        if ($best === null) {
            return $isChain ? null : $this->unknown();
        }

        [$open, $parts] = self::split($edges, $best);
        $row = \array_fill(0, $this->width, $this->decide($open, $level, true));
        foreach ($parts as $byte => $part) {
            $class = $byte === '' ? 0 : $this->classes[$byte];
            $row[$class] = $this->decide([...$part, ...$open], $level, true);
        }
        $at = \count($this->slots);
        \array_push($this->slots, ...$row);
        return 1 | ($best << 2) | ($at << 10);
    }

    /** Edges by their byte at an offset ('' if they end the path before it), and edges whose parameter has begun. */
    private static function split(array $edges, int $offset): array
    {
        $open = $parts = [];
        foreach ($edges as $edge) {
            if ($offset < $edge->length) {
                $parts[$edge->text[$offset]][] = $edge;
            } elseif ($edge->ends) {
                $parts[''][] = $edge;
            } else {
                $open[] = $edge;
            }
        }
        return [$open, $parts];
    }

    /** Expected number of further tests, weighted by the routes behind each edge. */
    private static function cost(array $edges, array $open = []): float
    {
        $weight = 0;
        foreach ($edges as $edge) {
            $weight += \count($edge->patterns);
        }
        return $weight * \log(\max(1, \count($edges) + \count($open)), 2);
    }

    /** Whether of any two edges, one begins with the other and a parameter. */
    private static function isChain(array $edges): bool
    {
        \usort($edges, fn($a, $b) => [$a->length, $a->ends] <=> [$b->length, $b->ends]);
        for ($i = 1; $i < \count($edges); $i++) {
            if ($edges[$i - 1]->ends || !\str_starts_with($edges[$i]->text, $edges[$i - 1]->text)) {
                return false;
            }
        }
        return true;
    }

    /** Compare the longest literal first, each one leading to the next if it differs. */
    private function chain(array $edges, int $level): int
    {
        \usort($edges, fn($a, $b) => [$a->length, $a->ends] <=> [$b->length, $b->ends]);
        $word = 0;
        foreach ($edges as $edge) {
            $key = "{$edge->id}>{$word}";
            $word = $this->memo[$key] ??= $this->run($edge, $level, $word);
        }
        return $word;
    }

    private function run(RadixRouterTieredEdge $edge, int $level, int $alternative): int
    {
        if (!$edge->ends) {
            $edge->row ??= $this->row($edge, $level + 1);
        }
        $id = \count($this->alternatives);
        if ($edge->length > 255 || $id > 0xFFFF) {
            return $this->unknown();
        }
        $this->alternatives[] = $alternative;
        [$cap, $to] = $edge->row ?? [0, $edge->accept];
        return 3 | ((int) $edge->ends << 2) | ($edge->length << 3) | ($id << 11) | ($cap << 27) | ($to << 33);
    }

    /** What can follow the parameter after an edge, by the number of bytes left. */
    private function row(RadixRouterTieredEdge $edge, int $level): array
    {
        $edges = $this->edges($edge->patterns, $level);
        $cap = \min(62, 1 + \max(\array_map(fn($edge) => $edge->length, $edges)));
        $row = [];
        for ($left = 0; $left <= $cap; $left++) {
            $row[] = $this->decide(\array_values(\array_filter($edges, fn($edge) => $edge->ends
                ? $edge->length === $left || ($left === $cap && $edge->length > $left)
                : $edge->length < $left || $left === $cap)), $level, false);
        }
        $at = \count($this->slots) + 1;
        \array_push($this->slots, $edge->text, ...$row);
        return [$cap, $at];
    }
}

final class RadixRouterTieredMatch
{
    public $result;
    public $gaps; // parameter count | length of the literal before each parameter << 3, 8 bits each
    public $name0 = '';
    public $name1 = '';
    public $name2 = '';

    /** @param list<int> $gaps */
    public function __construct(array $result, array $gaps)
    {
        $names = \array_keys($result['params']);
        $result['params'] = \array_fill_keys($names, '');
        $this->result = $result;
        $this->gaps = \count($names);
        foreach ($gaps as $i => $gap) {
            $this->gaps |= $gap << (3 + 8 * $i);
        }
        if (\count($names) > 3) {
            $this->name0 = $names;
        } else {
            foreach ($names as $i => $name) {
                $this->{"name{$i}"} = $name;
            }
        }
    }
}


/** Patterns that share their next literal, while the tables are compiled. */
final class RadixRouterTieredEdge
{
    public readonly int $length;
    public array $patterns = [];
    public ?array $row = null;

    public function __construct(
        public readonly int $id,
        public readonly string $text,
        public readonly bool $ends,
        public readonly int $accept,
    ) {
        $this->length = \strlen($text);
    }
}
