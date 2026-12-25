<?php

namespace App\Services\HigherEducation\StudentList;

use App\Services\HigherEducation\StudentList\Internal\ClassificationIndex;
use App\Services\HigherEducation\StudentList\Internal\KnownStudent;
use App\Services\HigherEducation\StudentList\Internal\ListEntry;

/**
 * Classifica (pré-visualização) as linhas de uma lista colada face aos
 * estudantes já inscritos e às fichas da mesma instituição. Puro e
 * determinístico: não consulta nem grava na base de dados.
 *
 * Regras que nunca se quebram: só se associa a uma ficha quando o número E o
 * nome coincidem (e mesmo assim com confirmação); um conflito nunca cria
 * ficha; nenhuma linha desaparece; uma ficha é usada, no máximo, por uma linha.
 */
final class StudentListClassifier
{
    /** Os mesmos limites da inscrição individual (StoreStudentRequest): o lote nunca aceita o que a ficha recusaria. */
    public const MAX_NAME_LENGTH = 120;

    public const MAX_NUMBER_LENGTH = 30;

    public function __construct(
        private readonly StudentListNormalizer $normalizer = new StudentListNormalizer,
    ) {}

    /**
     * @param  list<EnrolledStudent>  $enrolledStudents  Já inscritos nesta unidade curricular.
     * @param  list<ExistingStudentRecord>  $existingRecords  Fichas da MESMA instituição (nunca de outras).
     * @param  array<int, RowDecision>  $decisions  Decisões do docente, por número de linha.
     * @param  list<string>  $unavailableNumbers  Números de fichas que o docente não pode usar; sem nomes, de propósito.
     */
    public function classify(
        ParsedStudentList $list,
        array $enrolledStudents,
        array $existingRecords,
        array $decisions = [],
        array $unavailableNumbers = [],
    ): ClassificationResult {
        $unavailable = [];
        foreach ($unavailableNumbers as $unavailableNumber) {
            $key = $this->normalizer->numberKey($unavailableNumber);
            if ($key !== '') {
                $unavailable[$key] = true;
            }
        }

        $entries = $this->buildEntries($list);
        $enrolled = array_map(fn (EnrolledStudent $student): KnownStudent => $this->known(
            new RowMatch('enrolled', $student->reference, $student->name, $this->nullIfEmpty($student->number)),
        ), $enrolledStudents);
        $records = array_map(fn (ExistingStudentRecord $record): KnownStudent => $this->known(
            new RowMatch('record', $record->reference, $record->name, $this->nullIfEmpty($record->number)),
        ), $existingRecords);

        $index = new ClassificationIndex($entries, $enrolled, $records, $this->normalizer);
        $rows = [];
        foreach ($entries as $entry) {
            $rows[] = $this->classifyEntry($entry, $index, $decisions[$entry->lineNumber] ?? null, isset($unavailable[$entry->numberKey]));
        }
        $rows = $this->hintAtHomonymRecords($this->oneLinePerRecord($rows), $index);

        $counts = [];
        foreach (RowCategory::cases() as $category) {
            $counts[$category->value] = 0;
        }
        $toEnroll = 0;
        $pending = 0;
        foreach ($rows as $row) {
            $counts[$row->category->value]++;
            $toEnroll += $row->countsToEnroll() ? 1 : 0;
            $pending += $row->needsDecision() ? 1 : 0;
        }

        return new ClassificationResult($rows, $counts, $toEnroll, $pending);
    }

