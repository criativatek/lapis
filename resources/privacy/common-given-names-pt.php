<?php

/**
 * The most common Portuguese given names, in the capitalised form they are
 * written in, one entry per name.
 *
 * WHAT IT IS FOR. `App\Support\Privacy\FreeTextGuard` uses it on text a teacher
 * wrote by hand, to catch a first name the application was never told about — a
 * sibling, a colleague, a pupil from another class. A name on this list that is
 * not one of the class's own students is treated as a person: replaced by
 * «[nome removido]» where nothing comes back, or carried as a marker and put
 * back where the text returns to the teacher.
 *
 * WHAT IT IS NOT. It is not a name detector. A name that is not here is not
 * seen, and the list is deliberately short enough to be reviewed in one sitting.
 * Matching is whole-word and case-sensitive on the capitalised form, so «rosa»
 * the colour is never touched.
 *
 * LEFT OUT ON PURPOSE: names that are also everyday words and that would
 * damage ordinary prose when capitalised at the start of a sentence — Rosa,
 * Luz, Paz, Flor, Sol, Graça, Dores, Maria's neighbours in that sense.
 * Versioned with the code: change it in review, not in the database.
 *
 * @return list<string>
 */
return [
    // Masculine
    'Afonso', 'Alexandre', 'Alberto', 'Alfredo', 'Álvaro', 'André', 'Ângelo', 'António', 'Armando', 'Artur',
    'Augusto', 'Bernardo', 'Bruno', 'Caetano', 'Carlos', 'Celso', 'César', 'Cláudio', 'Cristiano', 'Daniel',
    'David', 'Délio', 'Diogo', 'Dinis', 'Duarte', 'Edgar', 'Eduardo', 'Emanuel', 'Emílio', 'Enzo',
    'Ernesto', 'Fábio', 'Fernando', 'Filipe', 'Francisco', 'Frederico', 'Gabriel', 'Gaspar', 'Gil', 'Gonçalo',
    'Guilherme', 'Gustavo', 'Heitor', 'Hélder', 'Henrique', 'Hugo', 'Humberto', 'Ivo', 'Jaime', 'Joaquim',
    'Joel', 'Jorge', 'José', 'Josué', 'Júlio', 'Lourenço', 'Leandro', 'Leonardo', 'Lucas', 'Luís',
    'Manuel', 'Marcelo', 'Marco', 'Marcos', 'Mário', 'Martim', 'Mateus', 'Matias', 'Mauro', 'Micael',
    'Miguel', 'Nelson', 'Nuno', 'Orlando', 'Osvaldo', 'Paulo', 'Pedro', 'Rafael', 'Raúl', 'Renato',
    'Ricardo', 'Roberto', 'Rodrigo', 'Rúben', 'Rui', 'Salvador', 'Samuel', 'Sandro', 'Santiago', 'Sérgio',
    'Simão', 'Tadeu', 'Telmo', 'Tiago', 'Tomás', 'Tomé', 'Valentim', 'Vasco', 'Vicente', 'Vítor',
    'Xavier', 'Zé', 'Adriano', 'Anselmo', 'Ariel', 'Benjamim', 'Cristóvão', 'Denis', 'Dário', 'Ezequiel',
    'Fausto', 'Flávio', 'Horácio', 'Isaac', 'Ismael', 'Jonas', 'Jacinto', 'Leonel', 'Lino', 'Márcio',
    'Moisés', 'Nélson', 'Noé', 'Óscar', 'Patrício', 'Ramiro', 'Reinaldo', 'Rómulo', 'Sebastião', 'Wilson',

    // Feminine
    'Adriana', 'Alexandra', 'Alice', 'Alícia', 'Amélia', 'Ana', 'Andreia', 'Ângela', 'Anabela', 'Antónia',
    'Beatriz', 'Bárbara', 'Bianca', 'Bruna', 'Camila', 'Carla', 'Carlota', 'Carolina', 'Catarina', 'Cátia',
    'Cecília', 'Clara', 'Cláudia', 'Cristina', 'Daniela', 'Débora', 'Diana', 'Dora', 'Edite', 'Elisabete',
    'Eliana', 'Elsa', 'Emília', 'Érica', 'Eva', 'Fabiana', 'Fátima', 'Filipa', 'Francisca', 'Gabriela',
    'Helena', 'Helga', 'Inês', 'Irene', 'Isabel', 'Isabela', 'Íris', 'Jéssica', 'Joana', 'Julieta',
    'Júlia', 'Laura', 'Lara', 'Leonor', 'Letícia', 'Lídia', 'Liliana', 'Lina', 'Lúcia', 'Luana',
    'Luísa', 'Madalena', 'Mafalda', 'Manuela', 'Mara', 'Margarida', 'Mariana', 'Marta', 'Matilde', 'Mélanie',
    'Mónica', 'Natália', 'Nádia', 'Natacha', 'Noémia', 'Núria', 'Olga', 'Olívia', 'Patrícia', 'Paula',
    'Rafaela', 'Raquel', 'Rebeca', 'Rita', 'Rosário', 'Salomé', 'Sandra', 'Sara', 'Sílvia', 'Sofia',
    'Sónia', 'Susana', 'Tânia', 'Teresa', 'Vanessa', 'Vera', 'Verónica', 'Vitória', 'Yara', 'Zélia',
    'Aurora', 'Benedita', 'Brígida', 'Celeste', 'Conceição', 'Cremilde', 'Délia', 'Dulce', 'Ester', 'Fernanda',
    'Gisela', 'Glória', 'Ilda', 'Ivone', 'Jacinta', 'Lourdes', 'Lurdes', 'Marisa', 'Neuza', 'Odete',
    'Piedade', 'Rute', 'Sabrina', 'Soraia', 'Tatiana', 'Telma', 'Valentina', 'Violeta', 'Wanda', 'Zaida',

    // Used for both
    'Maria', 'João', 'Ruben', 'Dani', 'Nicole', 'Jessica',
];
