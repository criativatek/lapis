<?php

namespace App\Support\Commercial;

use App\Models\Organization;
use App\Services\Ai\AiExternalCommunication;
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

    /** Texto preparado para quando a IA voltar; só aparece se o servidor a der como disponível. */
    public const AI_EXPERIMENTAL_NOTICE = 'Durante esta fase experimental, o LÁPISPRO suporta os custos das funcionalidades de inteligência artificial disponibilizadas pela plataforma, dentro dos limites de utilização e da capacidade disponível. A utilização poderá ficar temporariamente indisponível quando forem atingidos esses limites.';

    public function __construct(
        protected FounderAvailability $founder,
        protected FounderStanding $standing,
        protected FounderSeats $seats,
        protected AiExternalCommunication $ai,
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

    public function aiAvailable(): bool
    {
        return $this->ai->allowed();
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
        $aiAvailable = $this->aiAvailable();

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
            'aiAvailable' => $aiAvailable,
            'aiNotice' => $aiAvailable ? self::AI_EXPERIMENTAL_NOTICE : self::AI_SUSPENDED_NOTICE,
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

        if ($standing->forfeited) {
            return new Quote($regular, Quote::STANDARD, $regular);
        }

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
