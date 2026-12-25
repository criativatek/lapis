<?php

namespace App\Rules;

use App\Models\AcademicYear;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Uma turma NOVA só nasce num ano letivo que ainda está aberto: rascunho ou ativo.
 *
 * «Encerrado» e «Arquivado» são, para o modelo, o mesmo ano fechado: os seus
 * períodos e resultados estão congelados e a edição do ano é recusada
 * (`AcademicYearStatus::isEditable()`, que esta regra reutiliza em vez de repetir
 * a lista de estados). Criar uma turma lá dentro abriria trabalho novo num ano que
 * já não o pode receber.
 *
 * O ÂMBITO É DE PROPÓSITO ESTREITO:
 *  - só a criação HTTP (`ClassRequest`, na rota de criação, e o bloco das turmas
 *    de «Preparar o ano letivo», que usa `refusalFor()`). Editar uma turma que
 *    já existe num ano encerrado não passa por aqui;
 *  - nada em modelo, observer ou evento: a importação e o restauro de cópias
 *    (`BuildImportPlan`, `ExecuteDataImport`) recriam turmas de anos encerrados
 *    e têm de continuar a fazê-lo, porque estão a repor história, não a abrir
 *    trabalho novo.
 *
 * A MESMA regra vale para os perfis de avaliação e as sequências de aulas de
 * «Preparar o ano letivo» (`profilesRefusalFor()` e `sequencesRefusalFor()`):
 * num ano fechado, essa página não cria nada. Só ela: o restauro e a importação
 * continuam a não passar por aqui.
 *
 * Não verifica a organização: isso é da `BelongsToCurrentOrganization`, que corre
 * antes na mesma lista. Um id de outra organização não é encontrado aqui (o
 * global scope aplica-se) e a regra cala-se, para não repetir o erro.
 */
class AcademicYearAcceptsNewClasses implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $year = AcademicYear::query()->whereKey($value)->first();
        $refusal = $year instanceof AcademicYear ? self::refusalFor($year) : null;

        if ($refusal !== null) {
            $fail($refusal);
        }
    }

    /**
     * A recusa para um ano já resolvido, ou null se o ano recebe turmas novas. É a
     * mesma frase em todos os caminhos HTTP que criam turmas: «Nova turma» e o bloco
     * das turmas de «Preparar o ano letivo».
     */
    public static function refusalFor(AcademicYear $year): ?string
    {
        if ($year->isEditable()) {
            return null;
        }

        return __('O ano letivo :label já está :status e não recebe turmas novas. Escolha o ano letivo ativo (ou um em rascunho) para criar a turma.', [
            'label' => $year->label,
            'status' => mb_strtolower($year->status->label()),
        ]);
    }

    /** A recusa dos perfis de avaliação em «Preparar o ano letivo», ou null num ano aberto. */
    public static function profilesRefusalFor(AcademicYear $year): ?string
    {
        if ($year->isEditable()) {
            return null;
        }

        return __('O ano letivo :label já está :status e não recebe perfis de avaliação novos. Escolha o ano letivo ativo (ou um em rascunho) para preparar os perfis.', [
            'label' => $year->label,
            'status' => mb_strtolower($year->status->label()),
        ]);
    }

    /** A recusa das sequências de aulas em «Preparar o ano letivo», ou null num ano aberto. */
    public static function sequencesRefusalFor(AcademicYear $year): ?string
    {
        if ($year->isEditable()) {
            return null;
        }

        return __('O ano letivo :label já está :status e não recebe sequências de aulas novas. Escolha o ano letivo ativo (ou um em rascunho) para preparar as sequências.', [
            'label' => $year->label,
            'status' => mb_strtolower($year->status->label()),
        ]);
    }
}
