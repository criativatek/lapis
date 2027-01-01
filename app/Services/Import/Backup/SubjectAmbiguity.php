<?php

namespace App\Services\Import\Backup;

use App\Models\AssessmentProfile;
use App\Models\Domain;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;

/**
 * Disciplinas com o mesmo nome numa cópia que não leva a referência estável nas linhas.
 *
 * Desde a v62 (com `subject_ulid`) uma turma, um perfil ou um domínio aponta a sua disciplina sem
 * ambiguidade. Numa cópia anterior (v60, v61, e as v62 escritas antes dessa referência) aponta-a só
 * pelo NOME, e o nome não é único: o formulário não o exige e o Ensino Superior cria de propósito uma
 * segunda disciplina com o nome de uma que já existe. Até aqui o restauro ficava com «a última» — uma
 * associação arbitrária que podia levar o trabalho para a disciplina errada.
 *
 * Esta classe deteta esses casos ANTES do restauro e resolve-os só quando é seguro:
 *
 *  - **Grupo ambíguo**: um nome que uma linha sem referência traz e que o ficheiro dá a DUAS OU MAIS
 *    disciplinas (ou a nenhuma, tendo a conta duas ou mais com esse nome). As candidatas são essas
 *    disciplinas do ficheiro e as da conta com o mesmo nome que nenhuma delas já é (para o professor poder
 *    juntar o trabalho a uma que já tem). Com uma só no ficheiro não há ambiguidade e nada muda: o ficheiro
 *    identifica-a, como o restauro sempre fez.
 *  - **Elementos ligados**: dentro de um grupo, uma turma, o perfil da sua versão e os domínios desse
 *    perfil (e um domínio e o seu domínio-pai) pertencem forçosamente à mesma disciplina. Formam um
 *    conjunto que se resolve de uma vez.
 *  - **Regras automáticas** (as que são provadamente inequívocas com o que estas cópias levam):
 *    1. se elementos do conjunto já existem nesta conta (o mesmo ulid) e apontam todos para a MESMA
 *       disciplina, e ela é exatamente UMA das candidatas, o conjunto é dela;
 *    2. por exclusão: estas cópias só levavam disciplinas usadas (por uma turma, um perfil, um domínio ou
 *       uma sequência). Se, depois da regra 1, sobra um só conjunto por resolver e uma só disciplina do
 *       ficheiro que nenhuma sequência aponta e nenhum conjunto resolvido usa, essa disciplina só pode ser
 *       usada por esse conjunto.
 *    Em qualquer outro caso, não se adivinha.
 *  - **Escolha do professor**: para cada conjunto por resolver, a pré-visualização pergunta a
 *    correspondência (uma das candidatas, ou «não restaurar estes elementos»). A escolha fica guardada na
 *    importação (`CHOICES_KEY`, dentro do instantâneo, como as linhas recusadas) e entra na impressão
 *    digital do plano: se o destino ou a escolha mudarem entre a pré-visualização e a confirmação, a
 *    confirmação é recusada.
 *  - **Nunca arbitrário**: um conjunto sem correspondência segura nem escolha não é escrito, e o restauro
 *    fica bloqueado (nada é gravado) até o professor decidir.
 *
 * O código da disciplina nas linhas, ou uma disciplina «sem uso», tornariam outras regras seguras, mas
 * estas cópias não levam o código nas linhas e só levavam disciplinas usadas: essas regras não têm com
 * que trabalhar, e não se inventam.
 */
final class SubjectAmbiguity
{
    /** Onde a escolha do professor fica guardada, dentro do instantâneo da importação. */
    public const string CHOICES_KEY = 'subject_choices';

    public const string SKIP = 'skip';

    /** @var list<string> */
    private const array DOMAINS = ['classes', 'assessment_profiles', 'domains'];

