import { http } from '@pterodactyl/sdk';
import { queryOptions, useMutation, useQueryClient } from '@tanstack/react-query';

export interface Platform {
    supported: boolean;
    software: string | null;
    label: string | null;
    minecraft: string | null;
    folder: 'mods' | 'plugins' | null;
    /** The user named the version, because neither the log nor the egg does. */
    manual: boolean;
}

export interface ContentItem {
    path: string;
    name: string;
    enabled: boolean;
    size: number;
    /** `pending` and `hashed` files are still being scanned. */
    status: 'pending' | 'hashed' | 'known' | 'unknown' | 'failed';
    version: string | null;
    project: { id: string; title: string; icon: string | null; url: string } | null;
}

export interface Content {
    platform: Platform;
    items: ContentItem[];
    scan: { remaining: number; error: 'node' | 'source' | null };
}

const SCAN_POLL_MS = 2000;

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
        refetchInterval: ({ state }) =>
            state.data && state.data.scan.remaining > 0 && !state.data.scan.error ? SCAN_POLL_MS : false,
    });

export function useRetryScan(uuid: string) {
    const client = useQueryClient();
    return useMutation({
        mutationFn: () => http.post(`${base(uuid)}/content/scan`),
        onSuccess: () => client.invalidateQueries({ queryKey: contentQuery(uuid).queryKey }),
    });
}

export function useSetMinecraft(uuid: string) {
    const client = useQueryClient();
    return useMutation({
        mutationFn: (minecraft: string) => http.put(`${base(uuid)}/platform`, { minecraft }),
        onSuccess: () => client.invalidateQueries({ queryKey: ['quarry', uuid] }),
    });
}
