import { Alert, Badge, Button, Checkbox, Dialog, Spinner, bytesToString, httpErrorToHuman, toast, useSendServerPower, useServerPermission, useServerWebsocketEvent } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useId, useState } from 'react';
import { packPlanQuery, packVersionsQuery, useApplyPack, type PackChanges, type PackChoice, type PackMismatch, type PackVersion } from '../api';
import { useText } from '../text';
import PublishedOn from './PublishedOn';

export interface PackRequest {
    project: string;
    title: string;
    /** The version that is installed. */
    installed?: string;
}

/** Shows everything installing a modpack changes, and lets the user choose what is up to them. */
export default function PackDialog({ uuid, project, title, installed, onClose }: PackRequest & { uuid: string; onClose: () => void }) {
    const t = useText();
    const [picked, setPicked] = useState<string | null>(null);
    const [choices, setChoices] = useState<string[] | null>(null);
    const [keep, setKeep] = useState<string[] | null>(null);
    const [withoutBackup, setWithoutBackup] = useState(false);
    const [status, setStatus] = useState<string | null>(null);
    useServerWebsocketEvent('status', setStatus);

    const versions = useQuery(packVersionsQuery(uuid, project));
    const list = versions.data && [...versions.data].sort((a, b) => Number(b.fits) - Number(a.fits));
    const version = picked ?? list?.[0]?.id ?? null;
    const plan = useQuery({ ...packPlanQuery(uuid, { version: version ?? '', choices, keep }), enabled: version !== null });
    const apply = useApplyPack(uuid);
    const error = apply.error ?? plan.error ?? versions.error;

    const changes = plan.data?.mismatch === null ? plan.data : null;
    const unchanged = changes !== null && isEmpty(changes);
    const settled = unchanged && version === installed;
    const stopped = status ? status === 'offline' : changes?.stopped === true;
    const pick = (id: string) => {
        setPicked(id);
        setChoices(null);
        setKeep(null);
        apply.reset();
    };
    const choose = (path: string, on: boolean) => {
        const chosen = changes?.choices.filter((choice) => choice.chosen).map((choice) => choice.path) ?? [];
        setChoices(on ? [...chosen, path] : chosen.filter((other) => other !== path));
    };
    const install = () =>
        version !== null &&
        changes &&
        apply.mutate(
            { version, choices, keep, fingerprint: changes.fingerprint, without_backup: !changes.backup && withoutBackup },
            // The files on the server may have changed since, so look again.
            { onSuccess: onClose, onError: () => void plan.refetch() },
        );

    return (
        <Dialog open title={t(installed ? 'modpacks.change_version_of' : 'install_named', { title })} onClose={onClose} preventExternalClose={apply.isPending}>
            <div className='qy:grid qy:grid-cols-[minmax(0,1fr)] qy:gap-4 qy:text-sm'>
                {error && (
                    <Alert type='danger'>
                        <p>{httpErrorToHuman(error)}</p>
                    </Alert>
                )}
                {list?.length === 0 && <p>{t('modpacks.no_versions')}</p>}
                {list && list.length > 0 && <Versions versions={list} selected={version} installed={installed} onSelect={pick} />}
                {plan.data?.mismatch && <Mismatch {...plan.data.mismatch} />}
                {unchanged && <p>{t(settled ? 'modpacks.same_version' : 'modpacks.same_files')}</p>}
                {changes && <Changes changes={changes} />}
                {changes && changes.choices.length > 0 && <Choices choices={changes.choices} disabled={plan.isFetching} onChoose={choose} />}
                {changes && changes.others.length > 0 && <Others others={changes.others} disabled={plan.isFetching} onKeep={setKeep} />}
                {changes && !settled && !stopped && <StopFirst uuid={uuid} />}
                {changes &&
                    !settled &&
                    (changes.backup ? (
                        <p className='qy:text-muted-foreground'>{t('modpacks.backup')}</p>
                    ) : (
                        <NoBackup checked={withoutBackup} onChange={setWithoutBackup} />
                    ))}
                {!error && (!list || (version !== null && !plan.data)) && <Spinner centered />}
            </div>
            <Dialog.Footer>
                <Button.Text onClick={onClose}>{t('cancel')}</Button.Text>
                <Button
                    disabled={!changes || settled || plan.isFetching || !stopped || (!changes.backup && !withoutBackup)}
                    isLoading={apply.isPending}
                    onClick={install}
                >
                    {t(installed ? 'change_version' : 'install')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}

function Versions({ versions, selected, installed, onSelect }: { versions: PackVersion[]; selected: string | null; installed: string | undefined; onSelect: (id: string) => void }) {
    const t = useText();
    return (
        <fieldset className='qy:grid qy:min-w-0 qy:max-h-40 qy:gap-1 qy:overflow-y-auto qy:rounded qy:border qy:border-border qy:p-2'>
            <legend className='qy:sr-only'>{t('version')}</legend>
            {versions.map((version) => (
                <label key={version.id} className='qy:flex qy:cursor-pointer qy:items-center qy:gap-2 qy:rounded qy:px-2 qy:py-1 qy:hover:bg-muted'>
                    <input type='radio' name='version' checked={version.id === selected} onChange={() => onSelect(version.id)} />
                    <span className='qy:min-w-0 qy:flex-1 qy:truncate'>{version.version}</span>
                    {version.id === installed && <Badge tone='success'>{t('installed')}</Badge>}
                    {version.channel !== 'release' && <Badge tone='warning'>{t(`channels.${version.channel}`)}</Badge>}
                    {!version.fits && <Badge>{version.minecraft.join(', ')}</Badge>}
                    <PublishedOn date={version.published} />
                </label>
            ))}
        </fieldset>
    );
}

const LOADERS: Record<string, string> = { fabric: 'Fabric', quilt: 'Quilt', forge: 'Forge', neoforge: 'NeoForge' };

function Mismatch({ minecraft, loader, loader_version, supported, variables }: PackMismatch) {
    const t = useText();
    return (
        <Alert type='warning' title={t('modpacks.mismatch', { minecraft, loader: `${LOADERS[loader] ?? loader} ${loader_version}` })}>
            {supported && variables.length > 0 ? (
                <>
                    <p>{t('modpacks.mismatch_startup')}</p>
                    <dl className='qy:my-2 qy:grid qy:grid-cols-[auto_1fr] qy:gap-x-3'>
                        {variables.map((variable) => (
                            <div key={variable.name} className='qy:contents'>
                                <dt>{variable.name}</dt>
                                <dd className='qy:font-medium'>{variable.value}</dd>
                            </div>
                        ))}
                    </dl>
                    <p>{t('modpacks.mismatch_reinstall')}</p>
                </>
            ) : (
                <p>{t(supported ? 'modpacks.mismatch_ask' : 'modpacks.mismatch_never')}</p>
            )}
        </Alert>
    );
}

const isEmpty = ({ added, replaced, removed, config_files, others }: PackChanges) =>
    added.length + replaced.length + removed.length + config_files === 0 && others.every((other) => other.kept);

function Changes({ changes }: { changes: PackChanges }) {
    const t = useText();
    return (
        <div className='qy:grid qy:grid-cols-[minmax(0,1fr)] qy:gap-2'>
            {changes.old_loader && (
                <Alert type='warning'>
                    <p>{t('modpacks.old_loader', changes.old_loader)}</p>
                </Alert>
            )}
            <Names summary={(count) => t('modpacks.added', { count })} names={changes.added} />
            <Names summary={(count) => t('modpacks.replaced', { count })} names={changes.replaced} />
            <Names summary={(count) => t('modpacks.removed', { count })} names={changes.removed} />
            {changes.config_files > 0 && <p>{t('modpacks.files', { count: changes.config_files })}</p>}
            <Names summary={(count) => t('modpacks.overwritten', { count })} names={changes.overwritten} />
            <Names summary={(count) => t('modpacks.kept', { count })} names={changes.kept} />
            {!isEmpty(changes) && <p className='qy:text-muted-foreground'>{t('modpacks.size', { size: bytesToString(changes.download_size) })}</p>}
        </div>
    );
}

export function Names({ summary, names }: { summary: (count: number) => string; names: string[] }) {
    return names.length === 0 ? null : (
        <details>
            <summary className='qy:cursor-pointer'>{summary(names.length)}</summary>
            <ul className='qy:mt-1 qy:max-h-40 qy:list-disc qy:overflow-y-auto qy:pl-8 qy:text-muted-foreground'>
                {names.map((name, index) => (
                    <li key={index} className='qy:wrap-anywhere'>
                        {name}
                    </li>
                ))}
            </ul>
        </details>
    );
}

function Choices({ choices, disabled, onChoose }: { choices: PackChoice[]; disabled: boolean; onChoose: (path: string, on: boolean) => void }) {
    const t = useText();
    const groups = [
        { id: 'optional', help: null, list: choices.filter((choice) => choice.reason === 'optional') },
        { id: 'left_out', help: t('modpacks.left_out_help'), list: choices.filter((choice) => choice.reason === 'client') },
    ];
    return groups.map(
        ({ id, help, list }) =>
            list.length > 0 && (
                <details key={id} open={id === 'optional'}>
                    <summary className='qy:cursor-pointer'>{t(`modpacks.${id}`, { count: list.length })}</summary>
                    {help && <p className='qy:mt-1 qy:text-muted-foreground'>{help}</p>}
                    <ul className='qy:mt-2 qy:grid qy:max-h-52 qy:gap-1 qy:overflow-y-auto'>
                        {list.map((choice) => (
                            <li key={choice.path} className='qy:flex qy:items-center qy:gap-2'>
                                <Checkbox aria-label={choice.title} checked={choice.chosen} disabled={disabled} onChange={(on) => onChoose(choice.path, on)} />
                                <span className='qy:min-w-0 qy:flex-1 qy:truncate'>{choice.title}</span>
                                <span className='qy:shrink-0 qy:text-muted-foreground'>{bytesToString(choice.size)}</span>
                            </li>
                        ))}
                    </ul>
                </details>
            ),
    );
}

function Others({ others, disabled, onKeep }: { others: PackChanges['others']; disabled: boolean; onKeep: (paths: string[]) => void }) {
    const t = useText();
    const kept = others.filter((other) => other.kept).map((other) => other.path);
    const off = others.length - kept.length;
    return (
        <details open={off > 0}>
            <summary className='qy:cursor-pointer'>{t(off > 0 ? 'modpacks.others_off' : 'modpacks.others', { count: others.length, off })}</summary>
            <p className='qy:mt-1 qy:text-muted-foreground'>{t('modpacks.others_help')}</p>
            <div className='qy:mt-2 qy:flex qy:gap-2'>
                <Button.Text size='small' disabled={disabled || off === 0} onClick={() => onKeep(others.map((other) => other.path))}>
                    {t('modpacks.keep_all')}
                </Button.Text>
                <Button.Text size='small' disabled={disabled || kept.length === 0} onClick={() => onKeep([])}>
                    {t('modpacks.keep_none')}
                </Button.Text>
            </div>
            <ul className='qy:mt-2 qy:grid qy:max-h-52 qy:gap-1 qy:overflow-y-auto'>
                {others.map(({ path, title, kept: isKept }) => (
                    <li key={path} className='qy:flex qy:items-center qy:gap-2'>
                        <Checkbox
                            aria-label={t('modpacks.keep', { title })}
                            checked={isKept}
                            disabled={disabled}
                            onChange={(on) => onKeep(on ? [...kept, path] : kept.filter((other) => other !== path))}
                        />
                        <span className='qy:min-w-0 qy:flex-1 qy:truncate'>{title}</span>
                    </li>
                ))}
            </ul>
        </details>
    );
}

export function StopFirst({ uuid }: { uuid: string }) {
    const t = useText();
    const allowed = useServerPermission('control.stop');
    const { mutateAsync, isPending } = useSendServerPower(uuid);
    const stop = () => mutateAsync({ signal: 'stop' }).catch((error: unknown) => toast.error(httpErrorToHuman(error)));

    return (
        <Alert type='info'>
            <div className='qy:flex qy:flex-wrap qy:items-center qy:justify-between qy:gap-3'>
                <p>{t('modpacks.stop_first')}</p>
                {allowed && (
                    <Button size='small' isLoading={isPending} onClick={() => void stop()}>
                        {t('modpacks.stop')}
                    </Button>
                )}
            </div>
        </Alert>
    );
}

export function NoBackup({ checked, onChange }: { checked: boolean; onChange: (checked: boolean) => void }) {
    const t = useText();
    const id = useId();
    return (
        <Alert type='warning' title={t('modpacks.no_backup')}>
            <p>{t('modpacks.no_backup_help')}</p>
            <div className='qy:mt-2 qy:flex qy:items-center qy:gap-2'>
                <Checkbox id={id} aria-label={t('modpacks.no_backup_accept')} checked={checked} onChange={onChange} />
                <label htmlFor={id}>{t('modpacks.no_backup_accept')}</label>
            </div>
        </Alert>
    );
}
