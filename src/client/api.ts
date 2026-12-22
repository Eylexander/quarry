import { http } from '@pterodactyl/sdk';
import { keepPreviousData, queryOptions, useMutation, useQueryClient } from '@tanstack/react-query';

export type Source = 'modrinth' | 'curseforge';

export interface Platform {
    supported: boolean;
    software: string | null;
    label: string | null;
    minecraft: string | null;
    folder: 'mods' | 'plugins' | null;
    /** The user named the version, because neither the log nor the egg does. */
    manual: boolean;
}

export interface Project {
    id: string;
    title: string;
    icon: string | null;
    url: string;
}

export interface ContentItem {
    path: string;
    name: string;
    enabled: boolean;
    size: number;
    /** `pending` and `hashed` files are still being scanned. */
    status: 'pending' | 'hashed' | 'known' | 'unknown' | 'failed';
    version: string | null;
    version_id: string | null;
    project: Project | null;
    /** The titles of the installed files that require this one and are turned on. */
    needed_by: string[];
}

export interface Change {
    status: 'running' | 'done' | 'failed';
    done: number;
    total: number;
    /** What is being installed, or what failed. */
    current: string | null;
    percent: number;
    /** What is being done, for a modpack. */
    stage: string | null;
    /** It removes a modpack instead of installing something. */
    removes: boolean;
    error: string | null;
}

export interface Content {
    platform: Platform;
    items: ContentItem[];
    /** Where to look for more. */
    sources: Source[];
    scan: { remaining: number; error: 'node' | 'source' | 'curseforge' | null };
    change: Change | null;
    /** The server still runs with what was installed before the last change. */
    restart: boolean;
    pack: { version_id: string; version: string; project: Project } | null;
}

export interface ConfigPlace {
    path: string;
    directory: boolean;
}

export interface Update {
    path: string;
    version_id: string;
    version: string;
    /** Where to download it by hand, if its author allows nothing else. */
    url?: string;
}

export interface PlannedChange {
    version_id: string;
    version: string;
    channel: Channel;
    size: number;
    project: Project;
    /** The installed version it takes the place of. */
    replaces: string | null;
    needed_by: string[];
}

/** Everything that installing something involves, in the order in which it is done. */
export interface Plan {
    changes: PlannedChange[];
    enable: { path: string; title: string; needed_by: string[] }[];
    /** Those that are blocked exist, but have to be downloaded by hand. */
    missing: { title: string; url: string | null; blocked: boolean; needed_by: string[] }[];
    conflicts: { title: string; with: string }[];
}

export type PlanRequest = { project: string } | { versions: string[] };

export type Channel = 'release' | 'beta' | 'alpha';

export interface PublishedVersion {
    id: string;
    version: string;
    channel: Channel;
    published: string;
}

export interface SearchResult extends Project {
    description: string;
    author: string;
    downloads: number;
    /** Its author does not let Quarry download it. */
    blocked?: boolean;
}

export interface SearchPage {
    items: SearchResult[];
    page: number;
    per_page: number;
    total: number;
}

export type Sort = 'relevance' | 'downloads' | 'updated' | 'newest';

export interface SearchParams {
    query: string;
    sort: Sort;
    page: number;
    source?: Source;
    /** Modpacks only: also those for other versions of Minecraft. */
    all?: 1;
}

export interface PackVersion extends PublishedVersion {
    minecraft: string[];
    /** Whether it is for the version this server runs. */
    fits: boolean;
}

export interface PackMismatch {
    minecraft: string;
    loader: string;
    loader_version: string;
    supported: boolean;
    variables: { name: string; value: string }[];
}

export interface PackChoice {
    path: string;
    title: string;
    reason: 'client' | 'optional';
    size: number;
    chosen: boolean;
}

export interface PackChanges {
    mismatch: null;
    added: string[];
    replaced: string[];
    removed: string[];
    overwritten: string[];
    kept: string[];
    /** Installed mods that are not in the pack. Those that are not kept are turned off. */
    others: { path: string; title: string; kept: boolean }[];
    config_files: number;
    choices: PackChoice[];
    download_size: number;
    old_loader: { installed: string; wanted: string } | null;
    stopped: boolean;
    /** Whether there is room for one. */
    backup: boolean;
    fingerprint: string;
}

/** What removing the installed modpack changes. */
export interface PackRemoval {
    project: Project;
    version: string;
    removed: string[];
    kept: string[];
    /** Mods of the pack that others need, and that therefore stay. */
    needed: string[];
    stopped: boolean;
    backup: boolean;
    fingerprint: string;
}

export type PackPlan = PackChanges | { mismatch: PackMismatch };

export interface Setting {
    key: string;
    type: 'switch' | 'number' | 'select' | 'text' | 'motd' | 'secret';
    label: string;
    help: string | null;
    value: string;
    /** The panel sets it at every start, so editing it would do nothing. */
    managed: boolean;
    options: { value: string; label: string }[];
    min: number | null;
    max: number | null;
}

