<?php

namespace App\Support\Accounts;

/**
 * Um ficheiro que não saiu no encerramento de uma conta, como referência técnica controlada: o
 * tipo de ficheiro, o id do registo que aponta para ele, o disco, o motivo (vocabulário fechado)
 * e, quando o disco lançou uma exceção, o nome curto da classe.
 *
 * NUNCA O CAMINHO NEM O NOME DO FICHEIRO, nem a mensagem da exceção: podem dizer mais do que um
 * id. Quem lê isto está a tratar uma falha, não a procurar uma pessoa.
 */
final readonly class ClosureFileFailure
{
    public const KIND_STUDENT_PHOTO = 'student_photo';

    public const KIND_EVALUATION_SHEET_FILE = 'evaluation_sheet_file';

    public function __construct(
        public string $kind,
        public int $recordId,
        public string $disk,
        public ClosureFileFailureReason $reason,
        public ?string $errorClass = null,
    ) {}

    /**
     * @return array{kind: string, record_id: int, disk: string, reason: string, error_class: string|null}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'record_id' => $this->recordId,
            'disk' => $this->disk,
            'reason' => $this->reason->value,
            'error_class' => $this->errorClass,
        ];
    }

    public static function kindLabel(string $kind): string
    {
        return match ($kind) {
            self::KIND_STUDENT_PHOTO => __('Fotografia de aluno'),
            self::KIND_EVALUATION_SHEET_FILE => __('Ficheiro de pauta exportada'),
            default => __('Ficheiro'),
        };
    }

    /** A tabela do registo que aponta para o ficheiro: a referência técnica que o Backoffice mostra. */
    public static function kindTable(string $kind): string
    {
        return match ($kind) {
            self::KIND_STUDENT_PHOTO => 'student_identities',
            self::KIND_EVALUATION_SHEET_FILE => 'evaluation_sheet_exports',
            default => 'desconhecida',
        };
    }
}
