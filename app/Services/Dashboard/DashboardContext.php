<?php

namespace App\Services\Dashboard;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Calendar\CollaborationCalendarItems;
use App\Services\Evidence\Followup\AssessmentPeriodTimeline;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Tudo o que as leituras do Painel do Professor partilham, resolvido UMA vez
 * por pedido (DashboardContextFactory) e passado a cada serviço: o professor,
 * o ano letivo ESCOLHIDO (o do chip da barra superior; o em curso por omissão), o «agora» em Lisboa, as turmas que ele leciona neste
 * ano e ainda não arquivou, os tons de identidade, o período em curso e os
 * módulos que a organização pode ao menos consultar.
 *
 * É um valor, não um serviço: nenhuma consulta corre aqui dentro. Quem precisa
 * de dados pede-os aos serviços com este contexto na mão, e assim um painel
 * com oito turmas não repete oito vezes a pergunta «que turmas são as tuas».
 */
final class DashboardContext
{
    public const TIMEZONE = 'Europe/Lisbon';

    /**
     * @param  EloquentCollection<int, SchoolClass>  $classes  as turmas do professor neste ano, não arquivadas, com `subject` carregado
     * @param  array<int, string>  $tones  class_id => valor de ClassIdentityTone, só para as turmas acima
     * @param  array<int, list<array{starts_at: CarbonImmutable, ends_at: CarbonImmutable, slot_id: int, class_group_id: int|null}>>  $weekOccurrences  class_id => ocorrências do horário na semana de hoje (segunda a domingo); vazio sem o módulo `lessons`
     */
    public function __construct(
        public readonly User $teacher,
        public readonly ?AcademicYear $academicYear,
        public readonly CarbonImmutable $now,
        public readonly EloquentCollection $classes,
        public readonly array $tones,
        public readonly AssessmentPeriodTimeline $timeline,
        public readonly ?AcademicPeriod $currentPeriod,
        public readonly bool $hasLessons,
        public readonly bool $hasCalendar,
        public readonly bool $hasAssessments,
        public readonly bool $hasRecords,
        public readonly bool $hasInterventions,
        public readonly bool $hasSelfAssessments,
        public readonly array $weekOccurrences,
        public readonly ?AcademicYear $currentAcademicYear = null,
        /** O módulo `accompaniment` está legível: o Painel acrescenta a ligação à «Visão geral» e mostra os apoios mesmo sem aulas (E13, incremento E). */
        public readonly bool $hasAccompaniment = false,
        /** A capacidade `collaboration` está legível: a semana e «a aproximar-se» mostram os pedidos com dia (E14-4, derivados). */
        public readonly bool $hasCollaboration = false,
    ) {}

    /** @var array<string, mixed> */
    private array $memo = [];

    /**
     * Guarda uma leitura cara durante a vida deste contexto, para dois blocos
     * que precisam da mesma semana (aulas, sessões) a pedirem uma só vez —
     * mesmo quando o contentor lhes entrega instâncias diferentes do serviço.
     */
    public function remember(string $key, callable $load): mixed
    {
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $load();
        }

