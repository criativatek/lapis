import type { VariantProps } from "class-variance-authority"
import { cva } from "class-variance-authority"

export { default as Button } from "./Button.vue"

/*
 * «Tinta e lápis» — o tratamento dos botões do Lapispro (tokens `--btn-*` em app.css).
 *
 *   default      a ação principal (uma por contexto): tinta cheia, aresta de base e, se tiver
 *                ícone, o ícone em âmbar — o único âmbar do botão, a marca do lápis.
 *   outline      secundária: papel tingido de azul-tinta com um fio da mesma tinta. O nome
 *   secondary    vem do shadcn; as duas são o mesmo botão.
 *   ghost, link  discretas: sem superfície em repouso. Desativadas esbatem-se (sem superfície,
 *                o cinzento sozinho confunde-se com uma ação ativa).
 *   destructive  confirmar o que apaga ou anula; vermelho cheio.
 *   destructive-soft  a mesma intenção numa linha ou secção, sem gritar.
 *
 * Desativado é cinzento e legível (nunca um azul esbatido que parece ativo); em carregamento
 * (`aria-busy`) o botão mantém a sua cor.
 */
const tonal =
  "border border-(--btn-tint-line) bg-(--btn-tint) text-(--btn-tint-foreground) shadow-[inset_0_-1px_0_var(--btn-tint-line)] hover:border-(--btn-tint-line-hover) hover:bg-(--btn-tint-hover) hover:text-(--btn-tint-foreground)"

export const buttonVariants = cva(
  [
    "inline-flex shrink-0 items-center justify-center gap-2 whitespace-nowrap rounded-[10px] text-sm font-semibold select-none",
    "transition-[background-color,border-color,color,box-shadow,transform,filter] duration-150 motion-reduce:transition-none",
    "focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring",
    "active:translate-y-px active:shadow-none motion-reduce:active:translate-y-0",
    "pointer-coarse:min-h-11",
    "disabled:pointer-events-none",
    "[&:disabled:not([aria-busy=true])]:border-(--btn-disabled-line) [&:disabled:not([aria-busy=true])]:bg-(--btn-disabled) [&:disabled:not([aria-busy=true])]:text-(--btn-disabled-foreground) [&:disabled:not([aria-busy=true])]:shadow-none",
    "aria-busy:cursor-progress",
    "[&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*='size-'])]:size-4",
    "aria-invalid:border-destructive",
  ],
  {
    variants: {
      variant: {
        default:
          "bg-primary text-primary-foreground [--primary:var(--btn-primary)] [--primary-foreground:var(--btn-primary-foreground)] shadow-[inset_0_-2px_0_rgb(0_0_0/0.22),0_1px_2px_rgb(12_24_56/0.22)] hover:brightness-90 [&:not(:disabled)_svg:not([data-slot=button-spinner])]:text-(--btn-mark) [&:disabled]:hover:brightness-100",
        destructive:
          "bg-(--btn-danger) text-white shadow-[inset_0_-2px_0_rgb(0_0_0/0.22),0_1px_2px_rgb(56_12_12/0.2)] hover:brightness-90",
        "destructive-soft":
          "border border-(--btn-danger-line) bg-(--btn-danger-tint) text-(--btn-danger-text) hover:border-(--btn-danger-text) hover:text-(--btn-danger-text)",
        outline: tonal,
        secondary: tonal,
        ghost:
          "hover:bg-(--btn-tint-hover) hover:text-(--btn-tint-foreground) [&:disabled]:bg-transparent! [&:disabled]:border-transparent! [&:disabled:not([aria-busy=true])]:opacity-50",
        link: "text-primary underline-offset-4 hover:underline active:translate-y-0 [&:disabled]:bg-transparent! [&:disabled]:border-transparent! [&:disabled:not([aria-busy=true])]:opacity-50",
      },
      size: {
        "default": "h-10 px-4 py-2 has-[>svg]:pl-3.5",
        "sm": "h-9 gap-1.5 px-3 has-[>svg]:pl-2.5",
        "lg": "h-11 px-6 has-[>svg]:pl-5",
        "icon": "size-9 pointer-coarse:min-w-11",
        "icon-sm": "size-8 pointer-coarse:min-w-11",
        "icon-lg": "size-10 pointer-coarse:min-w-11",
      },
    },
    defaultVariants: {
      variant: "default",
      size: "default",
    },
  },
)
export type ButtonVariants = VariantProps<typeof buttonVariants>
