<?php

namespace App\Services\Classes;

use App\Models\AcademicYear;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Dashboard\DashboardContextFactory;
use App\Services\Dashboard\PendingWork;
use App\Services\Dashboard\TeacherDayAgenda;
use App\Support\Entitlements\Entitlements;
use Carbon\CarbonImmutable;

/**
 * «Agora nesta turma» (D2 5.3): as aulas de hoje e o trabalho por concluir de
 * UMA turma, na ficha da turma. Não calcula nada de novo — lê as mesmas fontes
 * do Painel (TeacherDayAgenda e PendingWork), com o contexto reduzido à turma.
 *
 * SÓ LEITURA e sem nomes de alunos: a ficha pode estar a ser projetada.
 */
final class ClassRightNow
{
    private const CORRECTIONS_SHOWN = 3;

    public function __construct(
        private readonly DashboardContextFactory $contextFactory,
        private readonly TeacherDayAgenda $agenda,
        private readonly PendingWork $pendingWork,
        private readonly Entitlements $entitlements,
    ) {}

    /**
     * NULL quando não há o que dizer a quem olha: turma arquivada, turma que
     * não leciona ou em que só observa, e turma de um ano letivo diferente do
     * escolhido na barra superior — as Aulas abrem no ano escolhido, e as
     * ligações levariam a uma semana vazia.
     *
     * @return array<string, mixed>|null
     */
    public function for(SchoolClass $class, User $teacher, ?AcademicYear $selectedYear, ?CarbonImmutable $now = null): ?array
    {
        if ($class->isArchived() || $selectedYear?->getKey() !== $class->academic_year_id) {
            return null;
        }

        $context = $this->contextFactory->for($teacher, $now, $class->academicYear, $class);

        if ($context->writableClassIds() === []) {
            return null;
        }

        $lessons = [];
        $groupLabels = $class->classGroups()->pluck('label', 'id');

        foreach ($this->agenda->for($context)['items'] as $item) {
            if ($item['kind'] !== 'lesson') {
                continue;
            }

            $lessons[] = [
                // T1 e T2 à mesma hora, ainda por abrir, chegam com a mesma chave da agenda.
                'key' => $item['key'].'-'.count($lessons),
                'group_label' => $item['class_group_id'] === null ? null : $groupLabels->get($item['class_group_id']),
                'start_time' => $item['start_time'],
                'end_time' => $item['end_time'],
                'number' => $item['lesson']['number'] ?? null,
                'outcome_label' => $item['lesson']['outcome_label'] ?? null,
                'state' => $item['state'],
                'opened' => $item['lesson'] !== null,
                'href' => $item['href'],
            ];
        }

        $work = $this->pendingWork->teachingWork($context);

        // As aulas de hoje já estão na lista acima: não se contam duas vezes.
        $earlier = array_filter(
            $work['summaries']['recent'] ?? [],
            fn (array $lesson): bool => $lesson['date'] !== $context->today(),
        );
        $summariesMissing = count($earlier) + $work['summaries']['older_count'];

        $corrections = $work['corrections']['items'];
        $classifications = $this->entitlements->canRead('results') ? ($work['classifications'][0] ?? null) : null;

        return [
            'lessons' => $lessons,
            'summaries' => $summariesMissing === 0 || $work['oldest_missing'] === null ? null : [
                'count' => $summariesMissing,
                'href' => route('lessons.index', [
                    'view' => 'semana',
                    'week' => $work['oldest_missing']->startOfWeek(CarbonImmutable::MONDAY)->toDateString(),
                    'summary' => 'sem',
                ]),
            ],
            'corrections' => array_map(fn (array $item): array => [
                'ulid' => $item['ulid'],
                'title' => $item['title'],
                'pending_students' => $item['pending_students'],
                'href' => $item['href'],
            ], array_slice($corrections, 0, self::CORRECTIONS_SHOWN)),
            'more_corrections' => max(0, count($corrections) - self::CORRECTIONS_SHOWN),
            'classifications' => $classifications === null ? null : [
                'proposed' => $classifications['proposed'],
                'confirmed' => $classifications['confirmed'],
                'href' => $classifications['href'],
            ],
        ];
    }
}
