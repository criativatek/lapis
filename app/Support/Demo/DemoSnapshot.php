<?php

namespace App\Support\Demo;

use RuntimeException;

/**
 * O snapshot da turma de demonstração, tal como o gerador o deixou.
 *
 * É SÓ UM FICHEIRO. As páginas `/demonstracao/*` leem-no e mais nada: não
 * consultam a base de dados, não resolvem dados pedagógicos de ninguém e não
 * escrevem coisa alguma. O que se vê é o que o motor real calculou no gerador.
 */
class DemoSnapshot
{
    public const FILE = 'resources/demo/portugues-7.v1.snapshot.json';

    /** @var array<string, mixed>|null */
    private static ?array $cache = null;

    public static function path(): string
    {
        return base_path(self::FILE);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public static function encode(array $snapshot): string
    {
        return json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * @return array<string, mixed>
     */
    public static function load(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $contents = @file_get_contents(self::path());

        if ($contents === false) {
            throw new RuntimeException('O snapshot da demonstração não existe. Gere-o com `php artisan lapis:demo:build`.');
        }

        $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new RuntimeException('O snapshot da demonstração não é um objeto JSON.');
        }

        /** @var array<string, mixed> $decoded */
        return self::$cache = $decoded;
    }

    /**
     * As chaves das variações pré-calculadas, pela ordem do cenário.
     *
     * @return list<string>
     */
    public static function variationKeys(): array
    {
        return array_values(array_map(fn (array $variation): string => (string) $variation['key'], (array) (self::load()['variations'] ?? [])));
    }

    /**
     * Os alunos cuja evolução o gerador leu (experiência B), pela ordem do cenário.
     *
     * @return list<string>
     */
    public static function progressStudentKeys(): array
    {
        return array_values(array_map(fn (array $student): string => (string) $student['key'], (array) (self::load()['experiences']['progress'] ?? [])));
    }

    public static function forget(): void
    {
        self::$cache = null;
    }
}
