<?php

declare(strict_types=1);

namespace ScriptLite\Ast;

/** Per-compilation dependency graph. Only the host can provide source. */
final class ModuleLinker
{
    /** @var array<string, array{Identifier, list<string>}> */
    private array $loaded = [];
    /** @var array<string, true> */
    private array $loading = [];
    /** @var list<VarDeclaration> */
    private array $initializers = [];

    public function __construct(private readonly ?\Closure $resolver) {}

    /** @return array{Identifier, list<string>} */
    public function load(string $name): array
    {
        if (isset($this->loaded[$name])) {
            return $this->loaded[$name];
        }
        if (isset($this->loading[$name])) {
            throw new ParserException('Circular dependency: ' . implode(' -> ', [...array_keys($this->loading), $name]));
        }
        if (!$this->resolver) {
            throw new ParserException("No module resolver configured for '$name'");
        }
        $this->loading[$name] = true;
        $source = ($this->resolver)($name);
        if (!is_string($source)) {
            throw new ParserException("Module resolver must return JavaScript source for '$name'");
        }
        [$body, $exports] = (new Parser($source))->parseUnit($this);
        $properties = [];
        foreach ($exports as $key => $expr) {
            $properties[] = new ObjectProperty($key, $expr);
        }
        $body[] = new ReturnStmt(new ObjectLiteral($properties));
        $id = new Identifier('µmodule' . count($this->initializers));
        $this->initializers[] = new VarDeclaration(VarKind::Const, $id->name,
            new CallExpr(new FunctionExpr(null, [], $body), []));
        unset($this->loading[$name]);
        return $this->loaded[$name] = [$id, array_keys($exports)];
    }

    public function program(array $body): Program
    {
        if (!$this->initializers) {
            return new Program($body);
        }
        // Keep entry declarations out of the lexical scope of dependency factories.
        $last = array_key_last($body);
        if ($last !== null && $body[$last] instanceof ExpressionStmt) {
            $body[$last] = new ReturnStmt($body[$last]->expression);
        }
        return new Program([...$this->initializers,
            new ExpressionStmt(new CallExpr(new FunctionExpr(null, [], $body), []))]);
    }
}
