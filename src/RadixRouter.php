<?php

declare(strict_types=1);

namespace Wilaak\Http;

/**
 * RadixRouter (or RadXRouter) HTTP request router for PHP.
 *
 * @license MIT
 * @link https://github.com/wilaak/radix-router
 */
class RadixRouter
{
    /**
     * Dynamic routes
     *
     * WARNING: Structure might change in a future release.
     * Do not rely on the internal format of this property without locking your version first.
     *
     * @var array<int, mixed>
     */
    public $tree = self::TREE;

    /**
     * Static routes
     *
     * WARNING: Structure might change in a future release.
     * Do not rely on the internal format of this property without locking your version first.
     *
     * @var array<string, int>
     */
    public $static = [];

    /**
     * List of allowed HTTP methods during registration.
     *
     * NOTE: Methods added must be uppercase.
     */
    public array $allowedMethods = ['GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'HEAD', 'QUERY'];

    private const TREE_SLOTS           = 0;
    private const TREE_TABLE           = 1;
    private const TREE_FREE_FROM       = 2;
    private const TREE_STATIC_LENGTHS  = 3;
    private const TREE_PARAMETER_NAMES = 4;

    private const TREE = [
        self::TREE_SLOTS => [
            2 << self::NODE_SHIFT,
            3 << self::NODE_SHIFT,
            1 << self::TEXT_SHIFT,
            1 << self::TEXT_SHIFT,
        ],
        self::TREE_TABLE           => [0, '/'],
        self::TREE_FREE_FROM       => 4,
        self::TREE_STATIC_LENGTHS  => [],
        self::TREE_PARAMETER_NAMES => [],
    ];

    private const ROOT_PLAIN    = 0;
    private const ROOT_WILDCARD = 1;

    private const LENGTH_KEY    = 256;
    private const KEY_MASK      = (self::LENGTH_KEY << 1) - 1;
    private const FLAG_FORK     = self::KEY_MASK + 1;
    private const FLAG_ROUTE    = self::FLAG_FORK << 1;
    private const FLAG_WILDCARD = self::FLAG_FORK << 2;
    private const FLAG_EDGES    = self::FLAG_FORK << 3;
    private const NODE_SHIFT    = 13;
    private const TEXT_SHIFT    = 36;
    private const SKIP_SHIFT    = self::TEXT_SHIFT;
    private const NODE_MASK     = (1 << (self::TEXT_SHIFT - self::NODE_SHIFT)) - 1;
    private const NODE_BITS     = self::NODE_MASK << self::NODE_SHIFT;
    private const BELOW_TEXT    = (1 << self::TEXT_SHIFT) - 1;

    private const TEXT_LINK_WILDCARD = 1;
    private const TEXT_LINK_ROUTE    = 2;
    private const ROUTE_LINK_NEXT    = 1;
    private const ROUTE_RESULT       = 2;
    private const ROUTE_PARAMETERS   = 3;

    private const END_BITS           = 12;
    private const END_MASK           = (1 << self::END_BITS) - 1;
    private const END_BITS_OF_THREE  = 3 * self::END_BITS;

    private const FORK_NODE_SHIFT    = 1;
    private const CURSOR_SHIFT       = self::FORK_NODE_SHIFT + self::TEXT_SHIFT - self::NODE_SHIFT;
    private const FORK_WILDCARD_ONLY = 1;

    private const SEARCH_WINDOW      = 1024;

    /**
     * @throws \RuntimeException If PHP integers are not 64-bit.
     */
    public function __construct()
    {
        if (\PHP_INT_SIZE !== 8) {
            throw new \RuntimeException('RadixRouter requires a 64-bit build of PHP.');
        }

        $this->tree[self::TREE_SLOTS] = \array_pad($this->tree[self::TREE_SLOTS], self::TREE[self::TREE_FREE_FROM] + self::KEY_MASK, 0);
    }

    /**
     * Add a route for one or more HTTP methods and a given pattern.
     *
     * @param string|list<string> $methods HTTP methods (e.g., ['GET', 'POST']).
     * @param string $pattern Route pattern (e.g., '/users/:id', '/files/:path*', '/archive/:year?/:month?').
     * @param mixed $handler Handler to associate with the route.
     *
     * @throws \InvalidArgumentException On invalid method, pattern, or route conflict.
     * @throws \OverflowException If the trie has no room left for the route.
     */
    public function add(string|array $methods, string $pattern, mixed $handler): self
    {
        if (!\str_starts_with($pattern, '/')) {
            $pattern = "/{$pattern}";
        }
        if ($methods === []) {
            throw new \InvalidArgumentException(
                "Invalid HTTP Method: Got empty array for pattern '{$pattern}'"
            );
        }

        $validMethods = [];
        $shapes = [];
        $shapeEnds = [];

        foreach ((array) $methods as $method) {
            $method = \strtoupper($method);
            $isAllowedMethod = $method === '*' || \in_array($method, $this->allowedMethods, true);
            if (!$isAllowedMethod) {
                throw new \InvalidArgumentException(
                    "Invalid HTTP Method: [{$method}] '{$pattern}': Allowed methods: " . \implode(', ', $this->allowedMethods)
                );
            }

            $isFirstMethod = $shapes === [];
            if ($isFirstMethod) {
                $shapes = $this->addExpandPatternToShapes($method, $pattern);
                foreach ($shapes as [$shape, $parameters]) {
                    $isStatic = $parameters === [];
                    $shapeEnds[] = $isStatic ? [] : $this->addReachShape($shape, false);
                }
            }

            $isGivenTwice = \in_array($method, $validMethods, true);
            $conflictingPattern = $isGivenTwice ? $pattern : null;

            foreach ($shapes as $i => [$shape, $parameters]) {
                $isInTrie = $shapeEnds[$i] !== [];
                $firstRoute = $isInTrie
                    ? $this->tree[self::TREE_TABLE][$shapeEnds[$i][0]]
                    : $this->static[$shape] ?? 0;

                $conflictingRoute = $this->collectRoutesByMethod($firstRoute)[$method] ?? 0;
                if ($conflictingRoute !== 0) {
                    $resultIndex = $this->tree[self::TREE_TABLE][$conflictingRoute + self::ROUTE_RESULT];
                    $conflictingPattern ??= $this->tree[$resultIndex]['pattern'];
                }
            }

            if ($conflictingPattern !== null) {
                $conflictDetail = $conflictingPattern === $pattern ? '' : " (conflicts with '{$conflictingPattern}')";
                throw new \InvalidArgumentException(
                    "Route Conflict: [{$method}] '{$pattern}': Path is already registered{$conflictDetail}"
                );
            }

            $validMethods[] = $method;
        }

        foreach ($shapes as $i => [$shape, $parameters]) {
            $isStatic = $parameters === [];
            if ($isStatic) {
                $this->addStaticRoutes($shape, $validMethods, $handler, $pattern);
                continue;
            }

            $isInTrie = $shapeEnds[$i] !== [];
            [$firstRouteLink, $literalLengths] = $isInTrie ? $shapeEnds[$i] : $this->addReachShape($shape, true);
            $this->addAppendRoutes($firstRouteLink, $literalLengths, \array_keys($parameters), $validMethods, $handler, $pattern);
        }

        return $this;
    }

    private function addStaticRoutes(string $path, array $methods, mixed $handler, string $pattern): void
    {
        $pathLength = \strlen($path);
        $this->tree[self::TREE_STATIC_LENGTHS] = \array_pad($this->tree[self::TREE_STATIC_LENGTHS], $pathLength + 1, null);
        $this->tree[self::TREE_STATIC_LENGTHS][$pathLength] = true;

        $hasRoutes = isset($this->static[$path]);
        $nextRouteLink = $hasRoutes ? $this->static[$path] + self::ROUTE_LINK_NEXT : 0;
        if (!$hasRoutes) {
            $this->static[$path] = \count($this->tree[self::TREE_TABLE]);
        }

        $this->addAppendRoutes($nextRouteLink, [], [], $methods, $handler, $pattern);
    }

    private function addExpandPatternToShapes(string $method, string $pattern): array
    {
        if (\str_contains($pattern, '//')) {
            throw new \InvalidArgumentException(
                "Invalid Pattern: [{$method}] '{$pattern}': Empty segments are not allowed (e.g., '//')"
            );
        }

        $segments = \explode('/', \substr(\rtrim($pattern, '/'), 1));
        $shapes = [];
        $shape = '';
        $parameters = [];

        foreach ($segments as $i => $segment) {
            $isParameter = \str_starts_with($segment, ':');
            $isOptional = $isParameter && \str_ends_with($segment, '?');
            $isWildcard = $isParameter && (
                \str_ends_with($segment, '*') || \str_ends_with($segment, '+')
            );
            $matchesZeroSegments = $isParameter && \str_ends_with($segment, '*');

            $followsOptional = $shapes !== [];
            if ($followsOptional && !$isOptional) {
                throw new \InvalidArgumentException(
                    "Invalid Pattern: [{$method}] '{$pattern}': Optional parameters are only allowed in the last trailing segments"
                );
            }

            if ($isOptional) {
                $shapes[] = [$shape ?: '/', $parameters];
            }
            if (!$isParameter) {
                $shape .= "/{$segment}";
                continue;
            }

            $hasModifier = $isOptional || $isWildcard;
            $parameterName = $hasModifier ? \substr($segment, 1, -1) : \substr($segment, 1);
            if (!\preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $parameterName)) {
                throw new \InvalidArgumentException(
                    "Invalid Pattern: [{$method}] '{$pattern}': "
                        . "Parameter name '{$parameterName}' must start with a letter or underscore and contain only letters, digits, or underscores"
                );
            }
            if (isset($parameters[$parameterName])) {
                throw new \InvalidArgumentException(
                    "Invalid Pattern: [{$method}] '{$pattern}': Parameter name '{$parameterName}' cannot be used more than once"
                );
            }
            $isLastSegment = $i === \count($segments) - 1;
            if ($isWildcard && !$isLastSegment) {
                throw new \InvalidArgumentException(
                    "Invalid Pattern: [{$method}] '{$pattern}': Wildcard parameters are only allowed as the last segment"
                );
            }
            $parameters[$parameterName] = '';
            if ($matchesZeroSegments) {
                $shapes[] = ["{$shape}/:*", $parameters];
            }
            $shape .= $isWildcard ? '/:+' : '/:';
        }
        $shapes[] = [$shape, $parameters];
        return $shapes;
    }

