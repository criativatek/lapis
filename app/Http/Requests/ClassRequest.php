<?php

namespace App\Http\Requests;

use App\Models\AcademicYear;
use App\Models\AssessmentProfileVersion;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Rules\AcademicYearAcceptsNewClasses;
use App\Rules\BelongsToCurrentOrganization;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ClassRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $organizationId = app(CurrentOrganization::class)->id();
        $class = $this->route('class');
        $classId = $class instanceof SchoolClass ? $class->id : null;

        // Editing an existing class (Fatia D) only ever changes the label —
        // academic_year_id/subject_id/grade_level stay whatever the class
        // already has, never whatever the client happens to send, because
        // they feed reporting, config-sharing and profile-matching logic
        // that assumes a class's year/subject/grade are stable once
        // enrollments or instruments exist against them. The uniqueness
        // scope below reads the class's own stored values on update, so it
        // stays correct even though those two fields are no longer required
        // on this route.
        $academicYearId = $classId !== null ? $class->academic_year_id : $this->input('academic_year_id');
        $subjectId = $classId !== null ? $class->subject_id : $this->input('subject_id');

        return [
            'label' => [
                'required', 'string', 'max:64',
                Rule::unique('classes', 'label')
                    ->where('organization_id', $organizationId)
                    ->where('academic_year_id', $academicYearId)
                    ->where('subject_id', $subjectId)
                    ->ignore($classId),
            ],
            'academic_year_id' => [$classId !== null ? 'sometimes' : 'required', new BelongsToCurrentOrganization(AcademicYear::class, 'id', fn ($query) => $query->forSchool()), Rule::when($classId === null, [new AcademicYearAcceptsNewClasses])],
            'subject_id' => [$classId !== null ? 'sometimes' : 'required', new BelongsToCurrentOrganization(Subject::class, 'id', fn ($query) => $query->forSchool())],
            'grade_level' => ['nullable', 'string', 'max:16'],
            // «Turma de apoio». Opcional e falso por omissão: sem ele a turma é
            // exatamente o que sempre foi.
            'is_support_class' => ['sometimes', 'boolean'],
            // The active profile version this class is assessed by. Optional at
            // creation; a class can be set up before its profile is chosen.
            // Same rule as updateProfile(): only an active version of a live
            // profile can be assigned. A draft (or a version of a deleted profile)
            // would leave the class pointing at something that cannot be assessed.
            'assessment_profile_version_id' => [
                'nullable',
                new BelongsToCurrentOrganization(AssessmentProfileVersion::class),
                function (string $attribute, mixed $value, Closure $fail) use ($class): void {
                    $version = AssessmentProfileVersion::query()->whereKey($value)->first();

                    // Uma turma que JÁ usa esta versão mantém-na (guardar a edição não é
                    // uma atribuição nova): só uma atribuição nova é recusada.
                    if ($class instanceof SchoolClass && (int) $class->assessment_profile_version_id === (int) $version?->id) {
                        return;
                    }

                    $refusal = $version?->assignmentRefusal();

                    if ($refusal !== null) {
                        $fail($refusal);
                    }
                },
            ],
        ];
    }
}
