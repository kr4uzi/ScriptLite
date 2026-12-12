<?php

declare(strict_types=1);

namespace ScriptLite\Ast;

/** Expressions evaluated on function entry, including defaults inside patterns. */
final class ParameterDefaults
{
    /** @return list<Expr> */
    public static function expressions(array $defaults, array $patterns): array
    {
        $expressions = array_values(array_filter($defaults));
        foreach ($patterns as $pattern) {
            self::collectBindings($pattern['bindings'], $expressions);
        }
        return $expressions;
    }

    private static function collectBindings(array $bindings, array &$expressions): void
    {
        foreach ($bindings as $binding) {
            if (isset($binding['default'])) {
                $expressions[] = $binding['default'];
            }
            if (isset($binding['nested'])) {
                self::collectBindings($binding['nested']['bindings'], $expressions);
            }
        }
    }
}
