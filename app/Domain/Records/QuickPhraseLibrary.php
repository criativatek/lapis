<?php

namespace App\Domain\Records;

use App\Models\EvidenceKind;

/**
 * AS FRASES RÁPIDAS (Fase 1, desenho técnico §4): frases curtas e neutras, por tipo de registo,
 * que o professor escolhe em vez de escrever. Descrevem o que se observou — nunca um traço de
 * personalidade, nunca uma intenção, nunca uma consequência.
 *
 * O registo guarda as CHAVES escolhidas (`evidence_records.quick_phrases`, códigos do sistema e
 * nunca texto do professor) e, na descrição (cifrada), o texto final — o das frases, ou o que o
 * professor editou. As chaves são estáveis: viajam nas cópias e servem a minuta da comunicação.
 * Mudar o texto de uma frase nunca reescreve uma descrição já guardada.
 */
final class QuickPhraseLibrary
{
    /**
     * tipo → grupos → frases (chave → texto). Um grupo sem título (`label` null) é a lista simples
     * de um tipo que não precisa de grupos.
     *
     * @var array<string, list<array{key: string, label: string|null, phrases: array<string, string>}>>
     */
    public const array LIBRARY = [
        'behaviour_observation' => [
            ['key' => 'disruption', 'label' => 'Perturbação', 'phrases' => [
                'disruption.talked_during_explanation' => 'Conversou durante a explicação.',
                'disruption.interrupted_repeatedly' => 'Interrompeu repetidamente a aula.',
                'disruption.disturbed_classmates_work' => 'Perturbou o trabalho dos colegas.',
                'disruption.interrupted_classmate' => 'Interrompeu a intervenção de um colega.',
            ]],
            ['key' => 'guidance', 'label' => 'Cumprimento de orientações', 'phrases' => [
                'guidance.did_not_follow_instruction' => 'Não cumpriu a orientação dada.',
                'guidance.refused_task' => 'Recusou realizar a tarefa proposta.',
                'guidance.did_not_start_task' => 'Não iniciou a tarefa proposta.',
                'guidance.stopped_task' => 'Interrompeu a realização da tarefa.',
            ]],
            ['key' => 'peers', 'label' => 'Relação com os colegas', 'phrases' => [
                'peers.inappropriate_to_classmate' => 'Dirigiu-se de forma inadequada a um colega.',
                'peers.verbal_conflict' => 'Envolveu-se num conflito verbal.',
            ]],
            ['key' => 'devices', 'label' => 'Equipamentos', 'phrases' => [
                'devices.phone_without_permission' => 'Utilizou o telemóvel sem autorização.',
                'devices.computer_off_task' => 'Utilizou o computador para fins alheios à atividade proposta.',
            ]],
        ],
        'positive_behaviour' => [
            ['key' => 'positive', 'label' => null, 'phrases' => [
                'positive.helped_classmate' => 'Ajudou um colega.',
                'positive.cooperation' => 'Demonstrou espírito de cooperação.',
                'positive.helped_resolve_conflict' => 'Contribuiu para a resolução de um conflito.',
                'positive.responsibility' => 'Revelou sentido de responsabilidade.',
            ]],
        ],
        'engagement' => [
            ['key' => 'engagement', 'label' => null, 'phrases' => [
                'engagement.committed_to_task' => 'Revelou empenho na realização da tarefa.',
                'engagement.persisted' => 'Persistiu perante as dificuldades.',
                'engagement.worked_autonomously' => 'Trabalhou com autonomia.',
                'engagement.sought_to_improve' => 'Procurou melhorar o trabalho realizado.',
                'engagement.needed_encouragement' => 'Necessitou de incentivo para prosseguir.',
                'engagement.did_not_finish_task' => 'Não concluiu a tarefa proposta.',
            ]],
        ],
        'progress' => [
            ['key' => 'progress', 'label' => null, 'phrases' => [
                'progress.progress_on_task' => 'Revelou progressos na tarefa proposta.',
                'progress.applied_correctly' => 'Aplicou corretamente o que foi trabalhado.',
            ]],
        ],
        'difficulty' => [
            ['key' => 'difficulty', 'label' => null, 'phrases' => [
                'difficulty.difficulty_on_task' => 'Revelou dificuldade na tarefa proposta.',
                'difficulty.needed_support' => 'Necessitou de apoio para concluir a tarefa.',
            ]],
        ],
    ];

    public static function hasPhrases(EvidenceKind $kind): bool
    {
        return array_key_exists($kind->value, self::LIBRARY);
    }

    /**
     * @return array<string, string> chave → texto, pela ordem da biblioteca
     */
    public static function phrasesFor(EvidenceKind $kind): array
    {
        $phrases = [];

        foreach (self::LIBRARY[$kind->value] ?? [] as $group) {
            $phrases += $group['phrases'];
        }

        return $phrases;
    }

    /**
     * @return list<string>
     */
    public static function keysFor(EvidenceKind $kind): array
    {
        return array_keys(self::phrasesFor($kind));
    }

    public static function text(string $key): ?string
    {
        foreach (self::LIBRARY as $groups) {
            foreach ($groups as $group) {
                if (array_key_exists($key, $group['phrases'])) {
                    return $group['phrases'][$key];
                }
            }
        }

        return null;
    }

    /**
     * O texto das frases escolhidas, pela ordem em que vieram, separadas por um espaço —
     * a descrição de um registo em que o professor não escreveu nada.
     *
     * @param  list<string>  $keys
     */
    public static function compose(array $keys): string
    {
        return implode(' ', array_values(array_filter(array_map(fn (string $key): ?string => self::text($key), $keys))));
    }

    /**
     * A biblioteca para a página dos registos: por tipo, os grupos e as frases.
     *
     * @return array<string, list<array{key: string, label: string|null, phrases: list<array{key: string, text: string}>}>>
     */
    public static function toProps(): array
    {
        $props = [];

        foreach (self::LIBRARY as $kind => $groups) {
            $props[$kind] = array_map(fn (array $group): array => [
                'key' => $group['key'],
                'label' => $group['label'],
                'phrases' => array_map(
                    fn (string $key, string $text): array => ['key' => $key, 'text' => $text],
                    array_keys($group['phrases']),
                    array_values($group['phrases']),
                ),
            ], $groups);
        }

        return $props;
    }
}
