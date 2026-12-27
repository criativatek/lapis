/**
 * Os anos de escolaridade são texto livre. Só se igualam as grafias de um número
 * de ano («7», «7º», «7.º», «7.°», com ou sem «ano»), como em GuardProfileAssociation.
 */
export function comparableGradeLevel(level: string): string {
    return level.trim().replace(/^(\d+)\s*\.?\s*[º°]?(\s*ano)?$/i, '$1');
}

/** Para as frases que já dizem «ano»: «7.º ano» fica «7.º». */
export function withoutYearWord(level: string): string {
    return level.trim().replace(/\s+ano$/i, '');
}
