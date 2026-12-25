<?php

namespace App\Rules;

use App\Models\InstrumentStudentComment;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Um texto longo tem de caber na coluna TEXT (65 535 BYTES no MySQL) tal como vai ser gravado.
 * O limite em caracteres não chega: emojis ocupam 4 bytes e o cast `encrypted` multiplica o
 * tamanho por ≈ 16/9. Mede-se o que seria gravado — o texto cifrado ou os bytes UTF-8 — e
 * recusa-se ANTES de qualquer escrita, com uma mensagem que o professor consegue seguir, em vez
 * de um erro 500 da base de dados (ou, no SQLite, de um texto que depois não se restaura).
 */
class FitsStoredColumn implements ValidationRule
{
    public function __construct(
        private readonly string $subject = 'O comentário',
        private readonly bool $encrypted = false,
    ) {}

    public static function encrypted(string $subject = 'O comentário'): self
    {
        return new self($subject, true);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        $stored = $this->encrypted ? InstrumentStudentComment::sealBody($value) : $value;

        if (strlen($stored) > InstrumentStudentComment::BODY_MAX_BYTES) {
            $fail(__(':subject é demasiado longo para ser guardado com segurança. Encurte-o (emojis e alguns símbolos ocupam mais espaço).', [
                'subject' => $this->subject,
            ]));
        }
    }
}
