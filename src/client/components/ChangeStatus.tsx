import { Alert, Button, ProgressBar, httpErrorToHuman, toast, useServerPermission } from '@pterodactyl/sdk';
import { useEffect, useRef } from 'react';
import { useDismissChange, useRetryChange, type Change } from '../api';
import { useText } from '../text';

/** What is being changed, or what went wrong with it. */
export default function ChangeStatus({ uuid, change }: { uuid: string; change: Change }) {
    const t = useText();
    const wasRunning = useRef(false);
    const { status, removes } = change;
    useEffect(() => {
        if (wasRunning.current && status === 'done') toast.success(t(removes ? 'change.removed' : 'change.done'));
        wasRunning.current = status === 'running';
    }, [status, removes, t]);

    if (status === 'running') return <Running change={change} />;
    return status === 'failed' ? <Failed uuid={uuid} change={change} /> : null;
}

function Running({ change }: { change: Change }) {
    const t = useText();
    return (
        <div role='status' className='qy:grid qy:gap-2 qy:text-sm'>
            <p>
                {t(change.removes ? 'change.removing' : 'change.running', { title: change.current ?? t('change.a_file'), progress: change.stage ?? t('change.progress', { position: change.done + 1, total: change.total }) })}
            </p>
            <ProgressBar label={t('change.progress_label')} value={Math.round((100 * change.done + change.percent) / change.total)} />
        </div>
    );
}

function Failed({ uuid, change }: { uuid: string; change: Change }) {
    const t = useText();
    const dismiss = useDismissChange(uuid);
    const retry = useRetryChange(uuid);
    const allowed = useServerPermission('ext.quarry.content');
    return (
        <Alert type='danger' title={t(change.removes ? 'change.not_removed' : 'change.failed', { title: change.current ?? t('change.a_file') })}>
            <p>{change.error}</p>
            {change.total > 1 && <p>{t('change.partly', { done: change.done, total: change.total })}</p>}
            {allowed && (
                <div className='qy:mt-3 qy:flex qy:gap-2'>
                    <Button size='small' isLoading={retry.isPending} disabled={dismiss.isPending} onClick={() => retry.mutate(undefined)}>
                        {t('try_again')}
                    </Button>
                    <Button.Text size='small' disabled={retry.isPending || dismiss.isPending} onClick={() => dismiss.mutate(undefined)}>
                        {t('change.dismiss')}
                    </Button.Text>
                </div>
            )}
        </Alert>
    );
}
