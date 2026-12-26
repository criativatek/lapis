import { readFileSync } from 'node:fs';
import { grid, photosFile, query, rosterFile, settings } from './support/data';
import {
    expect,
    login,
    signedOut,
    status,
    test,
    visit,
    writeHeaders,
} from './support/fixtures';

/**
 * A revisão de uma importação de alunos é de quem carregou o ficheiro: um colega
 * com acesso à mesma turma recebe 404 em tudo o que usa o endereço dela.
 */
test('um colega da turma não chega à importação de outra pessoa', async ({
    page,
    browser,
}) => {
    const { classUlid } = grid();
    const classPath = `/classes/${classUlid}`;
    const students = () =>
        query('select count(*) as total from students')[0].total;

    await page.goto('/dashboard');
    await visit(page, classPath);
    await page.getByRole('button', { name: 'Importar lista' }).first().click();
    await page.locator('#roster-file').setInputFiles(rosterFile);
    await page.getByRole('button', { name: 'Continuar', exact: true }).click();
    await page.waitForURL(/\/roster-imports\/[0-9a-f-]{36}$/);
    const review = new URL(page.url()).pathname;
    const photo = `${review}/photos/0`;

    await page.locator('#photos-file').setInputFiles(photosFile);
    await page.getByRole('button', { name: 'Adicionar fotos' }).click();
    // Controlo: para quem carregou, a revisão e a fotografia existem.
    // Esperar pela página antes de pedir: um pedido a meio consumiria o «flash».
    await expect(page.locator(`img[src$="${photo}"]`).first()).toBeAttached();
    expect(await status(page, photo)).toBe(200);
    expect(await status(page, review)).toBe(200);
    const before = students();

    const colleague = await browser.newContext({ storageState: signedOut });

    try {
        const other = await colleague.newPage();
        await login(other, settings.colleague);
        const headers = await writeHeaders(colleague);
        const [organization] = query(
            `select organizations.ulid from organizations
               join classes on classes.organization_id = organizations.id
              where classes.ulid = ?`,
            classUlid,
        );
        await other.request.post('/organizations/switch', {
            headers,
            form: { organization: String(organization.ulid) },
        });
        // Controlo: o colega entra na turma, portanto o 404 é da posse e não do acesso.
        expect(await status(other, classPath)).toBe(200);

        expect(await status(other, review), 'pré-visualização').toBe(404);
        expect(await status(other, photo), 'fotografia').toBe(404);
        const attach = await other.request.post(`${review}/photos`, {
            headers: await writeHeaders(colleague),
            multipart: {
                photos: {
                    name: 'fotos.docx',
                    mimeType:
                        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    buffer: readFileSync(photosFile),
                },
                'rows[0][name]': 'Maria Teste',
                'rows[0][include]': '1',
            },
            maxRedirects: 0,
        });
        expect(attach.status(), 'juntar fotografias').toBe(404);
        const writes = await writeHeaders(colleague);
        const confirmation = await other.request.post(`${review}/confirm`, {
            headers: writes,
            data: { rows: [{ name: 'Aluno Intruso', include: true }] },
            maxRedirects: 0,
        });
        expect(confirmation.status(), 'confirmação').toBe(404);
        const discard = await other.request.delete(review, {
            headers: writes,
            maxRedirects: 0,
        });
        expect(discard.status(), 'desistência').toBe(404);
    } finally {
        await colleague.close();
    }

    // Nada mudou para quem carregou.
    expect(students()).toBe(before);
    expect(await status(page, photo)).toBe(200);
});
