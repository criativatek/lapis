<?php

namespace App\Models;

/**
 * The kinds of logbook entry (§14). Behaviour and academic classification stay
 * separate (§14.3) — none of these ever enters the calculation.
 */
enum EvidenceKind: string
{
    case Homework = 'homework';
    case Incident = 'incident';
    case PositiveBehaviour = 'positive_behaviour';
    case Participation = 'participation';
    case Progress = 'progress';
    case Difficulty = 'difficulty';
    case Support = 'support';
    case Contact = 'contact';
    case Activity = 'activity';
    case Note = 'note';
    case Lateness = 'lateness';
    case MissingMaterial = 'missing_material';
    // Fase 1 dos registos — nenhum dos três conta para os alertas (RecordFollowupCategory).
    case BehaviourObservation = 'behaviour_observation';
    case Engagement = 'engagement';
    case EquipmentUnavailable = 'equipment_unavailable';

    /** Fase 1 (esquema 57): os tipos que só esta versão sabe ler. */
    public function isPhaseOne(): bool
    {
        return in_array($this, [self::BehaviourObservation, self::Engagement, self::EquipmentUnavailable], true);
    }

    /**
     * Os tipos que se oferecem (formulários e filtros): com a Fase 1 desligada — passo A da
     * publicação em dois passos, `lapis.records_phase_one_enabled` —, sem os três tipos novos.
     *
     * @return list<self>
     */
    public static function offeredCases(): array
    {
        if ((bool) config('lapis.records_phase_one_enabled', false)) {
            return self::cases();
        }

        return array_values(array_filter(self::cases(), fn (self $kind): bool => ! $kind->isPhaseOne()));
    }

    public function label(): string
    {
        return match ($this) {
            self::Homework => __('Trabalho de casa'),
            self::Incident => __('Ocorrência disciplinar'),
            self::PositiveBehaviour => __('Comportamento meritório'),
            self::Participation => __('Participação'),
            self::Progress => __('Progresso'),
            self::Difficulty => __('Dificuldade'),
            self::Support => __('Apoio'),
            self::Contact => __('Contacto'),
            self::Activity => __('Atividade'),
            self::Note => __('Observação'),
            self::Lateness => __('Atraso'),
            self::MissingMaterial => __('Falta de material'),
            self::BehaviourObservation => __('Observação comportamental'),
            self::Engagement => __('Empenho'),
            self::EquipmentUnavailable => __('Equipamento indisponível'),
        };
    }

    /**
     * O QUE UMA CÓPIA (E A BASE DE DADOS) ACEITA SEM DESCRIÇÃO — a regra larga, nunca mais estreita
     * do que já foi. homework/participation/incident sempre puderam ficar vazios (situação, nível,
     * gravidade); desde a Fase 1 (Q2) também o atraso, a falta de material e o comportamento
     * meritório. O que o FORMULÁRIO exige é `descriptionOptionalOnEntry()`, que pode ser mais
     * exigente (a ocorrência disciplinar formal): um registo antigo sem descrição restaura sempre.
     */
    public function allowsEmptyDescription(): bool
    {
        return match ($this) {
            self::Homework, self::Participation, self::Incident,
            self::Lateness, self::MissingMaterial, self::PositiveBehaviour,
            self::BehaviourObservation, self::Engagement, self::EquipmentUnavailable => true,
            default => false,
        };
    }

    /**
     * Q2 — QUANDO O PROFESSOR NÃO PRECISA DE ESCREVER. O tipo (e o estado, o nível) já diz o que
     * aconteceu: um atraso, uma falta de material, um TPC, uma participação, um comportamento
     * meritório. Escrever só quando quer acrescentar alguma coisa.
     *
     * Continuam a exigir texto a observação genérica, a atividade e a ocorrência disciplinar
     * formal — esta última passa a exigi-lo no formulário (decisão do responsável), mas um registo
     * antigo sem descrição continua válido e restaura (`allowsEmptyDescription`). Progresso e
     * dificuldade precisam de dizer o quê — por texto ou, desde a Fase 1, por uma frase rápida
     * (a regra do formulário, no EvidenceController). Os três tipos da Fase 1 (observação
     * comportamental, empenho, equipamento indisponível) dizem-no pelas frases, pelos materiais
     * e pelo motivo.
     */
    public function descriptionOptionalOnEntry(): bool
    {
        return match ($this) {
            self::Homework, self::Participation, self::Lateness,
            self::MissingMaterial, self::PositiveBehaviour,
            self::BehaviourObservation, self::Engagement, self::EquipmentUnavailable => true,
            default => false,
        };
    }

    /**
     * The internal category the teacher never picks directly — always
     * derived from the kind, never stored (EvidenceInternalGroup). No
     * `default` arm: a new case added here without a group below throws
     * immediately, in tests before it ever reaches production.
     */
    public function group(): EvidenceInternalGroup
    {
        return match ($this) {
            self::Homework, self::Participation, self::Progress, self::Difficulty, self::Engagement => EvidenceInternalGroup::Learning,
            // A observação comportamental fica no comportamento mas NUNCA é disciplinar (essa é a
            // `Incident`, com gravidade). O equipamento indisponível fica junto da falta de
            // material, sem ser um incumprimento: não é imputável ao aluno.
            self::Incident, self::PositiveBehaviour, self::Lateness, self::MissingMaterial,
            self::BehaviourObservation, self::EquipmentUnavailable => EvidenceInternalGroup::BehaviorAttitudes,
            self::Support, self::Contact, self::Activity, self::Note => EvidenceInternalGroup::FollowUp,
        };
    }

    /**
     * Os tipos que guardam os materiais de uma situação (evidence_record_materials).
     */
    public function carriesMaterials(): bool
    {
        return $this === self::MissingMaterial || $this === self::EquipmentUnavailable;
    }
}
