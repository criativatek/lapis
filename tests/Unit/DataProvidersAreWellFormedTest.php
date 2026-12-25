<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;

/**
 * Every data provider of the suite hands each test a LIST OF ARGUMENTS.
 *
 * A provider that returns `['caso' => 'texto']` instead of `['caso' => ['texto']]`
 * is a PHPUnit «error», not a failure: the test never runs. Summarised for an agent
 * (laravel/pao), that shows as `"result":"failed"` with every test passed, and a
 * green report can hide cases that were never exercised (found in the grid's
 * Phase 1, 23/12/2026). This test names the provider and the data set instead.
 *
 * It only reads the providers declared with #[DataProvider] on the same class, and
 * only static ones without parameters — the shape PHPUnit 12 requires.
 */
final class DataProvidersAreWellFormedTest extends TestCase
{
    #[Test]
    public function every_data_set_is_a_list_of_arguments(): void
    {
        $problems = [];
        $checked = 0;

        foreach ($this->classesWithDataProviders() as $class) {
            $reflection = new ReflectionClass($class);

            foreach ($reflection->getMethods() as $method) {
                foreach ($method->getAttributes(DataProvider::class) as $attribute) {
                    $providerName = $attribute->newInstance()->methodName();

                    if (! $reflection->hasMethod($providerName)) {
                        $problems[] = "{$class}::{$method->getName()} aponta para um data provider inexistente «{$providerName}».";

                        continue;
                    }

                    $provider = new ReflectionMethod($class, $providerName);

                    if (! $provider->isStatic() || $provider->getNumberOfRequiredParameters() > 0) {
                        continue;
                    }

                    $checked++;

                    foreach ($provider->invoke(null) as $name => $arguments) {
                        if (! is_array($arguments)) {
                            $problems[] = "{$class}::{$providerName}() — o conjunto «{$name}» é ".get_debug_type($arguments).', não uma lista de argumentos.';
                        }
                    }
                }
            }
        }

        $this->assertGreaterThan(0, $checked, 'Nenhum data provider encontrado: o varrimento está errado.');
        $this->assertSame([], $problems, implode("\n", $problems));
    }

    /**
     * @return list<class-string>
     */
    private function classesWithDataProviders(): array
    {
        $root = dirname(__DIR__);
        $classes = [];

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $path = $file->getPathname();

            if (! str_ends_with($path, 'Test.php')) {
                continue;
            }

            $source = (string) file_get_contents($path);

            if (! str_contains($source, '#[DataProvider(')) {
                continue;
            }

            $relative = substr($path, strlen($root) + 1, -4);
            $class = 'Tests\\'.str_replace(DIRECTORY_SEPARATOR, '\\', str_replace('/', '\\', $relative));

            if (class_exists($class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }
}
