import { Alert, Button, Input, ServerContentBlock, Spinner, httpErrorToHuman, useCurrentServerRequired, useServerPermission } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useState, type FormEvent } from 'react';
import { contentQuery, useSetMinecraft, type Content } from '../api';
import Browse from '../components/Browse';
import ChangeDialog, { type ChangeRequest } from '../components/ChangeDialog';
import ChangeStatus from '../components/ChangeStatus';
import Installed from '../components/Installed';

export default function ContentScreen() {
    const { uuid } = useCurrentServerRequired().attributes;
    const { data, error, isFetching, refetch } = useQuery(contentQuery(uuid));

    return (
        <ServerContentBlock title='Mods & Plugins'>
            {data ? (
                <Manager uuid={uuid} content={data} />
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

const TABS = { installed: 'Installed', browse: 'Browse' } as const;

function Manager({ uuid, content }: { uuid: string; content: Content }) {
    const [tab, setTab] = useState<keyof typeof TABS>('installed');
    const [request, setRequest] = useState<ChangeRequest | null>(null);
    const known = content.platform.minecraft !== null;
    const canBrowse = useServerPermission('ext.quarry.content') && known;
    // A plan needs to know every installed file, and one change is made at a time.
    const busy = content.change?.status === 'running' || content.scan.remaining > 0;
    const open = canBrowse ? tab : 'installed';
    const Panel = open === 'browse' ? Browse : Installed;

    return (
        <div className='qy:grid qy:gap-4'>
            {canBrowse && (
                <div role='tablist' aria-label='Mods & Plugins' className='qy:flex qy:gap-1 qy:border-b qy:border-border'>
                    {Object.entries(TABS).map(([id, label]) => (
                        <button
                            key={id}
                            type='button'
                            role='tab'
                            id={`quarry-tab-${id}`}
                            aria-selected={open === id}
                            aria-controls='quarry-panel'
                            className='qy:-mb-px qy:cursor-pointer qy:border-b-2 qy:border-transparent qy:px-4 qy:py-2 qy:text-sm qy:text-muted-foreground qy:aria-selected:border-current qy:aria-selected:text-foreground'
                            onClick={() => setTab(id as keyof typeof TABS)}
                        >
                            {label}
                        </button>
                    ))}
                </div>
            )}
            {!known && <VersionForm uuid={uuid} />}
            <ChangeStatus uuid={uuid} content={content} />
            <div id='quarry-panel' role={canBrowse ? 'tabpanel' : undefined} aria-labelledby={canBrowse ? `quarry-tab-${open}` : undefined}>
                <Panel uuid={uuid} content={content} busy={busy} onRequest={setRequest} />
            </div>
            {request && <ChangeDialog {...request} uuid={uuid} onClose={() => setRequest(null)} />}
        </div>
    );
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
