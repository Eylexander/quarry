import { Alert, Button, ProgressBar, httpErrorToHuman, toast, useSendServerPower, useServerPermission } from '@pterodactyl/sdk';
import { useEffect, useRef, useState } from 'react';
import { useDismissChange, type Change, type Content } from '../api';

/** What is being changed, what went wrong with it, and whether the server has to restart for it. */
export default function ChangeStatus({ uuid, content: { change, restart } }: { uuid: string; content: Content }) {
    const wasRunning = useRef(false);
    const status = change?.status;
    useEffect(() => {
        if (wasRunning.current && status === 'done') toast.success('Everything is installed.');
        wasRunning.current = status === 'running';
    }, [status]);

    return (
        <>
            {change?.status === 'running' && <Running change={change} />}
            {change?.status === 'failed' && <Failed uuid={uuid} change={change} />}
            {restart && change?.status !== 'running' && <Restart uuid={uuid} />}
        </>
    );
}

function Running({ change }: { change: Change }) {
    return (
        <div role='status' className='qy:grid qy:gap-2 qy:text-sm'>
            <p>
                Installing {change.current} ({change.done + 1} of {change.total}). You can leave this page.
            </p>
            <ProgressBar label='Installation progress' value={Math.round((100 * change.done + change.percent) / change.total)} />
        </div>
    );
}

function Failed({ uuid, change }: { uuid: string; change: Change }) {
    const dismiss = useDismissChange(uuid);
    const allowed = useServerPermission('ext.quarry.content');
    return (
        <Alert type='danger' title={`${change.current ?? 'A file'} was not installed`}>
            <p>{change.error}</p>
            {change.total > 1 && (
                <p>
                    {change.done} of {change.total} files were done before that. The rest was left as it was.
                </p>
            )}
            {allowed && (
                <Button className='qy:mt-3' size='small' isLoading={dismiss.isPending} onClick={() => dismiss.mutate(undefined)}>
                    Dismiss
                </Button>
            )}
        </Alert>
    );
}

function Restart({ uuid }: { uuid: string }) {
    const allowed = useServerPermission('control.restart');
    const { mutateAsync, isPending } = useSendServerPower(uuid);
    const [sent, setSent] = useState(false);
    if (sent) return null;

    const restart = () =>
        mutateAsync({ signal: 'restart' }).then(
            () => setSent(true),
            (error: unknown) => toast.error(httpErrorToHuman(error)),
        );

    return (
        <Alert type='info'>
            <div className='qy:flex qy:flex-wrap qy:items-center qy:justify-between qy:gap-3'>
                <p>Changes take effect after a restart.</p>
                {allowed && (
                    <Button size='small' isLoading={isPending} onClick={() => void restart()}>
                        Restart
                    </Button>
                )}
            </div>
        </Alert>
    );
}