        return $this->memo[$key];
    }

    /**
     * Os pedidos de colaboração com dia (E14-4, derivados) que a semana e «a aproximar-se»
     * mostram: UMA leitura para os dois blocos, sobre o intervalo que cobre os dois.
     *
     * @return list<array{ulid: string, date: string, starts_at: string|null, ends_at: string|null, role: 'commitment'|'own', basis: 'moment'|'due', label: string, href: string}>
     */
    public function collaborationItems(CollaborationCalendarItems $items): array
    {
        return $this->remember('collaboration_items', function () use ($items): array {
            $tomorrow = $this->startOfToday()->addDay();
            $from = $this->weekStart()->min($tomorrow);
            $to = $this->weekEnd()->startOfDay()->max($tomorrow->addDays(UpcomingEvents::HORIZON_DAYS - 1));

            return $items->between($this->teacher, $from->toDateString(), $to->toDateString());
        });
    }

    /** O ano escolhido não é o ano em curso da organização (a faixa do Painel avisa e oferece o regresso). */
    public function viewsOtherYear(): bool
    {
        return $this->academicYear !== null
            && $this->currentAcademicYear !== null
            && ! $this->academicYear->is($this->currentAcademicYear);
    }

    /**
     * Se os blocos que são sobre HOJE (a régua do dia, as aulas da semana)
     * fazem sentido neste ano: o ano em curso sempre (como era), e outro ano
     * só se hoje cair dentro das suas datas. Assim as aulas de um ano passado
     * nunca aparecem como se fossem de hoje.
     */
    public function appliesToToday(): bool
    {
        return self::yearAppliesToToday($this->academicYear, $this->currentAcademicYear, $this->now);
    }

    /** A regra de appliesToToday(), também para quem ainda não tem o contexto (a fábrica decide com ela se projeta o horário). */
    public static function yearAppliesToToday(?AcademicYear $year, ?AcademicYear $current, CarbonImmutable $now): bool
    {
        if ($year === null) {
            return false;
        }

        if ($current === null || $year->is($current)) {
            return true;
        }

        $today = $now->toDateString();

        return $year->starts_on->toDateString() <= $today && $year->ends_on->toDateString() >= $today;
    }

    /**
     * Os apoios do acompanhamento fazem parte do dia: o módulo está legível e
     * hoje cabe no contexto (o ano escolhido contém hoje, ou ainda não há ano —
     * os apoios são do horário pessoal e não dependem dele).
     */
    public function showsSupportsToday(): bool
    {
        return $this->hasAccompaniment && ($this->academicYear === null || $this->appliesToToday());
    }

    public function today(): string
    {
        return $this->now->toDateString();
    }

    public function startOfToday(): CarbonImmutable
    {
        return $this->now->startOfDay();
    }

    public function endOfToday(): CarbonImmutable
    {
        return $this->now->endOfDay();
    }

    /** A segunda-feira da semana de hoje, às 00:00 de Lisboa. */
    public function weekStart(): CarbonImmutable
    {
        return $this->now->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();
    }

    /** O domingo da semana de hoje, às 23:59:59 de Lisboa. */
    public function weekEnd(): CarbonImmutable
    {
        return $this->weekStart()->addDays(6)->endOfDay();
    }

    /** @return list<int> */
    public function classIds(): array
    {
        return array_values($this->classes->map(fn (SchoolClass $class): int => (int) $class->getKey())->all());
    }

    /**
     * As turmas onde o professor ALTERA dados: o trabalho por fazer só conta estas (uma turma que
     * só observa não lhe dá tarefas), enquanto os cartões continuam a listar todas para consulta.
     *
     * @return list<int>
     */
    public function writableClassIds(): array
    {
        return array_values($this->classes
            ->filter(fn (SchoolClass $class): bool => (bool) ($class->getAttribute('writable') ?? true))
            ->map(fn (SchoolClass $class): int => (int) $class->getKey())
            ->all());
    }

    /**
     * O papel do professor na turma: `owner` (titular), `co_teacher` (cotitular) ou `observer`
     * (observador). Vem da consulta das turmas (subconsulta), nunca de uma consulta por turma; sem
     * ele (uma turma montada à mão), deduz-se do atributo `writable`.
     *
     * @return 'owner'|'co_teacher'|'observer'
     */
    public function roleIn(SchoolClass $class): string
    {
        $role = $class->getAttribute('teacher_role');

        if ($role === 'owner' || $role === 'co_teacher' || $role === 'observer') {
            return $role;
        }

        return (bool) ($class->getAttribute('writable') ?? true) ? 'owner' : 'observer';
    }

    public function classById(int $id): ?SchoolClass
    {
        /** @var SchoolClass|null $class */
        $class = $this->classes->first(fn (SchoolClass $class): bool => (int) $class->getKey() === $id);

        return $class;
    }

    public function tone(int $classId): ?string
    {
        return $this->tones[$classId] ?? null;
    }

    public function hasClasses(): bool
    {
        return $this->classes->isNotEmpty();
    }

    /**
     * A turma como o painel a nomeia em todo o lado — um só formato, para a
     * régua, a fila, os cartões e o «arrumado» não divergirem.
     *
     * @return array{ulid: string, label: string, subject: string|null, tone: string|null}
     */
    public function classSummary(SchoolClass $class): array
    {
        return [
            'ulid' => $class->ulid,
            'label' => $class->label,
            'subject' => $class->subject?->name,
            'tone' => $this->tone((int) $class->getKey()),
        ];
    }
}
