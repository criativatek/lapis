<?php

namespace App\Support\Legal;

use App\Models\LegalAcceptance;
use App\Models\User;

/**
 * O MODELO TRANSVERSAL DE ACEITAÇÃO DAS CONDIÇÕES DE UTILIZAÇÃO (docs/legal.md, «Aceitação transversal»).
 *
 * UMA CAIXA, UMA VEZ. Com a versão dos Termos que inclui a Declaração de Responsabilidade do Utilizador em vigor
 * (`PrivacyVersion::termsResponsibilityAt`), o registo tem uma única caixa de aceitação, desmarcada, imediatamente
 * antes de «Criar conta», e quem já tem conta aceita uma vez, com a mesma caixa, na primeira utilização depois da
 * data. Nenhuma ação, área, plano ou funcionalidade volta a pedir a mesma declaração: as condições específicas de uma
 * área (Ensino Superior, Educação Especial) remetem para ela.
 *
 * O QUE SE ACEITOU PROVA-SE PELO TEXTO, não só pela versão. O texto apresentado — a frase da caixa e os três
 * documentos, tal como as ligações os abrem — é serializado de forma estável (`encode`) e o seu sha256 viaja com o
 * formulário. Ao submeter, o servidor recalcula-o: se os documentos mudaram entretanto, a aceitação é recusada e o
 * formulário volta com a versão nova. O que se grava são as versões do servidor, nunca as do pedido.
 *
 * Sem a data, nada disto existe: `required()` é falso, o registo é o de antes e ninguém é encaminhado.
 */
final class TransversalAcceptance
{
    /** A frase da caixa única. */
    public const LABEL = 'Li e aceito os Termos de Utilização, o Acordo de Tratamento de Dados, quando aplicável, e a Declaração de Responsabilidade do Utilizador. Tomei conhecimento da Política de Privacidade.';

    /** Se há, agora, uma versão que exige a aceitação transversal. */
    public static function required(): bool
    {
        return LegalDocuments::declarationVersion() !== null;
    }

    /**
     * A frase da caixa, aos bocados: os quatro elementos são ligações. Juntos, os textos dão exatamente LABEL.
     *
     * @return list<array{text: string, href?: string}>
     */
    public static function labelSegments(): array
    {
        return [
            ['text' => 'Li e aceito os '],
            ['text' => 'Termos de Utilização', 'href' => '/termos'],
            ['text' => ', o '],
            ['text' => 'Acordo de Tratamento de Dados', 'href' => '/tratamento-de-dados'],
            ['text' => ', quando aplicável, e a '],
            ['text' => 'Declaração de Responsabilidade do Utilizador', 'href' => '/termos#'.LegalDocuments::DECLARATION_ANCHOR],
            ['text' => '. Tomei conhecimento da '],
            ['text' => 'Política de Privacidade', 'href' => '/privacidade'],
            ['text' => '.'],
        ];
    }

    /**
     * As versões em vigor, como se registam.
     *
     * @return array{terms_version: string, processing_version: string, privacy_version: string, declaration_version: string}
     */
    public static function versions(): array
    {
        return [
            ...LegalDocuments::documentVersions(),
            'declaration_version' => (string) LegalDocuments::declarationVersion(),
        ];
    }

    /**
     * O texto apresentado: a frase da caixa e os três documentos tal como as ligações os abrem, mais a lista de
     * subcontratantes para que o Acordo remete (sem o anúncio de uma
     * versão que ainda não vale, que não é texto aceite), com a identidade do responsável.
     *
     * @return array{acceptance: string, versions: array<string, string>, controller: array<string, mixed>, documents: array<string, array<string, mixed>>}
     */
    public static function presented(): array
    {
        $document = static function (array $document): array {
            unset($document['upcoming'], $document['preview']);

            return $document;
        };

        return [
            'acceptance' => self::LABEL,
            'versions' => self::versions(),
            'controller' => LegalDocuments::controller(),
            'documents' => [
                'terms' => $document(LegalDocuments::terms()),
                'processing' => $document(LegalDocuments::processing()),
                'privacy' => $document(LegalDocuments::privacy()),
                // A lista de subcontratantes, que o Acordo incorpora por remissão («a lista em vigor»).
                'subprocessors' => $document(LegalDocuments::subprocessors()),
            ],
        ];
    }

    /**
     * A forma guardada: o JSON exato cujo sha256 é o hash.
     *
     * @param  array<string, mixed>  $presented
     */
    public static function encode(array $presented): string
    {
        return json_encode($presented, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** O sha256 do texto apresentado agora. */
    public static function hash(): string
    {
        return hash('sha256', self::encode(self::presented()));
    }

    /**
     * O que o formulário (registo ou reconfirmação) precisa: a frase com as ligações, as versões e o hash do texto
     * que está a ser apresentado, para o servidor confirmar, ao submeter, que é o mesmo.
     *
     * @return array{segments: list<array{text: string, href?: string}>, label: string, text_hash: string, versions: array{terms_version: string, processing_version: string, privacy_version: string, declaration_version: string}}
     */
    public static function form(): array
    {
        return [
            'segments' => self::labelSegments(),
            'label' => self::LABEL,
            'text_hash' => self::hash(),
            'versions' => self::versions(),
        ];
    }

    /**
     * As regras de validação da caixa e do texto visto. A caixa tem de estar marcada; o hash tem de ser o do texto em
     * vigor — se os documentos mudaram depois de o formulário abrir, a aceitação é recusada.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'accept_conditions' => ['accepted'],
            'conditions_text_hash' => ['required', 'string', 'in:'.self::hash()],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'accept_conditions.accepted' => __('Para continuar, assinale a caixa de aceitação das condições de utilização.'),
            'conditions_text_hash.required' => __('Os documentos foram atualizados entretanto. Reveja a versão atual antes de aceitar.'),
            'conditions_text_hash.in' => __('Os documentos foram atualizados entretanto. Reveja a versão atual antes de aceitar.'),
        ];
    }

    /**
     * Se esta pessoa já aceitou a versão em vigor da declaração (registo ou reconfirmação) — e, quando uma alteração
     * futura o exigir (`terms_acceptance_required_from`, `processing_acceptance_required_from`), uma versão dos Termos ou
     * do Acordo não anterior à exigida. Uma versão nova dos Termos que não o exige não volta a pedir nada. Sem a data,
     * verdadeiro: não há o que aceitar.
     */
    public static function isCurrent(User $user): bool
    {
        $declaration = LegalDocuments::declarationVersion();

        if ($declaration === null) {
            return true;
        }

        $versions = LegalDocuments::documentVersions();

        return LegalAcceptance::query()
            ->where('user_id', $user->getKey())
            ->where('declaration_version', $declaration)
            ->when(self::requiredFrom('terms_acceptance_required_from', $versions['terms_version']), fn ($query, string $from) => $query->where('terms_version', '>=', $from))
            ->when(self::requiredFrom('processing_acceptance_required_from', $versions['processing_version']), fn ($query, string $from) => $query->where('processing_version', '>=', $from))
            ->exists();
    }

    /**
     * A versão mínima de um documento que uma aceitação tem de ter (`lapis.legal.*_acceptance_required_from`): só com
     * uma data válida e já alcançada pela versão em vigor desse documento. Sem ela, nada (só a declaração conta).
     */
    private static function requiredFrom(string $key, string $current): ?string
    {
        $from = config("lapis.legal.{$key}");

        if (! is_string($from) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1 || $from > $current) {
            return null;
        }

        return $from;
    }
}
