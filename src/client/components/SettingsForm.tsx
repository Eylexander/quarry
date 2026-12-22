import { Alert, Button, Dialog, Spinner, httpErrorToHuman, toast, useNavigationBlocker } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { conflictsOf, settingsQuery, useSaveSettings, type Conflict, type Setting, type Settings, type SettingsGroup, type SettingChange } from '../api';
import { useText } from '../text';
import PlayerLists from './PlayerLists';
import SettingField from './SettingField';

interface Props {
    uuid: string;
    /** The group to show; null while something else is shown. */
    open: SettingsGroup | null;
}

export default function SettingsForm({ uuid, open }: Props) {
    const t = useText();
    const { data, error, isFetching, refetch } = useQuery(settingsQuery(uuid));
    if (data?.exists) return <Form uuid={uuid} settings={data} open={open} />;
    if (data) {
        return (
            <Alert type='info' title={t('form.not_started')}>
                <p>{t('form.not_started_help')}</p>
            </Alert>
        );
    }

    return error ? (
        <Alert type='danger' title={t('form.failed')}>
            <p>{httpErrorToHuman(error)}</p>
            <Button className='qy:mt-3' size='small' isLoading={isFetching} onClick={() => void refetch()}>
                {t('try_again')}
            </Button>
        </Alert>
    ) : (
        <Spinner size='large' centered />
    );
}

/** `from` is what the user saw when they began to edit, not what the page has loaded since. */
type Edits = Record<string, { from: string; to: string }>;

function Form({ uuid, settings, open }: Props & { settings: Settings }) {
    const t = useText();
    const client = useQueryClient();
    const [edits, setEdits] = useState<Edits>({});
    const [conflicts, setConflicts] = useState<Conflict[] | null>(null);
    const save = useSaveSettings(uuid);
    const changes = Object.entries(edits).map(([key, edit]): SettingChange => ({ key, ...edit }));
    useNavigationBlocker(changes.length > 0);

    const edit = ({ key, value }: Setting, to: string) =>
        setEdits(({ [key]: previous, ...others }) => {
            const from = previous?.from ?? value;
            return to === from ? others : { ...others, [key]: { from, to } };
        });
    const submit = (sent: SettingChange[]) =>
        save.mutate(sent, {
            onSuccess: () => {
                setEdits({});
                setConflicts(null);
                toast.success(t('form.saved'));
            },
            onError: (error) => setConflicts(conflictsOf(error)),
        });
    const discard = () => {
        setEdits({});
        save.reset();
    };
    const keepTheirs = () => {
        setEdits((all) => Object.fromEntries(Object.entries(all).filter(([key]) => !conflicts?.some((conflict) => conflict.key === key))));
        setConflicts(null);
        save.reset();
        void client.invalidateQueries({ queryKey: settingsQuery(uuid).queryKey });
    };
    const overwrite = () => submit(changes.map((change) => ({ ...change, from: conflicts?.find(({ key }) => key === change.key)?.value ?? change.from })));

    const fields = settings.groups.find((group) => group.id === open)?.fields ?? [];
    return (
        <>
            <div className='qy:grid qy:gap-4'>
                {open === 'players' && <PlayerLists uuid={uuid} />}
                {fields.length > 0 ? (
                    <div className='qy:grid qy:divide-y qy:divide-border'>
                        {fields.map((field) => (
                            <SettingField
                                key={field.key}
                                setting={field}
                                value={edits[field.key]?.to ?? field.value}
                                disabled={save.isPending}
                                onChange={(value) => edit(field, value)}
                            />
                        ))}
                    </div>
                ) : (
                    open !== 'players' && <p className='qy:text-sm qy:text-muted-foreground'>{t('form.none')}</p>
                )}
                {changes.length > 0 && (
                    <div className='qy:sticky qy:bottom-0 qy:grid qy:gap-2 qy:border-t qy:border-border qy:bg-background qy:py-3'>
                        {save.error && !conflicts && (
                            <Alert type='danger'>
                                <p>{httpErrorToHuman(save.error)}</p>
                            </Alert>
                        )}
                        <div className='qy:flex qy:flex-wrap qy:items-center qy:justify-end qy:gap-3'>
                            <p role='status' className='qy:mr-auto qy:text-sm'>
                                {t('form.unsaved', { count: changes.length })}
                            </p>
                            <Button.Text disabled={save.isPending} onClick={discard}>
                                {t('form.discard')}
                            </Button.Text>
                            <Button isLoading={save.isPending} onClick={() => submit(changes)}>
                                {t('form.save')}
                            </Button>
                        </div>
                    </div>
                )}
            </div>
            {conflicts && (
                <ConflictDialog
                    conflicts={conflicts}
                    edits={edits}
                    settings={settings}
                    pending={save.isPending}
                    onClose={() => setConflicts(null)}
                    onKeepTheirs={keepTheirs}
                    onUseMine={overwrite}
                />
            )}
        </>
    );
}

interface ConflictProps {
    conflicts: Conflict[];
    edits: Edits;
    settings: Settings;
    pending: boolean;
    onClose: () => void;
    onKeepTheirs: () => void;
    onUseMine: () => void;
}

function ConflictDialog({ conflicts, edits, settings, pending, onClose, onKeepTheirs, onUseMine }: ConflictProps) {
    const t = useText();
    const fields = settings.groups.flatMap((group) => group.fields);
    const show = (field: Setting | undefined, value: string | undefined) => {
        if (field?.type === 'secret') return t('form.hidden');
        if (field?.type === 'switch') return value === 'true' ? t('form.on') : t('form.off');
        return field?.options.find((option) => option.value === value)?.label ?? (value || t('form.empty'));
    };

    return (
        <Dialog open title={t('form.conflict')} onClose={onClose} preventExternalClose={pending}>
            <div className='qy:grid qy:gap-4 qy:text-sm'>
                <p>{t('form.conflict_help')}</p>
                {conflicts.map(({ key, value }) => {
                    const field = fields.find((candidate) => candidate.key === key);
                    return (
                        <div key={key}>
                            <h3 className='qy:font-medium'>{field?.label ?? key}</h3>
                            <dl className='qy:grid qy:grid-cols-[auto_1fr] qy:gap-x-3'>
                                <dt className='qy:text-muted-foreground'>{t('form.now')}</dt>
                                <dd className='qy:break-words qy:whitespace-pre-wrap'>{show(field, value)}</dd>
                                <dt className='qy:text-muted-foreground'>{t('form.yours')}</dt>
                                <dd className='qy:break-words qy:whitespace-pre-wrap'>{show(field, edits[key]?.to)}</dd>
                            </dl>
                        </div>
                    );
                })}
            </div>
            <Dialog.Footer>
                <Button.Text disabled={pending} onClick={onKeepTheirs}>
                    {t('form.keep_theirs')}
                </Button.Text>
                <Button isLoading={pending} onClick={onUseMine}>
                    {t('form.use_mine')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}
