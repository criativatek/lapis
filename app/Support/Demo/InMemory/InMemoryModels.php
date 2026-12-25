<?php

namespace App\Support\Demo\InMemory;

use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\ItemDomainAllocation;
use App\Models\ProfileVersionDomain;
use App\Models\Scale;
use App\Models\ScaleLevel;
use App\Models\StudentItemScore;
use App\Models\SubjectParticipation;
use Illuminate\Database\Eloquent\Model;

/**
 * Os modelos em memória da turma de demonstração, com os atributos congelados
 * (`FrozenAttributes`): cada um é uma subclasse do modelo real — os serviços
 * da pauta recebem-no como Enrollment, Instrument, ScaleLevel… — cujos valores
 * foram convertidos UMA vez pelos casts desse modelo real.
 *
 * Nada aqui toca na base de dados: não há `save()`, `find()` nem consulta.
 */
final class InMemoryModels
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public static function enrollment(array $raw): Enrollment
    {
        return self::frozen(Enrollment::class, fn (): Model => new class extends Enrollment
        {
            use FrozenAttributes;
        }, $raw);
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    public static function instrument(array $raw): Instrument
    {
        return self::frozen(Instrument::class, fn (): Model => new class extends Instrument
        {
            use FrozenAttributes;
        }, $raw);
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    public static function instrumentItem(array $raw): InstrumentItem
    {
        return self::frozen(InstrumentItem::class, fn (): Model => new class extends InstrumentItem
        {
            use FrozenAttributes;
        }, $raw);
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    public static function itemDomainAllocation(array $raw): ItemDomainAllocation
    {
        return self::frozen(ItemDomainAllocation::class, fn (): Model => new class extends ItemDomainAllocation
        {
            use FrozenAttributes;
        }, $raw);
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    public static function studentItemScore(array $raw): StudentItemScore
    {
        return self::frozen(StudentItemScore::class, fn (): Model => new class extends StudentItemScore
        {
            use FrozenAttributes;
        }, $raw);
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    public static function scale(array $raw): Scale
    {
        return self::frozen(Scale::class, fn (): Model => new class extends Scale
        {
            use FrozenAttributes;
        }, $raw);
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    public static function scaleLevel(array $raw): ScaleLevel
    {
        return self::frozen(ScaleLevel::class, fn (): Model => new class extends ScaleLevel
        {
            use FrozenAttributes;
        }, $raw);
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    public static function profileVersionDomain(array $raw): ProfileVersionDomain
    {
        return self::frozen(ProfileVersionDomain::class, fn (): Model => new class extends ProfileVersionDomain
        {
            use FrozenAttributes;
        }, $raw);
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    public static function domain(array $raw): Domain
    {
        return self::frozen(Domain::class, fn (): Model => new class extends Domain
        {
            use FrozenAttributes;
        }, $raw);
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    public static function subjectParticipation(array $raw): SubjectParticipation
    {
        return self::frozen(SubjectParticipation::class, fn (): Model => new class extends SubjectParticipation
        {
            use FrozenAttributes;
        }, $raw);
    }

    /**
     * Um protótipo congelado e um modelo real de conversão por classe, criados
     * uma vez: cada modelo novo é um `clone` do protótipo (sem voltar a correr o
     * construtor do Eloquent) com os valores que os casts do modelo real deram.
     *
     * @var array<class-string<Model>, array{0: Model, 1: Model}>
     */
    private static array $prototypes = [];

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $modelClass  o modelo real, cujos casts convertem os valores
     * @param  callable(): Model  $frozenClass  cria uma instância da subclasse congelada
     * @param  array<string, mixed>  $raw
     * @return TModel
     */
    private static function frozen(string $modelClass, callable $frozenClass, array $raw): Model
    {
        [$prototype, $casting] = self::$prototypes[$modelClass] ??= [$frozenClass(), new $modelClass];

        $casting->setRawAttributes($raw);
        $values = [];

        foreach (array_keys($raw) as $attribute) {
            $values[$attribute] = $casting->getAttribute($attribute);
        }

        $frozen = clone $prototype;
        $frozen->setRawAttributes($values);

        /** @var TModel */
        return $frozen;
    }
}
