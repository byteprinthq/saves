import './styles.css';
import { definePterodactylExtension, useCurrentUser } from '@pterodactyl/sdk';
import { useOpen } from './plans';
import { showsSaves } from './visible';
import { named } from './named';

export default definePterodactylExtension({
    setup({ screens }) {
        screens.register('main', named(() => import('./Page')), {
            visible: function useHere({ server }) {
                const open = useOpen('saves', server);
                const admin = useCurrentUser()?.rootAdmin;
                return open && showsSaves(server?.attributes.invocation ?? '', !!admin || !!server?.attributes.server_owner);
            },
        });
    },
});
