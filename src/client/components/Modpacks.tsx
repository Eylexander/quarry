import { Button, ListRow, Switch } from '@pterodactyl/sdk';
import { useId, useState } from 'react';
import { packSearchQuery, type Content } from '../api';
import { useText } from '../text';
import PackDialog, { type PackRequest } from './PackDialog';
import ProjectIcon from './ProjectIcon';
import ProjectSearch from './ProjectSearch';
import RemovePackDialog from './RemovePackDialog';

export default function Modpacks({ uuid, content: { platform, pack }, busy }: { uuid: string; content: Content; busy: boolean }) {
    const t = useText();
    const id = useId();
    const [onlyThis, setOnlyThis] = useState(true);
    const [request, setRequest] = useState<PackRequest | null>(null);
    const [removing, setRemoving] = useState(false);

    return (
        <div className='qy:grid qy:gap-4'>
            {pack && (
                <ListRow as='article' aria-label={t('modpacks.current')} className='qy:items-center qy:gap-3 qy:px-3 qy:py-2'>
                    <ProjectIcon src={pack.project.icon} />
                    <div className='qy:min-w-0 qy:flex-1'>
                        <ListRow.Title className='qy:truncate qy:text-base'>
                            <a href={pack.project.url} target='_blank' rel='noreferrer' className='qy:hover:underline'>
                                {pack.project.title}
                            </a>
                        </ListRow.Title>
                        <ListRow.Description>{t('modpacks.is_installed', { version: pack.version })}</ListRow.Description>
                    </div>
                    <Button size='small' disabled={busy} onClick={() => setRequest({ project: pack.project.id, title: pack.project.title, installed: pack.version_id })}>
                        {t('change_version')}
                    </Button>
                    <Button.Text size='small' disabled={busy} aria-label={t('remove_named', { title: pack.project.title })} onClick={() => setRemoving(true)}>
                        {t('remove')}
                    </Button.Text>
                </ListRow>
            )}
            <ProjectSearch
                key={String(onlyThis)}
                placeholder={t('modpacks.search', { server: onlyThis ? `${platform.label} ${platform.minecraft}` : platform.label! })}
                nothing={onlyThis ? t('modpacks.nothing_for', { minecraft: platform.minecraft! }) : t('modpacks.nothing')}
                query={(params) => packSearchQuery(uuid, { ...params, all: onlyThis ? undefined : 1 })}
                installed={new Set([pack?.project.id])}
                busy={busy}
                onInstall={(result) => setRequest({ project: result.id, title: result.title })}
            >
                <div className='qy:flex qy:items-center qy:gap-2 qy:text-sm'>
                    <Switch id={id} aria-label={t('modpacks.only', { minecraft: platform.minecraft! })} checked={onlyThis} onChange={setOnlyThis} />
                    <label htmlFor={id}>{t('modpacks.only', { minecraft: platform.minecraft! })}</label>
                </div>
            </ProjectSearch>
            {pack && removing && <RemovePackDialog uuid={uuid} title={pack.project.title} onClose={() => setRemoving(false)} />}
            {request && <PackDialog {...request} uuid={uuid} onClose={() => setRequest(null)} />}
        </div>
    );
}
