<?php

namespace App\Support\Navigation;

use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\SchoolClass;
use App\Support\Entitlements\Entitlements;
use App\Support\HigherEducation\TeachingEntry;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Em que contexto está a interface: o da escola ou o do ensino superior.
 *
 * O CONTEXTO É O DA PÁGINA (decisão de 23/12). Não há «regime ativo» guardado:
 *  - uma página do superior (`higher-education.*`) mostra sempre o ambiente do superior;
 *  - uma página da escola mostra sempre o ambiente da escola, mesmo com um ano do superior lembrado;
 *  - uma página COMUM (configurações, ajuda, suporte — `COMMON_ROUTES`) preserva o contexto de
 *    origem. A origem é POR SEPARADOR: o cliente guarda-a no `sessionStorage` e envia-a no
 *    cabeçalho `X-Lapis-Context` em cada visita; sem cabeçalho (recarregar, endereço direto)
 *    vale o último contexto não comum mostrado nesta sessão (`LAST_CONTEXT_SESSION_KEY`), e por
 *    omissão a escola.
 * Cada nível guarda o seu ano: `academic_year_id` (escola) e `SESSION_KEY` (superior). Nenhum
 * dos dois apaga o outro.
 *
 * Sem a capacidade, `isAvailable()` é falso e nada do superior é consultado nem partilhado.
 * Autorização: os anos vêm da consulta já limitada à organização (o âmbito global), e um id de
 * sessão que já não aponte para um ano acessível cai de volta na escola.
 */
class HigherEducationContext
{
    /**
     * O ano do superior escolhido, na sessão. Separado de `academic_year_id` (o da escola) para
     * que um docente nos dois níveis não perca o ano da escola ao passar pelo superior.
     */
    public const SESSION_KEY = 'higher_education_academic_year_id';

    /** O último contexto NÃO comum mostrado nesta sessão: `school` ou `higher`. */
    public const LAST_CONTEXT_SESSION_KEY = 'interface_context';

    /** O contexto de origem do separador, enviado pelo cliente (`resources/js/lib/workContext.ts`). */
    public const HEADER = 'X-Lapis-Context';

    public const SCHOOL = 'school';

    public const HIGHER = 'higher';

    /**
     * As páginas comuns aos dois níveis: preservam o contexto de origem. Todas as rotas de
     * `routes/settings.php` (verificado em HigherEducationContextTabsTest), a Ajuda, o Suporte
     * e os documentos legais.
     */
    public const COMMON_ROUTES = [
        'profile.*', 'settings.*', 'security.*', 'user-password.*', 'appearance.*', 'account.*', 'well-known.*',
        'help.*', 'support.*', 'legal.*',
        // «Exportar os meus dados» abre-se de Configurações › Perfil: é da conta, não de um nível.
        'data-exports.*',
        // Confirmar a palavra-passe antes de Configurações › Segurança: o envio do formulário, com limite próprio.
        'password.confirm.store',
    ];

    /** A lista de anos do pedido, lida uma vez (M8). */
    private const YEARS_ATTRIBUTE = 'lapis.academic_years';

    public function __construct(
        protected Entitlements $entitlements,
        protected CurrentOrganization $currentOrganization,
    ) {}

    public function isAvailable(): bool
    {
        return $this->currentOrganization->isResolved() && $this->entitlements->canRead('higher_education');
    }

    /**
     * Os anos do superior da organização, do mais recente para o mais antigo.
     *
     * @return Collection<int, AcademicYear>
     */
    public function years(?Request $request = null): Collection
    {
        if (! $this->isAvailable()) {
            return AcademicYear::query()->forHigherEducation()->orderByDesc('starts_on')->orderByDesc('id')->get();
        }

        return $this->accessibleYears($request ?? request())
            ->filter(fn (AcademicYear $year): bool => $year->isHigherEducation())
            ->values();
    }

    /**
     * Os anos da escola, do mais recente para o mais antigo — da mesma leitura que os do superior.
     *
     * @return Collection<int, AcademicYear>
     */
    public function schoolYears(Request $request): Collection
    {
        return $this->accessibleYears($request)
            ->filter(fn (AcademicYear $year): bool => ! $year->isHigherEducation())
            ->values();
    }

    /**
     * Uma só consulta por pedido aos anos letivos (M8), partida depois por nível. Os anos do
     * superior só se leem com a capacidade. Sem limites novos: todos os anos acessíveis (o âmbito
     * da organização) continuam lá; quem mostra menos (o seletor) corta na apresentação.
     *
     * @return Collection<int, AcademicYear>
     */
    private function accessibleYears(Request $request): Collection
    {
        $memo = $request->attributes->get(self::YEARS_ATTRIBUTE);

        if ($memo instanceof Collection) {
            return $memo;
        }

        $years = AcademicYear::query()
            ->when(! $this->isAvailable(), fn ($query) => $query->forSchool())
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get();

        $request->attributes->set(self::YEARS_ATTRIBUTE, $years);

        return $years;
    }

    public function isCommonPage(Request $request): bool
    {
        return $request->routeIs(...self::COMMON_ROUTES);
    }

