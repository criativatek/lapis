{{--
    O aviso de fim do período experimental Pro (7 dias antes e no fim).

    SÓ INFORMAÇÃO DE SERVIÇO: a data do fim, o regresso ao plano Base e a
    preservação dos registos. Nada de preços, de condições Membro Fundador nem
    de convites a aderir — isso fica na aplicação (docs/legal.md). Sem dados de
    alunos e sem nome: é um aviso sobre o plano da conta, nada mais.

    A identidade da aplicação autenticada (DESIGN.md, «F»): papel #F8F7F3,
    tinta #191E28, uma só tinta de ação #2153BD. Tabelas e estilos em linha,
    porque é isso que os clientes de email respeitam; a largura máxima de 520 px
    e o padding em percentagem pequena chegam para o telemóvel.
--}}
<!DOCTYPE html>
<html lang="pt-PT">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <title>{{ $title }}</title>
</head>
<body style="margin:0; padding:0; background-color:#F8F7F3; font-family: 'Instrument Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; color:#191E28;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#F8F7F3; padding:32px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;">
                    <tr>
                        <td style="padding:0 4px 16px;">
                            <table role="presentation" cellpadding="0" cellspacing="0">
                                <tr>
                                    <td style="vertical-align:middle; padding-right:10px;">
                                        <img src="{{ $appUrl }}/icon-192.png" width="32" height="32" alt="" style="display:block; border:0; border-radius:8px;">
                                    </td>
                                    <td style="vertical-align:middle; font-size:17px; font-weight:700; letter-spacing:0.06em; color:#191E28;">Lapispro</td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td style="background-color:#FFFFFF; border:1px solid #E8E4DA; border-radius:14px; padding:28px 24px;">
                            <h1 style="font-size:20px; line-height:1.35; font-weight:700; margin:0 0 16px; color:#191E28;">{{ $title }}</h1>

                            <p style="font-size:15px; line-height:1.6; margin:0 0 14px;">{{ __('Olá,') }}</p>

                            @foreach ($paragraphs as $paragraph)
                                <p style="font-size:15px; line-height:1.6; margin:0 0 14px;">{{ $paragraph }}</p>
                            @endforeach

                            <table role="presentation" cellpadding="0" cellspacing="0" style="margin:24px 0 8px;">
                                <tr>
                                    <td style="border-radius:8px; background-color:#2153BD;">
                                        <a href="{{ $url }}" style="display:inline-block; padding:13px 22px; font-size:15px; font-weight:600; color:#FFFFFF; text-decoration:none; border-radius:8px;">
                                            {{ __('Abrir o Plano no Lapispro') }}
                                        </a>
                                    </td>
                                </tr>
                            </table>

                            <p style="font-size:13px; line-height:1.6; color:#5C6577; margin:8px 0 0;">
                                {{ __('Se o botão não abrir, copie este endereço para o navegador:') }}
                                <span style="word-break:break-all;">{{ $url }}</span>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:16px 8px 0; font-size:12px; line-height:1.6; color:#5C6577;">
                            {{ __('Recebe este aviso de serviço porque ativou o período experimental do plano Pro na sua conta. É enviado uma vez antes do fim do período e outra quando termina, e não contém publicidade.') }}
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
