<?php

/**
 * The most common Portuguese surnames, in the capitalised form they are
 * written in, one entry per name.
 *
 * WHAT IT IS FOR. `App\Support\Privacy\FreeTextGuard` uses it, with
 * `common-given-names-pt.php`, on text a teacher wrote by hand, to catch the
 * case the roster cannot: a SURNAME ALONE («o Almeida faltou»), in a flow that
 * has no roster (the Centro de Ajuda) or about a person who is not in it. A
 * match is treated as a person: replaced by «[nome removido]» where nothing
 * comes back, or carried as a marker and put back where the text returns to the
 * teacher.
 *
 * WHAT IT IS NOT. A name detector. A surname that is not here is not seen.
 * Matching is whole-word, accent-insensitive and ONLY with the capital — a
 * surname in lower case is an ordinary word («silva», a bramble) and is never
 * touched.
 *
 * LEFT OUT ON PURPOSE: surnames that are also everyday words and that would
 * damage ordinary prose when capitalised at the start of a sentence — Costa,
 * Pinto, Cruz, Reis, Rocha, Neves, Moura, Faria, Luz, Rosa, Valente, Prata.
 * Versioned with the code: change it in review, not in the database.
 *
 * @return list<string>
 */
return [
    'Abreu', 'Almeida', 'Alves', 'Amaral', 'Andrade', 'Antunes', 'Araújo', 'Azevedo', 'Baptista', 'Barbosa',
    'Barros', 'Bastos', 'Batista', 'Borges', 'Brito', 'Cabral', 'Calado', 'Campos', 'Cardoso', 'Carvalho',
    'Castro', 'Coelho', 'Cordeiro', 'Correia', 'Cunha', 'Dantas', 'Dias', 'Domingues', 'Esteves', 'Fernandes',
    'Ferraz', 'Ferreira', 'Figueiredo', 'Fonseca', 'Fontes', 'Freitas', 'Gomes', 'Gonçalves', 'Guerreiro', 'Henriques',
    'Jesus', 'Leitão', 'Lima', 'Lopes', 'Loureiro', 'Macedo', 'Machado', 'Magalhães', 'Marques', 'Martins',
    'Matos', 'Medeiros', 'Meireles', 'Melo', 'Mendes', 'Miranda', 'Monteiro', 'Morais', 'Moreira', 'Mota',
    'Nogueira', 'Nunes', 'Oliveira', 'Pacheco', 'Paiva', 'Peixoto', 'Pereira', 'Pires', 'Ramos', 'Rebelo',
    'Ribeiro', 'Rodrigues', 'Sampaio', 'Santana', 'Santos', 'Sequeira', 'Serrano', 'Silva', 'Silveira', 'Simões',
    'Soares', 'Sobral', 'Sousa', 'Tavares', 'Teixeira', 'Torres', 'Vaz', 'Veiga', 'Viana', 'Vieira',
];
