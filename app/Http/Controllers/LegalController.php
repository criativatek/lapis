<?php

namespace App\Http\Controllers;

use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreaConditions;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\LegalVersions;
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
        // `?versao=proxima`: a versão anunciada dos Termos (a da Declaração de Responsabilidade do Utilizador),
        // enquanto o estiver. Fora do anúncio o parâmetro não faz nada.
        return $this->versioned($request, 'terms', fn (bool $upcoming): array => LegalDocuments::terms($upcoming));
    }

    public function privacy(Request $request): Response
    {
        // `?versao=proxima`: a versão anunciada, enquanto o estiver (LegalDocuments::privacy). Fora do anúncio
        // o parâmetro não faz nada — a página mostra sempre a versão em vigor.
        return $this->versioned($request, 'privacy', fn (bool $upcoming): array => LegalDocuments::privacy($upcoming));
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
        return $this->versioned($request, 'processing', fn (bool $upcoming): array => LegalDocuments::processing($upcoming));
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
        return $this->versioned($request, 'subprocessors', fn (bool $upcoming): array => LegalDocuments::subprocessors($upcoming));
    }

    /**
     * Um documento com versões: a em vigor; com `?versao=AAAA-MM-DD`, a versão dessa data, anterior ou futura
     * (LegalVersions); com `?versao=proxima`, a anunciada, que é a mesma página que a da sua data (um só caminho: a
     * ligação do anúncio continua a ser `?versao=proxima`, porque faz parte do documento em vigor). Uma data que não é
     * de nenhuma versão mostra a em vigor. A lista das versões viaja à parte (`versions`), fora do documento, que fica
     * como sempre foi.
     *
     * @param  key-of<LegalVersions::PATHS>  $key
     * @param  \Closure(bool): array<string, mixed>  $current
     */
    private function versioned(Request $request, string $key, \Closure $current): Response
    {
        $requested = $request->query('versao');

        if ($requested === 'proxima') {
            $announced = $current(true);
            $document = ($announced['preview'] ?? false) === true && is_string($announced['effective_from'] ?? null)
                ? (LegalVersions::document($key, $announced['effective_from']) ?? $announced)
                : $announced;
        } else {
            $document = is_string($requested) ? LegalVersions::document($key, $requested) : null;
            $document ??= $current(false);
        }

        return Inertia::render('legal/Document', [
            'document' => $document,
            'controller' => LegalDocuments::controller(),
            'versions' => LegalVersions::links($key, is_string($document['effective_from'] ?? null) ? $document['effective_from'] : null),
        ]);
    }
}