    /**
     * @param  array<string, mixed>  $canonical
     * @param  array<int, array<string, mixed>>  $subjectRows  the rows of the subjects plan (`classifySubjects`)
     * @return array{canonical: array<string, mixed>, synthetic: array<string, array<string, mixed>>, groups: list<array<string, mixed>>, pending: int, signature: array<string, array<string, string>>}
     */
    public function analyse(array $canonical, Organization $destination, array $subjectRows): array
    {
        $empty = ['canonical' => $canonical, 'synthetic' => [], 'groups' => [], 'pending' => 0, 'signature' => []];
        $elements = $this->elementsWithoutReference($canonical);

        if ($elements === []) {
            return $empty;
        }

        $fileUlids = array_flip(array_filter(array_map(fn (mixed $row): ?string => is_array($row) && is_string($row['ulid'] ?? null) ? $row['ulid'] : null, $canonical['subjects'] ?? [])));
        $fileCandidates = collect($subjectRows)->filter(fn (array $row): bool => is_string($row['ulid'] ?? null) && isset($fileUlids[$row['ulid']]))->groupBy('name');
        $names = array_values(array_unique(array_column($elements, 'name')));
        $destinationByName = Subject::query()->where('organization_id', $destination->getKey())->whereIn('name', $names)->orderBy('id')->get()->groupBy('name');

        /** @var array<string, array<string, string>> $choices */
        $choices = is_array($canonical[self::CHOICES_KEY] ?? null) ? $canonical[self::CHOICES_KEY] : [];
        $existingSubjects = $this->existingSubjectIds($elements, $destination);
        $referencedBySequences = array_flip(array_filter(array_map(fn (mixed $row): ?string => is_array($row) && is_string($row['subject_ulid'] ?? null) ? $row['subject_ulid'] : null, $canonical['lesson_sequences'] ?? [])));
        $groups = [];
        $synthetic = [];
        $pending = 0;
        $signature = [];

        foreach ($names as $name) {
            $fromFile = $fileCandidates->get($name, collect())->values()->all();

            // Uma só disciplina com este nome no ficheiro: é dela (o que o restauro sempre fez), mesmo que a conta
            // tenha outra com o mesmo nome — o ficheiro identifica-a. Só com duas ou mais no ficheiro, ou com
            // nenhuma no ficheiro e duas ou mais na conta, é preciso decidir.
            if (count($fromFile) === 1) {
                continue;
            }

            $candidates = $this->candidates(array_values($fromFile), array_values($destinationByName->get($name, collect())->all()));

            if (count($candidates) < 2) {
                continue;
            }

            $groupKey = $this->key('subject', $name);
            $groupElements = array_values(array_filter($elements, fn (array $element): bool => $element['name'] === $name));
            $sets = [];

            // 1.ª regra: um conjunto com elementos que já existem nesta conta é da disciplina deles.
            foreach ($this->components($groupElements, $canonical) as $component) {
                $automatic = $this->automaticCandidate($component, $candidates, $existingSubjects);
                $sets[] = [
                    'key' => $this->key('elements', implode(',', array_map(fn (array $element): string => $element['domain'].':'.$element['ulid'], $component))),
                    'elements' => $component, 'automatic' => $automatic, 'reason' => $automatic === null ? null : 'existing',
                ];
            }

            // 2.ª regra, por exclusão: estas cópias só levavam disciplinas USADAS (por uma turma, um perfil, um
            // domínio ou uma sequência). Uma disciplina do ficheiro que nenhuma sequência aponta e que nenhum
            // conjunto já resolvido usa tem de ser usada por um conjunto por resolver. Com um só conjunto por
            // resolver e uma só disciplina nessas condições, o conjunto é dela. Em qualquer outro caso, não.
            $unresolved = array_keys(array_filter($sets, fn (array $set): bool => $set['automatic'] === null));
            $claimed = array_filter(array_column($sets, 'automatic'));
            $mustBeUsed = array_keys(array_filter($candidates, fn (array $candidate, string $key): bool => $candidate['origin'] === 'file'
                && ! isset($referencedBySequences[$candidate['ulid']]) && ! in_array($key, $claimed, true), ARRAY_FILTER_USE_BOTH));

            if (count($unresolved) === 1 && count($mustBeUsed) === 1) {
                $sets[$unresolved[0]] = ['automatic' => $mustBeUsed[0], 'reason' => 'elimination'] + $sets[$unresolved[0]];
            }

            $components = [];

            foreach ($sets as $set) {
                $chosen = $choices[$groupKey][$set['key']] ?? null;
                $choice = $set['automatic'] ?? (is_string($chosen) && ($chosen === self::SKIP || isset($candidates[$chosen])) ? $chosen : null);

                if ($choice === null) {
                    $pending++;
                } else {
                    $signature[$groupKey][$set['key']] = $choice;
                }

                foreach ($set['elements'] as $element) {
                    $canonical[$element['domain']][$element['index']] = $this->resolved($canonical[$element['domain']][$element['index']], $choice, $candidates);
                }

                if ($choice !== null && $choice !== self::SKIP && $candidates[$choice]['origin'] === 'destination') {
                    $synthetic['ulid:'.$candidates[$choice]['ulid']] = [
                        'ulid' => $candidates[$choice]['ulid'], 'name' => $name, 'classification' => 'existing', 'reason' => null,
                        'existing_id' => $candidates[$choice]['existing_id'],
                    ];
                }

                $components[] = $this->describeComponent($set['key'], $set['elements'], $canonical, $set['reason'], $choice);
            }

            $groups[] = [
                'key' => $groupKey,
                'name' => $name,
                'candidates' => array_values(array_map(fn (array $candidate): array => array_diff_key($candidate, ['existing_id' => true]), $candidates)),
                'components' => $components,
                'needs_decision' => collect($components)->contains(fn (array $component): bool => $component['automatic'] === null),
            ];
        }

        ksort($signature);

        return ['canonical' => $canonical, 'synthetic' => $synthetic, 'groups' => $groups, 'pending' => $pending, 'signature' => $signature];
    }

