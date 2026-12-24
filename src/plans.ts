// Copied by ext/plans/share.sh, the same file in every extension: change it there, not here.
// What the panel's answer about a server already says for an extension, and whether the extension Plans leaves one open on a server.
// Both only hide things; the panel's PHP is what refuses.
import { http, invalidateServerData, serverQueryOptions, useCurrentServer, usePanelLocation } from '@pterodactyl/sdk';
import { useQuery, useSuspenseQuery } from '@tanstack/react-query';

type OfServer = string | { attributes: { uuid: string } } | undefined;

const installed = () =>
    !!(window as unknown as { SiteConfiguration?: { extensions?: { id: string }[] } }).SiteConfiguration?.extensions?.some((one) => one.id === 'plans');

const current = (pathname: string) => /^\/server\/([^/]+)/.exec(pathname)?.[1] ?? '';

/**
 * A hook. What the extension `id` put into the panel's own answer about this server (php/Along.php), without a request.
 * Undefined where it said nothing: then its own route has to be asked.
 */
export function useSaid<T>(id: string, uuid: string | undefined): T | undefined {
    const at = current(usePanelLocation().pathname);
    // A change of egg, rights or Plans is seen within a minute. All extensions watch the panel's one answer, so this is one request for all of them,
    // and none while the tab is hidden.
    useQuery({ ...serverQueryOptions(at), enabled: at !== '', staleTime: Infinity, refetchInterval: 60_000, notifyOnChangeProps: [] });
    const server = useCurrentServer();
    if (!uuid || server?.attributes.uuid !== uuid) return undefined;
    return (server.meta as { extensions?: Record<string, unknown> } | undefined)?.extensions?.[id] as T | undefined;
}

/** After a change that the panel's answer about the server has something to say about: it is asked for at once, not only within the minute. */
export function askAgain(): void {
    const at = current(location.pathname);
    if (at) void invalidateServerData(at, ['server']);
}

/**
 * A hook. `server` is the server or its uuid; without one, and without Plans, the answer is true at once and nothing is asked.
 * If the panel's answer about the server does not say it, all extensions share one request for a server. Until that is answered the part that
 * asked waits (React suspense), so a menu entry is never shown and then taken away. If it fails, true: the server still refuses.
 */
export function useOpen(id: string, server: OfServer): boolean {
    const uuid = typeof server === 'string' ? server : server?.attributes.uuid;
    const said = useSaid<{ closed: string[] }>('plans', uuid);
    const asks = !!uuid && !said && installed();
    const { data } = useSuspenseQuery({
        queryKey: ['byteprint-plans', uuid ?? ''],
        queryFn: async () => {
            try {
                return (await http.get<{ closed: string[] }>(`/api/client/servers/${uuid}/extensions/plans/here`)).data.closed ?? [];
            } catch {
                return [] as string[];
            }
        },
        // Also what the panel said: an extension with an older copy of this file finds it here and does not ask.
        initialData: asks ? undefined : (said?.closed ?? []),
        staleTime: asks ? 60_000 : Infinity,
        retry: false,
    });

    return !(said?.closed ?? data).includes(id);
}
