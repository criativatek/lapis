<?php

namespace App\Models;

/**
 * O tipo de material de uma partilha nomeada entre colegas (MaterialShare). Lista FECHADA: cada
 * tipo novo é uma decisão sobre o que pode viajar entre colegas, e alarga também o CHECK da
 * tabela `material_shares`.
 */
enum SharedMaterialType: string
{
    /** Um elemento de avaliação: só a estrutura (questões, cotações, domínios, critérios). */
    case Instrument = 'instrument';
}
