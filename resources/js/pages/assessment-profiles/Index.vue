<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import {
    Archive,
    ArchiveRestore,
    CalendarCheck,
    CheckCircle2,
    ClipboardCheck,
    Copy,
    Eye,
    History,
    Pencil,
    Plus,
    Trash2,
} from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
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
    archived: boolean;
    can_delete: boolean;
};

const props = defineProps<{
    profiles: Profile[];
    canManage: boolean;
    prepareYear?: { ulid: string; label: string } | null;
}>();

const page = usePage();
const errors = computed(
    () => (page.props.errors ?? {}) as Record<string, string | undefined>,
);

/**
 * A dica só aparece quando o servidor diz a causa por um código estável
 * (`activation_code`) e há um passo concreto em «Editar». Nos outros casos
 * fica só a mensagem do servidor, que já traz a causa.
 */
const activationHints = new Map<string, string>([
    [
        'no_domains',
        'Pode abrir o perfil em «Editar» e acrescentar pelo menos um domínio.',
    ],
    [
        'weights_must_total_100',
        'Pode abrir o perfil em «Editar» e acertar as ponderações dos domínios até somarem 100%.',
    ],
]);

const activationHint = computed(() => {
    const code = errors.value.activation_code;

    return code === undefined ? null : (activationHints.get(code) ?? null);
});

const activeProfiles = computed(() =>
    props.profiles.filter((profile) => !profile.archived),
);
const archivedProfiles = computed(() =>
    props.profiles.filter((profile) => profile.archived),
);

/**
 * O CAMINHO DE VOLTA À TURMA. Quem chega aqui pela turma («Criar ou reutilizar um perfil»)
 * traz `?turma=…&nome=…`; guarda-se no separador (sessionStorage) para sobreviver a
 * «Criar perfil» → «Guardar», que regressa a esta lista sem a query. Depois de «Tornar
 * disponível», a lista oferece a ligação de volta para associar o perfil — antes não havia
 * nenhuma (ensaio transversal de 31/12/2026). É só navegação: a turma autoriza-se lá.
 */
const RETURN_KEY = 'lapis:perfis:turma-de-origem';
const ULID = /^[0-9a-hjkmnp-tv-z]{26}$/i;

type ReturnClass = { ulid: string; label: string };

const returnClass = ref<ReturnClass | null>(null);
const justActivated = ref(false);

function readReturnClass(): ReturnClass | null {
    try {
        const query = new URLSearchParams(window.location.search);
        const ulid = query.get('turma');

        if (ulid !== null && ULID.test(ulid)) {
            const chosen = { ulid, label: (query.get('nome') ?? '').slice(0, 60) };
            window.sessionStorage.setItem(RETURN_KEY, JSON.stringify(chosen));

            return chosen;
        }

        const stored = JSON.parse(window.sessionStorage.getItem(RETURN_KEY) ?? 'null') as ReturnClass | null;

        return stored !== null && typeof stored.ulid === 'string' && ULID.test(stored.ulid)
            ? { ulid: stored.ulid, label: String(stored.label ?? '').slice(0, 60) }
            : null;
    } catch {
        return null;
    }
}

function forgetReturnClass(): void {
    try {
        window.sessionStorage.removeItem(RETURN_KEY);
    } catch {
        // Sem armazenamento do separador, não há nada a esquecer.
    }
}

onMounted(() => {
    returnClass.value = readReturnClass();
});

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
        onSuccess: () => {
            justActivated.value = !errors.value.activation;
        },
        onFinish: () => {
            availableOpen.value = false;
        },
    });
}

const archiveOpen = ref(false);
const archiving = ref<Profile | null>(null);

function askArchive(profile: Profile): void {
    archiving.value = profile;
    archiveOpen.value = true;
}

function archive(): void {
    if (archiving.value === null) {
        return;
    }

    router.post(
        `/assessment-profiles/${archiving.value.ulid}/archive`,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                archiveOpen.value = false;
            },
        },
    );
}

