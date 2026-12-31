<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\Documents\SchoolPresentation\SchoolPresentationPdf;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Configurações › «Apresentar o LÁPISPRO à minha escola».
 *
 * O mesmo recurso da página pública, para todos os planos (só `auth`: sem módulo, sem
 * `organization`, sem `usage:`). Só mostra: não escreve, não regista a visita e não sabe se o
 * recurso foi usado. O nome da assinatura vem da conta já partilhada com a página (`auth.user`).
 */
class PresentToSchoolController extends Controller
{
    public function __invoke(): Response
    {
        return Inertia::render('settings/PresentToSchool', SchoolPresentationPdf::pageProps());
    }
}
