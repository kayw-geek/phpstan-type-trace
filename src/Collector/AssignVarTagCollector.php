<?php

declare(strict_types=1);

namespace Kayw\PhpstanTypeTrace\Collector;

use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\Expression;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Type\FileTypeMapper;
use PHPStan\Type\VerbosityLevel;

/**
 * Captures `/** @var Foo $x *\/ $x = expr;`. PHPStan's VarTagChangedExpressionTypeNode
 * skips a tag naming the assigned variable, and the doc comment sits on the
 * statement, not the Assign, so AssignCollector records only the RHS type.
 *
 * @implements Collector<Expression, array{
 *     line: int,
 *     pos: int,
 *     functionKey: string,
 *     path: string,
 *     type: string,
 *     origin: string,
 * }>
 */
final class AssignVarTagCollector implements Collector
{
    public function __construct(private readonly FileTypeMapper $fileTypeMapper) {}

    public function getNodeType(): string
    {
        return Expression::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        $assign = $node->expr;
        if (!$assign instanceof Assign && !$assign instanceof AssignRef) {
            return null;
        }
        if (!$assign->var instanceof Variable || !is_string($assign->var->name)) {
            return null;
        }
        $doc = $node->getDocComment();
        if ($doc === null || !str_contains($doc->getText(), '@var')) {
            return null;
        }
        $function = $scope->getFunction();
        $varTags = $this->fileTypeMapper->getResolvedPhpDoc(
            $scope->getFile(),
            $scope->isInClass() ? $scope->getClassReflection()->getName() : null,
            $scope->isInTrait() ? $scope->getTraitReflection()->getName() : null,
            $function?->getName(),
            $doc->getText(),
        )->getVarTags();
        $tag = $varTags[$assign->var->name] ?? (count($varTags) === 1 ? ($varTags[0] ?? null) : null);
        if ($tag === null || $tag->getType()->equals($scope->getType($assign->expr))) {
            return null;
        }
        return [
            'line' => $assign->getStartLine(),
            // After the assign event at the same position.
            'pos' => $assign->getStartFilePos() + 1,
            'functionKey' => ScopeKey::of($scope),
            'path' => '$' . $assign->var->name,
            'type' => $tag->getType()->describe(VerbosityLevel::precise()),
            'origin' => 'phpdoc-var',
        ];
    }
}
