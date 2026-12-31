<?php

namespace App\Services\Assessment\Descriptors;

use App\Models\Enrollment;
use App\Models\EnrollmentStatusReason;
use App\Models\User;
use App\Support\Privacy\Pseudonyms;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Normalizer;

/**
 * DADOS DE ALUNOS NUNCA ENTRAM NA BIBLIOTECA (P8.2, D2) — uma guarda de MELHOR ESFORÇO contra os
 * nomes dos alunos de quem escreve. Um descritor é um texto pedagógico reutilizável
 * («Interpreta enunciados com várias etapas»); um texto com o nome de um aluno das turmas do
 * autor não entra (criar, alterar, partilhar, restaurar), e a recusa diz quais são as palavras.
 *
 * QUE ALUNOS: as inscrições das turmas onde a pessoa leciona ou observa, na organização corrente
 * (escopo global), dos anos letivos que terminaram há menos de um ano (o corrente, o anterior e os
 * que ainda vão começar), em qualquer estado — um aluno transferido ou que saiu este ano continua
 * a contar. Só fica de fora a inscrição anulada por engano. Os alunos de anos antigos não contam.
 *
 * COMO SE COMPARA: as partes de um nome contam-se como em `Pseudonyms` (as palavras de ligação —
 * «de», «da»… — não contam); o texto e os nomes passam a NFC, sem hífen suave nem caracteres de
 * largura zero, e comparam-se sem maiúsculas nem acentos.
 *
 * FORTE OU FRACA: é forte (recusa sempre) uma palavra com maiúscula inicial que não está no início
 * de uma frase, ou um nome e um apelido do mesmo aluno seguidos, em qualquer caixa — as palavras de
 * ligação entre eles («de», «da», «do», «dos», «das», «d'») não os separam («a maria de sousa»), mas o
 * «e» separa («clara e dias» pede confirmação). O resto é fraco — provavelmente uma palavra
 * comum («clara», «dias»). NO INÍCIO DE UMA FRASE (o começo do texto, ou depois de «.», «!», «?» ou
 * de uma quebra de linha) a maiúscula é da frase e não do nome: um nome isolado aí pede confirmação
 * («Clara organização…»). O professor pode confirmar que não se refere a um aluno; ao partilhar,
 * nunca há confirmação: qualquer coincidência recusa.
 *
 * O que não sabe ver (o nome de um aluno de outra turma, uma alcunha), o ecrã di-lo: «Sem nomes
 * nem dados de alunos».
 */
class DescriptorTextGuard
{
    /**
     * As palavras de ligação que podem estar ENTRE um nome e um apelido («maria de sousa», «rui d'ávila»;
     * o apóstrofo, reto ou curvo, separa o «d» da palavra). O «e» não liga: «clara e dias» são duas
     * palavras soltas e pedem confirmação.
     */
    private const LINKING_PARTICLES = ['de', 'da', 'do', 'dos', 'das', 'd'];

    /** Caracteres invisíveis que separariam um nome sem se verem: hífen suave e larguras zero. */
    private const INVISIBLE = ["\u{00AD}", "\u{200B}", "\u{200C}", "\u{200D}", "\u{2060}", "\u{FEFF}"];

    /**
     * Os nomes já lidos, só numa cópia feita por `remembering()` (um restauro inspeciona muitas
     * linhas de uma vez). A instância normal lê sempre de novo: um controlador pode durar mais do
     * que um pedido, e um aluno inscrito entretanto tem de contar logo.
     *
     * @var array{user: int, names: list<string>}|null
     */
    private ?array $remembered = null;

    /** Uma cópia que lê os nomes de `$author` uma só vez, para inspecionar muitos textos seguidos. */
    public function remembering(User $author): self
    {
        $copy = clone $this;
        $copy->remembered = ['user' => (int) $author->getKey(), 'names' => $this->studentNames($author)];

        return $copy;
    }

