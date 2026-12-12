<?php

declare(strict_types=1);

namespace ScriptLite\Ast;

/**
 * Build ordinary closures for backends that only bind this during new.
 * Each binder installs methods on the same receiver, base first. Its
 * separate method table retains overridden implementations for super.
 * Internal identifiers use a prefix outside the lexer's identifier alphabet.
 */
final class ClassLowering
{
    public const SELF = 'µreceiver';
    public const SUPER = 'µsuper';

    /**
     * @param array<string, FunctionExpr> $methods
     * @param array<string, FunctionExpr> $statics
     */
    public static function lower(string $name, ?Expr $base, array $methods, array $statics): Expr
    {
        $class = new Identifier($name);
        $args = new SpreadElement(new Identifier('µargs'));
        if (!isset($methods['constructor'])) {
            $body = $base ? [new ExpressionStmt(new CallExpr(
                self::property(new Identifier(self::SUPER), 'constructor'), [$args]
            ))] : [];
            $methods['constructor'] = new FunctionExpr(null, [], $body, restParam: 'µargs');
        }

        $bound = new CallExpr(self::property($class, 'µbind'), [new ThisExpr()]);
        $ctor = new FunctionExpr(null, [], [
            // The transpiler identifies constructor bodies by direct uses of this.
            new ExpressionStmt(new ThisExpr()),
            new ReturnStmt(new CallExpr(self::property($bound, 'constructor'), [$args])),
        ], restParam: 'µargs');

        $body = [new VarDeclaration(VarKind::Const, $class->name, $ctor)];
        if ($base) {
            $body[] = self::set($class, 'prototype', self::inherit(self::property(new Identifier('µbase'), 'prototype')));
        }
        $body[] = self::set($class, 'µbind', self::binder('µbind', $methods, $base !== null));
        $body[] = self::set($class, 'µstatic', self::binder('µstatic', $statics, $base !== null));
        $body[] = new ExpressionStmt(new CallExpr(self::property($class, 'µstatic'), [$class]));
        $body[] = new ReturnStmt($class);
        return new CallExpr(new FunctionExpr(null, $base ? ['µbase'] : [], $body), $base ? [$base] : []);
    }

    private static function binder(string $key, array $methods, bool $derived): FunctionExpr
    {
        $receiver = new Identifier(self::SELF);
        $table = new Identifier('µmethods');
        $body = [];
        if ($derived) {
            $body[] = new VarDeclaration(VarKind::Const, self::SUPER,
                new CallExpr(self::property(new Identifier('µbase'), $key), [$receiver]));
        }
        $body[] = new VarDeclaration(VarKind::Const, $table->name,
            $derived ? self::inherit(new Identifier(self::SUPER)) : new ObjectLiteral([]));
        foreach ($methods as $name => $method) {
            $body[] = self::set($table, $name, $method);
            if ($name !== 'constructor' || $key === 'µstatic') {
                $body[] = self::set($receiver, $name, self::property($table, $name));
            }
        }
        $body[] = new ReturnStmt($table);
        return new FunctionExpr(null, [self::SELF], $body);
    }

    private static function inherit(Expr $parent): CallExpr
    {
        return new CallExpr(new MemberExpr(new Identifier('Object'), new Identifier('create'), false), [$parent]);
    }

    private static function property(Expr $object, string $key): MemberExpr
    {
        return new MemberExpr($object, new StringLiteral($key), true);
    }

    private static function set(Expr $object, string $key, Expr $value): ExpressionStmt
    {
        return new ExpressionStmt(new MemberAssignExpr($object, new StringLiteral($key), true, '=', $value));
    }
}
