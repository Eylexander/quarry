import { http } from '@pterodactyl/sdk';
import { createExtensionTestHost, createTestServer, type ExtensionTestHost, type ExtensionTestHostOptions } from '@pterodactyl/sdk/testing';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import type { ConfigPlace, Content, ContentItem, Plan, PlannedChange, Update } from '../api';
import { textsIn } from '../../../tests/client/texts';
import MinecraftScreen from './MinecraftScreen';

const item = (name: string, change: Partial<ContentItem> = {}): ContentItem => ({
    path: `mods/${name}.jar`,
    name: `${name}.jar`,
    enabled: true,
    size: 1000,
    status: 'known',
    version: '1.0',
    version_id: `${name}-1`,
    needed_by: [],
    project: { id: name, title: name.toUpperCase(), icon: null, url: `https://modrinth.com/project/${name}` },
    ...change,
});
const planned = (name: string, change: Partial<PlannedChange> = {}): PlannedChange => ({
    version_id: `${name}-2`,
    version: '2.0',
    channel: 'release',
    size: 1000,
    project: { id: name, title: name.toUpperCase(), icon: null, url: `https://modrinth.com/project/${name}` },
    replaces: null,
    needed_by: [],
    ...change,
});
const plan = (change: Partial<Plan> = {}): Plan => ({ changes: [planned('sodium')], enable: [], missing: [], conflicts: [], ...change });

let answers: { content: Content; updates: Update[]; plan: Plan; places: ConfigPlace[] };
let post: ReturnType<typeof vi.spyOn>;
let host: ExtensionTestHost;
const originalAdapter = http.defaults.adapter;
const show = (permissions = ['*'], options: ExtensionTestHostOptions = {}) => {
    const server = createTestServer({ owner: permissions.includes('*'), permissions });
    host = createExtensionTestHost({ extensionId: 'quarry', prefix: 'qy', server, ...options });
    host.queryClient.setDefaultOptions({ queries: { retry: false } });
    render(<MinecraftScreen />, { wrapper: host.Wrapper });
    return server.attributes.uuid;
};
/** The last request to an endpoint of Quarry. */
const sent = (path: string) => post.mock.calls.filter(([url]: unknown[]) => String(url).endsWith(`/extensions/quarry${path}`)).at(-1)?.[1];

beforeEach(() => {
    answers = {
        content: {
            platform: { supported: true, software: 'fabric', label: 'Fabric', minecraft: '1.20.1', folder: 'mods', manual: false },
            items: [item('sodium'), item('api', { needed_by: ['SODIUM', 'IRIS'] })],
            sources: ['modrinth'],
            scan: { remaining: 0, error: null },
            change: null,
            pack: null,
            restart: false,
        },
        updates: [],
        plan: plan(),
        places: [],
    };
    vi.spyOn(http, 'get').mockImplementation(async (url) => {
        if (url.endsWith('/texts')) return { data: textsIn('en') };
        if (url.endsWith('/platform')) return { data: answers.content.platform };
        if (url.endsWith('/updates')) return { data: answers.updates };
        if (url.endsWith('/content/config')) return { data: answers.places };
        if (url.endsWith('/browse'))
            return {
                data: {
                    items: [
                        { id: 'iris', title: 'Iris', description: 'Shaders', author: 'coder', downloads: 1_500_000, icon: null, url: 'https://modrinth.com/project/iris' },
                        { id: 'sodium', title: 'Sodium', description: 'Fast', author: 'jelly', downloads: 10, icon: null, url: 'https://modrinth.com/project/sodium' },
                    ],
                    page: 1,
                    per_page: 20,
                    total: 2,
                },
            };
        if (url.endsWith('/versions'))
            return {
                data: [
                    { id: 'sodium-2', version: '2.0', channel: 'release', published: '2026-02-01T00:00:00Z' },
                    { id: 'sodium-1', version: '1.0', channel: 'beta', published: '2026-01-01T00:00:00Z' },
                ],
            };
        return { data: answers.content };
    });
    post = vi.spyOn(http, 'post').mockImplementation(async (url) => ({ data: url.endsWith('/plan') ? answers.plan : {} })) as never;
});
afterEach(() => {
    cleanup();
    host.dispose();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    http.defaults.adapter = originalAdapter;
});

