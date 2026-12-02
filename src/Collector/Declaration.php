<?php

declare(strict_types=1);

namespace Kayw\PhpstanTypeTrace\Collector;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use Throwable;

/**
 * Where a type is written down: the property declaration behind a read, or the
 * method signature behind a call result. Points a `Foo|null` at the line that
 * made it nullable.
 */
final class Declaration
{
    public static function ofPropertyFetch(PropertyFetch $node, Scope $scope): ?string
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
        $file = self::file($class);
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

    /** `returns ?string: App\Integration::controllerFqcn() at /abs/Integration.php:99` */
    public static function ofCall(Expr $expr, Scope $scope): ?string
    {
        try {
            if (($expr instanceof MethodCall || $expr instanceof NullsafeMethodCall) && $expr->name instanceof Identifier) {
                $holder = TypeCombinator::removeNull($scope->getType($expr->var));
                $name = $expr->name->toString();
                if (!$holder->hasMethod($name)->yes()) {
                    return null;
                }
                return self::method($holder->getMethod($name, $scope));
            }
            if ($expr instanceof StaticCall && $expr->name instanceof Identifier && $expr->class instanceof Name) {
                $holder = $scope->resolveTypeByName($expr->class);
                $name = $expr->name->toString();
                if (!$holder->hasMethod($name)->yes()) {
                    return null;
                }
                return self::method($holder->getMethod($name, $scope));
            }
        } catch (Throwable) {
        }
        return null;
    }

    private static function method(ExtendedMethodReflection $method): string
    {
        $class = $method->getDeclaringClass();
        $label = 'returns ' . $method->getVariants()[0]->getReturnType()->describe(VerbosityLevel::typeOnly())
            . ': ' . $class->getName() . '::' . $method->getName() . '()';
        $file = self::file($class);
        if ($file === null) {
            return $label;
        }
        try {
            $native = $class->getNativeReflection();
            $line = $native->hasMethod($method->getName()) ? $native->getMethod($method->getName())->getStartLine() : false;
            $file = $native->hasMethod($method->getName()) ? ($native->getMethod($method->getName())->getFileName() ?: $file) : $file;
        } catch (Throwable) {
            $line = false;
        }
        $file = realpath($file) ?: $file;
        return $line === false ? "{$label} in {$file}" : "{$label} at {$file}:{$line}";
    }

    private static function file(ClassReflection $class): ?string
    {
        $file = $class->getFileName();
        return $file === null ? null : (realpath($file) ?: $file);
    }
}
