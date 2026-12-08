<?php

namespace App\Support\Assessment;

use RuntimeException;

/**
 * Uma operação sobre as versões de um perfil que não se pode fazer (descartar a
 * versão em preparação, duplicar o perfil). A mensagem é para o professor.
 */
class ProfileVersionException extends RuntimeException
{
    public static function noDraft(): self
    {
        return new self(__('Este perfil não tem nenhuma versão em preparação.'));
    }

    public static function noAvailableVersion(): self
    {
        return new self(__('Só se pode descartar a versão em preparação quando o perfil já tem uma versão disponível. Para um perfil que ainda não foi ativado, elimine o perfil.'));
    }

    public static function draftInUse(): self
    {
        return new self(__('A versão em preparação já é usada por outros registos e não pode ser descartada.'));
    }

    public static function nothingToDuplicate(): self
    {
        return new self(__('Só se pode duplicar um perfil que já tenha uma versão disponível.'));
    }

    public static function nameTaken(): self
    {
        return new self(__('Já existe um perfil com este nome nesta disciplina e ano letivo.'));
    }
}