    /**
     * The choices of an import, validated against its current analysis: only known groups, known sets and
     * known candidates (or «não restaurar»). Anything else is dropped.
     *
     * @param  list<array<string, mixed>>  $groups
     * @param  array<mixed>  $submitted
     * @return array<string, array<string, string>>
     */
    public static function acceptedChoices(array $groups, array $submitted): array
    {
        $accepted = [];

        foreach ($groups as $group) {
            $candidateKeys = array_column($group['candidates'], 'key');

            foreach ($group['components'] as $component) {
                $value = $submitted[$group['key']][$component['key']] ?? null;

                if (is_string($value) && ($value === self::SKIP || in_array($value, $candidateKeys, true))) {
                    $accepted[$group['key']][$component['key']] = $value;
                }
            }
        }

        return $accepted;
    }

    /**
     * The rows that point at their subject only by name (no `subject_ulid`), with where they are.
     *
     * @param  array<string, mixed>  $canonical
     * @return list<array{domain: string, index: int, ulid: string, name: string}>
     */
    private function elementsWithoutReference(array $canonical): array
    {
        $elements = [];

        foreach (self::DOMAINS as $domain) {
            foreach (is_array($canonical[$domain] ?? null) ? $canonical[$domain] : [] as $index => $row) {
                if (is_array($row) && is_string($row['ulid'] ?? null) && is_string($row['subject'] ?? null) && ($row['subject_ulid'] ?? null) === null) {
                    $elements[] = ['domain' => $domain, 'index' => (int) $index, 'ulid' => $row['ulid'], 'name' => $row['subject']];
                }
            }
        }

        return $elements;
    }

    /**
     * The candidates of one name, by key: the file's subjects with that name and the destination's subjects
     * with that name that none of them already is (so the teacher can also attach the work to a subject the
     * account has). When the file has none, only the destination's. Each says where it already exists.
     *
     * @param  list<array<string, mixed>>  $fileRows
     * @param  list<Subject>  $destinationSubjects
     * @return array<string, array{key: string, ulid: string, code: string|null, origin: string, existing_id: int|null, in_destination: bool, destination_classes: list<string>}>
     */
    private function candidates(array $fileRows, array $destinationSubjects): array
    {
        $candidates = [];
        $taken = [];

        foreach ($fileRows as $row) {
            $existingId = isset($row['existing_id']) && in_array($row['classification'] ?? null, ['existing', 'conflict'], true) ? (int) $row['existing_id'] : null;
            $existing = $existingId === null ? null : collect($destinationSubjects)->first(fn (Subject $subject): bool => $subject->getKey() === $existingId);
            $existingCode = $existing instanceof Subject ? $existing->code : null;
            $taken[$existingId ?? 0] = true;
            $candidates['file:'.$row['ulid']] = [
                'key' => 'file:'.$row['ulid'], 'ulid' => (string) $row['ulid'], 'code' => $existingCode ?? (is_string($row['code'] ?? null) ? $row['code'] : null),
                'origin' => 'file', 'existing_id' => $existingId, 'in_destination' => $existingId !== null,
                'destination_classes' => $existingId === null ? [] : $this->destinationClasses($existingId),
            ];
        }

        foreach ($destinationSubjects as $subject) {
            if (isset($taken[(int) $subject->getKey()])) {
                continue;
            }

            $candidates['destination:'.$subject->ulid] = [
                'key' => 'destination:'.$subject->ulid, 'ulid' => (string) $subject->ulid, 'code' => $subject->code,
                'origin' => 'destination', 'existing_id' => (int) $subject->getKey(), 'in_destination' => true,
                'destination_classes' => $this->destinationClasses((int) $subject->getKey()),
            ];
        }

        return $candidates;
    }

