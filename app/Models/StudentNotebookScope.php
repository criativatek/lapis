<?php

namespace App\Models;

/**
 * Com quem se partilha um registo da caderneta pedagógica (docs/domain-model.md §10.22). Uma
 * escolha do AUTOR, registo a registo; por omissão `private`. Nunca «todos os professores da
 * escola» e nunca por propagação automática: o âmbito diz QUE RELAÇÃO com o aluno abre o
 * registo, e essa relação avalia-se no momento da leitura (StudentNotebookReader).
 *
 *  - `private` — só o autor;
 *  - `accompaniment` — o autor e quem acompanha HOJE o aluno (a equipa de acompanhamento);
 *  - `student_teachers` — o autor e quem tem HOJE uma relação com o aluno: quem leciona uma
 *    turma atual dele (sem ser observador) e quem o acompanha hoje.
 *
 * Os três âmbitos estão encaixados (`rank`): cada um contém o anterior. Estreitar é descer
 * de posição.
 */
enum StudentNotebookScope: string
{
    case Private = 'private';
    case Accompaniment = 'accompaniment';
    case StudentTeachers = 'student_teachers';

    public function label(): string
    {
        return match ($this) {
            self::Private => (string) __('Só eu'),
            self::Accompaniment => (string) __('Equipa de acompanhamento'),
            self::StudentTeachers => (string) __('Professores do aluno'),
        };
    }

    /**
     * A frase curta que explica a quem chega o registo.
     */
    public function description(): string
    {
        return match ($this) {
            self::Private => (string) __('Só fica visível para si.'),
            self::Accompaniment => (string) __('Para si e para quem acompanha hoje o aluno.'),
            self::StudentTeachers => (string) __('Para si, para os professores das turmas atuais do aluno e para quem o acompanha hoje.'),
        };
    }

    public function rank(): int
    {
        return match ($this) {
            self::Private => 0,
            self::Accompaniment => 1,
            self::StudentTeachers => 2,
        };
    }

    public function isNarrowerThan(self $other): bool
    {
        return $this->rank() < $other->rank();
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $scope): string => $scope->value, self::cases());
    }

    /**
     * @return list<array{value: string, label: string, description: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $scope): array => ['value' => $scope->value, 'label' => $scope->label(), 'description' => $scope->description()], self::cases());
    }
}