    public function inspect(string $text, User $author): ?DescriptorNameMatch
    {
        /** @var array<string, array<int, true>> $owners parte do nome => alunos que a têm */
        $owners = [];

        foreach ($this->studentNames($author) as $index => $name) {
            foreach (self::words($name) as $token) {
                $folded = self::fold($token);

                if (mb_strlen($folded) >= 2 && ! in_array($folded, Pseudonyms::PARTICLES, true)) {
                    $owners[$folded][$index] = true;
                }
            }
        }

        if ($owners === []) {
            return null;
        }

        [$words, $sentenceStarts] = self::wordsWithSentenceStarts($text);
        $found = [];
        $strong = false;

        foreach ($words as $position => $word) {
            $folded = self::fold($word);

            if (! isset($owners[$folded])) {
                continue;
            }

            $found[] = $word;
            $capitalised = mb_strtolower(mb_substr($word, 0, 1)) !== mb_substr($word, 0, 1);

            // Maiúscula fora do início de uma frase: um nome.
            if ($capitalised && ! isset($sentenceStarts[$position])) {
                $strong = true;
            }

            // Duas partes do nome do mesmo aluno seguidas («clara dias», «maria de sousa»): um nome.
            $next = null;

            for ($after = $position + 1; isset($words[$after]); $after++) {
                $candidate = self::fold($words[$after]);

                if (! in_array($candidate, self::LINKING_PARTICLES, true)) {
                    $next = $candidate;

                    break;
                }
            }

            if ($next !== null && isset($owners[$next]) && array_intersect_key($owners[$folded], $owners[$next]) !== []) {
                $strong = true;
            }
        }

        return $found === [] ? null : new DescriptorNameMatch(array_values(array_unique($found)), $strong);
    }

    /**
     * @return list<string>
     */
    private function studentNames(User $author): array
    {
        $since = Carbon::today()->subYear()->toDateString();

        if ($this->remembered !== null && $this->remembered['user'] === (int) $author->getKey()) {
            return $this->remembered['names'];
        }

        return array_values(Enrollment::query()
            ->where(fn ($reason) => $reason
                ->whereNull('status_reason')
                ->orWhere('status_reason', '!=', EnrollmentStatusReason::AnnulledByMistake->value))
            ->whereHas('schoolClass', fn ($classes) => $classes
                ->whereHas('teachers', fn ($teachers) => $teachers->whereKey($author->getKey()))
                ->whereHas('academicYear', fn ($years) => $years->whereDate('ends_on', '>=', $since)))
            ->with('student.identity')
            ->get()
            ->map(fn (Enrollment $enrollment): ?string => $enrollment->student?->identity?->display_name)
            ->filter(fn (?string $name): bool => is_string($name) && trim($name) !== '')
            ->unique()
            ->all());
    }

    /**
     * As palavras do texto em NFC, sem caracteres invisíveis, com as marcas combinadas que sobrem.
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        return self::wordsWithSentenceStarts($text)[0];
    }

    /**
     * As palavras e as posições das que começam uma frase: a primeira do texto e as que vêm depois de
     * «.», «!», «?» ou de uma quebra de linha (com espaços, aspas ou parênteses pelo meio).
     *
     * @return array{0: list<string>, 1: array<int, true>}
     */
    private static function wordsWithSentenceStarts(string $text): array
    {
        $visible = str_replace(self::INVISIBLE, '', $text);
        $normalized = Normalizer::normalize($visible, Normalizer::FORM_C);
        $clean = is_string($normalized) ? $normalized : $visible;

        preg_match_all('/[\p{L}\p{M}\p{N}]+/u', $clean, $matches, PREG_OFFSET_CAPTURE);

        $words = [];
        $starts = [];

        foreach ($matches[0] as $index => [$word, $offset]) {
            // Os espaços (sem as quebras de linha), as aspas, os parênteses e os travessões não contam.
            $before = (string) preg_replace('/[\h«»"\'“”‘’(\[{\-—–]+$/u', '', substr($clean, 0, $offset));

            if ($before === '' || preg_match('/[.!?…\n\r]$/u', $before) === 1) {
                $starts[$index] = true;
            }

            $words[] = $word;
        }

        return [$words, $starts];
    }

    private static function fold(string $value): string
    {
        return mb_strtolower(Str::ascii($value));
    }
}