export type SettingsGroup = 'general' | 'world' | 'players' | 'advanced';

export interface Settings {
    /** The game makes the file when it first starts. */
    exists: boolean;
    groups: { id: SettingsGroup; fields: Setting[] }[];
    restart: boolean;
}

export interface SettingChange {
    key: string;
    from: string;
    to: string;
}

export interface Conflict {
    key: string;
    value: string;
}

export type ListId = 'whitelist' | 'operators' | 'bans' | 'ip-bans';

export interface Players {
    whitelist_on: boolean;
    /** Null for a file that is damaged. */
    lists: Record<ListId, { name: string; reason: string | null }[] | null>;
}

const SCAN_POLL_MS = 2000;
const CHANGE_POLL_MS = 1000;

const base = (uuid: string) => `/api/client/servers/${uuid}/extensions/quarry`;

export const platformQuery = (uuid: string) =>
    queryOptions({
        queryKey: ['quarry', uuid, 'platform'],
        queryFn: async () => (await http.get<Platform>(`${base(uuid)}/platform`)).data,
        staleTime: 60_000,
    });

export const contentQuery = (uuid: string) =>
    queryOptions({
        queryKey: ['quarry', uuid, 'content'],
        queryFn: async () => (await http.get<Content>(`${base(uuid)}/content`)).data,
        refetchInterval: ({ state: { data } }) => {
            if (data?.change?.status === 'running') return CHANGE_POLL_MS;
            return data && data.scan.remaining > 0 && !data.scan.error ? SCAN_POLL_MS : false;
        },
    });

/** `installed` changes with the installed files, so that updates are looked up again. */
export const updatesQuery = (uuid: string, installed: string) =>
    queryOptions({
        queryKey: ['quarry', uuid, 'updates', installed],
        queryFn: async () => (await http.get<Update[]>(`${base(uuid)}/content/updates`)).data,
        staleTime: 15 * 60_000,
    });

export const searchQuery = (uuid: string, params: SearchParams) =>
    queryOptions({
        queryKey: ['quarry', uuid, 'browse', params] as [string, string, string, SearchParams],
        queryFn: async () => (await http.get<SearchPage>(`${base(uuid)}/browse`, { params })).data,
        placeholderData: keepPreviousData,
        staleTime: 60_000,
    });

export const packSearchQuery = (uuid: string, params: SearchParams) =>
    queryOptions({
        ...searchQuery(uuid, params),
        queryKey: ['quarry', uuid, 'packs', params],
        queryFn: async () => (await http.get<SearchPage>(`${base(uuid)}/packs`, { params })).data,
    });

export const packVersionsQuery = (uuid: string, project: string) =>
    queryOptions({
        queryKey: ['quarry', uuid, 'pack-versions', project],
        queryFn: async () => (await http.get<PackVersion[]>(`${base(uuid)}/packs/${project}/versions`)).data,
        staleTime: 60_000,
    });

export const packPlanQuery = (uuid: string, request: { version: string; choices: string[] | null; keep: string[] | null }) =>
    queryOptions({
        queryKey: ['quarry', uuid, 'pack-plan', request.version, request.choices, request.keep],
        queryFn: async () => (await http.post<PackPlan>(`${base(uuid)}/packs/plan`, request)).data,
        // While a choice is worked in, the rest stays in view. Another version starts afresh.
        placeholderData: (previous: PackPlan | undefined, query) => (query?.queryKey[3] === request.version ? previous : undefined),
        gcTime: 0,
        staleTime: Infinity,
        retry: false,
    });

export const versionsQuery = (uuid: string, project: string) =>
    queryOptions({
        queryKey: ['quarry', uuid, 'versions', project],
        queryFn: async () => (await http.get<PublishedVersion[]>(`${base(uuid)}/projects/${project}/versions`)).data,
        staleTime: 60_000,
    });

export const planQuery = (uuid: string, request: PlanRequest) =>
    queryOptions({
        queryKey: ['quarry', uuid, 'plan', request],
        queryFn: async () => (await http.post<Plan>(`${base(uuid)}/content/plan`, request)).data,
        // What is installed may have changed since, and the plan depends on it.
        gcTime: 0,
        staleTime: Infinity,
        retry: false,
    });

export const packRemovalQuery = (uuid: string) =>
    queryOptions({
        queryKey: ['quarry', uuid, 'pack-removal'],
        queryFn: async () => (await http.post<PackRemoval>(`${base(uuid)}/packs/removal/plan`)).data,
        gcTime: 0,
        staleTime: Infinity,
        retry: false,
    });

export interface Texts {
    [key: string]: string | Texts;
}

/** In the user's language, which the server works out. */
export const textsQuery = queryOptions({
    queryKey: ['quarry', 'texts'],
    queryFn: async () => (await http.get<{ locale: string; texts: Texts }>('/api/client/extensions/quarry/texts')).data,
    gcTime: Infinity,
    staleTime: Infinity,
});

