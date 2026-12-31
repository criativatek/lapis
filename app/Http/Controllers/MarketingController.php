<?php

namespace App\Http\Controllers;

use App\Models\PlatformSetting;
use App\Services\Documents\SchoolPresentation\SchoolPresentationPdf;
use App\Support\Commercial\CommercialOffer;
use App\Support\ExperimentalAreas\PublicExperimentalAreas;
use App\Support\Landing\PlanCards;
use App\Support\Legal\LegalDocuments;
use App\Support\Seo\PublicPages;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The marketing site beyond the landing page. Public, no tenant.
 *
 * ONE PAGE PER SEARCH INTENT. The landing used to be the only indexable page
 * and tried to rank for «avaliação de alunos», «gestão de turmas», «sumários»
 * and «relatórios» at once — which is how a page ranks for none of them. Each
 * feature page has its own H1, title and description (PublicPages) and its
 * own copy (resources/js/components/marketing/features.ts).
 */
class MarketingController extends Controller
{
    public function __construct(protected CommercialOffer $offer) {}

    public function feature(string $slug): Response
    {
        abort_unless(in_array($slug, PublicPages::FEATURE_SLUGS, true), 404);

        return Inertia::render('marketing/Feature', [
            'slug' => $slug,
            'seoTitle' => $this->seoTitle('marketing/Feature', '/funcionalidades/'.$slug),
            'offer' => fn (): array => $this->offer->publicPayload(),
            'contactEmail' => fn (): ?string => PlatformSetting::current()->publicContactEmail(),
            // Só na página da área e só com ela aberta: a forma de acesso em vez de «fale connosco».
            ...($slug === 'educacao-especial-e-inclusao' ? PublicExperimentalAreas::props() : []),
        ]);
    }

    public function features(): Response
    {
        return Inertia::render('marketing/Features', [
            'seoTitle' => $this->seoTitle('marketing/Features', '/funcionalidades'),
            'offer' => fn (): array => $this->offer->publicPayload(),
            'contactEmail' => fn (): ?string => PlatformSetting::current()->publicContactEmail(),
            // Só com a Educação Especial e Inclusão aberta; desligada, nenhuma chave a mais.
            ...PublicExperimentalAreas::props(),
        ]);
    }

    public function resources(): Response
    {
        return Inertia::render('marketing/Resources', [
            'seoTitle' => $this->seoTitle('marketing/Resources', '/recursos'),
            'contactEmail' => fn (): ?string => PlatformSetting::current()->publicContactEmail(),
        ]);
    }

    /**
     * «Apresentar o LÁPISPRO à minha escola» — público, sem registo, igual para todos. A página só
     * mostra; a mensagem é montada e copiada no navegador e o PDF é um ficheiro estático. Nada
     * aqui lê a sessão, regista a visita ou guarda o que quer que seja.
     */
    public function presentToSchool(): Response
    {
        return Inertia::render('marketing/PresentToSchool', [
            'seoTitle' => $this->seoTitle('marketing/PresentToSchool', '/recursos/apresentar-a-minha-escola'),
            'contactEmail' => fn (): ?string => PlatformSetting::current()->publicContactEmail(),
            ...SchoolPresentationPdf::pageProps(),
        ]);
    }

    public function guide(string $slug): Response
    {
        abort_unless(in_array($slug, PublicPages::GUIDE_SLUGS, true), 404);

        return Inertia::render('marketing/Guide', [
            'slug' => $slug,
            'seoTitle' => $this->seoTitle('marketing/Guide', '/recursos/'.$slug),
            'contactEmail' => fn (): ?string => PlatformSetting::current()->publicContactEmail(),
        ]);
    }

    public function plans(): Response
    {
        return Inertia::render('marketing/Plans', [
            'seoTitle' => $this->seoTitle('marketing/Plans', '/planos'),
            'plans' => fn (): array => PlanCards::all(),
            // A oferta inteira, decidida no servidor. «Aberta» é um booleano,
            // nunca uma contagem de lugares.
            'offer' => fn (): array => $this->offer->publicPayload(),
            'contactEmail' => fn (): ?string => PlatformSetting::current()->publicContactEmail(),
            // A linha da Educação Especial e Inclusão na comparação; desligada, nenhuma chave a mais.
            ...PublicExperimentalAreas::props(),
            // Só com o Ensino Superior aberto ao público: a pergunta diz onde se ativa e a data configurada.
            ...PublicExperimentalAreas::higherEducationProps(),
        ]);
    }

    public function security(): Response
    {
        return Inertia::render('marketing/Security', [
            'seoTitle' => $this->seoTitle('marketing/Security', '/seguranca'),
            'offer' => fn (): array => $this->offer->publicPayload(),
            'contactEmail' => fn (): ?string => PlatformSetting::current()->publicContactEmail(),
        ]);
    }

    public function about(): Response
    {
        // The same identity the legal pages show — a school reading /sobre and
        // /privacidade must find the same entity on both.
        $controller = LegalDocuments::controller();

        return Inertia::render('marketing/About', [
            'seoTitle' => $this->seoTitle('marketing/About', '/sobre'),
            'entity' => [
                'name' => $controller['name'],
                'vat' => $controller['vat'],
                'address' => $controller['address'],
                'privacyEmail' => $controller['privacy_email'],
                'supportEmail' => config('lapis.legal.support_email'),
            ],
            'contactEmail' => fn (): ?string => PlatformSetting::current()->publicContactEmail(),
        ]);
    }

    /**
     * The <title> the page's Vue <Head> sets. WITH SSR ON, THE VUE <Head>
     * WINS over the blade <title> in the served HTML — so the two must be the
     * same string, and this is where the page gets it from.
     */
    private function seoTitle(string $component, string $path): string
    {
        return PublicPages::current($component, $path)['title'] ?? config('app.name');
    }
}