const confirm = async (name: string | RegExp) => {
    const button = await within(await screen.findByRole('dialog')).findByRole('button', { name });
    await waitFor(() => expect((button as HTMLButtonElement).disabled).toBe(false));
    fireEvent.click(button);
};

test('an update is offered, explained and applied', async () => {
    answers.updates = [{ path: 'mods/sodium.jar', version_id: 'sodium-2', version: '2.0' }];
    answers.plan = plan({ changes: [planned('lib', { needed_by: ['SODIUM'] }), planned('sodium', { replaces: '1.0' })] });
    show();

    fireEvent.click(await screen.findByRole('button', { name: 'Update SODIUM to 2.0' }));
    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText('1.0 → 2.0')).toBeTruthy();
    expect(within(dialog).getByText(/Needed by SODIUM/)).toBeTruthy();
    expect(sent('/content/plan')).toEqual({ versions: ['sodium-2'] });

    await confirm('Update and install 1 more');
    await waitFor(() => expect(sent('/content/apply')).toEqual({ versions: ['lib-2', 'sodium-2'], enable: [] }));
});

test('all updates are applied together', async () => {
    answers.updates = [
        { path: 'mods/sodium.jar', version_id: 'sodium-2', version: '2.0' },
        { path: 'mods/api.jar', version_id: 'api-2', version: '2.0' },
    ];
    answers.plan = plan({ changes: [planned('api', { replaces: '1.0' }), planned('sodium', { replaces: '1.0' })] });
    show();

    fireEvent.click(await screen.findByRole('button', { name: 'Update all (2)' }));
    await confirm('Update 2');
    expect(sent('/content/plan')).toEqual({ versions: ['sodium-2', 'api-2'] });
    await waitFor(() => expect(sent('/content/apply')).toEqual({ versions: ['api-2', 'sodium-2'], enable: [] }));
});

test('a mod is found and installed with what it needs', async () => {
    answers.plan = plan({
        changes: [planned('lib', { needed_by: ['IRIS'] }), planned('iris')],
        enable: [{ path: 'mods/off.jar.disabled', title: 'OFF', needed_by: ['IRIS'] }],
        missing: [
            { title: 'Ghost', url: 'https://modrinth.com/project/ghost', blocked: false, needed_by: ['IRIS'] },
            { title: 'Closed', url: 'https://www.curseforge.com/minecraft/mc-mods/closed/files/7', blocked: true, needed_by: ['IRIS'] },
        ],
        conflicts: [{ title: 'IRIS', with: 'OPTIFAB' }],
    });
    show();

    fireEvent.click(await screen.findByRole('tab', { name: 'Browse' }));
    expect(await screen.findByText('Installed', { selector: 'span' })).toBeTruthy();
    fireEvent.click(await screen.findByRole('button', { name: 'Install Iris' }));

    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText('LIB')).toBeTruthy();
    expect(within(dialog).getByText('OFF')).toBeTruthy();
    expect(within(dialog).getByRole('link', { name: 'Ghost, needed by IRIS' })).toBeTruthy();
    expect(within(dialog).getByText('Download these yourself')).toBeTruthy();
    expect(within(dialog).getByRole('link', { name: 'Closed, needed by IRIS' }).getAttribute('href')).toContain('/closed/files/7');
    expect(within(dialog).getByText('IRIS does not work together with OPTIFAB.')).toBeTruthy();
    expect(sent('/content/plan')).toEqual({ project: 'iris' });

    await confirm('Install 2');
    await waitFor(() => expect(sent('/content/apply')).toEqual({ versions: ['lib-2', 'iris-2'], enable: ['mods/off.jar.disabled'] }));
});