    /**
     * O contexto de origem de um pedido a uma página comum: o do cabeçalho do separador, se for
     * válido; senão o último contexto não comum desta sessão; por omissão a escola.
     */
    public function originOf(Request $request): string
    {
        $header = $request->headers->get(self::HEADER);

        if ($header === self::SCHOOL || $header === self::HIGHER) {
            return $header;
        }

        // Sem nada na sessão, vale a preferência de quem leciona no superior (só com a chave).
        $last = ($request->hasSession() ? $request->session()->get(self::LAST_CONTEXT_SESSION_KEY) : null)
            ?? TeachingEntry::preferredContext($request->user());

        return $last === self::HIGHER ? self::HIGHER : self::SCHOOL;
    }

    /**
     * Se este pedido está no contexto do superior, sem efeitos na sessão: uma rota do superior,
     * ou uma página comum aberta a partir do superior. Sem a capacidade, nunca.
     */
    public function isHigherEducationRequest(Request $request): bool
    {
        if (! $this->isAvailable()) {
            return false;
        }

        if ($request->routeIs('higher-education.*')) {
            return true;
        }

        return $this->isCommonPage($request) && $this->originOf($request) === self::HIGHER;
    }

    /**
     * @param  Collection<int, AcademicYear>  $years  `years()`
     * @return array{active: bool, year: AcademicYear|null}
     */
    public function resolve(Request $request, Collection $years): array
    {
        $sessionId = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;
        $remembered = is_int($sessionId) ? $years->first(fn (AcademicYear $year): bool => $year->getKey() === $sessionId) : null;

        if ($request->routeIs('higher-education.*')) {
            // Numa rota de uma unidade, o ano da UNIDADE prevalece sobre o lembrado: o chip, o
            // seletor e a página dizem o mesmo ano, e esse passa a ser o lembrado. Entrar em
            // `/superior` sem ano lembrado escolhe o ativo (ou o mais recente).
            $year = $this->yearOfUnit($request, $years) ?? $remembered ?? $this->defaultYear($years);
            $this->remember($request, $year);
            $this->rememberContext($request, self::HIGHER);

            return ['active' => true, 'year' => $year];
        }

        // Os ecrãs de entrada («em que nível leciona», «por onde começar») não são de nenhum
        // nível: vê-los não conta como ter estado na escola.
        if ($request->routeIs('first-access.*', 'teaching-levels.*')) {
            return ['active' => false, 'year' => null];
        }

        if ($this->isCommonPage($request)) {
            // Uma página comum não muda o contexto lembrado: só o lê.
            if ($this->originOf($request) === self::HIGHER) {
                $year = $remembered ?? $this->defaultYear($years);
                $this->remember($request, $year);

                return ['active' => true, 'year' => $year];
            }

            return ['active' => false, 'year' => null];
        }

        // Uma página da escola é sempre da escola, mesmo com um ano do superior lembrado
        // (que fica lembrado: é o do outro nível).
        $this->rememberContext($request, self::SCHOOL);

        return ['active' => false, 'year' => null];
    }

    /**
     * As opções do seletor de ano no contexto do superior: só anos do superior, cada um com a
     * instituição (o nome do ano pode repetir-se entre instituições).
     *
     * @param  Collection<int, AcademicYear>  $years
     * @return list<array{ulid: string, label: string, is_current: bool, institution: string|null}>
     */
    public function selectorOptions(Collection $years, ?AcademicYear $selected): array
    {
        return array_values($years
            ->take(6)
            ->map(fn (AcademicYear $year): array => [
                'ulid' => $year->ulid,
                'label' => $year->label,
                'is_current' => $selected !== null && $year->is($selected),
                'institution' => $year->institution_name,
            ])
            ->all());
    }

    private function rememberContext(Request $request, string $context): void
    {
        // No acesso técnico não se escreve a preferência de quem está a ser representado.
        if (! ($request->hasSession() && $request->session()->has('impersonator_id'))) {
            TeachingEntry::remember($request->user(), $context);
        }

        if ($request->hasSession() && $request->session()->get(self::LAST_CONTEXT_SESSION_KEY) !== $context) {
            $request->session()->put(self::LAST_CONTEXT_SESSION_KEY, $context);
        }
    }

    private function remember(Request $request, ?AcademicYear $year): void
    {
        if ($year !== null && $request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $year->getKey());
        }
    }

    /**
     * O ano da unidade (`{class}`) da rota, quando é um ano do superior acessível.
     *
     * @param  Collection<int, AcademicYear>  $years
     */
    private function yearOfUnit(Request $request, Collection $years): ?AcademicYear
    {
        $class = $request->route('class');

        return $class instanceof SchoolClass
            ? $years->first(fn (AcademicYear $year): bool => $year->getKey() === $class->academic_year_id)
            : null;
    }

    /**
     * O ano ativo do superior, ou o mais recente.
     *
     * @param  Collection<int, AcademicYear>  $years
     */
    private function defaultYear(Collection $years): ?AcademicYear
    {
        return $years->first(fn (AcademicYear $year): bool => $year->status === AcademicYearStatus::Active) ?? $years->first();
    }
}
