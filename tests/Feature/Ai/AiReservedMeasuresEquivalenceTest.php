<?php

namespace Tests\Feature\Ai;

use App\Models\AcademicPeriod;
use App\Models\Domain;
use App\Models\EvidenceKind;
use App\Services\Assessment\Progress\BuildStudentFactualAlerts;
use App\Services\Assessment\Progress\BuildStudentProgress;
use App\Services\Assessment\Progress\BuildStudentStrengths;
use PHPUnit\Framework\Attributes\Test;

/**
 * A INFORMAÇÃO PEDAGÓGICA RESERVADA NÃO INFLUENCIA O PEDIDO ENVIADO À IA.
 *
 * Dado o mesmo conteúdo pedagógico AUTORIZADO, o pedido final que o fornecedor
 * (fictício) recebe — instrução e contexto completos — é IDÊNTICO, quer o aluno
 * não tenha medidas reservadas, tenha uma, várias, com revisão pendente, com
 * eficácia favorável, com títulos livres sensíveis, em qualquer posição da lista
 * ou em quantidade acima do limite de linhas. Vale para os dois percursos que
 * falam de medidas (síntese de acompanhamento e sugestão de estratégias),
 * incluindo as frases de alerta e de ponto positivo.
 *
 * O professor continua a ver tudo no ecrã: o último teste prova que o painel não
 * mudou.
 */
class AiReservedMeasuresEquivalenceTest extends ReservedMeasuresScenarios
{
    /** O cenário sem reservadas de cada grupo: o pedido a que os outros têm de ser iguais. */
    private const BASELINE = [
        'sem-eficaz' => 'A. nenhuma reservada',
        'com-eficaz' => 'A2. nenhuma reservada (com uma autorizada favorável)',
        'nenhuma' => 'J. nenhuma de qualquer tipo',
    ];

    /** Nada disto pode aparecer, em nenhum cenário, em nenhum dos dois pedidos. */
    private const MUST_NOT_APPEAR = [
        'psicopedag', 'dislexia', 'perturbação da linguagem', 'Rui', 'Zé Maria', 'Luz Costa', 'Pinto',
        'Tempo suplementar', 'processo', 'disciplinar', 'meritório', 'Grade', 'Contacto', 'Apoio:', self::PROCESS_NUMBER,
        'sem designação enviada', 'não designado', 'omitidas de propósito', 'só aparecem contadas', 'OBJETIVO-SECRETO',
        // Os títulos livres das reservadas e das autorizadas.
        'Apoio de leitura', 'Plano de estudo', 'Pequeno grupo',
    ];

    /** @return array<string, array{followup: string, strategy: string}> */
    private function requestsOfEveryScenario(): array
    {
        $groups = $this->authorisedGroups();
        $requests = [];

        foreach ($this->scenarios() as $name => $scenario) {
            $requests[$name] = $this->requestsFor([...$groups[$scenario['group']], ...$scenario['reserved']], $scenario['records'] ?? []);
        }

        return $requests;
    }

    #[Test]
    public function the_request_is_identical_whatever_reserved_measures_the_student_has(): void
    {
        $requests = $this->requestsOfEveryScenario();

        foreach ($this->scenarios() as $name => $scenario) {
            $baseline = $requests[self::BASELINE[$scenario['group']]];

            $this->assertSame($baseline['followup'], $requests[$name]['followup'], "Síntese: «{$name}» difere do aluno sem reservadas.");
            $this->assertSame($baseline['strategy'], $requests[$name]['strategy'], "Sugestão: «{$name}» difere do aluno sem reservadas.");
        }
    }

    #[Test]
    public function nothing_that_betrays_a_reserved_measure_reaches_the_engine_in_any_scenario(): void
    {
        foreach ($this->requestsOfEveryScenario() as $name => $request) {
            foreach ($request as $path => $text) {
                foreach (self::MUST_NOT_APPEAR as $forbidden) {
                    $this->assertStringNotContainsString($forbidden, $text, "«{$forbidden}» chegou ao fornecedor ({$path}, {$name}).");
                }
            }
        }
    }

