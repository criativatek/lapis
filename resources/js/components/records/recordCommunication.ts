/**
 * «Preparar comunicação» — the JSON of `GET /records/{record}/comunicacao`
 * (RecordCommunicationController). A draft to copy: never stored, never sent.
 */
export type RecordCommunicationRecipientKey = 'guardian' | 'class_director' | 'other';

export type RecordCommunicationRecipient = {
    key: RecordCommunicationRecipientKey;
    label: string;
    text: string;
};

export type RecordCommunicationDraft = {
    recipients: RecordCommunicationRecipient[];
    has_description: boolean;
    /** The teacher's own description, for consultation — never inserted unless asked. */
    description: string | null;
    /** A kind whose content is only the description, and it was not included. */
    needs_description: boolean;
    /** False for a whole-class record: there is then no draft for families. */
    individual: boolean;
};

export function recordCommunicationUrl(recordUlid: string, includeDescription: boolean): string {
    return `/records/${encodeURIComponent(recordUlid)}/comunicacao${includeDescription ? '?include_description=1' : ''}`;
}
