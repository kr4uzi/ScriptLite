<?php

declare(strict_types=1);

namespace ScriptLite\Runtime;

use ScriptLite\Compiler\FunctionDescriptor;

/**
 * A runtime closure: captures the environment at the point of creation.
 * This is how we implement JS closures — each function expression "closes over"
 * its lexical environment.
 */
final class JsClosure
{
    /** @var array<string, mixed> */
    public array $properties = [];

    public function __construct(
        public readonly FunctionDescriptor $descriptor,
        public readonly Environment        $capturedEnv,
    ) {}

    public function get(string $key): mixed
    {
        if ($key === 'prototype' && !array_key_exists($key, $this->properties)) {
            $this->properties[$key] = new JsObject();
        }
        return array_key_exists($key, $this->properties) ? $this->properties[$key] : JsUndefined::Value;
    }

    public function newInstance(): JsObject
    {
        $instance = new JsObject([], $this);
        $prototype = $this->properties['prototype'] ?? null;
        if ($prototype instanceof JsObject) {
            $instance->prototype = $prototype;
        }
        return $instance;
    }

    public function hasInstance(mixed $value): bool
    {
        if (!$value instanceof JsObject) {
            return false;
        }
        if ($value->constructor === $this) {
            return true;
        }
        $target = $this->properties['prototype'] ?? null;
        for ($p = $value->prototype; $p !== null; $p = $p->prototype) {
            if ($p === $target) {
                return true;
            }
        }
        return false;
    }
}
