import { http } from '@pterodactyl/sdk';

export interface Save {
    name: string;
    label: string | null;
    current: boolean;
    shelved: boolean;
    /** Null: from outside nobody can tell which save the game takes. */
    active: boolean | null;
    size: number;
    files: number;
    played: number | null;
    version: { version: string; name?: string; hours?: number } | null;
}
export interface Profile {
    id: string;
    game: string;
    shape: 'folders' | 'files' | 'nested' | 'fixed';
    notes: string[];
    keeps: string[];
    wipes: string[];
    create: boolean;
    switch: boolean;
    warns: boolean;
    live: boolean;
    root: string;
    ending: string | null;
}
export interface Job {
    id: number;
    kind: 'copy' | 'rename' | 'switch' | 'new' | 'delete' | 'wipe' | 'pack' | 'import' | 'back';
    save: string;
    status: 'running' | 'done' | 'failed' | 'cancelled';
    step: string;
    percent: number;
    note: string | null;
    detail: string | null;
    finished: string | null;
    cancel: boolean;
    cancelling: boolean;
    archive: { size: number | null } | null;
}
export interface Kept {
    id: number;
    kind: 'delete' | 'wipe' | 'new' | 'switch' | 'back';
    save: string;
    by: string;
    size: number;
    at: string;
}
export interface Rule {
    type: 'weekly' | 'biweekly' | 'monthly';
    weekday?: number;
    nth?: number;
    first?: string;
    time: string;
    zone: string;
}
export interface Plan {
    id: number;
    degree: string;
    rule: Rule;
    minutes: number[];
    start: boolean;
    on: boolean;
    by: string;
    last: string | null;
    next: string[];
}
export interface Own {
    name: string;
    shape: 'folders' | 'files' | 'fixed';
    folder: string;
    ending?: string;
    variable?: string;
    save?: string;
    warn?: string;
}
export interface PageData {
    profile: Profile | null;
    own: Own | null;
    games: { id: string; game: string }[];
    elsewhere: { game: string; page: string | null } | null;
    state: string;
    saves: Save[];
    can: Record<'view' | 'switch' | 'change' | 'delete' | 'download' | 'plan' | 'own', boolean>;
    keep: number;
    limits: { saves: number; planned: number; upload: number };
    job: Job | null;
    history: Job[];
    kept: Kept[];
    plans: Plan[];
}
export interface Taken {
    path: string;
    size: number;
    files: number;
    folder: boolean;
}

const at = (server: string, path = '') => `/api/client/servers/${server}/extensions/saves${path}`;
const patient = { timeout: 60_000 };

export const api = {
    page: async (server: string) => (await http.get<PageData>(at(server), patient)).data,
    now: async (server: string) => (await http.get<{ job: Job | null; history: Job[] }>(at(server, '/now'))).data,
    preview: async (server: string, save: string, degree: string) => (await http.get<{ taken: Taken[] }>(at(server, '/preview'), { ...patient, params: { save, degree } })).data.taken,
    post: async (server: string, path: string, body: object = {}) => (await http.post<{ job?: Job }>(at(server, path), body, patient)).data,
    remove: async (server: string, path: string) => void (await http.delete(at(server, path), patient)),
    link: async (server: string, job: number) => (await http.get<{ url: string }>(at(server, `/packs/${job}`))).data.url,
    upload: async (server: string) => (await http.post<{ url: string; folder: string }>(at(server, '/upload'))).data,
};

/** Sends a file straight to the node, as the file manager of the panel does. */
export function send(url: string, folder: string, file: File, onPercent: (percent: number) => void, signal: AbortSignal): Promise<void> {
    return new Promise((resolve, reject) => {
        const request = new XMLHttpRequest();
        const body = new FormData();
        body.append('files', file, file.name);
        request.upload.onprogress = (event) => event.lengthComputable && onPercent((100 * event.loaded) / event.total);
        request.onload = () => (request.status < 300 ? resolve() : reject(new Error('upload')));
        request.onerror = () => reject(new Error('upload'));
        request.onabort = () => reject(new DOMException('', 'AbortError'));
        signal.addEventListener('abort', () => request.abort());
        request.open('POST', `${url}&directory=${encodeURIComponent(folder)}`);
        request.send(body);
    });
}

export function stopOf(error: unknown): { stop: string; detail: string } | null {
    const data = (error as { response?: { data?: { stop?: unknown; detail?: unknown } } } | null)?.response?.data;
    return typeof data?.stop === 'string' ? { stop: data.stop, detail: typeof data.detail === 'string' ? data.detail : '' } : null;
}
