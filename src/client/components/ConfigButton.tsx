import { Button, Dialog, NamedIcon, PanelLink, httpErrorToHuman, toast, useCurrentServerRequired, usePanelNavigate, type PanelDestination } from '@pterodactyl/sdk';
import { useFindConfig, type ConfigPlace } from '../api';
import { useText } from '../text';

/** Opens the settings of a mod or plugin in the panel's file manager. */
export default function ConfigButton({ uuid, path, title }: { uuid: string; path: string; title: string }) {
    const t = useText();
    const { identifier: id } = useCurrentServerRequired().attributes;
    const navigate = usePanelNavigate();
    const find = useFindConfig(uuid);
    const places = find.data ?? [];
    const open = () =>
        find.mutate(path, {
            onSuccess: (found) => {
                if (found.length === 1) void navigate(destination(id, found[0]!));
                if (found.length === 0) toast.info(t('config.none', { title }));
            },
            onError: (error) => toast.error(httpErrorToHuman(error)),
        });

    return (
        <>
            <Button.Text size='small' aria-label={t('config.open', { title })} title={t('config.short')} isLoading={find.isPending} onClick={open}>
                <NamedIcon name='settings' aria-hidden />
            </Button.Text>
            <Dialog open={places.length > 1} title={t('config.open', { title })} onClose={find.reset}>
                <ul className='qy:grid qy:gap-2 qy:text-sm'>
                    {places.map((place) => (
                        <li key={place.path}>
                            <PanelLink destination={destination(id, place)} className='qy:underline qy:wrap-anywhere'>
                                {place.path}
                                {place.directory && '/'}
                            </PanelLink>
                        </li>
                    ))}
                </ul>
            </Dialog>
        </>
    );
}

const destination = (id: string, { path, directory }: ConfigPlace): PanelDestination =>
    directory ? { to: '/server/$id/files', params: { id }, hash: `/${path}` } : { to: '/server/$id/files/$action', params: { id, action: 'edit' }, hash: `/${path}` };
