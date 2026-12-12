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
    public function testMethodDefaultsCaptureReceiverAndOuterBindings(string $backend): void
    {
        $source = <<<'JS'
            const offset = 4;
            class Base {
                value() { return 8; }
            }
            class Item extends Base {
                constructor() { super(); this.n = 3; }
                read(n = this.n) { return n; }
                options({n = this.n}) { return n; }
                inherited(n = super.value()) { return n; }
                adjusted(n = offset) { return n; }
            }
            const item = new Item();
            [item.read(), item.read(5), item.options({}), item.inherited(), item.adjusted()];
            JS;
        self::assertSame([3, 5, 3, 8, 4], (new Engine())->eval($source, [], $backend));
    }

    #[DataProvider('backends')]
    public function testDefaultsCanBeTheOnlyUseOfTheReceiver(string $backend): void
    {
        $source = <<<'JS'
            class Item {
                read(n = this.n) { return () => n; }
                static options({values: {n = this.n}}) { return n; }
                capture(n, get = () => n) { return get(); }
            }
            const item = new Item();
            item.n = 3;
            Item.n = 7;
            [1, item.read()(), Item.options({values: {}}), item.capture(9)];
            JS;
        self::assertSame([1, 3, 7, 9], (new Engine())->eval($source, [], $backend));
    }

    #[DataProvider('backends')]
    public function testImplicitConstructorsForwardObjectResult(string $backend): void
    {
        $source = <<<'JS'
            class Base {
                constructor(n) { return {value: n}; }
            }
            class Child extends Base {}
            class Leaf extends Child {}
            new Leaf(7).value;
            JS;
        self::assertSame(7, (new Engine())->eval($source, [], $backend));
    }

    #[DataProvider('backends')]
    public function testDefaultFunctionDeclarationIsHoisted(string $backend): void
    {
        $engine = new Engine(moduleResolver: fn() => <<<'JS'
            const value = f();
            export default function f() { return 7; }
            export { value, f as alias };
            JS);
        $source = 'import read, { value, alias } from "lib"; [value, read(), read === alias];';
        self::assertSame([7, 7, true], $engine->eval($source, [], $backend));
    }

    #[DataProvider('backends')]
    public function testDefaultFunctionExpressionKeepsItsNamePrivate(string $backend): void
    {
        $engine = new Engine(moduleResolver: fn() => <<<'JS'
            export default (function inner() { return 42; });
            export const visibility = typeof inner;
            JS);
        $source = 'import read, { visibility } from "lib"; [read(), visibility];';
        self::assertSame([42, 'undefined'], $engine->eval($source, [], $backend));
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

    public function testImportedClassCanFormatMagicPhpProperties(): void
    {
        $record = new class {
            public function __get(string $name): object
            {
                if ($name !== 'priority') {
                    throw new \OutOfBoundsException($name);
                }
                return new class {
                    public function __toString(): string
                    {
                        return 'High';
                    }
                };
            }
        };
        $engine = new Engine(moduleResolver: fn() => <<<'JS'
            export default class Formatter {
                label(record) { return `Priority: ${record.priority}`; }
            }
            JS);
        $source = 'import Formatter from "format"; new Formatter().label(record);';
        foreach ([Engine::BACKEND_VM, Engine::BACKEND_TRANSPILER] as $backend) {
            self::assertSame('Priority: High', $engine->eval($source, ['record' => $record], $backend));
        }
        self::assertSame('undefined', $engine->eval('typeof record.missing', ['record' => $record], Engine::BACKEND_VM));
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
        $snapshot = $engine->compile($source, $backend);
        self::assertSame(13, $engine->eval($source, [], $backend));
        $value = 5;
        self::assertSame(15, $engine->eval($source, [], $backend));
        self::assertSame(13, $engine->run($snapshot));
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
