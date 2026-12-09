<?php

namespace App\Services\Import\Backup;

use App\Models\Organization;
use App\Models\OrganizationType;
use Illuminate\Support\Collection;

/**
 * O que um restauro faz às linhas de apoio que levam ALUNOS (schema v34, E13,
 * incremento D) — uma atividade com participantes, ou uma sessão com registos
 * por aluno. Decide-se uma vez, para as duas.
 *
 *  - NUMA INSTITUIÇÃO não se restauram (`unsupported`): os alunos de um apoio
 *    são o estado do destino, e quem acompanha quem decide-se pelas atribuições
 *    do responsável, nunca por um ficheiro que o professor guardou (o mesmo que
 *    os acompanhamentos).
 *  - Numa conta pessoal, um aluno que o ficheiro leva e que este restauro não
 *    consegue restaurar torna a LINHA inválida, nunca o ficheiro. Um aluno que o
 *    ficheiro não leva resolve-se no destino, ou cria-se sem turma.
 *
 * As razões são frases fixas: nunca um nome nem um texto.
 */
final class SupportParticipantsVerdict
{
    /**
     * @param  array<int, array<string, mixed>>  $participants  as linhas validadas (cada uma com o bloco `student`)
     * @param  Collection<string, array<string, mixed>>  $studentsByUlid  as linhas do plano dos alunos do ficheiro
     * @return array{classification: string, reason: string}|null `null` quando a linha pode seguir
     */
    public static function check(array $participants, Organization $destination, Collection $studentsByUlid): ?array
    {
        if ($participants === []) {
            return null;
        }

        if ($destination->type !== OrganizationType::Personal) {
            return [
                'classification' => 'unsupported',
                'reason' => (string) __('Numa instituição os alunos de um apoio são os atribuídos pelo responsável da organização: o que o ficheiro leva sobre eles não se restaura.'),
            ];
        }

        foreach ($participants as $participant) {
            $fileStudent = $studentsByUlid->get($participant['student']['ulid']);

            if ($fileStudent !== null && ! in_array($fileStudent['classification'], ['new', 'existing'], true)) {
                return [
                    'classification' => 'invalid',
                    'reason' => (string) __('Um aluno deste apoio não pôde ser restaurado: a linha fica de fora.'),
                ];
            }
        }

        return null;
    }
}
