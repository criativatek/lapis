<?php

/**
 * Words that are written with a capital in the middle of a sentence without
 * being the name of a person: school subjects, months and weekdays, the parts of
 * a school, and the names of the screens and tools this product talks about.
 *
 * WHAT IT IS FOR. In a flow where nothing comes back (the help question, the
 * objective typed into the strategy suggester) `FreeTextGuard` takes out any
 * capitalised word in the middle of a sentence as a probable name — a surname
 * alone, a colleague, a street. This list is what keeps that from eating the
 * vocabulary of the question itself: «a Matemática de Março», «em Resultados».
 *
 * WHAT IT IS NOT. A promise that these words are never a name. A false positive
 * (an ordinary capitalised word taken out) costs a word in a question; a false
 * negative (a name that stays) is the failure this exists to prevent — so the
 * list stays short and an unknown word is taken out. Matching is whole-word and
 * accent-insensitive. Versioned with the code.
 *
 * @return list<string>
 */
return [
    // Subjects and areas
    'Português', 'Matemática', 'Inglês', 'Francês', 'Espanhol', 'Alemão', 'Latim', 'Grego', 'História', 'Geografia',
    'Física', 'Química', 'Físico-Química', 'Biologia', 'Geologia', 'Ciências', 'Naturais', 'Estudo', 'Meio', 'Educação',
    'Visual', 'Tecnológica', 'Musical', 'Cidadania', 'Desenvolvimento', 'Filosofia', 'Economia', 'Informática', 'Artes',
    'Teatro', 'Dança', 'Música', 'Oral', 'Escrita', 'Leitura', 'Oralidade', 'Língua', 'Gramática', 'Literatura',
    'Moral', 'Expressões', 'Saúde', 'Ambiente', 'Cultura', 'Comunicação', 'Estatística', 'Probabilidades', 'Geometria',
    'Álgebra', 'Números', 'Operações', 'Funções', 'Organização', 'Tratamento', 'Dados', 'Razão', 'Cálculo',
    // Calendar
    'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro',
    'Dezembro', 'Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado', 'Domingo', 'Período', 'Semestre', 'Trimestre',
    'Natal', 'Páscoa', 'Carnaval', 'Verão', 'Inverno', 'Primavera', 'Outono',
    // School
    'Escola', 'Agrupamento', 'Turma', 'Turmas', 'Ano', 'Ciclo', 'Básico', 'Secundário', 'Ensino', 'Conselho', 'Direção',
    'Diretor', 'Diretora', 'Departamento', 'Grupo', 'Coordenador', 'Coordenadora', 'Professor', 'Professora', 'Aluno', 'Alunos',
    'Encarregado', 'Encarregados', 'Pais', 'Mãe', 'Pai', 'Portugal', 'Português', 'Europeu', 'Nacional', 'Regional',
    'Provas', 'Prova', 'Teste', 'Ficha', 'Fichas', 'Exame', 'Exames', 'Projeto', 'Trabalho', 'Trabalhos',
    // The product and the tools it talks about
    'Lapispro', 'Inovar', 'Intuitivo', 'Excel', 'Word', 'PowerPoint', 'Google', 'Microsoft', 'Teams', 'Moodle',
    'Classroom', 'Drive', 'Pro', 'Base', 'Institucional', 'Centro', 'Ajuda', 'Painel', 'Resultados', 'Pauta',
    'Evolução', 'Estratégias', 'Estratégia', 'Medidas', 'Relatórios', 'Relatório', 'Definições', 'Calendário', 'Horário',
    'Sumários', 'Sumário', 'Aulas', 'Aula', 'Registos', 'Registo', 'Instrumentos', 'Instrumento', 'Avaliação', 'Domínios',
    'Domínio', 'Perfil', 'Escala', 'Comentários', 'Nova', 'Novo', 'Importar', 'Exportar', 'Plano', 'Conta',
    'Utilizadores', 'Administração', 'Apoio', 'Acompanhamento', 'Atividades', 'Atividade', 'Autoavaliação', 'Cadernos',
    'Caderno', 'Documentos', 'Documento', 'Lembretes', 'Sequências', 'Sequência', 'Planificação', 'Turmas', 'Alunos',
    'Recuperação', 'Consolidação', 'Melhoria', 'Observações', 'Observação', 'Participação', 'Progresso', 'Dificuldade',
    'Comportamento', 'Atraso', 'Material', 'Trabalho', 'Casa', 'Ocorrência', 'Disciplinar', 'Excelente', 'Satisfaz', 'Bom',
    'Suficiente', 'Insuficiente', 'Muito', 'Não', 'Sim',
];
