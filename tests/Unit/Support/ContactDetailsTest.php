<?php

namespace Tests\Unit\Support;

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
            'disfarce (.) com espaços' => ['exemplo (.) com'],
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
