<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\Student;
use App\Models\User;
use App\Support\Limits\LimitKey;
use App\Support\Limits\Limits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * «HOJE» É O DA ORGANIZAÇÃO (E13): a vigência de um acompanhamento abre e fecha à
 * meia-noite LOCAL do fuso da organização (`Organization::today()`), no acesso, nas
 * listas, no limite do plano e no diretório — e a consulta e o predicado em memória
 * dão sempre a mesma resposta, dos dois lados da meia-noite.
 *
 * `travelTo` é fixado ANTES de criar os dados em cada cenário.
 */
class AccompanimentClockTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function timezones(): array
    {
        return [
            'Europe/Lisbon' => ['Europe/Lisbon'],
            'Atlantic/Azores' => ['Atlantic/Azores'],
            'Asia/Tokyo (UTC+9)' => ['Asia/Tokyo'],
            'Pacific/Auckland (UTC+13)' => ['Pacific/Auckland'],
        ];
    }

    /**
     * Uma organização no fuso, com um acompanhamento que começa no dia 2026-12-10 (local) e acaba
     * em 2026-12-10, e quem o tem. O relógio fica ANTES de se criar o que quer que seja.
     *
     * @return array{User, Organization, Student, Accompaniment}
     */
    private function scenario(string $timezone, string $instantLocal): array
    {
        // 23:30 ou 00:30 DO FUSO DA ORGANIZAÇÃO, expressos como o instante certo.
        $this->travelTo(Carbon::parse($instantLocal, $timezone));

        [$owner, $organization] = $this->personalAccount();
        $organization->forceFill(['timezone' => $timezone])->save();
        $student = $this->unenrolled($organization);
        $accompaniment = $this->accompany($organization, $student, $owner, $owner, ['starts_on' => '2026-12-10', 'ends_on' => '2026-12-10']);

        return [$owner, $organization->fresh(), $student, $accompaniment];
    }

    private function currentByScope(Organization $organization, Accompaniment $accompaniment): bool
    {
        return $this->inTenant($organization, fn (): bool => Accompaniment::query()->current()->whereKey($accompaniment->getKey())->exists());
    }

    private function currentByInstance(Organization $organization, Accompaniment $accompaniment): bool
    {
        return $this->inTenant($organization, fn (): bool => Accompaniment::query()->findOrFail($accompaniment->getKey())->isCurrent());
    }

    private function usage(Organization $organization): int
    {
        return app(Limits::class)->usageFor($organization, LimitKey::ActiveStudents);
    }

    #[Test]
    #[DataProvider('timezones')]
    public function access_opens_exactly_at_the_organizations_local_midnight(string $timezone): void
    {
        [$owner, $organization, $student, $accompaniment] = $this->scenario($timezone, '2026-12-09 23:30');

        // 23:30 the day BEFORE the start (local): nothing yet — in every place that decides.
        $this->assertFalse($this->currentByScope($organization, $accompaniment));
        $this->assertFalse($this->currentByInstance($organization, $accompaniment));
        $this->assertSame(0, $this->usage($organization));
        $this->actAs($owner, $organization)->get("/acompanhamento/alunos/{$student->ulid}")->assertNotFound();
        $this->actAs($owner, $organization)->get('/students')->assertInertia(fn ($page) => $page->has('students.data', 0));

        // 00:30 on the day it starts (local): in force everywhere, and both answers agree.
        $this->travelTo(Carbon::parse('2026-12-10 00:30', $timezone));
        $this->assertTrue($this->currentByScope($organization, $accompaniment));
        $this->assertTrue($this->currentByInstance($organization, $accompaniment));
        $this->assertSame(1, $this->usage($organization));
        $this->actAs($owner, $organization)->get("/acompanhamento/alunos/{$student->ulid}")->assertOk();
        $this->actAs($owner, $organization)->get('/students')->assertInertia(fn ($page) => $page->has('students.data', 1));
    }

    #[Test]
    #[DataProvider('timezones')]
    public function access_closes_exactly_at_the_organizations_local_midnight_after_the_last_day(string $timezone): void
    {
        [$owner, $organization, $student, $accompaniment] = $this->scenario($timezone, '2026-12-10 23:30');

        // The last day, 23:30 local: still in force (the end is inclusive).
        $this->assertTrue($this->currentByScope($organization, $accompaniment));
        $this->assertTrue($this->currentByInstance($organization, $accompaniment));
        $this->assertSame(1, $this->usage($organization));
        $this->actAs($owner, $organization)->get("/acompanhamento/alunos/{$student->ulid}")->assertOk();

        // 00:30 the next day (local): over — scope, instance, limit, route and directory agree.
        $this->travelTo(Carbon::parse('2026-12-11 00:30', $timezone));
        $this->assertFalse($this->currentByScope($organization, $accompaniment));
        $this->assertFalse($this->currentByInstance($organization, $accompaniment));
        $this->assertSame(0, $this->usage($organization));
        $this->actAs($owner, $organization)->get("/acompanhamento/alunos/{$student->ulid}")->assertNotFound();
        $this->actAs($owner, $organization)->get('/students')->assertInertia(fn ($page) => $page->has('students.data', 0));
    }

    #[Test]
    public function scope_and_instance_agree_across_a_whole_day_in_each_zone(): void
    {
        foreach (['Europe/Lisbon', 'Atlantic/Azores', 'Asia/Tokyo', 'Pacific/Auckland'] as $timezone) {
            [, $organization, , $accompaniment] = $this->scenario($timezone, '2026-12-09 12:00');

            foreach (['2026-12-09 23:59', '2026-12-10 00:00', '2026-12-10 12:00', '2026-12-10 23:59', '2026-12-11 00:00'] as $local) {
                $this->travelTo(Carbon::parse($local, $timezone));

                $this->assertSame(
                    $this->currentByScope($organization, $accompaniment),
                    $this->currentByInstance($organization, $accompaniment),
                    "{$timezone} {$local}: a consulta e o predicado discordam.",
                );
            }

            Accompaniment::query()->withoutGlobalScopes()->delete();
        }
    }

    #[Test]
    public function the_same_instant_is_a_different_day_in_two_organizations(): void
    {
        // 2026-12-10 12:30 UTC: still the 10th in Lisbon, already the 11th in Auckland (UTC+13).
        $this->travelTo(Carbon::parse('2026-12-10 12:30', 'UTC'));
        [$lisbonOwner, $lisbon] = $this->personalAccount('Em Lisboa');
        [$aucklandOwner, $auckland] = $this->personalAccount('Em Auckland');
        $auckland->forceFill(['timezone' => 'Pacific/Auckland'])->save();

        foreach ([[$lisbon, $lisbonOwner], [$auckland->fresh(), $aucklandOwner]] as [$organization, $owner]) {
            $this->accompany($organization, $this->unenrolled($organization), $owner, $owner, ['starts_on' => '2026-12-11', 'ends_on' => null]);
        }

        $this->assertSame(0, $this->usage($lisbon->fresh()), 'Em Lisboa ainda é dia 10.');
        $this->assertSame(1, $this->usage($auckland->fresh()), 'Em Auckland já é dia 11.');
    }

    #[Test]
    public function an_end_date_that_is_today_locally_does_not_end_but_yesterday_does(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 00:30', 'Pacific/Auckland'));
        [$owner, $organization] = $this->personalAccount();
        $organization->forceFill(['timezone' => 'Pacific/Auckland'])->save();
        $organization = $organization->fresh();
        $student = $this->unenrolled($organization);
        $accompaniment = $this->accompany($organization, $student, $owner, $owner, ['starts_on' => '2026-12-01']);

        // «Hoje» (local) como fim: fica em vigor, não termina.
        $this->actAs($owner, $organization)->put("/acompanhamento/{$accompaniment->ulid}/condicoes", [
            'responsibility' => 'direct_support', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-10',
        ])->assertRedirect();
        $this->assertNull($this->inTenant($organization, fn () => Accompaniment::query()->findOrFail($accompaniment->id))->ended_at);

        // O dia anterior (local) é terminar.
        $this->actAs($owner, $organization)->put("/acompanhamento/{$accompaniment->ulid}/condicoes", [
            'responsibility' => 'direct_support', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-09',
        ])->assertRedirect();
        $this->assertNotNull($this->inTenant($organization, fn () => Accompaniment::query()->findOrFail($accompaniment->id))->ended_at);
    }

    #[Test]
    public function ending_today_closes_the_accompaniment_with_the_organizations_date(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 00:30', 'Pacific/Auckland'));
        [$owner, $organization] = $this->personalAccount();
        $organization->forceFill(['timezone' => 'Pacific/Auckland'])->save();
        $organization = $organization->fresh();
        $accompaniment = $this->accompany($organization, $this->unenrolled($organization), $owner, $owner, ['starts_on' => '2026-12-01']);

        $this->actAs($owner, $organization)->post("/acompanhamento/{$accompaniment->ulid}/terminar")->assertRedirect();

        // 00:30 de 10/12 em Auckland é ainda 9/12 em Lisboa/UTC: o fim é o dia LOCAL.
        $this->assertSame('2026-12-10', $this->inTenant($organization, fn () => Accompaniment::query()->findOrFail($accompaniment->id))->ends_on->toDateString());
    }
}
