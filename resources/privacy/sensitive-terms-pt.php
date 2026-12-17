<?php

/**
 * Words and word stems that mark a free text as health or other special-category
 * information, in the sense of Article 9 GDPR, plus the sensitive family and
 * social contexts a school record can touch.
 *
 * WHAT IT IS FOR. `App\Support\Privacy\FreeTextGuard` reads it over text a
 * teacher wrote by hand. If any entry is found the request is NOT sent: nothing
 * reaches the gateway and nothing is metered. It FAILS CLOSED, which means it
 * is allowed to refuse a harmless sentence and is never allowed to let a
 * diagnosis through because the sentence looked innocent.
 *
 * HOW ENTRIES MATCH. Case-insensitive and accent-insensitive, so entries are
 * written without accents. An entry is one or more words separated by a space.
 * A word ending in `*` is a STEM: it matches any word that starts with it
 * («diagnostic*» finds «diagnosticado»). A word without it matches the whole
 * word only, so «asma» does not match «asmático» by accident and «luto» does
 * not match «absoluto». In a phrase every word is a whole word except that the
 * last may be a stem.
 *
 * WHAT IT IS NOT. It is not exhaustive and cannot be: a sentence can describe a
 * condition without using any of these words. It is applied ONLY to free text
 * written by the teacher, never to the application's own structured context —
 * «Apoio psicopedagógico» is a catalogue designation and is meant to travel.
 *
 * WHAT IT DELIBERATELY DOES NOT CONTAIN. Words a disciplinary note or a report
 * uses every day and that are not special-category data by themselves:
 * «agressão», «violência», «bullying», «gravidade», «perturbação» on its own,
 * «pobre» («pobre vocabulário»), «álcool» (a chemistry class). The test suite
 * pins a few of these so nobody adds them back by accident.
 *
 * Versioned with the code; change it in review.
 *
 * @return list<string>
 */
