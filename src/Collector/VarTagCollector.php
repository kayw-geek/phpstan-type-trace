<?php

declare(strict_types=1);

namespace Kayw\PhpstanTypeTrace\Collector;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\VarTagChangedExpressionTypeNode;
use PHPStan\Type\VerbosityLevel;

/**
 * Captures a `@var` tag that overrides the inferred type, e.g. a standalone
 * `/** @var Foo $x *\/` or a variable-less `/** @var Foo *\/` over an expression.
 *
 * @implements Collector<VarTagChangedExpressionTypeNode, array{
 *     line: int,
 *     pos: int,
 *     functionKey: string,
 *     path: string,
 *     type: string,
 *     origin: string,
 * }>
 */
final class VarTagCollector implements Collector
{
    public function getNodeType(): string
    {
        return VarTagChangedExpressionTypeNode::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        $path = ExprPath::of($node->getExpr());
        if ($path === null) {
            return null;
        }
        return [
            'line' => $node->getStartLine(),
            // After the statement's own assign/read at the same position.
            'pos' => $node->getStartFilePos() + 1,
            'functionKey' => ScopeKey::of($scope),
            'path' => $path,
            'type' => $node->getVarTag()->getType()->describe(VerbosityLevel::precise()),
            'origin' => 'phpdoc-var',
        ];
    }
}