    /**
     * List all registered routes, optionally filtered by a request path.
     *
     * @param string|null $path If provided, lists only routes matching this path.
     * @return list<array{method: string, pattern: string, handler: mixed}>
     */
    public function list(?string $path = null): array
    {
        if ($path !== null) {
            $routesByMethod = $this->lookup('*', $path)['_routes'] ?? [];
            return $this->listDescribeRoutes($routesByMethod);
        }

        $firstRoutes = \array_values($this->static);
        foreach ($this->tree[self::TREE_SLOTS] as $slot) {
            $isRecordWhereRoutesEnd = ($slot & (self::FLAG_ROUTE | self::FLAG_WILDCARD)) !== 0;
            if ($isRecordWhereRoutesEnd) {
                $text = $slot >> self::TEXT_SHIFT;
                $firstRoutes[] = $this->tree[self::TREE_TABLE][$text + self::TEXT_LINK_WILDCARD];
                $firstRoutes[] = $this->tree[self::TREE_TABLE][$text + self::TEXT_LINK_ROUTE];
            }
        }

        $routes = [];
        foreach ($firstRoutes as $firstRoute) {
            $routesByMethod = $this->collectRoutesByMethod($firstRoute);
            \array_push($routes, ...$this->listDescribeRoutes($routesByMethod));
        }

        $uniqueRoutes = \array_values(\array_unique($routes, \SORT_REGULAR));
        \usort($uniqueRoutes, fn(array $a, array $b): int => [$a['pattern'], $a['method']] <=> [$b['pattern'], $b['method']]);
        return $uniqueRoutes;
    }

