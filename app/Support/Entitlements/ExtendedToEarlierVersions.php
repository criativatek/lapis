<?php

namespace App\Support\Entitlements;

/**
 * Capacidades que, quando fazem parte da versão CORRENTE de um plano, valem também para
 * quem contratou uma versão ANTERIOR desse mesmo plano (ADR-0008, adenda de 2026-12-12).
 *
 * O PROBLEMA. Uma versão publicada é imutável e cada subscrição fica na versão que
 * contratou: é o que impede que mudar a oferta reescreva o que os subscritores têm. O
 * reverso é que uma capacidade NOVA, publicada numa versão seguinte, não chega a ninguém
 * que já cá estava — e mover subscritores em massa é uma operação comercial, deixada de
 * fora de propósito pelo ADR.
 *
 * A REGRA. Há capacidades que não são uma alteração do que foi contratado, mas um alargamento
 * da plataforma a todos os subscritores de um plano. Para ESSAS — e só para as que esta
 * classe nomeia — `Entitlements` junta, à composição da versão contratada, as que a versão
 * corrente do MESMO plano inclui. Nada é escrito: a versão contratada não muda (nem a sua
 * composição, nem o seu hash), a subscrição não muda, e a história não é reinterpretada —
 * a regra só olha para a subscrição em vigor (ou suspensa), nunca para as passadas.
 *
 * SÓ ACRESCENTA. Nunca retira nada do que a versão contratada dá. Se uma versão futura do
 * plano deixar de incluir a capacidade, quem a contratou numa versão que a inclui mantém-na;
 * quem só a tinha por alargamento deixa de a ter — nunca foi parte do que contratou.
 *
 * O TESTE PARA ENTRAR NESTA LISTA é «isto alarga o plano a toda a gente, sem tirar nada a
 * ninguém?». Uma capacidade que muda de plano, que substitui outra, ou cujo acesso é uma
 * decisão comercial caso a caso NÃO entra: publica-se numa versão nova e chega a quem a
 * contratar.
 *
 *   - `collaboration` — a entrada «Colaboração»: receber e responder a pedidos, acompanhar
 *     compromissos e a modalidade individual (decisão E14-1, 2026-12-12).
 *   - `collaboration_initiate` — iniciar pedidos diretos a outros profissionais.
 *   - `data_backup_restore` — repor uma cópia de segurança, que passou a fazer parte do Base:
 *     um Base contratado antes dessa versão passa a restaurar.
 *   - `data_backup_history` — o histórico das cópias, separado do restauro na mesma versão:
 *     um Pro contratado antes dela continua a ver o histórico que sempre viu.
 */
final class ExtendedToEarlierVersions
{
    /** @var list<string> */
    public const KEYS = ['collaboration', 'collaboration_initiate', 'data_backup_restore', 'data_backup_history'];

    public static function includes(string $moduleKey): bool
    {
        return in_array($moduleKey, self::KEYS, true);
    }
}
