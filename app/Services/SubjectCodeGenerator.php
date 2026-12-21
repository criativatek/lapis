<?php

namespace App\Services;

use App\Models\Subject;
use Illuminate\Support\Str;

/**
 * O CÓDIGO DE UMA DISCIPLINA, quando o professor não o escreve.
 *
 * O código deixou de ser um campo obrigatório de quem está a começar: se vier
 * vazio, deriva-se do nome — a abreviatura em maiúsculas e sem acentos
 * («Português» → PORT, «Educação Física» → EF) — e garante-se a unicidade no
 * mesmo âmbito em que a base de dados a exige (`organization_id` + `code`), com
 * um sufixo numérico em caso de colisão (PORT, PORT2, PORT3…). A coluna
 * continua NOT NULL e o código fica sempre preenchido: exportações, pacotes de
 * configuração e importações leem-no como sempre.
 *
 * A pesquisa corre pelo modelo, logo sob o âmbito da organização atual — o
 * mesmo âmbito da regra `unique` de SubjectRequest. Compara-se sem distinguir
 * maiúsculas, como a colação da base de dados.
 */
class SubjectCodeGenerator
{
    /** Palavras de ligação que não entram nas iniciais («Estudo do Meio» → EM). «A» e «B» ficam: distinguem «Matemática A» de «Matemática B». */
    private const LINKING_WORDS = ['as', 'os', 'e', 'de', 'da', 'do', 'das', 'dos', 'em', 'na', 'no', 'nas', 'nos'];

    private const MAX_LENGTH = 32;

    /**
     * @param  Subject|null  $ignoring  a disciplina em edição: o seu próprio código não conta como ocupado
     */
    public function for(string $name, ?Subject $ignoring = null): string
    {
        $base = $this->abbreviation($name);
        $candidate = $base;

        for ($suffix = 2; $this->isTaken($candidate, $ignoring); $suffix++) {
            $candidate = $base.$suffix;
        }

        return $candidate;
    }

    public function abbreviation(string $name): string
    {
        $words = preg_split('/[^A-Z0-9]+/', Str::upper(Str::ascii($name)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $significant = array_values(array_filter(
            $words,
            fn (string $word): bool => ! in_array(strtolower($word), self::LINKING_WORDS, true),
        ));

        if ($significant === []) {
            $significant = $words;
        }

        $code = match (true) {
            $significant === [] => 'DISC',
            count($significant) === 1 => substr($significant[0], 0, 4),
            default => implode('', array_map(fn (string $word): string => $word[0], array_slice($significant, 0, 6))),
        };

        // O sufixo numérico tem de caber sempre nos 32 caracteres da coluna.
        return substr($code, 0, self::MAX_LENGTH - 6);
    }

    private function isTaken(string $code, ?Subject $ignoring): bool
    {
        return Subject::query()
            ->whereRaw('LOWER(code) = ?', [strtolower($code)])
            ->when($ignoring !== null, fn ($query) => $query->whereKeyNot($ignoring?->getKey()))
            ->exists();
    }
}
