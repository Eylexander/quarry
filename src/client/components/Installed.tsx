import {
    Alert,
    Badge,
    Button,
    Dialog,
    DropdownMenu,
    DropdownMenuItem,
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyTitle,
    Input,
    ListRow,
    ListToolbar,
    NamedIcon,
    Spinner,
    Switch,
    bytesToString,
    httpErrorToHuman,
    toast,
    useServerPermission,
} from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { updatesQuery, useRemove, useRetryScan, useToggle, type Content, type ContentItem, type Update } from '../api';
import AddFile from './AddFile';
import type { ChangeRequest } from './ChangeDialog';
import ProjectIcon from './ProjectIcon';

interface Props {
    uuid: string;
    content: Content;
    busy: boolean;
    onRequest: (request: ChangeRequest) => void;
}

export default function Installed({ uuid, content, busy, onRequest }: Props) {
    const { platform, items, scan } = content;
    const [filter, setFilter] = useState('');
    const allowed = useServerPermission('ext.quarry.content');
    const canUpload = useServerPermission('file.create');
    const changing = content.change?.status === 'running';
    const { data: updates = [] } = useQuery({
        ...updatesQuery(uuid, items.map((item) => item.version_id ?? '').sort().join()),
        enabled: platform.minecraft !== null && scan.remaining === 0 && !changing && items.length > 0,
    });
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
                {allowed && canUpload && <AddFile uuid={uuid} content={content} busy={changing} />}
                {allowed && updates.length > 0 && (
                    <Button
                        className='qy:whitespace-nowrap'
                        disabled={busy}
                        onClick={() => onRequest({ title: `Update ${updates.length} ${noun}${updates.length === 1 ? '' : 's'}`, request: { versions: [...new Set(updates.map((update) => update.version_id))] } })}
                    >
                        Update all ({updates.length})
                    </Button>
                )}
            </ListToolbar>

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
                        <Row
                            key={item.path}
                            uuid={uuid}
                            item={item}
                            update={updates.find((update) => update.path === item.path)}
                            allowed={allowed}
                            busy={busy}
                            changing={changing}
                            onRequest={onRequest}
                        />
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

interface RowProps {
    uuid: string;
    item: ContentItem;
    update: Update | undefined;
    allowed: boolean;
    /** Nothing new can be planned. */
    busy: boolean;
    /** Files are being changed right now. */
    changing: boolean;
    onRequest: (request: ChangeRequest) => void;
}

function Row({ uuid, item, update, allowed, busy, changing, onRequest }: RowProps) {
    const { project } = item;
    const title = project?.title ?? item.name;

    return (
        <ListRow as='li' className='qy:items-center qy:gap-3 qy:px-3 qy:py-2'>
            <ProjectIcon src={project?.icon} />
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
            {!item.enabled && !allowed && <Badge>Off</Badge>}
            <span className='qy:hidden qy:shrink-0 qy:text-sm qy:text-muted-foreground qy:tabular-nums qy:sm:block'>{bytesToString(item.size)}</span>
            {allowed && update && project && (
                <Button
                    size='small'
                    disabled={busy}
                    title={`${item.version} → ${update.version}`}
                    aria-label={`Update ${title} to ${update.version}`}
                    onClick={() => onRequest({ title: `Update ${title}`, request: { versions: [update.version_id] }, project: project.id })}
                >
                    Update
                </Button>
            )}
            {allowed && <RowActions uuid={uuid} item={item} title={title} busy={busy} changing={changing} onRequest={onRequest} />}
        </ListRow>
    );
}

function RowActions({ uuid, item, title, busy, changing, onRequest }: Omit<RowProps, 'update' | 'allowed'> & { title: string }) {
    const [asking, setAsking] = useState<'off' | 'remove' | null>(null);
    const toggle = useToggle(uuid);
    const remove = useRemove(uuid);
    const settled = {
        onError: (error: unknown) => toast.error(httpErrorToHuman(error)),
        onSettled: () => setAsking(null),
    };
    const { project } = item;
    const needed = item.needed_by.length > 0 && (
        <p>
            {item.needed_by.join(', ')} {item.needed_by.length === 1 ? 'needs' : 'need'} it, and the server may not start without it.
        </p>
    );
    const setEnabled = (enabled: boolean) => toggle.mutate({ path: item.path, enabled }, settled);

    return (
        <>
            <Switch
                aria-label={title}
                checked={toggle.isPending ? toggle.variables.enabled : item.enabled}
                disabled={changing || toggle.isPending || remove.isPending}
                onChange={(enabled) => (!enabled && needed ? setAsking('off') : setEnabled(enabled))}
            />
            <DropdownMenu
                triggerContent={
                    <>
                        <NamedIcon name='ellipsis-vertical' aria-hidden />
                        <span className='qy:sr-only'>More for {title}</span>
                    </>
                }
            >
                {project && (
                    <DropdownMenuItem
                        disabled={busy}
                        onClick={() =>
                            onRequest({ title: `Change the version of ${title}`, request: { versions: [item.version_id!] }, project: project.id, choose: true })
                        }
                    >
                        Change version
                    </DropdownMenuItem>
                )}
                <DropdownMenuItem danger disabled={changing} onClick={() => setAsking('remove')}>
                    Remove
                </DropdownMenuItem>
            </DropdownMenu>
            <Dialog.Confirm
                open={asking === 'off'}
                title={`Turn off ${title}?`}
                confirm='Turn off'
                pending={toggle.isPending}
                onClose={() => setAsking(null)}
                onConfirmed={() => setEnabled(false)}
            >
                {needed}
            </Dialog.Confirm>
            <Dialog.Confirm
                open={asking === 'remove'}
                title={`Remove ${title}?`}
                confirm='Remove'
                pending={remove.isPending}
                onClose={() => setAsking(null)}
                onConfirmed={() => remove.mutate(item.path, settled)}
            >
                {needed}
                <p>{item.name} is deleted from the server. Its settings and data stay.</p>
            </Dialog.Confirm>
        </>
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
                <Button className='qy:mt-3' size='small' isLoading={retry.isPending} onClick={() => retry.mutate(undefined)}>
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
