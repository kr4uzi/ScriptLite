<?php

declare(strict_types=1);

namespace ScriptLite\Ast;

use ScriptLite\Lexer\{Lexer, Token, TokenType};

/** Static module declarations are only recognized at program level. */
trait ModuleSyntax
{
    private ModuleLinker $linker;
    /** @var array<string, Expr> */
    private array $exports = [];
    /** @var array<string, VarDeclaration> */
    private array $imports = [];

    /** @internal @return array{list<Stmt>, array<string, Expr>} */
    public function parseUnit(ModuleLinker $linker): array
    {
        $this->linker = $linker;
        $this->imports = $this->exports = [];
        $this->tokens = (new Lexer($this->source))->tokenize();
        $this->current = $this->tokens->current();
        $body = [];
        while ($this->current->type !== TokenType::Eof) {
            if ($this->takeWord('import')) {
                $this->parseImport();
            } elseif ($this->takeWord('export')) {
                $this->parseExport($body);
            } else {
                $body[] = $this->parseStatement();
            }
        }
        if ($this->imports || $this->exports) {
            $this->validateBindings($body);
        }
        return [[...array_values($this->imports), ...$body], $this->exports];
    }

    private function validateBindings(array $body): void
    {
        $locals = $this->imports;
        foreach ($body as $stmt) {
            foreach ($stmt instanceof VarDeclarationList ? $stmt->declarations : [$stmt] as $decl) {
                if ($decl instanceof VarDeclaration || $decl instanceof FunctionDeclaration) {
                    if (isset($this->imports[$decl->name])) {
                        throw new ParserException("Duplicate import binding '$decl->name'");
                    }
                    $locals[$decl->name] = true;
                } elseif ($decl instanceof DestructuringDeclaration) {
                    foreach ($decl->bindings as $binding) {
                        if (isset($binding['name'])) {
                            $locals[$binding['name']] = true;
                        }
                    }
                    if ($decl->restName !== null) {
                        $locals[$decl->restName] = true;
                    }
                }
            }
        }
        foreach ($this->exports as $expr) {
            if ($expr instanceof Identifier && !isset($locals[$expr->name]) && !str_starts_with($expr->name, 'µ')) {
                throw new ParserException("Undefined local export '$expr->name'");
            }
        }
    }

    private function word(string $word): bool
    {
        return $this->current->type === TokenType::Identifier && $this->current->value === $word;
    }

    private function takeWord(string $word): bool
    {
        if (!$this->word($word)) {
            return false;
        }
        $this->advance();
        return true;
    }

    private function requireWord(string $word): void
    {
        if (!$this->takeWord($word)) {
            throw new ParserException("Expected '$word'", $this->current);
        }
    }

    private function propertyName(): Token
    {
        return $this->current->type === TokenType::Default
            ? $this->advance() : $this->expect(TokenType::Identifier);
    }

    /** @return list<array{string, string}> */
    private function specifiers(): array
    {
        $this->expect(TokenType::LeftBrace);
        $pairs = [];
        while (!$this->match(TokenType::RightBrace)) {
            $key = $this->propertyName()->value;
            $pairs[] = [$key, $this->takeWord('as') ? $this->propertyName()->value : $key];
            if (!$this->match(TokenType::Comma)) {
                $this->expect(TokenType::RightBrace);
                break;
            }
        }
        return $pairs;
    }

    private function dependency(): array
    {
        $name = $this->expect(TokenType::String)->value;
        $this->consumeSemicolon();
        return $this->linker->load($name);
    }

    private function imported(array $module, string $key): Expr
    {
        [$id, $keys] = $module;
        if ($key === '*') {
            return $id;
        }
        if (!in_array($key, $keys, true)) {
            throw new ParserException("Missing module export '$key'", $this->current);
        }
        return new MemberExpr($id, new StringLiteral($key), true);
    }

    private function parseImport(): void
    {
        if ($this->current->type === TokenType::String) {
            $this->dependency();
            return;
        }
        $pairs = [];
        if ($this->current->type === TokenType::Identifier) {
            $pairs[] = ['default', $this->advance()->value];
        }
        if (!$pairs || $this->match(TokenType::Comma)) {
            if ($this->match(TokenType::Star)) {
                $this->requireWord('as');
                $pairs[] = ['*', $this->expect(TokenType::Identifier)->value];
            } else {
                array_push($pairs, ...$this->specifiers());
            }
        }
        $this->requireWord('from');
        $module = $this->dependency();
        foreach ($pairs as [$key, $local]) {
            if (isset($this->imports[$local]) || $local === 'default') {
                throw new ParserException("Invalid or duplicate import '$local'", $this->current);
            }
            $this->imports[$local] = new VarDeclaration(VarKind::Const, $local, $this->imported($module, $key));
        }
    }

    private function expose(string $name, Expr $expr): void
    {
        if (isset($this->exports[$name])) {
            throw new ParserException("Duplicate export '$name'", $this->current);
        }
        $this->exports[$name] = $expr;
    }

    private function parseExport(array &$body): void
    {
        if ($this->match(TokenType::Star)) {
            $alias = $this->takeWord('as') ? $this->propertyName()->value : null;
            $this->requireWord('from');
            $module = $this->dependency();
            if ($alias !== null) {
                $this->expose($alias, $module[0]);
            } else {
                foreach (array_diff($module[1], ['default']) as $key) {
                    $this->expose($key, $this->imported($module, $key));
                }
            }
            return;
        }
        if ($this->current->type === TokenType::LeftBrace) {
            $pairs = $this->specifiers();
            $module = $this->takeWord('from') ? $this->dependency() : null;
            foreach ($pairs as [$key, $alias]) {
                $this->expose($alias, $module ? $this->imported($module, $key) : new Identifier($key));
            }
            $this->consumeSemicolon();
            return;
        }
        $default = $this->match(TokenType::Default);
        if ($this->word('class')) {
            $decl = $this->parseClass($default);
        } elseif ($default) {
            $expr = $this->parseExpression();
            $name = $expr instanceof FunctionExpr ? $expr->name : null;
            $decl = new VarDeclaration(VarKind::Const, $name ?? 'µdefault', $expr);
            $this->consumeSemicolon();
        } elseif ($this->current->type === TokenType::Function) {
            $decl = $this->parseFunctionDeclaration();
        } else {
            if (!in_array($this->current->type, [TokenType::Const, TokenType::Let, TokenType::Var], true)) {
                throw new ParserException('Expected export declaration', $this->current);
            }
            $decl = $this->parseVarDeclaration();
            if ($decl instanceof DestructuringDeclaration) {
                throw new ParserException('Use an export list for destructured names', $this->current);
            }
        }
        $body[] = $decl;
        foreach ($decl instanceof VarDeclarationList ? $decl->declarations : [$decl] as $item) {
            $this->expose($default ? 'default' : $item->name, new Identifier($item->name));
        }
    }
}
