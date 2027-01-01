<?php

namespace App\Services\Import\Backup;

use App\Models\AssessmentProfile;
use App\Models\Domain;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Str;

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
 *    disciplinas (ou a nenhuma, tendo a conta duas ou mais com esse nome). Com uma só no ficheiro não há
 *    ambiguidade e nada muda: o ficheiro identifica-a, como o restauro sempre fez.
 *  - **Candidatas**: as disciplinas do ficheiro com esse nome que o restauro consegue usar (novas, ou que já
 *    existem na conta — também as que lá existem com dados diferentes, que então são a da conta), e as da
 *    conta com esse nome que nenhuma delas já é, do mesmo regime (escola ou Ensino Superior). Uma disciplina
 *    do ficheiro que não se consegue usar nunca é oferecida: escolhê-la não restauraria nada.
 *  - **Conjuntos**: um perfil, os domínios do perfil e o domínio-pai de um domínio têm forçosamente a mesma
 *    disciplina e resolvem-se juntos. Uma turma é um conjunto sozinha: a aplicação deixa associar a uma turma
 *    um perfil de outra disciplina, por isso a turma e o perfil nunca se juntam por dedução.
 *  - **Regras automáticas** (só as provadamente inequívocas com o que estas cópias levam):
 *    1. se elementos do conjunto já existem nesta conta (o mesmo ulid) e apontam todos para a MESMA
 *       disciplina, e ela é exatamente UMA das candidatas, o conjunto é dela;
 *    2. por exclusão, só com o ficheiro completo (nenhuma turma, perfil, domínio, sequência ou disciplina
 *       recusada na validação): estas cópias só levavam disciplinas usadas por uma turma, um perfil, um
 *       domínio ou uma sequência. Se sobra um só conjunto por resolver e uma só disciplina do ficheiro com
 *       esse nome que nenhuma sequência aponta e nenhum conjunto resolvido usa, essa disciplina só pode ser
 *       usada por esse conjunto — desde que o restauro a consiga usar.
 *    Em qualquer outro caso, não se adivinha.
 *  - **Escolha do professor**: para cada conjunto por resolver, a pré-visualização pergunta a
 *    correspondência (uma das candidatas, ou «não restaurar estes elementos»). A escolha fica guardada na
 *    importação (`CHOICES_KEY`, dentro do instantâneo) e entra na impressão digital do plano: se o destino ou
 *    a escolha mudarem entre a pré-visualização e a confirmação, a confirmação é recusada.
 *  - **Junções impossíveis**: dois conjuntos levados para a mesma disciplina com elementos que lá teriam a
 *    mesma identidade (dois domínios com o mesmo código, dois perfis com o mesmo nome e ano, duas turmas com a
 *    mesma designação e ano) voltam a ficar por decidir, com o motivo — nunca se descobre isto a meio do
 *    restauro.
 *  - **Nunca arbitrário**: um conjunto sem correspondência segura nem escolha não é escrito, e o restauro
 *    fica bloqueado (nada é gravado) até o professor decidir.
 *  - **Nada vazio**: uma disciplina do ficheiro que, depois das escolhas, nenhuma linha usa não é criada.
 */
final class SubjectAmbiguity
{
    /** @var array<string, true> the domains some profile version of the file weighs */
    private array $versionDomainUlids = [];

    /** Onde a escolha do professor fica guardada, dentro do instantâneo da importação. */
    public const string CHOICES_KEY = 'subject_choices';

    public const string SKIP = 'skip';

    /** @var list<string> */
    private const array DOMAINS = ['classes', 'assessment_profiles', 'domains'];

    /** The domains whose refused rows make the file incomplete for the exclusion rule. */
    public const array COMPLETENESS_DOMAINS = ['classes', 'assessment_profiles', 'domains', 'lesson_sequences', 'subjects'];

