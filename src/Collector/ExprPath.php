<?php

declare(strict_types=1);

namespace Kayw\PhpstanTypeTrace\Collector;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\VarLikeIdentifier;

final class ExprPath
{
    /**
     * Formats a variable/property access expression into a stable string key used
     * to group history events. Returns null for expressions we can't statically
     * resolve (variable-variable, dynamic property name, expression base).
     *
     * Argument-less calls are path segments (`$this->getUser()->profile`), so a
     * property read off a call result still gets a chain. Calls with arguments
     * are not: `find(1)` and `find(2)` would otherwise share one chain.
     */
    public static function of(Expr $expr): ?string
    {
        if ($expr instanceof Variable) {
            return is_string($expr->name) ? '$' . $expr->name : null;
        }

        if ($expr instanceof PropertyFetch) {
            if (!$expr->name instanceof Identifier) {
                return null;
            }
            $base = self::of($expr->var);
            return $base !== null ? $base . '->' . $expr->name->toString() : null;
        }

        if (($expr instanceof MethodCall || $expr instanceof NullsafeMethodCall) && $expr->args === []) {
            if (!$expr->name instanceof Identifier) {
                return null;
            }
            $base = self::of($expr->var);
            $arrow = $expr instanceof NullsafeMethodCall ? '?->' : '->';
            return $base !== null ? $base . $arrow . $expr->name->toString() . '()' : null;
        }

        if ($expr instanceof StaticCall && $expr->args === []) {
            if (!$expr->class instanceof Name || !$expr->name instanceof Identifier) {
                return null;
            }
            return $expr->class->toString() . '::' . $expr->name->toString() . '()';
        }

        if ($expr instanceof FuncCall && $expr->args === []) {
            return $expr->name instanceof Name ? $expr->name->toString() . '()' : null;
        }

        if ($expr instanceof StaticPropertyFetch) {
            if (!$expr->class instanceof Name || !$expr->name instanceof VarLikeIdentifier) {
                return null;
            }
            return $expr->class->toString() . '::$' . $expr->name->toString();
        }

        return null;
    }
}
