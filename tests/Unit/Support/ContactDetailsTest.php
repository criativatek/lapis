<?php

namespace Tests\Unit\Support;

use App\Support\Collaboration\ColleagueSearch;
use App\Support\Collaboration\ContactDetails;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ContactDetails reconhece QUALQUER padrão de endereço (não uma lista de terminações), também
 * disfarçado, sem tomar por ligação o português corrente; e `plainName` só aceita um nome de pessoa.
 */
class ContactDetailsTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function links(): array
    {
        return [
            'terminação .info' => ['Veja lapispro-seguro.info agora'],
            'terminação .xyz' => ['Ganhou um prémio em premio.xyz'],
            'terminação .app' => ['escola.app'],
            'encurtador com caminho' => ['bit.co/abc'],
            'terminação .gov' => ['dgae.gov'],
            'disfarce [.]' => ['exemplo[.]com'],
            'disfarce (.) colado' => ['exemplo(.)com'],
            'disfarce (.) colado de um lado' => ['exemplo (.)com'],
            'disfarce [.] com espaços' => ['exemplo [.] com'],
            'disfarce dot' => ['exemplo dot com'],
            'disfarce [dot]' => ['exemplo[dot]pt'],
            'subdomínio' => ['mail.escola.edu.pt'],
            'maiúsculas' => ['VISITE PREMIO.XYZ'],
            'etiqueta de uma letra conhecida' => ['x.com'],
            'encurtador de uma letra' => ['t.co/xyz'],
            'esquema' => ['https://exemplo'],
            'esquema sem barras' => ['https:exemplo'],
            'outro esquema' => ['ftp://ficheiros'],
            'www' => ['www.exemplo'],
            'endereço IP' => ['abra 192.168.1.20'],
            'com @ antes' => ['ana@escola.pt'],
            'terminação longa' => ['Clique em premio.online'],
            'etiqueta acentuada' => ['informação.pt'],
            'etiqueta com acento e hífen' => ['escola-são.pt'],
            'etiqueta com sublinhado' => ['ana_escola.pt'],
            'terminação seguida de hífen' => ['premio.com-'],
            'abreviatura antes de terminação conhecida' => ['art.com'],
            'terminação longa com caminho' => ['premio.gratis/x'],
            'outra terminação com caminho' => ['sites.google/x'],
            'etiqueta acentuada, terminação curta' => ['prémio.app'],
            'etiqueta acentuada, terminação longa' => ['açores.info'],
            'abreviatura antes de .com com hífen' => ['ed.com-premio'],
            'abreviatura antes de .pt com hífen' => ['prof.pt-pt'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function plainText(): array
    {
        return [
            'ano' => ['Ficha do 7.º ano, 2026-2027'],
            'p.ex.' => ['Responder, p.ex. a questão 2.'],
            'números' => ['Ver os n.os 3 e 4'],
            'fim de frase' => ['Obrigada. Segue a ficha.'],
            'e/ou' => ['Leitura e/ou escrita'],
            'fração' => ['Vale 1/2 da cotação'],
            'decimal' => ['Cotação de 3.5 valores'],
            'abreviatura' => ['Sr. Silva, Prof.ª Ana'],
            'acento antes do ponto' => ['Olá.Segue em anexo'],
            'versão' => ['Critérios v2.0'],
            'ficheiro' => ['Segue a ficha.pdf e a grelha.xlsx'],
            'Ex.mo' => ['Ex.mo Senhor'],
            'Ex.ma' => ['Ex.ma Senhora'],
            'Ex.mos' => ['Ex.mos Senhores'],
            'Ex.mas' => ['Ex.mas Senhoras'],
            'Sec.Dr.' => ['Escola Sec.Dr. Correia Mateus'],
            'Prof.Dr.' => ['Prof.Dr. Silva'],
            'Esc.Sec.' => ['Esc.Sec. de Leiria'],
            'Av.da' => ['Av.da Liberdade'],
            'art.do' => ['o art.do regulamento'],
            'art.º' => ['o art.º 5'],
            'n.º' => ['o n.º 3'],
            'cap.IV' => ['ver o cap.IV'],
            'S.to' => ['S.to António'],
            'S.ta' => ['S.ta Maria'],
            'Prof.ª' => ['a Prof.ª Ana'],
            'Dr.ª' => ['a Dr.ª Rita'],
            'Prof. colado ao nome' => ['Prof.Ana Costa'],
            'fim de frase colado' => ['Obrigada.Segue a ficha'],
            '(.) isolado' => ['ponto final (.) no fim'],
            'Node.js' => ['Aprender Node.js'],
            'index.html' => ['Abrir o index.html'],
            'Esc.Sec.de' => ['Esc.Sec.de Leiria'],
            'Agrup.de' => ['Agrup.de Escolas'],
            'Coord.de' => ['Coord.de turma'],
            'Dep.de' => ['Dep.de Matemática'],
            'EB.de' => ['EB.de Marrazes'],
            'Obs.de' => ['Obs.de aula'],
            'Obrigada.Bom' => ['Obrigada.Bom dia'],
            'Sim.Na' => ['Sim.Na aula'],
            'Segue.Os' => ['Segue.Os alunos'],
            'Obrigado.Um' => ['Obrigado.Um abraço'],
            'Feito.Ver' => ['Feito.Ver'],
            'Fim.Sem' => ['Fim.Sem'],
            'Grupo 500.No' => ['Grupo 500.No 3.º ciclo'],
            'TIC.No' => ['Professor de TIC.No ensino'],
            'Muito.bem' => ['Muito.bem'],
            'M.to' => ['M.to obrigado'],
        ];
    }

    #[Test]
    #[DataProvider('links')]
    public function recognises_any_address_pattern(string $text): void
    {
        $this->assertTrue(ContactDetails::hasLink($text) || ContactDetails::in($text), $text);
        $this->assertTrue(ContactDetails::in($text), $text);
    }

    #[Test]
    #[DataProvider('plainText')]
    public function does_not_take_ordinary_portuguese_for_a_link(string $text): void
    {
        $this->assertFalse(ContactDetails::hasLink($text), $text);
    }

    #[Test]
    #[DataProvider('plainText')]
    public function the_preview_warning_does_not_fire_on_ordinary_portuguese(string $text): void
    {
        $this->assertFalse(ContactDetails::in($text), $text);
    }

    #[Test]
    public function colleague_search_keeps_names_with_glued_abbreviations_and_drops_clear_contacts(): void
    {
        $this->assertNotNull(ColleagueSearch::searchName('Prof.Ana Costa'));
        $this->assertNotNull(ColleagueSearch::searchName('Ana.Luz Sá'));
        $this->assertNotNull(ColleagueSearch::searchName('Dr.ª Rita Lopes'));
        foreach (['Maria M.de Lurdes Costa', 'Ana L.de Jesus', 'João P.de Melo', 'Ana Sr.de Almeida', 'Rui P.es Lima', 'Ana C.us Dias', 'Rita M.br Sá', 'Ana R.so Luz', 'Eva T.to Reis', 'Ana P.ai Silva'] as $name) {
            $this->assertNotNull(ColleagueSearch::searchName($name), $name);
            $this->assertFalse(ContactDetails::clearContactIn($name), $name);
        }
        $this->assertTrue(ContactDetails::clearContactIn('Ana prémio.app'));
        $this->assertTrue(ContactDetails::clearContactIn('Ana açores.info'));
        $this->assertNull(ColleagueSearch::searchName('Ana www.exemplo'));
        $this->assertNull(ColleagueSearch::searchName('Ana escola.pt'));
        $this->assertNull(ColleagueSearch::searchName('Ana 912 345 678'));
        $this->assertNull(ColleagueSearch::searchName('ana@escola'));
    }

    #[Test]
    public function the_refusal_can_quote_the_fragment_that_triggered_it(): void
    {
        $this->assertSame('premio.xyz', ContactDetails::linkFragment('Veja premio.xyz agora'));
        $this->assertSame('https://exemplo', ContactDetails::linkFragment('Abra https://exemplo hoje'));
        $this->assertSame('ana@escola', ContactDetails::contactFragment('Fale com ana@escola'));
        $this->assertSame('912 345 678', ContactDetails::contactFragment('Ligue 912 345 678'));
        $this->assertNull(ContactDetails::linkFragment('Esc.Sec.de Leiria'));
    }

    #[Test]
    public function phones_and_emails_still_count_as_contacts(): void
    {
        $this->assertTrue(ContactDetails::in('Ligue 912 345 678'));
        $this->assertTrue(ContactDetails::in('ana＠escola'));
        $this->assertFalse(ContactDetails::in('Ano letivo 2026-2027'));
    }

    /** @return array<string, array{string, bool}> */
    public static function names(): array
    {
        return [
            'nome simples' => ['Ana Lúcia Silva', true],
            'inicial' => ['Ana M. Silva', true],
            'iniciais juntas' => ['J.P. Costa', true],
            'abreviatura feminina' => ['Prof.ª Ana Costa', true],
            'apóstrofo' => ["Joana D'Ávila", true],
            'apóstrofo tipográfico' => ['Joana D’Ávila', true],
            'hífen' => ['Ana-Rita Sousa', true],
            'domínio' => ['Ana lapis.info', false],
            'terminação desconhecida' => ['premio.xyz', false],
            'encurtador' => ['bit.co/abc', false],
            'disfarce' => ['exemplo[.]com', false],
            'telefone' => ['Ana 912345678', false],
            'algarismo' => ['Ana 2', false],
            'arroba' => ['ana@escola', false],
            'parênteses' => ['Ana (escola)', false],
            'sublinhado' => ['Ana_Silva', false],
            'ponto seguido de letras' => ['Ana.Silva', false],
            'dois pontos' => ['Ana: clique', false],
            'vazio' => ['   ', false],
            'só pontuação' => ["'-", false],
            'longo de mais' => [str_repeat('Ana ', 21), false],
        ];
    }

    #[Test]
    #[DataProvider('names')]
    public function a_plain_name_has_only_letters_spaces_apostrophes_hyphens_and_initials(string $name, bool $plain): void
    {
        $this->assertSame($plain, ContactDetails::plainName($name), $name);
    }
}
