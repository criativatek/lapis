<?php

namespace App\Support\Commercial;

use App\Models\Organization;
use App\Services\Ai\AiExternalCommunication;
use App\Services\Ai\AiTextProviders;
use App\Services\Ai\Gateway\AiFeatureSwitches;
use App\Services\Ai\Gateway\AiUseCase;
use Illuminate\Support\Carbon;

/**
 * A OFERTA COMERCIAL, NUM SÓ SÍTIO (ADR-0023).
 *
 * O servidor determina o preço regular, o preço Fundador, se a campanha está
 * aberta, o prazo, os lugares, o desconto de renovação e o preço aplicável a
 * cada organização. A landing, /planos, o checkout, o SEO e os emails mostram
 * o que sai daqui; nenhum deles escreve um preço ou uma data.
 */
class CommercialOffer
{
    /** Texto durante a suspensão da IA. */
    public const AI_SUSPENDED_NOTICE = 'As funcionalidades de IA estão temporariamente indisponíveis.';

    /** Só há funcionalidades não pedagógicas (p. ex. o assistente de ajuda). */
    public const AI_PEDAGOGICAL_SUSPENDED_NOTICE = 'As funcionalidades pedagógicas de IA estão temporariamente indisponíveis.';

    /** Parte das funcionalidades pedagógicas está ligada: não se promete nenhuma das outras. */
    public const AI_PARTIAL_NOTICE = 'Algumas funcionalidades de IA estão disponíveis; outras continuam temporariamente indisponíveis.';

    /** Texto preparado para quando a IA voltar; só aparece se o servidor a der como disponível. */
    public const AI_EXPERIMENTAL_NOTICE = 'Durante esta fase experimental, o LÁPISPRO suporta os custos das funcionalidades de inteligência artificial disponibilizadas pela plataforma, dentro dos limites de utilização e da capacidade disponível. A utilização poderá ficar temporariamente indisponível quando forem atingidos esses limites.';

    public function __construct(
        protected FounderAvailability $founder,
        protected FounderStanding $standing,
        protected FounderSeats $seats,
        protected AiExternalCommunication $ai,
        protected AiFeatureSwitches $aiSwitches,
        protected AiTextProviders $aiProviders,
    ) {}

    public static function regularCents(): int
    {
        return (int) config('billing.prices.pro');
    }

    /** Arredonda para baixo: o fundador nunca paga mais do que os 20 % prometem. */
    public static function renewalCents(): int
    {
        $discount = (int) config('billing.founder.renewal_discount_percent');

        return intdiv(self::regularCents() * (100 - $discount), 100);
    }

    /** O valor de renovação desta organização, com o compromisso anterior preservado. */
    public function renewalCentsFor(Organization $organization): int
    {
        return $this->standing->keepsFounderPrice($organization)
            ? (int) config('billing.founder.legacy_renewal_price_cents')
            : self::renewalCents();
    }

    /** O dia do instante que separa os dois regimes, por extenso; null sem valor configurado. */
    public static function legacyUntilLabel(): ?string
    {
        return FounderStanding::legacyUntil()?->settings(['locale' => 'pt_PT'])->isoFormat('D [de] MMMM [de] YYYY');
    }

    public static function money(int $cents): string
    {
        return number_format($cents / 100, 2, ',', ' ').' €';
    }

    /** «equivalente a menos de 4,20 €/mês» — uma leitura do preço anual, nunca um produto. */
    public static function monthlyEquivalent(int $cents): string
    {
        $ceiling = (intdiv(intdiv($cents, 12), 5) + 1) * 5;

        return 'equivalente a menos de '.self::money($ceiling).'/mês';
    }

    /** Se tudo o que o site descreve como IA pedagógica (estratégias e redação) está ligado. */
    public function aiAvailable(): bool
    {
        $state = $this->aiState();

        return $state['strategies'] && $state['reports'];
    }

    /** Se alguma das duas que o site e os cartões nomeiam (estratégias, redação) está ligada. */
    public function anyAdvertisedAi(): bool
    {
        $state = $this->aiState();

        return $state['strategies'] || $state['reports'];
    }