return [
    // Health, diagnosis, medication
    'doenc*', 'doent*', 'diagnostic*', 'diagnose*', 'sindrome*', 'patologi*', 'transtorno*', 'disturbio*',
    'sintoma*', 'internamento*', 'internad*', 'hospital*', 'cirurgi*', 'quimioterapi*', 'cancro*', 'tumor*',
    'leucemi*', 'medica*', 'medicament*', 'medicin*', 'farmaco*', 'comprimido*', 'ritalina', 'concerta',
    'metilfenidato', 'antidepressiv*', 'ansiolitic*', 'insulina', 'problema de saude', 'problemas de saude', 'questoes de saude',
    'estado de saude', 'saude mental', 'saude fisica', 'atestado medico', 'baixa medica', 'laudo*',
    'deficienc*', 'incapacidade*', 'incapacitad*', 'invalidez', 'deficit*', 'defice*',
    'surdez', 'surdo', 'surda', 'surdos', 'surdas', 'cegueira', 'cego', 'cega', 'cegos', 'cegas', 'invisual*',
    'gaguez', 'gagueira', 'paralisia*', 'epilep*', 'convuls*', 'diabet*', 'asma', 'asmatic*', 'alergi*',
    'celiac*', 'intolerancia alimentar', 'intolerancia a lactose', 'hiperativ*', 'hiperactiv*', 'phda', 'tdah',
    'tept', 'autis*', 'asperger', 'trissomia', 'sindrome de down', 'dislexi*', 'disgrafi*', 'discalculi*',
    'disortografi*', 'dispraxi*', 'disfasi*', 'disfemi*', 'depress*', 'deprimid*', 'ansiedade', 'ansios*',
    'panico', 'fobia*', 'bipolar*', 'esquizofreni*', 'psicose*', 'psicotic*', 'anorexi*', 'bulimi*',
    'perturbacao alimentar', 'perturbacao mental', 'perturbacao emocional', 'perturbacao da linguagem',
    'perturbacao do desenvolvimento', 'perturbacao do espetro', 'perturbacao de hiperatividade',
    'perturbacao de ansiedade', 'automutilac*', 'autolesao', 'autolesiv*', 'suicid*', 'trauma', 'traumas',
    'traumatizad*', 'burnout', 'obesidade', 'obeso*', 'obesa*', 'incontinenc*', 'enurese', 'encoprese',
    'toxicodependen*', 'alcoolism*', 'alcoolizad*', 'droga', 'drogas', 'estupefacient*', 'gravidez',
    'gravida', 'gravidas', 'gestante*', 'gestacao', 'aborto*', 'menstrua*', 'vih', 'sida', 'hepatite*',
    'tuberculose', 'covid*', 'pediatra*', 'pedopsiquiatr*', 'neurologi*', 'neuropediatr*', 'otorrino*',

    // Clinical and psychological follow-up
    'psicolog*', 'psiquiatr*', 'psicoterapi*', 'terapi*', 'terapeut*', 'fisioterapi*', 'fonoaudiolog*',
    'neuropsicolog*', 'acompanhamento medico', 'acompanhamento psicologico', 'acompanhamento clinico',
    'avaliacao psicologica', 'avaliacao clinica', 'relatorio medico', 'relatorio clinico',
    'relatorio psicologico', 'consulta medica', 'consultas medicas',

    // Specific educational needs
    'nee', 'educacao especial', 'ensino especial', 'necessidades educativas*', 'necessidades especificas*',
    'necessidades especiais',
    'superdotad*', 'sobredotad*', 'altas capacidades',

    // Social protection, family and legal context
    'cpcj', 'comissao de protecao*', 'protecao de menores', 'protecao de criancas', 'tribunal', 'tribunais',
    'juiz', 'juiza', 'tutela', 'guarda partilhada', 'responsabilidades parentais', 'acolhimento',
    'familia de acolhimento', 'institucionaliz*', 'lar de infancia', 'adocao', 'orfao*', 'orfa', 'orfaos',
    'maus tratos', 'negligenci*', 'violencia domestica', 'processo crime', 'detencao', 'falec*', 'obito',
    'morreu', 'morte', 'mortes', 'luto', 'enlutad*', 'viuvez', 'viuva', 'viuvo', 'divorc*', 'separacao dos pais', 'separacao dos progenitores',
    'pais separados', 'pais divorciados', 'desemprego', 'desempregad*', 'rendimento social', 'rsi',
    'escalao a', 'escalao b', 'acao social escolar', 'carenciad*', 'pobreza', 'sem abrigo', 'despejo',
    'despejad*', 'refugiad*', 'asilo', 'imigrante*', 'imigracao', 'situacao irregular', 'situacao economica',
    'situacao familiar', 'problemas familiares', 'problemas em casa', 'contexto familiar', 'contexto social',
    'meio familiar', 'ambiente familiar', 'dinamica familiar', 'vulnerabilidade*', 'risco social',

    // Religion, ethnicity, sexual orientation, gender identity
    'religi*', 'igreja*', 'catolic*', 'protestante*', 'evangelic*', 'testemunha de jeova', 'muculman*',
    'islam*', 'mesquita*', 'judeu*', 'judaic*', 'sinagoga*', 'budis*', 'hindu*', 'ateu*', 'ateismo',
    'catequese', 'etnia*', 'etnic*', 'racial', 'racismo', 'racista*', 'cigan*', 'orientacao sexual',
    'homossexual*', 'bissexual*', 'heterossexual*', 'gay', 'lesbica*', 'transgenero*', 'transexual*',
    'identidade de genero', 'lgbt*',

    // Supports and measures that reveal a need (Decreto-Lei n.º 54/2018 and n.º 208/2026). The designations of
    // every catalogue item that `MeasureDisclosure` withholds are added from the catalogue itself; these are the
    // words around them that a teacher writes without quoting the designation.
    'psicopedagog*', 'adaptacao curricular*', 'adaptacoes curricular*', 'medida seletiva', 'medidas seletivas',
    'medida adicional', 'medidas adicionais', 'medidas de suporte', 'suporte a aprendizagem e a inclusao',
    'percurso curricular diferenciado', 'percursos curriculares diferenciados', 'plano individual de transicao',
    'programa educativo individual', 'pei', 'rtp', 'relatorio tecnico pedagogico', 'equipa multidisciplinar',
    'emaei', 'tempo suplementar', 'sala a parte', 'produtos de apoio', 'lingua gestual', 'lgp', 'braille',
    'ensino estruturado', 'professor de educacao especial', 'docente de educacao especial',

    // Health, described without a diagnosis word
    'atraso cognitivo', 'atraso mental', 'atraso do desenvolvimento', 'atraso de desenvolvimento', 'retardo*',
    'desenvolvimento atipico', 'dificuldades cognitivas', 'limitacoes cognitivas', 'problemas cognitivos',
    'problema cognitivo', 'problemas emocionais', 'problema emocional', 'problemas psicologicos', 'problema psicologico',
    'visao reduzida', 'baixa visao', 'audicao reduzida', 'perda auditiva', 'hipoacusi*', 'aparelho auditivo',
    'implante coclear', 'cadeira de rodas', 'muleta*', 'mobilidade reduzida', 'daltonismo', 'daltonic*', 'tourette', 'cardiopati*', 'cardiac*', 'hemofili*', 'anemi*', 'lupus', 'esclerose*', 'distrofia*',
    'espinha bifida', 'microcefali*', 'hidrocefali*', 'cromossom*', 'fibrose quistica', 'sofre de', 'sofre com',
    'a ser seguido', 'a ser seguida', 'sinalizad*', 'sinalizacao',

    // Family and protection, described without the listed words
    'passa fome', 'fome', 'nao tem casa', 'vive com a avo', 'vive com o avo', 'vive com os avos', 'vive com a tia',
    'vive com o tio', 'vive numa instituicao', 'abuso sexual', 'assedio sexual',
    'preso', 'prisao', 'bebedo*', 'bebado*', 'embriagad*',
    'banco alimentar', 'apoio social', 'subsidio*', 'pais ausentes', 'pai ausente', 'mae ausente',

    // Political and union opinion
    'partido politico', 'militante*', 'sindicat*',
];
