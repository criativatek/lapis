<?php

namespace App\Support\ExperimentalAreas;

use App\Support\HigherEducation\ExperimentalPeriod;
use App\Support\HigherEducation\SelfService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Route;

/**
 * O que o SITE PÚBLICO diz das áreas experimentais: a página inicial, /funcionalidades e /planos.
 *
 * NADA APARECE COM A ÁREA FECHADA. A Educação Especial e Inclusão só se anuncia nos modos `request`
 * (pede-se) e `self_service` (ativa-se), com uma data de fim no futuro, com a versão da Política que a descreve já em vigor
 * (`ExperimentalArea::legalTextInForce()`) e com o ecrã do pedido de acesso registado. Com `off`, sem
 * a data legal alcançada, sem data,
 * com a data passada ou sem esse ecrã, `props()` devolve um array vazio e as páginas recebem exatamente as props de antes, nem
 * uma chave a mais. O texto aprovado promete uma data, e não se inventa uma.
 *
 * A DATA NUNCA SE ESCREVE NO CÓDIGO. Vem de `lapis.experimental_areas.accompaniment.until`, conta
 * até ao fim desse dia em Lisboa (um visitante não tem organização nem fuso próprio) e chega à
 * página já escrita, em DD/MM/AAAA (`date()`). As datas do Ensino Superior continuam por extenso
 * (`longDate()`), exceto nas páginas públicas em que aparecem ao lado das da Educação Especial e
 * Inclusão (as duas abertas): aí também em DD/MM/AAAA. Os textos legais do Superior não mudam.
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
     * @return array{}|array{experimentalAreas: array{accompaniment: array{activation: string, until: string, href: string}, higherEducation: array{until: string, href: string}|null, jointUntil: string|null}}
     */
    public static function props(): array
    {
        $payload = self::payload();

        return $payload === null ? [] : ['experimentalAreas' => $payload];
    }

    /**
     * @return array{accompaniment: array{activation: string, until: string, href: string}, higherEducation: array{until: string, href: string}|null, jointUntil: string|null}|null
     */
    public static function payload(): ?array
    {
        $area = ExperimentalAreas::for(ExperimentalAreas::ACCOMPANIMENT);
        $endsAt = self::accompanimentIsOpen() ? $area->endsAt(self::TIMEZONE) : null;

        if ($endsAt === null) {
            return null;
        }

        $higherEndsAt = self::higherEducationEndsAt();
        $until = self::date($endsAt);

        return [
            'accompaniment' => [
                // Como se adere: `request` (pedir) ou `self_service` (ativar) — o botão diz qual.
                'activation' => $area->activation(),
                'until' => $until,
                'href' => route('experimental-areas.start', absolute: false),
            ],
            // Com as duas abertas, a página fala das duas datas lado a lado: as duas em DD/MM/AAAA.
            'higherEducation' => $higherEndsAt === null ? null : [
                'until' => self::date($higherEndsAt),
                // O caminho que o Superior já tem: as condições e a ativação, depois da entrada.
                'href' => route('higher-education.activation', absolute: false),
            ],
            'jointUntil' => $higherEndsAt !== null && self::date($higherEndsAt) === $until ? $until : null,
        ];
    }

    /**
     * O nome da rota do ecrã do pedido de acesso (que é também o da ativação). Sem ela, o botão do
     * site não teria onde levar quem já tem sessão: a área conta como fechada.
     */
    public const REQUEST_SCREEN_ROUTE = 'experimental-areas.request.show';

    /** O parâmetro `area` do ecrã do pedido de acesso, para a Educação Especial e Inclusão. */
    public const REQUEST_SCREEN_AREA = 'educacao-especial';

    /**
     * O endereço do ecrã do pedido de acesso, SÓ com a área aberta (o que garante que a rota existe).
     * Fechada, null: ninguém liga para um ecrã que o site não oferece.
     */
    public static function requestScreenUrl(): ?string
    {
        return self::accompanimentIsOpen()
            ? route(self::REQUEST_SCREEN_ROUTE, ['area' => self::REQUEST_SCREEN_AREA], false)
            : null;
    }

    /**
     * Se a área está aberta ao público agora: o modo `request` ou `self_service`, uma data de fim no
     * futuro, o texto legal que a descreve em vigor (dentro de `isOpen()`) E o ecrã do pedido de
     * acesso registado — sem ele, o site não promete um botão que não leva a lado nenhum.
     */
    public static function accompanimentIsOpen(): bool
    {
        $area = ExperimentalAreas::for(ExperimentalAreas::ACCOMPANIMENT);

        return in_array($area->activation(), [ExperimentalArea::REQUEST, ExperimentalArea::SELF_SERVICE], true)
            && $area->isOpen(self::TIMEZONE)
            && Route::has(self::REQUEST_SCREEN_ROUTE);
    }

    /**
     * O Ensino Superior para a pergunta frequente de /planos, SÓ quando está aberto ao público
     * (ativação autónoma e período em vigor): a data de fim configurada — por extenso, ou em
     * DD/MM/AAAA com a Educação Especial e Inclusão também aberta, para /planos não misturar os dois
     * formatos. Fechado, não acrescenta nenhuma chave e a resposta fica palavra por palavra a de sempre.
     *
     * @return array{}|array{higherEducation: array{open: true, until: string}}
     */
    public static function higherEducationProps(): array
    {
        $endsAt = self::higherEducationEndsAt();

        if ($endsAt === null) {
            return [];
        }

        return ['higherEducation' => ['open' => true, 'until' => self::accompanimentIsOpen() ? self::date($endsAt) : self::longDate($endsAt)]];
    }

    /**
     * O fim do período do Ensino Superior, quando está aberto ao público: a ativação autónoma ligada
     * e uma data em vigor. Uma área ativada só caso a caso não se anuncia como aberta.
     */
    public static function higherEducationEndsAt(): ?CarbonImmutable
    {
        return SelfService::enabled() ? ExperimentalPeriod::endsAt(self::TIMEZONE) : null;
    }

    /** «31/08/2027»: o dia em Lisboa, em DD/MM/AAAA — o formato das datas da Educação Especial e Inclusão. */
    public static function date(CarbonImmutable $moment): string
    {
        return $moment->setTimezone(self::TIMEZONE)->format('d/m/Y');
    }

    /** «31 de agosto de 2027»: o dia em Lisboa, por extenso, em português de Portugal (Ensino Superior). */
    public static function longDate(CarbonImmutable $moment): string
    {
        return $moment->setTimezone(self::TIMEZONE)->settings(['locale' => 'pt_PT'])->isoFormat('D [de] MMMM [de] YYYY');
    }
}
