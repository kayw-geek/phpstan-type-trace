<?php

declare(strict_types=1);

namespace Kayw\PhpstanTypeTrace\Collector;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Type\VerbosityLevel;

/**
 * Capture the result of an argument-less call that is dereferenced, e.g. the
 * `$request->user()` in `$request->user()->id`. "Cannot access property $id on
 * User|null" is about that call's result, which no other collector records.
 *
 * @implements Collector<Expr, array{
 *     line: int,
 *     pos: int,
 *     functionKey: string,
 *     path: string,
 *     type: string,
 *     origin: string,
 *     via?: list<string>,
 *     decl?: string,
 * }>
 */
final class CallResultCollector implements Collector
{
    public function __construct(
        private readonly ExtensionAttribution $extensionAttribution,
    ) {}

    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if (!$node instanceof PropertyFetch && !$node instanceof MethodCall) {
            return null;
        }
        $call = $node->var;
        if (!$call instanceof MethodCall && !$call instanceof StaticCall && !$call instanceof FuncCall) {
            return null;
        }

        $path = ExprPath::of($call);
        if ($path === null) {
            return null;
        }

        $event = [
            'line' => $call->getStartLine(),
            'pos' => $call->getStartFilePos(),
            'functionKey' => ScopeKey::of($scope),
            'path' => $path,
            'type' => $scope->getType($call)->describe(VerbosityLevel::precise()),
            'origin' => 'call',
        ];

        $via = $this->extensionAttribution->ofExpr($call, $scope);
        if ($via !== []) {
            $event['via'] = $via;
        }

        $decl = Declaration::ofCall($call, $scope);
        if ($decl !== null) {
            $event['decl'] = $decl;
        }

        return $event;
    }
}
