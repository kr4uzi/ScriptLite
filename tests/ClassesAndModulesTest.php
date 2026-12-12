<?php

declare(strict_types=1);

namespace ScriptLite\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ScriptLite\Ast\ParserException;
use ScriptLite\Engine;

final class ClassesAndModulesTest extends TestCase
{
    public static function backends(): iterable
    {
        yield 'vm' => [Engine::BACKEND_VM];
        yield 'transpiler' => [Engine::BACKEND_TRANSPILER];
        if (extension_loaded('scriptlite')) {
            yield 'native' => [Engine::BACKEND_NATIVE];
        }
    }

    #[DataProvider('backends')]
    public function testInheritanceAndReceivers(string $backend): void
    {
        $source = <<<'JS'
            class Base {
                constructor(n) { this.n = n; }
                bump() { this.n++; return this.n; }
                static name() { return "base"; }
                static make(n) { return new this(n); }
            }
            class Child extends Base {
                constructor(n) { super(n * 2); }
                bump() { return super.bump() + 10; }
                static name() { return super.name() + "!"; }
            }
            class Leaf extends Child {}
            const x = Leaf.make(2);
            const y = new Leaf(3);
            (x instanceof Base && x instanceof Leaf) && [x.bump(), y.bump(), x.bump(), Leaf.name()];
            JS;
        self::assertSame([15, 17, 16, 'base!'], (new Engine())->eval($source, [], $backend));
    }

    #[DataProvider('backends')]
    public function testClassesAcrossModules(string $backend): void
    {
        $modules = [
            'base' => 'export default class { weight(n) { return n * factor; } }',
            'IncidentUtils' => <<<'JS'
                import Base from "base";
                export class IncidentUtils extends Base {
                    calculatePriority(a, b) { return super.weight(a) * b; }
                }
                JS,
        ];
        $engine = new Engine(moduleResolver: fn(string $name) => $modules[$name]);
        self::assertSame(12, $engine->eval(<<<'JS'
            import { IncidentUtils } from "IncidentUtils";
            const utils = new IncidentUtils();
            utils.calculatePriority(2, 3);
            JS, ['factor' => 2], $backend));
    }

    #[DataProvider('backends')]
    public function testDiamondAndExecutionLifetime(string $backend): void
    {
        $modules = [
            'counter' => 'let n = 0; export function next() { return ++n; } export default 7;',
            'left' => 'import { next as step } from "counter"; export { step };',
            'right' => 'export * from "counter"; export * as ns from "counter";',
            'index' => 'export { step as first } from "left"; export { default } from "counter";',
        ];
        $calls = [];
        $engine = new Engine();
        $engine->setModuleResolver(function (string $name) use (&$calls, $modules): string {
            $calls[] = $name;
            return $modules[$name];
        });
        $script = $engine->compile(<<<'JS'
            import d, { first } from "index";
            import * as right from "right";
            import "counter";
            [first(), right.next(), right.ns.next(), d, right.ns.default, typeof n];
            JS, $backend);
        self::assertSame(['index', 'left', 'counter', 'right'], $calls);
        foreach ([1, 2] as $_) {
            self::assertSame([1, 2, 3, 7, 7, 'undefined'], $engine->run($script));
        }
        self::assertCount(4, $calls);
    }

    #[DataProvider('backends')]
    public function testResolverChangesAndScope(string $backend): void
    {
        $value = 3;
        $engine = new Engine(moduleResolver: function (string $name) use (&$value): string {
            self::assertSame('db://records/a.js', $name);
            return "const local = $value; export default function() { return local; }";
        });
        $source = 'const local = 10; import read from "db://records/a.js"; local + read();';
        self::assertSame(13, $engine->eval($source, [], $backend));
        $value = 5;
        self::assertSame(15, $engine->eval($source, [], $backend));
        $engine->setModuleResolver(null);
        $this->expectExceptionMessage('No module resolver');
        $engine->eval($source, [], $backend);
    }

    #[DataProvider('backends')]
    public function testSideEffectsRunOncePerExecution(string $backend): void
    {
        $engine = new Engine(moduleResolver: fn() => 'record();');
        $script = $engine->compile('import "setup"; import "setup"; 42;', $backend, ['record']);
        $count = 0;
        $record = function () use (&$count) { $count++; };
        foreach ([1, 2] as $expected) {
            self::assertSame(42, $engine->run($script, ['record' => $record]));
            self::assertSame($expected, $count);
        }
    }

    #[DataProvider('backends')]
    public function testImportedStringsAreNotPhpCallables(string $backend): void
    {
        $engine = new Engine(moduleResolver: fn() => 'export default "strlen";');
        $this->expectExceptionMessage('is not a function');
        $engine->eval('import f from "lib"; f("hello");', [], $backend);
    }

    #[DataProvider('backends')]
    public function testClassExpressionAndArrowCapture(string $backend): void
    {
        $source = <<<'JS'
            const Box = class {
                constructor(n) { this.n = n; }
                read() { const f = () => this.n; return f(); }
            };
            new Box(9).read();
            JS;
        self::assertSame(9, (new Engine())->eval($source, [], $backend));
    }

    public function testInvalidResolverResult(): void
    {
        $engine = new Engine(moduleResolver: fn() => null);
        $this->expectExceptionMessage("Module resolver must return JavaScript source for 'unknown'");
        $engine->compile('import "unknown";');
    }

    public function testInvalidLocalExport(): void
    {
        $engine = new Engine(moduleResolver: fn() => 'export { unknown };');
        $this->expectExceptionMessage("Undefined local export 'unknown'");
        $engine->compile('import "lib";');
    }

    public function testCycleIncludesPath(): void
    {
        $engine = new Engine(moduleResolver: fn($name) => $name === 'A' ? 'import "B";' : 'import "A";');
        $this->expectExceptionMessage('Circular dependency: A -> B -> A');
        $engine->compile('import "A";');
    }

    public function testMissingExport(): void
    {
        $engine = new Engine(moduleResolver: fn() => 'const hidden = 1;');
        $this->expectExceptionMessage("Missing module export 'hidden'");
        $engine->eval('import {hidden} from "lib";');
    }

    public function testNoImplicitLoading(): void
    {
        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('No module resolver');
        (new Engine())->eval('import "./README.md";');
    }

    public function testSyntaxInStringsAndComments(): void
    {
        $engine = new Engine(moduleResolver: fn() => self::fail('Unexpected resolution'));
        self::assertSame('class A {}', $engine->eval('/* import "bad" */ "class A {}";'));
    }
}
