<?php

namespace App\Support\ExperimentalAreas;

use App\Support\HigherEducation\ExperimentalPeriod;
use App\Support\HigherEducation\SelfService;
use Carbon\CarbonImmutable;

/**
 * O que o SITE PÚBLICO diz das áreas experimentais: a página inicial, /funcionalidades e /planos.
 *
 * NADA APARECE COM A ÁREA FECHADA. A Educação Especial e Inclusão só se anuncia no modo `request`
 * com uma data de fim no futuro. Com `off`, sem data, com a data passada — e também com
 * `self_service`, enquanto a ativação autónoma não existir — `props()` devolve um array vazio e as
 * páginas recebem exatamente as props de antes, nem uma chave a mais. O texto aprovado promete uma
 * data, e não se inventa uma.
 *
 * A DATA NUNCA SE ESCREVE NO CÓDIGO. Vem de `lapis.experimental_areas.accompaniment.until`, conta
 * até ao fim desse dia em Lisboa (um visitante não tem organização nem fuso próprio) e chega à
 * página já escrita por extenso, em português de Portugal.
 *
 * O ENSINO SUPERIOR NÃO SE REGISTA AQUI (ver `ExperimentalAreas`): lê-se o estado que já tem — a
 * ativação autónoma ligada (`SelfService`) e um período oficial em vigor (`ExperimentalPeriod`).
 * Só com as DUAS áreas abertas ao público, e com a mesma data de fim, há o bloco conjunto: uma
 * frase com uma só data não pode falar de duas datas diferentes.
 *
 * Só configuração: nenhuma consulta à base de dados, nenhum dado de conta.
 */
final class PublicExperimentalAreas
{
    /** O fuso em que o site público conta o último dia. */
    public const TIMEZONE = 'Europe/Lisbon';

    /**
     * As props a juntar a uma página pública. Vazio com a área fechada.
     *
     * @return array{}|array{experimentalAreas: array{accompaniment: array{activation: 'request', until: string, href: string}, higherEducation: array{until: string, href: string}|null, jointUntil: string|null}}
     */
    public static function props(): array
    {
        $payload = self::payload();

        return $payload === null ? [] : ['experimentalAreas' => $payload];
    }

    /**
     * @return array{accompaniment: array{activation: 'request', until: string, href: string}, higherEducation: array{until: string, href: string}|null, jointUntil: string|null}|null
     */
    public static function payload(): ?array
    {
        $area = ExperimentalAreas::for(ExperimentalAreas::ACCOMPANIMENT);
        $endsAt = self::accompanimentIsOpen() ? $area->endsAt(self::TIMEZONE) : null;

        if ($endsAt === null) {
            return null;
        }

        $higherEndsAt = self::higherEducationEndsAt();
        $until = self::longDate($endsAt);

        return [
            'accompaniment' => [
                'activation' => ExperimentalArea::REQUEST,
                'until' => $until,
                'href' => route('experimental-areas.start', absolute: false),
            ],
            'higherEducation' => $higherEndsAt === null ? null : [
                'until' => self::longDate($higherEndsAt),
                // O caminho que o Superior já tem: as condições e a ativação, depois da entrada.
                'href' => route('higher-education.activation', absolute: false),
            ],
            'jointUntil' => $higherEndsAt !== null && self::longDate($higherEndsAt) === $until ? $until : null,
        ];
    }

    /**
     * Se a área está aberta ao público agora: o modo `request` e uma data de fim no futuro. O modo
     * `self_service` conta como fechado enquanto a ativação autónoma não existir: o site não promete
     * um botão que não leva a lado nenhum.
     */
    public static function accompanimentIsOpen(): bool
    {
        $area = ExperimentalAreas::for(ExperimentalAreas::ACCOMPANIMENT);

        return $area->activation() === ExperimentalArea::REQUEST && $area->isOpen(self::TIMEZONE);
    }

    /**
     * O estado do Ensino Superior para as perguntas frequentes de /planos: se está aberto ao público
     * (ativação autónoma e período em vigor) e a data de fim configurada, se houver — também quando
     * o acesso é só caso a caso. Sem data configurada, não se escreve nenhuma.
     *
     * @return array{higherEducation: array{open: bool, until: string|null}}
     */
    public static function higherEducationProps(): array
    {
        $endsAt = ExperimentalPeriod::endsAt(self::TIMEZONE);

        return ['higherEducation' => [
            'open' => self::higherEducationEndsAt() !== null,
            'until' => $endsAt === null ? null : self::longDate($endsAt),
        ]];
    }

    /**
     * O fim do período do Ensino Superior, quando está aberto ao público: a ativação autónoma ligada
     * e uma data em vigor. Uma área ativada só caso a caso não se anuncia como aberta.
     */
    public static function higherEducationEndsAt(): ?CarbonImmutable
    {
        return SelfService::enabled() ? ExperimentalPeriod::endsAt(self::TIMEZONE) : null;
    }

    /** «31 de agosto de 2027»: o dia em Lisboa, por extenso, em português de Portugal. */
    public static function longDate(CarbonImmutable $moment): string
    {
        return $moment->setTimezone(self::TIMEZONE)->settings(['locale' => 'pt_PT'])->isoFormat('D [de] MMMM [de] YYYY');
    }
}
