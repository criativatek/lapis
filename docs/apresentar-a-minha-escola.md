# «Apresentar o Lapispro à minha escola»

Recurso **facultativo e gratuito** para o professor que queira dar a conhecer o Lapispro à Direção da
sua escola. Público (sem registo) e em todos os planos.

## O que é

- **Sugestão de mensagem para a Direção** — assunto e texto que o professor adapta e copia («Ver
  mensagem», «Copiar mensagem», «Copiar assunto», «Repor o texto original»). A cópia leva texto simples
  e, quando o navegador deixa, também HTML (parágrafos, acentos e ligações para Gmail/Outlook); sem a
  API de área de transferência (HTTP sem TLS) recorre ao `execCommand('copy')`.
- **Apresentação institucional** — uma folha A4 vertical em PDF («Pré-visualizar» abre-a num novo
  separador, «Descarregar PDF» guarda-a).

## Onde está

| Local | Caminho |
|---|---|
| Site público — página do recurso | `/recursos/apresentar-a-minha-escola` (`marketing/PresentToSchool`, declarada em `PublicPages`) |
| Site público — Recursos | cartão no fim de `/recursos` e entrada no rodapé (`RESOURCE_NAV`) |
| Site público — Segurança | bloco antes do fecho de `/seguranca` |
| Configurações | último item do menu das Configurações: `/settings/apresentar-a-minha-escola` (só `auth`; nome da conta pré-preenchido na assinatura) |
| Centro de Ajuda | artigo `account.present-to-school` («Conta e dados»), com o botão para as Configurações |
| PDF | `public/documentos/apresentacao-institucional-lapispro.pdf` (estático, versionado) |

Sem entrada na barra lateral, sem aviso, sem tarefa e fora do primeiro acesso.

## O que não faz (por decisão)

Não envia emails, não recolhe contactos nem a identidade da escola ou da Direção, não regista se o
recurso foi aberto, copiado, descarregado ou enviado, não guarda respostas, não tem lembretes e nada
depende de ser usado. As rotas só mostram: sem `usage:`, sem auditoria, sem tabelas, sem migrações,
sem IA. A mensagem vive **em memória** no navegador (sem `localStorage`/`sessionStorage`) e desaparece
ao recarregar. O PDF é servido pelo servidor web sem passar pela aplicação, e por isso funciona sem
IA, sem SMTP e sem base de dados.

## Atualizar o PDF

A fonte é `resources/views/documents/school-presentation.blade.php` (texto e composição) e
`App\Services\Documents\SchoolPresentation\SchoolPresentationPdf` (data impressa `UPDATED_ON`,
endereço do site, contacto, cores e ícones Lucide). O motor é o `DompdfPrinter` dos outros
documentos (sem rede nem ficheiros; logótipo, ícones e QR embutidos como SVG; o QR é desenhado
localmente com `bacon/bacon-qr-code`).

```sh
php artisan lapis:school-presentation-pdf          # escreve public/documentos/…pdf
php artisan lapis:school-presentation-pdf --output=/tmp/ensaio.pdf
```

Depois de gerar: confirmar que tem **uma página** e rever a folha. `SchoolPresentationPdfTest` falha
se o ficheiro publicado não disser o mesmo que a fonte, se passar de uma página, se faltar algum
bloco obrigatório ou se aparecer um preço, uma campanha ou uma garantia.

## Afirmações e onde se confirmam

Cada medida de segurança da folha e da mensagem repete a secção «Segurança» da Política de
Privacidade (`App\Support\Legal\LegalDocuments`) e corresponde ao código:

| Afirmação | Onde |
|---|---|
| A ficha de identificação guarda o nome e o número de processo cifrados, em tabela separada | `StudentIdentity` (`display_name`, `school_number` com o cast `encrypted`). A folha nomeia só estes dois campos |
| Antes de um pedido de IA, os nomes que a aplicação reconhece são substituídos; no texto escrito à mão a deteção não é infalível | `App\Support\Privacy\AiContext`, `FreeTextGuard`; `LegalDocuments` (assistente da Ajuda sem lista de alunos). A folha só afirma a cifragem na ficha de identificação e não faz afirmações sobre o resto da aplicação |
| Autorizações verificadas no servidor | Policies, middleware `module:` e `organization` |
| Separação por organização imposta no servidor | `BelongsToOrganization` (âmbito global que recusa sem organização) |
| Dois fatores disponíveis em todas as contas, tal como passkeys | Fortify; Configurações › Segurança (obrigatório só no Ensino Superior com dados reais, `HigherEducation\Conditions`) |
| Operações relevantes registadas com autor e data, incluindo o acesso técnico | `AuditEvent` (`causer_id`, `created_at`); Política de Privacidade, «Acesso técnico da nossa equipa» |
| Base gratuito; Institucional ainda não disponível para adesão | `EntitlementsSeeder`, página «Planos», artigo `account.plans` |
| Contacto `geral@lapispro.com` | `platform_settings.contact_email` publicado em produção (rodapé e «Sobre» do site) |
