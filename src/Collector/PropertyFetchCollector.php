<?php

declare(strict_types=1);

namespace Kayw\PhpstanTypeTrace\Collector;

use PhpParser\Node;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use Throwable;

/**
 * Capture reads of `$obj->prop` (including `$this->prop`).
 *
 * When the property is provided by a third-party PropertiesClassReflection
 * extension (e.g. larastan's Eloquent magic attributes), the responsible
 * extension is appended in `via` — so the chain shows *why* an undeclared
 * property nonetheless has a real type.
 *
 * `decl` says where the property's type is written down (a native property,
 * an `@property` tag, or just the declaring class, e.g. for a magic __get), so a
 * `Foo|null` read points at the declaration that made it nullable.
 *
 * @implements Collector<PropertyFetch, array{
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
final class PropertyFetchCollector implements Collector
{
    public function __construct(
        private readonly ExtensionAttribution $extensionAttribution,
    ) {}

    public function getNodeType(): string
    {
        return PropertyFetch::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if ($scope->isInExpressionAssign($node)) {
            return null;
        }

        $path = ExprPath::of($node);
        if ($path === null) {
            return null;
        }

        $event = [
            'line' => $node->getStartLine(),
            'pos' => $node->getStartFilePos(),
            'functionKey' => ScopeKey::of($scope),
            'path' => $path,
            'type' => $scope->getType($node)->describe(VerbosityLevel::precise()),
            'origin' => 'read',
        ];

        $via = $this->extensionAttribution->ofPropertyFetch($node, $scope);
        if ($via !== []) {
            $event['via'] = $via;
        }

        $decl = self::declaration($node, $scope);
        if ($decl !== null) {
            $event['decl'] = $decl;
        }

        return $event;
    }

    private static function declaration(PropertyFetch $node, Scope $scope): ?string
    {
        if (!$node->name instanceof Identifier) {
            return null;
        }
        $name = $node->name->toString();
        $holder = TypeCombinator::removeNull($scope->getType($node->var));
        if (!$holder->hasInstanceProperty($name)->yes()) {
            return null;
        }
        try {
            $class = $holder->getInstanceProperty($name, $scope)->getDeclaringClass();
        } catch (Throwable) {
            return null;
        }
        $label = $class->getName() . '::$' . $name;
        $file = $class->getFileName();
        $file = $file === null ? null : (realpath($file) ?: $file);
        $lines = $file === null ? false : @file($file);
        if ($file === null || $lines === false) {
            return $label;
        }
        $quoted = preg_quote($name, '/');
        foreach ($lines as $i => $line) {
            if (preg_match('/@(property(?:-read|-write)?)\s+\S.*\$' . $quoted . '\b/', $line, $m) === 1) {
                return "@{$m[1]} {$label} at {$file}:" . ($i + 1);
            }
            if (preg_match('/^\s*(?:(?:public|protected|private|readonly|static|var)(?:\([a-z]+\))?\s+)+[^=;]*\$' . $quoted . '\b/', $line) === 1) {
                return "property {$label} at {$file}:" . ($i + 1);
            }
        }
        return "{$label} in {$file}";
    }
}
