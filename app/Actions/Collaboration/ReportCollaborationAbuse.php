<?php

namespace App\Actions\Collaboration;

use App\Actions\Support\OpenSupportRequest;
use App\Models\CollaborationInvitation;
use App\Models\DirectCollaborationRequest;
use App\Models\SupportCategory;
use App\Models\SupportRequest;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Collaboration\PersonalCollaboration;

/**
 * A DENÚNCIA de um convite ou de um pedido direto entre contas pessoais
 * (docs/colaboracao-entre-contas-pessoais.md, secção 8). Reutiliza a Central de Suporte: abre um
 * pedido de suporte comum, pela MESMA ação (`OpenSupportRequest`), em nome de quem denuncia.
 *
 * SÓ METADADOS OPACOS. O pedido de suporte leva um assunto fixo, a categoria «Outro assunto»
 * (o catálogo de categorias tem um CHECK na base de dados e não cresce por isto) e, como
 * referência técnica, o tipo e o ULID do convite ou do pedido — nunca a linha de apresentação,
 * o texto do pedido, a identificação do aluno, notas ou endereços. A descrição é uma frase fixa
 * e, se quem denuncia quiser, o que ele próprio escrever (um ato seu).
 *
 * O SUPORTE NÃO GANHA LEITURA. A referência não abre nada: o envelope só o leem as duas partes
 * (DirectCollaborationAccess), e uma sessão de suporte numa conta continua a receber 404.
 * Quem é a conta denunciada resolve-o o operador com `collaboration:report-lookup`, que mostra
 * as contas envolvidas e nada do conteúdo; o que fazer com ela (desativar a conta, por exemplo)
 * é decisão sua, pelas ferramentas do backoffice que já existem.
 */
class ReportCollaborationAbuse
{
    public const SUBJECT = 'Denúncia de utilização abusiva — colaboração entre contas';

    public const NOTE_MAX = 2000;

    public function __construct(
        private readonly OpenSupportRequest $open,
        private readonly PersonalCollaboration $collaboration,
        private readonly AuditLog $audit,
    ) {}

    /** A referência técnica de um convite ou de um pedido: o tipo e o ULID, nada mais. */
    public static function reference(CollaborationInvitation|DirectCollaborationRequest $subject): string
    {
        return ($subject instanceof CollaborationInvitation ? 'colaboracao-convite:' : 'colaboracao-pedido:').$subject->ulid;
    }

    public function report(User $reporter, CollaborationInvitation|DirectCollaborationRequest $subject, ?string $note): SupportRequest
    {
        $isInvitation = $subject instanceof CollaborationInvitation;
        $note = $note !== null ? trim($note) : '';

        $description = $isInvitation
            ? 'Denúncia de utilização abusiva de um convite de colaboração recebido.'
            : 'Denúncia de utilização abusiva de um pedido de colaboração direto.';
        $description .= ' O conteúdo do convite ou do pedido não é anexado a esta denúncia.';

        if ($note !== '') {
            $description .= "\n\nComentário de quem denuncia:\n".$note;
        }

        $request = $this->open->open([
            'category' => SupportCategory::Other->value,
            'subject' => self::SUBJECT,
            'description' => $description,
            'technical_reference' => self::reference($subject),
            'technical_route' => $isInvitation ? '/colaboracao/colegas' : '/colaboracao/diretos/'.$subject->ulid,
        ], $reporter, $this->collaboration->personalOrganization($reporter));

        // Sem a referência do pedido de suporte: ligaria uma pessoa a um pedido que a retenção do suporte
        // anonimiza aos 24 meses (ADR-0011 §10). Só ids e códigos, como o resto da auditoria da colaboração.
        $this->audit->recordPlatform('collaboration.reported', $reporter, (string) __('Denúncia de utilização abusiva na colaboração.'), [
            'subject' => $isInvitation ? 'invitation' : 'direct_request',
            'subject_id' => $subject->getKey(),
            'has_note' => $note !== '',
        ]);

        return $request;
    }
}