    #[Test]
    public function the_authorised_information_is_still_there_and_still_useful(): void
    {
        $requests = $this->requestsOfEveryScenario();
        $withReserved = $requests['H. reservadas acima do limite de linhas'];

        // Síntese: total e revisão pendente das AUTORIZADAS, uma linha por cada uma.
        $this->assertStringContainsString("Intervenções registadas: 2\n", $withReserved['followup']);
        $this->assertStringContainsString("Intervenções à espera de revisão: 1\n", $withReserved['followup']);
        $this->assertStringContainsString('tipo Apoio pedagógico, domínio', $withReserved['followup']);
        $this->assertStringContainsString('tipo Apoio ao estudo e à organização, domínio', $withReserved['followup']);
        $this->assertStringContainsString('eficácia registada Evolução parcial', $withReserved['followup']);
        // A frase de revisão pendente não segue: repetiria o campo acima.
        $this->assertStringNotContainsString('revisão pendente', $withReserved['followup']);

        // Sugestão: as famílias gerais das autorizadas.
        $this->assertStringContainsString('Estratégias já aplicadas neste domínio: Apoio pedagógico | Apoio ao estudo e à organização', $withReserved['strategy']);

        // Ponto positivo: só quando uma AUTORIZADA é favorável, e sem título.
        $this->assertStringNotContainsString('evolução favorável', $requests['E. reservadas com eficácia favorável']['followup']);
        $favourable = $requests['E2. reservadas favoráveis ao lado de uma autorizada favorável']['followup'];
        $this->assertSame(1, substr_count($favourable, 'Uma intervenção regista evolução favorável observada.'));
        $this->assertStringContainsString('tipo Apoio pedagógico, domínio', $favourable);
        $this->assertStringContainsString('eficácia registada Evolução favorável', $favourable);
    }

    #[Test]
    public function a_student_whose_measures_are_all_reserved_reads_like_a_student_with_none(): void
    {
        $requests = $this->requestsOfEveryScenario();
        $onlyReserved = $requests['I. nenhuma autorizada, só reservadas'];

        $this->assertStringContainsString("Intervenções registadas: 0\n", $onlyReserved['followup']);
        $this->assertStringContainsString('Intervenções à espera de revisão: 0', $onlyReserved['followup']);
        $this->assertStringNotContainsString('revisão pendente', $onlyReserved['followup']);
        $this->assertStringContainsString('Estratégias já aplicadas neste domínio: Nenhuma estratégia anterior registada neste domínio.', $onlyReserved['strategy']);
    }

