<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Info } from '@lucide/vue';
import { computed, reactive } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

type Profile = {
    ulid: string;
    name: string;
    subject: string;
    grade_levels_label: string;
    exists: boolean;
};
type Group = {
    year: { ulid: string; label: string };
    profiles: Profile[];
};
type Sequence = {
    ulid: string;
    name: string;
    subject: string;
    grade_level: string | null;
    items_count: number;
    exists: boolean;
};
type SequenceGroup = {
    year: { ulid: string; label: string };
    sequences: Sequence[];
};
type SchoolClassCandidate = {
    ulid: string;
    label: string;
    subject: string;
    grade_level: string | null;
    suggested_grade_level: string | null;
    exists: boolean;
};
type ClassGroup = {
    year: { ulid: string; label: string };
    classes: SchoolClassCandidate[];
};
type ClassRow = { source: string; label: string; grade_level: string };

const props = withDefaults(
    defineProps<{
        targetYear: { ulid: string; label: string };
        /** O que a pessoa pode preparar: só se mostra o bloco que lhe cabe. */
        can?: { profiles: boolean; sequences: boolean; classes: boolean };
        groups?: Group[];
        sequenceGroups?: SequenceGroup[];
        classGroups?: ClassGroup[];
        /** Ano encerrado ou arquivado: a razão por que cada bloco não recebe nada novo (o servidor recusa-o). */
        profilesBlocked?: string | null;
        sequencesBlocked?: string | null;
        classesBlocked?: string | null;
    }>(),
    {
        can: () => ({ profiles: true, sequences: false, classes: false }),
        groups: () => [],
        sequenceGroups: () => [],
        classGroups: () => [],
        profilesBlocked: null,
        sequencesBlocked: null,
        classesBlocked: null,
    },
);

const form = useForm<{ profiles: string[]; sequences: string[]; classes: ClassRow[] }>({
    profiles: [],
    sequences: [],
    classes: [],
});

// Um rascunho por turma candidata (designação e ano de escolaridade editáveis);
// só segue no pedido a que estiver marcada.
const classDrafts = reactive<Record<string, ClassRow>>(
    Object.fromEntries(
        props.classGroups.flatMap((group) =>
            group.classes.map((candidate) => [
                candidate.ulid,
                { source: candidate.ulid, label: candidate.label, grade_level: candidate.suggested_grade_level ?? '' },
            ]),
        ),
    ),
);

const selectableProfiles = computed(() =>
    props.groups.flatMap((group) => group.profiles.filter((profile) => !profile.exists)),
);
const hasProfiles = computed(() => props.groups.length > 0);
const hasSequences = computed(() => props.sequenceGroups.length > 0);
const hasClasses = computed(() => props.classGroups.length > 0);
const selectedCount = computed(() => form.profiles.length + form.sequences.length + form.classes.length);

function isClassSelected(ulid: string): boolean {
    return form.classes.some((row) => row.source === ulid);
}

function toggleClass(ulid: string, checked: boolean): void {
    form.classes = checked
        ? [...form.classes, classDrafts[ulid]]
        : form.classes.filter((row) => row.source !== ulid);
}

function submit(): void {
    form.post(`/academic-years/${props.targetYear.ulid}/prepare`);
}
</script>

