<?php

namespace Tests\Feature\Demo\Concerns;

/**
 * Liga a turma de demonstração (`lapis.demo_class_enabled`) para os testes que
 * a percorrem. A chave está DESLIGADA por defeito: sem isto, todas as rotas
 * `/demonstracao/*` respondem 404 (DemoClassFlagTest prova-o).
 */
trait EnablesDemoClass
{
    protected function setUpEnablesDemoClass(): void
    {
        config(['lapis.demo_class_enabled' => true]);
    }
}
