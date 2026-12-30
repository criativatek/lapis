<?php

namespace Tests\Feature\Legal;

use App\Models\User;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\PrivacyVersion;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * AS VERSÕES QUE DESCREVEM A PARTILHA DE MATERIAIS PEDAGÓGICOS ENTRE UTILIZADORES.
 *
 * Duas datas, vazias por defeito:
 * - `lapis.legal.material_sharing_effective_from`: a partilha entre contas existentes (Termos, Política e Acordo);
 * - `lapis.legal.material_sharing_invitations_effective_from`: os convites a quem não tem conta (Termos e Política),
 *   que só valem com a primeira também em vigor.
 *
 * Sem a primeira (ou com uma data futura ou inválida) os documentos são byte a byte os de antes. Com ela, os três
 * descrevem a partilha e passam a ter essa data, sem que nenhum parágrafo existente perca texto. Valem no próprio dia,
 * sem anúncio prévio, e cada uma tem aviso próprio na faixa.
 */
class MaterialSharingLegalVersionTest extends TestCase
{
    use RefreshDatabase;

    private const HEADING = 'Partilha de materiais pedagógicos';

    private const INVITATIONS = 'Convites de partilha a quem não tem conta';

    private const STUDENT_DATA = 'A aplicação não inclui na partilha os dados registados sobre os alunos';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00:00', (string) config('app.timezone')));
        // As outras datas fixas, para que só estas variem: as de IA como em produção, a colaboração por definir, e a do
        // acesso do aluno à autoavaliação (em vigor por omissão) desligada.
        config([
            'lapis.legal.self_assessment_access_effective_from' => null,
            'lapis.legal.ai_provider_effective_from' => '2026-12-07',
            'lapis.legal.ai_usage_records_effective_from' => '2026-12-13',
            'lapis.legal.ai_second_provider_effective_from' => null,
            'lapis.legal.personal_collaboration_effective_from' => null,
            'lapis.legal.colleague_search_effective_from' => null,
        ]);
    }

    private function dates(?string $sharing, ?string $invitations = null): void
    {
        config([
            'lapis.legal.material_sharing_effective_from' => $sharing,
            'lapis.legal.material_sharing_invitations_effective_from' => $invitations,
        ]);
    }

    /** @return list<mixed> */
    private function everything(): array
    {
        return [
            LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing(), LegalDocuments::subprocessors(),
            LegalDocuments::privacy(upcoming: true), LegalDocuments::processing(upcoming: true),
            PrivacyVersion::effectiveDate(), LegalDocuments::termsVersion(), LegalDocuments::documentVersions(),
        ];
    }

    private function encoded(mixed $document): string
    {
        return json_encode($document, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @param  'terms'|'privacy'|'processing'  $document */
    private function section(string $document, string $heading): string
    {
        $section = collect(LegalDocuments::{$document}()['sections'])->firstWhere('heading', $heading);

        $this->assertNotNull($section, "«{$document}» não tem a secção «{$heading}».");

        return implode(' ', $section['body']);
    }

    /**
     * @param  'terms'|'privacy'|'processing'  $document
     * @return list<string>
     */
    private function headings(string $document): array
    {
        $sections = match ($document) {
            'terms' => LegalDocuments::terms()['sections'],
            'privacy' => LegalDocuments::privacy()['sections'],
            'processing' => LegalDocuments::processing()['sections'],
        };

        return array_column($sections, 'heading');
    }

    #[Test]
    public function no_date_is_configured_by_default(): void
    {
        $this->assertNull(config('lapis.legal.material_sharing_effective_from'));
        $this->assertNull(config('lapis.legal.material_sharing_invitations_effective_from'));
    }

    /** @return array<string, array{string|null, string|null}> */
    public static function datesThatDoNotPublish(): array
    {
        return [
            'sem data' => [null, null],
            'data vazia' => ['', null],
            'data futura' => ['2026-12-30', null],
            'data inválida' => ['2026-13-45', null],
            'dia inexistente' => ['2026-02-30', null],
            'texto qualquer' => ['amanhã', null],
            // Os convites sozinhos não publicam nada: acrescentam texto a uma versão que ainda não existe.
            'só a data dos convites' => [null, '2026-12-29'],
            'convites com a partilha por vir' => ['2026-12-30', '2026-12-29'],
        ];
    }

    /** @param  list<string>  $newPrivacySections */
    #[Test]
    #[DataProvider('publishedStates')]
    public function the_texts_describe_what_the_code_does_on_closure_and_name_only_assessment_elements(?string $sharing, ?string $invitations, array $newPrivacySections): void
    {
        $this->dates($sharing, $invitations);

        $privacy = $this->section('privacy', self::HEADING);

        // O encerramento, como `CrossAccountShares::eraseFor` o faz: enviadas revogadas e apagadas,
        // recebidas e aceites apagadas; as que esperam resposta não se tocam; as cópias ficam.
        $this->assertStringContainsString(
            'Encerramento de uma conta: terminado o período de recuperação, as partilhas que essa conta enviou são revogadas e deixam de estar disponíveis para quem as recebeu, e as que recebeu e aceitou deixam de estar disponíveis nela. Em ambos os casos são apagados o conteúdo, a mensagem e o endereço de email a que a partilha foi dirigida, incluindo o código que guardávamos a partir desse endereço para evitar envios repetidos (não permite voltar a lê-lo). Durante o período de recuperação, as partilhas que essa conta enviou deixam de aparecer às pessoas a quem se destinam; se o encerramento for cancelado, voltam a aparecer, exceto as que entretanto tenham expirado ou sido retiradas. As partilhas dirigidas a essa conta que ainda aguardavam resposta, ou que recusou, não são alteradas no encerramento: seguem a validade e os prazos de eliminação indicados nesta secção, para não revelar a quem as enviou se o endereço correspondia a uma conta. As cópias que outros utilizadores já tiverem feito são independentes do original, continuam a pertencer a quem as fez (ou à organização em que as fez) e seguem as regras de conservação dessa organização.',
            $privacy,
        );
        $this->assertStringNotContainsString('nas partilhas que essa conta recebeu, o conteúdo é apagado', $privacy);

        // A partilha só aparece a quem aceita convites (`PersonalCollaborationSetting::acceptsInvitations`).
        $this->assertStringContainsString('se o endereço corresponder a uma conta do Lapispro com o email confirmado e essa pessoa aceitar convites (a preferência «Receber convites de colaboração e partilhas de materiais»), a partilha aparece nessa conta', $privacy);

        // Só se partilham elementos de avaliação (`cross_account_shares_type_check`).
        $terms = $this->section('terms', self::HEADING);
        $this->assertStringContainsString('um material pedagógico que preparou — um elemento de avaliação —, para que o possa reutilizar', $privacy);
        $this->assertStringContainsString('a estrutura de um material pedagógico que preparou — um elemento de avaliação. Partilhar depende do plano', $terms);
        $this->assertStringNotContainsString('grelha de correção', $privacy.$terms);
        $this->assertStringNotContainsString('instrumento de avaliação', $privacy.$terms);
    }

    #[Test]
    #[DataProvider('datesThatDoNotPublish')]
    public function without_a_reached_sharing_date_every_document_is_exactly_as_before(?string $sharing, ?string $invitations): void
    {
        $this->dates(null);
        $before = $this->encoded($this->everything());

        $this->dates($sharing, $invitations);

        $this->assertFalse(PrivacyVersion::describesMaterialSharing());
        $this->assertFalse(PrivacyVersion::describesMaterialSharingInvitations());
        $this->assertNull(PrivacyVersion::materialSharingAt());
        $this->assertNull(PrivacyVersion::materialSharingInvitationsAt());
        $this->assertSame(hash('sha256', $before), hash('sha256', $this->encoded($this->everything())));
        $this->assertStringNotContainsStringIgnoringCase('materiais pedagógicos', $this->encoded($this->everything()));
        $this->assertFalse(PrivacyVersion::pendingMaterialSharingNotice(null));
        $this->assertFalse(PrivacyVersion::pendingMaterialSharingInvitationsNotice(null));
        $this->assertNotContains(PrivacyVersion::latestChange(), ['material_sharing', 'material_sharing_invitations']);
    }

    #[Test]
    public function with_only_the_sharing_date_the_documents_describe_sharing_between_existing_accounts(): void
    {
        $this->dates('2026-12-29');

        $privacy = $this->section('privacy', self::HEADING);
        foreach ([
            'tem de ter conta no Lapispro com o email confirmado',
            'só produz efeitos se quem a recebe a aceitar',
            'a estrutura do material, tal como estava no momento do envio',
            self::STUDENT_DATA.' (nomes, turmas, classificações, resultados, comentários, adaptações)',
            'O texto que escreve — título, questões, notas e mensagem — segue tal como está: confirme que não refere ninguém.',
            'a aplicação não indica a escola de quem partilha',
            'Quem partilha vê que a partilha foi aceite e por que conta.',
            'tratado apenas para fazer chegar a partilha a essa pessoa',
            'É guardado cifrado enquanto a partilha aguarda resposta e apagado quando deixa de ser necessário',
            'A aplicação não diz a quem partilha se o endereço corresponde a uma conta, nem se a partilha foi recusada',
            'não inclui o conteúdo do material nem a mensagem',
            'Quem recebe pode pré-visualizar a partilha, aceitá-la ou recusá-la, e bloquear quem a enviou',
            'Se o endereço não corresponder a uma conta, nada é enviado para esse endereço. Se não for criada e confirmada uma conta com esse endereço dentro da validade, a partilha expira.',
            'artigo 6.º, n.º 1, alínea f) do Regulamento',
            'o seu conteúdo é apagado no momento da revogação',
            'O conteúdo de uma partilha recusada é apagado no fim da sua validade, com o endereço',
            'pertencem a quem as fez (ou à organização em que as fez)',
            'as partilhas ainda pendentes de materiais dessa instituição terminam',
            'expira ao fim de 14 dias',
            '30 dias depois do fim da sua validade',
            'revogada depois de aceite, já sem o conteúdo, conserva-se enquanto existirem as contas envolvidas.',
            'acesso, retificação, apagamento, limitação do tratamento e oposição',
            'Comissão Nacional de Proteção de Dados (CNPD)',
            'pode denunciá-la a partir da sua conta',
            'nunca o seu conteúdo',
        ] as $expected) {
            $this->assertStringContainsString($expected, $privacy);
        }

        // Nada dos convites a quem não tem conta, e nenhuma das formulações absolutas da primeira redação.
        $all = $this->encoded([LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing()]);
        $this->assertNotContains(self::INVITATIONS, $this->headings('privacy'));
        foreach (['convite de partilha', 'convites de partilha', 'email de convite', 'com ou sem conta no Lapispro', 'Nunca são partilhados dados de alunos', 'nunca dados de alunos', 'não vê a escola'] as $absent) {
            $this->assertStringNotContainsStringIgnoringCase($absent, $all, $absent);
        }

        $this->assertStringContainsString('guardar e entregar à conta indicada a estrutura de um material, sem os dados registados sobre os alunos', $this->section('privacy', 'Para que usamos os dados'));
        $this->assertStringContainsString('«Contactos e suporte». O endereço de email de quem recebe uma partilha de materiais pedagógicos tem fundamento próprio, indicado na secção «Partilha de materiais pedagógicos».', $this->section('privacy', 'Com que fundamento tratamos os dados da sua conta'));
        $this->assertStringContainsString('Partilhas de materiais pedagógicos: os prazos', $this->section('privacy', 'Durante quanto tempo'));

        $terms = $this->section('terms', self::HEADING);
        foreach ([
            'com outro professor com conta no Lapispro, de qualquer escola',
            'Quem partilha responde pelo conteúdo que partilha',
            'confirme que não contém dados pessoais de alunos nem de terceiros',
            'As cópias pertencem a quem as fez (ou à organização em que as fez)',
            'Partilhar não dá a quem recebe acesso à conta, à organização, às turmas, aos alunos',
            'pode revogar a partilha a qualquer momento',
            'enviar partilhas não solicitadas',
        ] as $expected) {
            $this->assertStringContainsString($expected, $terms);
        }

        $this->assertStringContainsString(
            'Partilhar com outro utilizador a estrutura de um material é uma instrução do professor para partilhar essa estrutura, sem dados pessoais; a aplicação não inclui os dados registados sobre os alunos.',
            $this->section('processing', 'As suas instruções'),
        );

        $this->assertSame('2026-12-29', LegalDocuments::terms()['effective_from']);
        $this->assertSame('2026-12-29', LegalDocuments::termsVersion(), 'Uma conta nova regista a versão nova.');
        $this->assertSame('2026-12-29', LegalDocuments::privacy()['effective_from']);
        $this->assertSame('2026-12-29', LegalDocuments::processing()['effective_from']);
        $this->assertSame('material_sharing', PrivacyVersion::latestChange());

        // Sem anúncio prévio: no dia anterior nada muda, e nenhuma página dá a ler «a versão que vem».
        $this->dates('2026-12-30');
        $this->assertNull(LegalDocuments::privacy()['upcoming']);
        $this->assertStringNotContainsString(self::HEADING, $this->encoded(LegalDocuments::privacy(upcoming: true)));
    }

    #[Test]
    public function with_both_dates_the_invitations_to_people_without_an_account_are_described(): void
    {
        $this->dates('2026-12-20', '2026-12-29');

        $invitations = $this->section('privacy', self::INVITATIONS);
        foreach ([
            'um único email de convite por partilha, com a única finalidade de lhe entregar a partilha',
            'um único convite por partilha, sem conteúdo comercial',
            'O endereço é apagado quando o convite é aceite ou revogado e, nos restantes casos, no fim da validade',
            'O convite não inclui a mensagem de quem partilha, o título do material nem qualquer conteúdo comercial',
            'é a responsável por este tratamento',
            'que o seu endereço foi indicado por quem partilha; e como recusar o convite',
            'Num parágrafo próprio, diz que a pessoa se pode opor a este tratamento e pedir para não voltar a receber convites de partilha de materiais, e indica o contacto',
            'Tem uma ligação para esta Política',
            'Não criamos conta a ninguém',
            'artigo 6.º, n.º 1, alínea f) do Regulamento',
            'pedir para não voltar a receber convites de partilha de materiais',
            'enquanto não nos pedir que a retiremos; não está definido um prazo automático de eliminação',
            'expira ao fim de 14 dias',
            '30 dias depois do fim da sua validade',
            'acesso, retificação, apagamento, limitação do tratamento e oposição',
            'Comissão Nacional de Proteção de Dados (CNPD)',
            'Se considerar um convite abusivo, pode comunicá-lo pelo mesmo contacto',
        ] as $expected) {
            $this->assertStringContainsString($expected, $invitations);
        }
        $this->assertStringNotContainsString('convites do Lapispro', $invitations, 'A oposição é só aos convites de partilha.');

        $sharing = $this->section('privacy', self::HEADING);
        $this->assertStringContainsString('não precisa de ter conta no Lapispro', $sharing);
        $this->assertStringNotContainsString('nada é enviado para esse endereço', $sharing);

        $headings = $this->headings('privacy');
        $this->assertSame(array_search(self::HEADING, $headings, true) + 1, array_search(self::INVITATIONS, $headings, true));
        $this->assertStringContainsString('Convites de partilha a quem não tem conta: enviar um único convite por partilha', $this->section('privacy', 'Para que usamos os dados'));
        $this->assertStringContainsString('e, quando não tem conta, na secção «Convites de partilha a quem não tem conta».', $this->section('privacy', 'Com que fundamento tratamos os dados da sua conta'));
        $this->assertStringContainsString('pedidos para não voltar a receber esses convites', $this->section('privacy', 'Durante quanto tempo'));

        $terms = $this->section('terms', self::HEADING);
        $this->assertStringContainsString('de qualquer escola e com ou sem conta no Lapispro', $terms);
        $this->assertStringContainsString('enviar partilhas ou convites não solicitados', $terms);

        // Os Termos e a Política ganham a data dos convites; o Acordo não fala deles e fica com a da partilha.
        $this->assertSame('2026-12-29', LegalDocuments::terms()['effective_from']);
        $this->assertSame('2026-12-29', LegalDocuments::privacy()['effective_from']);
        $this->assertSame('2026-12-20', LegalDocuments::processing()['effective_from']);
        $this->assertSame('material_sharing_invitations', PrivacyVersion::latestChange());
        $this->assertTrue(PrivacyVersion::pendingMaterialSharingInvitationsNotice(null));
    }

    /** Uma data dos convites anterior à da partilha não antecipa nada: vale a mais tardia das duas. */
    #[Test]
    public function an_invitations_date_before_the_sharing_date_takes_effect_with_the_sharing(): void
    {
        $this->dates('2026-12-29', '2026-12-20');

        $this->assertTrue(PrivacyVersion::describesMaterialSharingInvitations());
        $this->assertSame('2026-12-29', PrivacyVersion::materialSharingInvitationsAt()?->toDateString());
        $this->assertSame('2026-12-29', LegalDocuments::terms()['effective_from']);
        $this->assertSame('2026-12-29', LegalDocuments::privacy()['effective_from']);
        $this->assertContains(self::INVITATIONS, $this->headings('privacy'));

        // Quem fechou a faixa entre as duas datas tem os convites por ler; quem a fechou já no dia da partilha, não.
        $timezone = (string) config('app.timezone');
        $this->assertTrue(PrivacyVersion::pendingMaterialSharingInvitationsNotice(CarbonImmutable::parse('2026-12-22 12:00:00', $timezone)));
        $this->assertFalse(PrivacyVersion::pendingMaterialSharingInvitationsNotice(CarbonImmutable::parse('2026-12-29 09:00:00', $timezone)));

        // Com a partilha ainda por vir, nada: nem a partilha, nem os convites.
        $this->dates('2026-12-30', '2026-12-20');
        $this->assertNull(PrivacyVersion::materialSharingInvitationsAt());
    }

    /**
     * Nos estados publicados, o que já existia não perde texto: cada parágrafo de antes fica igual, ou fica igual com
     * uma frase sobre a partilha acrescentada no fim (só a frase sobre os fundamentos); cada parágrafo novo é sobre a
     * partilha. As secções novas são só as previstas. A lista de subcontratantes só muda na data, que é a da Política.
     *
     * @return array<string, array{string|null, string|null, list<string>}>
     */
    public static function publishedStates(): array
    {
        return [
            'só a partilha' => ['2026-12-29', null, [self::HEADING]],
            'partilha e convites' => ['2026-12-29', '2026-12-29', [self::HEADING, self::INVITATIONS]],
        ];
    }

    /** @param  list<string>  $newPrivacySections */
    #[Test]
    #[DataProvider('publishedStates')]
    public function nothing_that_existed_loses_text(?string $sharing, ?string $invitations, array $newPrivacySections): void
    {
        $this->dates(null);
        $before = ['terms' => LegalDocuments::terms(), 'privacy' => LegalDocuments::privacy(), 'processing' => LegalDocuments::processing()];
        $subprocessors = LegalDocuments::subprocessors();

        $this->dates($sharing, $invitations);
        $after = ['terms' => LegalDocuments::terms(), 'privacy' => LegalDocuments::privacy(), 'processing' => LegalDocuments::processing()];

        $this->assertSame(array_replace($subprocessors, ['effective_from' => '2026-12-29']), LegalDocuments::subprocessors());
        $this->assertSame(LegalDocuments::privacy()['effective_from'], LegalDocuments::subprocessors()['effective_from']);

        $expectedNew = ['terms' => [self::HEADING], 'privacy' => $newPrivacySections, 'processing' => []];

        foreach ($before as $name => $document) {
            foreach (['title', 'intro', 'related'] as $key) {
                $this->assertSame($document[$key], $after[$name][$key], "{$name}.{$key}");
            }

            $afterSections = collect($after[$name]['sections'])->keyBy('heading');
            $added = $afterSections->keys()->diff(collect($document['sections'])->pluck('heading'))->values()->all();
            $this->assertSame($expectedNew[$name], $added, "{$name}: secções novas");

            foreach ($document['sections'] as $section) {
                $now = $afterSections[$section['heading']]['body'];
                $position = 0;

                foreach ($section['body'] as $paragraph) {
                    // Avança pelos parágrafos novos até encontrar o antigo (igual, ou igual com um acrescento).
                    while ($position < count($now) && ! str_starts_with($now[$position], $paragraph)) {
                        $this->assertMatchesRegularExpression('/[Pp]artilha/u', $now[$position], "{$name}: «{$section['heading']}»");
                        $position++;
                    }
                    $this->assertLessThan(count($now), $position, "{$name}: «{$section['heading']}» perdeu «".mb_substr($paragraph, 0, 60).'»');

                    $appended = mb_substr($now[$position], mb_strlen($paragraph));
                    if ($appended !== '') {
                        $this->assertMatchesRegularExpression('/partilha de materiais pedagógicos/u', $appended, "{$name}: «{$section['heading']}»");
                    }
                    $position++;
                }

                for (; $position < count($now); $position++) {
                    $this->assertMatchesRegularExpression('/[Pp]artilha/u', $now[$position], "{$name}: «{$section['heading']}»");
                }
            }
        }
    }

    #[Test]
    public function the_prazos_in_the_text_are_the_ones_the_invitation_sweep_applies(): void
    {
        $this->dates('2026-12-29', '2026-12-29');
        config(['lapis.personal_collaboration.invitation_days' => 10, 'lapis.personal_collaboration.purge_after_days' => 45]);

        foreach ([self::HEADING, self::INVITATIONS] as $heading) {
            $text = $this->section('privacy', $heading);
            $this->assertStringContainsString('expira ao fim de 10 dias', $text);
            $this->assertStringContainsString('45 dias depois do fim da sua validade', $text);
        }
    }

    #[Test]
    public function the_new_text_names_no_provider_and_makes_no_absolute_promise(): void
    {
        $this->dates(null);
        $before = $this->encoded([LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing()]);
        $this->dates('2026-12-29', '2026-12-29');
        $all = $this->encoded([LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing()]);

        foreach (['por confirmar', 'validação jurídica', 'experimental', 'Anthropic', 'Google', 'LAPIS_', 'TODO', 'Nunca são partilhados', 'não transferimos dados pessoais'] as $forbidden) {
            $this->assertSame(substr_count($before, $forbidden), substr_count($all, $forbidden), $forbidden);
        }
    }

    /**
     * Com a colaboração entre contas também em vigor, o Acordo não pode dizer que, «fora disso», não há transmissão
     * entre contas e logo a seguir descrever outra.
     */
    #[Test]
    public function with_the_personal_collaboration_the_agreement_does_not_contradict_itself(): void
    {
        config(['lapis.legal.personal_collaboration_effective_from' => '2026-12-20']);
        $this->dates(null);
        $this->assertStringContainsString('e só a ela. Fora disso, não cruzamos os dados de uma conta com os de outra.', $this->section('processing', 'As suas instruções'));

        $this->dates('2026-12-29');
        $instructions = $this->section('processing', 'As suas instruções');
        $this->assertStringNotContainsString('Fora disso', $instructions);
        $this->assertStringContainsString('a aplicação não inclui os dados registados sobre os alunos. Fora destes dois casos, não cruzamos os dados de uma conta com os de outra.', $instructions);
    }

    #[Test]
    public function it_is_independent_of_the_personal_collaboration_date(): void
    {
        $this->dates('2026-12-28');
        config(['lapis.legal.personal_collaboration_effective_from' => '2026-12-29']);

        $this->assertTrue(PrivacyVersion::describesMaterialSharing());
        $this->assertSame('personal_collaboration', PrivacyVersion::latestChange());
        $this->assertStringContainsString(self::STUDENT_DATA, $this->section('privacy', self::HEADING));
        $this->assertSame('2026-12-29', LegalDocuments::privacy()['effective_from']);

        $headings = $this->headings('privacy');
        $this->assertGreaterThan(array_search('Colaboração entre contas', $headings, true), array_search(self::HEADING, $headings, true));
        $this->assertTrue(PrivacyVersion::pendingMaterialSharingNotice(null));
        $this->assertTrue(PrivacyVersion::pendingPersonalCollaborationNotice(null));
    }

    /**
     * Definir uma data muda as versões dos documentos (`LegalDocuments::documentVersions`), e é com elas que
     * `Conditions::currentAcceptance` procura a aceitação das condições do Ensino Superior: quem as aceitou tem de as
     * aceitar de novo (o teste ponta a ponta está em HigherEducationConditionsTest). Por isso a data deve, sempre que
     * possível, coincidir com outra mudança já anunciada dos documentos (docs/legal.md).
     */
    #[Test]
    public function each_date_changes_the_document_versions(): void
    {
        $this->dates(null);
        $none = LegalDocuments::documentVersions();

        $this->dates('2026-12-29');
        $sharing = LegalDocuments::documentVersions();
        $this->assertSame(['terms_version' => '2026-12-29', 'processing_version' => '2026-12-29', 'privacy_version' => '2026-12-29'], $sharing);
        $this->assertNotSame($none, $sharing);

        $this->dates('2026-12-20', '2026-12-29');
        $this->assertSame(['terms_version' => '2026-12-29', 'processing_version' => '2026-12-20', 'privacy_version' => '2026-12-29'], LegalDocuments::documentVersions());
    }

    #[Test]
    public function the_notices_appear_from_their_dates_and_are_dismissed_like_the_others(): void
    {
        $this->dates('2026-12-29');
        $never = User::factory()->create(['privacy_notice_dismissed_at' => null]);
        $before = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-28 18:00:00']);
        $after = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-29 09:00:00']);

        foreach ([$never, $before] as $user) {
            $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
                ->where('auth.should_see_privacy_notice', true)
                ->where('auth.privacy_notice_topic', 'material_sharing')
                ->where('auth.privacy_notice_material_sharing', true)
                ->missing('auth.privacy_notice_material_sharing_invitations'));
        }

        $this->actingAs($after)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', false)
            ->missing('auth.privacy_notice_material_sharing'));

        $this->actingAs($before)->post('/avisos/privacidade')->assertRedirect();
        $this->actingAs($before->fresh())->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', false)
            ->missing('auth.privacy_notice_material_sharing'));

        // Os convites, mais tarde: aviso próprio, também para quem já fechou o da partilha.
        $this->dates('2026-12-20', '2026-12-29');
        $closedSharing = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-25 12:00:00']);
        $this->actingAs($closedSharing)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', true)
            ->where('auth.privacy_notice_topic', 'material_sharing_invitations')
            ->where('auth.privacy_notice_material_sharing_invitations', true)
            ->missing('auth.privacy_notice_material_sharing'));
    }

    #[Test]
    public function without_the_dates_the_shared_props_have_no_new_key(): void
    {
        $this->dates(null, '2026-12-29');
        $user = User::factory()->create(['privacy_notice_dismissed_at' => null]);

        $this->assertNotContains(PrivacyVersion::latestChange(), ['material_sharing', 'material_sharing_invitations']);
        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->missing('auth.privacy_notice_material_sharing')
            ->missing('auth.privacy_notice_material_sharing_invitations')
            ->where('auth.privacy_notice_topic', PrivacyVersion::latestChange()));
    }
}