function restore(profile: Profile): void {
    router.post(
        `/assessment-profiles/${profile.ulid}/restore`,
        {},
        { preserveScroll: true },
    );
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
            <!-- Sem perfis, a ação principal vive no vazio: uma só cor forte. -->
            <Button v-if="canManage && profiles.length > 0" as-child>
                <Link href="/assessment-profiles/create"
                    ><Plus class="size-4" /> Novo perfil</Link
                >
            </Button>
        </div>

        <EmptyState
            v-if="profiles.length === 0"
            title="Ainda não criou nenhum perfil de avaliação."
            :description="
                canManage
                    ? 'Os perfis definem os domínios e as ponderações usados nas turmas.'
                    : 'Os perfis definem os domínios e as ponderações usados nas turmas. São criados por quem gere a organização.'
            "
            :icon="ClipboardCheck"
            data-test="profiles-empty"
        >
            <template v-if="canManage" #action>
                <Button as-child class="min-h-11 md:min-h-9">
                    <Link href="/assessment-profiles/create"
                        ><Plus class="size-4" /> Criar perfil</Link
                    >
                </Button>
            </template>
        </EmptyState>

        <div
            v-if="justActivated && returnClass"
            class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-primary/25 bg-primary/5 px-4 py-3 text-sm"
            role="status"
            data-test="return-to-class"
        >
            <p>
                Perfil disponível. Para o usar, associe-o na página da turma{{ returnClass.label ? ` ${returnClass.label}` : '' }}.
            </p>
            <Button as-child size="sm" class="min-h-11 md:min-h-0">
                <Link :href="`/classes/${returnClass.ulid}`" @click="forgetReturnClass">
                    Voltar à turma{{ returnClass.label ? ` ${returnClass.label}` : '' }} →
                </Link>
            </Button>
        </div>

        <div
            v-if="prepareYear"
            class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-primary/25 bg-primary/5 px-4 py-3 text-sm"
            data-test="prepare-year-offer"
        >
            <p>
                O ano letivo {{ prepareYear.label }} ainda não tem perfis. Pode
                reutilizar os de outros anos, se quiser — é opcional.
            </p>
            <Button as-child variant="outline" size="sm" class="min-h-11 md:min-h-0">
                <Link :href="`/academic-years/${prepareYear.ulid}/prepare`"
                    ><CalendarCheck class="size-4" /> Preparar este ano letivo</Link
                >
            </Button>
        </div>

        <!-- «activation» traz a causa dada pelo servidor; a dica só se
             acrescenta quando o código diz que o passo está em «Editar». -->
        <div
            v-if="errors.activation"
            class="space-y-1"
            data-test="activation-error"
        >
            <InputError :message="errors.activation" />
            <p
                v-if="activationHint"
                class="text-sm text-muted-foreground"
                data-test="activation-hint"
            >
                {{ activationHint }}
            </p>
        </div>
        <div
            v-if="errors.archive"
            class="space-y-1"
            data-test="archive-error"
        >
            <InputError :message="errors.archive" />
            <!-- Serve ao arquivar e ao recuperar: só o que é verdade em ambos. -->
            <p class="text-sm text-muted-foreground">Nada foi alterado.</p>
        </div>

        <ul
            v-if="activeProfiles.length > 0"
            class="divide-y divide-border rounded-xl border border-border"
            data-test="profile-list"
        >
            <li
                v-for="profile in activeProfiles"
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
                        v-if="canManage"
                        variant="ghost"
                        size="sm"
                        class="min-h-11 md:min-h-0"
                        data-test="archive-profile"
                        @click="askArchive(profile)"
                    >
                        <Archive class="size-4" /> Arquivar
                    </Button>
                    <Button
                        v-if="canManage && profile.can_delete"
                        variant="ghost"
                        size="icon"
                        class="min-h-11 min-w-11 md:min-h-0 md:min-w-0"
                        aria-label="Eliminar"
                        @click="destroy(profile)"
                    >
                        <Trash2 class="size-4" />
                    </Button>
                </div>
            </li>
        </ul>

        <!-- Os arquivados ficam à parte e fechados: não se sugerem para novas
             utilizações, mas nada se perdeu. -->
        <details
            v-if="archivedProfiles.length > 0"
            class="rounded-xl border border-border"
            data-test="archived-profiles"
        >
            <summary
                class="flex min-h-11 cursor-pointer items-center px-4 py-3 text-sm font-medium"
            >
                Arquivados ({{ archivedProfiles.length }})
            </summary>
            <ul class="divide-y divide-border border-t border-border">
                <li
                    v-for="profile in archivedProfiles"
                    :key="profile.ulid"
                    class="space-y-2 px-4 py-3 text-sm"
                    data-test="archived-profile-row"
                >
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <span class="font-medium">{{ profile.name }}</span>
                        <Badge
                            variant="secondary"
                            :class="statusToneClasses('archived')"
                            data-test="profile-status"
                        >
                            {{ profile.status_label }}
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
                            as-child
                            variant="ghost"
                            size="sm"
                            class="min-h-11 md:min-h-0"
                        >
                            <Link
                                :href="`/assessment-profiles/${profile.ulid}/versions`"
                                ><History class="size-4" /> Versões</Link
                            >
                        </Button>
                        <Button
                            v-if="canManage"
                            variant="ghost"
                            size="sm"
                            class="min-h-11 md:min-h-0"
                            data-test="restore-profile"
                            @click="restore(profile)"
                        >
                            <ArchiveRestore class="size-4" /> Recuperar perfil
                        </Button>
                    </div>
                </li>
            </ul>
        </details>

        <Dialog v-model:open="archiveOpen">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Arquivar o perfil?</DialogTitle>
                    <DialogDescription>
                        «{{ archiving?.name }}» deixa de ser sugerido para
                        turmas novas. Nada é eliminado: as turmas que já o usam
                        mantêm a versão que têm, com as suas pontuações e
                        classificações, e os resultados não mudam. Pode
                        recuperá-lo quando quiser.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2">
                    <Button
                        type="button"
                        class="min-h-11 sm:min-h-9"
                        variant="outline"
                        @click="archiveOpen = false"
                        >Cancelar</Button
                    >
                    <Button
                        type="button"
                        class="min-h-11 sm:min-h-9"
                        data-test="confirm-archive"
                        @click="archive"
                        >Arquivar perfil</Button
                    >
                </DialogFooter>
            </DialogContent>
        </Dialog>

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
                        class="min-h-11 sm:min-h-9"
                        variant="outline"
                        @click="availableOpen = false"
                        >Cancelar</Button
                    >
                    <Button
                        type="button"
                        class="min-h-11 sm:min-h-9"
                        data-test="confirm-make-available"
                        @click="makeAvailable"
                        >Tornar disponível</Button
                    >
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