    /**
     * Up to five labels of the destination's classes of a subject (what helps to recognise it).
     *
     * @return list<string>
     */
    private function destinationClasses(int $subjectId): array
    {
        return array_values(SchoolClass::query()->where('subject_id', $subjectId)->orderBy('label')->limit(5)->pluck('label')->map(fn ($label): string => (string) $label)->all());
    }

    /**
     * The elements of one name, in sets that have to share a subject: a class with the profile of its
     * version, a profile with its domains, a domain with its parent.
     *
     * @param  list<array{domain: string, index: int, ulid: string, name: string}>  $elements
     * @param  array<string, mixed>  $canonical
     * @return list<list<array{domain: string, index: int, ulid: string, name: string}>>
     */
    private function components(array $elements, array $canonical): array
    {
        $byKey = [];
        $parent = [];

        foreach ($elements as $element) {
            $key = $element['domain'].':'.$element['ulid'];
            $byKey[$key] = $element;
            $parent[$key] = $key;
        }

        $find = function (string $key) use (&$parent, &$find): string {
            return $parent[$key] === $key ? $key : ($parent[$key] = $find($parent[$key]));
        };
        $union = function (string $left, string $right) use (&$parent, $find, $byKey): void {
            if (isset($byKey[$left], $byKey[$right])) {
                $parent[$find($left)] = $find($right);
            }
        };

        $profileOfVersion = [];

        foreach ($canonical['assessment_profile_versions'] ?? [] as $version) {
            if (is_array($version) && is_string($version['ulid'] ?? null) && is_string($version['profile_ulid'] ?? null)) {
                $profileOfVersion[$version['ulid']] = $version['profile_ulid'];
            }
        }

        foreach ($canonical['classes'] ?? [] as $class) {
            $profile = is_array($class) ? ($profileOfVersion[(string) ($class['assessment_profile_version_ulid'] ?? '')] ?? null) : null;

            if ($profile !== null) {
                $union('classes:'.$class['ulid'], 'assessment_profiles:'.$profile);
            }
        }

        foreach ($canonical['profile_version_domains'] ?? [] as $weight) {
            $profile = is_array($weight) ? ($profileOfVersion[(string) ($weight['version_ulid'] ?? '')] ?? null) : null;

            if ($profile !== null && is_string($weight['domain_ulid'] ?? null)) {
                $union('assessment_profiles:'.$profile, 'domains:'.$weight['domain_ulid']);
            }
        }

        foreach ($canonical['domains'] ?? [] as $domain) {
            if (is_array($domain) && is_string($domain['ulid'] ?? null) && is_string($domain['parent_domain_ulid'] ?? null)) {
                $union('domains:'.$domain['ulid'], 'domains:'.$domain['parent_domain_ulid']);
            }
        }

        $sets = [];

        foreach ($byKey as $key => $element) {
            $sets[$find($key)][] = $element;
        }

        ksort($sets);

        return array_values(array_map(function (array $set): array {
            usort($set, fn (array $left, array $right): int => [$left['domain'], $left['ulid']] <=> [$right['domain'], $right['ulid']]);

            return $set;
        }, $sets));
    }

