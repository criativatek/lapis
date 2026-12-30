{{--
    O aviso de que o email da conta mudou, enviado para o endereço anterior.

    Sem o endereço novo e sem outros dados da conta: diz o que mudou, quando, e o que fazer se não
    foi a própria pessoa.
--}}
<!DOCTYPE html>
<html lang="pt-PT">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('Email da conta alterado — Lapispro') }}</title>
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

                            <p style="font-size:15px; line-height:1.6; margin:0 0 16px;">
                                {{ __('O endereço de email da sua conta Lapispro foi alterado em :date, às :time. Esta mensagem foi enviada para o endereço anterior.', ['date' => $date, 'time' => $time]) }}
                            </p>

                            <p style="font-size:15px; line-height:1.6; margin:0 0 16px;">
                                {{ __('Se a alteração foi sua, não precisa de fazer nada.') }}
                            </p>

                            <p style="font-size:15px; line-height:1.6; margin:0 0 16px;">
                                {{ __('Se não reconhece esta alteração, contacte o suporte do Lapispro o mais depressa possível.') }}
                            </p>

                            <p style="text-align:center; margin:24px 0;">
                                <a href="{{ $supportUrl }}" style="display:inline-block; background-color:#18181b; color:#ffffff; text-decoration:none; padding:12px 24px; border-radius:6px; font-size:15px;">
                                    {{ __('Contactar o suporte') }}
                                </a>
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