    /**
     * @param  array<string, mixed>  $canonical
     * @param  array<int, array<string, mixed>>  $subjectRows  the rows of the subjects plan (`classifySubjects`)
     * @param  bool  $fileComplete  no class, profile, domain, sequence or subject of the file was refused by the validation
     * @return array{canonical: array<string, mixed>, synthetic: array<string, array<string, mixed>>, groups: list<array<string, mixed>>, pending: int, signature: array<string, array<string, string>>, unused_subject_ulids: list<string>}
     */
    public function analyse(array $canonical, Organization $destination, User $actor, array $subjectRows, bool $fileComplete = true): array
    {
        $empty = ['canonical' => $canonical, 'synthetic' => [], 'groups' => [], 'pending' => 0, 'signature' => [], 'unused_subject_ulids' => []];
        $elements = $this->elementsWithoutReference($canonical);

        if ($elements === []) {
            return $empty;
        }

        $this->versionDomainUlids = [];

        foreach ($canonical['profile_version_domains'] ?? [] as $weight) {
            if (is_array($weight) && is_string($weight['domain_ulid'] ?? null)) {
                $this->versionDomainUlids[$weight['domain_ulid']] = true;
            }
        }

        $fileUlids = array_flip(array_filter(array_map(fn (mixed $row): ?string => is_array($row) && is_string($row['ulid'] ?? null) ? $row['ulid'] : null, $canonical['subjects'] ?? [])));
        $fileRowsByName = [];

        foreach ($subjectRows as $row) {
            if (is_string($row['ulid'] ?? null) && isset($fileUlids[$row['ulid']])) {
                $fileRowsByName[(string) $row['name']][] = $row;
            }
        }

        $names = array_values(array_unique(array_column($elements, 'name')));
        $destinationByName = Subject::query()->where('organization_id', $destination->getKey())->whereIn('name', $names)->orderBy('id')->get()->groupBy('name');
        $schoolSubjectIds = array_flip(Subject::query()->where('organization_id', $destination->getKey())->whereIn('name', $names)->forSchool()->pluck('id')->all());

        /** @var array<string, array<string, string>> $choices */
        $choices = is_array($canonical[self::CHOICES_KEY] ?? null) ? $canonical[self::CHOICES_KEY] : [];
        $existingSubjects = $this->existingSubjectIds($elements, $destination);
        $referencedBySequences = array_flip(array_filter(array_map(fn (mixed $row): ?string => is_array($row) && is_string($row['subject_ulid'] ?? null) ? $row['subject_ulid'] : null, $canonical['lesson_sequences'] ?? [])));
        $higherYears = $this->higherYearUlids($canonical);
        $referencedByMeasures = [];

        foreach ($canonical['accompaniments'] ?? [] as $accompaniment) {
            foreach (is_array($accompaniment) && is_array($accompaniment['measures'] ?? null) ? $accompaniment['measures'] : [] as $measure) {
                foreach (is_array($measure) && is_array($measure['subject_ulids'] ?? null) ? $measure['subject_ulids'] : [] as $ulid) {
                    if (is_string($ulid)) {
                        $referencedByMeasures[$ulid] = true;
                    }
                }
            }
        }
        $seesAllClasses = $destination->isPersonal() || (int) $destination->owner_id === (int) $actor->getKey();
        $groups = [];
        $synthetic = [];
        $pending = 0;
        $signature = [];
        $unused = [];

        foreach ($names as $name) {
            $fromFile = $fileRowsByName[$name] ?? [];

            // Uma só disciplina com este nome no ficheiro: é dela (o que o restauro sempre fez), mesmo que a conta
            // tenha outra com o mesmo nome — o ficheiro identifica-a.
            if (count($fromFile) === 1) {
                continue;
            }

            $groupElements = array_values(array_filter($elements, fn (array $element): bool => $element['name'] === $name));
            // As disciplinas só do Ensino Superior só se oferecem quando todos os elementos do nome são do superior.
            $higher = collect($groupElements)->every(fn (array $element): bool => isset($higherYears[(string) ($canonical[$element['domain']][$element['index']]['academic_year_ulid'] ?? '')]));
            $destinationSubjects = array_values(array_filter($destinationByName->get($name, collect())->all(), fn (Subject $subject): bool => $higher || isset($schoolSubjectIds[(int) $subject->getKey()])));
            $candidates = $this->candidates($fromFile, $destinationSubjects, $actor, $seesAllClasses);

            if ($candidates === [] || ($fromFile === [] && count($candidates) < 2)) {
                continue;
            }

            $groupKey = $this->key('subject', $name);
            $sets = [];

            // 1.ª regra: um conjunto com elementos que já existem nesta conta é da disciplina deles.
            // A exclusão é um raciocínio sobre o que o FICHEIRO usava. Se algum elemento deste nome já existe na conta,
            // a disciplina que tem hoje pode não ser a do ficheiro: a exclusão deixa de ser segura, e pergunta-se.
            $exclusionSafe = $fileComplete && ! collect($groupElements)->contains(fn (array $element): bool => isset($existingSubjects[$element['domain'].':'.$element['ulid']]));

            foreach ($this->sets($groupElements, $canonical) as $set) {
                // Tudo o que o conjunto tem já existe na conta: nada dele é escrito e nada há a perguntar — mas conta
                // para as colisões e para o que fica sem uso.
                $hidden = collect($set)->every(fn (array $element): bool => isset($existingSubjects[$element['domain'].':'.$element['ulid']]));
                $automatic = $this->byExisting($set, $candidates, $existingSubjects);

                $sets[] = [
                    'key' => $this->key('elements', implode(',', array_map(fn (array $element): string => $element['domain'].':'.$element['ulid'], $set))),
                    'elements' => $set, 'automatic' => $automatic, 'reason' => $automatic === null ? null : 'existing', 'hidden' => $hidden,
                ];
            }

            // 2.ª regra, por exclusão (só com o ficheiro completo; ver o cabeçalho).
            if ($exclusionSafe) {
                $unresolved = array_keys(array_filter($sets, fn (array $set): bool => $set['automatic'] === null && ! $set['hidden']));
                $claimed = array_filter(array_column($sets, 'automatic'));
                $mustBeUsed = array_values(array_filter($fromFile, fn (array $row): bool => ! isset($referencedBySequences[(string) $row['ulid']]) && ! in_array('file:'.$row['ulid'], $claimed, true)));

                if (count($unresolved) === 1 && count($mustBeUsed) === 1 && isset($candidates['file:'.$mustBeUsed[0]['ulid']])) {
                    $sets[$unresolved[0]] = ['automatic' => 'file:'.$mustBeUsed[0]['ulid'], 'reason' => 'elimination'] + $sets[$unresolved[0]];
                }
            }

            // As escolhas do professor, e as junções impossíveis (que voltam a ficar por decidir).
            $resolution = [];

            foreach ($sets as $index => $set) {
                if ($set['hidden']) {
                    $resolution[$index] = $set['automatic'];

                    continue;
                }

                $chosen = $choices[$groupKey][$set['key']] ?? null;
                // Uma escolha explícita prevalece sobre a automática (só existe quando o conjunto foi mostrado com
                // opções, depois de uma junção impossível).
                // Um conjunto com elementos que já existem na conta fica com a disciplina deles: escolher outra (ou
                // «não restaurar») não mudaria nada no que já lá está, e a pré-visualização diria o contrário.
                $explicit = $set['reason'] !== 'existing' && is_string($chosen) && ($chosen === self::SKIP || isset($candidates[$chosen])) ? $chosen : null;

                if ($explicit === self::SKIP && ! $this->canSkip($set['elements'])) {
                    $explicit = null;
                }

                $resolution[$index] = $explicit ?? $set['automatic'];

                if ($explicit !== null && $set['automatic'] !== null && $explicit !== $set['automatic']) {
                    $sets[$index] = ['automatic' => null, 'reason' => null] + $set;
                }
            }

            $problems = [];

            $previous = [];

            foreach ($this->collisions($sets, $resolution, $canonical) as $index => $problem) {
                $problems[$problem] = true;

                // O que já existe na conta fica como está; reabre-se o outro lado da junção.
                if ($sets[$index]['reason'] === 'existing') {
                    continue;
                }

                // Com o outro lado já na conta, a escolha desfeita nunca pode voltar: não se marca de novo.
                $previous[$index] = str_starts_with($problem, (string) __('Já existe nesta conta')) ? null : $resolution[$index];
                $resolution[$index] = null;
                $sets[$index] = ['automatic' => null, 'reason' => null] + $sets[$index];
            }

            $components = [];
            $chosenCandidates = [];

            foreach ($sets as $index => $set) {
                $choice = $resolution[$index];

                // Um conjunto que já existe todo na conta: explica a disciplina dele, e nada mais (não se escreve, não
                // se pergunta, não se mostra).
                if ($set['hidden']) {
                    if ($choice !== null) {
                        $chosenCandidates[$choice] = true;
                    }

                    continue;
                }

                if ($choice === null) {
                    $pending++;
                } else {
                    $signature[$groupKey][$set['key']] = $choice;
                }

                if ($choice !== null && $choice !== self::SKIP) {
                    $chosenCandidates[$choice] = true;
                    $candidate = $candidates[$choice];

                    // A da conta (uma disciplina que o ficheiro não traz, ou que o ficheiro traz e a conta já tem
                    // com outros dados): as linhas ficam com a da conta.
                    if ($candidate['origin'] === 'destination' || $candidate['existing_id'] !== null) {
                        $synthetic['ulid:'.$candidate['ulid']] = [
                            'ulid' => $candidate['ulid'], 'name' => $name, 'classification' => 'existing', 'reason' => null,
                            'existing_id' => $candidate['existing_id'],
                        ];
                    }
                }

                foreach ($set['elements'] as $element) {
                    $canonical[$element['domain']][$element['index']] = $this->resolved($canonical[$element['domain']][$element['index']], $choice, $candidates);
                }

                $components[] = $this->describeSet($set['key'], $set['elements'], $canonical, $set['reason'], $choice) + [
                    // A escolha que a junção impossível desfez, para a janela a mostrar de novo em vez de a apagar.
                    'previous_choice' => $previous[$index] ?? null,
                    'can_skip' => $this->canSkip($set['elements']),
                ];
            }

            // Uma disciplina do ficheiro que nenhum conjunto ficou a usar (e que nenhuma sequência nem medida aponta)
            // não é criada — só depois de tudo decidido, para a pré-visualização não anunciar o que a escolha muda.
            $groupPending = collect($sets)->contains(fn (array $set, int $index): bool => ! $set['hidden'] && $resolution[$index] === null);

            foreach ($groupPending ? [] : $fromFile as $row) {
                if (! isset($chosenCandidates['file:'.$row['ulid']]) && ! isset($referencedBySequences[(string) $row['ulid']]) && ! isset($referencedByMeasures[(string) $row['ulid']])) {
                    $unused[] = (string) $row['ulid'];
                }
            }

            // Só se mostra um nome com alguma coisa a restaurar.
            if ($components === []) {
                continue;
            }

            $groups[] = [
                'key' => $groupKey,
                'name' => $name,
                'candidates' => array_values(array_map(fn (array $candidate): array => array_diff_key($candidate, ['existing_id' => true]), $candidates)),
                'components' => $components,
                'problems' => array_keys($problems),
                'needs_decision' => collect($components)->contains(fn (array $component): bool => $component['automatic'] === null),
            ];
        }

        ksort($signature);

        return ['canonical' => $canonical, 'synthetic' => $synthetic, 'groups' => $groups, 'pending' => $pending, 'signature' => $signature, 'unused_subject_ulids' => $unused];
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

                if (is_string($value) && (($value === self::SKIP && ($component['can_skip'] ?? true)) || in_array($value, $candidateKeys, true))) {
                    $accepted[$group['key']][$component['key']] = $value;
                }
            }
        }

        return $accepted;
    }

    /**
     * Whether a set may be left out: a set of domains without its profile (an earlier version of a profile
     * that changed subject) may not — the version would be restored without them.
     *
     * @param  list<array{domain: string, index: int, ulid: string, name: string}>  $elements
     */
    private function canSkip(array $elements): bool
    {
        return collect($elements)->contains(fn (array $element): bool => $element['domain'] !== 'domains') || ! $this->belongsToAVersion($elements);
    }

    /**
     * Whether some domain of a set of domains is weighted by a profile version of the file.
     *
     * @param  list<array{domain: string, index: int, ulid: string, name: string}>  $elements
     */
    private function belongsToAVersion(array $elements): bool
    {
        return $this->versionDomainUlids !== [] && collect($elements)->contains(fn (array $element): bool => isset($this->versionDomainUlids[$element['ulid']]));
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
     * @param  array<string, mixed>  $canonical
     * @return array<string, true>
     */
    private function higherYearUlids(array $canonical): array
    {
        $ulids = [];

        foreach ($canonical['academic_years'] ?? [] as $year) {
            if (is_array($year) && is_string($year['ulid'] ?? null) && ($year['education_level'] ?? 'school') === 'higher') {
                $ulids[$year['ulid']] = true;
            }
        }

        return $ulids;
    }

    /**
     * The candidates of one name, by key. See the class header for which ones.
     *
     * @param  list<array<string, mixed>>  $fileRows
     * @param  list<Subject>  $destinationSubjects
     * @return array<string, array{key: string, ulid: string, code: string|null, origin: string, existing_id: int|null, in_destination: bool, destination_classes: list<string>}>
     */
    private function candidates(array $fileRows, array $destinationSubjects, User $actor, bool $seesAllClasses): array
    {
        $candidates = [];
        $taken = [];

        foreach ($fileRows as $row) {
            $classification = $row['classification'] ?? null;
            $existingId = isset($row['existing_id']) && in_array($classification, ['existing', 'conflict'], true) ? (int) $row['existing_id'] : null;

            // Uma que o restauro não consegue usar (recusada, ou em conflito sem correspondência na conta) nunca se oferece.
            if ($classification !== 'new' && $existingId === null) {
                continue;
            }

            $existing = $existingId === null ? null : Subject::query()->find($existingId);
            $taken[$existingId ?? 0] = true;
            $candidates['file:'.$row['ulid']] = [
                'key' => 'file:'.$row['ulid'], 'ulid' => (string) $row['ulid'],
                'code' => $existing instanceof Subject ? $existing->code : (is_string($row['code'] ?? null) ? $row['code'] : null),
                'origin' => 'file', 'existing_id' => $existingId, 'in_destination' => $existingId !== null,
                'destination_classes' => $existingId === null ? [] : $this->destinationClasses($existingId, $actor, $seesAllClasses),
            ];
        }

        foreach ($destinationSubjects as $subject) {
            if (isset($taken[(int) $subject->getKey()])) {
                continue;
            }

            $candidates['destination:'.$subject->ulid] = [
                'key' => 'destination:'.$subject->ulid, 'ulid' => (string) $subject->ulid, 'code' => $subject->code,
                'origin' => 'destination', 'existing_id' => (int) $subject->getKey(), 'in_destination' => true,
                'destination_classes' => $this->destinationClasses((int) $subject->getKey(), $actor, $seesAllClasses),
            ];
        }

        return $candidates;
    }

    /**
     * Up to five labels of the destination's classes of a subject that the person may see (what helps to
     * recognise it): all of them in a personal account or for the head of an institution; otherwise only
     * the classes the person teaches.
     *
     * @return list<string>
     */
    private function destinationClasses(int $subjectId, User $actor, bool $seesAllClasses): array
    {
        return array_values(SchoolClass::query()->where('subject_id', $subjectId)
            ->when(! $seesAllClasses, fn ($query) => $query->taughtBy($actor))
            ->orderBy('label')->limit(5)->pluck('label')->map(fn ($label): string => (string) $label)->all());
    }

    /**
     * The elements of one name, in sets that have to share a subject: a profile with its domains, a domain
     * with its parent. A class is a set on its own.
     *
     * @param  list<array{domain: string, index: int, ulid: string, name: string}>  $elements
     * @param  array<string, mixed>  $canonical
     * @return list<list<array{domain: string, index: int, ulid: string, name: string}>>
     */
    private function sets(array $elements, array $canonical): array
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

        // O perfil junta-se aos domínios de TODAS as suas versões — salvo prova de que não podem ser da mesma
        // disciplina: dois domínios diferentes com o mesmo código (o índice único é por organização, disciplina e
        // código). Isso só acontece quando o perfil mudou de disciplina; então o perfil fica com os domínios da
        // versão mais recente e cada versão anterior forma um conjunto próprio, com o nome do perfil e a versão.
        $profileOfVersion = $this->profileOfVersion($canonical);
        $latestVersion = $this->latestVersionOfProfile($canonical);
        $domainsOfVersion = [];

        foreach ($canonical['profile_version_domains'] ?? [] as $weight) {
            $version = is_array($weight) ? (string) ($weight['version_ulid'] ?? '') : '';

            if (isset($profileOfVersion[$version]) && is_string($weight['domain_ulid'] ?? null)) {
                $domainsOfVersion[$version][] = $weight['domain_ulid'];
            }
        }

        $codeOf = [];

        foreach ($canonical['domains'] ?? [] as $domain) {
            if (is_array($domain) && is_string($domain['ulid'] ?? null)) {
                $codeOf[$domain['ulid']] = mb_strtolower(Str::ascii((string) ($domain['code'] ?? '')));
            }
        }

        $versionsOfProfile = [];

        foreach ($domainsOfVersion as $version => $domainUlids) {
            $versionsOfProfile[$profileOfVersion[$version]][] = $version;
        }

        $numberOf = [];

        foreach ($canonical['assessment_profile_versions'] ?? [] as $version) {
            if (is_array($version) && is_string($version['ulid'] ?? null)) {
                $numberOf[$version['ulid']] = (int) ($version['version_number'] ?? 0);
            }
        }

        // 1.º: os domínios de cada versão entre si, e cada domínio com o seu pai (pertencem à mesma disciplina).
        foreach ($domainsOfVersion as $domainUlids) {
            foreach ($domainUlids as $domainUlid) {
                $union('domains:'.$domainUlids[0], 'domains:'.$domainUlid);
            }
        }

        foreach ($canonical['domains'] ?? [] as $domain) {
            if (is_array($domain) && is_string($domain['ulid'] ?? null) && is_string($domain['parent_domain_ulid'] ?? null)) {
                $union('domains:'.$domain['ulid'], 'domains:'.$domain['parent_domain_ulid']);
            }
        }

        // 2.º: da versão mais recente para trás, o perfil junta-se ao conjunto dos domínios de cada versão enquanto
        // esse conjunto INTEIRO não trouxer um código que o perfil já tem noutro domínio.
        foreach ($versionsOfProfile as $profile => $versions) {
            usort($versions, fn (string $left, string $right): int => ($numberOf[$right] ?? 0) <=> ($numberOf[$left] ?? 0));
            $codesWithProfile = [];

            foreach ($versions as $version) {
                $first = 'domains:'.$domainsOfVersion[$version][0];

                if (! isset($byKey[$first])) {
                    continue;
                }

                $root = $find($first);
                $component = array_values(array_filter(array_keys($byKey), fn (string $key): bool => str_starts_with($key, 'domains:') && $find($key) === $root));
                $conflicts = collect($component)->contains(function (string $key) use ($codeOf, $codesWithProfile): bool {
                    $ulid = substr($key, strlen('domains:'));
                    $code = $codeOf[$ulid] ?? $ulid;

                    return isset($codesWithProfile[$code]) && $codesWithProfile[$code] !== $ulid;
                });

                if ($conflicts && ($latestVersion[$profile] ?? null) !== $version) {
                    continue;
                }

                $union('assessment_profiles:'.$profile, $first);

                foreach ($component as $key) {
                    $ulid = substr($key, strlen('domains:'));
                    $codesWithProfile[$codeOf[$ulid] ?? $ulid] = $ulid;
                }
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
     * The most recent version of each profile (the highest number).
     *
     * @param  array<string, mixed>  $canonical
     * @return array<string, string> profile ulid => version ulid
     */
    private function latestVersionOfProfile(array $canonical): array
    {
        $latest = [];
        $numbers = [];

        foreach ($canonical['assessment_profile_versions'] ?? [] as $version) {
            if (! is_array($version) || ! is_string($version['ulid'] ?? null) || ! is_string($version['profile_ulid'] ?? null)) {
                continue;
            }

            $number = (int) ($version['version_number'] ?? 0);

            if (! isset($numbers[$version['profile_ulid']]) || $number > $numbers[$version['profile_ulid']]) {
                $numbers[$version['profile_ulid']] = $number;
                $latest[$version['profile_ulid']] = $version['ulid'];
            }
        }

        return $latest;
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return array<string, string> version ulid => profile ulid
     */
    private function profileOfVersion(array $canonical): array
    {
        $profiles = [];

        foreach ($canonical['assessment_profile_versions'] ?? [] as $version) {
            if (is_array($version) && is_string($version['ulid'] ?? null) && is_string($version['profile_ulid'] ?? null)) {
                $profiles[$version['ulid']] = $version['profile_ulid'];
            }
        }

        return $profiles;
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

            foreach ($model::query()->withoutGlobalScope('organization')->where('organization_id', $destination->getKey())->whereIn('ulid', $ulids)->whereNotNull('subject_id')->get(['ulid', 'subject_id']) as $row) {
                $found[$domain.':'.$row->ulid] = (int) $row->subject_id;
            }
        }

        return $found;
    }

    /**
     * The one candidate the set belongs to for certain (rule 1), or null.
     *
     * @param  list<array{domain: string, index: int, ulid: string, name: string}>  $set
     * @param  array<string, array<string, mixed>>  $candidates
     * @param  array<string, int>  $existingSubjects
     */
    private function byExisting(array $set, array $candidates, array $existingSubjects): ?string
    {
        $subjectIds = array_values(array_unique(array_filter(array_map(fn (array $element): ?int => $existingSubjects[$element['domain'].':'.$element['ulid']] ?? null, $set))));

        if (count($subjectIds) !== 1) {
            return null;
        }

        $matching = array_keys(array_filter($candidates, fn (array $candidate): bool => $candidate['existing_id'] === $subjectIds[0]));

        return count($matching) === 1 ? $matching[0] : null;
    }

    /**
     * The sets that, taken to the same subject, would put two elements with the same identity there (what the
     * database would refuse halfway through the restore): set index => the reason, in the teacher's words.
     *
     * @param  list<array{key: string, elements: list<array{domain: string, index: int, ulid: string, name: string}>, automatic: string|null, reason: string|null, hidden: bool}>  $sets
     * @param  array<int, string|null>  $resolution
     * @param  array<string, mixed>  $canonical
     * @return array<int, string>
     */
    private function collisions(array $sets, array $resolution, array $canonical): array
    {
        /** @var array<string, array{what: string, elements: list<string>, sets: list<int>}> $seen */
        $seen = [];

        foreach ($sets as $index => $set) {
            $choice = $resolution[$index] ?? null;

            if ($choice === null || $choice === self::SKIP) {
                continue;
            }

            foreach ($set['elements'] as $element) {
                $row = $canonical[$element['domain']][$element['index']];
                $year = (string) ($row['academic_year_ulid'] ?? $row['academic_year'] ?? '');
                // Como o MySQL compara (`utf8mb4_unicode_ci`: sem maiúsculas nem acentos). Sem ano, não há colisão:
                // o índice aceita vários NULL.
                $fold = fn (mixed $value): string => mb_strtolower(Str::ascii((string) $value));
                [$what, $identity] = match ($element['domain']) {
                    'domains' => ['o domínio «'.($row['name'] ?? '').'»', $fold($row['code'] ?? '')],
                    'assessment_profiles' => ['o perfil «'.($row['name'] ?? '').'»', $year === '' ? null : $year.'|'.$fold($row['name'] ?? '')],
                    default => ['a turma «'.($row['label'] ?? '').'»', $year === '' ? null : $year.'|'.$fold($row['label'] ?? '')],
                };

                if ($identity === null) {
                    continue;
                }

                $key = $choice."\0".$element['domain']."\0".$identity;
                $seen[$key]['what'] = $what;
                $seen[$key]['elements'][] = $element['domain'].':'.$element['ulid'];
                $seen[$key]['sets'][] = $index;
            }
        }

        $colliding = [];

        foreach ($seen as $entry) {
            // Dois elementos diferentes com a mesma identidade na mesma disciplina — de dois conjuntos, ou do mesmo.
            if (count(array_unique($entry['elements'])) < 2) {
                continue;
            }

            $indexes = array_values(array_unique($entry['sets']));

            $withExisting = collect($indexes)->contains(fn (int $index): bool => $sets[$index]['hidden']);

            foreach ($indexes as $index) {
                $colliding[$index] = $withExisting
                    ? (string) __('Já existe nesta conta, nessa disciplina, :what igual. Escolha outra disciplina ou, se puder, não o restaure.', ['what' => $entry['what']])
                    : (string) __('Duas escolhas juntam na mesma disciplina elementos que não podem ficar juntos (:what aparece nos dois). Escolha disciplinas diferentes ou, se puder, não restaure um deles.', ['what' => $entry['what']]);
            }
        }

        return $colliding;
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

        // Levada para uma disciplina que a conta já tem: nunca se funde, pelo nome, com o que lá existe.
        return array_merge($row, ['subject_ulid' => $candidates[$choice]['ulid']], $candidates[$choice]['origin'] === 'destination' ? ['subject_joined' => true] : []);
    }

    /**
     * What the teacher needs to decide, and nothing else: the classes (year, number of students, the profile
     * they use), the profiles (year, the classes that use them) and the domains of the set. Never a student's
     * name.
     *
     * @param  list<array{domain: string, index: int, ulid: string, name: string}>  $set
     * @param  array<string, mixed>  $canonical
     * @return array<string, mixed>
     */
    private function describeSet(string $key, array $set, array $canonical, ?string $automatic, ?string $choice): array
    {
        $studentsByClass = [];

        foreach (is_array($canonical['enrollments'] ?? null) ? $canonical['enrollments'] : [] as $enrollment) {
            if (is_array($enrollment) && is_string($enrollment['class_ulid'] ?? null)) {
                $studentsByClass[$enrollment['class_ulid']] = ($studentsByClass[$enrollment['class_ulid']] ?? 0) + 1;
            }
        }

        $profileOfVersion = $this->profileOfVersion($canonical);
        $profileNames = [];

        foreach ($canonical['assessment_profiles'] ?? [] as $profile) {
            if (is_array($profile) && is_string($profile['ulid'] ?? null)) {
                $profileNames[$profile['ulid']] = (string) ($profile['name'] ?? '');
            }
        }

        $classesOfProfile = [];

        foreach ($canonical['classes'] ?? [] as $class) {
            $profile = is_array($class) ? ($profileOfVersion[(string) ($class['assessment_profile_version_ulid'] ?? '')] ?? null) : null;

            if ($profile !== null) {
                $classesOfProfile[$profile][] = (string) ($class['label'] ?? '');
            }
        }

        $rowOf = fn (array $element): array => $canonical[$element['domain']][$element['index']];
        $year = fn (array $row): ?string => is_string($row['academic_year'] ?? null) ? $row['academic_year'] : null;

        return [
            'key' => $key,
            // Como ficou resolvido sem o professor: 'existing' (já existe nesta conta) ou 'elimination'; null = escolha.
            'automatic' => $automatic,
            'choice' => $choice,
            'classes' => array_values(array_map(function (array $element) use ($rowOf, $year, $studentsByClass, $profileOfVersion, $profileNames): array {
                $row = $rowOf($element);
                $profile = $profileOfVersion[(string) ($row['assessment_profile_version_ulid'] ?? '')] ?? null;

                return [
                    'label' => (string) ($row['label'] ?? ''), 'academic_year' => $year($row), 'students' => (int) ($studentsByClass[$element['ulid']] ?? 0),
                    'profile' => $profile === null ? null : ($profileNames[$profile] ?? null),
                    'profile_key' => $profile === null ? null : $this->key('profile', $profile),
                ];
            }, array_filter($set, fn (array $element): bool => $element['domain'] === 'classes'))),
            'profiles' => array_values(array_map(fn (array $element): array => [
                'key' => $this->key('profile', $element['ulid']),
                'name' => (string) ($rowOf($element)['name'] ?? ''), 'academic_year' => $year($rowOf($element)),
                'classes' => $classesOfProfile[$element['ulid']] ?? [],
            ], array_filter($set, fn (array $element): bool => $element['domain'] === 'assessment_profiles'))),
            'domains' => array_values(array_map(fn (array $element): string => (string) ($rowOf($element)['name'] ?? ''), array_filter($set, fn (array $element): bool => $element['domain'] === 'domains'))),
            // Domínios sem o seu perfil (a versão anterior de um perfil que mudou de disciplina): de que perfil e versão são.
            'context' => $this->versionsOfDomains($set, $canonical, $profileNames),
        ];
    }

    /**
     * «Perfil «X», versão N» for the domains of a set that has no profile and no class.
     *
     * @param  list<array{domain: string, index: int, ulid: string, name: string}>  $set
     * @param  array<string, mixed>  $canonical
     * @param  array<string, string>  $profileNames
     * @return list<string>
     */
    private function versionsOfDomains(array $set, array $canonical, array $profileNames): array
    {
        if (collect($set)->contains(fn (array $element): bool => $element['domain'] !== 'domains')) {
            return [];
        }

        $domainUlids = array_flip(array_column($set, 'ulid'));
        $versions = [];

        foreach ($canonical['assessment_profile_versions'] ?? [] as $version) {
            if (is_array($version) && is_string($version['ulid'] ?? null)) {
                $versions[$version['ulid']] = $version;
            }
        }

        $labels = [];

        foreach ($canonical['profile_version_domains'] ?? [] as $weight) {
            $version = is_array($weight) ? ($versions[(string) ($weight['version_ulid'] ?? '')] ?? null) : null;

            if ($version !== null && isset($domainUlids[(string) ($weight['domain_ulid'] ?? '')])) {
                $labels[] = (string) __('Perfil «:name», versão :number', ['name' => $profileNames[(string) ($version['profile_ulid'] ?? '')] ?? '', 'number' => (string) ($version['version_number'] ?? '')]);
            }
        }

        return array_values(array_unique($labels));
    }

    private function key(string $kind, string $value): string
    {
        return $kind.'-'.substr(hash('sha256', $value), 0, 16);
    }
}
