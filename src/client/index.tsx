import './styles.css';
import { definePterodactylExtension, type ScreenContext } from '@pterodactyl/sdk';
import { useSuspenseQuery } from '@tanstack/react-query';
import { platformQuery } from './api';

/** Eggs cannot decide this: Velocity's claims the same features as Paper's. */
function useIsSupported({ server }: ScreenContext): boolean {
    return useSuspenseQuery(platformQuery(server!.attributes.uuid)).data.supported;
}

export default definePterodactylExtension({
    setup({ screens }) {
        screens.register('minecraft', () => import('./screens/MinecraftScreen'), { visible: useIsSupported });
    },
});
