import { http } from '@pterodactyl/sdk';
import { createExtensionTestHost, createTestServer, type ExtensionTestHost } from '@pterodactyl/sdk/testing';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import type { Content, PackChanges, PackPlan, PackRemoval, PackVersion } from '../api';
import { textsIn } from '../../../tests/client/texts';
import MinecraftScreen from './MinecraftScreen';

const project = { id: 'pack', title: 'Better Things', icon: null, url: 'https://modrinth.com/project/pack' };
const version = (id: string, change: Partial<PackVersion> = {}): PackVersion => ({ id, version: id, channel: 'release', published: '2026-01-01T00:00:00Z', minecraft: ['1.20.1'], fits: true, ...change });
const changes = (change: Partial<PackChanges> = {}): PackChanges => ({
    mismatch: null, added: ['Lithium', 'Terralith'], replaced: [], removed: [], overwritten: [], kept: [], others: [], config_files: 12, choices: [],
    download_size: 5000, old_loader: null, stopped: true, backup: true, fingerprint: 'print', ...change,
});

let content: Content;
let versions: PackVersion[];
let plan: PackPlan;
let removal: PackRemoval;
let post: ReturnType<typeof vi.spyOn>;
let host: ExtensionTestHost;
const show = () => {
    host = createExtensionTestHost({ extensionId: 'quarry', prefix: 'qy', server: createTestServer({ owner: true, permissions: ['*'] }) });
    host.queryClient.setDefaultOptions({ queries: { retry: false } });
    render(<MinecraftScreen />, { wrapper: host.Wrapper });
};
const openDialog = async () => {
    show();
    fireEvent.click(await screen.findByRole('tab', { name: 'Modpacks' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Install Better Things' }));
    return within(await screen.findByRole('dialog'));
};
type Dialog = Awaited<ReturnType<typeof openDialog>>;
const button = (dialog: Dialog, name = 'Install') => dialog.getByRole<HTMLButtonElement>('button', { name });
const sent = (path: string) => post.mock.calls.filter(([url]: unknown[]) => String(url).endsWith(path)).map(([, body]: unknown[]) => body);

beforeEach(() => {
    content = {
        platform: { supported: true, software: 'fabric', label: 'Fabric', minecraft: '1.20.1', folder: 'mods', manual: false },
        items: [], sources: ['modrinth'], scan: { remaining: 0, error: null }, change: null, pack: null, restart: false,
    };
    versions = [version('3.0', { minecraft: ['1.21.1'], fits: false }), version('2.0'), version('1.0')];
    plan = changes();
    vi.spyOn(http, 'get').mockImplementation(async (url) => {
        if (url.endsWith('/texts')) return { data: textsIn('en') };
        if (url.endsWith('/platform')) return { data: content.platform };
        if (url.endsWith('/content')) return { data: content };
        if (url.endsWith('/versions')) return { data: versions };
        if (url.endsWith('/packs')) return { data: { items: [{ ...project, description: 'Things', author: 'me', downloads: 5 }], page: 1, per_page: 20, total: 1 } };
        return { data: [] };
    });
    post = vi.spyOn(http, 'post').mockImplementation(async (url) => ({ data: url.endsWith('/packs/plan') ? plan : url.endsWith('/packs/removal/plan') ? removal : {} })) as never;
});
afterEach(() => {
    cleanup();
    host.dispose();
    vi.restoreAllMocks();
});

test('the newest version for this server is offered, with everything it changes', async () => {
    plan = changes({ replaced: ['Sodium'], removed: ['Old mod'], overwritten: ['config/a.toml'], kept: ['server.properties'], others: [{ path: 'mods/mine.jar', title: 'Mine', kept: true }] });
    const dialog = await openDialog();
    expect(await dialog.findByText('2 added')).toBeTruthy();
    for (const text of ['Terralith', '1 replaced by the version in the modpack', '1 removed', 'config/a.toml', 'server.properties', 'Not in this modpack (1)', 'A backup is made before anything is changed.'])
        expect(dialog.getByText(text)).toBeTruthy();
    expect(sent('/packs/plan')).toEqual([{ version: '2.0', choices: null, keep: null }]);

    fireEvent.click(button(dialog));
    await waitFor(() => expect(sent('/packs/apply')).toEqual([{ version: '2.0', choices: null, keep: null, fingerprint: 'print', without_backup: false }]));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
});

test('versions for this server come first', async () => {
    const dialog = await openDialog();
    await dialog.findByText('2 added');
    expect(dialog.getAllByRole('radio').map((radio) => radio.closest('label')!.textContent!.slice(0, 3))).toEqual(['2.0', '1.0', '3.0']);
});

test('a version that is installed already asks for nothing', async () => {
    content.pack = { version_id: '2.0', version: '2.0', project };
    plan = changes({ added: [], config_files: 0, backup: false, stopped: false });
    show();
    fireEvent.click(await screen.findByRole('tab', { name: 'Modpacks' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Change version' }));
    const dialog = within(await screen.findByRole('dialog'));
    expect(await dialog.findByText('This version is already installed.')).toBeTruthy();
    expect(dialog.queryByText('There is no room for a backup')).toBeNull();
    expect(dialog.queryByText('The server has to be stopped for this.')).toBeNull();
    expect(button(dialog, 'Change version').disabled).toBe(true);
});

test('the search can include packs for other versions', async () => {
    show();
    fireEvent.click(await screen.findByRole('tab', { name: 'Modpacks' }));
    await screen.findByText('Better Things');
    fireEvent.click(screen.getByRole('switch', { name: 'Only for 1.20.1' }));
    await waitFor(() => expect(vi.mocked(http.get)).toHaveBeenLastCalledWith(expect.stringMatching(/\/packs$/), { params: { query: '', sort: 'relevance', page: 1, all: 1 } }));
});

test('a pack for another version says what to set and cannot be installed', async () => {
    versions = [versions[0]!];
    plan = { mismatch: { minecraft: '1.21.1', loader: 'fabric', loader_version: '0.19.5', supported: true, variables: [{ name: 'Minecraft Version', value: '1.21.1' }] } };
    const dialog = await openDialog();
    expect(await dialog.findByText('This needs Minecraft 1.21.1 with Fabric 0.19.5')).toBeTruthy();
    expect(dialog.getByText('Minecraft Version')).toBeTruthy();
    expect(button(dialog).disabled).toBe(true);
});

test('mods that were left out can be added', async () => {
    plan = changes({ choices: [{ path: 'mods/sodium.jar', title: 'Sodium', reason: 'client', size: 10, chosen: false }, { path: 'mods/map.jar', title: 'Map', reason: 'optional', size: 10, chosen: true }] });
    const dialog = await openDialog();
    const box = await dialog.findByRole('checkbox', { name: 'Sodium', hidden: true });
    plan = changes({ fingerprint: 'other' });
    fireEvent.click(box);
    await waitFor(() => expect(sent('/packs/plan').at(-1)).toEqual({ version: '2.0', choices: ['mods/map.jar', 'mods/sodium.jar'], keep: null }));
    await waitFor(() => expect(button(dialog).disabled).toBe(false));
    fireEvent.click(button(dialog));
    await waitFor(() => expect(sent('/packs/apply')).toEqual([{ version: '2.0', choices: ['mods/map.jar', 'mods/sodium.jar'], keep: null, fingerprint: 'other', without_backup: false }]));
});

test('mods that are not in the pack can be kept', async () => {
    plan = changes({ others: [{ path: 'mods/a.jar', title: 'A', kept: false }, { path: 'mods/b.jar', title: 'B', kept: false }] });
    const dialog = await openDialog();
    expect(await dialog.findByText('Not in this modpack (2), 2 turned off')).toBeTruthy();
    fireEvent.click(dialog.getByRole('checkbox', { name: 'Keep B' }));
    await waitFor(() => expect(sent('/packs/plan').at(-1)).toEqual({ version: '2.0', choices: null, keep: ['mods/b.jar'] }));
    await waitFor(() => expect(button(dialog).disabled).toBe(false));
    fireEvent.click(button(dialog, 'Keep all'));
    await waitFor(() => expect(sent('/packs/plan').at(-1)).toEqual({ version: '2.0', choices: null, keep: ['mods/a.jar', 'mods/b.jar'] }));
    await waitFor(() => expect(button(dialog).disabled).toBe(false));
    fireEvent.click(button(dialog));
    await waitFor(() => expect(sent('/packs/apply')).toEqual([expect.objectContaining({ keep: ['mods/a.jar', 'mods/b.jar'] })]));
});

test('without room for a backup the user has to agree', async () => {
    plan = changes({ backup: false });
    const dialog = await openDialog();
    const box = await dialog.findByRole('checkbox', { name: 'Go on without a backup' });
    expect(button(dialog).disabled).toBe(true);
    fireEvent.click(box);
    fireEvent.click(button(dialog));
    await waitFor(() => expect(sent('/packs/apply')).toEqual([{ version: '2.0', choices: null, keep: null, fingerprint: 'print', without_backup: true }]));
});

test('a running server has to be stopped first', async () => {
    plan = changes({ stopped: false });
    const dialog = await openDialog();
    expect(await dialog.findByText('The server has to be stopped for this.')).toBeTruthy();
    expect(button(dialog).disabled).toBe(true);
    expect(button(dialog, 'Stop')).toBeTruthy();
});

test('a refused installation is explained and looked at again', async () => {
    const dialog = await openDialog();
    await dialog.findByText('2 added');
    post.mockImplementation(async (url: string) => {
        if (url.endsWith('/packs/apply')) throw Object.assign(new Error(), { isAxiosError: true, response: { status: 409, data: { errors: [{ detail: 'The files changed.' }] } } });
        return { data: changes({ added: ['Only this'], fingerprint: 'new' }) };
    });
    fireEvent.click(button(dialog));
    expect(await dialog.findByText('The files changed.')).toBeTruthy();
    expect(await dialog.findByText('1 added')).toBeTruthy();
});

test('the installed pack is shown and can be changed', async () => {
    content.pack = { version_id: '1.0', version: '1.0', project };
    show();
    fireEvent.click(await screen.findByRole('tab', { name: 'Modpacks' }));
    expect(await screen.findByText('1.0 is installed')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Change version' }));
    expect(await screen.findByRole('dialog', { name: 'Change version of Better Things' })).toBeTruthy();
});

test('the installed pack can be removed, after a look at what goes and what stays', async () => {
    content.pack = { version_id: '1.0', version: '1.0', project };
    removal = { project, version: '1.0', removed: ['Lithium', 'config/a.toml'], kept: ['config/b.toml'], needed: ['Fabric API'], stopped: true, backup: true, fingerprint: 'gone' };
    show();
    fireEvent.click(await screen.findByRole('tab', { name: 'Modpacks' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Remove Better Things' }));
    const dialog = within(await screen.findByRole('dialog', { name: 'Remove Better Things?' }));
    for (const text of ['2 removed', 'config/a.toml', 'config/b.toml', 'Fabric API', 'A backup is made before anything is changed.']) expect(await dialog.findByText(text)).toBeTruthy();
    expect(sent('/packs/removal')).toEqual([]);
    fireEvent.click(button(dialog, 'Remove'));
    await waitFor(() => expect(sent('/packs/removal')).toEqual([{ fingerprint: 'gone', without_backup: false }]));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
});

test('a pack is not removed while the server runs, or without a backup nobody agreed to', async () => {
    content.pack = { version_id: '1.0', version: '1.0', project };
    removal = { project, version: '1.0', removed: ['Lithium'], kept: [], needed: [], stopped: false, backup: false, fingerprint: 'gone' };
    show();
    fireEvent.click(await screen.findByRole('tab', { name: 'Modpacks' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Remove Better Things' }));
    const dialog = within(await screen.findByRole('dialog'));
    expect(await dialog.findByText('The server has to be stopped for this.')).toBeTruthy();
    fireEvent.click(dialog.getByRole('checkbox', { name: 'Go on without a backup' }));
    expect(button(dialog, 'Remove').disabled).toBe(true);
});

test('a removal is not called an installation', async () => {
    content.change = { status: 'running', done: 0, total: 1, current: 'Better Things 2.0', percent: 0, stage: 'Removing the files', removes: true, error: null };
    show();
    expect((await screen.findByText(/Better Things 2\.0/)).textContent).toBe('Removing Better Things 2.0 (Removing the files). You can leave this page.');
    cleanup();
    host.dispose();
    content.change = { ...content.change, status: 'failed', error: 'It broke.' };
    show();
    expect(await screen.findByText('Better Things 2.0 was not removed')).toBeTruthy();
});

test('progress says what is being done, and a failure can be tried again', async () => {
    content.change = { status: 'running', done: 0, total: 1, current: 'Better Things 2.0', percent: 40, stage: 'Downloading file 3 of 9', removes: false, error: null };
    show();
    expect((await screen.findByText(/Better Things 2\.0/)).textContent).toContain('Downloading file 3 of 9');
    expect(screen.getByRole('progressbar').getAttribute('aria-valuenow')).toBe('40');
    cleanup();
    host.dispose();

    content.change = { ...content.change, status: 'failed', error: 'It broke. The old files were put back.' };
    show();
    expect(await screen.findByText(/The old files were put back/)).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
    await waitFor(() => expect(sent('/content/change/retry')).toHaveLength(1));
});

test('a server with plugins has no modpacks', async () => {
    content.platform = { ...content.platform, software: 'paper', label: 'Paper', folder: 'plugins' };
    show();
    expect(await screen.findByRole('tab', { name: 'Browse' })).toBeTruthy();
    expect(screen.queryByRole('tab', { name: 'Modpacks' })).toBeNull();
});
