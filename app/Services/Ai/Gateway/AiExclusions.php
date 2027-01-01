<?php

namespace App\Services\Ai\Gateway;

use App\Models\SchoolClass;
use App\Support\Navigation\HigherEducationContext;
use App\Support\Tenancy\CurrentOrganization;

/**
 * O que nunca chega a um motor de IA nesta fase, esteja o que estiver ligado.
 *
 * NO CÓDIGO, E NÃO NUM INTERRUPTOR, de propósito: não há ecrã, variável de
 * ambiente nem coluna que levante uma destas exclusões. Levantá-la é uma
 * alteração de código revista.
 *
 *   - casos de uso fechados (`AiUseCase::exclusion()`): a reescrita de
 *     ocorrências, cujo texto livre não se consegue proteger, e a síntese de
 *     acompanhamento, à espera de validação jurídica;
 *   - qualquer dado do Ensino Superior (turma de um ano do superior, ou pedido
 *     feito no contexto do superior);
 *   - turmas de apoio (acompanhamento especializado da Educação Especial);
 *   - um pedido sobre uma turma que não diz qual é (`AiUseCase::requiresClass()`),
 *     por exemplo um relatório de registos de «Todas as turmas»;
 *   - os casos de uso ainda só de demonstração (`AiUseCase::isInternalDemoOnly()`)
 *     fora da organização de demonstração interna, ligado ou não o interruptor —
 *     salvo quem a configuração do servidor nomear como piloto (`AiPilot`).
 *
 * O conteúdo clínico ou de outra categoria especial em texto escrito à mão é
 * recusado antes disto, por `FreeTextGuard`, no serviço que o recebe.
 */
class AiExclusions
{
    public const USE_CASE = 'use_case';

    public const HIGHER_EDUCATION = 'higher_education';

    public const SPECIAL_EDUCATION = 'special_education';

    public const UNKNOWN_CLASS = 'unknown_class';

    public const INTERNAL_DEMO_ONLY = 'internal_demo_only';

    public function __construct(protected HigherEducationContext $higherEducation) {}

    /** O motivo da exclusão, ou null quando o pedido pode seguir. */
    public function reasonFor(AiUseCase $useCase, ?SchoolClass $class = null): ?string
    {
        // Os diagnósticos da plataforma enviam texto fixo da aplicação.
        if ($useCase->capability() === null) {
            return null;
        }

        if ($useCase->exclusion() !== null) {
            return self::USE_CASE;
        }

        if ($this->higherEducation->isHigherEducationRequest(request())
            || ($class?->academicYear?->isHigherEducation() ?? false)) {
            return self::HIGHER_EDUCATION;
        }

        if ($class === null) {
            // Um caso de uso só de demonstração exige sempre a turma: sem ela não se sabe de quem é.
            return $useCase->requiresClass() ? self::UNKNOWN_CLASS : null;
        }

        if ($class->is_support_class === true) {
            return self::SPECIAL_EDUCATION;
        }

        return $useCase->isInternalDemoOnly() && ! $this->isInternalDemoClass($class) && ! app(AiPilot::class)->allows($class)
            ? self::INTERNAL_DEMO_ONLY
            : null;
    }

    /**
     * A organização corrente é a de demonstração interna e a turma é dela. Falha
     * fechado: sem organização resolvida, ou com uma turma de outra, é não.
     */
    protected function isInternalDemoClass(SchoolClass $class): bool
    {
        $tenancy = app(CurrentOrganization::class);

        return $tenancy->isResolved()
            && $tenancy->get()->isInternalDemo()
            && (int) $class->organization_id === (int) $tenancy->id();
    }
}
