<?php

namespace App\Support\Trial;

use App\Models\TrialReminderStage;

/**
 * Os textos dos avisos de fim do período experimental Pro, num só sítio, para
 * a faixa, o Painel, o Plano e os emails.
 *
 * O ÚNICO AJUSTE AOS TEXTOS APROVADOS é o número de dias quando o período já
 * vai a meio de uma etapa (quem tem 5 dias por diante não lê «Ainda tem 7
 * dias») e «termina hoje» no próprio dia do fim. Com os dias certos, o texto é
 * exatamente o aprovado.
 *
 * O EMAIL É SÓ DE SERVIÇO (docs/legal.md, «Avisos de fim do período
 * experimental»): o fim do período, o regresso ao Base e a preservação dos
 * registos. O convite a aderir, o preço e a condição Membro Fundador ficam na
 * aplicação — nenhum texto promocional passa por `email()`.
 */
final class TrialReminderMessages
{
    /**
     * @return array{title: string, paragraphs: list<string>}
     */
    public function inApp(TrialReminderStage $stage, int $daysLeft, string $endDate, bool $pendingAdhesion = false): array
    {
        $text = $this->approved($stage, $daysLeft, $endDate);

        // Com um pedido de adesão já em validação, sai a frase que convida a aderir:
        // o aviso mostra o pedido, não pede outro.
        if ($pendingAdhesion) {
            $text['paragraphs'] = match ($stage) {
                TrialReminderStage::SevenDays => [$text['paragraphs'][0]],
                TrialReminderStage::ThreeDays => ['Continue a beneficiar das funcionalidades avançadas do Lapispro sem interrupções.'],
                TrialReminderStage::Ended => array_slice($text['paragraphs'], 0, 2),
                TrialReminderStage::OneDay => $text['paragraphs'],
            };
        }

        return $text;
    }

    /**
     * @return array{title: string, paragraphs: list<string>}
     */
    protected function approved(TrialReminderStage $stage, int $daysLeft, string $endDate): array
    {
        return match ($stage) {
            TrialReminderStage::SevenDays => [
                'title' => $daysLeft === 7
                    ? 'Ainda tem 7 dias para explorar o Lapispro Pro'
                    : "Ainda tem {$daysLeft} dias para explorar o Lapispro Pro",
                'paragraphs' => [
                    "O seu período experimental termina em {$endDate}. Aproveite os próximos dias para conhecer todas as funcionalidades do plano Pro e descobrir como podem simplificar o seu trabalho enquanto professor.",
                    'Se pretender continuar a utilizar estas funcionalidades, pode aderir ao plano Pro a qualquer momento. Os seus registos serão preservados.',
                ],
            ],
            TrialReminderStage::ThreeDays => [
                'title' => $daysLeft === 3
                    ? 'Faltam 3 dias para terminar o seu período experimental'
                    : "Faltam {$daysLeft} dias para terminar o seu período experimental",
                'paragraphs' => [
                    'Continue a beneficiar das funcionalidades avançadas do Lapispro sem interrupções. Consulte as condições disponíveis para aderir ao plano Pro.',
                ],
            ],
            TrialReminderStage::OneDay => [
                'title' => $daysLeft <= 0
                    ? 'O seu período experimental termina hoje'
                    : 'O seu período experimental termina amanhã',
                'paragraphs' => [
                    "A partir de {$endDate}, a sua conta regressará automaticamente ao plano Base, caso não tenha entretanto aderido ao Pro. Os seus registos serão preservados.",
                ],
            ],
            TrialReminderStage::Ended => [
                'title' => 'O seu período experimental terminou',
                'paragraphs' => [
                    'Esperamos que tenha gostado de experimentar o Lapispro Pro!',
                    'A sua conta regressou ao plano Base. Os seus registos continuam guardados e pode continuar a utilizar as funcionalidades incluídas neste plano.',
                    'Pode recuperar o acesso às funcionalidades Pro a qualquer momento, mediante adesão.',
                ],
            ],
        };
    }

    /** A linha da faixa no topo das páginas: o essencial, sem botões de adesão. */
    public function strip(TrialReminderStage $stage, int $daysLeft, string $endDate): string
    {
        return match ($stage) {
            TrialReminderStage::SevenDays, TrialReminderStage::ThreeDays => "O seu período experimental Pro termina em {$endDate}.",
            TrialReminderStage::OneDay => $daysLeft <= 0
                ? 'O seu período experimental Pro termina hoje.'
                : 'O seu período experimental Pro termina amanhã.',
            TrialReminderStage::Ended => 'O seu período experimental Pro terminou e a conta regressou ao plano Base.',
        };
    }

    /**
     * A versão compacta do cartão no telemóvel: a linha da faixa e a frase dos
     * registos, como o texto completo a diz.
     */
    public function compact(TrialReminderStage $stage, int $daysLeft, string $endDate): string
    {
        return $this->strip($stage, $daysLeft, $endDate).' '.($stage === TrialReminderStage::Ended
            ? 'Os seus registos continuam guardados.'
            : 'Os seus registos serão preservados.');
    }

    /**
     * O email de serviço. Só as etapas que levam email (`sendsEmail()`).
     *
     * @return array{subject: string, title: string, paragraphs: list<string>}
     */
    public function email(TrialReminderStage $stage, string $endDate): array
    {
        return match ($stage) {
            TrialReminderStage::Ended => [
                'subject' => 'O seu período experimental Pro terminou',
                'title' => 'O seu período experimental terminou',
                'paragraphs' => [
                    "O seu período experimental do plano Pro terminou em {$endDate} e a sua conta regressou ao plano Base.",
                    'Os seus registos continuam guardados e pode continuar a utilizar as funcionalidades incluídas neste plano.',
                    'O estado do seu plano pode ser consultado a qualquer momento em Configurações › Plano.',
                ],
            ],
            default => [
                'subject' => "O seu período experimental Pro termina em {$endDate}",
                'title' => "O seu período experimental termina em {$endDate}",
                'paragraphs' => [
                    "O seu período experimental do plano Pro termina em {$endDate}.",
                    'A partir dessa data, a sua conta regressa automaticamente ao plano Base, caso não tenha entretanto aderido ao Pro. Os seus registos serão preservados.',
                    'O estado do seu plano pode ser consultado a qualquer momento em Configurações › Plano.',
                ],
            ],
        };
    }
}
