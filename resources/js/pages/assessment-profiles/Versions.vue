<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    Archive,
    ArchiveRestore,
    ArrowLeft,
    CheckCircle2,
    Copy,
    GitCompare,
    Pencil,
    Trash2,
} from '@lucide/vue';
import { computed, ref } from 'vue';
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

type Version = {
    ulid: string;
    number: number;
    status: 'draft' | 'active' | 'superseded' | 'retired';
    status_label: string;
    is_current: boolean;
    created_at: string | null;
    activated_at: string | null;
    superseded_at: string | null;
    superseded_by_number: number | null;
    activated_by: string | null;
    change_note: string | null;
    scale: string | null;
    domain_count: number;
    class_count: number;
};
type ClassRow = {
    ulid: string;
    label: string;
    version_number: number | null;
    archived: boolean;
    review_url: string | null;
    available_version_number: number | null;
};

const props = defineProps<{
    profile: {
        ulid: string;
        name: string;
        subject: string;
        academic_year: string;
        grade_levels_label: string;
        is_available: boolean;
        archived?: boolean;
    };
    versions: Version[];
    classes: ClassRow[];
    hidden_class_count: number;
    canManage: boolean;
    canActivate: boolean;
    canDiscard: boolean;
    canDuplicate: boolean;
    canArchiveVersion?: boolean;
    canRestoreVersion?: boolean;
    hasDraft: boolean;
}>();

const page = usePage();
const errors = computed(
    () => page.props.errors as Record<string, string | undefined>,
);

const current = computed(
    () => props.versions.find((version) => version.is_current) ?? null,
);
const draft = computed(
    () => props.versions.find((version) => version.status === 'draft') ?? null,
);

function compareUrl(version: Version): string {
    const base = `/assessment-profiles/${props.profile.ulid}/versions/compare`;

    // Against the available version, unless this IS the available one: then
    // against the version before it (or the one being prepared).
    if (current.value !== null && current.value.ulid !== version.ulid) {
        return `${base}?from=${current.value.ulid}&to=${version.ulid}`;
    }

    return base;
}

function classLabel(count: number): string {
    return count === 1 ? '1 turma' : `${count} turmas`;
}

const availableOpen = ref(false);

function makeAvailable(): void {
    router.post(
        `/assessment-profiles/${props.profile.ulid}/activate`,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                availableOpen.value = false;
            },
        },
    );
}

const archiveOpen = ref(false);

function archiveVersion(): void {
    router.post(
        `/assessment-profiles/${props.profile.ulid}/versions/archive`,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                archiveOpen.value = false;
            },
        },
    );
}

const restoreTarget = ref<Version | null>(null);
const restoreOpen = ref(false);

function askRestore(version: Version): void {
    restoreTarget.value = version;
    restoreOpen.value = true;
}

function restoreVersion(): void {
    if (restoreTarget.value === null) {
        return;
    }

    router.post(
        `/assessment-profiles/${props.profile.ulid}/versions/${restoreTarget.value.ulid}/restore`,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                restoreOpen.value = false;
            },
        },
    );
}

const discardOpen = ref(false);
const discarding = ref(false);

function discard(): void {
    discarding.value = true;
    router.delete(`/assessment-profiles/${props.profile.ulid}/draft`, {
        preserveScroll: true,
        onFinish: () => {
            discarding.value = false;
            discardOpen.value = false;
        },
    });
}
</script>