test('searching asks for the words and the order', async () => {
    show();
    fireEvent.click(await screen.findByRole('tab', { name: 'Browse' }));
    fireEvent.change(await screen.findByRole('searchbox', { name: 'Search Modrinth' }), { target: { value: 'shaders' } });
    await waitFor(() =>
        expect(vi.mocked(http.get)).toHaveBeenLastCalledWith(expect.stringMatching(/\/browse$/), { params: { query: 'shaders', sort: 'relevance', page: 1 } }),
    );
});

test('a plan that fails is explained and cannot be confirmed', async () => {
    post.mockRejectedValue(new Error('No version for Fabric 1.20.1.'));
    show();
    fireEvent.click(await screen.findByRole('tab', { name: 'Browse' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Install Iris' }));
    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText(/No version for Fabric 1.20.1/)).toBeTruthy();
    expect((within(dialog).getByRole('button', { name: 'Install' }) as HTMLButtonElement).disabled).toBe(true);
});

test('turning off what others need asks first', async () => {
    show();
    fireEvent.click(await screen.findByRole('switch', { name: 'API' }));
    expect((await screen.findByRole('dialog')).textContent).toContain('SODIUM, IRIS');
    expect(sent('/content/toggle')).toBeUndefined();
    await confirm('Turn off');
    await waitFor(() => expect(sent('/content/toggle')).toEqual({ path: 'mods/api.jar', enabled: false }));
});

test('turning off what nothing needs happens at once', async () => {
    show();
    fireEvent.click(await screen.findByRole('switch', { name: 'SODIUM' }));
    await waitFor(() => expect(sent('/content/toggle')).toEqual({ path: 'mods/sodium.jar', enabled: false }));
    expect(screen.queryByRole('dialog')).toBeNull();
});

test('removing always asks and names what needs the mod', async () => {
    show();
    fireEvent.click(await screen.findByRole('button', { name: 'More for API' }));
    fireEvent.click(await screen.findByRole('menuitem', { name: 'Remove' }));
    expect((await screen.findByRole('dialog')).textContent).toContain('SODIUM, IRIS');
    await confirm('Remove');
    await waitFor(() => expect(sent('/content/remove')).toEqual({ path: 'mods/api.jar' }));
});

test('another version can be chosen', async () => {
    answers.content.items[0].version_id = 'sodium-2';
    show();
    fireEvent.click(await screen.findByRole('button', { name: 'More for SODIUM' }));
    fireEvent.click(await screen.findByRole('menuitem', { name: 'Change version' }));
    const dialog = await screen.findByRole('dialog');
    answers.plan = plan({ changes: [planned('sodium', { version: '1.0', replaces: '2.0' })] });
    fireEvent.click(await within(dialog).findByRole('radio', { name: /1\.0.*Jan 1, 2026/ }));
    await waitFor(() => expect(sent('/content/plan')).toEqual({ versions: ['sodium-1'] }));
    expect(await within(dialog).findByRole('button', { name: 'Change version' })).toBeTruthy();
});

test('a running change shows its progress and blocks other changes', async () => {
    answers.content.change = { status: 'running', done: 1, total: 4, current: 'Lithium', percent: 50, stage: null, removes: false, error: null };
    show();
    expect((await screen.findByText(/Lithium/)).textContent).toContain('2 of 4');
    expect(screen.getByRole('progressbar').getAttribute('aria-valuenow')).toBe('38');
    expect(screen.getByRole('switch', { name: 'SODIUM' }).hasAttribute('data-disabled') || (screen.getByRole('switch', { name: 'SODIUM' }) as HTMLButtonElement).disabled).toBe(true);
});

test('while files are identified, they can be turned off but not updated', async () => {
    answers.content.scan.remaining = 2;
    show();
    expect((await screen.findByRole('switch', { name: 'SODIUM' })).hasAttribute('data-disabled')).toBe(false);
    fireEvent.click(screen.getByRole('button', { name: 'More for SODIUM' }));
    expect((await screen.findByRole('menuitem', { name: 'Change version' })).hasAttribute('data-disabled')).toBe(true);
    expect(screen.getByRole('menuitem', { name: 'Remove' }).hasAttribute('data-disabled')).toBe(false);
});

test('a failed change says what happened and can be dismissed', async () => {
    answers.content.change = { status: 'failed', done: 1, total: 4, current: 'Lithium', percent: 0, stage: null, removes: false, error: 'lithium.jar could not be downloaded completely.' };
    const remove = vi.spyOn(http, 'delete').mockResolvedValue({});
    show();
    expect(await screen.findByText(/lithium.jar could not be downloaded completely/)).toBeTruthy();
    expect(screen.getByText(/1 of 4/)).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Dismiss' }));
    await waitFor(() => expect(remove).toHaveBeenCalledWith(expect.stringMatching(/\/content\/change$/)));
});

test('a restart is offered when it is needed', async () => {
    answers.content.restart = true;
    // The panel's own requests do not go through http.post.
    const adapter = vi.fn(async (config) => ({ data: '', status: 204, statusText: '', headers: {}, config }));
    show();
    const button = await screen.findByRole('button', { name: 'Restart' });
    http.defaults.adapter = adapter;
    fireEvent.click(button);
    await waitFor(() => expect(adapter).toHaveBeenCalled());
    expect(adapter.mock.calls[0][0].url).toMatch(/\/power$/);
    expect(adapter.mock.calls[0][0].data).toContain('restart');
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Restart' })).toBeNull());
});

test('who may only look gets nothing to click', async () => {
    answers.updates = [{ path: 'mods/sodium.jar', version_id: 'sodium-2', version: '2.0' }];
    answers.content.restart = true;
    answers.content.items[1].enabled = false;
    show(['ext.quarry.view']);
    expect(await screen.findByText('SODIUM')).toBeTruthy();
    expect(screen.getByText('Off')).toBeTruthy();
    expect(screen.queryByRole('tab')).toBeNull();
    expect(screen.queryByRole('switch')).toBeNull();
    expect(screen.queryByRole('button')).toBeNull();
});

test('a file is uploaded straight to the node', async () => {
    const fetch = vi.fn(async () => new Response('', { status: 200 }));
    vi.stubGlobal('fetch', fetch);
    const get = vi.mocked(http.get).getMockImplementation()!;
    vi.mocked(http.get).mockImplementation(async (url, ...rest) =>
        url.endsWith('/files/upload') ? { data: { attributes: { url: 'https://node.test/upload/file?token=abc' } } } : get(url, ...rest),
    );
    show();

    const input = await screen.findByLabelText('Add a file');
    fireEvent.change(input, { target: { files: [new File(['x'], 'mine.jar')] } });
    await waitFor(() => expect(post).toHaveBeenCalledWith(expect.stringMatching(/\/content\/uploaded$/)));
    const [url, options] = fetch.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe('https://node.test/upload/file?token=abc&directory=%2Fmods');
    expect((options.body as FormData).get('files')).toBeInstanceOf(File);
});

test.each([['sodium.jar'], ['notes.txt']])('%s is not uploaded', async (name) => {
    const fetch = vi.fn();
    vi.stubGlobal('fetch', fetch);
    show();
    fireEvent.change(await screen.findByLabelText('Add a file'), { target: { files: [new File(['x'], name)] } });
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(fetch).not.toHaveBeenCalled();
});

test('CurseForge can be searched when there is a key for it', async () => {
    answers.content.sources = ['modrinth', 'curseforge'];
    answers.content.items.push(item('own', { status: 'unknown', project: null }));
    const get = vi.mocked(http.get).getMockImplementation()!;
    vi.mocked(http.get).mockImplementation(async (url, config) =>
        (config?.params as { source?: string } | undefined)?.source === 'curseforge'
            ? { data: { items: [{ id: 'cf-7', title: 'Closed', description: '', author: 'a', downloads: 1, icon: null, url: 'https://www.curseforge.com/closed', blocked: true }], page: 1, per_page: 20, total: 1 } }
            : get(url, config),
    );
    show();
    expect(await screen.findByText('Not on Modrinth or CurseForge')).toBeTruthy();
    fireEvent.click(await screen.findByRole('tab', { name: 'Browse' }));
    await screen.findByText('Iris');

    const sources = screen.getByRole('combobox', { name: 'Where to search' });
    act(() => sources.focus());
    fireEvent.keyDown(sources, { key: 'ArrowDown' });
    fireEvent.click(await screen.findByRole('option', { name: 'CurseForge' }));
    expect((await screen.findByRole('link', { name: 'Download page of Closed' })).getAttribute('href')).toBe('https://www.curseforge.com/closed');
    expect(screen.queryByRole('button', { name: 'Install Closed' })).toBeNull();
    expect(screen.getByRole('searchbox', { name: 'Search CurseForge' })).toBeTruthy();
});

test('an update that has to be downloaded by hand is a link, and not part of updating all', async () => {
    answers.updates = [
        { path: 'mods/sodium.jar', version_id: 'sodium-2', version: '2.0' },
        { path: 'mods/api.jar', version_id: 'cf-2', version: '3.0', url: 'https://www.curseforge.com/api/files/2' },
    ];
    show();

    expect((await screen.findByRole('link', { name: 'Download API 3.0' })).getAttribute('href')).toBe('https://www.curseforge.com/api/files/2');
    fireEvent.click(screen.getByRole('button', { name: 'Update all (1)' }));
    await waitFor(() => expect(sent('/content/plan')).toEqual({ versions: ['sodium-2'] }));
});

test('the settings of a mod open in the file manager', async () => {
    answers.places = [{ path: 'config/sodium.toml', directory: false }];
    show();
    const { pathname } = host.location();

    fireEvent.click(await screen.findByRole('button', { name: 'Settings of SODIUM' }));
    await waitFor(() => expect(host.location().pathname).toBe(`${pathname}/files/edit`));
    expect(vi.mocked(http.get)).toHaveBeenCalledWith(expect.stringMatching(/\/content\/config$/), { params: { path: 'mods/sodium.jar' } });
});

test('with several places for its settings, the user picks one', async () => {
    answers.places = [
        { path: 'config/sodium', directory: true },
        { path: 'config/sodium.toml', directory: false },
    ];
    show();
    fireEvent.click(await screen.findByRole('button', { name: 'Settings of SODIUM' }));

    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByRole('link', { name: 'config/sodium/' }).getAttribute('href')).toMatch(/\/files#\/config\/sodium$/);
    expect(within(dialog).getByRole('link', { name: 'config/sodium.toml' }).getAttribute('href')).toMatch(/\/files\/edit#\/config\/sodium\.toml$/);
});

test('who may not read files gets no way to settings', async () => {
    show(['ext.quarry.view', 'ext.quarry.content']);
    await screen.findByText('SODIUM');
    expect(screen.queryByRole('button', { name: 'Settings of SODIUM' })).toBeNull();
});

test('only administrators are led to the settings of Quarry', async () => {
    show();
    await screen.findByText('SODIUM');
    expect(screen.queryByRole('link', { name: 'Quarry settings' })).toBeNull();
    cleanup();
    host.dispose();

    const date = new Date(0);
    show(['*'], { user: { uuid: 'a', username: 'admin', email: 'admin@example.test', language: 'en', rootAdmin: true, useTotp: false, createdAt: date, updatedAt: date } });
    expect((await screen.findByRole('link', { name: 'Quarry settings' })).getAttribute('href')).toBe('/panel/extensions');
});