/** Where the settings of an installed file are, if it has any. */
export const useFindConfig = (uuid: string) =>
    useMutation({
        mutationFn: async (path: string) => (await http.get<ConfigPlace[]>(`${base(uuid)}/content/config`, { params: { path } })).data,
    });

function useContentMutation<T>(uuid: string, mutationFn: (input: T) => Promise<unknown>) {
    const client = useQueryClient();
    return useMutation({
        mutationFn,
        onSettled: () => client.invalidateQueries({ queryKey: contentQuery(uuid).queryKey }),
    });
}

export const useApplyPlan = (uuid: string) =>
    useContentMutation(uuid, ({ changes, enable }: Plan) =>
        http.post(`${base(uuid)}/content/apply`, {
            versions: changes.map((change) => change.version_id),
            enable: enable.map((file) => file.path),
        }),
    );

export const useApplyPack = (uuid: string) =>
    useContentMutation(uuid, (input: { version: string; choices: string[] | null; keep: string[] | null; fingerprint: string; without_backup: boolean }) => http.post(`${base(uuid)}/packs/apply`, input));

export const useRemovePack = (uuid: string) =>
    useContentMutation(uuid, (input: { fingerprint: string; without_backup: boolean }) => http.post(`${base(uuid)}/packs/removal`, input));

export const useRetryChange = (uuid: string) => useContentMutation(uuid, () => http.post(`${base(uuid)}/content/change/retry`));

export const useDismissChange = (uuid: string) => useContentMutation(uuid, () => http.delete(`${base(uuid)}/content/change`));

export const useToggle = (uuid: string) =>
    useContentMutation(uuid, (input: { path: string; enabled: boolean }) => http.post(`${base(uuid)}/content/toggle`, input));

export const useRemove = (uuid: string) =>
    useContentMutation(uuid, (path: string) => http.post(`${base(uuid)}/content/remove`, { path }));

export const useRetryScan = (uuid: string) => useContentMutation(uuid, () => http.post(`${base(uuid)}/content/scan`));

/** Files go from the browser straight to the node, as in the panel's own file manager. */
export const useUpload = (uuid: string, folder: string, refused: string) =>
    useContentMutation(uuid, async (file: File) => {
        const { data } = await http.get<{ attributes: { url: string } }>(`/api/client/servers/${uuid}/files/upload`);
        const url = new URL(data.attributes.url);
        url.searchParams.set('directory', `/${folder}`);
        const body = new FormData();
        body.append('files', file);
        const response = await fetch(url.toString(), { method: 'POST', body });
        if (!response.ok) {
            const answer = (await response.json().catch(() => null)) as { error?: string } | null;
            throw new Error(answer?.error ?? refused);
        }
        await http.post(`${base(uuid)}/content/uploaded`);
    });

export function useSetMinecraft(uuid: string) {
    const client = useQueryClient();
    return useMutation({
        mutationFn: (minecraft: string) => http.put(`${base(uuid)}/platform`, { minecraft }),
        onSuccess: () => client.invalidateQueries({ queryKey: ['quarry', uuid] }),
    });
}

export const settingsQuery = (uuid: string) =>
    queryOptions({
        queryKey: ['quarry', uuid, 'settings'],
        queryFn: async () => (await http.get<Settings>(`${base(uuid)}/settings`)).data,
    });

export const playersQuery = (uuid: string) =>
    queryOptions({
        queryKey: ['quarry', uuid, 'players'],
        queryFn: async () => (await http.get<Players>(`${base(uuid)}/players`)).data,
    });

export function useSaveSettings(uuid: string) {
    const client = useQueryClient();
    return useMutation({
        mutationFn: async (changes: SettingChange[]) => (await http.put<Settings>(`${base(uuid)}/settings`, { changes })).data,
        onSuccess: (settings) => {
            client.setQueryData(settingsQuery(uuid).queryKey, settings);
            // It says whether the whitelist is on.
            void client.invalidateQueries({ queryKey: playersQuery(uuid).queryKey });
        },
    });
}

/** The settings that were changed elsewhere, if that is why saving failed. */
export const conflictsOf = (error: unknown) =>
    (error as { response?: { data?: { conflicts?: Conflict[] } } } | null)?.response?.data?.conflicts ?? null;

export function useChangePlayers(uuid: string, list: ListId) {
    const client = useQueryClient();
    const url = `${base(uuid)}/players/${list}`;
    return useMutation({
        mutationFn: async (change: { add: { name: string; reason?: string } } | { remove: string }) =>
            ('add' in change ? await http.post<Players>(url, change.add) : await http.delete<Players>(url, { data: { name: change.remove } })).data,
        onSuccess: (players) => client.setQueryData(playersQuery(uuid).queryKey, players),
    });
}
