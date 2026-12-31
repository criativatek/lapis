<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { toUrl } from '@/lib/utils';
import { edit as editAppearance } from '@/routes/appearance';
import { edit as editProfile } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';
import type { NavItem } from '@/types';

const page = usePage();

const standardNavItems: NavItem[] = [
    {
        title: 'Perfil',
        href: editProfile(),
    },
    {
        title: 'Plano',
        href: '/settings/plan',
    },
    {
        title: 'Segurança',
        href: editSecurity(),
    },
    {
        title: 'Aparência',
        href: editAppearance(),
    },
    {
        // The one entry a teacher will look for by its Portuguese name: it is
        // about their school, not about their account.
        title: 'Identidade da escola',
        href: '/settings/school-identity',
    },
];

// «Apresentar o Lapispro à minha escola»: facultativo, de todos os planos, sempre no fim — um
// recurso para quem o procurar, nunca uma tarefa da conta.
const presentToSchoolItem: NavItem = {
    title: 'Apresentar à minha escola',
    href: '/settings/apresentar-a-minha-escola',
};

const educationLevelsItem: NavItem = {
    title: 'Níveis de ensino',
    href: '/settings/education-levels',
};

// Com a disponibilização ligada (`teachingLevels`), «Níveis de ensino» é de todos e fica logo a
// seguir ao Perfil. Sem ela, só existe para quem tem a capacidade do Ensino Superior.
const accountNavItems = computed<NavItem[]>(() => {
    const baseNavItems = page.props.personalAiSettings
        ? [
              ...standardNavItems,
              { title: 'Ligação pessoal de IA', href: '/settings/ai' },
          ]
        : standardNavItems;

    if (page.props.teachingLevels) {
        const [profile, ...rest] = baseNavItems;

        return [profile, educationLevelsItem, ...rest];
    }

    return page.props.higherEducation
        ? [...baseNavItems, educationLevelsItem]
        : baseNavItems;
});

const sidebarNavItems = computed<NavItem[]>(() => [
    ...accountNavItems.value,
    presentToSchoolItem,
]);

const { isCurrentOrParentUrl } = useCurrentUrl();

// Em acesso técnico, «Segurança» não abre (o servidor recusa): diz-se porquê em vez de um erro.
const supportSession = computed(() => Boolean(page.props.impersonating));
const securityUrl = toUrl(editSecurity());

function unavailableInSupportSession(item: NavItem): boolean {
    return supportSession.value && toUrl(item.href) === securityUrl;
}
</script>

<template>
    <div class="px-4 py-6">
        <Heading
            title="Configurações"
            description="Gerir o seu perfil e as configurações da conta"
        />

        <div class="flex flex-col lg:flex-row lg:space-x-12">
            <aside class="w-full max-w-xl lg:w-48">
                <nav
                    class="flex flex-col space-y-1 space-x-0"
                    aria-label="Configurações"
                >
                    <template
                        v-for="item in sidebarNavItems"
                        :key="toUrl(item.href)"
                    >
                        <div
                            v-if="unavailableInSupportSession(item)"
                            class="px-4 py-2 text-sm text-muted-foreground"
                            aria-disabled="true"
                            data-test="settings-nav-unavailable"
                        >
                            {{ item.title }}
                            <span class="block text-xs"
                                >Indisponível em acesso técnico</span
                            >
                        </div>
                        <Button
                            v-else
                            variant="ghost"
                            :class="[
                                // Um rótulo longo («Apresentar à minha escola») parte em duas linhas, com margem, em vez de encostar ao fim do fundo.
                                'h-auto min-h-10 w-full justify-start py-2 text-left whitespace-normal',
                                { 'bg-muted': isCurrentOrParentUrl(item.href) },
                            ]"
                            as-child
                        >
                            <Link :href="item.href">
                                <component :is="item.icon" class="h-4 w-4" />
                                {{ item.title }}
                            </Link>
                        </Button>
                    </template>
                </nav>
            </aside>

            <Separator class="my-6 lg:hidden" />

            <div class="flex-1 md:max-w-2xl">
                <section class="max-w-xl space-y-12">
                    <slot />
                </section>
            </div>
        </div>
    </div>
</template>