    /** @return list<ListEntry> */
    private function buildEntries(ParsedStudentList $list): array
    {
        $entries = [];
        foreach ($list->rows as $row) {
            $name = $list->nameOf($row);
            $number = $list->numberOf($row);
            $invalidReason = match (true) {
                $name === '' => $this->message('Linha inválida: falta o nome.'),
                $this->normalizer->isEmail($name) => $this->message('Linha inválida: o nome parece um endereço de correio eletrónico.'),
                $this->normalizer->isEmail($number) => $this->message('Linha inválida: o número parece um endereço de correio eletrónico.'),
                mb_strlen($name) > self::MAX_NAME_LENGTH => $this->message('Linha inválida: o nome tem mais de :max caracteres.', ['max' => self::MAX_NAME_LENGTH]),
                mb_strlen($number) > self::MAX_NUMBER_LENGTH => $this->message('Linha inválida: o número tem mais de :max caracteres.', ['max' => self::MAX_NUMBER_LENGTH]),
                default => null,
            };
            $entries[] = new ListEntry(
                $row->lineNumber,
                $name,
                $number,
                $this->normalizer->nameKey($name),
                $this->normalizer->numberKey($number),
                $invalidReason,
            );
        }

        return $entries;
    }

    private function known(RowMatch $match): KnownStudent
    {
        return new KnownStudent($match, $this->normalizer->nameKey($match->name), $this->normalizer->numberKey($match->number));
    }

    private function classifyEntry(ListEntry $entry, ClassificationIndex $index, ?RowDecision $decision, bool $numberIsAlsoUnavailable): ClassifiedRow
    {
        $number = $entry->number === '' ? null : $entry->number;

        if (! $entry->isValid()) {
            return new ClassifiedRow($entry->lineNumber, $entry->name, $number, RowCategory::Invalid, (string) $entry->invalidReason, EnrollmentAction::None);
        }

        $warnings = $entry->hasNumber() ? $this->similarNumberWarnings($entry, $index) : [];

        [$category, $reason, $related, $match] = $entry->hasNumber()
            ? $this->classifyNumbered($entry, $index)
            : $this->classifyUnnumbered($entry, $index);

        // De uma ficha que o docente não pode usar só se diz que existe.
        if ($numberIsAlsoUnavailable && ! in_array($category, [RowCategory::AlreadyEnrolled, RowCategory::Repetition], true)) {
            $warnings = [__('Existe outra ficha com o número :number.', ['number' => $entry->number]), ...$warnings];
        }
        if ($match?->isRecord() === true && in_array($category, [RowCategory::AssociationPending, RowCategory::Conflict], true)) {
            $warnings = [...$this->sharedNumberWarnings($entry, $index, $category), ...$warnings];
        }

        $action = $this->resolveAction($category, $match, $decision);

        // Sem escolha explícita não se cria uma ficha que pode repetir a de quem o docente não pode usar.
        $requiresNewRecordChoice = $numberIsAlsoUnavailable && $action === EnrollmentAction::CreateStudent
            && in_array($category, [RowCategory::New, RowCategory::HomonymNew], true);
        if ($requiresNewRecordChoice) {
            $reason .= ' '.__('Para criar a ficha nova, escolha-o nesta linha; por decidir, não é inscrito.');
            if ($decision?->isOtherPerson !== true || $decision->isAmbiguous()) {
                $action = EnrollmentAction::PendingDecision;
            }
        }

        return new ClassifiedRow(
            $entry->lineNumber,
            $entry->name,
            $number,
            $category,
            $reason,
            $action,
            $related,
            $match,
            $warnings,
            // Uma ficha que o docente não pode usar nunca se associa: não torna ambíguas as que pode.
            $category === RowCategory::AssociationPending && $this->isTheOnlyRecordWithThisNumber($entry, $index),
            requiresNewRecordChoice: $requiresNewRecordChoice,
        );
    }

    /**
     * Inequívoca: o número identifica UMA só ficha da instituição, seja qual for o nome dos outros. A categoria
     * AssociationPending já garante que essa ficha tem o mesmo nome; se o número estiver partilhado por duas
     * fichas (mesmo nome ou nomes diferentes), continua pendente, mas só com decisão linha a linha.
     */
    private function isTheOnlyRecordWithThisNumber(ListEntry $entry, ClassificationIndex $index): bool
    {
        $records = array_filter(
            $index->knownByNumber[$entry->numberKey] ?? [],
            static fn (KnownStudent $known): bool => $known->match->isRecord(),
        );

        return count($records) === 1;
    }

