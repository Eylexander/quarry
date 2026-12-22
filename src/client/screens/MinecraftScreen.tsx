import { Alert, Button, Input, PanelLink, ServerContentBlock, Spinner, httpErrorToHuman, useCurrentServerRequired, useCurrentUser, useServerPermission } from '@pterodactyl/sdk';
import { useQuery, useSuspenseQuery } from '@tanstack/react-query';
import { useState, type FormEvent } from 'react';
import { contentQuery, platformQuery, settingsQuery, useSetMinecraft, type Content, type SettingsGroup } from '../api';
import Browse from '../components/Browse';
import ChangeDialog, { type ChangeRequest } from '../components/ChangeDialog';
import ChangeStatus from '../components/ChangeStatus';
import Installed from '../components/Installed';
import Modpacks from '../components/Modpacks';
import RestartNotice from '../components/RestartNotice';
import SettingsForm from '../components/SettingsForm';
import Tabs, { type Tab } from '../components/Tabs';
import { useText } from '../text';

type ContentTab = 'installed' | 'browse' | 'modpacks';
type TabId = ContentTab | SettingsGroup;

const SETTINGS: SettingsGroup[] = ['general', 'world', 'players', 'advanced'];
const isSettings = (id: TabId): id is SettingsGroup => (SETTINGS as TabId[]).includes(id);

export default function MinecraftScreen() {
    const t = useText();
    const { uuid } = useCurrentServerRequired().attributes;
    const { rootAdmin } = useCurrentUser();
    const { data: platform } = useSuspenseQuery(platformQuery(uuid));
    const canView = useServerPermission('ext.quarry.view');
    const canBrowse = useServerPermission('ext.quarry.content') && canView && platform.minecraft !== null;
    const canSet = useServerPermission('ext.quarry.settings');
    const [chosen, setChosen] = useState<TabId>('installed');
    const [keepSettings, setKeepSettings] = useState(false);

    const content = useQuery({ ...contentQuery(uuid), enabled: canView });
    // Only what the form has loaded: whether a restart is needed is the same question for both.
    const settings = useQuery({ ...settingsQuery(uuid), enabled: false });
    const restart = content.data?.restart || settings.data?.restart;

    const ids: TabId[] = [
        ...(canView ? (['installed'] as const) : []),
        ...(canBrowse ? (['browse'] as const) : []),
        ...(canBrowse && platform.folder === 'mods' ? (['modpacks'] as const) : []),
        ...(canSet ? SETTINGS : []),
    ];
    const tabs = ids.map((id): Tab<TabId> => ({ id, label: t(`tabs.${id}`), separate: id === 'general' }));
    const open = tabs.some((tab) => tab.id === chosen) ? chosen : (tabs[0]?.id ?? 'installed');
    const openTab = (id: TabId) => {
        setChosen(id);
        if (isSettings(id)) setKeepSettings(true);
    };

    return (
        <ServerContentBlock title={t('minecraft')}>
            <Tabs
                label={t('minecraft')}
                end={
                    rootAdmin && (
                        <PanelLink destination={{ to: '/panel/extensions' }} className='qy:shrink-0 qy:self-center qy:px-2 qy:text-sm qy:text-muted-foreground qy:hover:underline'>
                            {t('quarry_settings')}
                        </PanelLink>
                    )
                }
                tabs={tabs}
                open={open}
                onOpen={openTab}
                notices={
                    <>
                        {canView && platform.minecraft === null && <VersionForm uuid={uuid} />}
                        {content.data?.change && <ChangeStatus uuid={uuid} change={content.data.change} />}
                        {restart && content.data?.change?.status !== 'running' && <RestartNotice uuid={uuid} />}
                    </>
                }
            >
                {!isSettings(open) &&
                    (content.data ? (
                        <ContentPanel uuid={uuid} content={content.data} open={open} />
                    ) : content.error ? (
                        <Alert type='danger' title={t('list_failed')}>
                            <p>{httpErrorToHuman(content.error)}</p>
                            <Button className='qy:mt-3' size='small' isLoading={content.isFetching} onClick={() => void content.refetch()}>
                                {t('try_again')}
                            </Button>
                        </Alert>
                    ) : (
                        <Spinner size='large' centered />
                    ))}
                {/* Stays while another tab is open, so that what was edited is not lost. */}
                {(isSettings(open) || (canSet && keepSettings)) && (
                    <div hidden={!isSettings(open)}>
                        <SettingsForm uuid={uuid} open={isSettings(open) ? open : null} />
                    </div>
                )}
            </Tabs>
        </ServerContentBlock>
    );
}

const PANELS = { installed: Installed, browse: Browse, modpacks: Modpacks };

function ContentPanel({ uuid, content, open }: { uuid: string; content: Content; open: ContentTab }) {
    const [request, setRequest] = useState<ChangeRequest | null>(null);
    // A plan needs to know every installed file, and one change is made at a time.
    const busy = content.change?.status === 'running' || content.scan.remaining > 0;
    const Panel = PANELS[open];

    return (
        <>
            <Panel uuid={uuid} content={content} busy={busy} onRequest={setRequest} />
            {request && <ChangeDialog {...request} uuid={uuid} onClose={() => setRequest(null)} />}
        </>
    );
}

function VersionForm({ uuid }: { uuid: string }) {
    const t = useText();
    const [version, setVersion] = useState('');
    const allowed = useServerPermission('ext.quarry.content');
    const save = useSetMinecraft(uuid);
    const submit = (event: FormEvent) => {
        event.preventDefault();
        save.mutate(version.trim());
    };

    return (
        <Alert type='info' title={t('ask_version.title')}>
            <p>{t('ask_version.help')}</p>
            {allowed && (
                <form onSubmit={submit} className='qy:mt-3 qy:flex qy:gap-2'>
                    <Input
                        className='qy:max-w-40'
                        aria-label={t('ask_version.label')}
                        placeholder='1.21.4'
                        value={version}
                        onChange={(event) => setVersion(event.target.value)}
                    />
                    <Button type='submit' size='small' isLoading={save.isPending} disabled={version.trim() === ''}>
                        {t('ask_version.save')}
                    </Button>
                </form>
            )}
            {save.error && <p className='qy:mt-2'>{httpErrorToHuman(save.error)}</p>}
        </Alert>
    );
}