<template>
    <Head :title="`Versões de ${profile.name}`" />

    <div
        class="mx-auto w-full max-w-4xl space-y-6 p-4"
        data-test="profile-versions"
    >
        <div>
            <Link
                href="/assessment-profiles"
                class="inline-flex items-center gap-1 text-sm text-primary hover:underline"
            >
                <ArrowLeft class="size-4" /> Voltar aos perfis
            </Link>
        </div>

        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                :title="`Versões de ${profile.name}`"
                :description="`${profile.subject} · ${profile.academic_year}${profile.grade_levels_label ? ' · ' + profile.grade_levels_label : ''}`"
            />
            <div class="flex flex-wrap gap-2">
                <Button v-if="canManage" as-child variant="outline" size="sm">
                    <Link :href="`/assessment-profiles/${profile.ulid}/edit`">
                        <Pencil class="size-4" />
                        {{
                            hasDraft
                                ? 'Continuar a editar'
                                : 'Preparar nova versão'
                        }}
                    </Link>
                </Button>
                <Button
                    v-if="canDuplicate"
                    as-child
                    variant="outline"
                    size="sm"
                    data-test="duplicate-link"
                >
                    <Link
                        :href="`/assessment-profiles/${profile.ulid}/duplicate`"
                        ><Copy class="size-4" /> Duplicar perfil</Link
                    >
                </Button>
                <Button
                    v-if="versions.length > 1"
                    as-child
                    variant="outline"
                    size="sm"
                    data-test="compare-link"
                >
                    <Link
                        :href="`/assessment-profiles/${profile.ulid}/versions/compare`"
                        ><GitCompare class="size-4" /> Comparar versões</Link
                    >
                </Button>
            </div>
        </div>

        <p
            class="rounded-md border border-primary/25 bg-primary/5 px-4 py-3 text-sm"
            data-test="no-class-change-notice"
        >
            Tornar uma versão disponível
            <strong>não altera nenhuma turma</strong>. Cada turma continua na
            versão que já usa, com as suas pontuações e classificações, até o
            professor da turma decidir aplicar a nova versão depois de ver o
            impacto.
        </p>

        <p
            v-if="profile.archived"
            class="rounded-md border border-border bg-muted/50 px-4 py-3 text-sm"
            data-test="profile-archived-notice"
        >
            Este perfil está <strong>arquivado</strong>: não é sugerido para
            turmas novas. As turmas que já o usam mantêm a versão e os
            resultados. Recupere-o na lista de perfis para voltar a sugeri-lo.
        </p>
        <p
            v-else-if="!profile.is_available && !hasDraft"
            class="rounded-md border border-border bg-muted/50 px-4 py-3 text-sm"
            data-test="no-available-notice"
        >
            Este perfil não tem nenhuma versão disponível, por isso não é
            sugerido para turmas novas. As turmas que o usam mantêm a versão
            que têm.
        </p>

        <InputError :message="errors.discard" />
        <InputError :message="errors.duplicate" />
        <InputError :message="errors.archive" />

        <section class="space-y-3" aria-labelledby="versions-title">
            <h3 id="versions-title" class="text-base font-semibold">
                Histórico de versões
            </h3>

            <ul class="space-y-3">
                <li
                    v-for="version in versions"
                    :key="version.ulid"
                    class="space-y-2 rounded-lg border border-border p-4"
                    :data-test="`version-${version.number}`"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-semibold"
                            >Versão {{ version.number }}</span
                        >
                        <Badge
                            variant="secondary"
                            :class="statusToneClasses(version.status)"
                            data-test="version-status"
                        >
                            {{ version.status_label }}
                        </Badge>
                        <span
                            v-if="version.superseded_by_number !== null"
                            class="text-sm text-muted-foreground"
                            data-test="superseded-by"
                        >
                            substituída pela versão
                            {{ version.superseded_by_number }}
                        </span>
                        <span
                            class="ml-auto text-sm text-muted-foreground"
                            data-test="version-classes"
                        >
                            {{ classLabel(version.class_count) }}
                        </span>
                    </div>

                    <dl class="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
                        <div class="flex gap-2">
                            <dt class="text-muted-foreground">Criada em</dt>
                            <dd>{{ version.created_at ?? '—' }}</dd>
                        </div>
                        <div class="flex gap-2">
                            <dt class="text-muted-foreground">
                                Disponível desde
                            </dt>
                            <dd>{{ version.activated_at ?? '—' }}</dd>
                        </div>
                        <div v-if="version.superseded_at" class="flex gap-2">
                            <dt class="text-muted-foreground">Arquivada em</dt>
                            <dd>{{ version.superseded_at }}</dd>
                        </div>
                        <div v-if="version.activated_by" class="flex gap-2">
                            <dt class="text-muted-foreground">
                                Disponibilizada por
                            </dt>
                            <dd>{{ version.activated_by }}</dd>
                        </div>
                        <div class="flex gap-2">
                            <dt class="text-muted-foreground">Escala</dt>
                            <dd>{{ version.scale ?? '—' }}</dd>
                        </div>
                        <div class="flex gap-2">
                            <dt class="text-muted-foreground">Domínios</dt>
                            <dd>{{ version.domain_count }}</dd>
                        </div>
                    </dl>

                    <p
                        v-if="version.change_note"
                        class="rounded-md bg-muted/50 px-3 py-2 text-sm"
                        data-test="change-note"
                    >
                        <span class="font-medium">Nota de alteração:</span>
                        {{ version.change_note }}
                    </p>

                    <div class="flex flex-wrap gap-2 pt-1">
                        <Button
                            v-if="current && current.ulid !== version.ulid"
                            as-child
                            variant="ghost"
                            size="sm"
                            data-test="compare-with-available"
                        >
                            <Link :href="compareUrl(version)"
                                ><GitCompare class="size-4" /> Comparar com a
                                versão disponível</Link
                            >
                        </Button>
                        <Button
                            v-if="canArchiveVersion && version.is_current"
                            variant="ghost"
                            size="sm"
                            class="min-h-11 md:min-h-0"
                            data-test="archive-version"
                            @click="archiveOpen = true"
                        >
                            <Archive class="size-4" /> Arquivar versão
                        </Button>
                        <Button
                            v-if="canRestoreVersion && version.status === 'retired'"
                            variant="ghost"
                            size="sm"
                            class="min-h-11 md:min-h-0"
                            data-test="restore-version"
                            @click="askRestore(version)"
                        >
                            <ArchiveRestore class="size-4" /> Recuperar versão
                        </Button>
                        <Button
                            v-if="canActivate && version.status === 'draft'"
                            variant="ghost"
                            size="sm"
                            class="text-emerald-700 hover:text-emerald-800"
                            data-test="make-available"
                            @click="availableOpen = true"
                        >
                            <CheckCircle2 class="size-4" /> Tornar disponível
                        </Button>
                        <Button
                            v-if="canDiscard && version.status === 'draft'"
                            variant="ghost"
                            size="sm"
                            class="text-destructive hover:text-destructive"
                            data-test="discard-draft"
                            @click="discardOpen = true"
                        >
                            <Trash2 class="size-4" /> Descartar esta versão
                        </Button>
                    </div>
                </li>
            </ul>
        </section>

        <section
            class="space-y-3"
            aria-labelledby="classes-title"
            data-test="profile-classes"
        >
            <h3 id="classes-title" class="text-base font-semibold">
                Turmas que usam este perfil
            </h3>

            <p
                v-if="classes.length === 0"
                class="text-sm text-muted-foreground"
            >
                Nenhuma das suas turmas usa este perfil.
            </p>

            <ul
                v-else
                class="divide-y divide-border rounded-lg border border-border"
            >
                <li
                    v-for="schoolClass in classes"
                    :key="schoolClass.ulid"
                    class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 text-sm"
                    data-test="class-row"
                >
                    <Link
                        :href="`/classes/${schoolClass.ulid}`"
                        class="font-medium text-primary hover:underline"
                    >
                        {{ schoolClass.label }}
                    </Link>
                    <span class="text-muted-foreground">
                        usa a versão {{ schoolClass.version_number
                        }}<template v-if="schoolClass.archived">
                            · arquivada</template
                        >
                    </span>
                    <Link
                        v-if="schoolClass.review_url"
                        :href="schoolClass.review_url"
                        class="ml-auto text-primary hover:underline"
                        data-test="review-impact"
                    >
                        Ver o impacto da versão
                        {{ schoolClass.available_version_number }}
                    </Link>
                </li>
            </ul>

            <p
                v-if="hidden_class_count > 0"
                class="text-xs text-muted-foreground"
                data-test="hidden-classes"
            >
                Há ainda {{ classLabel(hidden_class_count) }} de outros
                professores, que só eles veem.
            </p>
        </section>

        <Dialog v-model:open="availableOpen">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle
                        >Tornar disponível a versão
                        {{ draft?.number }}?</DialogTitle
                    >
                    <DialogDescription>
                        A versão passa a disponível e fica congelada. Nenhuma
                        turma é alterada: cada turma continua na versão que já
                        usa até o professor decidir aplicar a nova, depois de
                        ver o impacto.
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

        <Dialog v-model:open="archiveOpen">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Arquivar a versão disponível?</DialogTitle>
                    <DialogDescription>
                        O perfil fica sem versão disponível e deixa de ser
                        sugerido para turmas novas. Nada é eliminado: as turmas
                        que usam esta versão mantêm-na, e as pontuações e
                        classificações não mudam. Pode recuperar a versão
                        quando quiser.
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
                        data-test="confirm-archive-version"
                        @click="archiveVersion"
                        >Arquivar versão</Button
                    >
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="restoreOpen">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle
                        >Recuperar a versão
                        {{ restoreTarget?.number }}?</DialogTitle
                    >
                    <DialogDescription>
                        A versão volta a ser a versão disponível do perfil e
                        volta a poder ser sugerida para turmas novas. Nenhuma
                        turma é alterada.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2">
                    <Button
                        type="button"
                        class="min-h-11 sm:min-h-9"
                        variant="outline"
                        @click="restoreOpen = false"
                        >Cancelar</Button
                    >
                    <Button
                        type="button"
                        class="min-h-11 sm:min-h-9"
                        data-test="confirm-restore-version"
                        @click="restoreVersion"
                        >Recuperar versão</Button
                    >
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="discardOpen">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Descartar a versão em preparação?</DialogTitle>
                    <DialogDescription>
                        A versão {{ draft?.number }} deixa de existir. A versão
                        disponível, as turmas, as pontuações e as classificações
                        ficam exatamente como estão. Esta ação fica registada e
                        não se pode desfazer.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2">
                    <Button
                        type="button"
                        class="min-h-11 sm:min-h-9"
                        variant="outline"
                        @click="discardOpen = false"
                        >Manter</Button
                    >
                    <Button
                        type="button"
                        class="min-h-11 sm:min-h-9"
                        variant="destructive"
                        :disabled="discarding"
                        data-test="confirm-discard"
                        @click="discard"
                    >
                        Descartar versão
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
