#!/usr/bin/env bash
# EXPERIMENTAL — só no ramo ci/otimizacao-ensaios. Corre DENTRO do runner do GitHub.
#
# Prova que uma falha em qualquer parte faz falhar os scripts que a CI proposta
# corre (`composer test:parallel`, `npm run test:unit`, `composer lint:check`,
# `composer types:check`). A árvore de testes é trocada por canários só nesta
# cópia descartável do runner; nada disto é para integrar.
set -u
mkdir -p out
RESULT=out/canarios.txt
: > "$RESULT"
FALHOU=0

mv tests/Feature tests/Feature.orig
mv tests/Unit tests/Unit.orig
mkdir -p tests/Feature tests/Unit

canario_passa() {
    for n in 1 2 3 4 5 6 7 8; do
        cat > "tests/Unit/CanarioPassa${n}Test.php" <<EOF
<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class CanarioPassa${n}Test extends TestCase
{
    public function test_passa(): void
    {
        usleep(300000);
        \$this->assertTrue(true);
    }
}
EOF
    done
    cat > tests/Unit/CanarioSerialPassaTest.php <<'EOF'
<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('serial')]
final class CanarioSerialPassaTest extends TestCase
{
    public function test_passa(): void
    {
        $this->assertTrue(true);
    }
}
EOF
}

caso() {
    local nome=$1 esperado=$2
    shift 2
    "$@" > "out/caso-${nome}.log" 2>&1
    local rc=$?
    local veredicto
    if { [ "$esperado" = 0 ] && [ $rc -eq 0 ]; } || { [ "$esperado" = falha ] && [ $rc -ne 0 ]; }; then
        veredicto=OK
    else
        veredicto=ERRADO
        FALHOU=1
    fi
    printf '%-28s esperado=%-6s rc=%-3s %s\n' "$nome" "$esperado" "$rc" "$veredicto" | tee -a "$RESULT"
    grep -aE "Tests:|FAILURES|ERRORS|returned with error code|exited unexpectedly|Fatal|FAIL " "out/caso-${nome}.log" | head -6 | sed 's/^/      /' | tee -a "$RESULT"
}

# --- PHPUnit pelo script real da CI proposta ---------------------------------
canario_passa
caso controlo-tudo-passa 0 composer test:parallel

cat > tests/Unit/CanarioFalhaTest.php <<'EOF'
<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class CanarioFalhaTest extends TestCase
{
    public function test_falha(): void
    {
        $this->assertSame(1, 2);
    }
}
EOF
caso falha-num-processo falha composer test:parallel
rm tests/Unit/CanarioFalhaTest.php

cat > tests/Unit/CanarioExcecaoTest.php <<'EOF'
<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class CanarioExcecaoTest extends TestCase
{
    public function test_rebenta(): void
    {
        throw new \RuntimeException('canário');
    }
}
EOF
caso erro-num-processo falha composer test:parallel
rm tests/Unit/CanarioExcecaoTest.php

cat > tests/Unit/CanarioMorreTest.php <<'EOF'
<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class CanarioMorreTest extends TestCase
{
    public function test_o_processo_morre(): void
    {
        exit(3);
    }
}
EOF
caso processo-morre falha composer test:parallel
rm tests/Unit/CanarioMorreTest.php

cat > tests/Unit/CanarioSerialFalhaTest.php <<'EOF'
<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('serial')]
final class CanarioSerialFalhaTest extends TestCase
{
    public function test_falha(): void
    {
        $this->assertSame(1, 2);
    }
}
EOF
caso falha-no-grupo-serial falha composer test:parallel
rm tests/Unit/CanarioSerialFalhaTest.php

caso controlo-de-novo-passa 0 composer test:parallel

# --- Vitest pelo script real ---------------------------------------------------
mkdir -p resources/js/__canario__
cat > resources/js/__canario__/passa.test.ts <<'EOF'
import { expect, it } from 'vitest';

it('passa', () => {
    expect(1).toBe(1);
});
EOF
cat > resources/js/__canario__/falha.test.ts <<'EOF'
import { expect, it } from 'vitest';

it('falha', () => {
    expect(1).toBe(2);
});
EOF
caso vitest-passa 0 npm run test:unit -- resources/js/__canario__/passa.test.ts
caso vitest-falha falha npm run test:unit -- resources/js/__canario__/falha.test.ts
rm -rf resources/js/__canario__

# --- Pint e Larastan pelos scripts reais ---------------------------------------
printf '<?php\n\nnamespace App;\n\nfinal class CanarioPint { public function x( ){ return  1 ; } }\n' > app/CanarioPint.php
caso pint-falha falha composer lint:check
rm app/CanarioPint.php

cat > app/CanarioLarastan.php <<'EOF'
<?php

namespace App;

final class CanarioLarastan
{
    public function numero(): int
    {
        return 'não é um inteiro';
    }
}
EOF
caso larastan-falha falha composer types:check
rm app/CanarioLarastan.php

rm -rf tests/Feature tests/Unit
mv tests/Feature.orig tests/Feature
mv tests/Unit.orig tests/Unit

cat "$RESULT" >> "${GITHUB_STEP_SUMMARY:-/dev/null}"
exit $FALHOU
