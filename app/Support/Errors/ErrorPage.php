<?php

namespace App\Support\Errors;

use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * O que uma página de erro diz (resources/views/errors): título, explicação e caminho de volta.
 *
 * As vistas são Blade sem dependências — nem base de dados, nem manifesto do Vite, nem props do
 * Inertia —, porque têm de abrir justamente quando uma dessas coisas falha, e porque o 503 pode
 * ser gerado antes da manutenção (`artisan down --render="errors::503"`), sem exceção nem pedido
 * reais. Numa navegação do Inertia, `resources/js/lib/httpErrorDialog.ts` lê esta mesma página e
 * mostra-a num diálogo, sem tirar a pessoa de onde está.
 *
 * A RAZÃO dada pela aplicação (`abort(403, '…')`, `Response::deny('…')`) mostra-se tal como foi
 * escrita. As mensagens do próprio framework são em inglês e técnicas, e nunca se mostram; a de
 * um erro 5xx também não, porque pode conter pormenores internos.
 */
final readonly class ErrorPage
{
    /** Estados em que a mensagem da exceção é uma razão escrita para quem usa a aplicação. */
    private const STATUSES_WITH_REASON = [403, 409, 410, 422, 423];

    /** O que o Laravel e o Symfony escrevem quando ninguém deu uma razão. */
    private const FRAMEWORK_MESSAGES = [
        'This action is unauthorized.',
        'Forbidden',
        'Access Denied.',
        'Invalid signature.',
        'Your email address is not verified.',
        'Conflict',
        'Gone',
        'Unprocessable Content',
        'Unprocessable Entity',
        'Locked',
    ];

    /**
     * @param  list<array{label: string, href: string}>  $links  o primeiro é o principal
     */
    private function __construct(
        public int $status,
        public string $title,
        public string $message,
        public array $links,
    ) {}

    public static function for(int $status, ?Throwable $exception = null): self
    {
        [$title, $message] = self::texts($status);

        if ($exception instanceof InvalidSignatureException) {
            [$title, $message] = ['Esta ligação já não é válida', 'A ligação expirou ou está incompleta. Peça uma nova a quem lha enviou.'];
        }

        return new self($status, $title, self::reason($status, $exception) ?? $message, self::links($status));
    }

    private static function reason(int $status, ?Throwable $exception): ?string
    {
        if ($exception === null || ! in_array($status, self::STATUSES_WITH_REASON, true)) {
            return null;
        }

        $message = trim($exception->getMessage());

        return $message === '' || in_array($message, self::FRAMEWORK_MESSAGES, true) ? null : $message;
    }

    /**
     * @return array{string, string}
     */
    private static function texts(int $status): array
    {
        return match (true) {
            $status === 401 => ['Inicie sessão para continuar', 'Esta página só está disponível com sessão iniciada.'],
            $status === 403 => ['Acesso não permitido', 'Não tem permissão para abrir esta página ou fazer esta ação.'],
            $status === 404 => ['Página não encontrada', 'O endereço pode estar errado, ou o que procura foi eliminado ou deixou de estar disponível para si.'],
            $status === 405 => ['Esta ação não está disponível', 'Este endereço não pode ser aberto desta forma. Volte à página anterior e tente de novo.'],
            $status === 409 => ['Não foi possível concluir', 'Os dados mudaram entretanto. Atualize a página e tente novamente.'],
            $status === 413 => ['O envio é demasiado grande', 'Reduza o tamanho do ficheiro e tente novamente.'],
            $status === 419 => ['A página expirou', 'A página esteve aberta muito tempo ou a sua sessão terminou. Atualize a página e tente novamente.'],
            $status === 429 => ['Demasiados pedidos seguidos', 'Aguarde um pouco e tente novamente.'],
            $status === 503 => ['Voltamos já', 'O Lapispro está temporariamente indisponível, em princípio por estar a ser atualizado. Tente novamente dentro de alguns minutos.'],
            $status >= 500 => ['Ocorreu um erro', 'Não foi possível concluir o pedido. O problema é do nosso lado: tente novamente dentro de momentos e, se continuar, contacte o suporte.'],
            default => ['Não foi possível concluir', 'O pedido não pôde ser processado. Volte à página anterior e tente de novo.'],
        };
    }

    /**
     * @return list<array{label: string, href: string}>
     */
    private static function links(int $status): array
    {
        // Em manutenção não há para onde ir: `href` vazio é o próprio endereço, pedido de novo.
        if ($status === 503) {
            return [['label' => 'Tentar novamente', 'href' => '']];
        }

        $dashboard = ['label' => 'Ir para o Painel', 'href' => '/dashboard'];
        $home = ['label' => 'Ir para a página inicial', 'href' => '/'];
        $login = ['label' => 'Iniciar sessão', 'href' => '/login'];

        $signedIn = self::signedIn($status);

        // Um erro do próprio Painel não pode oferecer o Painel como saída.
        if (request()->is('dashboard')) {
            return [$home];
        }

        return match (true) {
            $signedIn === true => [$dashboard],
            in_array($status, [401, 419], true) => [$login, $home],
            $signedIn === false => [$home],
            // Um endereço que não corresponde a nenhuma rota não passa pela sessão: não se sabe
            // quem é, e oferecem-se as duas saídas (o Painel pede a sessão a quem não a tem).
            default => [$dashboard, $home],
        };
    }

    /** Se a pessoa tem sessão iniciada; `null` quando não se sabe. Nunca lança. */
    private static function signedIn(int $status): ?bool
    {
        try {
            if (Auth::hasUser()) {
                return true;
            }

            // Num erro 5xx não se volta à base de dados: pode ser ela que falhou.
            if ($status >= 500 || ! request()->hasSession()) {
                return null;
            }

            return Auth::check();
        } catch (Throwable) {
            return null;
        }
    }
}
