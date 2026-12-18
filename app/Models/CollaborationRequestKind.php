<?php

namespace App\Models;

/**
 * O tipo de um pedido de colaboração (E14). Vocabulário curto e GERAL: serve a
 * articulação entre quaisquer profissionais, não só a Educação Especial. Nenhum tipo é
 * um procedimento legal: um pedido de «apreciação de necessidades pedagógicas» NÃO é o
 * procedimento de identificação da necessidade de medidas previsto na lei.
 *
 * Desde a 0.303.0 os pedidos NOVOS escolhem entre seis categorias ATUAIS (`current()`). Os
 * cinco tipos anteriores (observação, consultoria, apoio, colaboração, apreciação de
 * necessidades) ficam como tipos HISTÓRICOS: continuam a ler-se, a filtrar-se, a exportar-se
 * e a restaurar-se com a designação original, SEM correspondência automática às categorias
 * novas, mas já não se oferecem nem se aceitam num pedido novo. `assessment_adaptations`
 * mantém o valor e o significado, com a designação nova.
 */
enum CollaborationRequestKind: string
{
    // Atuais, pela ordem de apresentação.
    case ObservationMonitoring = 'observation_monitoring';
    case ReflectionAdvice = 'reflection_advice';
    case DirectIntervention = 'direct_intervention';
    case AssessmentAdaptations = 'assessment_adaptations';
    case CommunicationDocumentation = 'communication_documentation';
    case Other = 'other';

    // Históricos (anteriores à 0.303.0).
    case Observation = 'observation';
    case Consultation = 'consultation';
    case Support = 'support';
    case Collaboration = 'collaboration';
    case NeedsAppraisal = 'needs_appraisal';

    public function label(): string
    {
        return match ($this) {
            self::ObservationMonitoring => __('Observação e monitorização'),
            self::ReflectionAdvice => __('Reflexão e aconselhamento'),
            self::DirectIntervention => __('Intervenção direta'),
            self::AssessmentAdaptations => __('Adaptações à avaliação'),
            self::CommunicationDocumentation => __('Comunicação e documentação'),
            self::Other => __('Outros'),
            self::Observation => __('Observação'),
            self::Consultation => __('Consultoria'),
            self::Support => __('Apoio'),
            self::Collaboration => __('Colaboração'),
            self::NeedsAppraisal => __('Apreciação de necessidades pedagógicas'),
        };
    }

    /**
     * A designação COMPLETA: em «Outros», com a especificação de quem pediu. Só para os ecrãs de quem
     * pode ler o pedido, a exportação do próprio e o backup; em qualquer outro lado usa-se `label()`.
     */
    public function displayLabel(?string $other = null): string
    {
        $other = $other === null ? '' : trim($other);

        return $this === self::Other && $other !== ''
            ? $this->label().' — '.$other
            : $this->label();
    }

    /**
     * A especificação a guardar: só em «Outros» (aparada e sem vazio); em qualquer outro tipo, nada.
     */
    public static function specification(string $kind, mixed $other): ?string
    {
        if ($kind !== self::Other->value || ! is_string($other) || trim($other) === '') {
            return null;
        }

        return trim($other);
    }

    public function isCurrent(): bool
    {
        return $this->note() !== null;
    }

    /**
     * A nota explicativa: só as categorias atuais a têm.
     */
    public function note(): ?string
    {
        return match ($this) {
            self::ObservationMonitoring => (string) __('Identificação de barreiras à aprendizagem, acompanhamento e avaliação da eficácia das medidas.'),
            self::ReflectionAdvice => (string) __('Análise de situações, estratégias inclusivas, diferenciação pedagógica e adaptação de materiais e ambientes.'),
            self::DirectIntervention => (string) __('Apoio perante uma necessidade específica identificada no aluno.'),
            self::AssessmentAdaptations => (string) __('Articulação para aplicação de adaptações ao processo de avaliação, incluindo a leitura de provas.'),
            self::CommunicationDocumentation => (string) __('Articulação com a família e outros intervenientes, partilha de informações e elaboração de documentos.'),
            self::Other => (string) __('Pedidos que não se enquadrem nas categorias anteriores. É necessário especificar.'),
            default => null,
        };
    }

    /**
     * As categorias que um pedido NOVO aceita, pela ordem de apresentação.
     *
     * @return list<self>
     */
    public static function current(): array
    {
        return array_values(array_filter(self::cases(), fn (self $case): bool => $case->isCurrent()));
    }

    /**
     * Os valores que um pedido novo aceita (para `Rule::in`).
     *
     * @return list<string>
     */
    public static function currentValues(): array
    {
        return array_map(fn (self $case): string => $case->value, self::current());
    }

    /**
     * As opções de um pedido NOVO: só as categorias atuais.
     *
     * @return list<array{value: string, label: string, note: string|null}>
     */
    public static function options(): array
    {
        return array_map(fn (self $case): array => ['value' => $case->value, 'label' => $case->label(), 'note' => $case->note()], self::current());
    }
}
