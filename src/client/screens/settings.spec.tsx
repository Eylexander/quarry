import { http } from '@pterodactyl/sdk';
import { createExtensionTestHost, createTestServer, type ExtensionTestHost } from '@pterodactyl/sdk/testing';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import type { Content, Players, Setting, Settings } from '../api';
import { textsIn } from '../../../tests/client/texts';
import MinecraftScreen from './MinecraftScreen';

const setting = (key: string, type: Setting['type'], value: string, change: Partial<Setting> = {}): Setting => ({
    key, type, value, label: key, help: null, managed: false, options: [], min: null, max: null, ...change,
});
const settings = (change: Partial<Settings> = {}): Settings => ({
    exists: true,
    restart: false,
    groups: [
        {
            id: 'general',
            fields: [
                setting('motd', 'motd', 'Hello', { label: 'Message', help: 'Up to two lines.' }),
                setting('max-players', 'number', '20', { label: 'Most players', min: 0, max: 1000 }),
                setting('pvp', 'switch', 'true', { label: 'PvP' }),
                setting('server-port', 'text', '25565', { label: 'Port', managed: true }),
            ],
        },
        { id: 'world', fields: [] },
        { id: 'players', fields: [setting('white-list', 'switch', 'false', { label: 'Use the whitelist' })] },
        { id: 'advanced', fields: [setting('odd-key', 'text', 'x'), setting('rcon.password', 'secret', 'hunter2', { label: 'Password' })] },
    ],
    ...change,
});
const players = (): Players => ({
    whitelist_on: false,
    lists: { whitelist: [{ name: 'jeb_', reason: null }], operators: [], bans: [{ name: 'Griefer', reason: 'lava' }], 'ip-bans': null },
});

let answer: Settings;
let put: ReturnType<typeof vi.spyOn>;
let host: ExtensionTestHost;
const originalAdapter = http.defaults.adapter;
const platform = { supported: true, software: 'paper', label: 'Paper', minecraft: '1.21.11', folder: 'plugins', manual: false } as const;
const content: Content = { platform, items: [], sources: ['modrinth'], scan: { remaining: 0, error: null }, change: null, pack: null, restart: false };
const show = async (permissions = ['ext.quarry.settings', 'control.restart']) => {
    host = createExtensionTestHost({ extensionId: 'quarry', prefix: 'qy', server: createTestServer({ owner: permissions.includes('*'), permissions }) });
    host.queryClient.setDefaultOptions({ queries: { retry: false } });
    render(<MinecraftScreen />, { wrapper: host.Wrapper });
    await waitFor(() => expect(screen.queryByLabelText('Message') ?? screen.queryByText('No plugins installed') ?? screen.queryByRole('alert') ?? screen.queryByText(/has not started/)).toBeTruthy());
};
const field = (name: string) => screen.getByLabelText<HTMLInputElement>(name);
const type = (name: string, value: string) => fireEvent.change(field(name), { target: { value } });
const click = (name: string | RegExp) => fireEvent.click(screen.getByRole('button', { name }));
const openTab = (name: string) => fireEvent.click(screen.getByRole('tab', { name }));
const saved = () => (put.mock.calls.at(-1)?.[1] as { changes: unknown } | undefined)?.changes;
const conflict = (value: string) =>
    Object.assign(new Error(), { isAxiosError: true, response: { status: 409, data: { errors: [{ detail: 'Changed elsewhere.' }], conflicts: [{ key: 'motd', value }] } } });

beforeEach(() => {
    answer = settings();
    vi.spyOn(http, 'get').mockImplementation(async (url) => {
        if (url.endsWith('/texts')) return { data: textsIn('en') };
        if (url.endsWith('/platform')) return { data: platform };
        if (url.endsWith('/content')) return { data: content };
        if (url.endsWith('/updates')) return { data: [] };
        return { data: url.endsWith('/players') ? players() : answer };
    });
    put = vi.spyOn(http, 'put').mockImplementation(async () => ({ data: answer })) as never;
});
afterEach(() => {
    cleanup();
    host.dispose();
    vi.restoreAllMocks();
    http.defaults.adapter = originalAdapter;
});

