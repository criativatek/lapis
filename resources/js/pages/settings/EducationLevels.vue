<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { School, University } from '@lucide/vue';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import TeachingLevelPreferenceForm from '@/components/teaching-levels/TeachingLevelPreferenceForm.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Níveis de ensino',
                href: '/settings/education-levels',
            },
        ],
    },
});

defineProps<{
    higherAccess?:
        'active' | 'available' | 'institution' | 'unavailable' | 'ended';
    readOnly?: boolean;
}>();

const page = usePage();

// A preferência só existe com a disponibilização ligada; sem ela, a página é a de sempre.
const teachingLevels = computed(() => page.props.teachingLevels ?? null);
// A página é comum aos dois níveis: preserva o contexto de onde se veio.
const inHigherEducation = computed(
    () => page.props.higherEducation?.active === true,
);
const higherEducationHref = computed(
    () => page.props.higherEducation?.href ?? '/superior',
);

/** A mesma saída do menu da conta. */
function goToSchool(): void {
    router.post('/academic-years/contexto/escola');
}
</script>

<template>
    <Head title="Níveis de ensino" />

    <h1 class="sr-only">Níveis de ensino</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            title="Níveis de ensino"
            description="Cada nível tem a sua área, o seu menu e os seus anos letivos."
        />

        <TeachingLevelPreferenceForm
            v-if="teachingLevels"
            :preference="teachingLevels.preference"
            :read-only="readOnly"
            :higher-access="higherAccess"
        />

        <ul v-if="page.props.higherEducation" class="space-y-3">
            <li
                class="space-y-2 rounded-xl border border-border p-4"
                data-test="level-school"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <School aria-hidden="true" class="size-4" />
                    <h3 class="font-semibold">Ensino básico e secundário</h3>
                    <Badge v-if="!inHigherEducation" variant="outline"
                        >Está a usar este</Badge
                    >
                </div>
                <p class="text-sm text-muted-foreground">
                    Turmas, perfis de avaliação, grelhas, pautas e relatórios.
                </p>
                <Button
                    v-if="inHigherEducation"
                    type="button"
                    variant="outline"
                    class="min-h-11"
                    data-test="go-school"
                    @click="goToSchool"
                    >Ir para o ensino básico e secundário</Button
                >
            </li>

            <li
                class="space-y-2 rounded-xl border border-border p-4"
                data-test="level-higher"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <University aria-hidden="true" class="size-4" />
                    <h3 class="font-semibold">Ensino Superior</h3>
                    <Badge v-if="inHigherEducation" variant="outline"
                        >Está a usar este</Badge
                    >
                </div>
                <p class="text-sm text-muted-foreground">
                    Unidades curriculares, com o regime de avaliação de cada
                    uma, estudantes, classificações e pauta.
                </p>
                <Button
                    v-if="!inHigherEducation"
                    as-child
                    variant="outline"
                    class="min-h-11"
                >
                    <Link :href="higherEducationHref" data-test="go-higher"
                        >Ir para o Ensino Superior</Link
                    >
                </Button>
            </li>
        </ul>

        <p
            v-if="page.props.higherEducation"
            class="text-sm text-muted-foreground"
        >
            Mudar de nível não apaga nem mistura dados. Também pode mudar pelo
            menu da conta.
        </p>
    </div>
</template>
