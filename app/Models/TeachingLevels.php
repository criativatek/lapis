<?php

namespace App\Models;

/**
 * Os níveis em que a pessoa diz que leciona. Preferência de interface: o regime é do ano
 * letivo (`EducationLevel`) e o acesso é da capacidade da organização.
 */
enum TeachingLevels: string
{
    case School = 'school';
    case Higher = 'higher';
    case Both = 'both';

    public function includesHigher(): bool
    {
        return $this !== self::School;
    }
}