<template>
    <Head :title="`Preparar ${targetYear.label}`" />

    <div
        class="mx-auto w-full max-w-3xl space-y-6 p-4"
        data-test="prepare-year"
    >
        <div>
            <Link
                href="/academic-years"
                class="inline-flex min-h-11 items-center gap-1 text-sm text-primary hover:underline sm:min-h-0"
            >
                <ArrowLeft class="size-4" /> Voltar aos anos letivos
            </Link>
        </div>

        <Heading
            :title="`Preparar o ano letivo ${targetYear.label}`"
            description="Reutilize, se quiser, perfis de avaliação, sequências de aulas e turmas de outros anos. É opcional e nenhum passo é obrigatório."
        />

        <div
            class="flex items-start gap-3 rounded-lg border border-primary/25 bg-primary/5 p-4 text-sm"
            data-test="not-carried-over"
        >
            <Info class="mt-0.5 size-4 shrink-0 text-primary" />
            <div class="space-y-2">
                <p v-if="can.profiles">
                    Cada perfil escolhido é copiado para
                    {{ targetYear.label }} com os critérios e domínios, as
                    ponderações, a escala e as regras. As cópias ficam
                    <strong>em preparação</strong>, para as rever e tornar
                    disponíveis quando quiser.
                </p>
                <p v-if="can.sequences">
                    As sequências escolhidas são copiadas com o nome, a
                    disciplina, o ano de escolaridade e os passos; as originais
                    ficam como estão e a cópia não fica ligada a nenhuma aula.
                </p>
                <p v-if="can.classes">
                    As turmas escolhidas nascem <strong>em preparação</strong>,
                    sem alunos, com a disciplina, o ano de escolaridade e a
                    designação que indicar.
                </p>
                <p>
                    <strong>Nunca se copiam</strong> alunos, inscrições,
                    classificações, pontuações, registos, medidas,
                    comentários e intervenções.
                </p>
                <p v-if="can.profiles">
                    As escalas pertencem à organização e não a cada ano: não
                    são copiadas, os perfis reutilizados usam a mesma escala.
                </p>
            </div>
        </div>

        <form class="space-y-8" @submit.prevent="submit">
            <!-- Perfis de avaliação -->
            <section v-if="can.profiles" class="space-y-3" data-test="block-profiles">
                <h2 class="text-lg font-semibold">Perfis de avaliação</h2>

                <p
                    v-if="profilesBlocked"
                    class="text-sm text-muted-foreground"
                    data-test="profiles-blocked"
                >
                    {{ profilesBlocked }}
                </p>

                <p
                    v-else-if="!hasProfiles"
                    class="text-sm text-muted-foreground"
                    data-test="nothing-to-reuse"
                >
                    Não há perfis disponíveis noutros anos letivos para reutilizar.
                </p>

                <template v-else>
                    <section
                        v-for="group in groups"
                        :key="group.year.ulid"
                        class="space-y-2"
                        :data-test="`year-${group.year.ulid}`"
                    >
                        <h3 class="text-base font-semibold">{{ group.year.label }}</h3>
                        <ul
                            class="divide-y divide-border rounded-lg border border-border"
                        >
                            <li
                                v-for="profile in group.profiles"
                                :key="profile.ulid"
                                class="text-sm"
                                data-test="prepare-profile"
                            >
                                <label
                                    class="flex min-h-11 items-center gap-3 px-4 py-2"
                                    :class="profile.exists ? 'opacity-70' : 'cursor-pointer'"
                                >
                                    <input
                                        v-model="form.profiles"
                                        type="checkbox"
                                        class="size-5"
                                        :value="profile.ulid"
                                        :disabled="profile.exists"
                                    />
                                    <span class="flex-1">
                                        <span class="font-medium">{{ profile.name }}</span>
                                        <span class="block text-muted-foreground">
                                            {{ profile.subject
                                            }}<template v-if="profile.grade_levels_label">
                                                · {{ profile.grade_levels_label }}</template
                                            >
                                        </span>
                                    </span>
                                    <Badge
                                        v-if="profile.exists"
                                        variant="secondary"
                                        data-test="already-exists"
                                    >
                                        Já existe neste ano
                                    </Badge>
                                </label>
                            </li>
                        </ul>
                    </section>
                    <p
                        v-if="selectableProfiles.length === 0"
                        class="text-sm text-muted-foreground"
                    >
                        Todos os perfis já existem neste ano.
                    </p>
                    <InputError :message="form.errors.profiles" />
                </template>
            </section>

            <!-- Sequências de aulas -->
            <section v-if="can.sequences" class="space-y-3" data-test="block-sequences">
                <h2 class="text-lg font-semibold">Sequências de aulas</h2>

                <p
                    v-if="sequencesBlocked"
                    class="text-sm text-muted-foreground"
                    data-test="sequences-blocked"
                >
                    {{ sequencesBlocked }}
                </p>

                <p
                    v-else-if="!hasSequences"
                    class="text-sm text-muted-foreground"
                    data-test="no-sequences"
                >
                    Não tem sequências de aulas noutros anos letivos para copiar.
                </p>

                <template v-else>
                    <section
                        v-for="group in sequenceGroups"
                        :key="group.year.ulid"
                        class="space-y-2"
                        :data-test="`sequence-year-${group.year.ulid}`"
                    >
                        <h3 class="text-base font-semibold">{{ group.year.label }}</h3>
                        <ul
                            class="divide-y divide-border rounded-lg border border-border"
                        >
                            <li
                                v-for="sequence in group.sequences"
                                :key="sequence.ulid"
                                class="text-sm"
                                data-test="prepare-sequence"
                            >
                                <label
                                    class="flex min-h-11 items-center gap-3 px-4 py-2"
                                    :class="sequence.exists ? 'opacity-70' : 'cursor-pointer'"
                                >
                                    <input
                                        v-model="form.sequences"
                                        type="checkbox"
                                        class="size-5"
                                        :value="sequence.ulid"
                                        :disabled="sequence.exists"
                                    />
                                    <span class="flex-1">
                                        <span class="font-medium">{{ sequence.name }}</span>
                                        <span class="block text-muted-foreground">
                                            {{ sequence.subject
                                            }}<template v-if="sequence.grade_level">
                                                · {{ sequence.grade_level }}</template
                                            >
                                            · {{ sequence.items_count }}
                                            {{ sequence.items_count === 1 ? 'passo' : 'passos' }}
                                        </span>
                                    </span>
                                    <Badge
                                        v-if="sequence.exists"
                                        variant="secondary"
                                        data-test="already-exists"
                                    >
                                        Já existe neste ano
                                    </Badge>
                                </label>
                            </li>
                        </ul>
                    </section>
                    <InputError :message="form.errors.sequences" />
                </template>
            </section>

            <!-- Turmas -->
            <section v-if="can.classes" class="space-y-3" data-test="block-classes">
                <h2 class="text-lg font-semibold">Turmas</h2>

                <p
                    v-if="classesBlocked"
                    class="text-sm text-muted-foreground"
                    data-test="classes-blocked"
                >
                    {{ classesBlocked }}
                </p>

                <p
                    v-else-if="!hasClasses"
                    class="text-sm text-muted-foreground"
                    data-test="no-classes"
                >
                    Não tem turmas noutros anos letivos a partir das quais criar.
                </p>

                <template v-else>
                    <p class="text-sm text-muted-foreground">
                        As turmas ficam em preparação e sem alunos. O ano de
                        escolaridade sugerido é o seguinte ao da turma de origem
                        (em branco se não for numérico) e pode alterá-lo. Se o
                        ano de destino tiver um único perfil disponível para a
                        disciplina e o ano de escolaridade, a turma fica já
                        associada a ele; caso contrário, associa-o depois, na
                        turma.
                    </p>
                    <section
                        v-for="group in classGroups"
                        :key="group.year.ulid"
                        class="space-y-2"
                        :data-test="`class-year-${group.year.ulid}`"
                    >
                        <h3 class="text-base font-semibold">{{ group.year.label }}</h3>
                        <ul
                            class="divide-y divide-border rounded-lg border border-border"
                        >
                            <li
                                v-for="candidate in group.classes"
                                :key="candidate.ulid"
                                class="text-sm"
                                data-test="prepare-class"
                            >
                                <label
                                    class="flex min-h-11 items-center gap-3 px-4 py-2"
                                    :class="candidate.exists ? 'opacity-70' : 'cursor-pointer'"
                                >
                                    <input
                                        type="checkbox"
                                        class="size-5"
                                        :checked="isClassSelected(candidate.ulid)"
                                        :disabled="candidate.exists"
                                        @change="toggleClass(candidate.ulid, ($event.target as HTMLInputElement).checked)"
                                    />
                                    <span class="flex-1">
                                        <span class="font-medium">{{ candidate.label }}</span>
                                        <span class="block text-muted-foreground">
                                            {{ candidate.subject
                                            }}<template v-if="candidate.grade_level">
                                                · {{ candidate.grade_level }}</template
                                            >
                                        </span>
                                    </span>
                                    <Badge
                                        v-if="candidate.exists"
                                        variant="secondary"
                                        data-test="already-exists"
                                    >
                                        Já existe neste ano
                                    </Badge>
                                </label>
                                <div
                                    v-if="isClassSelected(candidate.ulid)"
                                    class="grid gap-3 px-4 pb-3 sm:grid-cols-2"
                                    data-test="class-fields"
                                >
                                    <label class="space-y-1">
                                        <span class="text-muted-foreground">Designação em {{ targetYear.label }}</span>
                                        <Input
                                            v-model="classDrafts[candidate.ulid].label"
                                            class="min-h-11 md:min-h-0"
                                            maxlength="64"
                                            data-test="class-label"
                                        />
                                    </label>
                                    <label class="space-y-1">
                                        <span class="text-muted-foreground">Ano de escolaridade</span>
                                        <Input
                                            v-model="classDrafts[candidate.ulid].grade_level"
                                            class="min-h-11 md:min-h-0"
                                            maxlength="16"
                                            placeholder="Em branco"
                                            data-test="class-grade"
                                        />
                                    </label>
                                </div>
                            </li>
                        </ul>
                    </section>
                    <InputError :message="form.errors.classes" />
                    <InputError :message="(form.errors as Record<string, string | undefined>).limit" />
                </template>
            </section>

            <div v-if="hasProfiles || hasSequences || hasClasses" class="flex flex-wrap items-center gap-3">
                <Button
                    type="submit"
                    class="min-h-11 md:min-h-0"
                    :disabled="form.processing || selectedCount === 0"
                    data-test="prepare-submit"
                >
                    {{ form.processing ? 'A preparar…' : 'Preparar com o que escolhi' }}
                </Button>
            </div>
        </form>

        <section class="space-y-2 text-sm" data-test="class-links">
            <h3 class="text-base font-semibold">Turmas e alunos</h3>
            <p class="text-muted-foreground">
                Os alunos criam-se ou importam-se à parte, quando lhe
                convier. As turmas também se criam uma a uma.
            </p>
            <div class="flex flex-wrap gap-2">
                <Button
                    as-child
                    variant="outline"
                    size="sm"
                    class="min-h-11 md:min-h-0"
                >
                    <Link href="/classes/create">Criar uma turma</Link>
                </Button>
                <Button
                    as-child
                    variant="outline"
                    size="sm"
                    class="min-h-11 md:min-h-0"
                >
                    <Link href="/classes">Ver as turmas (importar alunos)</Link>
                </Button>
            </div>
        </section>
    </div>
</template>