    private function listDescribeRoutes(array $routesByMethod): array
    {
        $routes = [];
        foreach ($routesByMethod as $method => $route) {
            $resultIndex = $this->tree[self::TREE_TABLE][$route + self::ROUTE_RESULT];
            $result = $this->tree[$resultIndex];
            $routes[] = ['method' => $method, 'pattern' => $result['pattern'], 'handler' => $result['handler']];
        }
        return $routes;
    }

    /**
     * List allowed HTTP methods for a given request path.
     *
     * @param string $path Request path (e.g., '/users/123').
     * @return list<string> List of allowed HTTP methods for the path.
     */
    public function methods(string $path): array
    {
        $methods = $this->lookup('*', $path)['allowed_methods'] ?? [];
        if (\in_array('*', $methods, true)) {
            return $this->allowedMethods;
        }
        return $methods;
    }

    /**
     * Lookup a route for a given HTTP method and request path.
     *
     * @param string $method HTTP method (e.g., 'GET', 'POST').
     * @param string $path Request path (e.g., '/users/123').
     * @return array{
     *   code: int,
     *   handler?: mixed,
     *   params?: array<string, string>,
     *   pattern?: string,
     *   allowed_methods?: list<string>
     * }
     */
    public function lookup(string $method, string $path): array
    {
        // This indirection is here because the tracing JIT fucks up without it for now
        return $this->lookupMatchPath($method, $path);
    }

