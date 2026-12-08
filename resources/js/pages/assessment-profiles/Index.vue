<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    CheckCircle2,
    Copy,
    Eye,
    History,
    Pencil,
    Plus,
    Trash2,
} from '@lucide/vue';
import { ref } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { statusToneClasses } from '@/lib/statusTone';

type Profile = {
    ulid: string;
    name: string;
    subject: string;
    academic_year: string;
    grade_levels: string[];
    grade_levels_label: string;
    is_active: boolean;
    status_label: string;
    current_version_number: number | null;
    has_draft: boolean;
};

defineProps<{
    profiles: Profile[];
    canManage: boolean;
}>();

const availableOpen = ref(false);
const pending = ref<Profile | null>(null);

function askAvailable(profile: Profile): void {
    pending.value = profile;
    availableOpen.value = true;
}

function makeAvailable(): void {
    if (pending.value === null) {
        return;
    }

    useForm({}).post(`/assessment-profiles/${pending.value.ulid}/activate`, {
        preserveScroll: true,
        onFinish: () => {
            availableOpen.value = false;
        },
    });
}

function destroy(profile: Profile): void {
    if (confirm(`Eliminar o perfil ${profile.name}?`)) {
        router.delete(`/assessment-profiles/${profile.ulid}`, {
            preserveScroll: true,
        });
    }
}
</script>

<template>
    <Head title="Perfis de Avaliação" />

    <div class="mx-auto w-full max-w-4xl space-y-6 p-4">
        <div class="flex items-center justify-between">
            <Heading
                title="Perfis de Avaliação"
                description="Como cada disciplina e ano são avaliados."
            />
            <Button v-if="canManage" as-child>
                <Link href="/assessment-profiles/create"
                    ><Plus class="size-4" /> Novo perfil</Link
                >
            </Button>
        </div>

        <EmptyState
            v-if="profiles.length === 0"
            title="Ainda não tem perfis de avaliação. Crie o primeiro para definir domínios e ponderações."
        >
            <template v-if="canManage" #action>
                <Button as-child>
                    <Link href="/assessment-profiles/create"
                        ><Plus class="size-4" /> Criar o primeiro perfil</Link
                    >
                </Button>
            </template>
        </EmptyState>

        <ul
            v-else
            class="divide-y divide-border rounded-xl border border-border"
            data-test="profile-list"
        >
            <li
                v-for="profile in profiles"
                :key="profile.ulid"
                class="space-y-2 px-4 py-3 text-sm"
                data-test="profile-row"
            >
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <span class="font-medium">{{ profile.name }}</span>
                    <Badge
                        variant="secondary"
                        :class="
                            statusToneClasses(
                                profile.is_active ? 'active' : 'draft',
                            )
                        "
                        data-test="profile-status"
                    >
                        {{ profile.status_label
                        }}<template v-if="profile.current_version_number">
                            · versão
                            {{ profile.current_version_number }}</template
                        >
                    </Badge>
                    <Badge
                        v-if="profile.is_active && profile.has_draft"
                        variant="secondary"
                        :class="statusToneClasses('draft')"
                        data-test="profile-draft"
                    >
                        Nova versão em preparação
                    </Badge>
                </div>
                <p class="text-muted-foreground">
                    {{ profile.subject }} · {{ profile.academic_year
                    }}<template v-if="profile.grade_levels_label">
                        · {{ profile.grade_levels_label }}</template
                    >
                </p>
                <div class="-ml-2 flex flex-wrap items-center gap-1">
                    <Button
                        v-if="canManage && profile.has_draft"
                        variant="ghost"
                        size="sm"
                        class="text-emerald-700 hover:text-emerald-800"
                        data-test="make-available"
                        @click="askAvailable(profile)"
                    >
                        <CheckCircle2 class="size-4" /> Tornar disponível
                    </Button>
                    <Button
                        as-child
                        variant="ghost"
                        size="sm"
                        title="Histórico de versões"
                        aria-label="Histórico de versões"
                        data-test="versions-link"
                    >
                        <Link
                            :href="`/assessment-profiles/${profile.ulid}/versions`"
                            ><History class="size-4" /> Versões</Link
                        >
                    </Button>
                    <Button
                        as-child
                        variant="ghost"
                        size="sm"
                        :aria-label="canManage ? 'Editar' : 'Ver'"
                        data-test="open-profile"
                    >
                        <Link
                            :href="`/assessment-profiles/${profile.ulid}/edit`"
                        >
                            <Pencil v-if="canManage" class="size-4" /><Eye
                                v-else
                                class="size-4"
                            />
                            {{ canManage ? 'Editar' : 'Ver' }}
                        </Link>
                    </Button>
                    <Button
                        v-if="canManage"
                        as-child
                        variant="ghost"
                        size="sm"
                        title="Reutilizar noutro ano letivo"
                        aria-label="Reutilizar noutro ano letivo"
                    >
                        <Link
                            :href="`/assessment-profiles/${profile.ulid}/reuse`"
                            ><Copy class="size-4" /> Reutilizar</Link
                        >
                    </Button>
                    <Button
                        v-if="canManage && !profile.is_active"
                        variant="ghost"
                        size="icon"
                        aria-label="Eliminar"
                        @click="destroy(profile)"
                    >
                        <Trash2 class="size-4" />
                    </Button>
                </div>
            </li>
        </ul>

        <Dialog v-model:open="availableOpen">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Tornar disponível a nova versão?</DialogTitle>
                    <DialogDescription>
                        A versão em preparação de «{{ pending?.name }}» passa a
                        disponível e fica congelada. Nenhuma turma é alterada:
                        cada turma continua na versão que já usa até o professor
                        decidir aplicar a nova, depois de ver o impacto.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        @click="availableOpen = false"
                        >Cancelar</Button
                    >
                    <Button
                        type="button"
                        data-test="confirm-make-available"
                        @click="makeAvailable"
                        >Tornar disponível</Button
                    >
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
