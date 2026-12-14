<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { UserPlus } from '@lucide/vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import StudentAvatar from '@/components/StudentAvatar.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';

/**
 * «Trazer alunos de uma turma anterior» — numa turma normal, ainda sem alunos.
 *
 * O professor escolhe uma turma sua de um ano anterior e, da lista dos alunos
 * ATIVOS dessa turma, quem transita. Ninguém vem marcado. O aluno é o mesmo
 * (mesma identidade), só a inscrição é nova; nada da turma de origem — notas,
 * faltas, registos, medidas, objetivos — é copiado (PreviousClassStudentController).
 *
 * Nada disto é a autorização: a turma e os alunos escolhidos são verificados de
 * novo quando chegam ao servidor.
 */
export type PreviousClass = {
    ulid: string;
    label: string;
    academic_year: string;
    students_count: number;
};

type PreviousStudent = {
    ulid: string;
    name: string;
    class_number: number | null;
    process_number: string | null;
    photo_url: string | null;
    already_in_class: boolean;
};

const props = defineProps<{ classUlid: string; classes: PreviousClass[] }>();

const source = ref('');
const students = ref<PreviousStudent[]>([]);
const selected = ref<string[]>([]);
const loading = ref(false);
const failed = ref(false);
const adding = ref(false);
const error = ref<string | null>(null);

let controller: AbortController | undefined;

const selectable = computed(() => students.value.filter((student) => !student.already_in_class));
const allSelected = computed(
    () => selectable.value.length > 0 && selected.value.length === selectable.value.length,
);

watch(source, async (ulid) => {
    controller?.abort();
    students.value = [];
    selected.value = [];
    error.value = null;
    failed.value = false;

    if (ulid === '') {
        loading.value = false;

        return;
    }

    loading.value = true;
    controller = new AbortController();

    try {
        const response = await fetch(
            `/classes/${props.classUlid}/previous-classes/${ulid}/students`,
            {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: controller.signal,
            },
        );

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        students.value = ((await response.json()) as { data: PreviousStudent[] }).data;
    } catch (caught) {
        if ((caught as Error).name === 'AbortError') {
            return;
        }

        failed.value = true;
    }

    loading.value = false;
});

onBeforeUnmount(() => controller?.abort());

function toggle(ulid: string, checked: boolean): void {
    selected.value = checked
        ? [...selected.value, ulid]
        : selected.value.filter((value) => value !== ulid);
}

function toggleAll(checked: boolean): void {
    selected.value = checked ? selectable.value.map((student) => student.ulid) : [];
}

function describe(student: PreviousStudent): string {
    return [
        student.class_number === null ? null : `n.º ${student.class_number}`,
        student.process_number ? `proc. ${student.process_number}` : null,
    ]
        .filter(Boolean)
        .join(' · ');
}

function add(): void {
    if (adding.value || selected.value.length === 0) {
        return;
    }

    adding.value = true;
    error.value = null;

    router.post(
        `/classes/${props.classUlid}/previous-students`,
        { source_class: source.value, student_ulids: selected.value },
        {
            preserveScroll: true,
            onError: (errors) => {
                error.value =
                    errors.student_ulids ??
                    errors.source_class ??
                    errors.limit ??
                    'Não foi possível adicionar os alunos.';
            },
            onFinish: () => {
                adding.value = false;
            },
        },
    );
}
</script>

<template>
    <div class="grid gap-3 rounded-lg border border-border p-4" data-test="previous-class-students">
        <div class="grid gap-1">
            <h3 class="text-sm font-semibold">Trazer alunos de uma turma anterior</h3>
            <p class="text-xs text-muted-foreground">
                Escolha uma turma sua de um ano letivo anterior e marque os alunos
                que transitam. São os mesmos alunos, com a mesma identidade; ganham
                só uma inscrição nova nesta turma. Classificações, faltas, registos,
                medidas e objetivos ficam no ano anterior, tal como estavam — para
                continuar uma medida ou um objetivo use «Continuar» na ficha do aluno.
            </p>
        </div>

        <div class="grid gap-1.5 sm:max-w-sm">
            <Label for="previous-class-source" class="text-xs">Turma anterior</Label>
            <NativeSelect id="previous-class-source" v-model="source">
                <option value="">Escolha uma turma…</option>
                <option v-for="option in classes" :key="option.ulid" :value="option.ulid">
                    {{ option.label }} — {{ option.academic_year }} ({{ option.students_count }})
                </option>
            </NativeSelect>
        </div>

        <p v-if="loading" class="text-sm text-muted-foreground" aria-live="polite">A carregar…</p>
        <p v-else-if="failed" class="text-sm text-destructive" aria-live="polite">
            Não foi possível carregar os alunos. Tente de novo.
        </p>
        <p
            v-else-if="source !== '' && students.length === 0"
            class="text-sm text-muted-foreground"
            aria-live="polite"
        >
            Esta turma não tem alunos ativos.
        </p>

        <template v-if="students.length">
            <label class="flex min-h-11 items-center gap-2 text-sm font-medium sm:min-h-9">
                <input
                    type="checkbox"
                    class="size-4 accent-primary"
                    data-test="previous-select-all"
                    :checked="allSelected"
                    :disabled="selectable.length === 0"
                    @change="toggleAll(($event.target as HTMLInputElement).checked)"
                />
                Selecionar todos ({{ selected.length }} de {{ selectable.length }})
            </label>
            <ul class="grid gap-1" aria-label="Alunos da turma anterior">
                <li v-for="student in students" :key="student.ulid">
                    <label
                        class="flex min-h-11 items-center gap-3 rounded-md px-2 text-sm hover:bg-accent/60 sm:min-h-9"
                        :class="student.already_in_class ? 'opacity-60' : 'cursor-pointer'"
                    >
                        <input
                            type="checkbox"
                            class="size-4 shrink-0 accent-primary"
                            :checked="selected.includes(student.ulid)"
                            :disabled="student.already_in_class"
                            :data-student="student.ulid"
                            @change="toggle(student.ulid, ($event.target as HTMLInputElement).checked)"
                        />
                        <StudentAvatar :photo-url="student.photo_url" class="shrink-0" />
                        <span class="min-w-0 flex-1">
                            <span class="block truncate font-medium">{{ student.name }}</span>
                            <span v-if="describe(student)" class="block text-xs text-muted-foreground">
                                {{ describe(student) }}
                            </span>
                        </span>
                        <span v-if="student.already_in_class" class="shrink-0 text-xs text-muted-foreground">
                            Já na turma
                        </span>
                    </label>
                </li>
            </ul>
            <div>
                <Button
                    type="button"
                    class="min-h-11 sm:min-h-9"
                    data-test="previous-add"
                    :disabled="adding || selected.length === 0"
                    @click="add"
                >
                    <UserPlus class="size-4" />
                    {{ adding ? 'A adicionar…' : `Adicionar${selected.length ? ` (${selected.length})` : ''}` }}
                </Button>
            </div>
        </template>

        <InputError :message="error ?? undefined" />
    </div>
</template>
