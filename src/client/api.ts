import { http } from '@pterodactyl/sdk';
import { keepPreviousData, queryOptions, useMutation, useQueryClient } from '@tanstack/react-query';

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
    error: string | null;
}

export interface Content {
    platform: Platform;
    items: ContentItem[];
    scan: { remaining: number; error: 'node' | 'source' | null };
    change: Change | null;
    /** The server still runs with what was installed before the last change. */
    restart: boolean;
}

export interface Update {
    path: string;
    version_id: string;
    version: string;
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
    missing: { title: string; url: string | null; needed_by: string[] }[];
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
}

export interface SearchPage {
    items: SearchResult[];
    page: number;
    per_page: number;
    total: number;
}

export type Sort = 'relevance' | 'downloads' | 'updated' | 'newest';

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

export const searchQuery = (uuid: string, params: { query: string; sort: Sort; page: number }) =>
    queryOptions({
        queryKey: ['quarry', uuid, 'browse', params],
        queryFn: async () => (await http.get<SearchPage>(`${base(uuid)}/browse`, { params })).data,
        placeholderData: keepPreviousData,
        staleTime: 60_000,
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

export const useDismissChange = (uuid: string) => useContentMutation(uuid, () => http.delete(`${base(uuid)}/content/change`));

export const useToggle = (uuid: string) =>
    useContentMutation(uuid, (input: { path: string; enabled: boolean }) => http.post(`${base(uuid)}/content/toggle`, input));

export const useRemove = (uuid: string) =>
    useContentMutation(uuid, (path: string) => http.post(`${base(uuid)}/content/remove`, { path }));

export const useRetryScan = (uuid: string) => useContentMutation(uuid, () => http.post(`${base(uuid)}/content/scan`));

/** Files go from the browser straight to the node, as in the panel's own file manager. */
export const useUpload = (uuid: string, folder: string) =>
    useContentMutation(uuid, async (file: File) => {
        const { data } = await http.get<{ attributes: { url: string } }>(`/api/client/servers/${uuid}/files/upload`);
        const url = new URL(data.attributes.url);
        url.searchParams.set('directory', `/${folder}`);
        const body = new FormData();
        body.append('files', file);
        const response = await fetch(url.toString(), { method: 'POST', body });
        if (!response.ok) {
            const answer = (await response.json().catch(() => null)) as { error?: string } | null;
            throw new Error(answer?.error ?? 'The machine running this server refused the file.');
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