test('shows each setting with its explanation, and what the panel sets as read-only', async () => {
    await show();
    expect(field('Message').value).toBe('Hello');
    expect(screen.getByText('Up to two lines.')).toBeTruthy();
    expect(field('Port').disabled).toBe(true);
    expect(screen.getByText(/Set by the panel/)).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Save' })).toBeNull();
    openTab('Advanced');
    expect(field('odd-key').value).toBe('x');
    expect(field('Password').type).toBe('password');
});

test('shows a password only when asked, and lets it be changed', async () => {
    await show();
    openTab('Advanced');
    click('Show Password');
    expect(field('Password').type).toBe('text');
    type('Password', 'swordfish');
    click('Hide Password');
    expect(field('Password').type).toBe('password');
    click('Save');
    await waitFor(() => expect(saved()).toEqual([{ key: 'rcon.password', from: 'hunter2', to: 'swordfish' }]));
});

test('saves only what was changed, across tabs', async () => {
    await show();
    type('Message', ' Hi ');
    fireEvent.click(screen.getByRole('switch', { name: 'PvP' }));
    openTab('Advanced');
    type('odd-key', '');
    expect(screen.getByText('3 unsaved changes')).toBeTruthy();
    click('Save');
    await waitFor(() => expect(saved()).toEqual([
        { key: 'motd', from: 'Hello', to: ' Hi ' },
        { key: 'pvp', from: 'true', to: 'false' },
        { key: 'odd-key', from: 'x', to: '' },
    ]));
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Save' })).toBeNull());
});

test('a value that is put back is no change, and all can be discarded', async () => {
    await show();
    type('Message', 'Hi');
    type('Message', 'Hello');
    expect(screen.queryByRole('button', { name: 'Save' })).toBeNull();
    type('Message', 'Hi');
    click('Discard');
    expect(field('Message').value).toBe('Hello');
});

test('numbers are edited as numbers', async () => {
    await show();
    type('Most players', '30');
    fireEvent.blur(field('Most players'));
    click('Save');
    await waitFor(() => expect(saved()).toEqual([{ key: 'max-players', from: '20', to: '30' }]));
});

test('what the user saw is sent, even if the page has loaded a newer value since', async () => {
    await show();
    type('Message', 'Mine');
    answer = settings();
    answer.groups[0]!.fields[0]!.value = 'Theirs';
    await host.queryClient.invalidateQueries();
    expect(field('Message').value).toBe('Mine');
    click('Save');
    await waitFor(() => expect(saved()).toEqual([{ key: 'motd', from: 'Hello', to: 'Mine' }]));
});

test('asks before overwriting an edit made elsewhere', async () => {
    await show();
    type('Message', 'Mine');
    put.mockRejectedValueOnce(conflict('Theirs') as never);
    click('Save');
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByText('Theirs')).toBeTruthy();
    expect(within(dialog).getByText('Mine')).toBeTruthy();
    fireEvent.click(within(dialog).getByRole('button', { name: 'Use mine' }));
    await waitFor(() => expect(saved()).toEqual([{ key: 'motd', from: 'Theirs', to: 'Mine' }]));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
});

test('can keep the edit made elsewhere and still save the rest', async () => {
    await show();
    type('Message', 'Mine');
    fireEvent.click(screen.getByRole('switch', { name: 'PvP' }));
    put.mockRejectedValueOnce(conflict('Theirs') as never);
    click('Save');
    answer = settings();
    answer.groups[0]!.fields[0]!.value = 'Theirs';
    fireEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Keep theirs' }));
    await waitFor(() => expect(field('Message').value).toBe('Theirs'));
    expect(screen.getByText('1 unsaved change')).toBeTruthy();
});

test('a refused value is explained and stays in the form', async () => {
    await show();
    type('Message', 'Mine');
    put.mockRejectedValueOnce(Object.assign(new Error(), { isAxiosError: true, response: { status: 422, data: { errors: [{ detail: 'Message is too long.' }] } } }) as never);
    click('Save');
    expect(await screen.findByText('Message is too long.')).toBeTruthy();
    expect(field('Message').value).toBe('Mine');
});

test('offers a restart, and offers it again after the next change', async () => {
    answer = settings({ restart: true });
    await show();
    const power = vi.fn(async (config) => ({ data: '', status: 204, statusText: '', headers: {}, config }));
    http.defaults.adapter = power as never;
    click('Restart');
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Restart' })).toBeNull());
    expect(power).toHaveBeenCalledOnce();
    type('Message', 'Mine');
    click('Save');
    expect(await screen.findByRole('button', { name: 'Restart' })).toBeTruthy();
});

