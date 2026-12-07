<?php

namespace Tests\Unit\Ai;

use App\Support\Privacy\FreeTextGuard;
use App\Support\Privacy\Pseudonyms;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * NOMES PRÓPRIOS CURTOS: «a Ana», «o Rui», «o Zé», «Sá».
 *
 * Até aqui só as partes do nome com quatro ou mais caracteres eram mapeadas
 * isoladamente, e um professor escreve «o Rui», não «Rui Luz Costa». A regra
 * nova mapeia toda a parte com duas ou mais letras que não seja uma partícula,
 * com correspondência exata (maiúsculas e palavra inteira) para não estragar
 * palavras comuns.
 */
class PseudonymShortNamesTest extends TestCase
{
    private function map(): Pseudonyms
    {
        return Pseudonyms::of(['Ana Sá', 'Rui Luz Costa', 'Zé Maria Pinto']);
    }

    #[Test]
    public function short_first_names_written_alone_are_replaced(): void
    {
        $text = $this->map()->apply('A Ana e o Rui falaram com o Zé.');

        $this->assertSame('A Aluno A e o Aluno B falaram com o Aluno C.', $text);
    }

    #[Test]
    public function short_surnames_are_replaced_too(): void
    {
        $text = $this->map()->apply('A Sá chegou tarde. A Luz também.');

        $this->assertStringNotContainsString('Sá', $text);
        $this->assertStringNotContainsString('Luz', $text);
        $this->assertStringContainsString('Aluno A', $text);
        $this->assertStringContainsString('Aluno B', $text);
    }

    #[Test]
    public function a_longer_word_that_merely_contains_a_short_name_is_left_alone(): void
    {
        $text = 'A Anabela e o Ruivo; o Sábio e a Luzia.';

        $this->assertSame($text, $this->map()->apply($text));
    }

    #[Test]
    public function short_parts_match_the_capitalisation_the_name_was_registered_with(): void
    {
        $text = 'A ana e o rui; a luz do dia, o zé povinho, sá.';

        $this->assertSame($text, $this->map()->apply($text));
    }

    #[Test]
    public function particles_are_never_replaced_on_their_own(): void
    {
        $map = Pseudonyms::of(['Rui de Sá e Costa', 'Ana da Silva dos Santos']);

        $text = 'O Rui de manhã e a Ana da escola, dos amigos e das aulas, do Pedro, e van, von, di, du, la, le.';
        $replaced = $map->apply($text);

        $this->assertStringContainsString('de manhã', $replaced);
        $this->assertStringContainsString('da escola', $replaced);
        $this->assertStringContainsString('dos amigos e das aulas', $replaced);
        $this->assertStringContainsString('van, von, di, du, la, le', $replaced);
        $this->assertStringNotContainsString('Rui', $replaced);
        $this->assertStringNotContainsString('Ana', $replaced);
    }

    #[Test]
    public function an_initial_with_a_full_stop_is_not_a_name(): void
    {
        $map = Pseudonyms::of(['Rui J. Costa']);

        $this->assertStringContainsString('J.', $map->apply('A inicial J. aparece no texto.'));
    }

    #[Test]
    public function a_bare_part_is_never_put_back_as_anybodys_full_name(): void
    {
        $map = Pseudonyms::of(['Ana Costa', 'Ana Sousa', 'Rui Pereira']);
        $guard = new FreeTextGuard;

        // Rewrite flows: the full names are pseudonyms; the bare «Ana» and «Rui»
        // are protected and come back as written.
        $this->assertSame('A Ana empurrou o Rui; Aluno A também.', $map->applyFullNames('A Ana empurrou o Rui; Ana Costa também.'));
        $this->assertSame(['Ana', 'Rui'], $map->partsIn('A Ana empurrou o Rui; Aluno A também.'));
        $this->assertSame([], $map->partsIn('Aluno A e Aluno C.'));

        // One-way flows: the part is removed, never attributed.
        $this->assertSame(
            'A [nome removido] empurrou o [nome removido]; Aluno A também.',
            $guard->forOneWayRequest('A Ana empurrou o Rui; Ana Costa também.', $map),
        );

        // And what comes back never contains a full name that was not sent.
        $this->assertSame('Ana Costa também.', $map->rehydrate('Aluno A também.'));
        $this->assertSame('A [nome removido] empurrou', $map->rehydrate('A [nome removido] empurrou'));
    }

