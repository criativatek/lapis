<?php

namespace Tests\Unit\HigherEducation\StudentList;

use App\Services\HigherEducation\StudentList\ClassificationResult;
use App\Services\HigherEducation\StudentList\ClassifiedRow;
use App\Services\HigherEducation\StudentList\EnrolledStudent;
use App\Services\HigherEducation\StudentList\EnrollmentAction;
use App\Services\HigherEducation\StudentList\ExistingStudentRecord;
use App\Services\HigherEducation\StudentList\RowCategory;
use App\Services\HigherEducation\StudentList\RowDecision;
use App\Services\HigherEducation\StudentList\StudentListClassifier;
use App\Services\HigherEducation\StudentList\StudentListParser;
use Tests\TestCase;

class StudentListClassifierTest extends TestCase
{
    private StudentListParser $parser;

    private StudentListClassifier $classifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new StudentListParser;
        $this->classifier = new StudentListClassifier;
    }

    /**
     * @param  list<EnrolledStudent>  $enrolled
     * @param  list<ExistingStudentRecord>  $records
     * @param  array<int, RowDecision>  $decisions
     */
    private function classify(string $text, array $enrolled = [], array $records = [], array $decisions = [], string $header = "Número\tNome\n"): ClassificationResult
    {
        return $this->classifier->classify($this->parser->parse($header.$text), $enrolled, $records, $decisions);
    }

    private function categoryOf(ClassificationResult $result, int $lineNumber): RowCategory
    {
        return $this->rowAt($result, $lineNumber)->category;
    }

    private function rowAt(ClassificationResult $result, int $lineNumber): ClassifiedRow
    {
        foreach ($result->rows as $row) {
            if ($row->lineNumber === $lineNumber) {
                return $row;
            }
        }
        $this->fail("Linha {$lineNumber} em falta no resultado.");
    }

    public function test_list_one_first_import(): void
    {
        $result = $this->classifier->classify($this->parser->parse(FictitiousLists::listOne()), [], []);

        $this->assertCount(6, $result->rows, 'Nada desaparece.');
        $this->assertSame(RowCategory::New, $this->categoryOf($result, 2));
        $this->assertSame(RowCategory::New, $this->categoryOf($result, 3));
        $this->assertSame(RowCategory::New, $this->categoryOf($result, 4));
        $this->assertSame(RowCategory::Repetition, $this->categoryOf($result, 5));
        $this->assertSame([3], $this->rowAt($result, 5)->relatedLines);
        $this->assertSame(RowCategory::New, $this->categoryOf($result, 6));
        $this->assertSame(RowCategory::Invalid, $this->categoryOf($result, 7));
        $this->assertSame(4, $result->toEnrollCount);
        $this->assertSame(0, $result->pendingDecisionCount);
        $this->assertSame(['new' => 4, 'repetition' => 1, 'invalid' => 1], array_filter($result->countsByCategory));
    }

    public function test_t10_second_import_of_the_same_list_enrols_nothing_and_eva_goes_to_review(): void
    {
        $first = $this->classifier->classify($this->parser->parse(FictitiousLists::listOne()), [], []);
        $enrolledAfterFirst = $this->enrolledFrom($first);

        $second = $this->classifier->classify($this->parser->parse(FictitiousLists::listOne()), $enrolledAfterFirst, []);

        $this->assertSame(0, $second->toEnrollCount, 'Idempotente.');
        $this->assertSame(RowCategory::PossibleDuplicate, $this->categoryOf($second, 6));
        $this->assertSame(1, $second->pendingDecisionCount);
        $this->assertSame(RowCategory::AlreadyEnrolled, $this->categoryOf($second, 2));
    }

    public function test_t11_enrolled_number_with_another_name_is_a_conflict(): void
    {
        $result = $this->classify("2026101\tAna Outra Pessoa", [new EnrolledStudent('Ana Fictícia Lopes', '2026101')]);

        $this->assertSame(RowCategory::Conflict, $this->categoryOf($result, 2));
        $this->assertSame(0, $result->toEnrollCount);
        $this->assertSame(EnrollmentAction::None, $this->rowAt($result, 2)->action);
        $this->assertStringContainsString('Conflito', $this->rowAt($result, 2)->reason);
    }

    public function test_t12_same_number_different_names_in_the_list_flags_both_lines_as_conflicts(): void
    {
        $result = $this->classify("2026130\tJoana Par Um\n2026130\tJoana Par Dois");

        $this->assertSame(RowCategory::Conflict, $this->categoryOf($result, 2));
        $this->assertSame(RowCategory::Conflict, $this->categoryOf($result, 3));
        $this->assertSame([3], $this->rowAt($result, 2)->relatedLines);
        $this->assertSame([2], $this->rowAt($result, 3)->relatedLines);
        $this->assertSame(0, $result->countsByCategory[RowCategory::Repetition->value]);
        $this->assertSame(0, $result->toEnrollCount);
    }

    public function test_t13_list_two_against_an_enrolled_class(): void
    {
        $enrolled = [new EnrolledStudent('Ana Fictícia Lopes', '2026101'), new EnrolledStudent('Eva Modelo Rocha')];
        $result = $this->classifier->classify($this->parser->parse(FictitiousLists::listTwo()), $enrolled, []);

        $this->assertSame(RowCategory::Conflict, $this->categoryOf($result, 2), 'Ana: o número aparece com outro nome na própria lista (ambas as linhas).');
        $this->assertSame(RowCategory::Conflict, $this->categoryOf($result, 3), 'Mesmo número, outro nome.');
        $this->assertSame(RowCategory::New, $this->categoryOf($result, 4), 'A123.');
        $this->assertSame('A123', $this->rowAt($result, 4)->number);
        $this->assertSame(RowCategory::New, $this->categoryOf($result, 5), '00456 preservado.');
        $this->assertSame('00456', $this->rowAt($result, 5)->number);
        $this->assertSame(RowCategory::HomonymNew, $this->categoryOf($result, 6));
        $this->assertSame(RowCategory::HomonymNew, $this->categoryOf($result, 7));
        $this->assertSame([7], $this->rowAt($result, 6)->relatedLines);
        $this->assertSame(RowCategory::PossibleDuplicate, $this->categoryOf($result, 8), 'Eva sem número, já inscrita.');
        $this->assertSame(RowCategory::Invalid, $this->categoryOf($result, 9), 'E-mail no nome.');
        $this->assertSame(4, $result->toEnrollCount);
        $this->assertSame(1, $result->pendingDecisionCount);
    }

    public function test_t13b_enrolled_ana_with_a_clean_list_is_already_enrolled(): void
    {
        $result = $this->classify("2026101\tAna Fictícia Lopes", [new EnrolledStudent('Ana Fictícia Lopes', '2026101')]);

        $this->assertSame(RowCategory::AlreadyEnrolled, $this->categoryOf($result, 2));
        $this->assertSame(0, $result->toEnrollCount);
    }

    public function test_t16_headerless_list_enrols_after_confirmation_of_columns(): void
    {
        $list = $this->parser->parse(FictitiousLists::listThree(), ['name', 'number']);
        $result = $this->classifier->classify($list, [], []);

        $this->assertSame(3, $result->toEnrollCount);
        $this->assertSame('000321', $this->rowAt($result, 2)->number);
    }

    public function test_t17_reimporting_enrolled_list_enrols_zero(): void
    {
        $list = $this->parser->parse(FictitiousLists::listThree(), ['name', 'number']);
        $first = $this->classifier->classify($list, [], []);
        $second = $this->classifier->classify($list, $this->enrolledFrom($first), []);

        $this->assertSame(0, $second->toEnrollCount);
        $this->assertSame(3, $second->countsByCategory[RowCategory::AlreadyEnrolled->value]);
    }

    public function test_numbers_compare_case_insensitively_and_trimmed(): void
    {
        $result = $this->classify("  a123 \tHelena Teste Prado", [new EnrolledStudent('Helena Teste Prado', 'A123')]);

        $this->assertSame(RowCategory::AlreadyEnrolled, $this->categoryOf($result, 2));
        $this->assertSame('a123', $this->rowAt($result, 2)->number, 'Guarda-se como escrito.');
    }

    public function test_case_insensitive_number_clash_inside_the_list_is_a_repetition_or_a_conflict(): void
    {
        $same = $this->classify("A123\tHelena Teste\na123\tHELENA TESTE");
        $other = $this->classify("A123\tHelena Teste\na123\tOutra Pessoa");

        $this->assertSame(RowCategory::Repetition, $this->categoryOf($same, 3));
        $this->assertSame(RowCategory::Conflict, $this->categoryOf($other, 3));
    }

    public function test_zero_padded_number_is_never_equal_but_is_flagged(): void
    {
        $result = $this->classify("012\tAna Fictícia", [new EnrolledStudent('Ana Fictícia', '12')]);
        $row = $this->rowAt($result, 2);

        $this->assertSame(RowCategory::HomonymNew, $row->category, 'Nunca funde: o número é diferente.');
        $this->assertCount(1, $row->warnings);
        $this->assertStringContainsString('12', $row->warnings[0]);
        $this->assertStringContainsString('012', $row->warnings[0]);
    }

    public function test_zero_padded_numbers_inside_the_list_are_flagged_on_both_lines(): void
    {
        $result = $this->classify("012\tAna Fictícia\n12\tBruno Exemplo");

        $this->assertSame(RowCategory::New, $this->categoryOf($result, 2));
        $this->assertSame(RowCategory::New, $this->categoryOf($result, 3));
        $this->assertCount(1, $this->rowAt($result, 2)->warnings);
        $this->assertCount(1, $this->rowAt($result, 3)->warnings);
        $this->assertSame(2, $result->toEnrollCount);
    }

    public function test_names_compare_without_accents_case_or_extra_spaces(): void
    {
        $result = $this->classify("101\t  ANA   FICTICIA  lopes", [new EnrolledStudent('Ana Fictícia Lopes', '101')]);

        $this->assertSame(RowCategory::AlreadyEnrolled, $this->categoryOf($result, 2));
        $this->assertSame('ANA   FICTICIA  lopes', $this->rowAt($result, 2)->name, 'Guarda-se como escrito (aparado).');
    }

    public function test_association_needs_both_number_and_name_and_an_explicit_decision(): void
    {
        $record = new ExistingStudentRecord('ficha-1', 'Carla Teste Mendes', '2026103');
        $pending = $this->classify("2026103\tCarla Teste Mendes", [], [$record]);
        $confirmed = $this->classify("2026103\tCarla Teste Mendes", [], [$record], [2 => new RowDecision(confirmAssociation: true)]);

        $this->assertSame(RowCategory::AssociationPending, $this->categoryOf($pending, 2));
        $this->assertSame(0, $pending->toEnrollCount);
        $this->assertSame(1, $pending->pendingDecisionCount);
        $this->assertSame('ficha-1', $this->rowAt($pending, 2)->match?->reference);

        $this->assertSame(EnrollmentAction::AssociateExisting, $this->rowAt($confirmed, 2)->action);
        $this->assertSame(1, $confirmed->toEnrollCount);
        $this->assertSame(0, $confirmed->pendingDecisionCount);
    }

    public function test_never_associates_by_name_only_or_by_number_only(): void
    {
        $record = new ExistingStudentRecord('ficha-1', 'Carla Teste Mendes', '2026103');

        $sameNameOtherNumber = $this->classify("2026999\tCarla Teste Mendes", [], [$record]);
        $sameNumberOtherName = $this->classify("2026103\tOutra Pessoa", [], [$record], [2 => new RowDecision(confirmAssociation: true)]);

        $this->assertSame(RowCategory::HomonymNew, $this->categoryOf($sameNameOtherNumber, 2));
        $this->assertSame(EnrollmentAction::CreateStudent, $this->rowAt($sameNameOtherNumber, 2)->action);
        $this->assertSame(RowCategory::Conflict, $this->categoryOf($sameNumberOtherName, 2));
        $this->assertSame(EnrollmentAction::None, $this->rowAt($sameNumberOtherName, 2)->action, 'Um conflito nunca cria nem associa ficha.');
        $this->assertSame(0, $sameNumberOtherName->toEnrollCount);
    }

    public function test_confirm_association_does_not_apply_to_a_non_association_row(): void
    {
        $result = $this->classify("2026103\tNova Pessoa", [], [], [2 => new RowDecision(confirmAssociation: true)]);

        $this->assertSame(RowCategory::New, $this->categoryOf($result, 2));
        $this->assertSame(1, $result->toEnrollCount);
    }

    public function test_unnumbered_row_matching_a_record_needs_review_and_can_be_decided(): void
    {
        $record = new ExistingStudentRecord('ficha-9', 'Eva Modelo Rocha', null);
        $text = "\tEva Modelo Rocha";

        $pending = $this->classify($text, [], [$record]);
        $other = $this->classify($text, [], [$record], [2 => new RowDecision(isOtherPerson: true)]);
        $associated = $this->classify($text, [], [$record], [2 => new RowDecision(confirmAssociation: true)]);
        $same = $this->classify($text, [], [$record], [2 => new RowDecision(isSameEnrolled: true)]);
        $contradictory = $this->classify($text, [], [$record], [2 => new RowDecision(isOtherPerson: true, isSameEnrolled: true)]);

        $this->assertSame(RowCategory::PossibleDuplicate, $this->categoryOf($pending, 2));
        $this->assertSame(0, $pending->toEnrollCount);
        $this->assertSame(EnrollmentAction::CreateStudent, $this->rowAt($other, 2)->action);
        $this->assertSame(1, $other->toEnrollCount);
        $this->assertSame(EnrollmentAction::AssociateExisting, $this->rowAt($associated, 2)->action);
        $this->assertSame(EnrollmentAction::None, $this->rowAt($same, 2)->action);
        $this->assertSame(0, $same->toEnrollCount);
        $this->assertSame(EnrollmentAction::PendingDecision, $this->rowAt($contradictory, 2)->action);
    }

    public function test_confirm_association_is_ignored_for_a_duplicate_of_an_enrolled_student(): void
    {
        $result = $this->classify("\tEva Modelo Rocha", [new EnrolledStudent('Eva Modelo Rocha')], [], [2 => new RowDecision(confirmAssociation: true)]);

        $this->assertSame(EnrollmentAction::PendingDecision, $this->rowAt($result, 2)->action);
    }

    public function test_unnumbered_row_with_the_name_of_a_numbered_row_goes_to_review(): void
    {
        $result = $this->classify("2026101\tAna Fictícia\n\tAna Fictícia");

        $this->assertSame(RowCategory::New, $this->categoryOf($result, 2));
        $this->assertSame(RowCategory::PossibleDuplicate, $this->categoryOf($result, 3));
        $this->assertSame([2], $this->rowAt($result, 3)->relatedLines);
        $this->assertSame(1, $result->toEnrollCount);
    }

    public function test_numbered_row_after_an_unnumbered_one_with_the_same_name_still_flags_the_unnumbered_one(): void
    {
        $result = $this->classify("\tAna Fictícia\n2026101\tAna Fictícia");

        $this->assertSame(RowCategory::PossibleDuplicate, $this->categoryOf($result, 2));
        $this->assertSame(RowCategory::New, $this->categoryOf($result, 3));
    }

    public function test_two_unnumbered_rows_with_the_same_name_only_flag_the_later_one(): void
    {
        $result = $this->classify("\tEva Modelo\n\tEVA MODELO");

        $this->assertSame(RowCategory::New, $this->categoryOf($result, 2));
        $this->assertSame(RowCategory::PossibleDuplicate, $this->categoryOf($result, 3));
    }

    public function test_numbered_row_with_the_name_of_an_unnumbered_enrolled_student_needs_review(): void
    {
        $result = $this->classify("2026101\tEva Modelo Rocha", [new EnrolledStudent('Eva Modelo Rocha')]);

        $this->assertSame(RowCategory::PossibleDuplicate, $this->categoryOf($result, 2));
        $this->assertSame(0, $result->toEnrollCount);
    }

    public function test_homonym_with_a_different_number_is_a_flagged_new_enrolment(): void
    {
        $result = $this->classify("2026102\tAna Fictícia", [new EnrolledStudent('Ana Fictícia', '2026101')]);
        $row = $this->rowAt($result, 2);

        $this->assertSame(RowCategory::HomonymNew, $row->category);
        $this->assertSame(1, $result->toEnrollCount);
        $this->assertStringContainsString('homónimo', $row->reason);
        $this->assertSame('2026101', $row->match?->number);
    }

    public function test_invalid_rows_keep_their_reason(): void
    {
        $result = $this->classify("2026105\t\n\tkarla@exemplo.test\nkarla@exemplo.test\tKarla Exemplo\n2026106\tAna Boa");

        $this->assertSame(RowCategory::Invalid, $this->categoryOf($result, 2));
        $this->assertStringContainsString('falta o nome', $this->rowAt($result, 2)->reason);
        $this->assertSame(RowCategory::Invalid, $this->categoryOf($result, 3));
        $this->assertStringContainsString('nome', $this->rowAt($result, 3)->reason);
        $this->assertSame(RowCategory::Invalid, $this->categoryOf($result, 4));
        $this->assertStringContainsString('número', $this->rowAt($result, 4)->reason);
        $this->assertSame(1, $result->toEnrollCount);
        $this->assertCount(4, $result->rows);
    }

    public function test_invalid_rows_do_not_influence_other_rows(): void
    {
        $result = $this->classify("2026105\t\n2026105\tAna Fictícia");

        $this->assertSame(RowCategory::New, $this->categoryOf($result, 3));
    }

    public function test_every_input_row_appears_exactly_once_in_order(): void
    {
        $result = $this->classifier->classify($this->parser->parse(FictitiousLists::listTwo()), [new EnrolledStudent('Ana Fictícia Lopes', '2026101')], []);

        $this->assertSame([2, 3, 4, 5, 6, 7, 8, 9], array_map(static fn (ClassifiedRow $row): int => $row->lineNumber, $result->rows));
        $this->assertSame(count($result->rows), array_sum($result->countsByCategory));
    }

    public function test_classification_is_deterministic(): void
    {
        $list = $this->parser->parse(FictitiousLists::listTwo());
        $enrolled = [new EnrolledStudent('Ana Fictícia Lopes', '2026101')];

        $this->assertEquals(
            $this->classifier->classify($list, $enrolled, [])->toArray(),
            $this->classifier->classify($list, $enrolled, [])->toArray(),
        );
    }

    public function test_idempotency_after_enrolling_everything_that_counts(): void
    {
        $text = "A1\tAna Fictícia\nB2\tBruno Exemplo\n\tCarla Teste\n12\tDiogo Modelo\n012\tDiogo Modelo\n\tEva Sem Numero\n\tEva Sem Numero";
        $decisions = [8 => new RowDecision(isOtherPerson: true)];
        $first = $this->classify($text, [], [], $decisions);

        $this->assertGreaterThan(0, $first->toEnrollCount);

        $second = $this->classify($text, $this->enrolledFrom($first));
        $this->assertSame(0, $second->toEnrollCount, json_encode($second->toArray(), JSON_UNESCAPED_UNICODE) ?: '');
    }

    public function test_result_serialises_for_the_interface(): void
    {
        $result = $this->classify("2026101\tAna Fictícia");
        $array = $result->toArray();

        $this->assertSame(1, $array['to_enroll_count']);
        $this->assertSame('new', $array['rows'][0]['category']);
        $this->assertSame('create_student', $array['rows'][0]['action']);
        $this->assertSame(1, $array['counts_by_category']['new']);
    }

    public function test_row_decision_from_array(): void
    {
        $decision = RowDecision::fromArray(['confirm_association' => '1', 'is_other_person' => false]);

        $this->assertTrue($decision->confirmAssociation);
        $this->assertFalse($decision->isOtherPerson);
        $this->assertFalse($decision->isSameEnrolled);
    }

    /** @return list<EnrolledStudent> */
    private function enrolledFrom(ClassificationResult $result): array
    {
        $enrolled = [];
        foreach ($result->rows as $row) {
            if ($row->countsToEnroll()) {
                $enrolled[] = new EnrolledStudent($row->name, $row->number);
            }
        }

        return $enrolled;
    }
}