    private function lookupMatchPath(string $method, string $path): array
    {
        $routesOfOtherMethods = [];
        $pathLength = \strlen($path);
        $table = $this->tree[self::TREE_TABLE];
        $parameterEndsFit = $pathLength <= self::END_MASK;
        $parameterEnds = 0;

        if (isset($this->tree[self::TREE_STATIC_LENGTHS][$pathLength]) && isset($this->static[$path])) {
            $route = (int) $this->static[$path];
            do {
                if ($table[$route] === $method) {
                    goto FOUND;
                }
                $route = (int) $table[$route + self::ROUTE_LINK_NEXT];
            } while ($route !== 0);

            $routesOfOtherMethods = $this->collectRoutesByMethod((int) $this->static[$path]);
            $route = self::lookupFallbackRouteForMethod($routesOfOtherMethods, $method);
            if ($route !== 0) {
                goto FOUND;
            }
        }

        $slots = $this->tree[self::TREE_SLOTS];
        $rootIndex = self::ROOT_PLAIN;
        $lengthEdgeOrigin = 0;
        $fork = 0;
        $earlierForks = [];

        START:
        $rootSlot = (int) $slots[$rootIndex];
        $node = ($rootSlot >> self::NODE_SHIFT) & self::NODE_MASK;
        $incomingFlags = $rootSlot & (self::FLAG_FORK | self::FLAG_EDGES);
        $cursor = 1;
        $parameterEnds = 0;

        while (true) {
            while (($incomingFlags & self::FLAG_EDGES) !== 0 && $cursor < $pathLength) {
                $key = \ord($path[$cursor]) + 1;
                $edge = (int) $slots[$node + $key];

                if (($edge & self::KEY_MASK) !== $key) {
                    break;
                }

                if (($incomingFlags & self::FLAG_FORK) !== 0) {
                    if ($fork !== 0) {
                        $earlierForks[] = $fork;
                    }
                    $fork = ($cursor << self::CURSOR_SHIFT) | ($node << self::FORK_NODE_SHIFT);
                }

                $incomingFlags = $edge & (self::FLAG_FORK | self::FLAG_EDGES);
                $node = ($edge >> self::NODE_SHIFT) & self::NODE_MASK;
                $cursor += $edge >> self::SKIP_SHIFT;
            }

            $firstRouteLink = 0;
            $record = (int) $slots[$node];

            if ($cursor < $pathLength && ($record & (self::NODE_BITS | self::FLAG_WILDCARD)) !== 0) {
                $text = $record >> self::TEXT_SHIFT;
                $literalLength = \strlen($table[$text]);
                $literalStart = $cursor - $literalLength;

                if ($literalStart === 0) {
                    $literalMatches = \str_starts_with($path, $table[$text]);
                } elseif ($literalLength === 1) {
                    $literalMatches = true;
                } else {
                    $literalMatches = \strpos($path, $table[$text], $literalStart) === $literalStart;
                }

                $hasParameter = ($record & self::NODE_BITS) !== 0;
                $hasWildcard = ($record & self::FLAG_WILDCARD) !== 0;

                if ($literalMatches && $hasParameter && $incomingFlags !== self::FORK_WILDCARD_ONLY) {
                    if ($hasWildcard) {
                        if ($fork !== 0) {
                            $earlierForks[] = $fork;
                        }
                        $fork = ($cursor << self::CURSOR_SHIFT) | ($node << self::FORK_NODE_SHIFT) | self::FORK_WILDCARD_ONLY;
                    }

                    $node = ($record >> self::NODE_SHIFT) & self::NODE_MASK;
                    $segmentEnd = \strpos($path, '/', $cursor);
                    $isLastSegment = $segmentEnd === false;

                    if ($isLastSegment) {
                        $recordAfterParameter = (int) $slots[$node];
                        $routesEndAfterParameter = ($recordAfterParameter & self::FLAG_ROUTE) !== 0;
                        if ($routesEndAfterParameter) {
                            $firstRouteLink = ($recordAfterParameter >> self::TEXT_SHIFT) + self::TEXT_LINK_ROUTE;
                            $parameterEnds = ($parameterEnds << self::END_BITS) | $pathLength;
                        }
                    } elseif ($segmentEnd !== $cursor && $segmentEnd + 1 !== $pathLength) {
                        $cursor = $segmentEnd + 1;
                        $incomingFlags = $record & (self::FLAG_FORK | self::FLAG_EDGES);

                        $fourEndsArePacked = ($parameterEnds >> self::END_BITS_OF_THREE) !== 0;
                        if ($fourEndsArePacked) {
                            $parameterEndsFit = false;
                        }
                        $parameterEnds = ($parameterEnds << self::END_BITS) | $segmentEnd;

                        $lengthKey = self::LENGTH_KEY + $pathLength - $cursor;
                        if ($lengthKey > self::KEY_MASK) {
                            $lengthKey = self::KEY_MASK;
                        }
                        $lengthEdge = (int) $slots[$node + $lengthKey];

                        $hasLiteralsOfThisLength = ($lengthEdge & self::KEY_MASK) === $lengthKey;
                        if ($hasLiteralsOfThisLength) {
                            $lengthEdgeOrigin = ($cursor << self::CURSOR_SHIFT) | $node;
                            $incomingFlags = $lengthEdge & self::FLAG_EDGES;
                            $node = ($lengthEdge >> self::NODE_SHIFT) & self::NODE_MASK;
                            $cursor += $lengthEdge >> self::SKIP_SHIFT;
                        }
                        continue;
                    }
                } elseif ($literalMatches && $hasWildcard) {
                    $firstRouteLink = $text + self::TEXT_LINK_WILDCARD;
                    $parameterEnds = ($parameterEnds << self::END_BITS) | $pathLength;
                }
            } elseif ($cursor === $pathLength && ($record & self::FLAG_ROUTE) !== 0) {
                $text = $record >> self::TEXT_SHIFT;
                if (\str_ends_with($path, $table[$text])) {
                    $firstRouteLink = $text + self::TEXT_LINK_ROUTE;
                }
            }

            if ($firstRouteLink !== 0) {
                $route = (int) $table[$firstRouteLink];
                do {
                    if ($table[$route] === $method) {
                        break 2;
                    }
                    $route = (int) $table[$route + self::ROUTE_LINK_NEXT];
                } while ($route !== 0);

                $routesHere = $this->collectRoutesByMethod((int) $table[$firstRouteLink]);
                $route = self::lookupFallbackRouteForMethod($routesHere, $method);
                if ($route !== 0) {
                    break;
                }

                $routesOfOtherMethods = self::lookupMergeRoutesOfOtherMethods($routesOfOtherMethods, $routesHere);
            }

            if ($lengthEdgeOrigin !== 0) {
                $node = $lengthEdgeOrigin & self::NODE_MASK;
                $cursor = $lengthEdgeOrigin >> self::CURSOR_SHIFT;
                $incomingFlags = self::FLAG_FORK | self::FLAG_EDGES;
                $lengthEdgeOrigin = 0;
                continue;
            }

            if ($fork !== 0) {
                $node = ($fork >> self::FORK_NODE_SHIFT) & self::NODE_MASK;
                $cursor = $fork >> self::CURSOR_SHIFT;
                $incomingFlags = $fork & self::FORK_WILDCARD_ONLY;
                $fork = (int) \array_pop($earlierForks);

                while ($parameterEnds > 0 && ($parameterEnds & self::END_MASK) >= $cursor) {
                    $parameterEnds >>= self::END_BITS;
                }
                continue;
            }

            if ($rootIndex === self::ROOT_WILDCARD) {
                return self::lookupNotFoundOrMethodNotAllowed($routesOfOtherMethods);
            }

            if ($pathLength === 0 || $path[0] !== '/' || ($path[-1] === '/' && $pathLength > 1)) {
                $withLeadingSlash = \str_starts_with($path, '/') ? $path : "/{$path}";
                $normalPath = \rtrim($withLeadingSlash, '/');
                return $this->lookupMatchPath($method, $normalPath === '' ? '/' : $normalPath);
            }

            $rootIndex = self::ROOT_WILDCARD;
            goto START;
        }

        FOUND:
        $resultIndex = (int) $table[$route + self::ROUTE_RESULT];

        if (!$parameterEndsFit) {
            $this->lookupFillParametersFromPattern($resultIndex, $path);
            return $this->tree[$resultIndex];
        }

        for ($entry = $route + self::ROUTE_PARAMETERS; $table[$entry] !== 0; $entry += 2) {
            $valueEnd = $parameterEnds & self::END_MASK;
            $parameterEnds >>= self::END_BITS;
            $valueStart = ($parameterEnds & self::END_MASK) + (int) $table[$entry];
            $this->tree[$resultIndex]['params'][$table[$entry + 1]] = \substr($path, $valueStart, $valueEnd - $valueStart);
        }
        return $this->tree[$resultIndex];
    }

