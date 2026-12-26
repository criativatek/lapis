<?php

namespace Database\Seeders;

use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Seeder;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Os dados dos testes no browser (docs/testes-e2e.md): o cenário fictício do
 * DemoDataSeeder, com uma palavra-passe conhecida, um segundo professor
 * fictício com acesso à mesma turma e uma conta acabada de criar, sem nada.
 *
 * Só corre no ambiente dos testes no browser: define palavras-passe que estão
 * escritas no repositório.
 */
class E2ESeeder extends Seeder
{
    /**
     * O nome do ambiente não chega: `--env=e2e` sem `.env.e2e` carrega o `.env`
     * verdadeiro e passaria. Exige-se também que o ficheiro carregado tenha sido
     * o `.env.e2e`, que traga a autorização e que a base seja SQLite.
     */
    private static function allowed(): bool
    {
        return app()->environment('e2e')
            && app()->environmentFile() === '.env.e2e'
            && Env::get('E2E_SEEDER_ALLOWED') == '1'
            && config('database.default') === 'sqlite';
    }

    public function run(): void
    {
        if (! self::allowed()) {
            throw new RuntimeException('O E2ESeeder só corre no ambiente de testes (e2e).');
        }

        /** @var array{password: string, teacher: string, colleague: string, newcomer: string} $settings */
        $settings = json_decode((string) file_get_contents(base_path('tests/e2e/support/settings.json')), true, flags: JSON_THROW_ON_ERROR);

        config(['lapis.demo_teacher_email' => $settings['teacher']]);
        $this->call(DemoDataSeeder::class);

        $password = Hash::make($settings['password']);
        $teacher = User::where('email', $settings['teacher'])->firstOrFail();
        $teacher->forceFill(['password' => $password, 'email_verified_at' => now()])->save();

        $colleague = User::factory()->create([
            'name' => 'Professor Rui Colega',
            'email' => $settings['colleague'],
            'password' => $password,
        ]);

        // Como fica quem se acaba de registar: e-mail confirmado, avisos em dia, nada feito.
        User::factory()->create([
            'name' => 'Professora Nova',
            'email' => $settings['newcomer'],
            'password' => $password,
        ])->forceFill(['privacy_notice_dismissed_at' => now()])->save();

        $organization = $teacher->personalOrganization();
        $organization->members()->attach($colleague, ['joined_at' => now()]);

        app(CurrentOrganization::class)->runFor($organization, function () use ($colleague): void {
            SchoolClass::query()->firstOrFail()->teachers()->attach($colleague, ['role' => 'co_teacher']);
        });
    }
}
