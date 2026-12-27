<script setup lang="ts">
import type { PrimitiveProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import type { ButtonVariants } from "."
import { Check, Loader2Icon } from "@lucide/vue"
import { Primitive } from "reka-ui"
import { cn } from "@/lib/utils"
import { buttonVariants } from "."

interface Props extends PrimitiveProps {
  variant?: ButtonVariants["variant"]
  size?: ButtonVariants["size"]
  class?: HTMLAttributes["class"]
  disabled?: boolean
  /** A ação está a correr: roda no lugar do ícone, `aria-busy` e sem segundo clique. */
  loading?: boolean
  /** A ação acabou bem: visto no lugar do ícone. O texto continua a dizer o que aconteceu. */
  success?: boolean
}

// Sem comentários no template: em desenvolvimento um comentário é um nó, e o botão deixava de ter um só elemento.
const props = withDefaults(defineProps<Props>(), {
  as: "button",
})
</script>

<template>
  <Primitive
    data-slot="button"
    :data-variant="variant"
    :data-size="size"
    :data-state-success="success ? 'true' : undefined"
    :as="as"
    :as-child="asChild"
    :disabled="disabled || loading || undefined"
    :aria-busy="loading ? 'true' : undefined"
    :class="
      cn(
        buttonVariants({ variant, size }),
        (loading || success) && '[&>svg:not([data-slot])]:hidden',
        props.class,
      )
    "
  >
    <slot v-if="asChild" />
    <template v-else>
      <Loader2Icon
        v-if="loading"
        data-slot="button-spinner"
        aria-hidden="true"
        class="animate-spin motion-reduce:animate-none"
      />
      <Check v-else-if="success" data-slot="button-success" aria-hidden="true" />
      <slot />
    </template>
  </Primitive>
</template>
