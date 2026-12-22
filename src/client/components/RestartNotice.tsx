import { Alert, Button, httpErrorToHuman, toast, useSendServerPower, useServerPermission } from '@pterodactyl/sdk';
import { useQueryClient } from '@tanstack/react-query';
import { contentQuery, settingsQuery } from '../api';
import { useText } from '../text';

export default function RestartNotice({ uuid }: { uuid: string }) {
    const t = useText();
    const client = useQueryClient();
    const allowed = useServerPermission('control.restart');
    const { mutateAsync, isPending } = useSendServerPower(uuid);
    const onSent = () => {
        client.setQueryData(contentQuery(uuid).queryKey, (data) => data && { ...data, restart: false });
        client.setQueryData(settingsQuery(uuid).queryKey, (data) => data && { ...data, restart: false });
    };
    const restart = () => mutateAsync({ signal: 'restart' }).then(onSent, (error: unknown) => toast.error(httpErrorToHuman(error)));

    return (
        <Alert type='info'>
            <div className='qy:flex qy:flex-wrap qy:items-center qy:justify-between qy:gap-3'>
                <p>{t('change.restart_help')}</p>
                {allowed && (
                    <Button size='small' isLoading={isPending} onClick={() => void restart()}>
                        {t('change.restart')}
                    </Button>
                )}
            </div>
        </Alert>
    );
}
