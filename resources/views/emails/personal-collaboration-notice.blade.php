{{--
    O aviso da colaboração direta entre contas pessoais.

    SEM CONTEÚDO, e é a razão de existir assim: nem o texto do pedido, nem o tipo, nem o prazo,
    nem a identificação de um aluno, nem o nome de quem convida ou pede. Um email atravessa
    servidores que não são nossos e fica numa caixa de entrada que não controlamos. Sai daqui
    apenas a indicação de que há alguma coisa à espera, e o caminho para a entrada «Colaboração»,
    onde o conteúdo está protegido por autenticação.
--}}
<!DOCTYPE html>
<html lang="pt-PT">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('Colaboração — Lapispro') }}</title>
</head>
<body style="margin:0; padding:0; background-color:#f4f4f5; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; color:#18181b;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f4f5; padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:480px; background-color:#ffffff; border-radius:8px; padding:32px;">
                    <tr>
                        <td>
                            <h1 style="font-size:18px; margin:0 0 16px;">{{ __('Lapispro') }}</h1>

                            <p style="font-size:15px; line-height:1.6; margin:0 0 16px;">{{ __('Olá,') }}</p>

                            <p style="font-size:15px; line-height:1.6; margin:0 0 16px;">{{ $line }}</p>

                            <p style="font-size:15px; line-height:1.6; margin:0 0 16px;">
                                {{ __('Para o ver, entre no Lapispro e abra «Colaboração».') }}
                            </p>

                            <p style="text-align:center; margin:24px 0;">
                                <a href="{{ $url }}" style="display:inline-block; background-color:#18181b; color:#ffffff; text-decoration:none; padding:12px 24px; border-radius:6px; font-size:15px;">
                                    {{ $action }}
                                </a>
                            </p>

                            <p style="font-size:13px; line-height:1.6; color:#71717a; margin:16px 0 0; border-top:1px solid #e4e4e7; padding-top:16px;">
                                {{ __('Por proteção dos dados, esta mensagem não inclui o conteúdo. Pode desligar estes avisos em «Colaboração», no separador «Colegas».') }}
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
