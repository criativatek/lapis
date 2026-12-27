<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Pencil } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { activityWhen, changeSentence } from '@/lib/studentProfile';
import type { PedagogicalProfile } from '@/lib/studentProfile';

/**
 * O PERFIL PEDAGÓGICO do aluno, compacto e só de leitura, com a ação de editar (§10.20):
 * interesses, potencialidades e atividades externas, com quem mudou cada parte e quando. O
 * servidor só o envia a quem tem hoje uma relação com o aluno (quem o acompanha hoje, ou
 * quem leciona uma turma atual dele sem ser observador) — e essas pessoas também o editam.
 *
 * Usa-se na ficha do aluno acompanhado e na «Evolução do aluno» da turma.
 */
const props = withDefaults(
    defineProps<{
        profile: PedagogicalProfile;
        /** `section`: um bloco com moldura (Evolução); `inline`: dentro da ficha. */
        variant?: 'section' | 'inline';
    }>(),
    { variant: 'inline' },
);

const empty = computed(() => !props.profile.interests && !props.profile.strengths && props.profile.activities.length === 0);
</script>

<template>
    <component
        :is="variant === 'section' ? 'section' : 'div'"
        :class="variant === 'section' ? 'space-y-3 rounded-xl border border-border p-4' : 'space-y-3'"
        :aria-labelledby="variant === 'section' ? 'pedagogical-profile-heading' : undefined"
        data-testid="pedagogical-profile"
    >
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div class="space-y-0.5">
                <h2 v-if="variant === 'section'" id="pedagogical-profile-heading" class="text-base font-semibold">Perfil pedagógico</h2>
                <p class="text-xs text-muted-foreground">Do aluno na organização, não de uma turma. Lê-o e atualiza-o quem trabalha hoje com ele.</p>
            </div>
            <Button as-child variant="outline" class="min-h-11">
                <Link
                    :href="profile.edit_href"
                    data-testid="edit-pedagogical-profile"
                >
                    <Pencil class="size-4" aria-hidden="true" />
                    {{ empty ? 'Preencher o perfil' : 'Editar o perfil' }}
                </Link>
            </Button>
        </div>

        <p v-if="empty" class="text-sm text-muted-foreground" data-testid="pedagogical-profile-empty">
            Ainda sem interesses, potencialidades nem atividades registados.
        </p>

        <dl v-else class="grid gap-3 text-sm sm:grid-cols-2">
            <div v-if="profile.interests" class="space-y-0.5" data-testid="pedagogical-interests">
                <dt class="text-xs font-medium text-muted-foreground">Interesses</dt>
                <dd class="whitespace-pre-line">{{ profile.interests }}</dd>
                <dd v-if="profile.changes.interests" class="text-xs text-muted-foreground">{{ changeSentence(profile.changes.interests) }}</dd>
            </div>
            <div v-if="profile.strengths" class="space-y-0.5" data-testid="pedagogical-strengths">
                <dt class="text-xs font-medium text-muted-foreground">Potencialidades</dt>
                <dd class="whitespace-pre-line">{{ profile.strengths }}</dd>
                <dd v-if="profile.changes.strengths" class="text-xs text-muted-foreground">{{ changeSentence(profile.changes.strengths) }}</dd>
            </div>
            <div v-if="profile.activities.length > 0" class="space-y-1 sm:col-span-2" data-testid="pedagogical-activities">
                <dt class="text-xs font-medium text-muted-foreground">Atividades extraescolares</dt>
                <dd>
                    <ul class="space-y-1">
                        <li v-for="activity in profile.activities" :key="activity.ulid" data-testid="pedagogical-activity">
                            <span class="font-medium">{{ activity.label }}</span>
                            <span v-if="activityWhen(activity)" class="text-muted-foreground"> · {{ activityWhen(activity) }}</span>
                            <span v-if="activity.note" class="block text-xs whitespace-pre-line text-muted-foreground">{{ activity.note }}</span>
                        </li>
                    </ul>
                </dd>
                <dd v-if="profile.changes.activities" class="text-xs text-muted-foreground">{{ changeSentence(profile.changes.activities) }}</dd>
            </div>
        </dl>
    </component>
</template>