    private function lookupFillParametersFromPattern(int $resultIndex, string $path): void
    {
        $segments = \explode('/', \rtrim($this->tree[$resultIndex]['pattern'], '/'));
        $values = \explode('/', $path, \count($segments));
        $parameterIndexes = \array_keys(\preg_grep('/^:/', $segments));
        $names = \array_keys($this->tree[$resultIndex]['params']);

        foreach ($names as $i => $name) {
            $this->tree[$resultIndex]['params'][$name] = $values[$parameterIndexes[$i]] ?? '';
        }
    }

    private static function lookupFallbackRouteForMethod(array $routesByMethod, string $method): int
    {
        if ($method === '*') {
            return 0;
        }

        $canUseGet = $method === 'HEAD' && isset($routesByMethod['GET']);
        return $routesByMethod[$canUseGet ? 'GET' : '*'] ?? 0;
    }

    private function collectRoutesByMethod(int $route): array
    {
        $table = $this->tree[self::TREE_TABLE];
        $routesByMethod = [];

        while ($route !== 0) {
            $method = $table[$route] === '' ? '*' : $table[$route];
            $routesByMethod[$method] = $route;
            $route = $table[$route + self::ROUTE_LINK_NEXT];
        }
        return $routesByMethod;
    }

    private static function lookupMergeRoutesOfOtherMethods(array $matched, array $routesByMethod): array
    {
        $anyMethodIsTaken = isset($matched['*']);
        if ($anyMethodIsTaken) {
            return $matched;
        }

        $headIsTakenByGet = isset($matched['GET']);
        if ($headIsTakenByGet) {
            unset($routesByMethod['HEAD']);
        }
        return $matched + $routesByMethod;
    }