    /**
     * O número da linha é de mais do que uma ficha: a docente tem de o saber, porque o ecrã só
     * mostra uma e ainda não deixa escolher qual.
     *
     * @return list<string>
     */
    private function sharedNumberWarnings(ListEntry $entry, ClassificationIndex $index, RowCategory $category): array
    {
        $names = array_values(array_map(
            static fn (KnownStudent $known): string => '«'.$known->match->name.'»',
            array_filter($index->knownByNumber[$entry->numberKey] ?? [], static fn (KnownStudent $known): bool => $known->match->isRecord()),
        ));
        if (count($names) < 2) {
            return [];
        }

        $warning = __('Há :count fichas com o número :number: :names.', ['count' => count($names), 'number' => $entry->number, 'names' => implode(', ', $names)]);
        if ($category === RowCategory::AssociationPending) {
            $warning .= ' '.__('A associação usa uma das que têm este nome; ainda não é possível escolher aqui qual.');
        }

        return [$warning];
    }

    /**
     * Duas linhas podem apontar para a mesma ficha (número e nome numa, só o nome noutra). Uma delas
     * representa o estudante: a que tem o mesmo número e nome; sem essa, a que a docente associou;
     * sem essa, a primeira que não se declarou «o mesmo». As outras podem declarar-se o mesmo estudante
     * dessa linha, e só ficam com a ficha existente disponível se essa linha criar uma ficha nova.
     *
     * @param  list<ClassifiedRow>  $rows
     * @return list<ClassifiedRow>
     */
    private function oneLinePerRecord(array $rows): array
    {
        $groups = [];
        foreach ($rows as $position => $row) {
            $reference = $row->match?->isRecord() === true ? $row->match->reference : null;
            if ($reference !== null && in_array($row->category, [RowCategory::AssociationPending, RowCategory::PossibleDuplicate], true)) {
                $groups[$reference][$position] = $row;
            }
        }

        foreach ($groups as $group) {
            $owner = count($group) > 1 ? $this->recordOwner($group) : null;
            if ($owner === null) {
                continue;
            }

            foreach ($group as $position => $row) {
                $rows[$position] = $row === $owner
                    ? $this->asOwner($row, array_values(array_map(
                        static fn (ClassifiedRow $other): int => $other->lineNumber,
                        array_filter($group, static fn (ClassifiedRow $other): bool => $other !== $owner),
                    )))
                    : $this->asSecondary($row, $owner);
            }
        }

        return array_values($rows);
    }

    /** @param  array<int, ClassifiedRow>  $group */
    private function recordOwner(array $group): ?ClassifiedRow
    {
        foreach ($group as $row) {
            if ($row->category === RowCategory::AssociationPending) {
                return $row;
            }
        }
        foreach ($group as $row) {
            if ($row->action === EnrollmentAction::AssociateExisting) {
                return $row;
            }
        }
        // «Nada a fazer» num possível duplicado de uma ficha é «é o mesmo»: não representa ninguém.
        foreach ($group as $row) {
            if ($row->action !== EnrollmentAction::None) {
                return $row;
            }
        }

        return null;
    }

    /** @param  list<int>  $others */
    private function asOwner(ClassifiedRow $row, array $others): ClassifiedRow
    {
        $who = $row->action === EnrollmentAction::CreateStudent ? __('só uma linha a pode usar') : __('só esta linha a pode usar');
        $warning = count($others) === 1
            ? __('A linha :lines aponta para a mesma ficha: :who.', ['lines' => $others[0], 'who' => $who])
            : __('As linhas :lines apontam para a mesma ficha: :who.', ['lines' => $this->lineList($others), 'who' => $who]);

        return new ClassifiedRow(
            $row->lineNumber, $row->name, $row->number, $row->category, $row->reason, $row->action,
            $row->relatedLines, $row->match, [...$row->warnings, $warning], $row->unambiguousAssociation,
        );
    }