test('mods and settings share one page, and edits survive a look at the mods', async () => {
    await show(['*']);
    expect(screen.getAllByRole('tab').map((tab) => tab.textContent)).toEqual(['Installed', 'Browse', 'General', 'World', 'Players', 'Advanced']);
    openTab('General');
    await screen.findByLabelText('Message');
    type('Message', 'Mine');
    openTab('Installed');
    expect(screen.getByText('No plugins installed')).toBeTruthy();
    openTab('General');
    expect(field('Message').value).toBe('Mine');
});

test('who may only change settings sees no mods, and Quarry does not ask for them', async () => {
    await show();
    expect(screen.getAllByRole('tab').map((tab) => tab.textContent)).toEqual(['General', 'World', 'Players', 'Advanced']);
    expect(vi.mocked(http.get).mock.calls.some(([url]) => url.endsWith('/content'))).toBe(false);
});

test('says what to do on a server that never started', async () => {
    answer = settings({ exists: false, groups: [] });
    await show();
    expect(screen.getByText(/Start it once/)).toBeTruthy();
});

test('a failure can be tried again', async () => {
    const get = vi.mocked(http.get).getMockImplementation()!;
    let failed = false;
    vi.mocked(http.get).mockImplementation(async (url, ...rest) => {
        if (failed || !url.endsWith('/settings')) return get(url, ...rest);
        failed = true;
        throw new Error('No answer.');
    });
    await show();
    click('Try again');
    expect(await screen.findByLabelText('Message')).toBeTruthy();
});

test('players are added to and removed from the lists', async () => {
    const post = vi.spyOn(http, 'post').mockResolvedValue({ data: { ...players(), lists: { ...players().lists, operators: [{ name: 'Notch', reason: null }] } } });
    const remove = vi.spyOn(http, 'delete').mockResolvedValue({ data: players() });
    await show();
    openTab('Players');
    const list = async (name: string) => within(await screen.findByRole('region', { name }));

    expect((await list('Whitelist')).getByText(/The whitelist is off/)).toBeTruthy();
    expect((await list('Banned players')).getByText('lava')).toBeTruthy();
    expect((await list('Banned addresses')).getByText(/banned-ips.json is damaged/)).toBeTruthy();

    const operators = await list('Operators');
    fireEvent.change(operators.getByLabelText('Player name'), { target: { value: ' Notch ' } });
    fireEvent.click(operators.getByRole('button', { name: 'Add' }));
    expect(await operators.findByText('Notch')).toBeTruthy();
    expect(post.mock.calls[0]?.[0]).toMatch(/\/players\/operators$/);
    expect(post.mock.calls[0]?.[1]).toEqual({ name: 'Notch' });

    const bans = await list('Banned players');
    fireEvent.change(bans.getByLabelText('Player name'), { target: { value: 'Bad' } });
    fireEvent.change(bans.getByLabelText('Reason (optional)'), { target: { value: 'spam' } });
    fireEvent.click(bans.getByRole('button', { name: 'Ban' }));
    await waitFor(() => expect(post.mock.calls[1]?.[1]).toEqual({ name: 'Bad', reason: 'spam' }));

    fireEvent.click((await list('Whitelist')).getByRole('button', { name: 'Remove jeb_' }));
    await waitFor(() => expect(remove.mock.calls[0]?.[1]).toEqual({ data: { name: 'jeb_' } }));
});

test('a refused player is explained next to the list', async () => {
    vi.spyOn(http, 'post').mockRejectedValue(Object.assign(new Error(), { isAxiosError: true, response: { status: 422, data: { errors: [{ detail: 'There is no such account.' }] } } }));
    await show();
    openTab('Players');
    const operators = within(await screen.findByRole('region', { name: 'Operators' }));
    fireEvent.change(operators.getByLabelText('Player name'), { target: { value: 'nobody' } });
    fireEvent.click(operators.getByRole('button', { name: 'Add' }));
    expect(await operators.findByText('There is no such account.')).toBeTruthy();
    expect(operators.getByLabelText<HTMLInputElement>('Player name').value).toBe('nobody');
});