    private static function lookupNotFoundOrMethodNotAllowed(array $routesOfOtherMethods): array
    {
        if ($routesOfOtherMethods === []) {
            return ['code' => 404];
        }

        $methods = \array_keys($routesOfOtherMethods);
        $getAnswersHead = isset($routesOfOtherMethods['GET']) && !isset($routesOfOtherMethods['HEAD']);
        if ($getAnswersHead) {
            $methods[] = 'HEAD';
        }
        return ['code' => 405, 'allowed_methods' => $methods, '_routes' => $routesOfOtherMethods];
    }

    private function addReachShape(string $shape, bool $canAdd): array
    {
        $endsWithWildcard = \str_ends_with($shape, '/:+');
        $endsWithEmptyWildcard = \str_ends_with($shape, '/:*');
        $isWildcardShape = $endsWithWildcard || $endsWithEmptyWildcard;

        $literals = \explode('/:', $isWildcardShape ? \substr($shape, 0, -3) : $shape);
        $lastIndex = \count($literals) - 1;
        $literalLengths = [];
        $incomingSlot = $isWildcardShape ? self::ROOT_WILDCARD : self::ROOT_PLAIN;
        $literal = '';
        $record = 0;
        $node = 0;

        foreach ($literals as $i => $literal) {
            $isLastLiteral = $i === $lastIndex;
            $isBeforeParameter = !$isLastLiteral || $endsWithWildcard;
            if ($isBeforeParameter) {
                $literal .= '/';
                $literalLengths[] = \strlen($literal);
            }
            $literalLength = \strlen($literal);
            $isFoundByLength = $i !== 0 && !$isBeforeParameter;

            for ($offset = 1; $offset < $literalLength;) {
                $key = $isFoundByLength
                    ? \min(self::LENGTH_KEY - 1 + $literalLength, self::KEY_MASK)
                    : \ord($literal[$offset]) + 1;
                $node = ($this->tree[self::TREE_SLOTS][$incomingSlot] >> self::NODE_SHIFT) & self::NODE_MASK;
                $edge = $this->tree[self::TREE_SLOTS][$node + $key];

                $hasEdge = ($edge & self::KEY_MASK) === $key;
                $slotIsTaken = !$hasEdge && $edge !== 0;

                if (!$hasEdge && !$canAdd) {
                    return [];
                }
                if ($slotIsTaken) {
                    $this->addMoveNode($incomingSlot, $node, $key);
                    continue;
                }
                if (!$hasEdge) {
                    $remainingLength = $literalLength - $offset;
                    $this->tree[self::TREE_SLOTS][$node + $key] = $key | ($remainingLength << self::SKIP_SHIFT);
                    if (!$isFoundByLength) {
                        $this->tree[self::TREE_SLOTS][$incomingSlot] |= self::FLAG_EDGES;
                    }
                    $incomingSlot = $node + $key;
                    $nodeWithoutText = [0];
                    $this->addPlaceNode($incomingSlot, $nodeWithoutText, 0);
                    break;
                }

                $incomingSlot = $node + $key;
                $skip = $edge >> self::SKIP_SHIFT;
                $child = ($edge >> self::NODE_SHIFT) & self::NODE_MASK;
                $text = $this->tree[self::TREE_SLOTS][$child] >> self::TEXT_SHIFT;
                $textOfEdge = $this->tree[self::TREE_TABLE][$text];

                $difference = \substr($literal, $offset, $skip) ^ \substr($textOfEdge, $offset, $skip);
                $commonLength = \strspn($difference, "\0");
                $offset += $commonLength;

                $differsWithinEdge = $commonLength < $skip;
                if ($differsWithinEdge) {
                    if (!$canAdd) {
                        return [];
                    }
                    $keyOfRest = \ord($textOfEdge[$offset]) + 1;
                    $childAndFlags = $edge & (self::NODE_BITS | self::FLAG_FORK | self::FLAG_EDGES);
                    $restOfEdge = $keyOfRest | $childAndFlags | (($skip - $commonLength) << self::SKIP_SHIFT);
                    $this->tree[self::TREE_SLOTS][$incomingSlot] = $key | ($commonLength << self::SKIP_SHIFT) | self::FLAG_EDGES;
                    $this->addPlaceNode($incomingSlot, [0 => $text << self::TEXT_SHIFT, $keyOfRest => $restOfEdge], 0);
                }
                $isFoundByLength = false;
            }

            $node = ($this->tree[self::TREE_SLOTS][$incomingSlot] >> self::NODE_SHIFT) & self::NODE_MASK;
            $record = $this->tree[self::TREE_SLOTS][$node];
            if ($isLastLiteral) {
                break;
            }

            $parameterBeginsHere = ($record & self::NODE_BITS) !== 0;
            if (!$parameterBeginsHere) {
                if (!$canAdd) {
                    return [];
                }

                $textEndsHere = $this->tree[self::TREE_TABLE][$record >> self::TEXT_SHIFT] === $literal;
                if (!$textEndsHere) {
                    $newText = \count($this->tree[self::TREE_TABLE]);
                    $this->tree[self::TREE_SLOTS][$node] = ($record & self::BELOW_TEXT) | ($newText << self::TEXT_SHIFT);
                    $this->tree[self::TREE_TABLE][] = $literal;
                }

                $this->tree[self::TREE_SLOTS][$incomingSlot] |= self::FLAG_FORK;
                $nodeAfterParameter = [1 << self::TEXT_SHIFT];
                $this->addPlaceNode($node, $nodeAfterParameter, 0);
            }
            $incomingSlot = $node;
        }

        $endFlag = $endsWithWildcard ? self::FLAG_WILDCARD : self::FLAG_ROUTE;
        $linkOffset = $endsWithWildcard ? self::TEXT_LINK_WILDCARD : self::TEXT_LINK_ROUTE;

        $suchRoutesEndHere = ($record & $endFlag) !== 0;
        if (!$suchRoutesEndHere) {
            if (!$canAdd) {
                return [];
            }

            $anyRoutesEndHere = ($record & (self::FLAG_ROUTE | self::FLAG_WILDCARD)) !== 0;
            if (!$anyRoutesEndHere) {
                $newText = \count($this->tree[self::TREE_TABLE]);
                $record = ($record & self::BELOW_TEXT) | ($newText << self::TEXT_SHIFT);
                \array_push($this->tree[self::TREE_TABLE], $literal === '' ? '/' : $literal, 0, 0);
            }

            $this->tree[self::TREE_SLOTS][$node] = $record | $endFlag;
            if ($endsWithWildcard) {
                $this->tree[self::TREE_SLOTS][$incomingSlot] |= self::FLAG_FORK;
            }
        }

        $firstRouteLink = ($record >> self::TEXT_SHIFT) + $linkOffset;
        return [$firstRouteLink, $literalLengths];
    }