    private function asSecondary(ClassifiedRow $row, ClassifiedRow $owner): ClassifiedRow
    {
        $replace = ['line' => $owner->lineNumber, 'name' => (string) $row->match?->name];
        $ownerCreates = $owner->action === EnrollmentAction::CreateStudent;
        if ($ownerCreates) {
            $reason = __('Possível repetição da linha :line, que cria uma ficha nova: se for o mesmo estudante, indique-o e essa ficha serve as duas linhas. A ficha «:name» continua disponível para esta.', $replace);
        } else {
            $reason = __('Possível repetição da linha :line: as duas apontam para a ficha «:name», que só a linha :line pode usar. Indique se é o mesmo estudante ou outra pessoa.', $replace);
            if ($owner->category !== RowCategory::AssociationPending) {
                $reason .= ' '.__('Se a ficha for desta linha, indique primeiro na linha :line que é outra pessoa.', $replace);
            }
        }

        return new ClassifiedRow(
            $row->lineNumber, $row->name, $row->number, $row->category, $reason,
            $row->action === EnrollmentAction::AssociateExisting ? EnrollmentAction::PendingDecision : $row->action,
            [$owner->lineNumber], $row->match, $row->warnings, false, $owner->lineNumber, $ownerCreates,
        );
    }

    /**
     * Uma linha sem número cujo nome é de várias fichas: diz-se que há outra, sem mostrar mais dados.
     *
     * @param  list<ClassifiedRow>  $rows
     * @return list<ClassifiedRow>
     */
    private function hintAtHomonymRecords(array $rows, ClassificationIndex $index): array
    {
        return array_map(function (ClassifiedRow $row) use ($index): ClassifiedRow {
            if ($row->number !== null || $row->category !== RowCategory::PossibleDuplicate || $row->match?->isRecord() !== true) {
                return $row;
            }

            $records = array_filter(
                $index->knownByName[$this->normalizer->nameKey($row->name)] ?? [],
                static fn (KnownStudent $known): bool => $known->match->isRecord(),
            );
            if (count($records) < 2) {
                return $row;
            }

            return new ClassifiedRow(
                $row->lineNumber, $row->name, $row->number, $row->category,
                $row->reason.' '.__('Há outra ficha com o mesmo nome: para as distinguir, acrescente os números à lista.'),
                $row->action, $row->relatedLines, $row->match, $row->warnings, $row->unambiguousAssociation,
                $row->sameRecordAsLine, $row->mayUseRecord,
            );
        }, $rows);
    }

    /**
     * «2», «2 e 3», «2, 3 e 5»: a mesma regra do ecrã.
     *
     * @param  list<int>  $lines
     */
    private function lineList(array $lines): string
    {
        $last = (string) array_pop($lines);

        return $lines === [] ? $last : implode(', ', $lines).' e '.$last;
    }

