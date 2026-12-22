import { Alert, Button, Dialog, Spinner, httpErrorToHuman, useServerWebsocketEvent } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { packRemovalQuery, useRemovePack } from '../api';
import { useText } from '../text';
import { Names, NoBackup, StopFirst } from './PackDialog';

/** Shows what goes and what stays before the installed modpack is removed. */
export default function RemovePackDialog({ uuid, title, onClose }: { uuid: string; title: string; onClose: () => void }) {
    const t = useText();
    const [withoutBackup, setWithoutBackup] = useState(false);
    const [status, setStatus] = useState<string | null>(null);
    useServerWebsocketEvent('status', setStatus);

    const { data, error, isFetching, refetch } = useQuery(packRemovalQuery(uuid));
    const remove = useRemovePack(uuid);
    const problem = remove.error ?? error;
    const stopped = status ? status === 'offline' : data?.stopped === true;
    const confirm = () =>
        data &&
        remove.mutate(
            { fingerprint: data.fingerprint, without_backup: !data.backup && withoutBackup },
            // The files on the server may have changed since, so look again.
            { onSuccess: onClose, onError: () => void refetch() },
        );

    return (
        <Dialog open title={t('modpacks.ask_remove', { title })} onClose={onClose} preventExternalClose={remove.isPending}>
            <div className='qy:grid qy:grid-cols-[minmax(0,1fr)] qy:gap-4 qy:text-sm'>
                {problem && (
                    <Alert type='danger'>
                        <p>{httpErrorToHuman(problem)}</p>
                    </Alert>
                )}
                <p>{t('modpacks.remove_help')}</p>
                {data && (
                    <>
                        <div className='qy:grid qy:grid-cols-[minmax(0,1fr)] qy:gap-2'>
                            <Names summary={(count) => t('modpacks.removed', { count })} names={data.removed} />
                            <Names summary={(count) => t('modpacks.needed', { count })} names={data.needed} />
                            <Names summary={(count) => t('modpacks.kept', { count })} names={data.kept} />
                        </div>
                        <Alert type='warning'>
                            <p>{t('modpacks.remove_world')}</p>
                        </Alert>
                        <p className='qy:text-muted-foreground'>{t('modpacks.remove_off')}</p>
                        {!stopped && <StopFirst uuid={uuid} />}
                        {data.backup ? (
                            <p className='qy:text-muted-foreground'>{t('modpacks.backup')}</p>
                        ) : (
                            <NoBackup checked={withoutBackup} onChange={setWithoutBackup} />
                        )}
                    </>
                )}
                {!problem && !data && <Spinner centered />}
            </div>
            <Dialog.Footer>
                <Button.Text onClick={onClose}>{t('cancel')}</Button.Text>
                <Button.Danger disabled={!data || isFetching || !stopped || (!data.backup && !withoutBackup)} isLoading={remove.isPending} onClick={confirm}>
                    {t('remove')}
                </Button.Danger>
            </Dialog.Footer>
        </Dialog>
    );
}
