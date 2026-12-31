<?php

namespace App\Support\SupportSessions;

use App\Models\TimetableActivity;
use App\Models\TimetableActivityKind;
use App\Models\TimetableActivitySession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * As áreas reservadas numa sessão de suporte técnico (`impersonator_id`): o técnico não LÊ o seu
 * conteúdo — nem as páginas, nem os JSON, nem as exportações, impressões e descarregamentos, nem os
 * fragmentos dessas áreas noutras páginas (Painel, ficha do aluno, lista da turma, Alunos, Horário).
 * As escritas já eram recusadas; aqui recusa-se também a leitura, por omissão e sem exceção nesta
 * versão (uma autorização excecional fica para depois).
 *
 * Hoje, a Educação Especial e Inclusão e os pedidos de colaboração sobre alunos. A área de uma rota
 * deduz-se do middleware que a rota já tem (`module:accompaniment`) e, para as que não têm módulo
 * próprio (as sessões das atividades do Horário, sob `module:lessons`, e os pedidos de colaboração,
 * cujo `module:collaboration` também guarda outras coisas), dos prefixos dos nomes — não de um mapa
 * rota a rota.
 */
final class ReservedAreas
{
    public const ACCOMPANIMENT = 'accompaniment';

    /**
     * Os pedidos de colaboração entre professores (sobre alunos; muitos nascem de um acompanhamento
     * da área): em acesso técnico, não se leem.
     */
    public const COLLABORATION = 'collaboration';

    /** A mensagem da resposta 403, sem dados. */
    public const MESSAGE = 'Área reservada: em acesso técnico, o conteúdo desta área não é mostrado.';

    /** Os módulos cujas rotas pertencem a uma área reservada. */
    private const MODULES = ['accompaniment' => self::ACCOMPANIMENT];

    /**
     * As rotas reservadas que não têm o módulo próprio. `timetable-activities.*` só escreve (as
     * atividades do horário, apoios incluídos). As LEITURAS das sessões das atividades
     * (`activity-sessions.*`) e o horário letivo das turmas (`lesson-slots.*`) não são da área: em
     * suporte leem-se sem os apoios (`isSupportActivity`, `isSupportSession`, filtrados na
     * origem — ActivitySessionWeek, ActivitySessionHistory e o Horário).
     */
    private const ROUTE_PREFIXES = [
        'accompaniment.' => self::ACCOMPANIMENT,
        'timetable-activities.' => self::ACCOMPANIMENT,
        'collaboration.' => self::COLLABORATION,
    ];

    /** A área reservada a que a rota pertence, se pertencer a alguma. */
    public static function of(?Route $route): ?string
    {
        if ($route === null) {
            return null;
        }

        $name = (string) $route->getName();

        foreach (self::ROUTE_PREFIXES as $prefix => $area) {
            if (str_starts_with($name, $prefix)) {
                return $area;
            }
        }

        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'module:')) {
                foreach (explode(',', substr($middleware, strlen('module:'))) as $module) {
                    if (isset(self::MODULES[$module])) {
                        return self::MODULES[$module];
                    }
                }
            }
        }

        return null;
    }

    /** Se o pedido é de uma sessão de suporte técnico. */
    public static function inSupportSession(?Request $request = null): bool
    {
        $request ??= request();

        return $request->hasSession() && $request->session()->has('impersonator_id');
    }

    /**
     * Se o conteúdo da área se pode ler neste pedido: sempre fora de uma sessão de suporte; dentro
     * dela, nunca (sem autorização excecional nesta versão). Para os fragmentos noutras páginas.
     */
    public static function canRead(string $area, ?Request $request = null): bool
    {
        return ! self::inSupportSession($request);
    }

    /**
     * Se uma atividade do horário é um apoio da Educação Especial e Inclusão: do tipo «apoio a
     * alunos» ou com alunos que nela participam. Em sessão de suporte, não se mostra (nem o título,
     * nem o local, nem as sessões).
     */
    public static function isSupportActivity(TimetableActivity $activity): bool
    {
        return $activity->kind === TimetableActivityKind::StudentSupport
            || ($activity->relationLoaded('participants') ? $activity->participants->isNotEmpty() : $activity->participants()->exists());
    }

    /** Se uma sessão registada é de um apoio da área (pela atividade, pelo tipo copiado ou pelos participantes). */
    public static function isSupportSession(TimetableActivitySession $session): bool
    {
        return $session->activity_kind === TimetableActivityKind::StudentSupport->value
            || $session->has_participants
            || ($session->activity !== null && self::isSupportActivity($session->activity));
    }

    /**
     * A mesma regra de `isSupportSession`, numa consulta: fora as sessões dos apoios (pelo tipo
     * copiado, pelos participantes ou pela atividade, que é um apoio).
     *
     * @param  Builder<TimetableActivitySession>  $sessions
     */
    public static function excludeSupportSessions(Builder $sessions): void
    {
        $sessions->where('activity_kind', '!=', TimetableActivityKind::StudentSupport->value)
            ->where('has_participants', false)
            ->whereDoesntHave('activity', fn (Builder $activity) => $activity
                ->where('kind', TimetableActivityKind::StudentSupport->value)
                ->orWhereHas('participants'));
    }
}