    /**
     * The subject each element that already exists in the destination (the same ulid) has there.
     *
     * @param  list<array{domain: string, index: int, ulid: string, name: string}>  $elements
     * @return array<string, int> `domain:ulid` => subject id
     */
    private function existingSubjectIds(array $elements, Organization $destination): array
    {
        $models = ['classes' => SchoolClass::class, 'assessment_profiles' => AssessmentProfile::class, 'domains' => Domain::class];
        $found = [];

        foreach ($models as $domain => $model) {
            $ulids = array_column(array_filter($elements, fn (array $element): bool => $element['domain'] === $domain), 'ulid');

            if ($ulids === []) {
                continue;
            }

            foreach ($model::query()->withoutGlobalScopes()->where('organization_id', $destination->getKey())->whereIn('ulid', $ulids)->whereNotNull('subject_id')->get(['ulid', 'subject_id']) as $row) {
                $found[$domain.':'.$row->ulid] = (int) $row->subject_id;
            }
        }

        return $found;
    }

    /**
     * The one candidate the set belongs to for certain, or null.
     *
     * @param  list<array{domain: string, index: int, ulid: string, name: string}>  $component
     * @param  array<string, array<string, mixed>>  $candidates
     * @param  array<string, int>  $existingSubjects
     */
    private function automaticCandidate(array $component, array $candidates, array $existingSubjects): ?string
    {
        $subjectIds = array_values(array_unique(array_filter(array_map(fn (array $element): ?int => $existingSubjects[$element['domain'].':'.$element['ulid']] ?? null, $component))));

        if (count($subjectIds) !== 1) {
            return null;
        }

        $matching = array_keys(array_filter($candidates, fn (array $candidate): bool => $candidate['existing_id'] === $subjectIds[0]));

        return count($matching) === 1 ? $matching[0] : null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, array<string, mixed>>  $candidates
     * @return array<string, mixed>
     */
    private function resolved(array $row, ?string $choice, array $candidates): array
    {
        if ($choice === null || $choice === self::SKIP) {
            return $row + ['subject_ambiguous' => $choice === null ? 'pending' : 'skipped'];
        }

        return array_merge($row, ['subject_ulid' => $candidates[$choice]['ulid']]);
    }

    /**
     * What the teacher needs to decide, and nothing else: the classes (year, number of students), the
     * profiles and the domains of the set. Never a student's name.
     *
     * @param  list<array{domain: string, index: int, ulid: string, name: string}>  $component
     * @param  array<string, mixed>  $canonical
     * @return array<string, mixed>
     */
    private function describeComponent(string $key, array $component, array $canonical, ?string $automatic, ?string $choice): array
    {
        $studentsByClass = [];

        foreach (is_array($canonical['enrollments'] ?? null) ? $canonical['enrollments'] : [] as $enrollment) {
            if (is_array($enrollment) && is_string($enrollment['class_ulid'] ?? null)) {
                $studentsByClass[$enrollment['class_ulid']] = ($studentsByClass[$enrollment['class_ulid']] ?? 0) + 1;
            }
        }

        $rowOf = fn (array $element): array => $canonical[$element['domain']][$element['index']];

        return [
            'key' => $key,
            // Como ficou resolvido sem o professor: 'existing' (já existe nesta conta) ou 'elimination'; null = escolha.
            'automatic' => $automatic,
            'choice' => $choice,
            'classes' => array_values(array_map(fn (array $element): array => [
                'label' => (string) ($rowOf($element)['label'] ?? ''),
                'academic_year' => is_string($rowOf($element)['academic_year'] ?? null) ? $rowOf($element)['academic_year'] : null,
                'students' => (int) ($studentsByClass[$element['ulid']] ?? 0),
            ], array_filter($component, fn (array $element): bool => $element['domain'] === 'classes'))),
            'profiles' => array_values(array_map(fn (array $element): array => [
                'name' => (string) ($rowOf($element)['name'] ?? ''),
                'academic_year' => is_string($rowOf($element)['academic_year'] ?? null) ? $rowOf($element)['academic_year'] : null,
            ], array_filter($component, fn (array $element): bool => $element['domain'] === 'assessment_profiles'))),
            'domains' => array_values(array_map(fn (array $element): string => (string) ($rowOf($element)['name'] ?? ''), array_filter($component, fn (array $element): bool => $element['domain'] === 'domains'))),
        ];
    }

    private function key(string $kind, string $value): string
    {
        return $kind.'-'.substr(hash('sha256', $value), 0, 16);
    }
}