    private function addAppendRoutes(int $link, array $literalLengths, array $names, array $methods, mixed $handler, string $pattern): void
    {
        $parameterEntries = [0];
        $emptyParameters = [];
        foreach ($names as $i => $name) {
            $this->tree[self::TREE_PARAMETER_NAMES][$name] ??= $name;
            $sharedName = $this->tree[self::TREE_PARAMETER_NAMES][$name];
            $emptyParameters[$sharedName] = '';

            $isInPath = isset($literalLengths[$i]);
            if ($isInPath) {
                \array_unshift($parameterEntries, $literalLengths[$i], $sharedName);
            }
        }
        $result = ['code' => 200, 'handler' => $handler, 'params' => $emptyParameters, 'pattern' => $pattern];

        $pointsToRoute = $link !== 0 && $this->tree[self::TREE_TABLE][$link] !== 0;
        while ($pointsToRoute) {
            $link = $this->tree[self::TREE_TABLE][$link] + self::ROUTE_LINK_NEXT;
            $pointsToRoute = $this->tree[self::TREE_TABLE][$link] !== 0;
        }

        foreach ($methods as $method) {
            $route = \count($this->tree[self::TREE_TABLE]);
            $resultIndex = \count($this->tree);

            if ($link !== 0) {
                $this->tree[self::TREE_TABLE][$link] = $route;
            }
            $link = $route + self::ROUTE_LINK_NEXT;

            \array_push($this->tree[self::TREE_TABLE], $method === '*' ? '' : $method, 0, $resultIndex, ...$parameterEntries);
            $this->tree[] = $result;
        }
    }

