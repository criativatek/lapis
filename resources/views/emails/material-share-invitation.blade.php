{{--
    O convite de partilha a quem não tem conta (MaterialShareInvitationMail).

    TEXTO FIXO. Leva só o nome da conta de quem convida (já sem contactos nem ligações), a validade e
    as ligações: nunca a mensagem, o título ou o conteúdo do material, nunca conteúdo comercial. Presta
    a informação do artigo 14.º do RGPD (quem trata os dados, porque recebe, de onde veio o endereço,
    como recusar, a oposição e o contacto de privacidade, a Política), como a Política diz.
--}}
<!DOCTYPE html>
<html lang="pt-PT">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('Convite — Lapispro') }}</title>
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
                                {{ __(':name partilhou consigo um material pedagógico no Lapispro, uma aplicação para professores.', ['name' => $senderName]) }}
                            </p>

                            <p style="font-size:15px; line-height:1.6; margin:0 0 16px;">
                                {{ __('Recebe esta mensagem porque :name indicou o seu endereço de e-mail para lhe fazer chegar esta partilha. É a única mensagem que lhe enviamos sobre ela.', ['name' => $senderName]) }}
                            </p>

                            <p style="text-align:center; margin:24px 0;">
                                <a href="{{ $invitationUrl }}" style="display:inline-block; background-color:#18181b; color:#ffffff; text-decoration:none; padding:12px 24px; border-radius:6px; font-size:15px;">
                                    {{ __('Ver o convite') }}
                                </a>
                            </p>

                            <p style="font-size:15px; line-height:1.6; margin:0 0 16px;">
                                {{ __('O convite é válido até :date. Para ver o material, crie uma conta no Lapispro com este endereço e confirme-o. Não criamos conta a ninguém.', ['date' => $expiresOn]) }}
                            </p>

                            <p style="font-size:15px; line-height:1.6; margin:0 0 16px;">
                                {{ __('Se não conhece esta pessoa ou não quer o material, ignore esta mensagem ou') }}
                                <a href="{{ $declineUrl }}" style="color:#1d4ed8;">{{ __('recuse o convite') }}</a>.
                                {{ __('Quem o enviou não é informado da recusa.') }}
                            </p>

                            <p style="font-size:15px; line-height:1.6; margin:0 0 16px;">
                                {{ __('Pode opor-se a este tratamento e pedir para não voltar a receber convites de partilha de materiais do Lapispro:') }}
                                <a href="{{ $declineUrl }}" style="color:#1d4ed8;">{{ __('não quero receber mais convites') }}</a>@if ($privacyEmail)<span>, {{ __('ou escreva para :email', ['email' => $privacyEmail]) }}</span>@endif.
                            </p>

                            <p style="font-size:13px; line-height:1.6; color:#52525b; margin:16px 0 0; border-top:1px solid #e4e4e7; padding-top:16px;">
                                {{ __('Responsável pelo tratamento dos dados: :controller. O seu endereço foi indicado por quem partilha e é usado só para lhe entregar esta partilha.', ['controller' => $controllerName]) }}
                                <a href="{{ $privacyUrl }}" style="color:#1d4ed8;">{{ __('Política de Privacidade') }}</a>.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
