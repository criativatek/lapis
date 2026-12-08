<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Info } from '@lucide/vue';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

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

const props = defineProps<{
    targetYear: { ulid: string; label: string };
    groups: Group[];
}>();

const form = useForm<{ profiles: string[] }>({ profiles: [] });

const selectable = computed(() =>
    props.groups.flatMap((group) =>
        group.profiles.filter((profile) => !profile.exists),
    ),
);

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
            description="Reutilize, se quiser, perfis de avaliação de outros anos. É opcional e nenhum passo é obrigatório."
        />

        <div
            class="flex items-start gap-3 rounded-lg border border-primary/25 bg-primary/5 p-4 text-sm"
            data-test="not-carried-over"
        >
            <Info class="mt-0.5 size-4 shrink-0 text-primary" />
            <div class="space-y-2">
                <p>
                    Cada perfil escolhido é copiado para
                    {{ targetYear.label }} com os critérios e domínios, as
                    ponderações, a escala e as regras. As cópias ficam
                    <strong>em preparação</strong>, para as rever e tornar
                    disponíveis quando quiser.
                </p>
                <p>
                    <strong>Nunca se copiam</strong> turmas, alunos,
                    classificações, pontuações, registos, medidas e
                    intervenções.
                </p>
                <p>
                    As escalas pertencem à organização e não a cada ano: não
                    são copiadas, os perfis reutilizados usam a mesma escala.
                </p>
            </div>
        </div>

        <p
            v-if="groups.length === 0"
            class="text-sm text-muted-foreground"
            data-test="nothing-to-reuse"
        >
            Não há perfis disponíveis noutros anos letivos para reutilizar.
        </p>

        <form v-else class="space-y-5" @submit.prevent="submit">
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

            <InputError :message="form.errors.profiles" />

            <div class="flex flex-wrap items-center gap-3">
                <Button
                    type="submit"
                    class="min-h-11 md:min-h-0"
                    :disabled="form.processing || form.profiles.length === 0"
                    data-test="prepare-submit"
                >
                    {{
                        form.processing
                            ? 'A reutilizar…'
                            : 'Reutilizar os perfis escolhidos'
                    }}
                </Button>
                <span
                    v-if="selectable.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    Todos os perfis já existem neste ano.
                </span>
            </div>
        </form>

        <section class="space-y-2 text-sm" data-test="class-links">
            <h3 class="text-base font-semibold">Turmas e alunos</h3>
            <p class="text-muted-foreground">
                As turmas e os alunos criam-se ou importam-se à parte, quando
                lhe convier.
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