    private function addMoveNode(int $incomingSlot, int $node, int $reservedKey): void
    {
        $nodeSlots = [];
        $slotsInReach = \array_slice($this->tree[self::TREE_SLOTS], $node, self::KEY_MASK + 1);
        foreach ($slotsInReach as $key => $slot) {
            $isOfThisNode = ($slot & self::KEY_MASK) === $key;
            if ($isOfThisNode) {
                $nodeSlots[$key] = $slot;
            }
        }

        $this->addPlaceNode($incomingSlot, $nodeSlots, $reservedKey);

        foreach ($nodeSlots as $key => $_) {
            $this->tree[self::TREE_SLOTS][$node + $key] = 0;
        }
        $this->tree[self::TREE_FREE_FROM] = \min($this->tree[self::TREE_FREE_FROM], $node);
    }

    private function addPlaceNode(int $incomingSlot, array $nodeSlots, int $reservedKey): void
    {
        $slots = $this->tree[self::TREE_SLOTS];
        $neededKeys = \array_keys($nodeSlots + [$reservedKey => 0]);

        $node = $this->tree[self::TREE_FREE_FROM];
        while (($slots[$node] ?? 0) !== 0) {
            $node++;
        }
        $this->tree[self::TREE_FREE_FROM] = $node;

        $hasEdges = \count($neededKeys) > 1;
        if ($hasEdges) {
            $node = \max($node, \count($slots) - self::SEARCH_WINDOW);
        }

        for (;; $node++) {
            foreach ($neededKeys as $key) {
                $isTaken = ($slots[$node + $key] ?? 0) !== 0;
                if ($isTaken) {
                    continue 2;
                }
            }
            break;
        }
        unset($slots);

        $nodeFitsInSlot = $node <= self::NODE_MASK;
        if (!$nodeFitsInSlot) {
            throw new \OverflowException('RadixRouter cannot hold more routes: the trie is full.');
        }

        while (!isset($this->tree[self::TREE_SLOTS][$node + self::KEY_MASK])) {
            $this->tree[self::TREE_SLOTS][] = 0;
        }
        foreach ($nodeSlots as $key => $slot) {
            $this->tree[self::TREE_SLOTS][$node + $key] = $slot;
        }

        $slotWithoutNode = $this->tree[self::TREE_SLOTS][$incomingSlot] & ~self::NODE_BITS;
        $this->tree[self::TREE_SLOTS][$incomingSlot] = $slotWithoutNode | ($node << self::NODE_SHIFT);
    }
}
