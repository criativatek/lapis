<?php

namespace App\Http\Controllers;

use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreaConditions;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use App\Support\Legal\LegalDocuments;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * As páginas legais públicas.
 *
 * SEM `auth` E SEM `organization`: quem precisa de ler os Termos antes de
 * criar conta tem de os conseguir abrir sem ter conta, e um pedido de
 * privacidade não pertence a nenhum tenant.
 *
 * O TEXTO VEM DE `LegalDocuments`, não do componente Vue. Foi decidido quando
 * o SSR do Inertia estava desligado (texto num `.vue` não chegava à resposta)
 * e mantém-se com o SSR ligado: o payload está no HTML mesmo quando o processo
 * de SSR está em baixo, e `LegalDocumentsTest` afirma o que lá está sem
 * precisar de um servidor Node a correr.
 */
class LegalController extends Controller
{
    public function terms(Request $request): Response
    {
        return Inertia::render('legal/Document', [
            // `?versao=proxima`: a versão anunciada dos Termos (a da Declaração de Responsabilidade do Utilizador),
            // enquanto o estiver. Fora do anúncio o parâmetro não faz nada.
            'document' => LegalDocuments::terms($request->query('versao') === 'proxima'),
            'controller' => LegalDocuments::controller(),
        ]);
    }

    public function privacy(Request $request): Response
    {
        return Inertia::render('legal/Document', [
            // `?versao=proxima`: a versão anunciada, enquanto o estiver (LegalDocuments::privacy). Fora do anúncio
            // o parâmetro não faz nada — a página mostra sempre a versão em vigor.
            'document' => LegalDocuments::privacy($request->query('versao') === 'proxima'),
            'controller' => LegalDocuments::controller(),
        ]);
    }

    /**
     * O Acordo de Tratamento de Dados.
     *
     * PÚBLICO E INDEXÁVEL COMO OS OUTROS DOIS, apesar de só se aplicar a quem
     * já tem conta: um professor que esteja a decidir se põe ali os alunos da
     * sua turma tem de o poder ler ANTES de criar conta. Um acordo de
     * subcontratação que só se lê depois de aceite é um acordo que ninguém
     * leu.
     */
    public function processing(Request $request): Response
    {
        return Inertia::render('legal/Document', [
            'document' => LegalDocuments::processing($request->query('versao') === 'proxima'),
            'controller' => LegalDocuments::controller(),
        ]);
    }

    /** As condições específicas do ensino superior: públicas, para se lerem antes de aderir. */
    public function higherEducation(): Response
    {
        $document = LegalDocuments::higherEducationConditions();
        abort_if($document === null, 404);

        return Inertia::render('legal/Document', [
            'document' => $document,
            'controller' => LegalDocuments::controller(),
        ]);
    }

    /**
     * As condições específicas da experimentação da Educação Especial e Inclusão: públicas, para se
     * lerem antes de pedir o acesso. Só existem com a área ligada (`request` ou `self_service`); com
     * `off` respondem 404. O botão de adesão diz «Pedir acesso experimental» em `request` e «Ativar o
     * acesso experimental» em `self_service`.
     */
    public function experimentalAccompaniment(Request $request): Response
    {
        $area = ExperimentalAreas::for(ExperimentalAreas::ACCOMPANIMENT);
        // Fechada a área, quem aceitou continua a ler o texto que aceitou (sem convite a pedir).
        $document = ExperimentalAreaConditions::document($area, $request->user());
        abort_if($document === null, 404);

        return Inertia::render('legal/Document', [
            'document' => $document,
            'controller' => LegalDocuments::controller(),
            'requestAccess' => $document['accepted_copy'] ? null : match ($area->activation()) {
                ExperimentalArea::REQUEST => ['area' => $area->key(), 'label' => __('Pedir acesso experimental'), 'activation' => ExperimentalArea::REQUEST],
                ExperimentalArea::SELF_SERVICE => ['area' => $area->key(), 'label' => __('Ativar o acesso experimental'), 'activation' => ExperimentalArea::SELF_SERVICE],
                default => null,
            },
        ]);
    }

    /**
     * A lista de subcontratantes.
     *
     * UMA PÁGINA PRÓPRIA, e não uma secção de outro documento: é o único sítio onde um fornecedor é identificado
     * pelo nome, para que a Política e o Acordo possam descrever o tratamento sem depender de quem o presta
     * (`LegalDocuments::subprocessors`). Pública e indexável pela mesma razão que o Acordo: quem está a decidir
     * se põe ali os dados dos seus alunos tem de a poder ler antes de criar conta.
     */
    public function subprocessors(Request $request): Response
    {
        return Inertia::render('legal/Document', [
            'document' => LegalDocuments::subprocessors($request->query('versao') === 'proxima'),
            'controller' => LegalDocuments::controller(),
        ]);
    }
}