    /** @return array{0: RowCategory, 1: string, 2: list<int>, 3: RowMatch|null} */
    private function classifyNumbered(ListEntry $entry, ClassificationIndex $index): array
    {
        $group = $index->entriesByNumber[$entry->numberKey];
        $groupNames = array_unique(array_map(static fn (ListEntry $other): string => $other->nameKey, $group));
        $groupLines = array_map(static fn (ListEntry $other): int => $other->lineNumber, $group);

        if (count($groupNames) > 1) {
            return [
                RowCategory::Conflict,
                __('Conflito: o número :number aparece com nomes diferentes (linhas :lines).', ['number' => $entry->number, 'lines' => implode(', ', $groupLines)]),
                array_values(array_filter($groupLines, static fn (int $line): bool => $line !== $entry->lineNumber)),
                null,
            ];
        }

        if ($group[0]->lineNumber !== $entry->lineNumber) {
            return [RowCategory::Repetition, __('Repetição da linha :line.', ['line' => $group[0]->lineNumber]), [$group[0]->lineNumber], null];
        }

        $enrolledSameNumber = $this->preferSameName($index->knownByNumber[$entry->numberKey] ?? [], $entry, 'enrolled');
        if ($enrolledSameNumber !== null) {
            return $enrolledSameNumber->nameKey === $entry->nameKey
                ? [RowCategory::AlreadyEnrolled, __('Já inscrito nesta unidade curricular.'), [], $enrolledSameNumber->match]
                : [RowCategory::Conflict, __('Conflito: o número :number pertence a «:name», já inscrito nesta unidade curricular.', ['number' => $entry->number, 'name' => $enrolledSameNumber->match->name]), [], $enrolledSameNumber->match];
        }

        $recordSameNumber = $this->preferSameName($index->knownByNumber[$entry->numberKey] ?? [], $entry, 'record');
        if ($recordSameNumber !== null) {
            return $recordSameNumber->nameKey === $entry->nameKey
                ? [RowCategory::AssociationPending, __('Ficha sua nesta instituição com o mesmo número e nome: confirme a associação.'), [], $recordSameNumber->match]
                : [RowCategory::Conflict, __('Conflito: o número :number pertence à ficha «:name».', ['number' => $entry->number, 'name' => $recordSameNumber->match->name]), [], $recordSameNumber->match];
        }

        // Número novo. Mesmo nome sem número noutro lado: não dá para saber se é a mesma pessoa.
        $sameName = $index->knownByName[$entry->nameKey] ?? [];
        foreach ($sameName as $known) {
            if (! $known->hasNumber()) {
                return [
                    RowCategory::PossibleDuplicate,
                    __('Possível duplicado de «:name», registado sem número: reveja antes de inscrever.', ['name' => $known->match->name]),
                    [],
                    $known->match,
                ];
            }
        }
        if ($sameName !== []) {
            return [
                RowCategory::HomonymNew,
                __('Nova inscrição (homónimo: há «:name» com o número :number).', ['name' => $sameName[0]->match->name, 'number' => (string) $sameName[0]->match->number]),
                [],
                $sameName[0]->match,
            ];
        }

        $homonymLines = [];
        foreach ($index->entriesByName[$entry->nameKey] ?? [] as $other) {
            if ($other->lineNumber !== $entry->lineNumber && $other->hasNumber() && $other->numberKey !== $entry->numberKey) {
                $homonymLines[] = $other->lineNumber;
            }
        }
        if ($homonymLines !== []) {
            return [
                RowCategory::HomonymNew,
                __('Nova inscrição (homónimo da linha :lines, com outro número).', ['lines' => implode(', ', $homonymLines)]),
                $homonymLines,
                null,
            ];
        }

        return [RowCategory::New, __('Nova inscrição.'), [], null];
    }

    /** @return array{0: RowCategory, 1: string, 2: list<int>, 3: RowMatch|null} */
    private function classifyUnnumbered(ListEntry $entry, ClassificationIndex $index): array
    {
        $sameName = $index->knownByName[$entry->nameKey] ?? [];
        foreach (['enrolled', 'record'] as $source) {
            foreach ($sameName as $known) {
                if ($known->match->source !== $source) {
                    continue;
                }

                return [
                    RowCategory::PossibleDuplicate,
                    $source === 'enrolled'
                        ? __('Possível duplicado de «:name», já inscrito: esta linha não tem número para o confirmar. Reveja antes de inscrever.', ['name' => $known->match->name])
                        : __('Possível duplicado da ficha «:name»: esta linha não tem número para o confirmar. Reveja antes de inscrever.', ['name' => $known->match->name]),
                    [],
                    $known->match,
                ];
            }
        }

        $lines = [];
        foreach ($index->entriesByName[$entry->nameKey] ?? [] as $other) {
            // Com número: qualquer posição. Sem número: só as anteriores, para a primeira não ficar também em revisão.
            if ($other->lineNumber !== $entry->lineNumber && ($other->hasNumber() || $other->lineNumber < $entry->lineNumber)) {
                $lines[] = $other->lineNumber;
            }
        }
        if ($lines !== []) {
            return [RowCategory::PossibleDuplicate, __('Possível duplicado da linha :lines: esta linha não tem número para o confirmar. Reveja antes de inscrever.', ['lines' => implode(', ', $lines)]), $lines, null];
        }

        return [RowCategory::New, __('Nova inscrição, sem número.'), [], null];
    }