    #[Test]
    public function a_middle_name_alone_is_not_turned_into_a_shortened_full_name(): void
    {
        $map = Pseudonyms::of(['Zé Maria Pinto']);

        $this->assertSame('A Maria chegou.', $map->applyFullNames('A Maria chegou.'));
        $this->assertSame(['Maria'], $map->partsIn('A Maria chegou.'));
        $this->assertSame('A [nome removido] chegou.', (new FreeTextGuard)->forOneWayRequest('A Maria chegou.', $map));
    }

    #[Test]
    public function a_surname_that_is_an_ordinary_word_is_protected_not_replaced(): void
    {
        $map = Pseudonyms::of(['Ana Luz']);

        $this->assertSame('Luz natural entra.', $map->applyFullNames('Luz natural entra.'));
        $this->assertSame(['Luz'], $map->partsIn('Luz natural entra.'));
    }

    #[Test]
    public function the_guard_carries_the_parts_as_words_to_protect_in_a_rewrite(): void
    {
        $map = Pseudonyms::of(['Ana Luz']);
        $text = $map->applyFullNames('Luz natural entra e a Ana saiu.');

        $words = (new FreeTextGuard)->forRewrite($text, $map->partsIn($text));
        sort($words);
        $this->assertSame(['Ana', 'Luz'], $words);
    }

    #[Test]
    public function a_stored_apostrophe_matches_either_apostrophe_and_the_surname_alone(): void
    {
        $map = Pseudonyms::of(["Maria D'Almeida"]);

        $this->assertSame('Aluno A chegou.', $map->apply("Maria D'Almeida chegou."));
        $this->assertSame('Aluno A chegou.', $map->apply('Maria D’Almeida chegou.'));
        $this->assertSame('O Aluno A chegou tarde.', $map->apply('O Almeida chegou tarde.'));
        $this->assertSame('O Aluno A chegou.', $map->apply("O D'Almeida chegou."));
        $this->assertSame('O Aluno A chegou.', $map->apply('O D’Almeida chegou.'));
        $this->assertSame('Aluno A chegou.', $map->applyFullNames('Maria D’Almeida chegou.'));
        $this->assertFalse($map->coversEverythingIn('O D’Almeida chegou.'));
        $this->assertFalse($map->coversEverythingIn('O Almeida chegou.'));
        $this->assertSame('D’Almeida', $map->partsIn('Chegou o D’Almeida.')[0]);
        $this->assertSame('Os Almeidas e a Almeidaria.', $map->apply('Os Almeidas e a Almeidaria.'));
    }

    #[Test]
    public function hyphenated_names_are_known_whole_and_by_fragment(): void
    {
        $map = Pseudonyms::of(['Ana-Rita Sousa', 'Rui Sá-Carneiro']);

        $this->assertSame('Aluno A e Aluno A e Aluno A e Aluno A', $map->apply('Ana-Rita e Ana e Rita e Sousa'));
        $this->assertSame('O Aluno B e o Aluno B', $map->apply('O Sá-Carneiro e o Carneiro'));
        $this->assertSame('O Aluno B', $map->apply('O Sá'));
        $this->assertSame('A Ritalina e a Anabela.', $map->apply('A Ritalina e a Anabela.'));
        $this->assertSame(['Ana-Rita', 'Rita', 'Ana'], $map->partsIn('A Ana-Rita'));
    }

    #[Test]
    public function a_single_letter_fragment_is_not_a_part(): void
    {
        $map = Pseudonyms::of(["Maria D'Almeida"]);

        $this->assertSame('D e d.', $map->apply('D e d.'));
    }

    #[Test]
    public function covers_everything_in_agrees_with_the_new_rule(): void
    {
        $map = $this->map();

        $this->assertFalse($map->coversEverythingIn('O Rui chegou.'));
        $this->assertFalse($map->coversEverythingIn('A Sá chegou.'));
        $this->assertTrue($map->coversEverythingIn('O Ruivo e a Anabela chegaram.'));
        $this->assertTrue($map->coversEverythingIn($map->apply('O Rui, a Ana e o Zé chegaram.')));
    }

    #[Test]
    public function the_round_trip_puts_the_names_back(): void
    {
        $map = $this->map();

        $sent = $map->apply('O Rui ajudou o Zé.');
        $this->assertSame('O Aluno B ajudou o Aluno C.', $sent);

        // A model answers about «o aluno B»; the article leaves with the pseudonym.
        $this->assertSame('Rui Luz Costa ajudou Zé Maria Pinto.', $map->rehydrate('Aluno B ajudou Aluno C.'));
        $this->assertSame(
            'Rui Costa ajudou Zé Pinto.',
            $map->restoringShortNames()->rehydrate('Aluno B ajudou Aluno C.'),
        );
    }
}
