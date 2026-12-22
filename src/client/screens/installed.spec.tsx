import { http } from '@pterodactyl/sdk';
import { createExtensionTestHost, createTestServer, type ExtensionTestHost } from '@pterodactyl/sdk/testing';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import type { Content, ContentItem } from '../api';
import { textsIn } from '../../../tests/client/texts';
import MinecraftScreen from './MinecraftScreen';

const lithium: ContentItem = {
    path: 'mods/lithium.jar',
    name: 'lithium.jar',
    enabled: true,
    size: 700_000,
    status: 'known',
    version: '0.11.2',
    version_id: 'lithium-1',
    needed_by: [],
    project: { id: 'gvQqBUqZ', title: 'Lithium', icon: null, url: 'https://modrinth.com/project/gvQqBUqZ' },
};
const own: ContentItem = { ...lithium, path: 'mods/own.jar.disabled', name: 'own.jar', enabled: false, status: 'unknown', version: null, version_id: null, project: null };

const content = (change: Partial<Content> = {}): Content => ({
    platform: { supported: true, software: 'fabric', label: 'Fabric', minecraft: '1.20.1', folder: 'mods', manual: false },
    items: [lithium, own],
    sources: ['modrinth'],
    scan: { remaining: 0, error: null },
    change: null,
    pack: null,
    restart: false,
    ...change,
});

const server = createTestServer({ owner: true, permissions: ['*'] });
let host: ExtensionTestHost;
const show = (answer: Content | Error) => {
    const get = vi.spyOn(http, 'get');
    get.mockImplementation(async (url) => {
        if (url.endsWith('/texts')) return { data: textsIn('en') };
        if (url.endsWith('/platform')) return { data: answer instanceof Error ? content().platform : answer.platform };
        if (answer instanceof Error) throw answer;
        return { data: url.endsWith('/updates') ? [] : answer };
    });
    render(<MinecraftScreen />, { wrapper: host.Wrapper });
    return get;
};

beforeEach(() => {
    host = createExtensionTestHost({ extensionId: 'quarry', prefix: 'qy', server });
    host.queryClient.setDefaultOptions({ queries: { retry: false } });
});
afterEach(() => {
    cleanup();
    host.dispose();
    vi.restoreAllMocks();
});

test('lists known, unknown and disabled files', async () => {
    const get = show(content());

    expect((await screen.findByRole('link', { name: 'Lithium' })).getAttribute('href')).toBe('https://modrinth.com/project/gvQqBUqZ');
    expect(get).toHaveBeenCalledWith(`/api/client/servers/${server.attributes.uuid}/extensions/quarry/content`);
    expect(screen.getByText('0.11.2 · lithium.jar')).toBeTruthy();
    expect(screen.getByText('own.jar')).toBeTruthy();
    expect(screen.getByText('Not on Modrinth')).toBeTruthy();
    expect(screen.getByRole('switch', { name: 'own.jar' }).getAttribute('aria-checked')).toBe('false');
    expect(screen.getByText('2 mods · Fabric 1.20.1')).toBeTruthy();
});

test('filters by title and file name', async () => {
    show(content());
    const filter = await screen.findByRole('searchbox', { name: 'Filter installed mods' });

    fireEvent.change(filter, { target: { value: 'LITH' } });
    expect(screen.queryByText('own.jar')).toBeNull();

    fireEvent.change(filter, { target: { value: 'nothing' } });
    expect(screen.getByText('No installed mod matches “nothing”.')).toBeTruthy();
});

test('says plugins on a plugin server and explains an empty list', async () => {
    show(content({ items: [], platform: { ...content().platform, software: 'paper', label: 'Paper', folder: 'plugins' } }));

    expect(await screen.findByText('No plugins installed')).toBeTruthy();
    expect(screen.queryByRole('searchbox')).toBeNull();
});

test('shows scan progress', async () => {
    show(content({ scan: { remaining: 3, error: null } }));

    expect((await screen.findByRole('status')).textContent).toContain('Identifying 3 files');
});

test('a failed scan can be retried', async () => {
    show(content({ scan: { remaining: 1, error: 'source' } }));
    const post = vi.spyOn(http, 'post').mockResolvedValue({});

    fireEvent.click(await screen.findByRole('button', { name: 'Try again' }));
    await waitFor(() => expect(post).toHaveBeenCalledWith(expect.stringMatching(/\/extensions\/quarry\/content\/scan$/)));
});

test('a failed request is shown and can be retried', async () => {
    const get = show(new Error('The node is offline.'));
    const retry = await screen.findByRole('button', { name: 'Try again' });
    expect(screen.getByText('Could not list the installed files')).toBeTruthy();

    get.mockImplementation(async (url) => ({ data: url.endsWith('/updates') ? [] : content() }));
    fireEvent.click(retry);
    expect(await screen.findByText('Lithium')).toBeTruthy();
});

test('asks for the version when nothing else knows it', async () => {
    show(content({ platform: { ...content().platform, minecraft: null } }));
    const put = vi.spyOn(http, 'put').mockResolvedValue({});

    fireEvent.change(await screen.findByRole('textbox', { name: 'Minecraft version' }), { target: { value: ' 1.21.4 ' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    await waitFor(() => expect(put).toHaveBeenCalledWith(expect.stringMatching(/\/extensions\/quarry\/platform$/), { minecraft: '1.21.4' }));
});