    /**
     * Entre os conhecidos com o mesmo número e da origem pedida, prefere o de
     * nome igual; senão o primeiro.
     *
     * @param  list<KnownStudent>  $sameNumber
     */
    private function preferSameName(array $sameNumber, ListEntry $entry, string $source): ?KnownStudent
    {
        $first = null;
        foreach ($sameNumber as $candidate) {
            if ($candidate->match->source !== $source) {
                continue;
            }
            if ($candidate->nameKey === $entry->nameKey) {
                return $candidate;
            }
            $first ??= $candidate;
        }

        return $first;
    }

    /**
     * «012» ≈ «12»: nunca se fundem, mas fica o aviso.
     *
     * @return list<string>
     */
    private function similarNumberWarnings(ListEntry $entry, ClassificationIndex $index): array
    {
        $core = $this->normalizer->numberCore($entry->numberKey);
        $warnings = [];

        foreach ($index->knownByCore[$core] ?? [] as $known) {
            if ($known->numberKey !== $entry->numberKey) {
                $where = $known->match->isRecord()
                    ? __('ficha «:name»', ['name' => $known->match->name])
                    : __('inscrito «:name»', ['name' => $known->match->name]);
                $warnings[] = $this->similarWarning($entry, (string) $known->match->number, $where);
            }
        }
        foreach ($index->entriesByCore[$core] ?? [] as $other) {
            if ($other->numberKey !== $entry->numberKey) {
                $warnings[] = $this->similarWarning($entry, $other->number, __('linha :line', ['line' => $other->lineNumber]));
            }
        }

        return array_values(array_unique($warnings));
    }

    private function similarWarning(ListEntry $entry, string $otherNumber, string $where): string
    {
        return __('Possível conflito: o número «:number» é semelhante a «:other» (:where), mas não igual.', ['number' => $entry->number, 'other' => $otherNumber, 'where' => $where]);
    }

    private function resolveAction(RowCategory $category, ?RowMatch $match, ?RowDecision $decision): EnrollmentAction
    {
        return match ($category) {
            RowCategory::New, RowCategory::HomonymNew => EnrollmentAction::CreateStudent,
            RowCategory::AssociationPending => $this->decided($decision) && $decision?->confirmAssociation === true
                ? EnrollmentAction::AssociateExisting
                : EnrollmentAction::PendingDecision,
            RowCategory::PossibleDuplicate => $this->resolveDuplicate($match, $decision),
            RowCategory::Conflict, RowCategory::AlreadyEnrolled, RowCategory::Repetition, RowCategory::Invalid => EnrollmentAction::None,
        };
    }

    private function resolveDuplicate(?RowMatch $match, ?RowDecision $decision): EnrollmentAction
    {
        if ($decision === null || $decision->isAmbiguous()) {
            return EnrollmentAction::PendingDecision;
        }

        return match (true) {
            $decision->confirmAssociation && $match?->isRecord() === true => EnrollmentAction::AssociateExisting,
            $decision->isOtherPerson => EnrollmentAction::CreateStudent,
            $decision->isSameEnrolled => EnrollmentAction::None,
            default => EnrollmentAction::PendingDecision,
        };
    }

    private function decided(?RowDecision $decision): bool
    {
        return $decision !== null && ! $decision->isAmbiguous();
    }

    /** @param  array<string, string|int>  $replace */
    private function message(string $text, array $replace = []): string
    {
        $translated = __($text, $replace);

        return is_string($translated) ? $translated : $text;
    }

    private function nullIfEmpty(?string $value): ?string
    {
        $trimmed = $this->normalizer->trim($value ?? '');

        return $trimmed === '' ? null : $trimmed;
    }
}
