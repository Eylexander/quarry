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
import { useText } from '../text';
import AddFile from './AddFile';
import type { ChangeRequest } from './ChangeDialog';
import ConfigButton from './ConfigButton';
import DownloadLink from './DownloadLink';
import ProjectIcon from './ProjectIcon';

interface Props {
    uuid: string;
    content: Content;
    busy: boolean;
    onRequest: (request: ChangeRequest) => void;
}

export default function Installed({ uuid, content, busy, onRequest }: Props) {
    const t = useText();
    const { platform, items, scan } = content;
    const folder = platform.folder!;
    const [filter, setFilter] = useState('');
    const allowed = useServerPermission('ext.quarry.content');
    const canUpload = useServerPermission('file.create');
    const changing = content.change?.status === 'running';
    const { data: updates = [] } = useQuery({
        ...updatesQuery(uuid, items.map((item) => item.version_id ?? '').sort().join()),
        enabled: platform.minecraft !== null && scan.remaining === 0 && !changing && items.length > 0,
    });
    const direct = updates.filter((update) => !update.url);
    const wanted = filter.trim().toLowerCase();
    const shown = items.filter((item) => `${item.project?.title ?? ''} ${item.name}`.toLowerCase().includes(wanted));

    return (
        <div className='qy:grid qy:gap-4'>
            <ListToolbar
                summary={t(`${folder}.summary`, {
                    count: items.length,
                    server: platform.minecraft ? `${platform.label} ${platform.minecraft}` : t('list.version_unknown', { software: platform.label! }),
                })}
            >
                {items.length > 0 && (
                    <Input
                        type='search'
                        aria-label={t(`${folder}.filter_label`)}
                        placeholder={t(`${folder}.filter`)}
                        value={filter}
                        onChange={(event) => setFilter(event.target.value)}
                    />
                )}
                {allowed && canUpload && <AddFile uuid={uuid} content={content} busy={changing} />}
                {allowed && direct.length > 0 && (
                    <Button
                        className='qy:whitespace-nowrap'
                        disabled={busy}
                        onClick={() => onRequest({ title: t(`${folder}.update`, { count: direct.length }), request: { versions: [...new Set(direct.map((update) => update.version_id))] } })}
                    >
                        {t('list.update_all', { count: direct.length })}
                    </Button>
                )}
            </ListToolbar>

            <ScanStatus uuid={uuid} scan={scan} />

            {items.length === 0 ? (
                <Empty>
                    <EmptyHeader>
                        <EmptyTitle>{t(`${folder}.none`)}</EmptyTitle>
                        <EmptyDescription>{t(`${folder}.none_help`)}</EmptyDescription>
                    </EmptyHeader>
                </Empty>
            ) : shown.length === 0 ? (
                <p className='qy:text-sm qy:text-muted-foreground'>{t(`${folder}.none_match`, { words: filter.trim() })}</p>
            ) : (
                <ul className='qy:grid qy:gap-2'>
                    {shown.map((item) => (
                        <Row
                            key={item.path}
                            uuid={uuid}
                            item={item}
                            searched={content.sources.length}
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

interface RowProps {
    uuid: string;
    item: ContentItem;
    /** In how many places it was looked up. */
    searched: number;
    update: Update | undefined;
    allowed: boolean;
    /** Nothing new can be planned. */
    busy: boolean;
    /** Files are being changed right now. */
    changing: boolean;
    onRequest: (request: ChangeRequest) => void;
}

function Row({ uuid, item, searched, update, allowed, busy, changing, onRequest }: RowProps) {
    const t = useText();
    const { project } = item;
    const title = project?.title ?? item.name;
    const canRead = useServerPermission('file.read');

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
                    {project ? `${item.version} · ${item.name}` : t(item.status === 'unknown' && searched > 1 ? 'list.unknown_anywhere' : `list.${item.status}`)}
                </ListRow.Description>
            </div>
            {!item.enabled && !allowed && <Badge>{t('list.off')}</Badge>}
            <span className='qy:hidden qy:shrink-0 qy:text-sm qy:text-muted-foreground qy:tabular-nums qy:sm:block'>{bytesToString(item.size)}</span>
            {allowed && update?.url && (
                <DownloadLink url={update.url} label={t('list.download_named', { title, version: update.version })} help={t('list.download_help')}>
                    {t('list.download')}
                </DownloadLink>
            )}
            {allowed && update && !update.url && project && (
                <Button
                    size='small'
                    disabled={busy}
                    title={`${item.version} → ${update.version}`}
                    aria-label={t('list.update_named_to', { title, version: update.version })}
                    onClick={() => onRequest({ title: t('list.update_named', { title }), request: { versions: [update.version_id] }, project: project.id })}
                >
                    {t('list.update')}
                </Button>
            )}
            {canRead && <ConfigButton uuid={uuid} path={item.path} title={title} />}
            {allowed && <RowActions uuid={uuid} item={item} title={title} busy={busy} changing={changing} onRequest={onRequest} />}
        </ListRow>
    );
}

function RowActions({ uuid, item, title, busy, changing, onRequest }: Omit<RowProps, 'update' | 'allowed' | 'searched'> & { title: string }) {
    const t = useText();
    const [asking, setAsking] = useState<'off' | 'remove' | null>(null);
    const toggle = useToggle(uuid);
    const remove = useRemove(uuid);
    const settled = {
        onError: (error: unknown) => toast.error(httpErrorToHuman(error)),
        onSettled: () => setAsking(null),
    };
    const { project } = item;
    const needed = item.needed_by.length > 0 && (
        <p>{t('list.needed', { count: item.needed_by.length, titles: item.needed_by.join(', ') })}</p>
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
                        <span className='qy:sr-only'>{t('list.more', { title })}</span>
                    </>
                }
            >
                {project && (
                    <DropdownMenuItem
                        disabled={busy}
                        onClick={() =>
                            onRequest({ title: t('list.change_version_of', { title }), request: { versions: [item.version_id!] }, project: project.id, choose: true })
                        }
                    >
                        {t('change_version')}
                    </DropdownMenuItem>
                )}
                <DropdownMenuItem danger disabled={changing} onClick={() => setAsking('remove')}>
                    {t('remove')}
                </DropdownMenuItem>
            </DropdownMenu>
            <Dialog.Confirm
                open={asking === 'off'}
                title={t('list.ask_off', { title })}
                confirm={t('list.turn_off')}
                pending={toggle.isPending}
                onClose={() => setAsking(null)}
                onConfirmed={() => setEnabled(false)}
            >
                {needed}
            </Dialog.Confirm>
            <Dialog.Confirm
                open={asking === 'remove'}
                title={t('list.ask_remove', { title })}
                confirm={t('remove')}
                pending={remove.isPending}
                onClose={() => setAsking(null)}
                onConfirmed={() => remove.mutate(item.path, settled)}
            >
                {needed}
                <p>{t('list.remove_help', { name: item.name })}</p>
            </Dialog.Confirm>
        </>
    );
}

function ScanStatus({ uuid, scan }: { uuid: string; scan: Content['scan'] }) {
    const t = useText();
    const retry = useRetryScan(uuid);

    if (scan.error) {
        return (
            <Alert type='warning'>
                <p>{t(`scan.${scan.error}`)}</p>
                <Button className='qy:mt-3' size='small' isLoading={retry.isPending} onClick={() => retry.mutate(undefined)}>
                    {t('try_again')}
                </Button>
            </Alert>
        );
    }

    return scan.remaining > 0 ? (
        <p role='status' className='qy:flex qy:items-center qy:gap-2 qy:text-sm qy:text-muted-foreground'>
            <Spinner size='small' />
            {t('scan.running', { count: scan.remaining })}
        </p>
    ) : null;
}