    /** O texto que acompanha o que se anuncia sobre IA. */
    public function aiNotice(): string
    {
        return match (true) {
            $this->aiAvailable() => self::AI_EXPERIMENTAL_NOTICE,
            $this->anyAdvertisedAi(), $this->aiState()['analyses'] => self::AI_PARTIAL_NOTICE,
            $this->aiState()['help'] => self::AI_PEDAGOGICAL_SUSPENDED_NOTICE,
            default => self::AI_SUSPENDED_NOTICE,
        };
    }

    /**
     * Lido uma vez por pedido HTTP: a mesma página pergunta isto várias vezes (props, SEO,
     * descrição). Ligação permitida, fornecedor configurado e o interruptor de cada funcionalidade.
     *
     * @return array{strategies: bool, reports: bool, analyses: bool, help: bool}
     */
    protected function aiState(): array
    {
        $attributes = request()->attributes;
        $state = $attributes->get(self::class.'.ai');

        if (! is_array($state)) {
            $connected = $this->ai->allowed() && $this->aiProviders->isConfigured();
            $on = fn (AiUseCase $useCase): bool => $connected && $this->aiSwitches->isOn($useCase);

            $state = [
                'strategies' => $on(AiUseCase::PedagogicalStrategySuggestion),
                'reports' => $on(AiUseCase::ReportSectionRewrite),
                'analyses' => $on(AiUseCase::PedagogicalAnalysis) || $on(AiUseCase::AssessmentAnalysis),
                'help' => $on(AiUseCase::HelpAnswer),
            ];
            $attributes->set(self::class.'.ai', $state);
        }

        /** @var array{strategies: bool, reports: bool, analyses: bool, help: bool} $state */
        return $state;
    }

    /**
     * O que um visitante vê. Booleano «aberta», nunca a contagem de lugares
     * (ADR-0009 §14).
     *
     * @return array<string, mixed>
     */
    public function publicPayload(): array
    {
        $founderCents = $this->founder->priceCents();

        return [
            'regularPrice' => self::money(self::regularCents()),
            'regularMonthly' => self::monthlyEquivalent(self::regularCents()),
            'founder' => [
                'open' => $this->founder->isOpen(),
                'price' => self::money($founderCents),
                'monthly' => self::monthlyEquivalent($founderCents),
                'seats' => $this->founder->capacity(),
                'deadline' => $this->founder->deadline()->settings(['locale' => 'pt_PT'])->isoFormat('D [de] MMMM [de] YYYY'),
                'renewalDiscountPercent' => (int) config('billing.founder.renewal_discount_percent'),
                'renewalPrice' => self::money(self::renewalCents()),
            ],
            'aiAvailable' => $this->aiAvailable(),
            'aiStrategies' => $this->aiState()['strategies'],
            'aiReports' => $this->aiState()['reports'],
            'aiNotice' => $this->aiNotice(),
        ];
    }

    /**
     * O preço aplicável a esta organização, hoje.
     *
     * Quem já pagou o primeiro período nunca volta a ter o preço do primeiro
     * ano: tem a renovação com desconto, ou o preço regular se a interrompeu.
     */
    public function quoteFor(Organization $organization): Quote
    {
        $regular = self::regularCents();
        $standing = $this->standing->for($organization);
        $keeps = $this->standing->keepsFounderPrice($organization);

        if ($standing->hasPaidFirstPeriod) {
            return $standing->hasRenewalDiscount
                ? new Quote($this->renewalCentsFor($organization), Quote::FOUNDER_RENEWAL, $regular, $keeps)
                : new Quote($regular, Quote::STANDARD, $regular);
        }

        $seat = $this->seats->seatOf($organization);

        if ($seat !== null && $seat->isHolding(Carbon::now())) {
            return new Quote($seat->price_cents, Quote::FOUNDER, $regular, $keeps);
        }

        return $this->founder->isOpen()
            ? new Quote($this->founder->priceCents(), Quote::FOUNDER, $regular, $keeps)
            : new Quote($regular, Quote::STANDARD, $regular);
    }
}
