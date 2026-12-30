<?php

namespace App\Support\ExperimentalAreas;

/**
 * Como cada área experimental se apresenta ao professor: o nome e o segmento do endereço do pedido
 * (`/areas-experimentais/<segmento>`). Uma área que não esteja aqui não tem página de pedido.
 */
final class ExperimentalAreaPages
{
    /** @var array<string, string> */
    private const SLUGS = [
        ExperimentalAreas::ACCOMPANIMENT => 'educacao-especial',
    ];

    /** @var array<string, string> */
    private const NAMES = [
        ExperimentalAreas::ACCOMPANIMENT => 'Educação Especial e Inclusão',
    ];

    /** @var array<string, string> A rota da página pública das condições específicas. */
    private const CONDITIONS_ROUTES = [
        ExperimentalAreas::ACCOMPANIMENT => 'legal.experimental-accompaniment',
    ];

    /** @var array<string, string> A rota da porta da área, para onde se vai depois de aprovado. */
    private const AREA_ROUTES = [
        ExperimentalAreas::ACCOMPANIMENT => 'accompaniment.index',
    ];

    /** @var array<string, string> A rota do primeiro passo depois de ativar (o primeiro aluno). */
    private const START_ROUTES = [
        ExperimentalAreas::ACCOMPANIMENT => 'accompaniment.create',
    ];

    public static function forSlug(string $slug): ?ExperimentalArea
    {
        $key = array_search($slug, self::SLUGS, true);

        return $key === false ? null : ExperimentalAreas::find($key);
    }

    public static function slug(ExperimentalArea $area): string
    {
        return self::SLUGS[$area->key()];
    }

    public static function name(ExperimentalArea $area): string
    {
        return self::NAMES[$area->key()];
    }

    /** O endereço (relativo) da página pública das condições específicas da área. */
    public static function conditionsUrl(ExperimentalArea $area): string
    {
        return route(self::CONDITIONS_ROUTES[$area->key()], [], false);
    }

    /** O endereço (relativo) do ecrã do pedido de acesso. */
    public static function requestUrl(ExperimentalArea $area): string
    {
        return route('experimental-areas.request.show', self::slug($area), false);
    }

    /** O endereço (relativo) do primeiro passo depois de ativar a área. */
    public static function startUrl(ExperimentalArea $area): string
    {
        return route(self::START_ROUTES[$area->key()], [], false);
    }

    /** O endereço (relativo) da porta da área. */
    public static function areaUrl(ExperimentalArea $area): string
    {
        return route(self::AREA_ROUTES[$area->key()], [], false);
    }
}
