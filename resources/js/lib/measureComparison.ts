/**
 * «Antes e depois» de uma medida (`MeasureDomainComparison`) e o que se mostra ao lado de uma revisão
 * (`MeasureReviewContext`), como o servidor os envia. NADA SE CALCULA AQUI: valores e variações chegam
 * decididos; a interface só os escreve.
 */
export type ComparisonElement = { title: string; applied_on: string; href: string; provisional: boolean };

export type ComparisonFigure = { value: string | null; partial: boolean };

export type ComparisonStudent = {
    enrollment_id: number;
    name: string;
    before: ComparisonFigure;
    after: ComparisonFigure;
    movement: { direction: 'up' | 'flat' | 'down'; points: string } | null;
    note: string | null;
};

export type MeasureComparisonView =
    | { state: 'unavailable'; reason: string; note: string }
    | {
          state: 'ready';
          reason: null;
          /** Nulo = o resultado global. */
          domain: string | null;
          started_on: string;
          before: { elements: ComparisonElement[] };
          after: { elements: ComparisonElement[] };
          students: ComparisonStudent[];
          total_students: number;
          with_both: number;
          only_before: number;
          only_after: number;
          without: number;
          movements: { up: number; flat: number; down: number } | null;
          notices: { code: string; text: string }[];
          note: string;
      };

export type ReviewContextView = {
    comparison: MeasureComparisonView | null;
    exceptions: { element: string; applied_on: string; name: string; outcome_label: string; note: string | null }[];
    sessions: {
        occurs_on: string;
        modality_label: string | null;
        status_label: string;
        professional: string | null;
        students: { name: string | null; presence_label: string; appraisal_label: string | null }[];
    }[];
};
