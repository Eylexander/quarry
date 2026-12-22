import {
    Alert,
    Badge,
    Button,
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyTitle,
    Input,
    ListRow,
    ListToolbar,
    NamedIcon,
    ServerContentBlock,
    Spinner,
    bytesToString,
    httpErrorToHuman,
    useCurrentServerRequired,
    useServerPermission,
} from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useState, type FormEvent } from 'react';
import { contentQuery, useRetryScan, useSetMinecraft, type Content, type ContentItem } from '../api';

export default function ContentScreen() {
    const { uuid } = useCurrentServerRequired().attributes;
    const { data, error, isFetching, refetch } = useQuery(contentQuery(uuid));

    return (
        <ServerContentBlock title='Mods & Plugins'>
            {data ? (
                <Installed uuid={uuid} content={data} />
            ) : error ? (
                <Alert type='danger' title='Could not list the installed files'>
                    <p>{httpErrorToHuman(error)}</p>
                    <Button className='qy:mt-3' size='small' isLoading={isFetching} onClick={() => void refetch()}>
                        Try again
                    </Button>
                </Alert>
            ) : (
                <Spinner size='large' centered />
            )}
        </ServerContentBlock>
    );
}

function Installed({ uuid, content: { platform, items, scan } }: { uuid: string; content: Content }) {
    const [filter, setFilter] = useState('');
    const noun = platform.folder === 'plugins' ? 'plugin' : 'mod';
    const wanted = filter.trim().toLowerCase();
    const shown = items.filter((item) => `${item.project?.title ?? ''} ${item.name}`.toLowerCase().includes(wanted));

    return (
        <div className='qy:grid qy:gap-4'>
            <ListToolbar
                summary={`${items.length} ${noun}${items.length === 1 ? '' : 's'} · ${platform.label} ${platform.minecraft ?? '(version unknown)'}`}
            >
                {items.length > 0 && (
                    <Input
                        type='search'
                        aria-label={`Filter installed ${noun}s`}
                        placeholder={`Filter ${noun}s`}
                        value={filter}
                        onChange={(event) => setFilter(event.target.value)}
                    />
                )}
            </ListToolbar>

            {platform.minecraft === null && <VersionForm uuid={uuid} />}
            <ScanStatus uuid={uuid} scan={scan} />

            {items.length === 0 ? (
                <Empty>
                    <EmptyHeader>
                        <EmptyTitle>No {noun}s installed</EmptyTitle>
                        <EmptyDescription>Files in the {platform.folder} folder appear here.</EmptyDescription>
                    </EmptyHeader>
                </Empty>
            ) : shown.length === 0 ? (
                <p className='qy:text-sm qy:text-muted-foreground'>
                    No installed {noun} matches “{filter.trim()}”.
                </p>
            ) : (
                <ul className='qy:grid qy:gap-2'>
                    {shown.map((item) => (
                        <Row key={item.path} item={item} />
                    ))}
                </ul>
            )}
        </div>
    );
}

const STATUS_TEXT: Partial<Record<ContentItem['status'], string>> = {
    pending: 'Waiting to be scanned',
    hashed: 'Looking it up',
    unknown: 'Not on Modrinth',
    failed: 'Could not be read',
};

function Row({ item }: { item: ContentItem }) {
    const { project } = item;

    return (
        <ListRow as='li' className='qy:items-center qy:gap-3 qy:px-3 qy:py-2'>
            {project?.icon ? (
                <img src={project.icon} alt='' loading='lazy' className='qy:size-9 qy:shrink-0 qy:rounded' />
            ) : (
                <span aria-hidden className='qy:grid qy:size-9 qy:shrink-0 qy:place-items-center qy:rounded qy:bg-muted qy:text-muted-foreground'>
                    <NamedIcon name='package' />
                </span>
            )}
            <div className='qy:min-w-0 qy:flex-1'>
                <ListRow.Title className='qy:truncate qy:text-base'>
                    {project ? (
                        <a href={project.url} target='_blank' rel='noreferrer' className='qy:hover:underline'>
                            {project.title}
                        </a>
                    ) : (
                        item.name
                    )}
                </ListRow.Title>
                <ListRow.Description className='qy:truncate'>
                    {project ? `${item.version} · ${item.name}` : STATUS_TEXT[item.status]}
                </ListRow.Description>
            </div>
            {!item.enabled && <Badge>Off</Badge>}
            <span className='qy:shrink-0 qy:text-sm qy:text-muted-foreground qy:tabular-nums'>{bytesToString(item.size)}</span>
        </ListRow>
    );
}

function ScanStatus({ uuid, scan }: { uuid: string; scan: Content['scan'] }) {
    const retry = useRetryScan(uuid);

    if (scan.error) {
        return (
            <Alert type='warning'>
                <p>
                    {scan.error === 'source'
                        ? 'Modrinth did not answer, so some files have no name or version yet.'
                        : 'The machine running this server stopped answering during the scan.'}
                </p>
                <Button className='qy:mt-3' size='small' isLoading={retry.isPending} onClick={() => retry.mutate()}>
                    Try again
                </Button>
            </Alert>
        );
    }

    return scan.remaining > 0 ? (
        <p role='status' className='qy:flex qy:items-center qy:gap-2 qy:text-sm qy:text-muted-foreground'>
            <Spinner size='small' />
            Identifying {scan.remaining} {scan.remaining === 1 ? 'file' : 'files'}. You can leave this page.
        </p>
    ) : null;
}

function VersionForm({ uuid }: { uuid: string }) {
    const [version, setVersion] = useState('');
    const allowed = useServerPermission('ext.quarry.content');
    const save = useSetMinecraft(uuid);
    const submit = (event: FormEvent) => {
        event.preventDefault();
        save.mutate(version.trim());
    };

    return (
        <Alert type='info' title='Which Minecraft version is this?'>
            <p>The server log does not say. Starting the server once usually settles it.</p>
            {allowed && (
                <form onSubmit={submit} className='qy:mt-3 qy:flex qy:gap-2'>
                    <Input
                        className='qy:max-w-40'
                        aria-label='Minecraft version'
                        placeholder='1.21.4'
                        value={version}
                        onChange={(event) => setVersion(event.target.value)}
                    />
                    <Button type='submit' size='small' isLoading={save.isPending} disabled={version.trim() === ''}>
                        Save
                    </Button>
                </form>
            )}
            {save.error && <p className='qy:mt-2'>{httpErrorToHuman(save.error)}</p>}
        </Alert>
    );
}
