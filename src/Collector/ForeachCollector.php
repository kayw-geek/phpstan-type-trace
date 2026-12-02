<?php

declare(strict_types=1);

namespace Kayw\PhpstanTypeTrace\Collector;

use PhpParser\Node;
use PhpParser\Node\Stmt\Foreach_;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Type\VerbosityLevel;

/**
 * Binds `foreach ($expr as $k => $v)`: $k and $v get the iterable's key and
 * value types. The scope is the one before the loop, so the types are what
 * PHPStan reads off $expr, not what the loop body later narrows them to.
 *
 * `via` attributes the iterated expression (e.g. a larastan-typed relation
 * or query call) the same way AssignCollector does for an assigned call.
 *
 * @implements Collector<Foreach_, list<array{
 *     line: int,
 *     pos: int,
 *     functionKey: string,
 *     path: string,
 *     type: string,
 *     origin: string,
 *     via?: list<string>,
 * }>>
 */
final class ForeachCollector implements Collector
{
    public function __construct(
        private readonly ExtensionAttribution $extensionAttribution,
    ) {}

    public function getNodeType(): string
    {
        return Foreach_::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        $iterable = $scope->getType($node->expr);
        $via = $this->extensionAttribution->ofExpr($node->expr, $scope);

        $events = [];
        foreach ([[$node->keyVar, $iterable->getIterableKeyType()], [$node->valueVar, $iterable->getIterableValueType()]] as [$var, $type]) {
            $path = $var === null ? null : ExprPath::of($var);
            if ($path === null) {
                continue;
            }
            $event = [
                'line' => $var->getStartLine(),
                'pos' => $var->getStartFilePos(),
                'functionKey' => ScopeKey::of($scope),
                'path' => $path,
                'type' => $type->describe(VerbosityLevel::precise()),
                'origin' => 'foreach',
            ];
            if ($via !== []) {
                $event['via'] = $via;
            }
            $events[] = $event;
        }

        return $events === [] ? null : $events;
    }
}
