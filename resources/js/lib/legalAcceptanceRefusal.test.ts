// @vitest-environment jsdom
import { describe, expect, it, vi } from 'vitest';

const error = vi.hoisted(() => vi.fn());
vi.mock('vue-sonner', () => ({ toast: { error } }));

import {
    announceLegalAcceptanceRefusal,
    readLegalAcceptanceRefusal,
} from './legalAcceptanceRefusal';

function response(status: number, body: unknown): Response {
    return new Response(JSON.stringify(body), { status });
}

describe('legalAcceptanceRefusal', () => {
    it('lê a recusa por condições por aceitar e mostra a mensagem do servidor com a ligação', async () => {
        const refusal = await readLegalAcceptanceRefusal(
            response(403, {
                reason: 'legal_acceptance',
                message:
                    'Para criar ou alterar informação, aceite primeiro as condições de utilização atualizadas.',
                action: {
                    label: 'Rever e aceitar',
                    href: '/condicoes-de-utilizacao/atualizacao',
                },
            }),
        );

        expect(refusal).toEqual({
            message:
                'Para criar ou alterar informação, aceite primeiro as condições de utilização atualizadas.',
            action: {
                label: 'Rever e aceitar',
                href: '/condicoes-de-utilizacao/atualizacao',
            },
        });

        announceLegalAcceptanceRefusal(refusal!);
        expect(error).toHaveBeenCalledWith(
            refusal!.message,
            expect.objectContaining({ id: 'legal-acceptance-refusal' }),
        );
    });

    it('ignora as outras recusas', async () => {
        expect(
            await readLegalAcceptanceRefusal(
                response(403, { message: 'Sem permissão.' }),
            ),
        ).toBeNull();
        expect(
            await readLegalAcceptanceRefusal(
                response(422, { reason: 'legal_acceptance', message: 'x' }),
            ),
        ).toBeNull();
    });
});
