<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronDown, ChevronRight, Footprints, Pencil } from '@lucide/vue';
import { computed, reactive } from 'vue';
import StudentAvatar from '@/components/StudentAvatar.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { statusToneClasses } from '@/lib/statusTone';

/** Um aluno dentro de UM grupo: a mesma pessoa (mesmo `student_ulid`) em todos os grupos onde está. */
export type GroupStudent = {
    student_ulid: string;
    name: string;
    pseudonym: string;
    photo_url: string | null;
    enrollment_ulid: string | null;
    class_number: number | null;
    status_label: string;
    is_current: boolean;
    can_edit_identification: boolean;
    accompaniment_href: string | null;
};

export type StudentGroup = {
    key: string;
    kind: 'class' | 'accompanied';
    class_ulid: string | null;
    label: string;
    subject: string | null;
    academic_year: string | null;
    count: number;
    students: GroupStudent[];
};

const props = defineProps<{
    groups: StudentGroup[];
    /** «Afinar nesta lista»: parte do nome, já sem acentos nem maiúsculas. */
    needle: string;
    canFollowUp: boolean;
    canOpenClasses: boolean;
    /** O painel com a sua pesquisa, para onde a edição volta. */
    returnPath: string;
}>();

/** Poucos grupos abrem-se de início; muitos ficam fechados — abre-se o que se procura. */
const OPEN_BY_DEFAULT_UP_TO = 3;

const open = reactive<Record<string, boolean>>({});

const openByDefault = computed(() => props.groups.length <= OPEN_BY_DEFAULT_UP_TO);

function isOpen(group: StudentGroup): boolean {
    return open[group.key] ?? openByDefault.value;
}

function toggle(group: StudentGroup): void {
    open[group.key] = !isOpen(group);
}

function setAll(value: boolean): void {
    for (const group of props.groups) {
        open[group.key] = value;
    }
}

function fold(value: string): string {
    return value
        .normalize('NFD')
        .replace(/[̀-ͯ]/gu, '')
        .toLowerCase()
        .trim();
}

function visible(group: StudentGroup): GroupStudent[] {
    if (props.needle === '') {
        return group.students;
    }

    return group.students.filter(
        (student) => fold(student.name).includes(props.needle) || fold(student.pseudonym).includes(props.needle),
    );
}

function identificationHref(student: GroupStudent): string {
    return `/students/${student.student_ulid}/identificacao?voltar=${encodeURIComponent(props.returnPath)}`;
}

/** O nome leva a editar quando se pode; senão ao destino de sempre; senão é texto. */
function nameHref(group: StudentGroup, student: GroupStudent): string | null {
    if (student.can_edit_identification) {
        return identificationHref(student);
    }

    if (group.kind === 'class' && props.canFollowUp && student.enrollment_ulid) {
        return `/classes/${group.class_ulid}/evolucao/${student.enrollment_ulid}`;
    }

    return student.accompaniment_href;
}
</script>

<template>
    <div class="space-y-3" data-testid="student-groups">
        <div class="flex justify-end gap-1">
            <Button variant="ghost" size="sm" @click="setAll(true)">Abrir todas</Button>
            <Button variant="ghost" size="sm" @click="setAll(false)">Fechar todas</Button>
        </div>

        <section v-for="group in groups" :key="group.key" class="rounded-lg border border-border" :data-group="group.key">
            <h2 class="m-0">
                <button
                    type="button"
                    class="flex w-full items-center gap-2 rounded-lg px-4 py-3 text-left text-sm hover:bg-muted/40"
                    :aria-expanded="isOpen(group)"
                    @click="toggle(group)"
                >
                    <component :is="isOpen(group) ? ChevronDown : ChevronRight" class="size-4 shrink-0" aria-hidden="true" />
                    <span class="font-medium">{{ group.label }}</span>
                    <span v-if="group.subject" class="text-xs text-muted-foreground">
                        · {{ group.subject }} · {{ group.academic_year }}
                    </span>
                    <Badge variant="secondary" class="ml-auto">
                        {{ group.count }} {{ group.count === 1 ? 'aluno' : 'alunos' }}
                    </Badge>
                </button>
            </h2>

            <div v-show="isOpen(group)" class="border-t border-border">
                <div v-if="group.kind === 'class' && canOpenClasses" class="flex justify-end px-4 pt-2">
                    <Button as-child variant="ghost" size="sm">
                        <Link :href="`/classes/${group.class_ulid}`">Abrir turma</Link>
                    </Button>
                </div>

                <p v-if="visible(group).length === 0" class="px-4 py-3 text-sm text-muted-foreground">
                    Nenhum aluno deste grupo corresponde ao que escreveu.
                </p>

                <ul v-else class="divide-y divide-border">
                    <li v-for="student in visible(group)" :key="student.student_ulid" class="flex flex-wrap items-center gap-3 px-4 py-2.5">
                        <StudentAvatar :photo-url="student.photo_url" :student-name="student.name" zoomable />

                        <span class="min-w-0 flex-1">
                            <Link
                                v-if="nameHref(group, student)"
                                :href="nameHref(group, student) as string"
                                class="block font-medium hover:underline"
                            >
                                {{ student.name }}
                            </Link>
                            <span v-else class="block font-medium">{{ student.name }}</span>
                            <span class="block font-mono text-xs text-muted-foreground">
                                {{ student.pseudonym }}
                                <template v-if="student.class_number"> · n.º {{ student.class_number }}</template>
                            </span>
                        </span>

                        <Badge variant="secondary" :class="statusToneClasses(student.is_current ? 'active' : 'left')">
                            {{ student.status_label }}
                        </Badge>

                        <div class="flex flex-wrap justify-end gap-1">
                            <Button v-if="canFollowUp && group.kind === 'class' && student.enrollment_ulid" as-child variant="outline" size="sm">
                                <Link :href="`/classes/${group.class_ulid}/evolucao/${student.enrollment_ulid}`">
                                    <Footprints class="size-4" /> Acompanhamento
                                </Link>
                            </Button>
                            <Button v-if="student.accompaniment_href" as-child variant="outline" size="sm">
                                <Link :href="student.accompaniment_href">Ficha do acompanhamento</Link>
                            </Button>
                            <Button v-if="student.can_edit_identification" as-child variant="ghost" size="sm">
                                <Link :href="identificationHref(student)"><Pencil class="size-4" /> Editar identificação</Link>
                            </Button>
                        </div>
                    </li>
                </ul>
            </div>
        </section>
    </div>
</template>