    #[Test]
    public function the_panel_still_shows_the_teacher_everything(): void
    {
        $groups = $this->authorisedGroups();
        $scenarios = $this->scenarios();

        $this->requestsFor([...$groups['sem-eficaz'], ...$scenarios['F. reservadas com títulos livres sensíveis']['reserved']]);

        $this->asTenant(function (): void {
            $class = $this->schoolClass();
            $enrollment = $this->enrollment(1);
            $progress = app(BuildStudentProgress::class)->for($class, $enrollment);
            $period = ($progress['selectedPeriod']['id'] ?? null) === null ? null : AcademicPeriod::find((int) $progress['selectedPeriod']['id']);

            // O painel conta e nomeia todas.
            $this->assertSame(5, $progress['interventions']['total']);

            $panel = collect(app(BuildStudentStrengths::class)->for($class, $enrollment, $progress, $period))->pluck('sentence')->implode(' | ');
            $this->assertStringContainsString('A intervenção «Apoio psicopedagógico', $panel);

            $forAi = collect(app(BuildStudentStrengths::class)->forAi($class, $enrollment, $progress, $period))->pluck('sentence')->implode(' | ');
            $this->assertStringNotContainsString('favorável', $forAi);
            $this->assertStringNotContainsString('psicopedag', $forAi);
        });

        $this->requestsFor([...$groups['sem-eficaz'], ...$scenarios['D. reservadas com revisão pendente']['reserved']]);

        $this->asTenant(function (): void {
            $class = $this->schoolClass();
            $enrollment = $this->enrollment(1);
            $progress = app(BuildStudentProgress::class)->for($class, $enrollment);
            $period = ($progress['selectedPeriod']['id'] ?? null) === null ? null : AcademicPeriod::find((int) $progress['selectedPeriod']['id']);

            $panel = collect(app(BuildStudentFactualAlerts::class)->for($class, $enrollment, $progress, $period))->pluck('sentence')->implode(' | ');
            $this->assertStringContainsString('Existem 3 intervenções com revisão pendente.', $panel);

            $forAi = collect(app(BuildStudentFactualAlerts::class)->forAi($class, $enrollment, $progress, $period))->pluck('sentence')->implode(' | ');
            $this->assertStringNotContainsString('revisão pendente', $forAi);
        });

        $this->requestsFor($groups['sem-eficaz'], [EvidenceKind::Incident, EvidenceKind::Incident]);

        $this->asTenant(function (): void {
            $class = $this->schoolClass();
            $enrollment = $this->enrollment(1);
            $progress = app(BuildStudentProgress::class)->for($class, $enrollment);
            $period = ($progress['selectedPeriod']['id'] ?? null) === null ? null : AcademicPeriod::find((int) $progress['selectedPeriod']['id']);

            // O professor continua a ver a contagem e a gravidade; a IA não.
            $panel = collect(app(BuildStudentFactualAlerts::class)->for($class, $enrollment, $progress, $period))->pluck('sentence')->implode(' | ');
            $this->assertStringContainsString('Existem 2 ocorrências disciplinares registadas', $panel);
            $this->assertStringContainsString('A mais grave está classificada como', $panel);

            $forAi = collect(app(BuildStudentFactualAlerts::class)->forAi($class, $enrollment, $progress, $period))->pluck('sentence')->implode(' | ');
            $this->assertStringNotContainsString('disciplinar', $forAi);
        });
    }

    /** @return array{followup: string, strategy: string} */
    private function requestsWithDomainName(string $name): array
    {
        $this->pinnedDomain ??= $this->domainId(0);
        $this->asTenant(fn () => Domain::query()->whereKey($this->pinnedDomain)->update(['name' => $name]));

        // Um registo noutro domínio: o domínio renomeado entra na frase «domínios sem registo».
        return $this->requestsFor($this->authorisedGroups()['sem-eficaz'], [EvidenceKind::Difficulty], recordsInDomainRow: 1);
    }

    #[Test]
    public function a_sensitive_domain_name_reads_exactly_like_any_other_non_standard_name(): void
    {
        $reference = $this->requestsWithDomainName('Escrita criativa');

        $this->assertStringContainsString('Domínio 1', $reference['followup']);
        $this->assertStringContainsString('Domínio: Domínio 1', $reference['strategy']);
        // A frase de domínios sem registo usa a mesma referência que as outras linhas.
        $this->assertMatchesRegularExpression('/associado ao domínio «Domínio 1»|associados aos domínios «[^\n]*Domínio 1/u', $reference['followup']);

        foreach (['Dislexia – Rui', 'Apoio psicopedagógico', 'NEE – medidas adicionais', 'Plano de acompanhamento', 'DISLEXIA - RUI', 'Rui Luz Costa'] as $name) {
            $request = $this->requestsWithDomainName($name);

            $this->assertSame($reference['followup'], $request['followup'], "Síntese: «{$name}» difere de um nome neutro.");
            $this->assertSame($reference['strategy'], $request['strategy'], "Sugestão: «{$name}» difere de um nome neutro.");

            foreach (['Dislexia', 'psicopedag', 'NEE', 'Plano de acompanhamento', 'Rui', 'sem designação enviada'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $request['followup'].$request['strategy']);
            }
        }
    }

    #[Test]
    public function standard_domain_names_travel_as_they_are_with_or_without_accents_or_capitals(): void
    {
        foreach (['Leitura', 'leitura', 'LEITURA', 'Educação Literária', 'educacao literaria', 'Resolução de problemas', 'Cálculo mental'] as $name) {
            $request = $this->requestsWithDomainName($name);

            $this->assertStringContainsString('Domínio: '.trim($name), $request['strategy']);
            $this->assertStringNotContainsString('Domínio 1', $request['followup']);
        }
    }
}
