<?php

namespace App\Actions\HigherEducation;

use App\Models\HigherEducationCorrection;
use App\Models\HigherEducationRegime;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\HigherEducation\UnitIdentity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Corrige o nome, o código e a edição / turma de uma unidade curricular. O nome e o código são da
 * unidade curricular e valem em todas as suas edições; a edição / turma é só desta. Não mexe no
 * regime, nas inscrições nem nas classificações.
 */
class UpdateHigherEducationUnit
{
    public function __construct(private readonly AuditLog $audit) {}

    /** @param  array{name: string, code: string, label: string}  $seen  o que o docente via quando abriu a correção */
    public function execute(SchoolClass $class, string $name, ?string $code, string $label, array $seen, User $teacher): void
    {
        DB::transaction(function () use ($class, $name, $code, $label, $seen, $teacher): void {
            HigherEducationRegime::lockForClassIfPresent($class);
            // Lê-se já bloqueada: os valores comparados são os que valem até ao fim.
            $class = SchoolClass::query()->whereKey($class->getKey())->lockForUpdate()->firstOrFail();

            $subject = Subject::query()->whereKey($class->subject_id)->lockForUpdate()->firstOrFail();
            $code = $code === null || Str::trim($code) === '' ? (string) $subject->code : Str::trim($code);
            $previous = ['name' => $subject->name, 'code' => $subject->code, 'label' => $class->label];
            $new = ['name' => Str::trim($name), 'code' => $code, 'label' => Str::trim($label)];
            if ($previous === $new) {
                return;
            }
            // O pedido chega aparado (TrimStrings, `Str::trim`): o guardado apara-se pela mesma regra.
            $trimmed = fn (array $data): array => array_map(fn (mixed $value): string => Str::trim((string) $value), $data);
            if ($trimmed($previous) !== $trimmed($seen)) {
                throw ValidationException::withMessages(['name' => __('A unidade curricular foi alterada noutra janela. Feche e volte a abrir a correção.')]);
            }

            // Aparados dos dois lados: um NBSP guardado nas pontas não faz de uma mudança de edição uma renomeação.
            $changed = array_keys(array_diff_assoc($trimmed($new), $trimmed($previous)));
            $subjectChanges = in_array('name', $changed, true) || in_array('code', $changed, true);
            if ($subjectChanges) {
                // Renomear a disciplina é geri-la: a edição / turma continua livre para quem escreve na unidade.
                if (Gate::forUser($teacher)->denies('update', $subject)) {
                    throw ValidationException::withMessages(['name' => __('Só o responsável da organização pode mudar o nome ou o código: pode mudar a edição / turma.')]);
                }
                $this->refuseSharedSubject($subject, $teacher);
                $taken = Subject::query()->whereKeyNot($subject->getKey())->get(['name', 'code'])
                    ->first(fn (Subject $other): bool => UnitIdentity::fold($other->code) === UnitIdentity::fold($new['code']));
                if ($taken !== null) {
                    throw ValidationException::withMessages(['code' => __('O código :code já é usado por «:name».', ['code' => $new['code'], 'name' => $taken->name])]);
                }
            }

            $repeated = SchoolClass::query()->whereKeyNot($class->getKey())
                ->where('academic_year_id', $class->academic_year_id)->with('subject')->get()
                ->contains(fn (SchoolClass $other): bool => $other->subject_id === $subject->getKey()
                    ? UnitIdentity::fold($other->label) === UnitIdentity::fold($new['label'])
                    : UnitIdentity::repeats($other, $new['code'], $new['name'], $new['label']));
            if ($repeated) {
                throw ValidationException::withMessages(['label' => __('Já existe esta unidade curricular com essa edição / turma neste ano letivo. Indique outra edição / turma.')]);
            }

            if ($subjectChanges) {
                $subject->update(['name' => $new['name'], 'code' => $new['code']]);
            }
            $class->update(['label' => $new['label']]);

            HigherEducationCorrection::create([
                'class_id' => $class->id,
                'kind' => HigherEducationCorrection::KIND_UNIT,
                'previous' => $previous,
                'new' => $new,
                'recorded_by' => $teacher->id,
            ]);
            $this->audit->record('higher_education.unit_corrected', $class, $teacher, 'Correção dos dados de uma unidade curricular.', [
                'fields' => $changed,
            ]);
        });
    }

    /** O nome e o código mudam em todas as turmas desta disciplina: só quem as gere todas os pode mudar. */
    private function refuseSharedSubject(Subject $subject, User $teacher): void
    {
        $all = SchoolClass::query()->where('subject_id', $subject->getKey());
        $writable = (clone $all)->writtenBy($teacher)->notArchived()->count();
        $inSchool = (clone $all)->inSchool()->exists();
        if ($inSchool || $writable !== $all->count()) {
            throw ValidationException::withMessages(['name' => __('Este nome é usado também numa turma ou edição arquivada ou que não gere: só pode mudar a edição / turma.')]);
        }
        // A disciplina pode viver fora das turmas: renomeá-la mudaria esses sítios sem ninguém ver.
        foreach (['assessment_profiles', 'domains', 'lesson_sequences', 'report_library_entries', 'intervention_subjects'] as $table) {
            if (DB::table($table)->where('subject_id', $subject->getKey())->exists()) {
                throw ValidationException::withMessages(['name' => __('Este nome é também usado fora do Ensino Superior (perfis, domínios ou planificações): só pode mudar a edição / turma.')]);
            }
        }
    }
}
